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
		// 0.17.70: halaman aplikasi TIDAK boleh masuk cache halaman
		// (LiteSpeed Cache di staging/live). Cache per-peran pernah
		// menyimpan redirect lama /dashboard/ -> beranda untuk peran
		// Owner: akses langsung terlempar ke beranda, sedangkan klik
		// internal (fragmen), reload (no-cache), dan ?query lolos,
		// dan Administrator tidak kena karena tidak di-cache.
		add_action( 'template_redirect', [ self::class, 'maybe_no_cache_app_page' ], 0 );
		// 0.17.95: /dashboard/ ketik langsung masih terlempar ke
		// beranda di staging sesudah purge 0.17.94. Bila halaman
		// aplikasi pernah jadi halaman depan warisan, redirect
		// kanonis WordPress mengarahkan slug-nya ke '/'. Cegah
		// HANYA redirect slug aplikasi -> beranda; halaman depan
		// situs tidak diubah diam-diam (peringatan admin di
		// Plugin::front_page_app_notice).
		add_filter( 'redirect_canonical', [ self::class, 'filter_canonical_app_page' ], 10, 2 );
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

	/**
	 * Keputusan murni (0.17.70): apakah respons halaman ini wajib
	 * no-cache? Hanya halaman aplikasi — isinya per-pengguna/peran
	 * (dashboard Owner, POS kasir, dst.) dan tidak pernah boleh
	 * disimpan cache halaman. Halaman publik (Beranda compro)
	 * tetap boleh di-cache.
	 */
	public static function should_no_cache( object $post, string $elementor_data = '' ): bool {
		// Audit B: shortcode aplikasi yang DISISIPKAN di halaman/
		// pos jenis apa pun tetap konten per-pengguna — no-cache
		// walau slug-nya bukan slug aplikasi dan jenis posnya
		// bukan page. Slug aplikasi saja tetap khusus page.
		$content = isset( $post->post_content ) ? (string) $post->post_content : '';
		if ( ( $content !== '' && FrontendAssets::text_has_plugin_shortcode( $content ) )
			|| ( $elementor_data !== '' && FrontendAssets::text_has_plugin_shortcode( $elementor_data ) ) ) {
			return true;
		}
		return self::should_hide_admin_bar( $post, $elementor_data );
	}

	/**
	 * Tandai respons semasa no-cache. Dipanggil template_redirect
	 * halaman aplikasi dan render shortcode (SyncEngine::enqueue)
	 * agar sisipan shortcode di halaman publik pun tidak masuk
	 * cache halaman per-peran.
	 */
	public static function mark_no_cache(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}
		if ( function_exists( 'do_action' ) ) {
			do_action( 'litespeed_control_set_nocache', 'halaman aplikasi Sagara Baja' );
		}
		if ( ! headers_sent() ) {
			header( 'X-LiteSpeed-Cache-Control: no-cache' );
		}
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

	/**
	 * Hook template_redirect (prioritas 0, sebelum redirect kanonis
	 * WordPress): tandai respons halaman aplikasi sebagai no-cache
	 * untuk semua peran termasuk Owner (sb_owner) dan tamu (gerbang
	 * login), agar cache halaman tidak menyimpan respons/redirect
	 * basi per-peran. DONOTCACHEPAGE adalah konstanta yang dihormati
	 * LiteSpeed Cache & plugin cache lain.
	 */
	public static function maybe_no_cache_app_page(): void {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return;
		}
		global $post;
		$is_app = is_object( $post ) && self::should_no_cache( $post, self::elementor_data_of( $post ) );
		if ( ! $is_app ) {
			// 0.17.94 (UAT 25 Des): cadangan deteksi dari path URL —
			// akses langsung /dashboard/ tidak boleh lolos dari
			// penanda no-cache hanya karena global $post belum
			// menunjuk halaman aplikasi saat template_redirect.
			$path = isset( $_SERVER['REQUEST_URI'] )
				? (string) parse_url( (string) $_SERVER['REQUEST_URI'], PHP_URL_PATH )
				: '';
			$slug = trim( $path, '/' );
			$slug = $slug === '' ? '' : basename( $slug );
			$is_app = $slug !== '' && in_array( $slug, FrontendAssets::page_slugs(), true );
		}
		if ( ! $is_app ) {
			return;
		}
		self::mark_no_cache();
	}

	/**
	 * Keputusan murni (0.17.95): batalkan redirect kanonis hanya
	 * bila URL yang diminta adalah slug halaman aplikasi dan
	 * tujuan kanonisnya beranda ('/' atau kosong). Redirect lain
	 * (www, https, trailing slash, slug biasa) tidak disentuh.
	 */
	public static function should_block_canonical_to_home( string $requested_path, string $redirect_path ): bool {
		$slug = basename( trim( $requested_path, '/' ) );
		if ( $slug === '' || ! in_array( $slug, FrontendAssets::page_slugs(), true ) ) {
			return false;
		}
		return trim( $redirect_path, '/' ) === '';
	}

	/** Filter redirect_canonical WordPress. */
	public static function filter_canonical_app_page( $redirect_url, $requested_url ) {
		if ( ! is_string( $redirect_url ) || $redirect_url === '' ) {
			return $redirect_url;
		}
		$requested_path = (string) parse_url( (string) $requested_url, PHP_URL_PATH );
		$redirect_path  = (string) parse_url( $redirect_url, PHP_URL_PATH );
		if ( self::should_block_canonical_to_home( $requested_path, $redirect_path ) ) {
			return false;
		}
		return $redirect_url;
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
