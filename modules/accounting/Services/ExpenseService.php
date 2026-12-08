<?php
namespace SagaraBaja\Modules\Accounting\Services;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\MoneyFormat;

use SagaraBaja\Core\Database\IdempotencyRegistry;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Document\NumberingService;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * ExpenseService — pencatatan biaya operasional (Slice B akuntansi).
 *
 * Satu pencatatan biaya = satu jurnal manual:
 *   Dr  akun beban (type 'expense', mis. 5103 Beban Operasional)
 *   Cr  akun sumber dana (Kas '1101' bila sumber 'kas', Bank '1102'
 *       bila sumber 'bank')
 *
 * Karena saldo Kas & Bank adalah turunan baris jurnal (lihat
 * CashBankService), mencatat biaya di sini otomatis menurunkan saldo
 * sumber dana — tidak ada pengurang saldo manual (inti perbaikan C-11).
 *
 * Jurnal manual tidak punya dokumen sumber, jadi ref_id untuk
 * ref_type 'manual_expense' dialokasikan dari sequence dokumen
 * 'manual_expense' (Migration_030) lewat NumberingService yang
 * mengunci baris sequence FOR UPDATE. Sebelum 0.17.18 alokasinya
 * MAX(ref_id)+1 tanpa kunci: dua biaya bersamaan bisa mendapat
 * ref_id yang sama dan biaya kedua tertelan idempotensi
 * JournalService::post() — hilang diam-diam, UI bilang sukses.
 *
 * Submit dobel dicegah kunci idempotensi form (registry generik
 * 0.17.18): pengiriman ulang dengan token yang sama mengembalikan
 * jurnal asal tanpa jurnal biaya kedua.
 */
class ExpenseService {

	public const REF_TYPE = 'manual_expense';

	/** Peta sumber dana → kode akun kas/bank yang dikredit. */
	public const SOURCE_ACCOUNTS = [
		'kas'  => CashBankService::CODE_KAS,
		'bank' => CashBankService::CODE_BANK,
	];

	private \wpdb $wpdb;
	private JournalService $journal;
	private NumberingService $numbering;

	private string $t_journals;

	public function __construct( \wpdb $wpdb, JournalService $journal, ?NumberingService $numbering = null ) {
		$this->wpdb    = $wpdb;
		$this->journal = $journal;
		$this->numbering = $numbering ?? new NumberingService( $wpdb );
		$this->t_journals = $wpdb->prefix . 'sb_journals';
	}

	/**
	 * Catat satu biaya operasional sebagai jurnal manual.
	 *
	 * @param array $data {
	 *     date: string (Y-m-d),
	 *     expense_account_code: string — HARUS akun type 'expense' dan aktif,
	 *     amount: int > 0 (Rupiah),
	 *     source: 'kas'|'bank',
	 *     description: string non-kosong,
	 *     created_by: int > 0,
	 *     idempotency_key?: string — token per tampilan form; kiriman
	 *                        ulang mengembalikan jurnal asal.
	 * }
	 * @return array Baris jurnal (sb_journals) ditambah kunci 'lines'.
	 * @throws \InvalidArgumentException Bila data tidak valid (sebelum ada tulisan apa pun).
	 * @throws \RuntimeException Bila tulisan database gagal (transaksi di-rollback penuh).
	 */
	public function recordExpense( array $data ): array {
		// ── Validasi SEBELUM transaksi: kegagalan di sini belum menyentuh DB. ──
		$date = substr( trim( (string) ( $data['date'] ?? '' ) ), 0, 10 );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			throw new \InvalidArgumentException( 'Tanggal biaya tidak valid (harus Y-m-d).' );
		}

		$code    = trim( (string) ( $data['expense_account_code'] ?? '' ) );
		$account = $this->journal->getAccountByCode( $code );
		if ( $account === null ) {
			throw new \InvalidArgumentException( "Akun beban '{$code}' tidak dikenal." );
		}
		if ( ( $account['type'] ?? '' ) !== 'expense' ) {
			throw new \InvalidArgumentException( "Akun '{$code}' ({$account['name']}) bukan akun beban — biaya hanya boleh dibebankan ke akun type 'expense'." );
		}
		if ( (int) ( $account['is_active'] ?? 1 ) !== 1 ) {
			throw new \InvalidArgumentException( "Akun beban '{$code}' tidak aktif." );
		}

