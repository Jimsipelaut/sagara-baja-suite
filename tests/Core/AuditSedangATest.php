<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_009_PeriodClose;
use SagaraBaja\Core\Database\Migrations\Migration_012_Payroll;
use SagaraBaja\Core\Database\Migrations\Migration_017_PayrollPayableAccount;
use SagaraBaja\Core\Database\Migrations\Migration_027_PayrollDeductionAccounts;
use SagaraBaja\Core\Database\Migrations\Migration_029_StockAdjustmentAccount;
use SagaraBaja\Core\Database\Migrations\Migration_030_IdempotencyRegistry;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\ExpenseService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PeriodService;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Payroll\Services\PayrollService;
use SagaraBaja\Modules\Purchasing\Services\GoodsReceiptService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Purchasing\Services\SupplierPaymentService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * MockWPDB yang menggagalkan tulis ke tabel tertentu — injeksi
 * kegagalan untuk membuktikan hasil false tidak lagi ditelan di
 * jalur kritis (0.17.18).
 */
class FailingWriteWPDB extends \MockWPDB {
	public ?string $fail_update_table = null;
	public ?string $fail_insert_table = null;

	public function update( string $table, array $data, array $where, ?array $format = null, ?array $where_format = null ): int|false {
		if ( $this->fail_update_table === $table ) {
			$this->last_error = 'Simulasi gagal update ' . $table;
			return false;
		}
		return parent::update( $table, $data, $where, $format, $where_format );
	}

	public function insert( string $table, array $data, ?array $format = null ): int|false {
		if ( $this->fail_insert_table === $table ) {
			$this->last_error = 'Simulasi gagal insert ' . $table;
			return false;
		}
		return parent::insert( $table, $data, $format );
	}
}

/**
 * AuditSedangATest — kelompok SEDANG audit logika 8 Des 2026,
 * batch A (0.17.18): hasil tulis DB kritis tidak ditelan, submit
 * GR/transfer/adjust/PO/biaya idempoten, penutupan periode benar
 * (akun nonaktif, period_end masa depan, Rp0 tanpa jurnal), dan
 * race keputusan/shift.
 */
class AuditSedangATest {

	public function run(): void {
		$this->test_publish_status_update_gagal_rollback_stok();
		$this->test_kartu_stok_insert_gagal_rollback_saldo();
		$this->test_baris_saldo_pertama_upsert();
		$this->test_gr_submit_dobel_tidak_menggandakan();
		$this->test_po_submit_dobel_tidak_menggandakan();
		$this->test_transfer_adjust_submit_dobel();
		$this->test_biaya_submit_dobel_dan_ref_sequence();
		$this->test_bayar_supplier_update_gagal_rollback();
		$this->test_period_end_masa_depan_ditolak();
		$this->test_akun_nonaktif_ikut_ditutup();
		$this->test_penjualan_rp0_periode_tertutup_ditolak();
		$this->test_gr_adjust_rp0_periode_tertutup_ditolak();
		$this->test_kunci_payroll_rp0_periode_tertutup_ditolak();
		$this->test_keputusan_dobel_ditolak();
		$this->test_shift_race_dan_kepemilikan();
		$this->test_migrasi_030_seed_sequence();
	}

	// ── Setup ────────────────────────────────────────────────────────────

	private function freshDb(): \MockWPDB {
		global $wpdb;
		$wpdb = new \MockWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		return $wpdb;
	}

