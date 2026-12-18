<?php
namespace SagaraBaja\Modules\Accounting\Services;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * ReportService — laporan keuangan (Slice D akuntansi).
 *
 * SEMUA angka di sini diturunkan dari sb_journal_lines + sb_journals
 * saja — tidak ada tabel saldo atau ringkasan tersimpan. Agregasi
 * dilakukan di SQL (GROUP BY akun / ref_type, SEDANG Tema 8
 * 0.17.36) — laporan tidak lagi menarik semua baris jurnal ke PHP,
 * jadi biayanya tidak tumbuh sebanding jumlah jurnal.
 *
 * Konvensi tanda (saldo mentah akun = Σdebit − Σcredit):
 * - Akun normal-debit (asset, expense): jumlah laporan = saldo mentah.
 * - Akun normal-kredit (liability, equity, revenue): jumlah laporan =
 *   −saldo mentah (kredit positif).
 *
 * Neraca selalu balance selama jurnal-jurnalnya balance: total aset =
 * hutang + modal + laba berjalan, karena Σ saldo mentah semua akun = 0.
 * Laba berjalan dihitung dari SEMUA jurnal s.d. tanggal neraca —
 * termasuk jurnal penutup. Sesudah penutupan, akun revenue/expense
 * bersih nol dan labanya sudah pindah ke Laba Ditahan (3102), jadi
 * laba berjalan menjadi 0 dan tidak terhitung dobel.
 */
class ReportService {

	private \wpdb $wpdb;
	private JournalService $journal;
	private PeriodService $periods;

	private string $t_journals;
	private string $t_lines;

	public function __construct( \wpdb $wpdb, JournalService $journal, PeriodService $periods ) {
		$this->wpdb    = $wpdb;
		$this->journal = $journal;
		$this->periods = $periods;
		$this->t_journals = $wpdb->prefix . 'sb_journals';
		$this->t_lines    = $wpdb->prefix . 'sb_journal_lines';
	}

	// ── Laporan Laba Rugi ────────────────────────────────────────────────────

	/**
	 * Laba rugi untuk jurnal bertanggal $from s.d. $to (inklusif).
	 *
	 * @return array{
	 *     from: string, to: string,
	 *     revenues: array<int, array{account: array, amount: int}>,
	 *     total_revenue: int,
	 *     total_cogs: int,
	 *     gross_profit: int,
	 *     expenses: array<int, array{account: array, amount: int}>,
	 *     total_expense: int,
	 *     net_profit: int
	 * }
	 */
	public function incomeStatement( string $from, string $to ): array {
		$from = substr( $from, 0, 10 );
		$to   = substr( $to, 0, 10 );
		// T-05 (0.17.24): jurnal penutup (period_close) dikecualikan
		// — jurnal itu menolkan akun pendapatan/beban ke Laba
		// Ditahan pada tanggal period_end, jadi laba rugi periode
		// yang sudah ditutup tampil nol bila ikut teragregasi.
		// Neraca tetap memasukkannya (labanya sudah di ekuitas).
		$agg  = $this->aggregateByAccount( $from, $to, [ 'period_close' ] );

		$revenues       = [];
		$total_revenue  = 0;
		$expenses       = [];
		$total_expense  = 0;
		foreach ( $this->journal->listAccounts() as $account ) {
			$raw = $agg[ (int) $account['id'] ] ?? 0;
			if ( $account['type'] === 'revenue' ) {
				$amount = -$raw; // kredit positif
				if ( $amount !== 0 ) {
					$revenues[]     = [ 'account' => $account, 'amount' => $amount ];
					$total_revenue += $amount;
				}
			} elseif ( $account['type'] === 'expense' ) {
				$amount = $raw; // debit positif
				if ( $amount !== 0 ) {
					$expenses[]     = [ 'account' => $account, 'amount' => $amount ];
					$total_expense += $amount;
				}
			}
		}

		// 0.17.11 Gel.2 (S4): laba kotor = pendapatan − harga pokok
		// penjualan (akun 5101, bagian dari total beban di atas).
		$total_cogs = 0;
		$cogs_account = $this->journal->getAccountByCode( '5101' );
		if ( $cogs_account !== null ) {
			$total_cogs = $agg[ (int) $cogs_account['id'] ] ?? 0;
		}

		// B7 (uji staging 18 Des 2026): penyajian lama menampilkan
		// HPP dua kali — sekali dikurangkan ke laba kotor, lalu
		// muncul lagi di daftar Beban + Total Beban — sehingga
		// pembaca mengurangkannya dua kali. Beban operasional =
		// semua beban SELAIN HPP; laba bersih = laba kotor − beban
		// operasional (sama persis dengan pendapatan − total beban).
		$operating_expenses = array_values( array_filter(
			$expenses,
			static fn( array $e ): bool => (string) ( $e['account']['code'] ?? '' ) !== '5101'
		) );
		$total_operating_expense = $total_expense - $total_cogs;

		return [
			'from'                    => $from,
			'to'                      => $to,
			'revenues'                => $revenues,
			'total_revenue'           => $total_revenue,
			'total_cogs'              => $total_cogs,
			'gross_profit'            => $total_revenue - $total_cogs,
			'expenses'                => $expenses,
			'total_expense'           => $total_expense,
			'operating_expenses'      => $operating_expenses,
			'total_operating_expense' => $total_operating_expense,
			'net_profit'              => $total_revenue - $total_expense,
		];
	}

