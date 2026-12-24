<?php
namespace SagaraBaja\Tests\Frontend;

use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;

/**
 * SalesFrontendTest — halaman Penjualan front-end (Fase 1, 0.9.0).
 *
 * Penjualan dibangun lewat SaleService asli (pola DeliveryNoteTest).
 * Yang diuji: tamu → ajakan login; tanpa cap → ditolak; daftar memuat
 * dokumen + nama pelanggan; detail memuat baris barang dan panel surat
 * jalan (form hanya untuk sb_process_sale); pembuatan halaman
 * /penjualan/ idempoten.
 */
class SalesFrontendTest {

	private int $sale_id = 0;
	private string $doc_number = '';

	public function run(): void {
		$this->setupData();
		$this->test_guest_sees_login_invitation();
		$this->test_no_cap_access_denied();
		$this->test_list_shows_sales_and_customer();
		$this->test_detail_shows_items_and_delivery_form();
		$this->test_detail_hides_form_without_process_cap();
		$this->test_ensure_page_idempotent();
	}

	private function resetState(): void {
		$GLOBALS['_mock_caps']      = [];
		$GLOBALS['_mock_logged_in'] = false;
		unset( $_GET['sale_id'] );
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

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [ 'id' => 1, 'sku' => 'HLO-4040', 'name' => 'Hollow Galvanis 40x40', 'base_unit_id' => 1, 'thickness_mm' => 1.2 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [ 'id' => 1, 'code' => 'PLG-001', 'name' => 'CV Berkah Proyek', 'is_active' => 1 ] );

		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		$sales     = new SaleService( $wpdb, $numbering, $stock );
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/FE', 1, 45000, 'Stok Awal Testing' );

		$this->sale_id = $sales->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 4, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$sales->publish( $this->sale_id );
		$sale = $sales->find( $this->sale_id );
		$this->doc_number = (string) $sale['doc_number'];
	}

	private function test_guest_sees_login_invitation(): void {
		$GLOBALS['_mock_logged_in'] = false;
		$html = SalesFrontend::render_shortcode();
		assert( str_contains( $html, 'Masuk (Login)' ), 'Tamu harus melihat ajakan login di halaman penjualan.' );
		assert( ! str_contains( $html, $this->doc_number ), 'Tamu tidak boleh melihat data penjualan.' );
		echo "  [PASS] test_guest_sees_login_invitation\n";
	}

	private function test_no_cap_access_denied(): void {
		$this->loginWithCaps( [ 'sb_record_attendance' ] );
		$html = SalesFrontend::render_shortcode();
		assert( str_contains( $html, 'Akses Ditolak' ), 'User tanpa sb_view_sales harus ditolak.' );
		assert( ! str_contains( $html, $this->doc_number ), 'User tanpa cap tidak boleh melihat dokumen.' );
		echo "  [PASS] test_no_cap_access_denied\n";
	}

	private function test_list_shows_sales_and_customer(): void {
		$this->loginWithCaps( [ 'sb_view_sales' ] );
		$list = SalesFrontend::list_sales();
		assert( count( $list ) === 1 && (int) $list[0]['id'] === $this->sale_id, 'list_sales harus memuat penjualan uji.' );

		$html = SalesFrontend::render_shortcode();
		assert( str_contains( $html, $this->doc_number ), 'Daftar harus memuat nomor dokumen.' );
		assert( str_contains( $html, 'CV Berkah Proyek' ), 'Daftar harus memuat nama pelanggan (bukan hanya ID).' );
		assert( str_contains( $html, 'Rp 200.000' ), 'Daftar harus memuat grand total terformat.' );
		assert( str_contains( $html, 'sb_fe_print_invoice' ), 'Daftar harus menaut cetak invoice front-end (sb_fe_).' );
		echo "  [PASS] test_list_shows_sales_and_customer\n";
	}

	// 0.17.89: surat jalan ditahan sampai lunas — penjualan uji ini
	// masih 'terbit', jadi panel menampilkan penahan, bukan form.
	private function test_detail_shows_items_and_delivery_form(): void {
		$this->loginWithCaps( [ 'sb_view_sales', 'sb_process_sale' ] );
		$_GET['sale_id'] = $this->sale_id;
		$html = SalesFrontend::render_shortcode();
		unset( $_GET['sale_id'] );
		assert( str_contains( $html, 'Hollow Galvanis 40x40' ), 'Detail harus memuat nama barang.' );
		assert( str_contains( $html, 'Surat Jalan' ), 'Detail harus memuat panel surat jalan.' );
		assert( str_contains( $html, 'ditahan sampai penjualan lunas' ), 'Penjualan belum lunas: surat jalan harus ditahan.' );
		assert( ! str_contains( $html, 'Terbitkan Surat Jalan' ), 'Penjualan belum lunas: form surat jalan TIDAK boleh tampil.' );

		// Sesudah lunas penuh, form terbit surat jalan muncul.
		$sales = new SaleService( $GLOBALS['wpdb'], new NumberingService( $GLOBALS['wpdb'] ), new StockService( $GLOBALS['wpdb'] ) );
		$sales->addPayment( $this->sale_id, [ 'amount' => 200000, 'method' => 'tunai' ] );
		$_GET['sale_id'] = $this->sale_id;
		$html = SalesFrontend::render_shortcode();
		unset( $_GET['sale_id'] );
		assert( str_contains( $html, 'Terbitkan Surat Jalan' ), 'Kasir (sb_process_sale) harus melihat form buat surat jalan sesudah lunas.' );
		assert( str_contains( $html, 'sb_fe_delivery_note_create' ), 'Form surat jalan harus memakai action front-end sb_fe_.' );
		echo "  [PASS] test_detail_shows_items_and_delivery_form\n";
	}

	private function test_detail_hides_form_without_process_cap(): void {
		$this->loginWithCaps( [ 'sb_view_sales' ] );
		$_GET['sale_id'] = $this->sale_id;
		$html = SalesFrontend::render_shortcode();
		unset( $_GET['sale_id'] );
		assert( str_contains( $html, 'Surat Jalan' ), 'Panel surat jalan tetap terlihat untuk sb_view_sales.' );
		assert( ! str_contains( $html, 'Terbitkan Surat Jalan' ), 'Tanpa sb_process_sale form surat jalan TIDAK boleh tampil.' );
		echo "  [PASS] test_detail_hides_form_without_process_cap\n";
	}

	private function test_ensure_page_idempotent(): void {
		$first  = SalesFrontend::ensure_page();
		$second = SalesFrontend::ensure_page();
		assert( $first > 0 && $first === $second, 'ensure_page penjualan harus idempoten.' );
		assert( (int) get_option( SalesFrontend::PAGE_OPTION ) === $first, 'Page id penjualan harus tersimpan di option.' );
		assert( str_contains( SalesFrontend::page_url(), '/penjualan/' ), 'URL penjualan harus /penjualan/.' );
		assert( $GLOBALS['_mock_posts'][ $first ]['post_content'] === '[sb_sales]', 'Konten halaman harus shortcode [sb_sales].' );
		echo "  [PASS] test_ensure_page_idempotent\n";
	}
}
