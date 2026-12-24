<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_029_StockAdjustmentAccount;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Inventory\Frontend\StockFrontend;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Purchasing\Frontend\PurchasingFrontend;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;

/**
 * AuditSedangTema6Test — SEDANG Tema 6 audit menyeluruh Naufal
 * (0.17.34), konsentrasi hak yang jelas bocor:
 * - Marketing tidak membuka master pelanggan sensitif via URL
 *   langsung (server-side, front-end + wp-admin).
 * - Gudang tidak menghapus master data (sb_delete_master hanya
 *   Owner/Admin) dan tidak melihat harga beli PO
 *   (sb_view_purchase_price Owner/Admin/Keuangan/Marketing),
 *   termasuk cetak PO.
 * - Penyesuaian stok Gudang terverifikasi tetap wajib alasan +
 *   audit (sudah sejak T7; dibuktikan ulang di sini).
 * Konsentrasi Keuangan (proses+kunci gaji, tutup periode, jurnal
 * pembalik) dicatat sebagai risiko diterima di PROGRESS — tidak
 * diubah tanpa kebijakan Owner.
 */
class AuditSedangTema6Test {

	public function run(): void {
		global $wpdb;
		$wpdb->reset();

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-M01', 'name' => 'Mitra Rahasia', 'phone' => '081299988877',
			'address' => 'Jl. Rahasia', 'is_active' => 1, 'is_special' => 1,
			'discount_pct' => 7.5, 'credit_limit' => 25000000,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [
			'id' => 1, 'code' => 'SUP-001', 'name' => 'PT Krakatau Steel', 'phone' => '021-999', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm',
			'base_unit_id' => 1, 'status' => 'active', 'cost_price' => 45000,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_categories', [ 'id' => 1, 'name' => 'Besi Beton', 'slug' => 'besi-beton' ] );

		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_029_StockAdjustmentAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		// PO Rp500.000 (10 × 50.000) untuk uji masking harga beli.
		$pos   = new PurchaseOrderService( $wpdb, new NumberingService( $wpdb ), new SupplierRepository( $wpdb ) );
		$po_id = $pos->createDraft( [
			'supplier_id' => 1, 'warehouse_id' => 1, 'po_date' => date( 'Y-m-d' ),
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000, 'discount_amount' => 0 ] ],
		] );