	// ── Neraca ───────────────────────────────────────────────────────────────

	/**
	 * Neraca per tanggal $as_of: semua jurnal bertanggal <= $as_of.
	 *
	 * @return array{
	 *     as_of: string,
	 *     assets: array<int, array{account: array, amount: int}>,
	 *     total_assets: int,
	 *     liabilities: array<int, array{account: array, amount: int}>,
	 *     total_liabilities: int,
	 *     equities: array<int, array{account: array, amount: int}>,
	 *     current_earnings: int,
	 *     total_equity: int,
	 *     balanced: bool
	 * }
	 */
	public function balanceSheet( string $as_of ): array {
		$as_of = substr( $as_of, 0, 10 );
		$agg   = $this->aggregateByAccount( null, $as_of );

		$assets           = [];
		$total_assets     = 0;
		$liabilities      = [];
		$total_liabilities = 0;
		$equities         = [];
		$total_equity_acc = 0;
		$revenue_net      = 0; // kredit positif
		$expense_net      = 0; // debit positif
		foreach ( $this->journal->listAccounts() as $account ) {
			$raw = $agg[ (int) $account['id'] ] ?? 0;
			switch ( $account['type'] ) {
				case 'asset':
					$assets[]      = [ 'account' => $account, 'amount' => $raw ];
					$total_assets += $raw;
					break;
				case 'liability':
					$amount            = -$raw;
					$liabilities[]     = [ 'account' => $account, 'amount' => $amount ];
					$total_liabilities += $amount;
					break;
				case 'equity':
					$amount           = -$raw;
					$equities[]       = [ 'account' => $account, 'amount' => $amount ];
					$total_equity_acc += $amount;
					break;
				case 'revenue':
					$revenue_net += -$raw;
					break;
				case 'expense':
					$expense_net += $raw;
					break;
			}
		}

		$current_earnings = $revenue_net - $expense_net;
		$total_equity     = $total_equity_acc + $current_earnings;

		return [
			'as_of'             => $as_of,
			'assets'            => $assets,
			'total_assets'      => $total_assets,
			'liabilities'       => $liabilities,
			'total_liabilities' => $total_liabilities,
			'equities'          => $equities,
			'current_earnings'  => $current_earnings,
			'total_equity'      => $total_equity,
			'balanced'          => $total_assets === $total_liabilities + $total_equity,
		];
	}

	// ── Arus Kas ─────────────────────────────────────────────────────────────

