<?php
namespace SagaraBaja\Modules\Accounting\Services;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\MoneyFormat;

use SagaraBaja\Core\Database\Transaction;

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
 * ref_type 'manual_expense' dialokasikan berurutan di dalam transaksi:
 * (MAX(ref_id) yang sudah ada untuk ref_type ini) + 1. Alokasi di dalam
 * transaksi menjaga UNIQUE KEY (ref_type, ref_id) di sb_journals tetap
 * terpenuhi dan idempotensi JournalService::post() tidak menelan
 * pencatatan berikutnya.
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

	private string $t_journals;

	public function __construct( \wpdb $wpdb, JournalService $journal ) {
		$this->wpdb    = $wpdb;
		$this->journal = $journal;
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

		// ── Tulis dalam transaksi: alokasi ref_id + posting jurnal atomik. ──
		Transaction::begin( $this->wpdb );
		try {
			// Jurnal manual tidak punya dokumen sumber, jadi ref_id
			// dialokasikan berurutan per ref_type di dalam transaksi ini
			// agar UNIQUE (ref_type, ref_id) tetap terjaga.
			$max = $this->wpdb->get_var(
				$this->wpdb->prepare(
					"SELECT COALESCE(MAX(ref_id), 0) FROM {$this->t_journals} WHERE ref_type = %s",
					self::REF_TYPE
				)
			);
			$ref_id = ( $max !== null ? (int) $max : 0 ) + 1;

			$journal = $this->journal->post( self::REF_TYPE, $ref_id, $date, [
				[ 'account_code' => $code, 'debit' => $amount, 'credit' => 0 ],
				[ 'account_code' => self::SOURCE_ACCOUNTS[ $source ], 'debit' => 0, 'credit' => $amount ],
			], $description, $created_by );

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
