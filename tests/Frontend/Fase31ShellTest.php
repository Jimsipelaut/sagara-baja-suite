<?php
namespace SagaraBaja\Tests\Frontend;

use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Hr\Frontend\HrFrontend;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Inventory\Frontend\StockFrontend;
use SagaraBaja\Modules\Purchasing\Frontend\PurchasingFrontend;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * Fase31ShellTest — Fase 3.1 (alur & tampilan front-end, 0.15.0).
 *
 * Yang diuji:
 *  - AppShell: bar atas bermerek (logo + nama toko + nav per capability
 *    + status aktif + nama user + keluar) dan sakelar matinya (filter
 *    'sb_app_shell_enabled').
 *  - Stepper PO: pemetaan tahap po_stage() + render detail PO draft
 *    (aksi utama Setujui) dan PO disetujui (tahap semasa Penerimaan
 *    Barang, aksi utama Terima Barang).
 *  - Tab: Pembelian (Daftar PO | Supplier), Stok (Stok | Mutasi |
 *    Master Data), Karyawan (Karyawan | Absensi & Izin) — berpindah via
 *    fragmen (render_fragment dengan params tab/section).
 *  - Stepper Penjualan ringkas: sale_stage() + detail penjualan terbit.
 *  - Aset: sb-sync.js memuat navigasi fragmen (data-sb-nav, pushState,
 *    popstate, data-sb-nav-form, frag_params) dan CSS memuat kelas
 *    kerangka (appbar, stepper, tabs, tombol primer, next-action).
 */
class Fase31ShellTest {

	private int $po_id = 0;
	private int $sale_id = 0;

	public function run(): void {
		$this->setupData();
		$this->test_app_shell_bar_brand_nav_user();
		$this->test_app_shell_nav_respects_caps();
		$this->test_app_shell_filter_switch_disables_bar();
		$this->test_po_stage_mapping();
		$this->test_po_detail_stepper_draft_then_approved();
		$this->test_purchasing_tabs_render();
		$this->test_stock_tabs_render();
		$this->test_hr_section_tabs_render();
		$this->test_sale_stage_mapping_and_detail_stepper();
		$this->test_dashboard_shortcode_has_shell_bar();
		$this->test_sync_js_fragment_navigation();
		$this->test_css_shell_classes();
	}

	private function resetState(): void {
		$GLOBALS['_mock_caps']      = [];
		$GLOBALS['_mock_logged_in'] = false;
		$GLOBALS['_mock_filters']   = [];
		unset( $_GET['po_id'], $_GET['status'], $_GET['view'], $_GET['sale_id'], $_GET['section'], $_GET['tab'] );
	}

	private function loginWithCaps( array $caps ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = array_fill_keys( $caps, true );
	}

