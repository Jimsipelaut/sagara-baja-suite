<?php
namespace SagaraBaja\Tests\Frontend;

use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Frontend\SettingsFrontend;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Modules\HR\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Inventory\Repositories\MasterDataRepository;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
use SagaraBaja\Modules\Payroll\Frontend\PayrollFrontend;
use SagaraBaja\Modules\Payroll\Services\PayrollComponentService;
use SagaraBaja\Modules\Purchasing\Frontend\PurchasingFrontend;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\HR\Frontend\HrFrontend;
use SagaraBaja\Modules\Inventory\Frontend\StockFrontend;

/**
 * Fase3FrontendTest — Fase 3 Dashboard Depan (0.14.0).
 *
 * Yang diuji:
 *  - DataVersion: default 0, bump per modul, modul non-dashboard ikut
 *    menaikkan 'dashboard' (ringkasan agregat), bump dashboard sendiri
 *    tidak menyentuh modul lain.
 *  - SyncEngine: hook endpoint versi + fragmen terdaftar; rute fragmen
 *    mencakup semua modul; endpoint versi menjawab JSON berisi peta versi.
 *  - Handler AJAX form: cap ditolak → JSON error; nonce + cap benar →
 *    JSON sukses berisi pesan, versi terbaru, dan fragmen modul.
 *  - PO penuh dari front-end: buat draft lewat processPoSave, ubah draft
 *    lewat updateDraft, setujui; PO non-draft tidak bisa diubah.
 *  - Master data dari front-end: barang (processProductSave), kategori /
 *    satuan / konversi / gudang (processMasterSave + MasterDataRepository
 *    termasuk pagar hapus satuan yang dipakai), supplier, pelanggan,
 *    karyawan, komponen gaji (khusus proses PayrollFrontend).
 *  - Pengaturan toko: processSave menyimpan lewat SettingsRepository;
 *    halaman /pengaturan/ idempoten; render ditolak tanpa cap.
 */
class Fase3FrontendTest {

	private int $po_id = 0;

	public function run(): void {
		$this->setupData();
		$this->test_dataversion_defaults_and_bump();
		$this->test_syncengine_hooks_and_routes();
		$this->test_ajax_versions_endpoint();
		$this->test_po_create_update_approve_via_frontend();
		$this->test_update_draft_rejected_after_approve();
		$this->test_ajax_po_save_success_and_cap_denial();
		$this->test_supplier_save_via_frontend();
		$this->test_product_and_master_save_via_frontend();
		$this->test_master_delete_guard_for_unit_in_use();
		$this->test_customer_save_via_frontend();
		$this->test_employee_save_via_frontend();
		$this->test_payroll_component_crud_via_frontend();
		$this->test_settings_save_and_page();
		$this->test_fragments_render_for_all_modules();
	}

	private function resetState(): void {
		$GLOBALS['_mock_caps']      = [];
		$GLOBALS['_mock_logged_in'] = false;
		$_POST    = [];
		$_GET     = [];
		$_REQUEST = [];
		unset( $GLOBALS['_mock_json_response'] );
	}

	private function loginWithCaps( array $caps ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = array_fill_keys( $caps, true );
	}

	private function setupData(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_posts']    = [];
		$GLOBALS['_mock_post_seq'] = 100;
		$GLOBALS['_mock_options']  = [];
		$GLOBALS['_mock_filters']  = [];
		$this->resetState();

		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG-UTAMA', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [ 'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm', 'base_unit_id' => 1, 'status' => 'active' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [ 'id' => 1, 'code' => 'SUP-001', 'name' => 'PT Krakatau Steel', 'phone' => '021-999', 'is_active' => 1 ] );
	}

	private function po_service(): PurchaseOrderService {
		global $wpdb;
		return new PurchaseOrderService( $wpdb, new NumberingService( $wpdb ), new SupplierRepository( $wpdb ) );
	}

	// ── DataVersion & SyncEngine ─────────────────────────────────────────────

