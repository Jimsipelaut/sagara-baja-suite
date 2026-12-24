<?php
namespace SagaraBaja\Tests\Accounting;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_009_PeriodClose;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\ExpenseService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PeriodService;
use SagaraBaja\Modules\Accounting\Services\ReportService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Purchasing\Services\GoodsReceiptService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Purchasing\Services\SupplierPaymentService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * ReportServiceTest — Slice D akuntansi (laporan keuangan).
 *
 * SATU skenario terpadu dibangun lewat service asli, semua bertanggal
 * hari ini (dokumen penerimaan/pembayaran memakai current_time, jadi
 * penjualan dan biaya disamakan ke hari ini juga — satu periode):
 *   1. Terima barang 9 × Rp 50.000 = Rp 450.000 (GoodsReceiptService)
 *      → Dr Persediaan / Cr Hutang Usaha 450.000.
 *   2. Bayar hutang tunai Rp 200.000 (SupplierPaymentService)
 *      → Dr Hutang Usaha / Cr Kas 200.000.
 *   3. Penjualan terbit 20 × Rp 50.000 = Rp 1.000.000 (SaleService)
 *      → Dr Piutang / Cr Penjualan 1.000.000, ditambah jurnal HPP
 *      (0.17.11 Gel.2: 20 × harga pokok rata-rata 50.000 = 1.000.000)
 *      → Dr HPP 5101 / Cr Persediaan 1.000.000.
 *   4. Terima pembayaran tunai Rp 600.000 (SaleService::addPayment)
 *      → Dr Kas / Cr Piutang 600.000, lalu kasbon sah Rp 400.000
 *      menutup sisa (0.17.89: stok + HPP keluar saat itu, piutang
 *      tetap Rp 400.000 sampai uang nyata masuk).
 *   5. Biaya operasional kas Rp 250.000 ke 5103 (ExpenseService)
 *      → Dr Beban Operasional / Cr Kas 250.000.
 *
 * Hasil yang harus terbukti di laporan:
 *   Laba rugi : pendapatan 1.000.000, HPP 1.000.000, laba kotor 0,
 *               beban lain 250.000, total beban 1.250.000, laba −250.000.
 *   Neraca    : balance; Persediaan −550.000 (450.000 GR − 1.000.000
 *               HPP — artefak skenario: stok awal 100 batang tidak
 *               punya nilai jurnal, jadi HPP mengkredit 1104 melebihi
 *               debit GR; lihat catatan di test_balance_sheet),
 *               Piutang 400.000, Kas 150.000 (600−200−250 ribu),
 *               Hutang 250.000, total aset 0 = hutang 250.000 + laba
 *               −250.000.
 *   Arus kas  : sale_payment +600.000, supplier_payment −200.000,
 *               manual_expense −250.000, saldo akhir 150.000, awal 0.
 *   Buku besar Kas: 3 baris, saldo berjalan akhir = saldo Kas 150.000.
 *   Sesudah tutup periode: neraca tetap balance, laba berjalan 0,
 *   Laba Ditahan −250.000.
 */
class ReportServiceTest {
	private NumberingService $numbering;
	private JournalService $journal;
	private PeriodService $periods;
	private ReportService $reports;
	private ExpenseService $expenses;
	private StockService $stock;
	private SaleService $sale_svc;

	private string $today;
	private string $from;

	public function run(): void {
		$this->setUp();
		$this->buildScenario();

		$this->test_income_statement();
		$this->test_balance_sheet();
		$this->test_cash_flow();
		$this->test_general_ledger();
		$this->test_balance_sheet_after_close();
	}

	// ── Util & skenario ──────────────────────────────────────────────────────

