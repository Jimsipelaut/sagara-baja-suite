<?php
namespace SagaraBaja\Tests\Sales;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_029_StockAdjustmentAccount;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Frontend\AppCanvas;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PeriodService;
use SagaraBaja\Modules\Accounting\Services\ReportService;
use SagaraBaja\Modules\Inventory\Services\StockOpnameService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Inventory\Services\UnitConversionService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * 0.17.95 — perbaikan audit 25 Des 2026 K1+K2+T2+T3+T4:
 * K1 publish semua jalur menegakkan lantai modal (kecuali Owner)
 *    + kasbon menunggu tidak bisa publish biasa.
 * K2 laba per barang/HPP hanya Owner; HPP satuan non-dasar benar.
 * T2 kasir hanya void miliknya; void teraudit permanen.
 * T3 reservasi antrean kasir dihormati transfer/adjust/retur.
 * T4 opname basi tidak membuat stok negatif; pembuat != penyetuju.
 * + /dashboard/ kanonis ke beranda dibatalkan untuk slug aplikasi.
 */
class AuditK1T4Test {
	private SaleService $svc;
	private StockService $stock;

	public function run(): void {
		$this->setupData();
		$this->test_k1_publish_below_cost_rejected_owner_allowed();
		$this->test_k1_kasbon_menunggu_tidak_bisa_publish_biasa();
		$this->test_k1_checkout_kasir_below_cost_rejected();
		$this->test_k2_laba_per_barang_owner_only_dan_satuan();
		$this->test_t2_void_milik_orang_lain_ditolak_dan_teraudit();
		$this->test_t3_reservasi_tidak_dimakan_transfer_adjust();
		$this->test_t4_opname_basi_dan_segregasi();
		$this->test_dashboard_canonical();
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_logged_in'] = false;
		echo "  [PASS] AuditK1T4Test\n";
	}

