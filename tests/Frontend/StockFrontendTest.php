<?php
namespace SagaraBaja\Tests\Frontend;

use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Inventory\Frontend\StockFrontend;

/**
 * StockFrontendTest — halaman Stok & Gudang front-end (Fase 2, 0.10.0).
 *
 * Yang diuji: tamu → ajakan login; tanpa cap → ditolak; saldo per
 * gudang + badge warna ketebalan; formulir transfer/penyesuaian hanya
 * untuk sb_manage_inventory; alur tulis kritis (transfer lewat
 * StockService yang dipakai handler) benar-benar memindahkan stok;
 * pembuatan halaman /stok/ idempoten; hook shortcode + admin-post
 * terdaftar.
 */
class StockFrontendTest {

	public function run(): void {
		$this->setupData();
		$this->test_guest_sees_login_invitation();
		$this->test_no_cap_access_denied();
		$this->test_balances_per_warehouse_and_thickness_badge();
		$this->test_write_forms_only_for_manage_cap();
		$this->test_transfer_moves_stock();
		$this->test_register_hooks();
		$this->test_ensure_page_idempotent();
	}

	private function resetState(): void {
		$GLOBALS['_mock_caps']      = [];
		$GLOBALS['_mock_logged_in'] = false;
		unset( $_GET['warehouse_id'] );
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
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG-UTAMA', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 2, 'code' => 'GDG-TOKO', 'name' => 'Toko Display', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [ 'id' => 1, 'sku' => 'HLO-4040', 'name' => 'Hollow Galvanis 40x40', 'base_unit_id' => 1, 'thickness_mm' => 1.2, 'min_stock' => 10, 'is_active' => 1 ] );

		$stock = new StockService( $wpdb );
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/STOK', 1, 45000, 'Stok Awal Testing' );
		$stock->add_stock( 1, 2, 5.0, 'initial_stock', 'SEED/STOK', 1, 45000, 'Stok Awal Toko' );
	}

	private function test_guest_sees_login_invitation(): void {
		$GLOBALS['_mock_logged_in'] = false;
		$html = StockFrontend::render_shortcode();
		assert( str_contains( $html, 'Masuk (Login)' ), 'Tamu harus melihat ajakan login di halaman stok.' );
		assert( ! str_contains( $html, 'Hollow Galvanis' ), 'Tamu tidak boleh melihat data stok.' );
		echo "  [PASS] test_guest_sees_login_invitation\n";
	}

	private function test_no_cap_access_denied(): void {
		$this->loginWithCaps( [ 'sb_view_sales' ] );
		$html = StockFrontend::render_shortcode();
		assert( str_contains( $html, 'Akses Ditolak' ), 'User tanpa sb_view_inventory harus ditolak.' );
		assert( ! str_contains( $html, 'Hollow Galvanis' ), 'User tanpa cap tidak boleh melihat stok.' );
		echo "  [PASS] test_no_cap_access_denied\n";
	}

	private function test_balances_per_warehouse_and_thickness_badge(): void {
		$this->loginWithCaps( [ 'sb_view_inventory' ] );

		$all = StockFrontend::stock_balances( 0 );
		assert( count( $all ) === 2, 'Saldo semua gudang harus 2 baris. Dapat: ' . count( $all ) );
		$wh1 = StockFrontend::stock_balances( 1 );
		assert( count( $wh1 ) === 1 && (float) $wh1[0]['qty'] === 100.0, 'Saldo gudang 1 harus 1 baris qty 100.' );
		assert( $wh1[0]['warehouse_name'] === 'Gudang Utama', 'Nama gudang harus ikut terbawa.' );
		assert( $wh1[0]['product_name'] === 'Hollow Galvanis 40x40', 'Nama produk harus ikut terbawa.' );

		$html = StockFrontend::render_shortcode();
		assert( str_contains( $html, 'Hollow Galvanis 40x40' ), 'Daftar stok harus memuat nama barang.' );
		assert( str_contains( $html, 'Gudang Utama' ) && str_contains( $html, 'Toko Display' ), 'Daftar stok harus memuat kedua gudang.' );
		assert( str_contains( $html, 'biru' ), 'Badge warna ketebalan 1,2 mm (biru) harus tampil.' );
		// Fase 3.1: kartu stok pindah ke tab Mutasi; halaman utama memuat
		// bilah tab Stok | Mutasi | Master Data.
		assert( str_contains( $html, 'sb-tabs' ) && str_contains( $html, 'Mutasi' ) && str_contains( $html, 'Master Data' ), 'Bilah tab Stok | Mutasi | Master Data harus tampil.' );
		$mutasi = StockFrontend::render_fragment( [ 'view' => '', 'tab' => 'mutasi', 'warehouse_id' => 0 ] );
		assert( str_contains( $mutasi, 'Kartu Stok' ), 'Kartu stok/mutasi terbaru harus tampil di tab Mutasi.' );
		assert( str_contains( $html, 'Stok Menipis' ), 'Seksi stok menipis harus tampil.' );
		echo "  [PASS] test_balances_per_warehouse_and_thickness_badge\n";
	}