	private function seedAccounting( \MockWPDB $wpdb ): void {
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_009_PeriodClose( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_029_StockAdjustmentAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
	}

	private function seedMaster( \MockWPDB $wpdb ): void {
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG-1', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 2, 'code' => 'GDG-2', 'name' => 'Gudang Toko', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton 8mm', 'base_unit_id' => 1,
			'cost_price' => 40000, 'avg_cost' => 40000,
			'sell_price_retail' => 50000, 'sell_price_wholesale' => 48000, 'sell_price_project' => 46000,
			'status' => 'active', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
			'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [
			'id' => 1, 'code' => 'SUP-001', 'name' => 'Supplier Uji', 'phone' => '021-999', 'is_active' => 1,
		] );
	}

	private function expectRuntime( callable $fn, string $message ): void {
		$thrown = false;
		try {
			$fn();
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, $message );
	}

	private function expectInvalid( callable $fn, string $message ): void {
		$thrown = false;
		try {
			$fn();
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, $message );
	}

	// ── 1. Hasil tulis DB kritis ─────────────────────────────────────────

	private function test_publish_status_update_gagal_rollback_stok(): void {
		global $wpdb;
		$wpdb = new FailingWriteWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		$this->seedMaster( $wpdb );
		$stock = new StockService( $wpdb );
		$stock->add_stock( 1, 1, 10.0, 'initial_stock', 'SEED/SA-1', 1, 40000, 'Stok awal' );
		$sales = new SaleService( $wpdb, new NumberingService( $wpdb ), $stock );
		$sale_id = $sales->createDraft( [
			'invoice_type' => 'non_resmi', 'sale_date' => '2026-12-01', 'warehouse_id' => 1,
			'cashier_user_id' => 1, 'customer_id' => 1,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 3, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
		] );

		// Update status publish gagal: operasi harus batal total,
		// bukan lanjut diam-diam dengan stok terpotong + status draft
		// (publish ulang akan memotong stok dua kali).
		$wpdb->fail_update_table = $wpdb->prefix . 'sb_sales';
		$this->expectRuntime( fn() => $sales->publish( $sale_id ), 'Publish dengan update status gagal harus melempar.' );
		$wpdb->fail_update_table = null;
		assert( $stock->get_balance( 1, 1 ) === 10.0, 'Stok harus rollback utuh sesudah publish gagal.' );
		assert( $sales->find( $sale_id )['status'] === 'draft', 'Dokumen harus tetap draft sesudah publish gagal.' );

		// Publish ulang sesudah kegagalan: nota masuk antrean
		// kasir, stok belum keluar (0.17.89).
		$sales->publish( $sale_id );
		assert( $stock->get_balance( 1, 1 ) === 10.0, 'Publish antrean kasir belum memotong stok.' );
		// Kasir menerima lunas: stok terpotong tepat sekali.
		$sales->addPayment( $sale_id, [ 'method' => 'tunai', 'amount' => 150000, 'created_by' => 1 ] );
		assert( $stock->get_balance( 1, 1 ) === 7.0, 'Lunas harus memotong stok tepat sekali (10-3=7).' );
		echo "  [PASS] test_publish_status_update_gagal_rollback_stok\n";
	}

	private function test_kartu_stok_insert_gagal_rollback_saldo(): void {
		global $wpdb;
		$wpdb = new FailingWriteWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		$this->seedMaster( $wpdb );
		$stock = new StockService( $wpdb );
		$stock->add_stock( 1, 1, 10.0, 'initial_stock', 'SEED/SA-2', 1, 40000, 'Stok awal' );

		$wpdb->fail_insert_table = $wpdb->prefix . 'sb_stock_moves';
		$this->expectRuntime(
			fn() => $stock->add_stock( 1, 1, 5.0, 'manual', 'SA-2', 1, 40000, 'Tambah' ),
			'Insert kartu stok gagal harus membatalkan mutasi.'
		);
		$wpdb->fail_insert_table = null;
		assert( $stock->get_balance( 1, 1 ) === 10.0, 'Saldo tidak boleh berubah bila kartu stok gagal dicatat.' );
		echo "  [PASS] test_kartu_stok_insert_gagal_rollback_saldo\n";
	}

	private function test_baris_saldo_pertama_upsert(): void {
		$wpdb = $this->freshDb();
		$this->seedMaster( $wpdb );
		$stock = new StockService( $wpdb );
		// Produk+gudang belum punya baris saldo sama sekali.
		$stock->add_stock( 1, 2, 6.0, 'initial_stock', 'SEED/SA-3', 1, 40000, 'Stok awal gudang 2' );
		$stock->add_stock( 1, 2, 4.0, 'manual', 'SA-3', 1, 40000, 'Tambah' );
		assert( $stock->get_balance( 1, 2 ) === 10.0, 'Saldo gudang 2 harus 10.' );
		$upserts = array_filter( $wpdb->queries, static fn( $q ) => stripos( (string) $q, 'ON DUPLICATE KEY UPDATE' ) !== false );
		assert( count( $upserts ) >= 2, 'Pembuatan baris saldo harus memakai upsert ON DUPLICATE KEY (aman balapan baris pertama).' );
		$rows = array_filter( $wpdb->tables['wp_sb_stock_balances'], static fn( $r ) => (int) $r['warehouse_id'] === 2 );
		assert( count( $rows ) === 1, 'Harus tepat satu baris saldo per produk+gudang.' );
		echo "  [PASS] test_baris_saldo_pertama_upsert\n";
	}

	// ── 2. Idempotensi submit ────────────────────────────────────────────

	private function makeApprovedPo( \MockWPDB $wpdb, int $unit_cost = 50000, ?string $key = null ): array {
		$numbering = new NumberingService( $wpdb );
		$po_svc = new PurchaseOrderService( $wpdb, $numbering, new SupplierRepository( $wpdb ) );
		$data = [
			'supplier_id' => 1, 'warehouse_id' => 1, 'po_date' => '2026-12-01', 'created_by' => 1,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => $unit_cost ] ],
		];
		if ( $key !== null ) {
			$data['idempotency_key'] = $key;
		}
		$po_id = $po_svc->createDraft( $data );
		$po_svc->approve( $po_id, 2 );
		$items = $po_svc->getItems( $po_id );
		return [ $po_svc, $po_id, (int) $items[0]['id'] ];
	}

	private function test_gr_submit_dobel_tidak_menggandakan(): void {
		$wpdb = $this->freshDb();
		$this->seedAccounting( $wpdb );
		$this->seedMaster( $wpdb );
		$numbering = new NumberingService( $wpdb );
		$journal = new JournalService( $wpdb, $numbering );
		$stock = new StockService( $wpdb );
		[ $po_svc, $po_id, $item_id ] = $this->makeApprovedPo( $wpdb );
		$gr = new GoodsReceiptService( $wpdb, $numbering, $stock, $po_svc, $journal );

		$first = $gr->receive( $po_id, [ [ 'po_item_id' => $item_id, 'qty_received' => 4 ] ], 3, null, 'gr-token-1' );
		$second = $gr->receive( $po_id, [ [ 'po_item_id' => $item_id, 'qty_received' => 4 ] ], 3, null, 'gr-token-1' );
		assert( $second === $first, 'Submit GR dobel harus mengembalikan tanda terima asal.' );
		assert( count( $wpdb->tables['wp_sb_goods_receipts'] ) === 1, 'Harus tepat satu tanda terima.' );
		assert( $stock->get_balance( 1, 1 ) === 4.0, 'Stok hanya bertambah sekali (4).' );
		$gr_journals = array_filter( $wpdb->tables['wp_sb_journals'], static fn( $j ) => ( $j['ref_type'] ?? '' ) === 'goods_receipt' );
		assert( count( $gr_journals ) === 1, 'Jurnal GR hanya satu.' );

		// Token berbeda = penerimaan baru yang sah.
		$third = $gr->receive( $po_id, [ [ 'po_item_id' => $item_id, 'qty_received' => 4 ] ], 3, null, 'gr-token-2' );
		assert( $third !== $first && $stock->get_balance( 1, 1 ) === 8.0, 'Token baru harus mencatat penerimaan berikutnya.' );
		echo "  [PASS] test_gr_submit_dobel_tidak_menggandakan\n";
	}

	private function test_po_submit_dobel_tidak_menggandakan(): void {
		$wpdb = $this->freshDb();
		$this->seedMaster( $wpdb );
		$po_svc = new PurchaseOrderService( $wpdb, new NumberingService( $wpdb ), new SupplierRepository( $wpdb ) );
		$data = [
			'supplier_id' => 1, 'warehouse_id' => 1, 'po_date' => '2026-12-01', 'created_by' => 1,
			'idempotency_key' => 'po-token-1',
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000 ] ],
		];
		$first = $po_svc->createDraft( $data );
		$second = $po_svc->createDraft( $data );
		assert( $second === $first, 'Submit buat PO dobel harus mengembalikan PO asal.' );
		assert( count( $wpdb->tables['wp_sb_purchase_orders'] ) === 1, 'Harus tepat satu PO.' );
		echo "  [PASS] test_po_submit_dobel_tidak_menggandakan\n";
	}

	private function test_transfer_adjust_submit_dobel(): void {
		$wpdb = $this->freshDb();
		$this->seedAccounting( $wpdb );
		$this->seedMaster( $wpdb );
		$stock = new StockService( $wpdb );
		$stock->add_stock( 1, 1, 20.0, 'initial_stock', 'SEED/SA-4', 1, 40000, 'Stok awal' );

		$stock->transfer_stock( 1, 1, 2, 5.0, null, 'Pindah', 1, 'trf-token-1' );
		$dup = $stock->transfer_stock( 1, 1, 2, 5.0, null, 'Pindah', 1, 'trf-token-1' );
		assert( ! empty( $dup['duplicate'] ), 'Transfer dobel harus ditandai duplicate.' );
		assert( $stock->get_balance( 1, 1 ) === 15.0 && $stock->get_balance( 1, 2 ) === 5.0, 'Transfer hanya bergerak sekali.' );

		$stock->adjust_stock( 1, 1, 'out', 2.0, 'Rusak', 1, null, false, 'manual_adjustment', null, 'adj-token-1' );
		$dup_adj = $stock->adjust_stock( 1, 1, 'out', 2.0, 'Rusak', 1, null, false, 'manual_adjustment', null, 'adj-token-1' );
		assert( ! empty( $dup_adj['duplicate'] ), 'Adjust dobel harus ditandai duplicate.' );
		assert( $stock->get_balance( 1, 1 ) === 13.0, 'Adjust hanya bergerak sekali (15-2=13).' );
		$adj_journals = array_filter( $wpdb->tables['wp_sb_journals'], static fn( $j ) => ( $j['ref_type'] ?? '' ) === 'stock_adjustment' );
		assert( count( $adj_journals ) === 1, 'Jurnal penyesuaian hanya satu.' );
		echo "  [PASS] test_transfer_adjust_submit_dobel\n";
	}

	private function test_biaya_submit_dobel_dan_ref_sequence(): void {
		$wpdb = $this->freshDb();
		$this->seedAccounting( $wpdb );
		$numbering = new NumberingService( $wpdb );
		$journal = new JournalService( $wpdb, $numbering );
		$expenses = new ExpenseService( $wpdb, $journal, $numbering );
		$data = [
			'date' => '2026-12-01', 'expense_account_code' => '5103', 'amount' => 100000,
			'source' => 'kas', 'description' => 'Biaya uji', 'created_by' => 1,
			'idempotency_key' => 'exp-token-1',
		];
		$first = $expenses->recordExpense( $data );
		$second = $expenses->recordExpense( $data );
		assert( (int) $second['id'] === (int) $first['id'], 'Submit biaya dobel harus mengembalikan jurnal asal.' );
		assert( count( $expenses->listExpenses() ) === 1, 'Harus tepat satu jurnal biaya.' );

		$data['idempotency_key'] = 'exp-token-2';
		$third = $expenses->recordExpense( $data );
		assert( (int) $third['ref_id'] === (int) $first['ref_id'] + 1, 'ref_id biaya berikutnya harus berurutan dari sequence terkunci, bukan MAX+1.' );
		assert( count( $expenses->listExpenses() ) === 2, 'Biaya kedua dengan token baru harus tercatat.' );
		echo "  [PASS] test_biaya_submit_dobel_dan_ref_sequence\n";
	}

	private function test_bayar_supplier_update_gagal_rollback(): void {
		global $wpdb;
		$wpdb = new FailingWriteWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		$this->seedAccounting( $wpdb );
		$this->seedMaster( $wpdb );
		$numbering = new NumberingService( $wpdb );
		$journal = new JournalService( $wpdb, $numbering );
		$stock = new StockService( $wpdb );
		[ $po_svc, $po_id, $item_id ] = $this->makeApprovedPo( $wpdb );
		$gr = new GoodsReceiptService( $wpdb, $numbering, $stock, $po_svc, $journal );
		$gr->receive( $po_id, [ [ 'po_item_id' => $item_id, 'qty_received' => 10 ] ], 3 );
		$pay = new SupplierPaymentService( $wpdb, $numbering, $po_svc, new SupplierRepository( $wpdb ), $journal );

		$wpdb->fail_update_table = $wpdb->prefix . 'sb_purchase_orders';
		$this->expectRuntime(
			fn() => $pay->recordPayment( $po_id, [ 'amount' => 100000, 'method' => 'tunai', 'created_by' => 4 ] ),
			'Update paid_amount gagal harus membatalkan pembayaran supplier.'
		);
		$wpdb->fail_update_table = null;
		assert( count( $wpdb->tables['wp_sb_supplier_payments'] ) === 0, 'Baris pembayaran harus rollback.' );
		$pay_journals = array_filter( $wpdb->tables['wp_sb_journals'], static fn( $j ) => ( $j['ref_type'] ?? '' ) === 'supplier_payment' );
		assert( count( $pay_journals ) === 0, 'Jurnal pembayaran tidak boleh tertinggal.' );
		echo "  [PASS] test_bayar_supplier_update_gagal_rollback\n";
	}

	// ── 3. Penutupan periode ─────────────────────────────────────────────

	private function test_period_end_masa_depan_ditolak(): void {
		$wpdb = $this->freshDb();
		$this->seedAccounting( $wpdb );
		$journal = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		$periods = new PeriodService( $wpdb, $journal, static fn(): string => '2026-12-08' );
		$this->expectInvalid(
			fn() => $periods->closePeriod( '2026-12-31', 1 ),
			'period_end masa depan harus ditolak.'
		);
		assert( $periods->lockedThrough() === null, 'Penutupan masa depan yang ditolak tidak boleh tercatat.' );
		$close = $periods->closePeriod( '2026-12-08', 1 );
		assert( $close['period_end'] === '2026-12-08', 'Menutup s.d. hari ini harus boleh.' );
		echo "  [PASS] test_period_end_masa_depan_ditolak\n";
	}

	private function test_akun_nonaktif_ikut_ditutup(): void {
		$wpdb = $this->freshDb();
		$this->seedAccounting( $wpdb );
		$numbering = new NumberingService( $wpdb );
		$journal = new JournalService( $wpdb, $numbering );
		$expenses = new ExpenseService( $wpdb, $journal, $numbering );
		$expenses->recordExpense( [
			'date' => '2026-11-15', 'expense_account_code' => '5103', 'amount' => 250000,
			'source' => 'kas', 'description' => 'Biaya sebelum nonaktif', 'created_by' => 1,
		] );
		// Akun dinonaktifkan SESUDAH beraktivitas.
		foreach ( $wpdb->tables['wp_sb_accounts'] as $id => $acc ) {
			if ( ( $acc['code'] ?? '' ) === '5103' ) {
				$wpdb->tables['wp_sb_accounts'][ $id ]['is_active'] = 0;
			}
		}
		$periods = new PeriodService( $wpdb, $journal, static fn(): string => '2026-12-01' );
		$close = $periods->closePeriod( '2026-11-30', 1 );
		assert( ! empty( $close['closing_journal_id'] ), 'Penutupan harus berjurnal walau akun bebannya nonaktif.' );
		$acc5103 = $journal->getAccountByCode( '5103' );
		assert( $periods->accountPeriodBalance( (int) $acc5103['id'], null, '2026-11-30' ) === 0, 'Saldo akun nonaktif harus nol sesudah ditutup.' );
		$retained = $journal->getAccountByCode( '3102' );
		assert( $journal->accountBalance( (int) $retained['id'] ) === 250000, 'Laba ditahan harus menanggung beban 250000 (debit).' );
		// Transaksi biasa ke akun nonaktif tetap ditolak.
		$this->expectInvalid(
			fn() => $expenses->recordExpense( [
				'date' => '2026-12-01', 'expense_account_code' => '5103', 'amount' => 1000,
				'source' => 'kas', 'description' => 'Biaya akun nonaktif', 'created_by' => 1,
			] ),
			'Biaya ke akun nonaktif harus tetap ditolak.'
		);
		echo "  [PASS] test_akun_nonaktif_ikut_ditutup\n";
	}

	private function test_penjualan_rp0_periode_tertutup_ditolak(): void {
		$wpdb = $this->freshDb();
		$this->seedAccounting( $wpdb );
		$this->seedMaster( $wpdb );
		$numbering = new NumberingService( $wpdb );
		$journal = new JournalService( $wpdb, $numbering );
		$stock = new StockService( $wpdb );
		$stock->add_stock( 1, 1, 10.0, 'initial_stock', 'SEED/SA-5', 1, 0, 'Stok awal tanpa biaya' );
		$sales = new SaleService( $wpdb, $numbering, $stock, $journal );
		// Penjualan Rp0 (diskon penuh) bertanggal November.
		$sale_id = $sales->createDraft( [
			'invoice_type' => 'non_resmi', 'sale_date' => '2026-11-15', 'warehouse_id' => 1,
			'cashier_user_id' => 1, 'customer_id' => 1, 'discount_amount' => 50000,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
		] );
		$periods = new PeriodService( $wpdb, $journal, static fn(): string => '2026-12-01' );
		$periods->closePeriod( '2026-11-30', 1 );
		$this->expectRuntime(
			fn() => $sales->publish( $sale_id ),
			'Publish penjualan Rp0 bertanggal periode tertutup harus ditolak walau tanpa jurnal.'
		);
		assert( $stock->get_balance( 1, 1 ) === 10.0, 'Stok tidak boleh terpotong oleh publish yang ditolak.' );
		assert( $sales->find( $sale_id )['status'] === 'draft', 'Dokumen harus tetap draft.' );
		echo "  [PASS] test_penjualan_rp0_periode_tertutup_ditolak\n";
	}

	private function test_gr_adjust_rp0_periode_tertutup_ditolak(): void {
		$wpdb = $this->freshDb();
		$this->seedAccounting( $wpdb );
		$this->seedMaster( $wpdb );
		$numbering = new NumberingService( $wpdb );
		$journal = new JournalService( $wpdb, $numbering );
		$stock = new StockService( $wpdb, null, $journal );
		[ $po_svc, $po_id, $item_id ] = $this->makeApprovedPo( $wpdb, 0 );
		$gr = new GoodsReceiptService( $wpdb, $numbering, $stock, $po_svc, $journal );

		$today = substr( (string) current_time( 'mysql' ), 0, 10 );
		$periods = new PeriodService( $wpdb, $journal, static fn(): string => $today );
		$periods->closePeriod( $today, 1 );

		$this->expectRuntime(
			fn() => $gr->receive( $po_id, [ [ 'po_item_id' => $item_id, 'qty_received' => 1 ] ], 3 ),
			'GR Rp0 di periode tertutup harus ditolak walau tanpa jurnal.'
		);
		assert( $stock->get_balance( 1, 1 ) === 0.0, 'Stok tidak boleh bertambah dari GR yang ditolak.' );
		$this->expectRuntime(
			fn() => $stock->adjust_stock( 1, 1, 'in', 1.0, 'Penyesuaian uji', 1 ),
			'Adjust stok di periode tertutup harus ditolak.'
		);
		$this->expectRuntime(
			fn() => $stock->transfer_stock( 1, 1, 2, 1.0, null, 'Pindah', 1 ),
			'Transfer stok di periode tertutup harus ditolak.'
		);
		echo "  [PASS] test_gr_adjust_rp0_periode_tertutup_ditolak\n";
	}

	private function test_kunci_payroll_rp0_periode_tertutup_ditolak(): void {
		$wpdb = $this->freshDb();
		$this->seedAccounting( $wpdb );
		( new Migration_012_Payroll( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_017_PayrollPayableAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_027_PayrollDeductionAccounts( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$journal = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		$payroll = new PayrollService( $wpdb, $journal );
		$employees = new EmployeeRepository( $wpdb );
		$employees->create( [ 'name' => 'Karyawan Uji', 'position' => 'Kenek', 'base_salary' => 0 ] );
		$payroll->process( '2026-11', 1 );
		$periods = new PeriodService( $wpdb, $journal, static fn(): string => '2026-12-01' );
		$periods->closePeriod( '2026-11-30', 1 );
		$this->expectRuntime(
			fn() => $payroll->lock( '2026-11', 1 ),
			'Kunci payroll bruto Rp0 di periode akuntansi tertutup harus ditolak walau tanpa jurnal.'
		);
		$row = $payroll->findPeriod( '2026-11' );
		assert( (string) $row['status'] === 'draft', 'Periode gaji harus tetap draft sesudah kunci ditolak.' );
		echo "  [PASS] test_kunci_payroll_rp0_periode_tertutup_ditolak\n";
	}

	// ── 4. Race keputusan & shift ────────────────────────────────────────

	private function test_keputusan_dobel_ditolak(): void {
		$wpdb = $this->freshDb();
		$this->seedAccounting( $wpdb );
		( new Migration_012_Payroll( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_017_PayrollPayableAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_027_PayrollDeductionAccounts( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$journal = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		$payroll = new PayrollService( $wpdb, $journal );
		$attendance = new AttendanceService( $wpdb );
		$employees = new EmployeeRepository( $wpdb );
		$emp = $employees->create( [ 'name' => 'Karyawan Uji', 'position' => 'Kenek', 'base_salary' => 2000000 ] );

		// Izin: keputusan kedua ditolak, status pertama bertahan,
		// dan UPDATE keputusan memakai guard status='diajukan'.
		$leave_id = $attendance->recordLeave( $emp, 'izin', '2026-12-14', '2026-12-14', 'Keperluan keluarga' );
		$attendance->decideLeave( $leave_id, 'disetujui', 1 );
		$this->expectRuntime( fn() => $attendance->decideLeave( $leave_id, 'ditolak', 2 ), 'Keputusan izin kedua harus ditolak.' );
		assert( $attendance->findLeave( $leave_id )['status'] === 'disetujui', 'Status izin harus tetap keputusan pertama.' );

		// Lembur.
		$ot_id = $payroll->requestOvertime( $emp, '2026-12-10', 60, 'Bongkar muat' );
		$payroll->decideOvertime( $ot_id, 'ditolak', 1 );
		$this->expectRuntime( fn() => $payroll->decideOvertime( $ot_id, 'disetujui', 2 ), 'Keputusan lembur kedua harus ditolak.' );
		assert( $payroll->findOvertimeRequest( $ot_id )['status'] === 'ditolak', 'Status lembur harus tetap keputusan pertama.' );

		// Kasbon: jurnal hanya terposting untuk keputusan yang menang.
		$adv_id = $payroll->requestCashAdvance( $emp, 300000, '2026-12-05', 'Keperluan' );
		$payroll->decideCashAdvance( $adv_id, 'disetujui', 1 );
		$this->expectRuntime( fn() => $payroll->decideCashAdvance( $adv_id, 'ditolak', 2 ), 'Keputusan kasbon kedua harus ditolak.' );
		assert( $payroll->findCashAdvance( $adv_id )['status'] === 'disetujui', 'Status kasbon tidak boleh berubah jadi ditolak sesudah jurnal terposting.' );
		$adv_journals = array_filter( $wpdb->tables['wp_sb_journals'], static fn( $j ) => ( $j['ref_type'] ?? '' ) === 'cash_advance' );
		assert( count( $adv_journals ) === 1, 'Jurnal kasbon harus tepat satu.' );

		// Guard status benar-benar ada di WHERE update keputusan.
		$guarded = 0;
		foreach ( $wpdb->updated_rows as $u ) {
			if ( ( $u['where']['status'] ?? null ) === 'diajukan' ) {
				$guarded++;
			}
		}
		assert( $guarded >= 3, 'Update keputusan izin/lembur/kasbon harus memakai WHERE status=diajukan.' );
		echo "  [PASS] test_keputusan_dobel_ditolak\n";
	}

	private function test_shift_race_dan_kepemilikan(): void {
		$wpdb = $this->freshDb();
		$this->seedMaster( $wpdb );
		$shifts = new ShiftService( $wpdb );
		$shift_id = $shifts->open( 7, 1, 100000 );
		$this->expectRuntime( fn() => $shifts->open( 7, 1, 0 ), 'Shift terbuka kedua untuk kasir+gudang sama harus ditolak.' );
		$locks = array_filter( $wpdb->queries, static fn( $q ) => stripos( (string) $q, 'GET_LOCK' ) !== false );
		assert( count( $locks ) >= 1, 'Buka shift harus memakai advisory lock per kasir+gudang.' );

		$this->expectRuntime(
			fn() => $shifts->close( $shift_id, 999999, '', 8 ),
			'Kasir lain tidak boleh menutup shift ini.'
		);
		assert( $shifts->find( $shift_id )['status'] === 'open', 'Shift harus tetap terbuka sesudah percobaan tutup kasir lain.' );

		$shifts->close( $shift_id, 150000, '', 7 );
		$closed = $shifts->find( $shift_id );
		assert( $closed['status'] === 'closed' && (int) $closed['closing_cash'] === 150000, 'Pemilik shift harus bisa menutup dengan closing_cash tercatat.' );
		$audit = array_filter( $wpdb->tables['wp_sb_audit_logs'], static fn( $r ) => ( $r['action'] ?? '' ) === 'shift_closed' );
		assert( count( $audit ) === 1, 'Penutupan shift harus tercatat audit.' );
		$audit_row = array_values( $audit )[0];
		assert( str_contains( (string) $audit_row['new_values'], '150000' ), 'Audit harus memuat closing_cash.' );

		// Owner/Admin boleh menutup shift kasir lain.
		$shift2 = $shifts->open( 7, 1, 0 );
		$shifts->close( $shift2, 0, '', 99, true );
		assert( $shifts->find( $shift2 )['status'] === 'closed', 'Owner/Admin harus bisa menutup shift kasir lain.' );
		echo "  [PASS] test_shift_race_dan_kepemilikan\n";
	}

	private function test_migrasi_030_seed_sequence(): void {
		$wpdb = $this->freshDb();
		// Jurnal biaya lama dengan ref_id 41, sequence belum terdaftar.
		unset( $wpdb->tables['wp_sb_document_sequences']['manual_expense'] );
		$wpdb->insert( $wpdb->prefix . 'sb_journals', [
			'journal_no' => 'JUR-SB/2026/00041', 'journal_date' => '2026-11-01',
			'ref_type' => 'manual_expense', 'ref_id' => 41, 'description' => 'Biaya lama',
		] );
		( new Migration_030_IdempotencyRegistry( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$seq = $wpdb->tables['wp_sb_document_sequences']['manual_expense'] ?? null;
		assert( $seq !== null && (int) $seq['current_number'] === 41, 'Sequence manual_expense harus di-seed dari MAX(ref_id) lama (41).' );
		$creates = array_filter( $wpdb->queries, static fn( $q ) => stripos( (string) $q, 'CREATE TABLE IF NOT EXISTS' ) !== false && stripos( (string) $q, 'idempotency_keys' ) !== false );
		assert( count( $creates ) === 1, 'Migration_030 harus membuat tabel sb_idempotency_keys.' );
		// Idempoten: jalan kedua tidak mengubah seed.
		( new Migration_030_IdempotencyRegistry( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		assert( (int) $wpdb->tables['wp_sb_document_sequences']['manual_expense']['current_number'] === 41, 'Migration_030 harus idempoten.' );
		echo "  [PASS] test_migrasi_030_seed_sequence\n";
	}
}
