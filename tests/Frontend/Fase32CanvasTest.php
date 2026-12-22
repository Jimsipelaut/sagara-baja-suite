<?php
namespace SagaraBaja\Tests\Frontend;

use SagaraBaja\Core\Frontend\AppCanvas;
use SagaraBaja\Core\Frontend\FrontendAssets;
use SagaraBaja\Core\Frontend\SettingsFrontend;
use SagaraBaja\Modules\Accounting\Frontend\ReportsFrontend;
use SagaraBaja\Modules\Attendance\Frontend\ScanFrontend;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Hr\Frontend\HrFrontend;
use SagaraBaja\Modules\Inventory\Frontend\StockFrontend;
use SagaraBaja\Modules\Payroll\Frontend\PayrollFrontend;
use SagaraBaja\Modules\Purchasing\Frontend\PurchasingFrontend;
use SagaraBaja\Modules\Sales\Frontend\PosFrontend;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;

/**
 * Fase32CanvasTest — Fase 3.2 (konsep tampilan aplikasi, 0.15.1).
 *
 * Yang diuji:
 *  - AppCanvas: pemilihan template kanvas untuk semua slug halaman
 *    plugin, halaman bershortcode plugin, dan halaman Elementor lama
 *    (meta _elementor_data memuat shortcode sb_); halaman biasa dan
 *    pos non-page TIDAK disentuh.
 *  - Judul halaman: semua PAGE_TITLE bersih dari sufiks
 *    " — Sagara Baja".
 *  - Migrasi judul idempoten: halaman lama berjudul sufiks diperbarui
 *    oleh ensure_page/ensure_pos_page tanpa membuat halaman baru dan
 *    tanpa tulis-ulang pada ensure berikutnya.
 *  - Admin bar: disembunyikan hanya di halaman aplikasi.
 *  - Halaman depan situs = Dashboard: page_on_front berpindah dari
 *    POS ke Dashboard lewat ensure Dashboard, idempoten.
 */
class Fase32CanvasTest {

	public function run(): void {
		$this->test_template_for_all_plugin_slugs();
		$this->test_template_for_shortcode_and_elementor_pages();
		$this->test_template_leaves_regular_pages_alone();
		$this->test_page_titles_have_no_suffix();
		$this->test_title_migration_on_ensure_page();
		$this->test_pos_title_migration();
		$this->test_admin_bar_hidden_only_on_app_pages();
		$this->test_no_cache_only_on_app_pages();
		$this->test_front_page_points_to_dashboard();
	}

	private function resetState(): void {
		$GLOBALS['_mock_posts']       = [];
		$GLOBALS['_mock_post_seq']    = 500;
		$GLOBALS['_mock_options']     = [];
		$GLOBALS['_mock_filters']     = [];
		$GLOBALS['_mock_post_updates'] = [];
		unset( $GLOBALS['post'] );
	}

	private function make_post( array $props ): object {
		return (object) array_merge( [
			'ID'           => 1,
			'post_name'    => '',
			'post_content' => '',
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => '',
		], $props );
	}

	private function test_template_for_all_plugin_slugs(): void {
		$this->resetState();
		$theme_template = '/theme/page.php';
		foreach ( FrontendAssets::page_slugs() as $slug ) {
			$post   = $this->make_post( [ 'post_name' => $slug ] );
			$result = AppCanvas::template_for_post( $post, $theme_template );
			assert( $result === AppCanvas::canvas_path(), "Slug {$slug} harus memakai kanvas aplikasi." );
		}
		assert( file_exists( AppCanvas::canvas_path() ), 'Berkas template kanvas harus ada di plugin.' );
		$canvas = (string) file_get_contents( AppCanvas::canvas_path() );
		assert( str_contains( $canvas, 'wp_head()' ) && str_contains( $canvas, 'the_content()' ) && str_contains( $canvas, 'wp_footer()' ), 'Kanvas harus memuat wp_head + the_content + wp_footer.' );
		assert( ! str_contains( $canvas, 'get_header(' ) && ! str_contains( $canvas, 'get_footer(' ) && ! str_contains( $canvas, 'get_sidebar(' ), 'Kanvas TIDAK boleh memanggil header/footer/sidebar tema.' );
		echo "  [PASS] test_template_for_all_plugin_slugs\n";
	}

	private function test_template_for_shortcode_and_elementor_pages(): void {
		$this->resetState();
		$theme_template = '/theme/page.php';

		$shortcode_page = $this->make_post( [ 'post_name' => 'halaman-kustom', 'post_content' => 'Intro [sb_sales] outro' ] );
		assert( AppCanvas::template_for_post( $shortcode_page, $theme_template ) === AppCanvas::canvas_path(), 'Halaman bershortcode plugin harus memakai kanvas.' );

		$elementor_page = $this->make_post( [ 'post_name' => 'rakitan-lama', 'post_content' => '' ] );
		$elementor_data = '[{"elType":"widget","widgetType":"shortcode","settings":{"shortcode":"[sb_stock]"}}]';
		assert( AppCanvas::template_for_post( $elementor_page, $theme_template, $elementor_data ) === AppCanvas::canvas_path(), 'Halaman Elementor bermuatan shortcode sb_ harus memakai kanvas.' );
		echo "  [PASS] test_template_for_shortcode_and_elementor_pages\n";
	}

