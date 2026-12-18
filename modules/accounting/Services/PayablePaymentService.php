<?php
namespace SagaraBaja\Modules\Accounting\Services;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Database\IdempotencyRegistry;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Helpers\MoneyFormat;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * PayablePaymentService — pelunasan hutang gaji & titipan
 * (0.17.14, T1 audit logika 8 Des 2026).
 *
 * Sebelum ini Hutang Gaji (2102), Hutang BPJS (2103), dan Hutang
 * PPh 21 (2104) hanya pernah bertambah (jurnal kunci penggajian):
 * gaji yang dibayar dan BPJS/PPh yang disetor tidak bisa dicatat,
 * sehingga hutang tumbuh selamanya dan Kas/Bank tidak pernah
 * berkurang untuk gaji.
 *
 * Satu pembayaran = satu jurnal manual:
 *   Dr  akun hutang (2102/2103/2104)
 *   Cr  akun sumber dana (Kas '1101' / Bank '1102')
 *
 * Saldo hutang adalah turunan baris jurnal (saldo normal kredit,
 * jadi sisa hutang = −(Σdebit − Σkredit)). Nominal pembayaran
 * divalidasi terhadap sisa itu DI DALAM transaksi dengan baris akun
 * dikunci FOR UPDATE, jadi dua pembayaran bersamaan tidak bisa
 * sama-sama lolos melewati saldo. Periode terkunci ditolak oleh
 * gerbang JournalService::post() seperti jurnal lain.
 *
 * ref_id dialokasikan dari sequence dokumen 'payable_payment'
 * (Migration_030) lewat NumberingService terkunci — pola yang sama
 * dengan ExpenseService sejak 0.17.18 (dulu MAX(ref_id)+1 tanpa
 * kunci, bisa tertelan idempotensi jurnal saat bersamaan).
 */
class PayablePaymentService {

	public const REF_TYPE = 'payable_payment';

	/** Akun hutang yang boleh dilunasi lewat jalur ini. */
	public const PAYABLE_ACCOUNTS = [ '2102', '2103', '2104' ];

	/** Peta sumber dana → kode akun kas/bank yang dikredit. */
	public const SOURCE_ACCOUNTS = [
		'kas'  => CashBankService::CODE_KAS,
		'bank' => CashBankService::CODE_BANK,
	];

	private \wpdb $wpdb;
	private JournalService $journal;
	private NumberingService $numbering;

	private string $t_accounts;
	private string $t_journals;

	public function __construct( \wpdb $wpdb, JournalService $journal, ?NumberingService $numbering = null ) {
		$this->wpdb       = $wpdb;
		$this->journal    = $journal;
		$this->numbering  = $numbering ?? new NumberingService( $wpdb );
		$this->t_accounts = $wpdb->prefix . 'sb_accounts';
		$this->t_journals = $wpdb->prefix . 'sb_journals';
	}

	/**
	 * Sisa hutang per akun yang boleh dilunasi, untuk ditampilkan
	 * sebelum membayar. Akun yang belum ada di bagan akun dilewati.
	 *
	 * @return array<int, array{account: array, outstanding: int}>
	 */
	public function payableBalances(): array {
		$out = [];
		foreach ( self::PAYABLE_ACCOUNTS as $code ) {
			$account = $this->journal->getAccountByCode( $code );
			if ( $account === null ) {
				continue;
			}
			$out[] = [
				'account'     => $account,
				'outstanding' => $this->outstandingFor( (int) $account['id'] ),
			];
		}
		return $out;
	}

	/**
	 * Sisa hutang satu akun: saldo normal kredit, jadi sisa =
	 * −(Σdebit − Σkredit). Negatif berarti akun sudah bersaldo
	 * debit (kelebihan bayar historis) — pembayaran baru ditolak.
	 */
	public function outstandingFor( int $account_id ): int {
		return - $this->journal->accountBalance( $account_id );
	}

	/**
	 * Catat satu pembayaran hutang gaji/titipan sebagai jurnal manual.
	 *
	 * @param array $data {
	 *     date: string (Y-m-d),
	 *     account_code: string — salah satu PAYABLE_ACCOUNTS,
	 *     amount: int > 0 (Rupiah), tidak melebihi sisa hutang akun,
	 *     source: 'kas'|'bank',
	 *     description: string non-kosong,
	 *     created_by: int > 0,
	 *     idempotency_key?: string — token per tampilan form
	 *                       (T-09, 0.17.26); kiriman ulang kunci yang
	 *                       sama mengembalikan jurnal asal tanpa
	 *                       membayar dua kali.
	 * }
	 * @return array Baris jurnal (sb_journals) ditambah kunci 'lines'.
	 * @throws \InvalidArgumentException Bila data tidak valid / melebihi sisa hutang.
	 * @throws \RuntimeException Bila tulisan database gagal / periode terkunci.
	 */
	public function recordPayment( array $data ): array {
		// ── Validasi SEBELUM transaksi. ──
		$date = substr( trim( (string) ( $data['date'] ?? '' ) ), 0, 10 );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			throw new \InvalidArgumentException( 'Tanggal pembayaran tidak valid (harus Y-m-d).' );
		}

