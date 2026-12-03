<?php
namespace SagaraBaja\Core\Frontend;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * AppCanvas — kanvas aplikasi untuk halaman front-end plugin (0.15.1).
 *
 * Halaman plugin (dashboard, pos, penjualan, stok, pembelian, laporan,
 * karyawan, penggajian, scan-absensi, pengaturan) adalah APLIKASI:
 * tema WordPress tidak boleh terlihat di dalamnya. Sebelum 0.15.1
 * halaman-halaman ini dirender di dalam halaman blog tema, sehingga
 * tiga lapis identitas bertumpuk dalam satu layar: header + menu
 * daftar-semua-halaman bawaan tema, judul halaman raksasa dari tema,
 * baru kemudian bar aplikasi plugin (AppShell).
 *
 * Kelas ini menutup tumpukan itu dari sisi plugin:
 *
 *   1. Filter `template_include` (prioritas 99, sesudah bawaan tema
 *      dan sesudah override fullscreen POS yang exit lebih dulu)
 *      menukar template halaman plugin dengan templates/app-canvas.php
 *      — kanvas polos berisi wp_head() + the_content() + wp_footer()
 *      saja. Deteksi halaman memakai aturan yang sama persis dengan
 *      FrontendAssets::post_needs_assets(): slug halaman plugin, ATAU
 *      shortcode plugin di post_content, ATAU shortcode plugin di
 *      meta `_elementor_data` (halaman rakitan Elementor lama yang
 *      memuat shortcode sb_ ikut bersih).
 *   2. Admin bar WordPress disembunyikan KHUSUS di halaman aplikasi
 *      untuk semua peran (termasuk administrator & sb_owner) lewat
 *      filter `show_admin_bar` + panggilan show_admin_bar(false) di
 *      hook `wp`. Di luar halaman aplikasi perilaku admin bar tidak
 *      berubah sama sekali, dan /wp-admin tetap bisa dibuka langsung
 *      via URL oleh peran yang berhak (AccessControl tidak berubah).
 *
 * Keputusan-keputusan murni dipisah (template_for_post /
 * should_hide_admin_bar) agar bisa diuji tanpa WordPress.
 */
class AppCanvas {

	public const TEMPLATE_PATH = 'templates/app-canvas.php';

	public static function register(): void {
		add_filter( 'template_include', [ self::class, 'filter_template' ], 99 );
		add_filter( 'show_admin_bar', [ self::class, 'filter_admin_bar' ], 20 );
		add_action( 'wp', [ self::class, 'maybe_hide_admin_bar' ] );
	}

	/** Lokasi absolut berkas template kanvas di dalam plugin. */
	public static function canvas_path(): string {
		$base = defined( 'SB_PLUGIN_DIR' ) ? SB_PLUGIN_DIR : dirname( __DIR__, 2 ) . '/';
		return $base . self::TEMPLATE_PATH;
	}

	/**
	 * Keputusan murni: template apa yang dipakai untuk sebuah pos?
	 * Halaman aplikasi → kanvas plugin; selain itu template bawaan
	 * (tema) dikembalikan apa adanya.
	 *
	 * @param object $post           Objek pos (post_name, post_content, post_type).
	 * @param string $template       Template hasil resolusi WordPress sejauh ini.
	 * @param string $elementor_data Isi meta _elementor_data bila ada.
	 */
	public static function template_for_post( object $post, string $template, string $elementor_data = '' ): string {
		if ( isset( $post->post_type ) && (string) $post->post_type !== '' && (string) $post->post_type !== 'page' ) {
			return $template;
		}
		if ( ! FrontendAssets::post_needs_assets( $post, $elementor_data ) ) {
			return $template;
		}
		return self::canvas_path();
	}

	/**
	 * Keputusan murni: apakah admin bar disembunyikan untuk pos ini?
	 * Hanya halaman aplikasi; halaman biasa tidak disentuh.
	 */
	public static function should_hide_admin_bar( object $post, string $elementor_data = '' ): bool {
		if ( isset( $post->post_type ) && (string) $post->post_type !== '' && (string) $post->post_type !== 'page' ) {
			return false;
		}
		return FrontendAssets::post_needs_assets( $post, $elementor_data );
	}

	/** Apakah halaman yang sedang diminta adalah halaman aplikasi? */
	public static function current_page_is_app(): bool {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return false;
		}
		global $post;
		if ( ! is_object( $post ) ) {
			return false;
		}
		return self::should_hide_admin_bar( $post, self::elementor_data_of( $post ) );
	}

	// ── Integrasi WordPress ──────────────────────────────────────────

	public static function filter_template( string $template ): string {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return $template;
		}
		global $post;
		if ( ! is_object( $post ) ) {
			return $template;
		}
		return self::template_for_post( $post, $template, self::elementor_data_of( $post ) );
	}

	public static function filter_admin_bar( bool $show ): bool {
		if ( self::current_page_is_app() ) {
			return false;
		}
		return $show;
	}

	public static function maybe_hide_admin_bar(): void {
		if ( function_exists( 'show_admin_bar' ) && self::current_page_is_app() ) {
			show_admin_bar( false );
		}
	}

	private static function elementor_data_of( object $post ): string {
		if ( ! function_exists( 'get_post_meta' ) || ! isset( $post->ID ) ) {
			return '';
		}
		$meta = get_post_meta( (int) $post->ID, '_elementor_data', true );
		return is_string( $meta ) ? $meta : '';
	}
}