	/**
	 * Arus kas: mutasi akun Kas (1101) + Bank (1102) pada rentang
	 * $from s.d. $to (inklusif), dikelompokkan per ref_type jurnal.
	 * Grup terurut alfabetis per ref_type agar deterministik.
	 *
	 * @return array{
	 *     from: string, to: string,
	 *     groups: array<int, array{ref_type: string, inflow: int, outflow: int, net: int}>,
	 *     opening_balance: int, total_in: int, total_out: int,
	 *     net: int, closing_balance: int
	 * }
	 */
	public function cashFlow( string $from, string $to ): array {
		$from = substr( $from, 0, 10 );
		$to   = substr( $to, 0, 10 );

		$cash_ids = [];
		foreach ( [ CashBankService::CODE_KAS, CashBankService::CODE_BANK ] as $code ) {
			$account = $this->journal->getAccountByCode( $code );
			if ( $account !== null ) {
				$cash_ids[ (int) $account['id'] ] = true;
			}
		}

		// Saldo awal: saldo Kas+Bank sebelum $from, lewat saldo periode
		// (from_exclusive = null, to_inclusive = sehari sebelum $from).
		$day_before      = ( new \DateTimeImmutable( $from ) )->modify( '-1 day' )->format( 'Y-m-d' );
		$opening_balance = 0;
		foreach ( array_keys( $cash_ids ) as $account_id ) {
			$opening_balance += $this->periods->accountPeriodBalance( $account_id, null, $day_before );
		}

		$groups    = [];
		$total_in  = 0;
		$total_out = 0;
		// SEDANG Tema 8 (0.17.36): agregasi per ref_type di SQL,
		// hanya baris Kas/Bank — bukan semua baris jurnal ke PHP.
		if ( $cash_ids !== [] ) {
			$ids_sql = implode( ',', array_map( 'intval', array_keys( $cash_ids ) ) );
			$rows    = (array) $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT j.ref_type AS ref_type, COALESCE(SUM(l.debit), 0) AS inflow, COALESCE(SUM(l.credit), 0) AS outflow "
					. "FROM {$this->t_lines} l INNER JOIN {$this->t_journals} j ON j.id = l.journal_id "
					. "WHERE l.account_id IN ({$ids_sql}) AND j.journal_date >= %s AND j.journal_date <= %s "
					. "GROUP BY j.ref_type",
					$from,
					$to
				),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$ref_type = (string) $row['ref_type'];
				$inflow   = (int) $row['inflow'];
				$outflow  = (int) $row['outflow'];
				$groups[ $ref_type ] = [ 'ref_type' => $ref_type, 'inflow' => $inflow, 'outflow' => $outflow, 'net' => $inflow - $outflow ];
				$total_in  += $inflow;
				$total_out += $outflow;
			}
		}
		ksort( $groups, SORT_STRING );

		$net = $total_in - $total_out;
		return [
			'from'            => $from,
			'to'              => $to,
			'groups'          => array_values( $groups ),
			'opening_balance' => $opening_balance,
			'total_in'        => $total_in,
			'total_out'       => $total_out,
			'net'             => $net,
			'closing_balance' => $opening_balance + $net,
		];
	}

	// ── Buku Besar ───────────────────────────────────────────────────────────

	/**
	 * Buku besar satu akun — delegasi ke CashBankService::getLedger()
	 * (query dan saldo berjalannya tidak diduplikasi di sini).
	 *
	 * @return array<int, array>
	 */
	public function generalLedger( int $account_id, ?string $from = null, ?string $to = null ): array {
		$cash_bank = new CashBankService( $this->wpdb, $this->journal );
		return $cash_bank->getLedger( $account_id, $from, $to );
	}

	// ── Helper Privat ────────────────────────────────────────────────────────

	/**
	 * Saldo mentah (Σdebit − Σcredit) per account_id, diagregasi
	 * di SQL (GROUP BY) — SEDANG Tema 8 (0.17.36).
	 *
	 * @param string[] $exclude_ref_types ref_type jurnal yang
	 *                                    dikecualikan dari agregasi.
	 * @return array<int, int> account_id => saldo mentah
	 */
	private function aggregateByAccount( ?string $from, ?string $to, array $exclude_ref_types = [] ): array {
		$sql = "SELECT l.account_id AS account_id, "
			. "COALESCE(SUM(l.debit), 0) - COALESCE(SUM(l.credit), 0) AS balance "
			. "FROM {$this->t_lines} l "
			. "INNER JOIN {$this->t_journals} j ON j.id = l.journal_id "
			. "WHERE 1 = 1";
		$args = [];
		if ( $from !== null && $from !== '' ) {
			$sql   .= " AND j.journal_date >= %s";
			$args[] = substr( $from, 0, 10 );
		}
		if ( $to !== null && $to !== '' ) {
			$sql   .= " AND j.journal_date <= %s";
			$args[] = substr( $to, 0, 10 );
		}
		foreach ( $exclude_ref_types as $ref_type ) {
			$sql   .= " AND j.ref_type <> %s";
			$args[] = (string) $ref_type;
		}
		$sql .= " GROUP BY l.account_id";

		$agg = [];
		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare( $sql, ...$args ),
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			$agg[ (int) $row['account_id'] ] = (int) $row['balance'];
		}
		return $agg;
	}

}
