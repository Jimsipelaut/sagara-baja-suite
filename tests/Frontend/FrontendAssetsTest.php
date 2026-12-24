<?php
namespace SagaraBaja\Tests\Frontend;

use SagaraBaja\Core\Frontend\FrontendAssets;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;

/**
 * FrontendAssetsTest — stylesheet front-end bersama (0.13.1).
 *
 * Berkas CSS biru–putih harus ada dengan variabel palet logo, hook
 * enqueue harus terdaftar, dan keputusan "halaman ini butuh CSS"
 * harus benar untuk slug plugin, shortcode di konten, shortcode di
 * data Elementor, dan halaman biasa (tidak dimuat).
 * Markup shortcode juga dikunci memakai pembungkus .sb-app.
 */
class FrontendAssetsTest {

	public function run(): void {
		$this->test_css_file_exists_with_palette();
		$this->test_register_hooks_enqueue();
		$this->test_needs_assets_by_slug();
		$this->test_needs_assets_by_shortcode_content();
		$this->test_needs_assets_by_elementor_data();
		$this->test_plain_page_needs_nothing();
		$this->test_style_url_points_to_asset();
		$this->test_qr_scripts_only_on_scan_and_hr_pages();
		$this->test_shortcodes_wrapped_in_sb_app();
		$this->test_guest_dashboard_uses_sb_app_classes();
		$this->test_request_path_fallback_and_shortcode_enqueue();
		$this->test_kasir_needs_assets();
	}

	private function css(): string {
		return (string) file_get_contents( SB_PLUGIN_DIR . 'assets/css/sb-frontend.css' );
	}

	private function test_css_file_exists_with_palette(): void {
		$css = $this->css();
		assert( $css !== '', 'Berkas assets/css/sb-frontend.css harus ada dan tidak kosong.' );
		assert( str_contains( $css, '--sb-blue: #0050e6' ), 'Palet harus memuat biru utama logo #0050e6.' );
		assert( str_contains( $css, '--sb-blue-dark: #003fa8' ), 'Palet harus memuat biru gelap #003fa8.' );
		assert( str_contains( $css, '.sb-app' ), 'CSS harus dibatasi ke pembungkus .sb-app.' );
		assert( str_contains( $css, '.sb-container' ), 'CSS harus memuat kelas container.' );
		assert( str_contains( $css, '@media' ), 'CSS harus memuat aturan responsif.' );
		echo "  [PASS] test_css_file_exists_with_palette\n";
	}

	private function test_register_hooks_enqueue(): void {
		$GLOBALS['_mock_hooks'] = [];
		FrontendAssets::register();
		$found = false;
		foreach ( $GLOBALS['_mock_hooks'] as $hook ) {
			if ( $hook[0] === 'action' && $hook[1] === 'wp_enqueue_scripts' ) {
				$found = true;
			}
		}
		assert( $found, 'FrontendAssets::register() harus mengaitkan wp_enqueue_scripts.' );
		echo "  [PASS] test_register_hooks_enqueue\n";
	}

	private function post( string $slug, string $content ): object {
		return (object) [ 'post_name' => $slug, 'post_content' => $content ];
	}

	private function test_needs_assets_by_slug(): void {
		assert( FrontendAssets::post_needs_assets( $this->post( 'dashboard', '' ) ), 'Slug dashboard harus memuat CSS.' );
		assert( FrontendAssets::post_needs_assets( $this->post( 'penggajian', '' ) ), 'Slug penggajian harus memuat CSS.' );
		assert( FrontendAssets::post_needs_assets( $this->post( 'pos', '' ) ), 'Slug pos harus memuat CSS.' );
		echo "  [PASS] test_needs_assets_by_slug\n";
	}

	private function test_needs_assets_by_shortcode_content(): void {
		assert( FrontendAssets::post_needs_assets( $this->post( 'halaman-biasa', 'Konten [sb_sales] di sini.' ) ), 'Shortcode di konten harus memicu CSS.' );
		assert( FrontendAssets::post_needs_assets( $this->post( '', '[sb_scan_attendance]' ) ), 'Shortcode scan harus memicu CSS.' );
		echo "  [PASS] test_needs_assets_by_shortcode_content\n";
	}

