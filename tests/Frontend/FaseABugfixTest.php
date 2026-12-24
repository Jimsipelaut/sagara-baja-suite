<?php
namespace SagaraBaja\Tests\Frontend;

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Modules\Attendance\Frontend\ScanFrontend;
use SagaraBaja\Modules\Hr\Frontend\HrFrontend;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Purchasing\Frontend\PurchasingFrontend;
use SagaraBaja\Modules\Purchasing\Services\GoodsReceiptService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Purchasing\Services\SupplierPaymentService;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * FaseABugfixTest — Fase A (0.17.1), tiga bug laporan pengujian user
 * 6 Des 2026.
 *
 *  1. Stepper PO tidak pernah sampai Selesai: po_stage() mengembalikan
 *     4 (indeks tahap Selesai) untuk PO diterima + lunas, sehingga
 *     Selesai hanya ter-highlight sebagai "semasa", bukan tercentang.
 *     Kini mengembalikan 5 (= jumlah tahap) dan stepper menandai semua
 *     tahap selesai; sale_stage() mengikuti pola yang sama (4).
 *  2. Font tombol tautan tak terlihat sampai hover: aturan `.sb-app a`
 *     (0,1,1) mengalahkan `.sb-btn` (0,1,0) sehingga teks biru di atas
 *     latar biru. Kini aturan tautan memakai `:not(.sb-btn)`.
 *  3. Scan "Akun Belum Ditautkan": karyawan tanpa user_id kini ditandai
 *     jelas di daftar karyawan (wp-admin + front-end) dan halaman scan
 *     memberi pintas ke daftar karyawan bagi pengelola.
 */
class FaseABugfixTest {

	private int $po_id = 0;
	private int $sale_id = 0;
	private int $linked_emp_id = 0;
	private int $unlinked_emp_id = 0;

	public function run(): void {
		$this->setupData();
		$this->test_po_stage_mapping_completed();
		$this->test_stepper_all_done_when_complete();
		$this->test_po_detail_completed_shows_done_stepper_and_notice();
		$this->test_sale_stage_mapping_completed();
		$this->test_button_css_anchor_exclusion();
		$this->test_scan_unlinked_manager_sees_shortcut();
		$this->test_hr_frontend_list_flags_unlinked();
	}