	private function setUp(): void {
		global $wpdb;
		$wpdb->reset();

		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_009_PeriodClose( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$this->numbering = new NumberingService( $wpdb );
		$this->journal   = new JournalService( $wpdb, $this->numbering );
		$this->periods   = new PeriodService( $wpdb, $this->journal );
		$this->reports   = new ReportService( $wpdb, $this->journal, $this->periods );
		$this->expenses  = new ExpenseService( $wpdb, $this->journal );
		$this->stock     = new StockService( $wpdb );

		$this->today = substr( current_time( 'mysql' ), 0, 10 );
		$this->from  = substr( $this->today, 0, 8 ) . '01';

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		// 0.17.0: penjualan wajib berpelanggan — seed satu pelanggan aktif.
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [ 'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji', 'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG-UTAMA', 'name' => 'Gudang Utama' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm', 'base_unit_id' => 1, 'status' => 'active',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [
			'id' => 1, 'code' => 'SUP-001', 'name' => 'PT Krakatau Steel', 'phone' => '021-999', 'is_active' => 1,
		] );
		// Stok awal tanpa jurnal (kartu stok saja) supaya penjualan 20
		// batang terbit — penerimaan 9 batang saja tidak cukup.
		$this->stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/RPT-001', 1, 45000, 'Stok awal testing laporan' );
	}