	private function test_needs_assets_by_elementor_data(): void {
		$elementor = '{"elType":"section","elements":[{"elType":"widget","widgetType":"shortcode","settings":{"shortcode":"[sb_hr]"}}]}';
		assert( FrontendAssets::post_needs_assets( $this->post( 'halaman-elementor', '' ), $elementor ), 'Shortcode di data Elementor harus memicu CSS.' );
		echo "  [PASS] test_needs_assets_by_elementor_data\n";
	}

	private function test_plain_page_needs_nothing(): void {
		assert( ! FrontendAssets::post_needs_assets( $this->post( 'tentang-kami', 'Halaman profil biasa.' ) ), 'Halaman biasa TIDAK boleh memuat CSS plugin.' );
		assert( ! FrontendAssets::post_needs_assets( $this->post( '', '' ), '' ), 'Pos kosong tidak memuat CSS.' );
		echo "  [PASS] test_plain_page_needs_nothing\n";
	}

	private function test_style_url_points_to_asset(): void {
		assert( str_ends_with( FrontendAssets::style_url(), 'assets/css/sb-frontend.css' ), 'URL stylesheet harus menunjuk berkas aset.' );
		echo "  [PASS] test_style_url_points_to_asset\n";
	}

	private function test_shortcodes_wrapped_in_sb_app(): void {
		$files = [
			'modules/dashboard/Frontend/DashboardFrontend.php',
			'modules/sales/Frontend/SalesFrontend.php',
			'modules/inventory/Frontend/StockFrontend.php',
			'modules/purchasing/Frontend/PurchasingFrontend.php',
			'modules/accounting/Frontend/ReportsFrontend.php',
			'modules/hr/Frontend/HrFrontend.php',
			'modules/payroll/Frontend/PayrollFrontend.php',
			'modules/attendance/Frontend/ScanFrontend.php',
		];
		foreach ( $files as $rel ) {
			$src = (string) file_get_contents( SB_PLUGIN_DIR . $rel );
			assert( str_contains( $src, 'sb-app sb-container' ), "{$rel} harus membungkus output dengan .sb-app .sb-container." );
			assert( str_contains( $src, 'sb-app sb-auth-card' ), "{$rel} harus memakai .sb-auth-card untuk ajakan login." );
			assert( str_contains( $src, 'sb-app sb-denied-card' ) || str_contains( $rel, 'Dashboard' ), "{$rel} harus memakai .sb-denied-card untuk akses ditolak." );
		}
		$pos = (string) file_get_contents( SB_PLUGIN_DIR . 'modules/sales/Frontend/PosFrontend.php' );
		assert( str_contains( $pos, 'sb-app sb-pos-app' ), 'POS harus memakai .sb-app pada akar terminalnya.' );
		echo "  [PASS] test_shortcodes_wrapped_in_sb_app\n";
	}

	private function test_guest_dashboard_uses_sb_app_classes(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_caps']      = [];
		$GLOBALS['_mock_logged_in'] = false;
		$GLOBALS['_mock_options']   = [];
		$html = DashboardFrontend::render_shortcode();
		assert( str_contains( $html, 'sb-app sb-auth-card' ), 'Ajakan login dashboard harus terbungkus .sb-app .sb-auth-card.' );
		echo "  [PASS] test_guest_dashboard_uses_sb_app_classes\n";
	}

	private function test_qr_scripts_only_on_scan_and_hr_pages(): void {
		assert( FrontendAssets::post_needs_qr_scripts( $this->post( 'scan-absensi', '' ) ), 'Halaman scan harus memuat library QR lokal.' );
		assert( FrontendAssets::post_needs_qr_scripts( $this->post( 'karyawan', '' ) ), 'Halaman karyawan (kartu QR) harus memuat library QR lokal.' );
		assert( FrontendAssets::post_needs_qr_scripts( $this->post( 'biasa', '[sb_scan_attendance]' ) ), 'Shortcode scan harus memuat library QR lokal.' );
		assert( ! FrontendAssets::post_needs_qr_scripts( $this->post( 'dashboard', '[sb_dashboard]' ) ), 'Dashboard tidak perlu library QR.' );
		assert( str_ends_with( FrontendAssets::jsqr_url(), 'assets/js/vendor/jsQR.js' ), 'URL jsQR harus aset lokal plugin.' );
		assert( str_ends_with( FrontendAssets::qrcode_url(), 'assets/js/vendor/qrcode.min.js' ), 'URL qrcodejs harus aset lokal plugin.' );
		echo "  [PASS] test_qr_scripts_only_on_scan_and_hr_pages\n";
	}