	private function resetState(): void {
		$GLOBALS['_mock_caps']      = [];
		$GLOBALS['_mock_logged_in'] = false;
		$GLOBALS['_mock_filters']   = [];
		unset( $_GET['po_id'], $_GET['status'], $_GET['view'], $_GET['sale_id'], $_GET['section'], $_GET['tab'], $_GET['employee_id'] );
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

		$this->po_id = $this->po_service()->createDraft( [
			'supplier_id'  => 1,
			'warehouse_id' => 1,
			'po_date'      => date( 'Y-m-d' ),
			'items'        => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000 ],
			],
		] );

		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		$sales     = new SaleService( $wpdb, $numbering, $stock );
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/FAB', 1, 45000, 'Stok awal uji Fase A' );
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

		// Karyawan tertaut (user_id mock = 1) + karyawan belum tertaut.
		// ID diambil dari hasil create() — MockWPDB tidak menjamin id 1.
		$this->linked_emp_id   = ( new EmployeeRepository() )->create( [ 'name' => 'Budi Santoso', 'position' => 'Kasir', 'user_id' => 1 ] );
		$this->unlinked_emp_id = ( new EmployeeRepository() )->create( [ 'name' => 'Sari Wulandari', 'position' => 'Petugas Gudang' ] );
	}

	/** Label tahap semasa dari markup stepper (li.is-current). */
	private function current_stage_label( string $html ): string {
		if ( preg_match( '/is-current"[^>]*>\s*<span class="sb-step-dot">[^<]*<\/span>\s*<span class="sb-step-label">([^<]+)</', $html, $m ) ) {
			return $m[1];
		}
		return '';
	}

	private function count_done_stages( string $html ): int {
		return substr_count( $html, 'is-done' );
	}

	private function test_po_stage_mapping_completed(): void {
		$out = [ 'outstanding' => 100 ];
		assert( PurchasingFrontend::po_stage( [ 'status' => 'draft' ], $out ) === 0, 'Draft = tahap 0.' );
		assert( PurchasingFrontend::po_stage( [ 'status' => 'disetujui' ], $out ) === 2, 'Disetujui = tahap 2.' );
		assert( PurchasingFrontend::po_stage( [ 'status' => 'diterima_sebagian' ], $out ) === 2, 'Diterima sebagian = tahap 2.' );
		assert( PurchasingFrontend::po_stage( [ 'status' => 'diterima' ], $out ) === 3, 'Diterima + sisa hutang = tahap 3.' );
		assert( PurchasingFrontend::po_stage( [ 'status' => 'diterima' ], [ 'outstanding' => 0 ] ) === 5, 'Diterima + lunas = semua selesai (5), bukan 4.' );
		echo "  [PASS] test_po_stage_mapping_completed\n";
	}

	private function test_stepper_all_done_when_complete(): void {
		$stages = [ 'Draft', 'Disetujui', 'Penerimaan Barang', 'Pembayaran', 'Selesai' ];
		$done   = AppShell::stepper( $stages, 5 );
		assert( $this->count_done_stages( $done ) === 5, 'Stepper selesai harus mencentang 5/5 tahap. Dapat: ' . $this->count_done_stages( $done ) . '.' );
		assert( $this->current_stage_label( $done ) === '', 'Stepper selesai tidak boleh punya tahap semasa.' );
		assert( str_contains( $done, '>Selesai<' ) && str_contains( $done, '✓' ), 'Tahap Selesai harus tercentang (✓).' );

		$almost = AppShell::stepper( $stages, 4 );
		assert( $this->count_done_stages( $almost ) === 4, 'Stepper tahap 4 harus mencentang 4 tahap.' );
		assert( $this->current_stage_label( $almost ) === 'Selesai', 'Tahap 4 yang lama: Selesai hanya semasa (ini bug yang diperbaiki di po_stage).' );
		echo "  [PASS] test_stepper_all_done_when_complete\n";
	}

	private function test_po_detail_completed_shows_done_stepper_and_notice(): void {
		global $wpdb;
		$po_svc = $this->po_service();
		$po_svc->approve( $this->po_id );
		$items = $po_svc->getItems( $this->po_id );
		$gr    = new GoodsReceiptService( $wpdb, new NumberingService( $wpdb ), new StockService( $wpdb ), $po_svc );
		$gr->receive( $this->po_id, [
			[ 'po_item_id' => (int) $items[0]['id'], 'qty_received' => 10 ],
		], 1, 'Terima penuh uji Fase A' );
		$po = $po_svc->find( $this->po_id );
		assert( $po['status'] === 'diterima', 'PO harus berstatus diterima setelah terima penuh. Dapat: ' . ( $po['status'] ?? '' ) . '.' );
		$pay = new SupplierPaymentService( $wpdb, new NumberingService( $wpdb ), $po_svc, new SupplierRepository( $wpdb ) );
		$out = $pay->getOutstanding( $this->po_id );
		$pay->recordPayment( $this->po_id, [
			'amount'     => (int) $out['outstanding'],
			'method'     => 'tunai',
			'created_by' => 1,
		] );
		$out = $pay->getOutstanding( $this->po_id );
		assert( (int) $out['outstanding'] === 0, 'PO harus lunas setelah bayar penuh. Sisa: ' . $out['outstanding'] . '.' );

		$this->loginWithCaps( [ 'sb_view_purchasing', 'sb_manage_purchasing', 'sb_receive_goods', 'sb_pay_supplier', 'sb_approve_po' ] );
		$detail = PurchasingFrontend::render_fragment( [ 'view' => '', 'po_id' => $this->po_id, 'status' => '', 'supplier_edit' => 0 ] );
		assert( $this->count_done_stages( $detail ) === 5, 'Detail PO lunas harus mencentang 5/5 tahap stepper. Dapat: ' . $this->count_done_stages( $detail ) . '.' );
		assert( $this->current_stage_label( $detail ) === '', 'Detail PO lunas tidak boleh punya tahap semasa.' );
		assert( str_contains( $detail, 'PO selesai' ), 'Detail PO lunas harus menampilkan pemberitahuan selesai.' );
		assert( ! str_contains( $detail, 'href="#sb-po-pay"' ), 'Detail PO lunas tidak boleh lagi menawarkan aksi Catat Pembayaran.' );
		echo "  [PASS] test_po_detail_completed_shows_done_stepper_and_notice\n";
	}

	private function test_sale_stage_mapping_completed(): void {
		assert( SalesFrontend::sale_stage( [ 'status' => 'terbit', 'stock_pending' => 1 ], false, 100 ) === 1, 'Terbit antrean kasir = tahap 1.' );
		assert( SalesFrontend::sale_stage( [ 'status' => 'terbit', 'stock_pending' => 0 ], true, 100 ) === 2, 'Stok keluar kasbon + sisa = tahap 2.' );
		assert( SalesFrontend::sale_stage( [ 'status' => 'terbit' ], true, 0 ) === 4, 'Terbit tanpa sisa = semua selesai (4).' );
		assert( SalesFrontend::sale_stage( [ 'status' => 'lunas' ], true, 0 ) === 4, 'Status lunas = semua selesai (4), kasir cetak.' );
		$done = AppShell::stepper( [ 'Nota/Invoice Terbit', 'Antrean Kasir', 'Lunas — Stok + Surat Jalan Keluar', 'Kasir Cetak' ], 4 );
		assert( $this->count_done_stages( $done ) === 4, 'Stepper penjualan lunas harus mencentang 4/4 tahap.' );
		echo "  [PASS] test_sale_stage_mapping_completed\n";
	}

	private function test_button_css_anchor_exclusion(): void {
		$css = (string) file_get_contents( SB_PLUGIN_DIR . 'assets/css/sb-frontend.css' );
		assert( $css !== '', 'Stylesheet sb-frontend.css harus terbaca.' );

		// Aturan tautan umum WAJIB mengecualikan tombol: tanpa :not(.sb-btn),
		// `.sb-app a` (0,1,1) mengalahkan `.sb-btn` (0,1,0) dan teks tombol
		// tautan jadi biru di atas latar biru.
		assert( str_contains( $css, '.sb-app a:not(.sb-btn)' ), 'CSS harus memakai .sb-app a:not(.sb-btn) agar warna tombol tautan tidak tertimpa.' );

		// Tidak boleh ada lagi aturan warna tautan umum yang menyentuh .sb-btn.
		if ( preg_match_all( '/([^{}]+)\{[^}]*color\s*:/', $css, $m ) ) {
			foreach ( $m[1] as $selector ) {
				$selector = trim( (string) $selector );
				if ( str_contains( $selector, '.sb-app a' ) && ! str_contains( $selector, ':not(.sb-btn)' ) ) {
					assert( false, 'Aturan warna tautan tanpa pengecualian .sb-btn ditemukan: ' . $selector );
				}
			}
		}

		// Tiap varian tombol harus mendeklarasikan warna teksnya sendiri
		// (kontras terhadap latarnya), bukan mengandalkan warisan tautan.
		$variants = [
			'.sb-btn'            => '#fff',
			'.sb-btn-ghost'      => 'var(--sb-blue)',
			'.sb-btn-secondary'  => 'var(--sb-blue-dark)',
			'.sb-btn-danger'     => 'var(--sb-danger)',
		];
		foreach ( $variants as $cls => $color ) {
			$pattern = '/' . preg_quote( $cls, '/' ) . '\s*\{[^}]*color\s*:\s*' . preg_quote( $color, '/' ) . '/';
			assert( preg_match( $pattern, $css ) === 1, 'CSS harus mendeklarasikan ' . $cls . ' dengan warna teks ' . $color . '.' );
		}
		echo "  [PASS] test_button_css_anchor_exclusion\n";
	}

	private function test_scan_unlinked_manager_sees_shortcut(): void {
		// Akun login mock = user_id 1; lepas tautannya supaya halaman scan
		// masuk ke tampilan "Akun Belum Ditautkan".
		$repo = new EmployeeRepository();
		$repo->update( $this->linked_emp_id, [ 'user_id' => null ] );

		// 0.17.53: Pengelola (cap kelola karyawan) → halaman scan QR
		// karyawan (alur utama admin), walau akunnya belum tertaut.
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = [ 'sb_record_attendance' => true, 'sb_manage_employees' => true ];
		$html = ScanFrontend::render_shortcode();
		assert( str_contains( $html, 'Scan QR Karyawan' ), 'Pengelola harus melihat halaman scan QR karyawan.' );
		assert( str_contains( $html, 'Buka Kamera Scan' ), 'Halaman scan admin harus punya tombol kamera.' );
		// Mode diri sendiri: akun belum tertaut → pesan + tombol pintas.
		$_GET['mode'] = 'self';
		$html = ScanFrontend::render_shortcode();
		unset( $_GET['mode'] );
		assert( str_contains( $html, 'Akun Belum Ditautkan' ), 'Akun belum ditautkan harus melihat pesan tautan.' );
		assert( str_contains( $html, 'Buka Daftar Karyawan' ), 'Pengelola harus melihat tombol pintas ke daftar karyawan.' );
		assert( ! str_contains( $html, 'Nilai Barcode' ), 'Akun belum ditautkan tidak boleh melihat form scan.' );

		// Karyawan biasa (tanpa cap kelola) → pesan saja, tanpa pintas.
		$GLOBALS['_mock_caps'] = [ 'sb_record_attendance' => true ];
		$html = ScanFrontend::render_shortcode();
		assert( str_contains( $html, 'Akun Belum Ditautkan' ), 'Karyawan biasa tetap melihat pesan tautan.' );
		assert( ! str_contains( $html, 'Buka Daftar Karyawan' ), 'Karyawan biasa tidak boleh melihat pintas admin.' );

		// Tautkan lagi → form scan normal.
		$repo->update( $this->linked_emp_id, [ 'user_id' => 1 ] );
		$GLOBALS['_mock_caps'] = [ 'sb_record_attendance' => true ];
		$html = ScanFrontend::render_shortcode();
		assert( str_contains( $html, 'Nilai Barcode' ), 'Karyawan tertaut harus melihat form scan.' );
		echo "  [PASS] test_scan_unlinked_manager_sees_shortcut\n";
	}

	private function test_hr_frontend_list_flags_unlinked(): void {
		$this->loginWithCaps( [ 'sb_view_employees', 'sb_manage_employees' ] );
		$html = HrFrontend::render_fragment( [ 'view' => '', 'employee_id' => 0, 'tab' => 'data', 'section' => 'karyawan', 'month' => '', 's' => '' ] );
		assert( str_contains( $html, 'Akun Login' ), 'Daftar karyawan front-end harus punya kolom Akun Login.' );
		assert( str_contains( $html, 'Tertaut' ), 'Karyawan tertaut harus ditandai Tertaut.' );
		assert( str_contains( $html, 'Belum tertaut' ), 'Karyawan tanpa akun harus ditandai Belum tertaut.' );
		echo "  [PASS] test_hr_frontend_list_flags_unlinked\n";
	}
}