	private function buildScenario(): void {
		global $wpdb;
		$suppliers = new SupplierRepository( $wpdb );
		$po_svc    = new PurchaseOrderService( $wpdb, $this->numbering, $suppliers );
		$gr_svc    = new GoodsReceiptService( $wpdb, $this->numbering, $this->stock, $po_svc, $this->journal );
		$pay_svc   = new SupplierPaymentService( $wpdb, $this->numbering, $po_svc, $suppliers, $this->journal );
		$this->sale_svc = new SaleService( $wpdb, $this->numbering, $this->stock, $this->journal );

		// 1) Terima barang Rp 450.000.
		$po_id = $po_svc->createDraft( [
			'supplier_id'  => 1,
			'warehouse_id' => 1,
			'po_date'      => $this->today,
			'items'        => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 9, 'unit_cost' => 50000 ],
			],
		] );
		$po_svc->approve( $po_id );
		$items = $po_svc->getItems( $po_id );
		$gr_svc->receive( $po_id, [
			[ 'po_item_id' => (int) $items[0]['id'], 'qty_received' => 9 ],
		], 1 );

		// 2) Bayar hutang tunai Rp 200.000.
		$pay_svc->recordPayment( $po_id, [
			'amount' => 200000, 'method' => 'tunai', 'created_by' => 1,
		] );

		// 3) Penjualan terbit Rp 1.000.000.
		$sale_id = $this->sale_svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => $this->today,
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 20, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$this->sale_svc->publish( $sale_id );

		// 4) Terima pembayaran tunai Rp 600.000 + kasbon sah sisa
		// Rp 400.000 (barang keluar, HPP terjurnal, piutang tetap).
		$this->sale_svc->addPayment( $sale_id, [ 'method' => 'tunai', 'amount' => 600000, 'created_by' => 1 ] );
		$this->sale_svc->addPayment( $sale_id, [ 'method' => 'kasbon', 'amount' => 400000, 'created_by' => 1 ] );

		// 5) Biaya operasional kas Rp 250.000.
		$this->expenses->recordExpense( [
			'date'                 => $this->today,
			'expense_account_code' => '5103',
			'amount'               => 250000,
			'source'               => 'kas',
			'description'          => 'Biaya operasional skenario laporan',
			'created_by'           => 1,
		] );
	}

	private function accountId( string $code ): int {
		$account = $this->journal->getAccountByCode( $code );
		assert( $account !== null, "Akun {$code} harus ada." );
		return (int) $account['id'];
	}

	/** Jumlah satu akun dari daftar entri laporan (null bila tidak tampil). */
	private function entryAmount( array $entries, string $code ): ?int {
		foreach ( $entries as $entry ) {
			if ( ( $entry['account']['code'] ?? '' ) === $code ) {
				return (int) $entry['amount'];
			}
		}
		return null;
	}

	// ── Laba rugi ────────────────────────────────────────────────────────────

	private function test_income_statement(): void {
		$is = $this->reports->incomeStatement( $this->from, $this->today );

		assert( $this->entryAmount( $is['revenues'], '4101' ) === 1000000, 'Pendapatan Penjualan harus 1000000. Dapat: ' . var_export( $this->entryAmount( $is['revenues'], '4101' ), true ) . '.' );
		assert( count( $is['revenues'] ) === 1, 'Hanya akun Penjualan yang boleh tampil di pendapatan.' );
		assert( $is['total_revenue'] === 1000000, 'Total pendapatan harus 1000000.' );
		// 0.17.11 Gel.2: HPP kini terjurnal (20 × 50000) dan tampil di beban.
		assert( $this->entryAmount( $is['expenses'], '5101' ) === 1000000, 'HPP harus 1000000 (20 × harga pokok rata-rata 50000).' );
		assert( $this->entryAmount( $is['expenses'], '5103' ) === 250000, 'Beban Operasional harus 250000.' );
		assert( count( $is['expenses'] ) === 2, 'Beban harus berisi HPP + Beban Operasional.' );
		assert( $is['total_cogs'] === 1000000, 'Total HPP harus 1000000.' );
		assert( $is['gross_profit'] === 0, 'Laba kotor harus 0 (1000000 − 1000000). Dapat: ' . $is['gross_profit'] . '.' );
		assert( $is['total_expense'] === 1250000, 'Total beban harus 1250000 (1000000 HPP + 250000 operasional).' );
		assert( $is['net_profit'] === -250000, 'Laba bersih harus −250000 (1000000 − 1250000). Dapat: ' . $is['net_profit'] . '.' );
		echo "  [PASS] test_income_statement\n";
	}

	// ── Neraca ───────────────────────────────────────────────────────────────

	private function test_balance_sheet(): void {
		$bs = $this->reports->balanceSheet( $this->today );

		assert( $bs['balanced'] === true, 'Neraca skenario harus balance.' );
		// 0.17.11 Gel.2: Persediaan dikredit HPP 1000000, padahal debit
		// GR-nya hanya 450000 — selisih 550000 adalah nilai stok awal
		// 100 batang yang tidak pernah dijurnal (stok awal masuk lewat
		// kartu stok saja, tanpa jurnal nilai). Di pemakaian nyata,
		// stok awal/opname perlu jurnal penyesuaian nilai agar saldo
		// Persediaan tidak negatif; dicatat sebagai batasan di PROGRESS.
		assert( $this->entryAmount( $bs['assets'], '1104' ) === -550000, 'Persediaan harus −550000 (450000 GR − 1000000 HPP). Dapat: ' . var_export( $this->entryAmount( $bs['assets'], '1104' ), true ) . '.' );
		assert( $this->entryAmount( $bs['assets'], '1103' ) === 400000, 'Piutang harus 400000 (1000000 − 600000).' );
		assert( $this->entryAmount( $bs['assets'], '1101' ) === 150000, 'Kas harus 150000 (600000 − 200000 − 250000). Dapat: ' . var_export( $this->entryAmount( $bs['assets'], '1101' ), true ) . '.' );
		assert( $bs['total_assets'] === 0, 'Total aset harus 0 (−550000 + 400000 + 150000).' );
		assert( $this->entryAmount( $bs['liabilities'], '2101' ) === 250000, 'Hutang Usaha harus 250000 (450000 − 200000).' );
		assert( $bs['total_liabilities'] === 250000, 'Total hutang harus 250000.' );
		assert( $bs['current_earnings'] === -250000, 'Laba periode berjalan harus −250000.' );
		assert( $bs['total_equity'] === -250000, 'Total modal harus −250000 (modal akun 0 + laba berjalan −250000).' );
		assert( $bs['total_assets'] === $bs['total_liabilities'] + $bs['total_equity'], 'Aset harus sama dengan hutang + modal.' );
		echo "  [PASS] test_balance_sheet\n";
	}

	// ── Arus kas ─────────────────────────────────────────────────────────────

	private function test_cash_flow(): void {
		$cf = $this->reports->cashFlow( $this->from, $this->today );

		$groups = [];
		foreach ( $cf['groups'] as $group ) {
			$groups[ $group['ref_type'] ] = $group;
		}
		assert( isset( $groups['sale_payment'] ) && $groups['sale_payment']['inflow'] === 600000 && $groups['sale_payment']['outflow'] === 0 && $groups['sale_payment']['net'] === 600000, 'Grup sale_payment harus masuk 600000.' );
		assert( isset( $groups['supplier_payment'] ) && $groups['supplier_payment']['outflow'] === 200000 && $groups['supplier_payment']['inflow'] === 0 && $groups['supplier_payment']['net'] === -200000, 'Grup supplier_payment harus keluar 200000.' );
		assert( isset( $groups['manual_expense'] ) && $groups['manual_expense']['outflow'] === 250000 && $groups['manual_expense']['net'] === -250000, 'Grup manual_expense harus keluar 250000.' );
		assert( array_column( $cf['groups'], 'ref_type' ) === [ 'manual_expense', 'sale_payment', 'supplier_payment' ], 'Grup arus kas harus terurut alfabetis per ref_type.' );
		assert( $cf['opening_balance'] === 0, 'Saldo awal Kas+Bank harus 0.' );
		assert( $cf['total_in'] === 600000 && $cf['total_out'] === 450000, 'Total masuk 600000, total keluar 450000.' );
		assert( $cf['closing_balance'] === 150000, 'Saldo akhir Kas+Bank harus 150000. Dapat: ' . $cf['closing_balance'] . '.' );
		echo "  [PASS] test_cash_flow\n";
	}

	// ── Buku besar ───────────────────────────────────────────────────────────

	private function test_general_ledger(): void {
		$kas_id = $this->accountId( '1101' );
		$ledger = $this->reports->generalLedger( $kas_id, $this->from, $this->today );

		assert( count( $ledger ) === 3, 'Buku besar Kas harus berisi 3 baris. Dapat: ' . count( $ledger ) . '.' );
		// Urutan jurnal: supplier_payment (Cr 200rb) → sale_payment
		// (Dr 600rb) → manual_expense (Cr 250rb).
		assert( $ledger[0]['ref_type'] === 'supplier_payment' && (int) $ledger[0]['credit'] === 200000 && (int) $ledger[0]['running_balance'] === -200000, 'Baris 1 Kas harus pembayaran hutang Cr 200000, saldo −200000.' );
		assert( $ledger[1]['ref_type'] === 'sale_payment' && (int) $ledger[1]['debit'] === 600000 && (int) $ledger[1]['running_balance'] === 400000, 'Baris 2 Kas harus pembayaran penjualan Dr 600000, saldo 400000.' );
		assert( $ledger[2]['ref_type'] === 'manual_expense' && (int) $ledger[2]['credit'] === 250000 && (int) $ledger[2]['running_balance'] === 150000, 'Baris 3 Kas harus biaya Cr 250000, saldo 150000.' );
		assert( (int) $ledger[2]['running_balance'] === $this->journal->accountBalance( $kas_id ), 'Saldo berjalan akhir buku besar harus sama dengan accountBalance(Kas).' );
		assert( $this->journal->accountBalance( $kas_id ) === 150000, 'Saldo Kas dari jurnal harus 150000.' );
		echo "  [PASS] test_general_ledger\n";
	}

	// ── Neraca sesudah tutup periode ─────────────────────────────────────────

	private function test_balance_sheet_after_close(): void {
		$this->periods->closePeriod( $this->today, 1 );

		$bs = $this->reports->balanceSheet( $this->today );
		assert( $bs['balanced'] === true, 'Neraca sesudah tutup periode harus tetap balance.' );
		assert( $bs['current_earnings'] === 0, 'Laba periode berjalan harus 0 sesudah penutupan — laba sudah pindah ke Laba Ditahan, tidak dobel.' );
		assert( $this->entryAmount( $bs['equities'], '3102' ) === -250000, 'Laba Ditahan harus −250000 sesudah penutupan.' );
		assert( $bs['total_equity'] === -250000, 'Total modal harus tetap −250000 sesudah penutupan.' );
		assert( $bs['total_assets'] === 0, 'Total aset tidak boleh berubah oleh penutupan.' );
		echo "  [PASS] test_balance_sheet_after_close\n";
	}
}