	private function po_service(): PurchaseOrderService {
		global $wpdb;
		return new PurchaseOrderService( $wpdb, new NumberingService( $wpdb ), new SupplierRepository( $wpdb ) );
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
		$wpdb->insert( $wpdb->prefix . 'sb_products', [ 'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm', 'base_unit_id' => 1, 'category_id' => 0, 'cost_price' => 45000, 'sell_price_retail' => 60000, 'min_stock' => 0, 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [ 'id' => 1, 'code' => 'SUP-001', 'name' => 'PT Krakatau Steel', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [ 'id' => 1, 'code' => 'PLG-001', 'name' => 'CV Berkah Proyek', 'is_active' => 1 ] );

		// PO dibiarkan DRAFT dulu — tahap stepper-nya diuji sebelum dan
		// sesudah disetujui.
		$this->po_id = $this->po_service()->createDraft( [
			'supplier_id'  => 1,
			'warehouse_id' => 1,
			'po_date'      => date( 'Y-m-d' ),
			'items'        => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000 ],
			],
		] );

		// Penjualan terbit (publish) untuk stepper penjualan.
		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		$sales     = new SaleService( $wpdb, $numbering, $stock );
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/F31', 1, 45000, 'Stok awal uji Fase 3.1' );
		$this->sale_id = $sales->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 60000, 'discount_amount' => 0 ],
			],
		] );
		$sales->publish( $this->sale_id );

		( new EmployeeRepository() )->create( [ 'name' => 'Budi Santoso', 'position' => 'Kasir', 'base_salary' => 3000000 ] );
	}

	/** Label tahap semasa dari markup stepper (li.is-current). */
	private function current_stage_label( string $html ): string {
		if ( preg_match( '/is-current"[^>]*>\s*<span class="sb-step-dot">[^<]*<\/span>\s*<span class="sb-step-label">([^<]+)</', $html, $m ) ) {
			return $m[1];
		}
		return '';
	}

	private function test_app_shell_bar_brand_nav_user(): void {
		$this->loginWithCaps( [ 'sb_view_purchasing', 'sb_manage_settings', 'sb_view_sales' ] );
		$bar = AppShell::bar( 'pembelian' );
		assert( str_contains( $bar, 'sb-appbar' ), 'Bar atas harus memakai kelas sb-appbar.' );
		assert( str_contains( $bar, 'Sagara Baja' ), 'Bar harus memuat nama toko bawaan.' );
		assert( str_contains( $bar, 'logo.png' ), 'Bar harus memuat logo toko bawaan.' );
		assert( str_contains( $bar, 'Owner Sagara' ), 'Bar harus memuat nama user yang login.' );
		assert( str_contains( $bar, 'Keluar' ), 'Bar harus memuat tautan keluar.' );
		assert( str_contains( $bar, 'Pembelian' ) && str_contains( $bar, 'Pengaturan' ), 'Nav harus memuat modul sesuai capability.' );
		assert( preg_match( '/class="is-active"[^>]*>Pembelian/', $bar ) === 1, 'Nav Pembelian harus berstatus aktif di halaman Pembelian.' );
		echo "  [PASS] test_app_shell_bar_brand_nav_user\n";
	}

	private function test_app_shell_nav_respects_caps(): void {
		// 0.17.89 — Kasir: Meja Kasir + Penjualan saja (plus Dashboard).
		$this->loginWithCaps( [ 'sb_process_sale', 'sb_view_sales' ] );
		$bar = AppShell::bar( 'penjualan' );
		assert( str_contains( $bar, 'Meja Kasir' ), 'Kasir harus melihat nav Meja Kasir.' );
		assert( ! str_contains( $bar, 'Kasir (POS)' ), 'Kasir TIDAK boleh melihat nav POS.' );
		assert( str_contains( $bar, 'Penjualan' ), 'Kasir harus melihat nav Penjualan.' );
		assert( ! str_contains( $bar, 'Pembelian' ), 'Kasir TIDAK boleh melihat nav Pembelian.' );
		assert( ! str_contains( $bar, 'Pengaturan' ), 'Kasir TIDAK boleh melihat nav Pengaturan.' );
		assert( ! str_contains( $bar, 'Penggajian' ), 'Kasir TIDAK boleh melihat nav Penggajian.' );
		echo "  [PASS] test_app_shell_nav_respects_caps\n";
	}

	private function test_app_shell_filter_switch_disables_bar(): void {
		$this->loginWithCaps( [ 'sb_view_purchasing' ] );
		assert( AppShell::enabled() === true, 'AppShell bawaan harus aktif.' );
		$GLOBALS['_mock_filters']['sb_app_shell_enabled'] = static fn( $v ) => false;
		assert( AppShell::enabled() === false, 'Filter sb_app_shell_enabled=false harus mematikan bar bawaan.' );
		assert( AppShell::bar( 'pembelian' ) === '', 'Bar harus kosong bila sakelar mati (header WPCode mengambil alih).' );
		$GLOBALS['_mock_filters'] = [];
		assert( AppShell::enabled() === true, 'AppShell harus aktif lagi setelah filter dicabut.' );
		echo "  [PASS] test_app_shell_filter_switch_disables_bar\n";
	}

	private function test_po_stage_mapping(): void {
		$out = [ 'outstanding' => 100 ];
		assert( PurchasingFrontend::po_stage( [ 'status' => 'draft' ], $out ) === 0, 'Draft = tahap 0.' );
		assert( PurchasingFrontend::po_stage( [ 'status' => 'disetujui' ], $out ) === 2, 'Disetujui menunggu penerimaan = tahap 2.' );
		assert( PurchasingFrontend::po_stage( [ 'status' => 'diterima_sebagian' ], $out ) === 2, 'Diterima sebagian tetap tahap penerimaan (2).' );
		assert( PurchasingFrontend::po_stage( [ 'status' => 'diterima' ], $out ) === 3, 'Diterima + sisa hutang = tahap pembayaran (3).' );
		assert( PurchasingFrontend::po_stage( [ 'status' => 'diterima' ], [ 'outstanding' => 0 ] ) === 5, 'Diterima + lunas = semua tahap selesai (5).' );
		echo "  [PASS] test_po_stage_mapping\n";
	}

	private function test_po_detail_stepper_draft_then_approved(): void {
		// T11 (0.17.17): dilihat pemegang semua cap pembelian (Admin).
		$this->loginWithCaps( [ 'sb_view_purchasing', 'sb_manage_purchasing', 'sb_receive_goods', 'sb_pay_supplier', 'sb_approve_po' ] );

		$draft = PurchasingFrontend::render_fragment( [ 'view' => '', 'po_id' => $this->po_id, 'status' => '', 'supplier_edit' => 0 ] );
		assert( str_contains( $draft, 'sb-stepper' ), 'Detail PO harus memuat stepper tahapan.' );
		assert( str_contains( $draft, 'Penerimaan Barang' ) && str_contains( $draft, 'Pembayaran' ) && str_contains( $draft, 'Selesai' ), 'Stepper harus memuat semua label tahap PO.' );
		assert( $this->current_stage_label( $draft ) === 'Draft', 'PO draft: tahap semasa harus Draft. Dapat: ' . $this->current_stage_label( $draft ) );
		assert( str_contains( $draft, 'sb-next-action' ), 'Detail PO harus memuat kartu langkah berikutnya.' );
		assert( str_contains( $draft, 'sb_fe_po_approve' ), 'Aksi utama PO draft harus form Setujui PO.' );
		assert( str_contains( $draft, 'sb-breadcrumb' ), 'Detail PO harus memuat breadcrumb kerangka aplikasi.' );

		$this->po_service()->approve( $this->po_id );
		$approved = PurchasingFrontend::render_fragment( [ 'view' => '', 'po_id' => $this->po_id, 'status' => '', 'supplier_edit' => 0 ] );
		assert( $this->current_stage_label( $approved ) === 'Penerimaan Barang', 'PO disetujui: tahap semasa harus Penerimaan Barang. Dapat: ' . $this->current_stage_label( $approved ) );
		assert( str_contains( $approved, 'href="#sb-po-receive"' ), 'Aksi utama PO disetujui harus tombol Terima Barang ke form penerimaan.' );
		assert( str_contains( $approved, 'id="sb-po-receive"' ), 'Form penerimaan harus menjadi jangkar aksi utama.' );
		echo "  [PASS] test_po_detail_stepper_draft_then_approved\n";
	}

	private function test_purchasing_tabs_render(): void {
		$this->loginWithCaps( [ 'sb_view_purchasing', 'sb_manage_purchasing' ] );
		$list = PurchasingFrontend::render_fragment( [ 'view' => '', 'po_id' => 0, 'status' => '', 'supplier_edit' => 0 ] );
		assert( str_contains( $list, 'sb-tabs' ), 'Daftar PO harus memuat bilah tab.' );
		assert( str_contains( $list, 'Daftar PO' ) && str_contains( $list, 'Supplier' ), 'Tab Pembelian harus Daftar PO | Supplier.' );
		assert( str_contains( $list, 'data-sb-nav' ), 'Tab dan tautan daftar harus memakai navigasi fragmen (data-sb-nav).' );
		assert( ! str_contains( $list, 'Master Supplier' ), 'Tombol Master Supplier terpisah tidak boleh ada lagi (sudah jadi tab).' );

		$suppliers = PurchasingFrontend::render_fragment( [ 'view' => 'suppliers', 'po_id' => 0, 'status' => '', 'supplier_edit' => 0 ] );
		assert( preg_match( '/sb-tab is-active[^>]*>Supplier/', $suppliers ) === 1, 'Tab Supplier harus aktif di view supplier.' );
		echo "  [PASS] test_purchasing_tabs_render\n";
	}

	private function test_stock_tabs_render(): void {
		$this->loginWithCaps( [ 'sb_view_inventory' ] );
		$main = StockFrontend::render_fragment( [ 'view' => '', 'tab' => 'stok', 'warehouse_id' => 0 ] );
		assert( str_contains( $main, 'sb-tabs' ), 'Halaman stok harus memuat bilah tab.' );
		assert( str_contains( $main, 'Saldo' ) || str_contains( $main, 'Stok Menipis' ), 'Tab Stok harus memuat saldo/stok menipis.' );
		$mutasi = StockFrontend::render_fragment( [ 'view' => '', 'tab' => 'mutasi', 'warehouse_id' => 0 ] );
		assert( str_contains( $mutasi, 'Kartu Stok' ), 'Tab Mutasi harus memuat kartu stok.' );
		assert( ! str_contains( $mutasi, 'Stok Menipis' ), 'Tab Mutasi tidak boleh memuat seksi stok menipis.' );
		$master = StockFrontend::render_fragment( [ 'view' => 'master', 'master_tab' => 'products' ] );
		assert( str_contains( $master, 'Master Data' ) && str_contains( $master, 'sb-pills' ), 'Tab Master Data harus memuat sub-pil master.' );
		echo "  [PASS] test_stock_tabs_render\n";
	}

	private function test_hr_section_tabs_render(): void {
		$this->loginWithCaps( [ 'sb_view_employees', 'sb_record_attendance' ] );
		$karyawan = HrFrontend::render_fragment( [ 'view' => '', 'section' => 'karyawan' ] );
		assert( str_contains( $karyawan, 'sb-tabs' ), 'Halaman karyawan harus memuat bilah tab.' );
		assert( str_contains( $karyawan, 'Daftar Karyawan' ), 'Tab Karyawan harus memuat daftar karyawan.' );
		assert( ! str_contains( $karyawan, 'Rekap Absensi Bulanan' ), 'Tab Karyawan tidak boleh memuat rekap absensi.' );
		$absensi = HrFrontend::render_fragment( [ 'view' => '', 'section' => 'absensi' ] );
		assert( str_contains( $absensi, 'Rekap Absensi Bulanan' ), 'Tab Absensi & Izin harus memuat rekap absensi.' );
		assert( str_contains( $absensi, 'Pengajuan Izin' ), 'Tab Absensi & Izin harus memuat pengajuan izin/cuti.' );
		assert( ! str_contains( $absensi, 'Daftar Karyawan' ), 'Tab Absensi & Izin tidak boleh memuat daftar karyawan.' );
		echo "  [PASS] test_hr_section_tabs_render\n";
	}

	private function test_sale_stage_mapping_and_detail_stepper(): void {
		// 0.17.89: urutan tahap Terbit → Pembayaran → Lunas → Surat Jalan.
		assert( SalesFrontend::sale_stage( [ 'status' => 'terbit' ], false, 100 ) === 1, 'Terbit tanpa surat jalan = tahap Pembayaran (1).' );
		assert( SalesFrontend::sale_stage( [ 'status' => 'terbit' ], true, 100 ) === 2, 'Terbit + surat jalan + sisa tagihan = tahap Pembayaran (2).' );
		assert( SalesFrontend::sale_stage( [ 'status' => 'terbit' ], true, 0 ) === 4, 'Terbit + surat jalan + lunas = semua tahap selesai (4).' );
		assert( SalesFrontend::sale_stage( [ 'status' => 'lunas' ], true, 0 ) === 4, 'Status lunas = semua tahap selesai (4).' );

		$this->loginWithCaps( [ 'sb_view_sales', 'sb_process_sale' ] );
		$detail = SalesFrontend::render_fragment( [ 'view' => '', 'sale_id' => $this->sale_id, 'customer_edit' => 0 ] );
		assert( str_contains( $detail, 'sb-stepper' ), 'Detail penjualan harus memuat stepper.' );
		assert( $this->current_stage_label( $detail ) === 'Pembayaran', 'Penjualan terbit tanpa surat jalan: tahap semasa harus Pembayaran. Dapat: ' . $this->current_stage_label( $detail ) );
		assert( str_contains( $detail, 'href="#sb-sale-pay"' ), 'Aksi utama penjualan terbit harus Catat Pembayaran.' );
		echo "  [PASS] test_sale_stage_mapping_and_detail_stepper\n";
	}

	private function test_dashboard_shortcode_has_shell_bar(): void {
		$this->loginWithCaps( [ 'sb_view_sales' ] );
		$html = DashboardFrontend::render_shortcode();
		assert( str_contains( $html, 'sb-appbar' ), 'Dashboard harus dibungkus bar kerangka aplikasi.' );
		assert( preg_match( '/class="is-active"[^>]*>Beranda/', $html ) === 1, 'Nav Beranda role harus aktif di halaman Dashboard.' );
		echo "  [PASS] test_dashboard_shortcode_has_shell_bar\n";
	}

	private function test_sync_js_fragment_navigation(): void {
		$js = (string) file_get_contents( SB_PLUGIN_DIR . 'assets/js/sb-sync.js' );
		assert( str_contains( $js, 'data-sb-nav' ), 'sb-sync.js harus menangani tautan data-sb-nav.' );
		assert( str_contains( $js, 'data-sb-nav-form' ), 'sb-sync.js harus menangani form GET data-sb-nav-form.' );
		assert( str_contains( $js, 'pushState' ), 'sb-sync.js harus memperbarui URL via pushState.' );
		assert( str_contains( $js, 'popstate' ), 'sb-sync.js harus menangani tombol Back/Forward (popstate).' );
		assert( str_contains( $js, 'frag_params' ), 'sb-sync.js harus menyelaraskan data-sb-params dari frag_params respons form.' );
		echo "  [PASS] test_sync_js_fragment_navigation\n";
	}

	private function test_css_shell_classes(): void {
		$css = (string) file_get_contents( SB_PLUGIN_DIR . 'assets/css/sb-frontend.css' );
		foreach ( [ '.sb-appbar', '.sb-mainnav', '.sb-pagehead', '.sb-breadcrumb', '.sb-stepper', '.sb-tabs', '.sb-tab', '.sb-btn-primary', '.sb-btn-secondary', '.sb-btn-danger', '.sb-next-action', '.sb-pills' ] as $cls ) {
			assert( str_contains( $css, $cls ), 'CSS harus memuat kelas kerangka ' . $cls . '.' );
		}
		echo "  [PASS] test_css_shell_classes\n";
	}
}
