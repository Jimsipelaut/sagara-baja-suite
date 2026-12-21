<?php
namespace SagaraBaja\Tests\Frontend;

use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;

/**
 * DashboardFrontendTest — Dashboard Depan (Fase 1, 0.9.0).
 *
 * Render shortcode per peran memakai mock cap di bootstrap:
 * tamu → ajakan login; tile mengikuti capability; ringkasan penjualan
 * hari ini, stok menipis, dan shift aktif dihitung dari data mock.
 * Pembuatan halaman otomatis harus idempoten (PageManager).
 */
class DashboardFrontendTest {

	public function run(): void {
		$this->resetState();
		$this->test_guest_sees_login_invitation();
		$this->test_cashier_tiles_and_shift_summary();
		$this->test_warehouse_tiles_linked();
		$this->test_owner_sees_settings_tile();
		$this->test_sales_today_summary_counts_published_only();
		$this->test_low_stock_products();
		$this->test_ensure_page_idempotent();
		$this->test_logo_shown_in_banner_and_login();
	}

	private function resetState(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_caps']      = [];
		$GLOBALS['_mock_logged_in'] = false;
		$GLOBALS['_mock_posts']     = [];
		$GLOBALS['_mock_post_seq']  = 100;
		$GLOBALS['_mock_options']   = [];
		$GLOBALS['_mock_filters']   = [];
		unset( $_GET['sale_id'] );
	}

	private function loginWithCaps( array $caps ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = array_fill_keys( $caps, true );
	}

	private function test_guest_sees_login_invitation(): void {
		$GLOBALS['_mock_logged_in'] = false;
		$html = DashboardFrontend::render_shortcode();
		assert( str_contains( $html, 'Masuk (Login)' ), 'Tamu harus melihat ajakan login.' );
		assert( str_contains( $html, 'wp-login.php' ), 'Ajakan login harus menaut ke wp-login.php.' );
		assert( ! str_contains( $html, 'Kasir (POS)' ), 'Tamu tidak boleh melihat tile modul.' );
		echo "  [PASS] test_guest_sees_login_invitation\n";
	}

	private function test_cashier_tiles_and_shift_summary(): void {
		global $wpdb;
		$this->loginWithCaps( [ 'sb_access_pos', 'sb_process_sale', 'sb_view_sales', 'sb_view_inventory', 'sb_manage_shifts' ] );

		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG', 'name' => 'Gudang Utama Setu', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_cashier_shifts', [ 'id' => 7, 'cashier_user_id' => 1, 'warehouse_id' => 1, 'status' => 'open', 'opened_at' => date( 'Y-m-d' ) . ' 07:30:00', 'opening_cash' => 500000 ] );

		$tiles = DashboardFrontend::tiles_for_current_user();
		$keys  = array_column( $tiles, 'key' );
		assert( in_array( 'pos', $keys, true ), 'Kasir harus punya tile POS.' );
		assert( in_array( 'penjualan', $keys, true ), 'Kasir harus punya tile Penjualan.' );
		assert( ! in_array( 'penggajian', $keys, true ), 'Kasir TIDAK boleh punya tile Penggajian.' );
		assert( ! in_array( 'pengaturan', $keys, true ), 'Kasir TIDAK boleh punya tile Pengaturan.' );