	private function test_request_path_fallback_and_shortcode_enqueue(): void {
		// Regresi staging 24 Des 2026: dashboard Owner tampil tanpa
		// CSS (logo raksasa, menu polos) sesudah pemecahan plugin.
		assert( FrontendAssets::request_path_needs_assets( '/dashboard/' ), 'Path /dashboard/ harus memicu CSS walau global post kosong.' );
		assert( FrontendAssets::request_path_needs_assets( '/dashboard/?view=ringkasan' ), 'Query string tidak boleh menggagalkan deteksi slug.' );
		assert( FrontendAssets::request_path_needs_assets( '/toko/pos/' ), 'Slug plugin di subfolder instalasi harus terdeteksi.' );
		assert( ! FrontendAssets::request_path_needs_assets( '/' ), 'Beranda publik tidak memuat CSS aplikasi.' );
		assert( ! FrontendAssets::request_path_needs_assets( '/produk-kami/' ), 'Halaman katalog publik tidak memuat CSS aplikasi.' );
		assert( ! FrontendAssets::request_path_needs_assets( '' ), 'Path kosong tidak memuat CSS.' );
		// Jalur kedua: render shortcode (SyncEngine::enqueue) wajib
		// ikut meng-enqueue stylesheet aplikasi sebagai jaring
		// pengaman bila deteksi wp_enqueue_scripts gagal.
		$sync = (string) file_get_contents( SB_PLUGIN_DIR . 'core/Frontend/SyncEngine.php' );
		assert( str_contains( $sync, 'FrontendAssets::enqueue_style();' ), 'SyncEngine::enqueue harus meng-enqueue CSS aplikasi.' );
		$assets = (string) file_get_contents( SB_PLUGIN_DIR . 'core/Frontend/FrontendAssets.php' );
		assert( str_contains( $assets, 'public static function enqueue_style()' ), 'FrontendAssets::enqueue_style harus ada.' );
		// Paket Core hasil build wajib menyertakan CSS aplikasi:
		// build script tidak boleh mengecualikan folder assets.
		$build = (string) file_get_contents( SB_PLUGIN_DIR . 'tools/build-plugin-packages.php' );
		assert( ! str_contains( $build, "'assets'" ), 'Build paket Core tidak boleh mengecualikan assets.' );
		echo "  [PASS] test_request_path_fallback_and_shortcode_enqueue\n";
	}

	private function test_kasir_needs_assets(): void {
		// Regresi staging 25 Des 2026: /kasir/ tampil tanpa CSS sama
		// sekali (logo SB raksasa, menu teks polos) karena 'sb_kasir'
		// dan slug 'kasir' tidak ada di daftar FrontendAssets, dan
		// CashierWorkspaceFrontend tidak memanggil SyncEngine::enqueue().
		assert( in_array( 'sb_kasir', FrontendAssets::shortcodes(), true ), 'Shortcode sb_kasir wajib memicu CSS aplikasi.' );
		assert( in_array( 'kasir', FrontendAssets::page_slugs(), true ), 'Slug kasir wajib memicu CSS aplikasi.' );
		assert( FrontendAssets::post_needs_assets( $this->post( 'kasir', '' ) ), 'Halaman kasir wajib butuh aset aplikasi.' );
		assert( FrontendAssets::post_needs_assets( $this->post( 'halaman-biasa', 'Konten [sb_kasir] di sini.' ) ), 'Shortcode sb_kasir di konten harus memicu CSS.' );
		assert( FrontendAssets::request_path_needs_assets( '/kasir/' ), 'Path /kasir/ harus memicu CSS walau global post kosong.' );
		assert( FrontendAssets::request_path_needs_assets( '/kasir/?tab=dokumen' ), 'Query string tidak boleh menggagalkan deteksi slug kasir.' );
		// Jaring pengaman kedua: render shortcode meja kasir wajib
		// memanggil SyncEngine::enqueue() seperti SalesFrontend /
		// DashboardFrontend, supaya CSS tetap ter-enqueue di footer
		// bila deteksi wp_enqueue_scripts gagal.
		$kasir = (string) file_get_contents( SB_PLUGIN_DIR . 'modules/sales/Frontend/CashierWorkspaceFrontend.php' );
		assert( str_contains( $kasir, 'SyncEngine::enqueue();' ), 'CashierWorkspaceFrontend::render_shortcode harus memanggil SyncEngine::enqueue().' );
		echo "  [PASS] test_kasir_needs_assets\n";
	}
}