		try {
			$this->test_capability_di_peran();
			$this->test_marketing_tidak_bisa_master_pelanggan();
			$this->test_gudang_tidak_bisa_hapus_master();
			$this->test_gudang_tidak_lihat_harga_beli_po( $po_id );
			$this->test_adjust_gudang_wajib_alasan_dan_audit();
		} finally {
			$GLOBALS['_mock_caps']      = [];
			$GLOBALS['_mock_logged_in'] = false;
		}
	}

	private function loginWithCaps( array $caps ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = array_fill_keys( $caps, true );
	}

	public function test_capability_di_peran(): void {
		$defs = Roles::get_role_definitions();
		assert( ! empty( $defs[ Roles::ROLE_ADMIN ]['caps'][ Capabilities::DELETE_MASTER ] ), 'Admin memegang sb_delete_master.' );
		foreach ( [ Roles::ROLE_WAREHOUSE, Roles::ROLE_MARKETING, Roles::ROLE_CASHIER, Roles::ROLE_FINANCE ] as $role ) {
			assert( empty( $defs[ $role ]['caps'][ Capabilities::DELETE_MASTER ] ), "{$role} TIDAK memegang sb_delete_master." );
		}
		foreach ( [ Roles::ROLE_ADMIN, Roles::ROLE_FINANCE, Roles::ROLE_MARKETING ] as $role ) {
			assert( ! empty( $defs[ $role ]['caps'][ Capabilities::VIEW_PURCHASE_PRICE ] ), "{$role} memegang sb_view_purchase_price." );
		}
		foreach ( [ Roles::ROLE_WAREHOUSE, Roles::ROLE_CASHIER, Roles::ROLE_DRIVER, Roles::ROLE_KENEK ] as $role ) {
			assert( empty( $defs[ $role ]['caps'][ Capabilities::VIEW_PURCHASE_PRICE ] ), "{$role} TIDAK memegang sb_view_purchase_price." );
		}
		assert( in_array( Capabilities::DELETE_MASTER, Roles::get_all_capabilities(), true ), 'Owner/WP-admin menerima sb_delete_master lewat daftar semua capability.' );
		assert( in_array( Capabilities::VIEW_PURCHASE_PRICE, Roles::get_all_capabilities(), true ), 'Owner/WP-admin menerima sb_view_purchase_price lewat daftar semua capability.' );
		// Gudang tetap bisa kerja: kelola inventory + terima barang.
		assert( ! empty( $defs[ Roles::ROLE_WAREHOUSE ]['caps'][ Capabilities::MANAGE_INVENTORY ] ), 'Gudang tetap sb_manage_inventory (transfer/adjust/master simpan).' );
		assert( ! empty( $defs[ Roles::ROLE_WAREHOUSE ]['caps'][ Capabilities::RECEIVE_GOODS ] ), 'Gudang tetap sb_receive_goods.' );
		echo "  [PASS] test_capability_di_peran_tema6\n";
	}

	public function test_marketing_tidak_bisa_master_pelanggan(): void {
		// Marketing: sb_view_sales tanpa sb_process_sale, URL langsung.
		$this->loginWithCaps( [ Capabilities::VIEW_SALES, Capabilities::VIEW_PURCHASING, Capabilities::MANAGE_PURCHASING ] );
		$html = SalesFrontend::render_fragment( [ 'view' => 'customers', 'customer_edit' => 1, 's' => '' ] );
		assert( str_contains( $html, 'Akses Ditolak' ), 'Marketing membuka ?view=customers harus ditolak server.' );
		assert( ! str_contains( $html, '081299988877' ), 'Telepon pelanggan tidak boleh bocor ke Marketing.' );
		assert( ! str_contains( $html, '25.000.000' ), 'Batas kredit tidak boleh bocor ke Marketing.' );
		assert( ! str_contains( $html, 'Mitra Rahasia' ), 'Nama pelanggan master tidak boleh bocor ke Marketing.' );

		// Kasir (sb_process_sale) tetap bisa.
		$this->loginWithCaps( [ Capabilities::VIEW_SALES, Capabilities::PROCESS_SALE ] );
		$html = SalesFrontend::render_fragment( [ 'view' => 'customers', 'customer_edit' => 0, 's' => '' ] );
		assert( str_contains( $html, 'Mitra Rahasia' ), 'Kasir tetap bisa membuka master pelanggan.' );
		echo "  [PASS] test_marketing_tidak_bisa_master_pelanggan\n";
	}

	public function test_gudang_tidak_bisa_hapus_master(): void {
		global $wpdb;
		// Tombol Hapus tidak tampil untuk Gudang, tampil untuk Admin.
		$this->loginWithCaps( [ Capabilities::VIEW_INVENTORY, Capabilities::MANAGE_INVENTORY ] );
		$html = StockFrontend::render_fragment( [ 'view' => 'master', 'master_tab' => 'categories', 'master_edit' => 0 ] );
		assert( str_contains( $html, 'Besi Beton' ), 'Gudang tetap melihat master kategori.' );
		assert( ! str_contains( $html, 'sb_fe_master_delete' ), 'Form hapus master tidak tampil untuk Gudang.' );

		$this->loginWithCaps( [ Capabilities::VIEW_INVENTORY, Capabilities::MANAGE_INVENTORY, Capabilities::DELETE_MASTER ] );
		$html = StockFrontend::render_fragment( [ 'view' => 'master', 'master_tab' => 'categories', 'master_edit' => 0 ] );
		assert( str_contains( $html, 'sb_fe_master_delete' ), 'Form hapus master tampil untuk pemegang sb_delete_master.' );

		// Handler langsung sebagai Gudang ditolak sebelum nonce/proses.
		$this->loginWithCaps( [ Capabilities::VIEW_INVENTORY, Capabilities::MANAGE_INVENTORY ] );
		$thrown = null;
		try {
			StockFrontend::handleMasterDelete();
		} catch ( \Throwable $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'Akses ditolak' ), 'Handler hapus master sebagai Gudang harus ditolak.' );
		assert( isset( $wpdb->tables[ $wpdb->prefix . 'sb_categories' ][1] ), 'Kategori tidak terhapus oleh percobaan Gudang.' );
		echo "  [PASS] test_gudang_tidak_bisa_hapus_master\n";
	}

	public function test_gudang_tidak_lihat_harga_beli_po( int $po_id ): void {
		// Gudang: sb_view_purchasing + terima barang, tanpa harga.
		$this->loginWithCaps( [ Capabilities::VIEW_PURCHASING, Capabilities::RECEIVE_GOODS ] );
		$list = PurchasingFrontend::render_fragment( [ 'view' => '', 'po_id' => 0, 'status' => '', 'supplier_edit' => 0 ] );
		assert( ! str_contains( $list, '500.000' ), 'Total PO tidak boleh bocor ke Gudang di daftar.' );
		$detail = PurchasingFrontend::render_fragment( [ 'view' => '', 'po_id' => $po_id, 'status' => '', 'supplier_edit' => 0 ] );
		assert( str_contains( $detail, 'Besi Beton Polos 8mm' ), 'Gudang tetap melihat barang PO untuk penerimaan.' );
		assert( ! str_contains( $detail, '50.000' ), 'Harga satuan beli tidak boleh bocor ke Gudang di detail.' );
		assert( ! str_contains( $detail, '500.000' ), 'Total PO tidak boleh bocor ke Gudang di detail.' );
		assert( ! str_contains( $detail, 'Cetak PO' ), 'Tautan cetak PO tidak tampil untuk Gudang.' );

		// Marketing (pembuat PO) tetap melihat harga PO-nya sendiri.
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'sb_purchase_orders', [ 'created_by' => 1 ], [ 'id' => $po_id ] );
		$this->loginWithCaps( [ Capabilities::VIEW_PURCHASING, Capabilities::MANAGE_PURCHASING, Capabilities::VIEW_PURCHASE_PRICE ] );
		$detail = PurchasingFrontend::render_fragment( [ 'view' => '', 'po_id' => $po_id, 'status' => '', 'supplier_edit' => 0 ] );
		assert( str_contains( $detail, '50.000' ), 'Marketing tetap melihat harga satuan PO.' );
		assert( str_contains( $detail, 'Cetak PO' ), 'Marketing tetap bisa cetak PO.' );
		echo "  [PASS] test_gudang_tidak_lihat_harga_beli_po\n";
	}

	public function test_adjust_gudang_wajib_alasan_dan_audit(): void {
		global $wpdb;
		$stock = new StockService( $wpdb );
		$stock->add_stock( 1, 1, 20.0, 'initial_stock', 'SEED/T6', 1, 45000, 'Stok awal' );

		$thrown = null;
		try {
			$stock->adjust_stock( 1, 1, 'out', 2.0, '   ', 9 );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'Alasan' ), 'Adjust tanpa alasan harus ditolak.' );

		$stock->adjust_stock( 1, 1, 'out', 2.0, 'Barang rusak di gudang', 9 );
		$found = false;
		foreach ( $wpdb->tables[ $wpdb->prefix . 'sb_audit_logs' ] ?? [] as $row ) {
			$blob = json_encode( $row );
			if ( str_contains( (string) $blob, 'stock_adjustment' ) && str_contains( (string) $blob, 'Barang rusak di gudang' ) ) {
				$found = true;
			}
		}
		assert( $found, 'Adjust beralasan harus tercatat audit dengan alasannya.' );
		echo "  [PASS] test_adjust_gudang_wajib_alasan_dan_audit\n";
	}
}
