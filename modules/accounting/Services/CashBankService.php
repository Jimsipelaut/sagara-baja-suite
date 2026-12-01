<?php
namespace SagaraBaja\Modules\Accounting\Services;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * CashBankService — Kas & Bank (Slice B akuntansi).
 *
 * Inti perbaikan C-11: saldo Kas dan Bank adalah SALDO TURUNAN — selalu
 * dihitung dari baris jurnal (Σdebit − Σcredit lewat
 * JournalService::accountBalance()). TIDAK ada tabel/kolom saldo terpisah
 * dan TIDAK ada pengurang manual, jadi saldo tidak mungkin menyimpang
 * dari jurnal: setiap pembayaran hutang tunai, penerimaan penjualan, dan
 * biaya operasional yang terjurnal otomatis tercermin di sini.
 *
 * Akun kas/bank adalah akun bagan akun berkode '1101' (Kas) dan
 * '1102' (Bank) dari seed Migration_008.
 */
class CashBankService {

	public const CODE_KAS  = '1101';
	public const CODE_BANK = '1102';

	private \wpdb $wpdb;
	private JournalService $journal;

	private string $t_journals;
	private string $t_lines;

	public function __construct( \wpdb $wpdb, JournalService $journal ) {
		$this->wpdb     = $wpdb;
		$this->journal  = $journal;
		$this->t_journals = $wpdb->prefix . 'sb_journals';
		$this->t_lines    = $wpdb->prefix . 'sb_journal_lines';
	}

	/**
	 * Kode akun yang dianggap kas/bank, terurut Kas lalu Bank.
	 *
	 * @return array<int, string>
	 */
	public function cashBankCodes(): array {
		return [ self::CODE_KAS, self::CODE_BANK ];
	}

	/**
	 * Saldo terkini Kas dan Bank, murni turunan baris jurnal.
	 *
	 * @return array<int, array{account: array, balance: int}>
	 *         Satu entri per akun kas/bank yang ada di bagan akun.
	 */
	public function getBalances(): array {
		$balances = [];
		foreach ( $this->cashBankCodes() as $code ) {
			$account = $this->journal->getAccountByCode( $code );
			if ( $account === null ) {
				continue;
			}
			$balances[] = [
				'account' => $account,
				'balance' => $this->journal->accountBalance( (int) $account['id'] ),
			];
		}
		return $balances;
	}

	/**
	 * Mutasi (buku besar) satu akun: seluruh baris jurnal akun ini, urut
	 * kronologis (tanggal jurnal, id jurnal, id baris), masing-masing
	 * ditambah 'running_balance' — saldo berjalan kumulatif (debit−kredit)
	 * sampai baris itu, dihitung atas baris-baris yang dikembalikan
	 * (jadi bila rentang tanggal disaring, saldo berjalan mulai dari awal
	 * rentang itu; saldo akhir rentang penuh selalu sama dengan
	 * JournalService::accountBalance()).
	 *
	 * Filter $from/$to bersifat inklusif pada journal_date (Y-m-d).
	 *
	 * @return array<int, array>
	 */
	public function getLedger( int $account_id, ?string $from = null, ?string $to = null ): array {
		$sql = "SELECT l.id AS line_id, l.journal_id AS journal_id, l.account_id AS account_id, "
			. "l.debit AS debit, l.credit AS credit, "
			. "j.journal_date AS journal_date, j.journal_no AS journal_no, "
			. "j.description AS description, j.ref_type AS ref_type "
			. "FROM {$this->t_lines} l "
			. "INNER JOIN {$this->t_journals} j ON j.id = l.journal_id "
			. "WHERE l.account_id = %d";
		$args = [ $account_id ];
		if ( $from !== null && $from !== '' ) {
			$sql   .= " AND j.journal_date >= %s";
			$args[] = substr( $from, 0, 10 );
		}
		if ( $to !== null && $to !== '' ) {
			$sql   .= " AND j.journal_date <= %s";
			$args[] = substr( $to, 0, 10 );
		}
		$sql .= " ORDER BY j.journal_date ASC, j.id ASC, l.id ASC";

		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare( $sql, ...$args ),
			ARRAY_A
		);

		$running = 0;
		foreach ( $rows as $i => $row ) {
			$running += (int) $row['debit'] - (int) $row['credit'];
			$rows[ $i ]['running_balance'] = $running;
		}
		return $rows;
	}
}