	private function test_dataversion_defaults_and_bump(): void {
		$GLOBALS['_mock_options'] = [];
		$all = DataVersion::all();
		assert( count( $all ) === 8, 'DataVersion harus melacak 8 modul.' );
		assert( $all['stock'] === 0 && $all['dashboard'] === 0, 'Versi awal semua modul harus 0.' );

		DataVersion::bump( 'stock' );
		assert( DataVersion::get( 'stock' ) === 1, 'bump(stock) harus menaikkan versi stock.' );
		assert( DataVersion::get( 'dashboard' ) === 1, 'bump modul lain harus ikut menaikkan dashboard.' );

		DataVersion::bump( 'dashboard' );
		assert( DataVersion::get( 'dashboard' ) === 2, 'bump(dashboard) menaikkan dashboard saja.' );
		assert( DataVersion::get( 'stock' ) === 1, 'bump(dashboard) tidak boleh menyentuh stock.' );

		DataVersion::bump( 'sales', 'stock' );
		assert( DataVersion::get( 'sales' ) === 1 && DataVersion::get( 'stock' ) === 2, 'bump multi-modul harus menaikkan keduanya.' );
		echo "  [PASS] test_dataversion_defaults_and_bump\n";
	}

	private function test_syncengine_hooks_and_routes(): void {
		$GLOBALS['_mock_hooks'] = [];
		SyncEngine::register();
		$tags = array_map( static fn( $h ) => $h[0] . ':' . $h[1], $GLOBALS['_mock_hooks'] );
		assert( in_array( 'action:wp_ajax_sb_data_versions', $tags, true ), 'Endpoint versi data harus terdaftar.' );
		assert( in_array( 'action:wp_ajax_sb_fe_fragment', $tags, true ), 'Endpoint fragmen harus terdaftar.' );

		$routes = SyncEngine::fragment_routes();
		foreach ( DataVersion::modules() as $module ) {
			assert( isset( $routes[ $module ] ), "Rute fragmen modul {$module} harus ada." );
		}
		echo "  [PASS] test_syncengine_hooks_and_routes\n";
	}

	private function test_ajax_versions_endpoint(): void {
		// Endpoint sinkron wajib capability staf + nonce sb_sync
		// (batch SEDANG B) — login saja tidak lagi cukup.
		$this->loginWithCaps( [ 'sb_view_purchasing' ] );
		$_POST = $_REQUEST = [ '_ajax_nonce' => wp_create_nonce( SyncEngine::NONCE_ACTION ) ];
		try {
			SyncEngine::ajax_versions();
			assert( false, 'ajax_versions harus menjawab lewat wp_send_json_success (pengecualian mock).' );
		} catch ( \SB_Test_Json_Exception $e ) {
			assert( $e->payload['success'] === true, 'Endpoint versi harus sukses untuk user login.' );
			assert( isset( $e->payload['data']['versions']['purchasing'] ), 'Payload harus memuat peta versi per modul.' );
		}
		$this->resetState();
		echo "  [PASS] test_ajax_versions_endpoint\n";
	}

	// ── PO penuh dari /pembelian/ ────────────────────────────────────────────