		$code = trim( (string) ( $data['account_code'] ?? '' ) );
		if ( ! in_array( $code, self::PAYABLE_ACCOUNTS, true ) ) {
			throw new \InvalidArgumentException(
				"Akun '{$code}' tidak bisa dilunasi lewat jalur ini. Pilih Hutang Gaji (2102), Hutang BPJS (2103), atau Hutang PPh 21 (2104)."
			);
		}
		$account = $this->journal->getAccountByCode( $code );
		if ( $account === null ) {
			throw new \InvalidArgumentException( "Akun hutang '{$code}' tidak dikenal." );
		}
		if ( ( $account['type'] ?? '' ) !== 'liability' ) {
			throw new \InvalidArgumentException( "Akun '{$code}' ({$account['name']}) bukan akun hutang." );
		}
		if ( (int) ( $account['is_active'] ?? 1 ) !== 1 ) {
			throw new \InvalidArgumentException( "Akun hutang '{$code}' tidak aktif." );
		}

		$amount_raw = $data['amount'] ?? null;
		if ( ! is_int( $amount_raw ) && ! ( is_string( $amount_raw ) && preg_match( '/^-?\d+$/', $amount_raw ) ) ) {
			throw new \InvalidArgumentException( 'Jumlah pembayaran harus bilangan bulat Rupiah.' );
		}
		$amount = (int) $amount_raw;
		if ( $amount <= 0 ) {
			throw new \InvalidArgumentException( 'Jumlah pembayaran harus lebih dari nol.' );
		}

		$source = (string) ( $data['source'] ?? '' );
		if ( ! isset( self::SOURCE_ACCOUNTS[ $source ] ) ) {
			throw new \InvalidArgumentException( "Sumber dana '{$source}' tidak dikenal. Pilih 'kas' atau 'bank'." );
		}

		$description = trim( (string) ( $data['description'] ?? '' ) );
		if ( $description === '' ) {
			throw new \InvalidArgumentException( 'Keterangan pembayaran wajib diisi.' );
		}

		$created_by = (int) ( $data['created_by'] ?? 0 );
		if ( $created_by <= 0 ) {
			throw new \InvalidArgumentException( 'Pencatat pembayaran wajib diisi.' );
		}

		$idem_key = IdempotencyRegistry::normalizeKey( $data['idempotency_key'] ?? null );

		// ── Tulis dalam transaksi: kunci akun, cek sisa, posting. ──
		Transaction::begin( $this->wpdb );
		try {
			// T-09 (0.17.26): klaim kunci idempotensi dulu — submit
			// dobel (klik dua kali / retry) mengembalikan jurnal
			// asal, bukan membayar hutang yang sama dua kali.
			$registry = new IdempotencyRegistry( $this->wpdb );
			if ( $idem_key !== null ) {
				$existing_id = $registry->claim( 'payable_payment', $idem_key, $created_by );
				if ( $existing_id !== null ) {
					$existing = $this->journal->getJournal( $existing_id );
					if ( $existing !== null ) {
						$existing['lines'] = $this->journal->getLines( $existing_id );
						Transaction::commit( $this->wpdb );
						return $existing;
					}
				}
			}

			// Kunci baris akun hutang agar cek sisa + posting atomik
			// terhadap pembayaran bersamaan atas akun yang sama.
			$this->wpdb->get_row(
				$this->wpdb->prepare(
					"SELECT id FROM {$this->t_accounts} WHERE id = %d FOR UPDATE",
					(int) $account['id']
				),
				ARRAY_A
			);

			$outstanding = $this->outstandingFor( (int) $account['id'] );
			if ( $amount > $outstanding ) {
				throw new \InvalidArgumentException(
					"Pembayaran " . MoneyFormat::rupiah( $amount )
					. " melebihi sisa {$account['name']} ({$code}) sebesar "
					. MoneyFormat::rupiah( max( 0, $outstanding ) ) . '.'
				);
			}

			$ref_id = (int) preg_replace( '/\D+/', '', $this->numbering->generate( 'payable_payment' ) );
			if ( $ref_id <= 0 ) {
				throw new \RuntimeException( 'Gagal mengalokasikan nomor referensi pembayaran hutang.' );
			}

			$journal = $this->journal->post( self::REF_TYPE, $ref_id, $date, [
				[ 'account_code' => $code, 'debit' => $amount, 'credit' => 0 ],
				[ 'account_code' => self::SOURCE_ACCOUNTS[ $source ], 'debit' => 0, 'credit' => $amount ],
			], $description, $created_by );

			AuditLogger::log(
				'payable_payment',
				'sb_journals',
				(string) $journal['id'],
				[],
				[
					'journal_no'        => $journal['journal_no'],
					'account_code'      => $code,
					'account_name'      => (string) $account['name'],
					'amount'            => $amount,
					'source'            => $source,
					'outstanding_after' => $outstanding - $amount,
				]
			);

			if ( $idem_key !== null ) {
				$registry->complete( 'payable_payment', $idem_key, (int) $journal['id'] );
			}

			ChangeLog::note( 'accounting', "Pembayaran {$account['name']}: {$description} — " . MoneyFormat::rupiah( $amount ) . '.' );
			DataVersion::bump( 'accounting' );
			Transaction::commit( $this->wpdb );
			return $journal;

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	/**
	 * Daftar jurnal pembayaran hutang, terbaru dulu.
	 */
	public function listPayments( int $limit = 100 ): array {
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