		$amount_raw = $data['amount'] ?? null;
		if ( ! is_int( $amount_raw ) && ! ( is_string( $amount_raw ) && preg_match( '/^-?\d+$/', $amount_raw ) ) ) {
			throw new \InvalidArgumentException( 'Jumlah biaya harus bilangan bulat Rupiah.' );
		}
		$amount = (int) $amount_raw;
		if ( $amount <= 0 ) {
			throw new \InvalidArgumentException( 'Jumlah biaya harus lebih dari nol.' );
		}

		$source = (string) ( $data['source'] ?? '' );
		if ( ! isset( self::SOURCE_ACCOUNTS[ $source ] ) ) {
			throw new \InvalidArgumentException( "Sumber dana '{$source}' tidak dikenal. Pilih 'kas' atau 'bank'." );
		}

		$description = trim( (string) ( $data['description'] ?? '' ) );
		if ( $description === '' ) {
			throw new \InvalidArgumentException( 'Keterangan biaya wajib diisi.' );
		}

		$created_by = (int) ( $data['created_by'] ?? 0 );
		if ( $created_by <= 0 ) {
			throw new \InvalidArgumentException( 'Pencatat biaya wajib diisi.' );
		}
		$idem_key = IdempotencyRegistry::normalizeKey( $data['idempotency_key'] ?? null );

		// ── Tulis dalam transaksi: klaim idempotensi + alokasi ref_id
		// + posting jurnal atomik. ──
		Transaction::begin( $this->wpdb );
		try {
			$registry = new IdempotencyRegistry( $this->wpdb );
			if ( $idem_key !== null ) {
				$existing_id = $registry->claim( 'manual_expense', $idem_key, $created_by );
				if ( $existing_id !== null ) {
					$existing = $this->journal->getJournal( $existing_id );
					if ( $existing === null ) {
						throw new \RuntimeException( 'Jurnal biaya asal tidak ditemukan untuk pengiriman ulang ini.' );
					}
					Transaction::commit( $this->wpdb );
					return $existing;
				}
			}

			// ref_id dari sequence terkunci (bukan MAX+1): dua biaya
			// bersamaan tidak bisa lagi berbagi ref_id.
			$ref_id = (int) preg_replace( '/\D+/', '', $this->numbering->generate( 'manual_expense' ) );
			if ( $ref_id <= 0 ) {
				throw new \RuntimeException( 'Gagal mengalokasikan nomor referensi biaya.' );
			}

			$journal = $this->journal->post( self::REF_TYPE, $ref_id, $date, [
				[ 'account_code' => $code, 'debit' => $amount, 'credit' => 0 ],
				[ 'account_code' => self::SOURCE_ACCOUNTS[ $source ], 'debit' => 0, 'credit' => $amount ],
			], $description, $created_by );

			if ( $idem_key !== null ) {
				$registry->complete( 'manual_expense', $idem_key, (int) $journal['id'] );
			}
			ChangeLog::note( 'accounting', "Biaya operasional dicatat: {$description} — " . MoneyFormat::rupiah( $amount ) . '.' );
			DataVersion::bump( 'accounting' );
			Transaction::commit( $this->wpdb );
			return $journal;

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	/**
	 * Daftar jurnal biaya operasional, terbaru dulu (tanpa baris —
	 * pakai JournalService::findByRef('manual_expense', ref_id) untuk detail).
	 */
	public function listExpenses( int $limit = 100 ): array {
		$limit = max( 1, min( 500, $limit ) );
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->t_journals} WHERE ref_type = %s ORDER BY journal_date DESC, id DESC LIMIT %d",
				self::REF_TYPE,
				$limit
			),
			ARRAY_A
		);
	}
}