	private function test_write_forms_only_for_manage_cap(): void {
		$this->loginWithCaps( [ 'sb_view_inventory' ] );
		$html = StockFrontend::render_shortcode();
		assert( ! str_contains( $html, 'sb_fe_stock_transfer' ), 'Tanpa sb_manage_inventory form transfer TIDAK boleh tampil.' );
		assert( ! str_contains( $html, 'sb_fe_stock_adjust' ), 'Tanpa sb_manage_inventory form penyesuaian TIDAK boleh tampil.' );

		$this->loginWithCaps( [ 'sb_view_inventory', 'sb_manage_inventory' ] );
		$html = StockFrontend::render_shortcode();
		assert( str_contains( $html, 'sb_fe_stock_transfer' ), 'Petugas gudang harus melihat form transfer front-end.' );
		assert( str_contains( $html, 'sb_fe_stock_adjust' ), 'Petugas gudang harus melihat form penyesuaian front-end.' );
		assert( str_contains( $html, 'data-sb-decimal' ), 'Input qty form stok harus memakai format-live desimal (data-sb-decimal).' );
		assert( str_contains( $html, 'type="text" inputmode="decimal"' ), 'Input qty harus type="text" supaya bisa menampilkan pemisah ribuan.' );
		echo "  [PASS] test_write_forms_only_for_manage_cap\n";
	}

	private function test_transfer_moves_stock(): void {
		global $wpdb;
		// Alur yang sama dengan StockFrontend::handleTransfer.
		$stock = new StockService( $wpdb );
		$stock->transfer_stock( 1, 1, 2, 10.0, null, 'Pindah ke toko', 1 );
		assert( $stock->get_balance( 1, 1 ) === 90.0, 'Stok gudang asal harus berkurang jadi 90.' );
		assert( $stock->get_balance( 1, 2 ) === 15.0, 'Stok gudang tujuan harus bertambah jadi 15.' );
		$moves = StockFrontend::recent_moves();
		assert( count( $moves ) >= 2, 'Kartu stok harus memuat mutasi transfer.' );
		echo "  [PASS] test_transfer_moves_stock\n";
	}

	private function test_register_hooks(): void {
		$GLOBALS['_mock_hooks'] = [];
		StockFrontend::register();
		$tags = array_map( static fn( $h ) => $h[0] . ':' . $h[1], $GLOBALS['_mock_hooks'] );
		assert( in_array( 'shortcode:sb_stock', $tags, true ), 'Shortcode [sb_stock] harus terdaftar.' );
		assert( in_array( 'action:admin_post_sb_fe_stock_transfer', $tags, true ), 'Handler transfer front-end harus terdaftar.' );
		assert( in_array( 'action:admin_post_sb_fe_stock_adjust', $tags, true ), 'Handler penyesuaian front-end harus terdaftar.' );
		echo "  [PASS] test_register_hooks\n";
	}

	private function test_ensure_page_idempotent(): void {
		$first  = StockFrontend::ensure_page();
		$second = StockFrontend::ensure_page();
		assert( $first > 0 && $first === $second, 'ensure_page stok harus idempoten.' );
		assert( (int) get_option( StockFrontend::PAGE_OPTION ) === $first, 'Page id stok harus tersimpan di option.' );
		assert( str_contains( StockFrontend::page_url(), '/stok/' ), 'URL stok harus /stok/.' );
		assert( $GLOBALS['_mock_posts'][ $first ]['post_content'] === '[sb_stock]', 'Konten halaman harus shortcode [sb_stock].' );
		echo "  [PASS] test_ensure_page_idempotent\n";
	}
}