	private function setupData(): void {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_029_StockAdjustmentAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$GLOBALS['_mock_options'] = [];
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_current_user_id'] = 1;
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 2, 'code' => 'IKT', 'name' => 'Ikat' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GD-UTAMA', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 2, 'code' => 'GD-TOKO', 'name' => 'Gudang Toko', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [ 'id' => 1, 'code' => 'PLG-1', 'name' => 'Pelanggan Uji', 'phone' => '08', 'address' => 'Jl Uji', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'HLO-1', 'name' => 'Hollow Uji', 'base_unit_id' => 1, 'is_active' => 1,
			'cost_price' => 40000, 'sell_price_retail' => 50000, 'sell_price_wholesale' => 50000, 'sell_price_project' => 50000,
		] );
		$numbering = new NumberingService( $wpdb );
		$this->stock = new StockService( $wpdb );
		$this->svc = new SaleService( $wpdb, $numbering, $this->stock, new JournalService( $wpdb, $numbering ) );
		$this->stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/K1T4', 1, 40000, 'Stok awal' );
	}

	private function draft( int $discount = 0, int $cashier = 7, float $qty = 1 ): int {
		return $this->svc->createDraft( [
			'invoice_type' => 'non_resmi',
			'sale_date' => date( 'Y-m-d' ),
			'warehouse_id' => 1,
			'cashier_user_id' => $cashier,
			'created_by' => $cashier,
			'customer_id' => 1,
			'discount_amount' => $discount,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => $qty, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
		] );
	}

	private function test_k1_publish_below_cost_rejected_owner_allowed(): void {
		// Diskon 20rb: bersih 30rb < modal 40rb.
		$id = $this->draft( 20000 );
		$thrown = null;
		try {
			$this->svc->publish( $id, [ 'enforce_cost_floor' => true, 'actor_user_id' => 7 ] );
		} catch ( \Throwable $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'K1: publish di bawah modal harus ditolak untuk non-Owner.' );
		assert( ! str_contains( $thrown->getMessage(), '40.000' ), 'K1: pesan non-Owner tidak boleh memuat angka modal.' );
		assert( $this->svc->find( $id )['status'] === 'draft', 'K1: dokumen tetap draft sesudah ditolak.' );
		// Owner: tanpa enforce (handler memasang enforce=false).
		$this->svc->publish( $id, [ 'enforce_cost_floor' => false, 'actor_user_id' => 1 ] );
		assert( $this->svc->find( $id )['status'] === 'terbit', 'K1: Owner tetap boleh menerbitkan di bawah modal.' );
		echo "  [PASS] test_k1_publish_below_cost_rejected_owner_allowed\n";
	}

	private function test_k1_kasbon_menunggu_tidak_bisa_publish_biasa(): void {
		global $wpdb;
		$id = $this->draft( 0 );
		$wpdb->update( $wpdb->prefix . 'sb_sales', [ 'kasbon_approval_status' => 'menunggu_ramdan' ], [ 'id' => $id ] );
		$thrown = null;
		try {
			$this->svc->publish( $id, [ 'actor_user_id' => 7 ] );
		} catch ( \Throwable $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'menunggu persetujuan Ramdan' ), 'K1: kasbon menunggu tidak bisa publish biasa.' );
		$this->svc->publish( $id, [ 'actor_user_id' => 1, 'kasbon_approved' => true ] );
		assert( $this->svc->find( $id )['status'] === 'terbit', 'K1: jalur approve kasbon tetap bisa menerbitkan.' );
		echo "  [PASS] test_k1_kasbon_menunggu_tidak_bisa_publish_biasa\n";
	}

	private function test_k1_checkout_kasir_below_cost_rejected(): void {
		$GLOBALS['_mock_caps'] = [ Capabilities::PROCESS_SALE => true ];
		$thrown = null;
		try {
			$this->svc->checkout( [
				'invoice_type' => 'non_resmi',
				'sale_date' => date( 'Y-m-d' ),
				'warehouse_id' => 1,
				'cashier_user_id' => 7,
				'created_by' => 7,
				'customer_id' => 1,
				'discount_amount' => 50000, // Rp0, di bawah modal.
				'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
			], [ 'method' => 'tunai', 'amount' => 0, 'created_by' => 7 ] );
		} catch ( \Throwable $e ) {
			$thrown = $e;
		}
		$GLOBALS['_mock_caps'] = [];
		assert( $thrown !== null, 'K1: checkout kasir Rp0 di bawah modal harus ditolak.' );
		echo "  [PASS] test_k1_checkout_kasir_below_cost_rejected\n";
	}

	private function test_k2_laba_per_barang_owner_only_dan_satuan(): void {
		global $wpdb;
		$root = dirname( __DIR__, 2 );
		$frontend = (string) file_get_contents( $root . '/modules/accounting/Frontend/ReportsFrontend.php' );
		assert( str_contains( $frontend, 'MANAGE_COST_PRICE' ) && str_contains( $frontend, 'Laba per Barang' ), 'K2: tabel per barang digerbang cap modal Owner.' );
		// HPP satuan: 1 ikat = 25 batang, modal 40rb/batang.
		( new UnitConversionService( $wpdb ) )->register_conversion( 2, 1, 25.0, 1 );
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [
			'id' => 900, 'doc_number' => 'NOT-UJI-K2', 'invoice_type' => 'non_resmi',
			'sale_date' => date( 'Y-m-d' ), 'customer_id' => 1, 'warehouse_id' => 1,
			'cashier_user_id' => 7, 'created_by' => 7, 'subtotal' => 1500000,
			'discount_amount' => 0, 'grand_total' => 1500000, 'paid_amount' => 1500000,
			'status' => 'lunas', 'stock_pending' => 0,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_sale_items', [
			'sale_id' => 900, 'product_id' => 1, 'unit_id' => 2, 'qty' => 1,
			'unit_price' => 1500000, 'discount_amount' => 0, 'line_total' => 1500000,
		] );
		$numbering = new NumberingService( $wpdb );
		$journal = new JournalService( $wpdb, $numbering );
		$reports = new ReportService( $wpdb, $journal, new PeriodService( $wpdb, $journal ) );
		$rows = $reports->productProfit( date( 'Y-m-d' ), date( 'Y-m-d' ) );
		$row = null;
		foreach ( $rows as $r ) {
			if ( $r['product_id'] === 1 ) {
				$row = $r;
			}
		}
		assert( $row !== null, 'K2: baris laba per barang harus ada.' );
		assert( $row['qty'] >= 25.0, 'K2: qty 1 ikat harus tampil 25 satuan dasar. Dapat: ' . $row['qty'] );
		assert( $row['cogs'] >= 1000000, 'K2: HPP 1 ikat harus 25 x modal batang. Dapat: ' . $row['cogs'] );
		echo "  [PASS] test_k2_laba_per_barang_owner_only_dan_satuan\n";
	}

	private function test_t2_void_milik_orang_lain_ditolak_dan_teraudit(): void {
		global $wpdb;
		$id = $this->draft( 0, 7 );
		$this->svc->publish( $id, [ 'actor_user_id' => 7 ] );
		$thrown = null;
		try {
			// Kasir lain (8) tanpa hak void-others.
			$this->svc->void( $id, 'Salah input', 8, false );
		} catch ( \Throwable $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T2: void penjualan orang lain harus ditolak.' );
		// Pemiliknya sendiri boleh.
		$this->svc->void( $id, 'Salah input', 7, false );
		assert( $this->svc->find( $id )['status'] === 'batal', 'T2: void milik sendiri berhasil.' );
		$found = false;
		foreach ( $wpdb->tables[ $wpdb->prefix . 'sb_audit_logs' ] ?? [] as $row ) {
			if ( ( $row['action'] ?? '' ) === 'sale_void' && (string) ( $row['object_id'] ?? '' ) === (string) $id ) {
				$found = true;
			}
		}
		assert( $found, 'T2: void harus tercatat di audit log permanen.' );
		echo "  [PASS] test_t2_void_milik_orang_lain_ditolak_dan_teraudit\n";
	}

	private function test_t3_reservasi_tidak_dimakan_transfer_adjust(): void {
		// Antrean kasir: terbit 90 dari stok 100 (sisa tersedia 10).
		$id = $this->draft( 0, 7, 90 );
		$this->svc->publish( $id, [ 'actor_user_id' => 7 ] );
		assert( $this->stock->reserved_qty( 1, 1 ) >= 90.0, 'T3: reservasi antrean harus minimal 90.' );
		$thrown = null;
		try {
			$this->stock->transfer_stock( 1, 1, 2, 20.0, 1, 'Transfer uji', 7 );
		} catch ( \Throwable $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'ter-reservasi antrean kasir' ), 'T3: transfer memakan reservasi harus ditolak.' );
		$thrown = null;
		try {
			$this->stock->adjust_stock( 1, 1, 'out', 20.0, 'Penyesuaian uji', 7 );
		} catch ( \Throwable $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T3: adjust keluar memakan reservasi harus ditolak.' );
		// Sebatas tersedia (10) tetap boleh.
		$this->stock->transfer_stock( 1, 1, 2, 8.0, 1, 'Transfer uji sah', 7 );
		assert( $this->stock->get_balance( 1, 1 ) === 92.0, 'T3: transfer sebatas tersedia berhasil.' );
		// Bersihkan antrean agar tes berikutnya tidak terganggu.
		$this->svc->void( $id, 'Bersihkan uji T3', 7, false );
		echo "  [PASS] test_t3_reservasi_tidak_dimakan_transfer_adjust\n";
	}

	private function test_t4_opname_basi_dan_segregasi(): void {
		$balance  = $this->stock->get_balance( 1, 1 );
		$reserved = $this->stock->reserved_qty( 1, 1 );
		$opname = new StockOpnameService( $GLOBALS['wpdb'], $this->stock );
		// Draf saat saldo $balance, fisik = reservasi antrean; lalu stok
		// tersedia berkurang (terjual) sebelum approve — diff lama negatif.
		$opname_id = $opname->create_draft( 1, [
			[ 'product_id' => 1, 'system_qty' => $balance, 'physical_qty' => $reserved, 'notes' => 'Fisik sisa reservasi' ],
		], 'Opname basi uji', 7 );
		$this->stock->adjust_stock( 1, 1, 'out', $balance - $reserved, 'Terjual sebelum approve', 7 );
		assert( $this->stock->get_balance( 1, 1 ) === $reserved, 'T4: saldo tersedia habis sebelum approve.' );
		// Pembuat (7) tidak boleh approve sendiri.
		$thrown = null;
		try {
			$opname->approve( $opname_id, 7 );
		} catch ( \Throwable $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'tidak boleh menyetujui' ), 'T4: pembuat opname tidak boleh approve sendiri.' );
		// Penyetuju lain: diff dihitung ulang = 0, saldo tetap = fisik.
		$opname->approve( $opname_id, 8 );
		assert( $this->stock->get_balance( 1, 1 ) === $reserved, 'T4: opname basi tidak boleh membuat stok negatif.' );
		echo "  [PASS] test_t4_opname_basi_dan_segregasi\n";
	}

	private function test_dashboard_canonical(): void {
		assert( AppCanvas::should_block_canonical_to_home( '/dashboard/', '/' ) === true, 'Dashboard: slug aplikasi ke beranda dibatalkan.' );
		assert( AppCanvas::should_block_canonical_to_home( '/dashboard/', '/dashboard/' ) === false, 'Dashboard: tujuan sama tidak dibatalkan.' );
		assert( AppCanvas::should_block_canonical_to_home( '/tentang-kami/', '/' ) === false, 'Dashboard: slug biasa tidak disentuh.' );
		echo "  [PASS] test_dashboard_canonical\n";
	}
}