	private function test_template_leaves_regular_pages_alone(): void {
		$this->resetState();
		$theme_template = '/theme/page.php';

		$regular = $this->make_post( [ 'post_name' => 'sample-page', 'post_content' => 'Halo, dunia!' ] );
		assert( AppCanvas::template_for_post( $regular, $theme_template ) === $theme_template, 'Halaman biasa harus tetap memakai template tema.' );

		$blog_post = $this->make_post( [ 'post_name' => 'dashboard', 'post_type' => 'post', 'post_content' => '[sb_dashboard]' ] );
		assert( AppCanvas::template_for_post( $blog_post, $theme_template ) === $theme_template, 'Pos non-page tidak boleh dipaksa ke kanvas.' );
		echo "  [PASS] test_template_leaves_regular_pages_alone\n";
	}

	private function test_page_titles_have_no_suffix(): void {
		$this->resetState();
		$titles = [
			'Dashboard'        => DashboardFrontend::PAGE_TITLE,
			'Penjualan'        => SalesFrontend::PAGE_TITLE,
			'Stok & Gudang'    => StockFrontend::PAGE_TITLE,
			'Pembelian'        => PurchasingFrontend::PAGE_TITLE,
			'Pembukuan & Laporan' => ReportsFrontend::PAGE_TITLE,
			'Karyawan & Absensi'  => HrFrontend::PAGE_TITLE,
			'Penggajian'       => PayrollFrontend::PAGE_TITLE,
			'Scan Absensi'     => ScanFrontend::PAGE_TITLE,
			'Pengaturan Toko'  => SettingsFrontend::PAGE_TITLE,
		];
		foreach ( $titles as $expected => $actual ) {
			assert( $actual === $expected, "PAGE_TITLE harus '{$expected}', dapat '{$actual}'." );
			assert( ! str_contains( $actual, 'Sagara Baja' ), 'PAGE_TITLE tidak boleh lagi memuat sufiks nama toko.' );
		}
		echo "  [PASS] test_page_titles_have_no_suffix\n";
	}

	private function test_title_migration_on_ensure_page(): void {
		$this->resetState();
		// Halaman dashboard LAMA: judul masih bersufiks, option sudah terisi.
		$GLOBALS['_mock_posts'][501] = [
			'ID'           => 501,
			'post_title'   => 'Dashboard — Sagara Baja',
			'post_name'    => 'dashboard',
			'post_content' => '[sb_dashboard]',
			'post_status'  => 'publish',
			'post_type'    => 'page',
		];
		$GLOBALS['_mock_options']['sb_dashboard_page_id'] = 501;

		$page_id = DashboardFrontend::ensure_page();
		assert( $page_id === 501, 'ensure_page harus memakai halaman lama yang sama.' );
		assert( count( $GLOBALS['_mock_posts'] ) === 1, 'Migrasi judul tidak boleh membuat halaman baru.' );
		assert( $GLOBALS['_mock_posts'][501]['post_title'] === 'Dashboard', 'Judul lama harus diperbarui menjadi bersih.' );
		assert( count( $GLOBALS['_mock_post_updates'] ) === 1, ' Tepat satu penulisan judul pada migrasi pertama.' );

		DashboardFrontend::ensure_page();
		assert( count( $GLOBALS['_mock_post_updates'] ) === 1, 'ensure berikutnya tidak boleh menulis ulang judul yang sudah bersih (idempoten).' );
		echo "  [PASS] test_title_migration_on_ensure_page\n";
	}

	private function test_pos_title_migration(): void {
		$this->resetState();
		$GLOBALS['_mock_posts'][601] = [
			'ID'           => 601,
			'post_title'   => 'Kasir POS — Sagara Baja',
			'post_name'    => 'pos',
			'post_content' => '[sb_pos]',
			'post_status'  => 'publish',
			'post_type'    => 'page',
		];

		$page_id = PosFrontend::ensure_pos_page( false );
		assert( $page_id === 601, 'ensure_pos_page harus memakai halaman POS lama.' );
		assert( $GLOBALS['_mock_posts'][601]['post_title'] === 'Kasir POS', 'Judul POS lama harus dibersihkan.' );
		assert( (int) ( $GLOBALS['_mock_options']['page_on_front'] ?? 0 ) !== 601, 'POS tidak boleh lagi dipasang sebagai halaman depan.' );
		echo "  [PASS] test_pos_title_migration\n";
	}

