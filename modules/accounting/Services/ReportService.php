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

	/**
	 * 0.17.81: laba per barang (qty, penjualan, HPP, laba) dari baris
	 * penjualan lunas pada rentang tanggal jual, revenue bersih
	 * diskon dokumen; retur 'selesai' diakui pada TANGGAL RETUR
	 * (S10, konsisten jurnal/rekap kasir) — penjualan asal tetap
	 * tampil utuh pada tanggal jualnya (termasuk penjualan yang
	 * kini 'diretur' penuh), pengurangannya tampil pada tanggal
	 * retur. Filter grade dinilai per barang: barang diretur dan
	 * barang pengganti yang beda grade masing-masing ikut/tidak
	 * menurut grade-nya sendiri (S9).
	 * HPP memakai modal produk saat ini (satu modal per barang
	 * 0.17.90: cost_price, cadangan avg_cost data lama — sama
	 * seperti unitCostForCogs) karena HPP historis per baris
	 * tidak tersimpan.
	 *
	 * @param float|string|null $grade null/'' semua, 'none', atau mm.
	 * @return array<int, array{product_id:int,name:string,sku:string,thickness_mm:?float,qty:float,revenue:int,cogs:int,profit:int}>
	 */
	public function productProfit( string $from, string $to, $grade = null ): array {
		$from = substr( $from, 0, 10 ); $to = substr( $to, 0, 10 );
		$where = ''; $args = [ $from, $to ];
		if ( $grade === 'none' ) { $where = ' AND p.thickness_mm IS NULL'; }
		elseif ( $grade !== null && $grade !== '' ) { $where = ' AND p.thickness_mm = %f'; $args[] = round( (float) $grade, 1 ); }
		// Audit sisa HPP per barang + S9/S10 kelompok B:
		// - hanya penjualan LUNAS/DIRETUR (antrean terbit/kasbon
		//   belum uang masuk tidak dihitung laba; diretur penuh
		//   dulu lunas sehingga penjualan asalnya tetap diakui),
		// - revenue sesudah alokasi diskon dokumen ASAL
		//   (proporsional eksak per penjualan; diskon asal
		//   direkonstruksi dari grand kini + refund selesai,
		//   karena header menyusut sesudah refund),
		// - retur selesai dikurangkan pada tanggal retur
		//   (qty/revenue; HPP hanya berkurang untuk barang baik
		//   yang kembali ke stok), pengganti retur tukar
		//   ditambahkan sebagai penjualan barang pengganti pada
		//   tanggal retur yang sama.
		// K2 (0.17.95): HPP satuan non-dasar dikonversi ke satuan
		// dasar dulu (1 ikat 25 batang = 25x modal batang).
		$rows = (array) $this->wpdb->get_results( $this->wpdb->prepare(
			"SELECT s.id AS sale_id, s.subtotal AS doc_subtotal, s.discount_amount AS doc_discount, "
			. "s.grand_total AS doc_grand, COALESCE(s.tax_amount, 0) AS doc_tax, "
			. "(SELECT COALESCE(SUM(r.total_amount), 0) FROM {$this->wpdb->prefix}sb_sale_returns r "
			. "WHERE r.sale_id = s.id AND r.status = 'selesai' AND COALESCE(r.return_type, 'refund') <> 'tukar') AS refund_total, "
			. "(SELECT COALESCE(SUM(i2.line_total), 0) FROM {$this->wpdb->prefix}sb_sale_items i2 WHERE i2.sale_id = s.id) AS full_line_sum, "
			. "p.id AS product_id, p.name AS name, p.sku AS sku, p.thickness_mm AS thickness_mm, "
			. "p.base_unit_id AS base_unit_id, i.unit_id AS unit_id, i.qty AS qty, i.line_total AS revenue, "
			. "COALESCE(NULLIF(p.cost_price, 0), p.avg_cost, p.last_purchase_cost, 0) AS unit_cost "
			. "FROM {$this->wpdb->prefix}sb_sale_items i "
			. "INNER JOIN {$this->wpdb->prefix}sb_sales s ON s.id = i.sale_id "
			. "INNER JOIN {$this->wpdb->prefix}sb_products p ON p.id = i.product_id "
			. "WHERE s.status IN ('lunas', 'diretur') AND s.sale_date >= %s AND s.sale_date <= %s{$where}",
			...$args ), ARRAY_A );
		$conversion = new \SagaraBaja\Modules\Inventory\Services\UnitConversionService( $this->wpdb );
		$base_qty_of = static function ( float $qty, int $unit_id, int $base_id, int $pid ) use ( $conversion ): float {
			if ( $qty > 0 && $unit_id > 0 && $base_id > 0 && $unit_id !== $base_id ) {
				try {
					return $conversion->convert( $qty, $unit_id, $base_id, $pid );
				} catch ( \InvalidArgumentException $e ) {
					return $qty;
				}
			}
			return $qty;
		};
		// Alokasi diskon dokumen per penjualan (largest remainder).
		$by_sale = [];
		foreach ( $rows as $idx => $r ) {
			$by_sale[ (int) ( $r['sale_id'] ?? 0 ) ][] = $idx;
		}
		$net_revenue = [];
		foreach ( $by_sale as $idxs ) {
			$first = $rows[ $idxs[0] ];
			$subtotal = (int) ( $first['doc_subtotal'] ?? 0 );
			// Subtotal dokumen bisa sudah berkurang retur sebagian;
			// basis alokasi adalah jumlah line_total baris ini.
			$line_sum = 0;
			foreach ( $idxs as $idx ) {
				$line_sum += max( 0, (int) round( (float) $rows[ $idx ]['revenue'] ) );
			}
			$basis = $line_sum > 0 ? $line_sum : $subtotal;
			// Diskon dokumen ASAL (S10): header menyusut sesudah
			// refund (subtotal + diskon + grand berkurang), jadi
			// nominal kini bukan diskon asal — apalagi retur penuh
			// membuat header nol dan rasio hilang. Rekonstruksi:
			// grand asal = grand kini + refund selesai; diskon
			// asal = jumlah line_total asal + pajak − grand asal.
			// Filter grade: jatah diskon proporsional terhadap
			// basis baris yang tersaring.
			$full_basis = (int) ( $first['full_line_sum'] ?? 0 );
			if ( $full_basis > 0 && isset( $first['doc_grand'] ) ) {
				$original_grand = (int) $first['doc_grand'] + (int) ( $first['refund_total'] ?? 0 );
				$original_disc = max( 0, min( $full_basis, $full_basis + (int) ( $first['doc_tax'] ?? 0 ) - $original_grand ) );
				$disc = min( max( 0, $basis ), (int) round( $basis * $original_disc / $full_basis ) );
			} else {
				$doc_disc = max( 0, (int) ( $first['doc_discount'] ?? 0 ) );
				$disc = $subtotal > 0
					? min( max( 0, $basis ), (int) round( $basis * $doc_disc / $subtotal ) )
					: min( $doc_disc, max( 0, $basis ) );
			}
			$shares = [];
			$allocated = 0;
			$remainders = [];
			foreach ( $idxs as $idx ) {
				$line = max( 0, (int) round( (float) $rows[ $idx ]['revenue'] ) );
				$num = $basis > 0 ? $disc * $line : 0;
				$shares[ $idx ] = $basis > 0 ? intdiv( $num, $basis ) : 0;
				$remainders[ $idx ] = $basis > 0 ? $num % $basis : 0;
				$allocated += $shares[ $idx ];
			}
			$order = $idxs;
			usort( $order, static fn( $a, $b ) => $remainders[ $b ] <=> $remainders[ $a ] );
			foreach ( $order as $idx ) {
				if ( $allocated >= $disc ) {
					break;
				}
				if ( $shares[ $idx ] < max( 0, (int) round( (float) $rows[ $idx ]['revenue'] ) ) ) {
					$shares[ $idx ]++;
					$allocated++;
				}
			}
			foreach ( $idxs as $idx ) {
				$net_revenue[ $idx ] = (int) round( (float) $rows[ $idx ]['revenue'] ) - ( $shares[ $idx ] ?? 0 );
			}
		}
		$grouped = [];
		$add = static function ( array $r, float $base_qty, int $revenue, int $sign ) use ( &$grouped ): void {
			$pid = (int) $r['product_id'];
			if ( ! isset( $grouped[ $pid ] ) ) {
				$grouped[ $pid ] = [
					'product_id' => $pid,
					'name' => (string) ( $r['name'] ?? '' ),
					'sku' => (string) ( $r['sku'] ?? '' ),
					'thickness_mm' => ( $r['thickness_mm'] ?? null ) === null || ( $r['thickness_mm'] ?? '' ) === '' ? null : (float) $r['thickness_mm'],
					'qty' => 0.0, 'revenue' => 0, 'cogs' => 0,
				];
			}
			$grouped[ $pid ]['qty'] += $sign * $base_qty;
			$grouped[ $pid ]['revenue'] += $sign * $revenue;
			$grouped[ $pid ]['cogs'] += $sign * (int) round( $base_qty * (float) ( $r['unit_cost'] ?? 0 ) );
		};
		foreach ( $rows as $idx => $r ) {
			$base_qty = $base_qty_of( (float) $r['qty'], (int) ( $r['unit_id'] ?? 0 ), (int) ( $r['base_unit_id'] ?? 0 ), (int) $r['product_id'] );
			$add( $r, $base_qty, $net_revenue[ $idx ] ?? (int) round( (float) $r['revenue'] ), 1 );
		}
		// Retur selesai diakui pada TANGGAL RETUR (S10), bukan
		// tanggal jual. Tanpa filter grade di SQL (S9): grade
		// barang diretur dan grade pengganti dinilai terpisah di
		// PHP, jadi pengganti beda grade tetap ikut filternya.
		$return_args = [ $from, $to ];
		$return_rows = (array) $this->wpdb->get_results( $this->wpdb->prepare(
			"SELECT r.id AS return_id, r.return_type AS return_type, r.replacement_json AS replacement_json, r.return_date AS return_date, "
			. "p.id AS product_id, p.name AS name, p.sku AS sku, p.thickness_mm AS thickness_mm, "
			. "p.base_unit_id AS base_unit_id, ri.unit_id AS unit_id, ri.qty AS qty, ri.line_total AS revenue, "
			. "ri.condition AS condition, "
			. "COALESCE(NULLIF(p.cost_price, 0), p.avg_cost, p.last_purchase_cost, 0) AS unit_cost "
			. "FROM {$this->wpdb->prefix}sb_sale_return_items ri "
			. "INNER JOIN {$this->wpdb->prefix}sb_sale_returns r ON r.id = ri.return_id "
			. "INNER JOIN {$this->wpdb->prefix}sb_sales s ON s.id = r.sale_id "
			. "INNER JOIN {$this->wpdb->prefix}sb_products p ON p.id = ri.product_id "
			. "WHERE r.status = 'selesai' AND s.status IN ('lunas', 'diretur') AND r.return_date >= %s AND r.return_date <= %s",
			...$return_args ), ARRAY_A );
		$grade_matches = static function ( $thickness ) use ( $grade ): bool {
			if ( $grade === null || $grade === '' ) {
				return true;
			}
			if ( $grade === 'none' ) {
				return $thickness === null || $thickness === '';
			}
			return $thickness !== null && $thickness !== ''
				&& abs( (float) $thickness - round( (float) $grade, 1 ) ) <= 0.001;
		};
		$seen_exchange = [];
		foreach ( $return_rows as $r ) {
			// S9: barang diretur hanya mengurangi baris grade-nya
			// sendiri; pengganti di bawah dinilai terpisah.
			if ( $grade_matches( $r['thickness_mm'] ?? null ) ) {
				$base_qty = $base_qty_of( (float) $r['qty'], (int) ( $r['unit_id'] ?? 0 ), (int) ( $r['base_unit_id'] ?? 0 ), (int) $r['product_id'] );
				// Qty + revenue selalu berkurang; HPP hanya berkurang
				// bila barang baik kembali ke stok (rusak tetap beban).
				$pid = (int) $r['product_id'];
				if ( ! isset( $grouped[ $pid ] ) ) {
					$add( $r, 0.0, 0, 1 );
				}
				$grouped[ $pid ]['qty'] -= $base_qty;
				$grouped[ $pid ]['revenue'] -= (int) round( (float) $r['revenue'] );
				if ( ( $r['condition'] ?? 'baik' ) === 'baik' ) {
					$grouped[ $pid ]['cogs'] -= (int) round( $base_qty * (float) ( $r['unit_cost'] ?? 0 ) );
				}
			}
			// Pengganti retur tukar: barang pengganti terjual
			// senilai line_total penggantinya (sekali per retur),
			// dibaca toleran format lama + snapshot, fallback
			// master; grade pengganti dinilai sendiri (S9).
			$return_id = (int) ( $r['return_id'] ?? 0 );
			if ( ( $r['return_type'] ?? '' ) === 'tukar' && $return_id > 0 && ! isset( $seen_exchange[ $return_id ] ) ) {
				$seen_exchange[ $return_id ] = true;
				$replacements = \SagaraBaja\Modules\Sales\Services\ReturnDocumentItems::replacementsForReturn(
					[ 'replacement_json' => $r['replacement_json'] ?? null ],
					$this->wpdb
				);
				foreach ( $replacements as $repl ) {
					if ( ! $grade_matches( $repl['product_thickness_mm'] ?? null ) ) {
						continue;
					}
					$repl_row = [
						'product_id' => (int) $repl['product_id'],
						'name' => (string) ( $repl['product_name'] ?? ( 'Produk #' . (int) $repl['product_id'] ) ),
						'sku' => (string) ( $repl['product_sku'] ?? '' ),
						'thickness_mm' => $repl['product_thickness_mm'] ?? null,
						'unit_cost' => (float) ( $repl['cost_price'] ?? 0 ),
					];
					$repl_base_qty = $base_qty_of(
						(float) $repl['qty'],
						(int) $repl['unit_id'],
						(int) $repl['base_unit_id'],
						(int) $repl['product_id']
					);
					$add( $repl_row, $repl_base_qty, (int) $repl['line_total'], 1 );
				}
			}
		}
		$out = [];
		foreach ( $grouped as $g ) {
			$g['qty'] = round( $g['qty'], 4 );
			$g['profit'] = $g['revenue'] - $g['cogs'];
			$out[] = $g;
		}
		usort( $out, static fn( array $a, array $b ): int => $b['revenue'] <=> $a['revenue'] );
		return $out;
	}

	/** Opsi grade/ketebalan yang ada di master barang. @return float[] */
	public function gradeOptions(): array {
		$rows = (array) $this->wpdb->get_results(
			"SELECT DISTINCT thickness_mm FROM {$this->wpdb->prefix}sb_products WHERE thickness_mm IS NOT NULL ORDER BY thickness_mm ASC", ARRAY_A );
		return array_map( static fn( array $r ): float => (float) $r['thickness_mm'], $rows );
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