		$html = DashboardFrontend::render_shortcode();
		assert( str_contains( $html, 'Halo, Owner Sagara' ), 'Sapaan harus memuat nama user.' );
		assert( str_contains( $html, 'Sagara Baja' ), 'Sapaan harus memuat nama toko.' );
		assert( str_contains( $html, 'Kasir (POS)' ) && str_contains( $html, 'Penjualan' ), 'Tile kasir harus tampil.' );
		assert( str_contains( $html, 'Terbuka' ) && str_contains( $html, 'Gudang Utama Setu' ), 'Ringkasan shift aktif harus tampil dengan nama gudang.' );
		assert( str_contains( $html, 'Penjualan Hari Ini' ), 'Ringkasan penjualan hari ini harus tampil untuk sb_view_sales.' );
		echo "  [PASS] test_cashier_tiles_and_shift_summary\n";
	}

	private function test_warehouse_tiles_linked(): void {
		$this->loginWithCaps( [ 'sb_view_inventory', 'sb_view_purchasing' ] );
		$tiles = DashboardFrontend::tiles_for_current_user();
		$byKey = [];
		foreach ( $tiles as $t ) {
			$byKey[ $t['key'] ] = $t;
		}
		// Fase 2 (0.10.0): halaman Stok & Pembelian sudah ada — tile bertaut.
		assert( isset( $byKey['stok'] ) && $byKey['stok']['url'] !== null && str_contains( (string) $byKey['stok']['url'], '/stok/' ), 'Tile Stok harus bertaut ke /stok/ sejak Fase 2.' );
		assert( isset( $byKey['pembelian'] ) && $byKey['pembelian']['url'] !== null && str_contains( (string) $byKey['pembelian']['url'], '/pembelian/' ), 'Tile Pembelian harus bertaut ke /pembelian/ sejak Fase 2.' );
		assert( ! isset( $byKey['pos'] ), 'Gudang tidak punya tile POS.' );

		$html = DashboardFrontend::render_shortcode();
		assert( str_contains( $html, 'Stok &amp; Gudang' ) && ! str_contains( $html, 'Segera' ), 'Tile yang halamannya sudah ada tidak lagi berlabel Segera.' );
		echo "  [PASS] test_warehouse_tiles_linked\n";
	}

	private function test_owner_sees_settings_tile(): void {
		$this->loginWithCaps( [ 'sb_access_pos', 'sb_view_sales', 'sb_view_inventory', 'sb_view_purchasing', 'sb_view_accounting', 'sb_view_employees', 'sb_record_attendance', 'sb_view_payroll', 'sb_manage_settings', 'sb_manage_shifts' ] );
		$keys = array_column( DashboardFrontend::tiles_for_current_user(), 'key' );
		assert( $keys === [ 'pos', 'penjualan', 'stok', 'katalog', 'pembelian', 'pembukuan', 'karyawan', 'scan', 'penggajian', 'pengaturan' ], 'Owner (cap set ini tanpa kelola/persetujuan stok) harus melihat 10 tile berurutan termasuk Katalog Produk (0.17.52). Dapat: ' . implode( ',', $keys ) );
		echo "  [PASS] test_owner_sees_settings_tile\n";
	}

	private function test_sales_today_summary_counts_published_only(): void {
		global $wpdb;
		$today     = date( 'Y-m-d' );
		$yesterday = date( 'Y-m-d', strtotime( '-1 day' ) );
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [ 'id' => 1, 'doc_number' => 'NOT-NR/2026/00001', 'sale_date' => $today, 'status' => 'terbit', 'grand_total' => 100000 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [ 'id' => 2, 'doc_number' => 'NOT-NR/2026/00002', 'sale_date' => $today, 'status' => 'lunas', 'grand_total' => 50000 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [ 'id' => 3, 'doc_number' => 'NOT-NR/2026/00003', 'sale_date' => $today, 'status' => 'draft', 'grand_total' => 999999 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [ 'id' => 4, 'doc_number' => 'NOT-NR/2026/00004', 'sale_date' => $yesterday, 'status' => 'terbit', 'grand_total' => 777777 ] );

		$sum = DashboardFrontend::sales_today_summary();
		assert( $sum['count'] === 2, "Hanya 2 dokumen terbit/lunas hari ini yang dihitung. Dapat: {$sum['count']}" );
		assert( $sum['total'] === 150000, "Total hari ini harus 150000. Dapat: {$sum['total']}" );
		echo "  [PASS] test_sales_today_summary_counts_published_only\n";
	}

	private function test_logo_shown_in_banner_and_login(): void {
		// Default: logo bawaan tampil di ajakan login (tamu) + banner (login).
		$GLOBALS['_mock_logged_in'] = false;
		$html_guest = DashboardFrontend::render_shortcode();
		assert( str_contains( $html_guest, '<img' ) && str_contains( $html_guest, 'assets/images/logo.png' ), 'Ajakan login dashboard harus memuat logo bawaan.' );

		$this->loginWithCaps( [ 'sb_access_pos', 'sb_view_sales' ] );
		$html = DashboardFrontend::render_shortcode();
		assert( str_contains( $html, '<img' ) && str_contains( $html, 'assets/images/logo.png' ), 'Banner dashboard harus memuat logo bawaan.' );

		// Logo dikosongkan: tidak ada gambar di kedua tampilan.
		update_option( 'sb_settings', [ 'store_logo' => '' ] );
		$GLOBALS['_mock_logged_in'] = false;
		assert( ! str_contains( DashboardFrontend::render_shortcode(), '<img' ), 'Tanpa store_logo, ajakan login tidak boleh memuat gambar.' );
		$this->loginWithCaps( [ 'sb_access_pos', 'sb_view_sales' ] );
		assert( ! str_contains( DashboardFrontend::render_shortcode(), '<img' ), 'Tanpa store_logo, banner tidak boleh memuat gambar.' );

		update_option( 'sb_settings', [] );
		echo "  [PASS] test_logo_shown_in_banner_and_login\n";
	}

	private function test_low_stock_products(): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'sb_products', [ 'id' => 1, 'sku' => 'SB-A', 'name' => 'Besi Menipis', 'base_unit_id' => 1, 'min_stock' => 10, 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [ 'id' => 2, 'sku' => 'SB-B', 'name' => 'Besi Aman', 'base_unit_id' => 1, 'min_stock' => 10, 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [ 'id' => 3, 'sku' => 'SB-C', 'name' => 'Besi Tanpa Batas', 'base_unit_id' => 1, 'min_stock' => 0, 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_stock_balances', [ 'id' => 1, 'product_id' => 1, 'warehouse_id' => 1, 'qty' => 5 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_stock_balances', [ 'id' => 2, 'product_id' => 2, 'warehouse_id' => 1, 'qty' => 50 ] );

		$low = DashboardFrontend::low_stock_products();
		assert( count( $low ) === 1, 'Hanya 1 produk yang menipis. Dapat: ' . count( $low ) );
		assert( $low[0]['name'] === 'Besi Menipis', 'Produk menipis harus Besi Menipis.' );
		assert( (float) $low[0]['total_stock'] === 5.0, 'Total stok produk menipis harus 5.' );
		echo "  [PASS] test_low_stock_products\n";
	}

	private function test_ensure_page_idempotent(): void {
		$first  = DashboardFrontend::ensure_page();
		$second = DashboardFrontend::ensure_page();
		assert( $first > 0, 'ensure_page harus menghasilkan page id.' );
		assert( $first === $second, 'ensure_page kedua harus mengembalikan id yang sama (idempoten).' );
		assert( count( $GLOBALS['_mock_posts'] ) === 1, 'Hanya boleh ada SATU halaman dashboard.' );
		assert( (int) get_option( DashboardFrontend::PAGE_OPTION ) === $first, 'Page id harus tersimpan di option.' );
		assert( str_contains( DashboardFrontend::page_url(), '/dashboard/' ), 'URL dashboard harus /dashboard/.' );
		assert( $GLOBALS['_mock_posts'][ $first ]['post_content'] === '[sb_dashboard]', 'Konten halaman harus shortcode [sb_dashboard].' );
		echo "  [PASS] test_ensure_page_idempotent\n";
	}
}