	private function test_admin_bar_hidden_only_on_app_pages(): void {
		$this->resetState();

		$app_page = $this->make_post( [ 'post_name' => 'pembelian' ] );
		assert( AppCanvas::should_hide_admin_bar( $app_page ) === true, 'Admin bar harus disembunyikan di halaman aplikasi.' );

		$regular = $this->make_post( [ 'post_name' => 'sample-page', 'post_content' => 'Halo, dunia!' ] );
		assert( AppCanvas::should_hide_admin_bar( $regular ) === false, 'Admin bar halaman biasa tidak boleh disentuh.' );

		$GLOBALS['post'] = $app_page;
		assert( AppCanvas::filter_admin_bar( true ) === false, 'Filter show_admin_bar harus mematikan bar di halaman aplikasi.' );
		$GLOBALS['post'] = $regular;
		assert( AppCanvas::filter_admin_bar( true ) === true, 'Filter show_admin_bar harus meneruskan nilai asal di halaman biasa.' );
		unset( $GLOBALS['post'] );
		echo "  [PASS] test_admin_bar_hidden_only_on_app_pages\n";
	}

	/**
	 * 0.17.70: halaman aplikasi wajib no-cache untuk SEMUA peran
	 * (termasuk Owner sb_owner — bug staging 22 Des 2026: cache
	 * per-peran menyimpan redirect lama /dashboard/ -> beranda,
	 * akses langsung Owner terlempar ke beranda sedangkan klik
	 * internal/reload/?query dan Administrator lolos). Halaman
	 * publik Beranda compro tetap boleh di-cache.
	 */
	private function test_no_cache_only_on_app_pages(): void {
		$this->resetState();

		foreach ( FrontendAssets::page_slugs() as $slug ) {
			$post = $this->make_post( [ 'post_name' => $slug ] );
			assert( AppCanvas::should_no_cache( $post ) === true, "Halaman aplikasi {$slug} wajib no-cache." );
		}
		$dashboard = $this->make_post( [ 'post_name' => 'dashboard', 'post_content' => '[sb_dashboard]' ] );
		assert( AppCanvas::should_no_cache( $dashboard ) === true, 'Dashboard wajib no-cache (akses langsung Owner tidak boleh kena redirect basi).' );

		$beranda = $this->make_post( [ 'post_name' => 'beranda', 'post_content' => '' ] );
		assert( AppCanvas::should_no_cache( $beranda ) === false, 'Beranda compro publik tetap boleh di-cache.' );
		$regular = $this->make_post( [ 'post_name' => 'sample-page', 'post_content' => 'Halo, dunia!' ] );
		assert( AppCanvas::should_no_cache( $regular ) === false, 'Halaman biasa tidak boleh dipaksa no-cache.' );
		$non_page = $this->make_post( [ 'post_name' => 'dashboard', 'post_type' => 'post' ] );
		assert( AppCanvas::should_no_cache( $non_page ) === false, 'Pos non-page tidak disentuh aturan no-cache aplikasi.' );

		// Hook + penanda cache harus benar-benar terdaftar di kode.
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/core/Frontend/AppCanvas.php' );
		assert( str_contains( $src, "'template_redirect'" ) && str_contains( $src, 'maybe_no_cache_app_page' ), 'AppCanvas harus memasang no-cache di template_redirect.' );
		assert( str_contains( $src, 'DONOTCACHEPAGE' ) && str_contains( $src, 'litespeed_control_set_nocache' ), 'No-cache harus menandai DONOTCACHEPAGE + LiteSpeed.' );
		echo "  [PASS] test_no_cache_only_on_app_pages\n";
	}

	private function test_front_page_points_to_dashboard(): void {
		$this->resetState();
		// Keadaan situs user saat ini: beranda menunjuk ke halaman POS.
		$GLOBALS['_mock_posts'][601] = [
			'ID'           => 601,
			'post_title'   => 'Kasir POS',
			'post_name'    => 'pos',
			'post_content' => '[sb_pos]',
			'post_status'  => 'publish',
			'post_type'    => 'page',
		];
		$GLOBALS['_mock_options']['show_on_front'] = 'page';
		$GLOBALS['_mock_options']['page_on_front'] = 601;

		$dashboard_id = DashboardFrontend::ensure_page();
		assert( $dashboard_id > 0, 'ensure_page dashboard harus menghasilkan id.' );
		assert( (int) $GLOBALS['_mock_options']['page_on_front'] === $dashboard_id, 'page_on_front harus berpindah ke halaman Dashboard.' );
		assert( $GLOBALS['_mock_options']['show_on_front'] === 'page', 'show_on_front harus tetap page.' );

		$updates_before = $GLOBALS['_mock_options'];
		DashboardFrontend::ensure_page();
		assert( $GLOBALS['_mock_options'] === $updates_before, 'ensure kedua tidak mengubah apa pun (idempoten).' );
		echo "  [PASS] test_front_page_points_to_dashboard\n";
	}
}