	private function test_po_create_update_approve_via_frontend(): void {
		$result = PurchasingFrontend::processPoSave( [
			'supplier_id'  => 1,
			'warehouse_id' => 1,
			'po_date'      => date( 'Y-m-d' ),
			'items'        => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => '10', 'unit_cost' => '50000', 'discount_amount' => '0' ],
			],
		] );
		$this->po_id = (int) $result['frag_params']['po_id'];
		assert( $this->po_id > 0, 'processPoSave harus membuat draft PO baru.' );
		$po = $this->po_service()->find( $this->po_id );
		assert( $po !== null && $po['status'] === 'draft', 'PO baru harus berstatus draft.' );
		assert( (int) $po['grand_total'] === 500000, 'Total PO harus 10 × 50.000 = 500.000. Dapat: ' . $po['grand_total'] );

		// Ubah draft: qty 10 → 4.
		PurchasingFrontend::processPoSave( [
			'po_id'        => $this->po_id,
			'supplier_id'  => 1,
			'warehouse_id' => 1,
			'po_date'      => date( 'Y-m-d' ),
			'items'        => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => '4', 'unit_cost' => '50000', 'discount_amount' => '0' ],
			],
		] );
		$po = $this->po_service()->find( $this->po_id );
		assert( (int) $po['grand_total'] === 200000, 'Total PO setelah ubah harus 4 × 50.000 = 200.000. Dapat: ' . $po['grand_total'] );

		// 0.17.11 Gel.2 (M7): penyetuju PO harus berbeda dari pembuat.
		// Stub get_current_user_id() selalu 1, jadi processPoSave
		// mencatat created_by = 1 dan processPoApprove juga memakai
		// user 1 — fixture ini menandai PO dibuat rekan lain (10)
		// supaya persetujuan oleh user login (1) sah. T-04 (0.17.24):
		// pengedit terakhir (updated_by) juga ditandai rekan lain,
		// karena pengedit terakhir pun tidak boleh menyetujui.
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'sb_purchase_orders', [ 'created_by' => 10, 'updated_by' => 10 ], [ 'id' => $this->po_id ] );

		// 0.17.61: approve PO hanya pemegang sb_approve_po (Owner).
		$this->loginWithCaps( [ 'sb_approve_po' ] );
		PurchasingFrontend::processPoApprove( [ 'po_id' => $this->po_id ] );
		$po = $this->po_service()->find( $this->po_id );
		assert( $po['status'] === 'disetujui', 'PO harus disetujui lewat processPoApprove.' );
		echo "  [PASS] test_po_create_update_approve_via_frontend\n";
	}

	private function test_update_draft_rejected_after_approve(): void {
		$thrown = false;
		try {
			$this->po_service()->updateDraft( $this->po_id, [
				'supplier_id'  => 1,
				'warehouse_id' => 1,
				'po_date'      => date( 'Y-m-d' ),
				'items'        => [
					[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 1, 'unit_cost' => 1000 ],
				],
			] );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'updateDraft pada PO yang sudah disetujui harus ditolak.' );
		echo "  [PASS] test_update_draft_rejected_after_approve\n";
	}

	private function test_ajax_po_save_success_and_cap_denial(): void {
		// Tanpa cap → JSON error 403.
		$this->loginWithCaps( [ 'sb_view_purchasing' ] );
		$_POST = $_REQUEST = [ '_wpnonce' => wp_create_nonce( 'sb_po_save' ) ];
		try {
			PurchasingFrontend::ajaxPoSave();
			assert( false, 'ajaxPoSave tanpa cap harus menjawab error.' );
		} catch ( \SB_Test_Json_Exception $e ) {
			assert( $e->payload['success'] === false, 'Tanpa sb_manage_purchasing jawaban harus error.' );
		}

		// Dengan cap + nonce benar → JSON sukses + fragmen purchasing + versi naik.
		$before = DataVersion::get( 'purchasing' );
		$this->loginWithCaps( [ 'sb_view_purchasing', 'sb_manage_purchasing' ] );
		$_POST = $_REQUEST = [
			'_wpnonce'     => wp_create_nonce( 'sb_po_save' ),
			'supplier_id'  => 1,
			'warehouse_id' => 1,
			'po_date'      => date( 'Y-m-d' ),
			'items'        => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => '2', 'unit_cost' => '75000', 'discount_amount' => '0' ],
			],
		];
		try {
			PurchasingFrontend::ajaxPoSave();
			assert( false, 'ajaxPoSave harus menjawab lewat wp_send_json_success (pengecualian mock).' );
		} catch ( \SB_Test_Json_Exception $e ) {
			assert( $e->payload['success'] === true, 'ajaxPoSave dengan cap harus sukses.' );
			assert( str_contains( (string) $e->payload['data']['message'], 'Draf PO' ), 'Pesan sukses harus menyebut draft PO.' );
			assert( isset( $e->payload['data']['fragments']['purchasing'] ), 'Jawaban AJAX harus memuat fragmen purchasing.' );
			assert( DataVersion::get( 'purchasing' ) > $before, 'Versi data purchasing harus naik setelah simpan AJAX.' );
		}
		$this->resetState();
		echo "  [PASS] test_ajax_po_save_success_and_cap_denial\n";
	}

	private function test_supplier_save_via_frontend(): void {
		PurchasingFrontend::processSupplierSave( [
			'code' => 'SUP-002', 'name' => 'PT Sumber Baja', 'phone' => '021-111', 'address' => 'Jakarta', 'notes' => '',
		] );
		global $wpdb;
		$found = ( new SupplierRepository( $wpdb ) )->findByCode( 'SUP-002' );
		assert( $found !== null && $found['name'] === 'PT Sumber Baja', 'Supplier baru harus tersimpan lewat processSupplierSave.' );
		echo "  [PASS] test_supplier_save_via_frontend\n";
	}

	// ── Master data dari /stok/ ──────────────────────────────────────────────

	private function test_product_and_master_save_via_frontend(): void {
		StockFrontend::processProductSave( [
			'sku' => 'BJA-002', 'barcode' => '', 'name' => 'Besi Hollow 4x4', 'category_id' => 0,
			'base_unit_id' => 1, 'thickness_mm' => '', 'cost_price' => '40000',
			'sell_price_retail' => '55000', 'sell_price_wholesale' => '52000', 'sell_price_project' => '50000', 'min_stock' => '5',
		] );
		$product = ( new ProductRepository() )->find_by_sku( 'BJA-002' );
		assert( $product !== null && $product['name'] === 'Besi Hollow 4x4', 'Barang baru harus tersimpan lewat processProductSave.' );
		assert( (int) $product['sell_price_retail'] === 55000, 'Harga retail harus ter-parse dari format rupiah.' );

		StockFrontend::processMasterSave( [ 'entity' => 'category', 'name' => 'Besi Beton' ] );
		StockFrontend::processMasterSave( [ 'entity' => 'unit', 'code' => 'KG', 'name' => 'Kilogram' ] );
		StockFrontend::processMasterSave( [ 'entity' => 'warehouse', 'code' => 'GDG-2', 'name' => 'Gudang Dua', 'address' => 'Bekasi' ] );
		$repo = new MasterDataRepository();
		$categories = $repo->list_categories();
		assert( array_filter( $categories, static fn( $c ) => $c['name'] === 'Besi Beton' ) !== [], 'Kategori baru harus tersimpan.' );
		$units = $repo->list_units();
		$kg = array_values( array_filter( $units, static fn( $u ) => strtolower( (string) $u['code'] ) === 'kg' ) );
		assert( $kg !== [], 'Satuan KG harus tersimpan (kode tersimpan lowercase via sanitize_key).' );

		StockFrontend::processMasterSave( [
			'entity' => 'conversion', 'product_id' => 1, 'from_unit_id' => (int) $kg[0]['id'], 'to_unit_id' => 1, 'multiplier' => '12',
		] );
		assert( $repo->list_conversions() !== [], 'Konversi satuan harus tersimpan.' );
		echo "  [PASS] test_product_and_master_save_via_frontend\n";
	}

	private function test_master_delete_guard_for_unit_in_use(): void {
		$thrown = false;
		try {
			( new MasterDataRepository() )->delete_unit( 1 ); // BTG dipakai produk BJA-001.
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Menghapus satuan yang dipakai produk harus ditolak.' );
		echo "  [PASS] test_master_delete_guard_for_unit_in_use\n";
	}

	// ── Master pelanggan / karyawan / komponen gaji ─────────────────────────

	private function test_customer_save_via_frontend(): void {
		// T-02 (0.17.23): menetapkan batas kredit hanya
		// Owner/Admin — tes ini bertindak sebagai Admin.
		$this->loginWithCaps( [ 'sb_process_sale', 'sb_manage_special_customers' ] );
		SalesFrontend::processCustomerSave( [
			'code' => 'CUST-001', 'name' => 'CV Maju Bersama', 'phone' => '0812', 'address' => 'Depok',
			'credit_limit' => '10000000', 'notes' => '',
		] );
		global $wpdb;
		$found = ( new CustomerRepository( $wpdb ) )->findByCode( 'CUST-001' );
		assert( $found !== null && (int) $found['credit_limit'] === 10000000, 'Pelanggan baru harus tersimpan dengan limit kredit ter-parse.' );
		echo "  [PASS] test_customer_save_via_frontend\n";
	}

	private function test_employee_save_via_frontend(): void {
		$result = HrFrontend::processEmployeeSave( [
			'name' => 'Andi Pratama', 'position' => 'Marketing', 'employee_code' => 'EMP-101',
		] );
		$id = (int) $result['frag_params']['employee_id'];
		assert( $id > 0, 'processEmployeeSave harus membuat karyawan baru.' );
		$employee = ( new EmployeeRepository() )->find( $id );
		assert( $employee !== null && $employee['name'] === 'Andi Pratama', 'Karyawan baru harus terbaca kembali.' );
		echo "  [PASS] test_employee_save_via_frontend\n";
	}

	private function test_payroll_component_crud_via_frontend(): void {
		PayrollFrontend::processComponentSave( [
			'code' => 'tunj_mkn', 'name' => 'Tunjangan Makan', 'kind' => 'potongan',
			'calc_type' => 'manual', 'calc_value' => '',
		] );
		$service = new PayrollComponentService();
		$list = $service->listComponents( 'potongan', false );
		$created = array_values( array_filter( $list, static fn( $c ) => $c['code'] === 'tunj_mkn' ) );
		assert( $created !== [], 'Komponen gaji baru harus tersimpan lewat processComponentSave.' );
		$id = (int) $created[0]['id'];

		PayrollFrontend::processComponentToggle( [ 'component_id' => $id, 'active' => 0 ] );
		assert( (int) $service->getComponent( $id )['is_active'] === 0, 'Toggle harus menonaktifkan komponen.' );

		PayrollFrontend::processComponentDelete( [ 'component_id' => $id ] );
		assert( $service->getComponent( $id ) === null, 'Komponen harus terhapus lewat processComponentDelete.' );
		echo "  [PASS] test_payroll_component_crud_via_frontend\n";
	}

	// ── Pengaturan toko ──────────────────────────────────────────────────────

	private function test_settings_save_and_page(): void {
		SettingsFrontend::processSave( [ 'store_name' => 'Sagara Baja Uji', 'store_phone' => '021-777' ] );
		$all = SettingsRepository::get_all();
		assert( $all['store_name'] === 'Sagara Baja Uji', 'processSave harus menyimpan nama toko.' );

		$first  = SettingsFrontend::ensure_page();
		$second = SettingsFrontend::ensure_page();
		assert( $first > 0 && $first === $second, 'ensure_page pengaturan harus idempoten.' );
		assert( str_contains( SettingsFrontend::page_url(), '/pengaturan/' ), 'URL pengaturan harus /pengaturan/.' );

		$this->loginWithCaps( [ 'sb_view_sales' ] );
		$html = SettingsFrontend::render_shortcode();
		assert( str_contains( $html, 'Akses Ditolak' ), 'Tanpa sb_manage_settings halaman pengaturan harus ditolak.' );
		$this->loginWithCaps( [ 'sb_manage_settings' ] );
		$html = SettingsFrontend::render_shortcode();
		assert( str_contains( $html, 'Sagara Baja Uji' ), 'Form pengaturan harus memuat nilai tersimpan.' );
		assert( str_contains( $html, 'data-sb-form' ), 'Form pengaturan harus memakai pengiriman AJAX (data-sb-form).' );
		$this->resetState();
		echo "  [PASS] test_settings_save_and_page\n";
	}

	private function test_fragments_render_for_all_modules(): void {
		$this->loginWithCaps( [
			'sb_view_purchasing', 'sb_manage_purchasing', 'sb_view_inventory', 'sb_manage_inventory',
			'sb_view_payroll', 'sb_view_financial_reports', 'sb_view_accounting', 'sb_manage_settings',
			'sb_view_sales', 'sb_process_sale', 'sb_view_employees', 'sb_receive_goods', 'sb_pay_supplier', 'sb_approve_po',
		] );
		$purchasing = SyncEngine::render_fragment( 'purchasing', [] );
		assert( str_contains( $purchasing, 'PO-SB/' ) || str_contains( $purchasing, 'Pembelian' ), 'Fragmen purchasing harus merender daftar PO.' );
		$stock = SyncEngine::render_fragment( 'stock', [ 'view' => 'master', 'master_tab' => 'units' ] );
		assert( str_contains( $stock, 'BTG' ), 'Fragmen stok (tab satuan) harus memuat satuan BTG.' );
		$payroll = SyncEngine::render_fragment( 'payroll', [ 'view' => 'components' ] );
		assert( str_contains( $payroll, 'Komponen Gaji' ), 'Fragmen payroll (komponen) harus merender daftar komponen.' );
		$settings = SyncEngine::render_fragment( 'settings', [] );
		assert( str_contains( $settings, 'Sagara Baja Uji' ), 'Fragmen settings harus memuat nama toko tersimpan.' );
		$dashboard = SyncEngine::render_fragment( 'dashboard', [] );
		assert( $dashboard !== '', 'Fragmen dashboard tidak boleh kosong.' );
		$tiles = DashboardFrontend::tiles_for_current_user();
		$settings_tile = array_values( array_filter( $tiles, static fn( $t ) => $t['key'] === 'pengaturan' ) );
		assert( $settings_tile !== [], 'Tile Pengaturan harus tampil untuk pemegang sb_manage_settings.' );
		assert( str_contains( (string) $settings_tile[0]['url'], '/pengaturan/' ), 'Tile Pengaturan di dashboard harus mengarah ke /pengaturan/.' );
		$this->resetState();
		echo "  [PASS] test_fragments_render_for_all_modules\n";
	}
}
