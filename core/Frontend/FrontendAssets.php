<?php
namespace SagaraBaja\Core\Frontend;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * FrontendAssets — pemuat stylesheet front-end bersama (0.13.1).
 *
 * Satu berkas CSS (assets/css/sb-frontend.css, palet biru–putih logo
 * Sagara Baja) dipakai semua shortcode front-end plugin. Berkas hanya
 * dimuat di halaman yang benar-benar memuat shortcode plugin, supaya
 * halaman lain (blog, Elementor murni, dsb.) tidak ikut terbebani:
 *
 *   1. Slug halaman termasuk slug halaman front-end plugin
 *      (pos, dashboard, penjualan, stok, pembelian, laporan,
 *      karyawan, penggajian, scan-absensi, pengaturan,
 *      uji-otomatis, peta-alur, kasir), ATAU
 *   2. Isi konten halaman memuat salah satu shortcode plugin, ATAU
 *   3. Data Elementor halaman (`_elementor_data`) memuat shortcode
 *      plugin — widget Shortcode Elementor menyimpan teksnya di meta
 *      ini, BUKAN di post_content, jadi cek konten saja tidak cukup.
 *
 * POS dirender sebagai template layar penuh yang memanggil wp_head(),
 * jadi stylesheet ikut termuat di sana lewat jalur yang sama.
 */
class FrontendAssets {

	public const STYLE_HANDLE = 'sb-frontend';
	public const STYLE_PATH   = 'assets/css/sb-frontend.css';
	public const JSQR_HANDLE  = 'sb-jsqr';
	public const JSQR_PATH    = 'assets/js/vendor/jsQR.js';
	public const QRCODE_HANDLE = 'sb-qrcodejs';
	public const QRCODE_PATH   = 'assets/js/vendor/qrcode.min.js';

	/** Shortcode front-end plugin yang memicu pemuatan stylesheet. */
	public static function shortcodes(): array {
		return [
			'sb_pos',
			'sb_dashboard',
			'sb_sales',
			'sb_stock',
			'sb_purchasing',
			'sb_reports',
			'sb_hr',
			'sb_payroll',
			'sb_scan_attendance',
			'sb_settings',
			'sb_self_test',
			'sb_flow_map',
			'sb_kasir',
		];
	}

	/** Slug halaman front-end yang dibuat otomatis oleh plugin. */
	public static function page_slugs(): array {
		return [
			'pos',
			'dashboard',
			'penjualan',
			'stok',
			'pembelian',
			'laporan',
			'karyawan',
			'penggajian',
			'scan-absensi',
			'pengaturan',
			'uji-otomatis',
			'peta-alur',
			'kasir',
		];
	}

	public static function register(): void {
		add_action( 'wp_enqueue_scripts', [ self::class, 'enqueue' ] );
	}

	public static function style_url(): string {
		return ( defined( 'SB_PLUGIN_URL' ) ? SB_PLUGIN_URL : '' ) . self::STYLE_PATH;
	}

	public static function jsqr_url(): string {
		return ( defined( 'SB_PLUGIN_URL' ) ? SB_PLUGIN_URL : '' ) . self::JSQR_PATH;
	}

	public static function qrcode_url(): string {
		return ( defined( 'SB_PLUGIN_URL' ) ? SB_PLUGIN_URL : '' ) . self::QRCODE_PATH;
	}

	/**
	 * Enqueue stylesheet aplikasi tanpa syarat deteksi halaman.
	 *
	 * Dipanggil dari dua jalur: wp_enqueue_scripts (jalur normal,
	 * CSS masuk <head>) dan SyncEngine::enqueue() yang dipanggil
	 * setiap render shortcode front-end. Jalur kedua adalah jaring
	 * pengaman regresi staging 24 Des 2026: dashboard Owner tampil
	 * tanpa CSS sama sekali (logo raksasa, menu teks polos) sesudah
	 * pemecahan plugin, padahal markup shortcode ter-render. Bila
	 * deteksi halaman di wp_enqueue_scripts gagal (global $post
	 * belum/tidak menunjuk halaman aplikasi, HTML lama dari cache
	 * halaman, dsb.), enqueue terlambat dari render shortcode
	 * tetap membuat WordPress mencetak stylesheet di footer dan
	 * tampilan aplikasi utuh. Enqueue ganda handle yang sama
	 * diabaikan WordPress, jadi aman dipanggil berkali-kali.
	 */
	public static function enqueue_style(): void {
		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style(
				self::STYLE_HANDLE,
				self::style_url(),
				[],
				defined( 'SB_VERSION' ) ? SB_VERSION : null
			);
		}
	}

	public static function enqueue(): void {
		if ( ! self::current_page_needs_assets() ) {
			return;
		}
		self::enqueue_style();
		// Library QR lokal (bukan CDN): dimuat di head khusus halaman
		// scan/karyawan agar inline scanner/kartu QR sesudahnya siap.
		if ( self::current_page_needs_qr_scripts() && function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( self::JSQR_HANDLE, self::jsqr_url(), [], defined( 'SB_VERSION' ) ? SB_VERSION : null, false );
			wp_enqueue_script( self::QRCODE_HANDLE, self::qrcode_url(), [], defined( 'SB_VERSION' ) ? SB_VERSION : null, false );
		}
	}

	public static function current_page_needs_qr_scripts(): bool {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return false;
		}
		global $post;
		if ( ! is_object( $post ) ) {
			return false;
		}
		$elementor = '';
		if ( function_exists( 'get_post_meta' ) && isset( $post->ID ) ) {
			$meta = get_post_meta( (int) $post->ID, '_elementor_data', true );
			$elementor = is_string( $meta ) ? $meta : '';
		}
		return self::post_needs_qr_scripts( $post, $elementor );
	}

	public static function post_needs_qr_scripts( object $post, string $elementor_data = '' ): bool {
		$slug = isset( $post->post_name ) ? (string) $post->post_name : '';
		if ( in_array( $slug, [ 'scan-absensi', 'karyawan' ], true ) ) {
			return true;
		}
		$content = isset( $post->post_content ) ? (string) $post->post_content : '';
		foreach ( [ 'sb_scan_attendance', 'sb_hr' ] as $tag ) {
			if ( str_contains( $content, '[' . $tag ) || str_contains( $elementor_data, '[' . $tag ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Keputusan untuk halaman yang sedang diminta (konteks WordPress).
	 */
	public static function current_page_needs_assets(): bool {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return false;
		}
		global $post;
		if ( ! is_object( $post ) && function_exists( 'get_queried_object' ) ) {
			$queried = get_queried_object();
			if ( is_object( $queried ) && isset( $queried->post_name ) ) {
				$post = $queried;
			}
		}
		if ( is_object( $post ) ) {
			$elementor = '';
			if ( function_exists( 'get_post_meta' ) && isset( $post->ID ) ) {
				$meta = get_post_meta( (int) $post->ID, '_elementor_data', true );
				$elementor = is_string( $meta ) ? $meta : '';
			}
			if ( self::post_needs_assets( $post, $elementor ) ) {
				return true;
			}
		}
		// Jaring pengaman: slug dari path URL permintaan. Halaman
		// aplikasi selalu di /<slug>/; bila global $post tidak
		// menunjuk halaman itu saat wp_enqueue_scripts berjalan,
		// CSS tetap termuat di <head>.
		return self::request_path_needs_assets(
			isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : ''
		);
	}

	/**
	 * Logika murni: apakah path URL menunjuk halaman aplikasi?
	 * Segmen pertama path dicocokkan dengan slug halaman plugin,
	 * mengabaikan query string dan subfolder instalasi di depan
	 * slug (segmen mana pun yang sama persis slug plugin).
	 */
	public static function request_path_needs_assets( string $request_uri ): bool {
		$path = (string) parse_url( $request_uri, PHP_URL_PATH );
		if ( $path === '' ) {
			return false;
		}
		foreach ( explode( '/', trim( $path, '/' ) ) as $segment ) {
			if ( in_array( $segment, self::page_slugs(), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Logika murni (bisa dites tanpa WordPress): apakah sebuah pos
	 * (halaman) membutuhkan stylesheet front-end plugin?
	 *
	 * @param object $post            Objek pos dengan ->post_name & ->post_content.
	 * @param string $elementor_data  Isi meta _elementor_data (JSON) bila ada.
	 */
	public static function post_needs_assets( object $post, string $elementor_data = '' ): bool {
		$slug = isset( $post->post_name ) ? (string) $post->post_name : '';
		if ( $slug !== '' && in_array( $slug, self::page_slugs(), true ) ) {
			return true;
		}
		$content = isset( $post->post_content ) ? (string) $post->post_content : '';
		if ( $content !== '' && self::text_has_plugin_shortcode( $content ) ) {
			return true;
		}
		if ( $elementor_data !== '' && self::text_has_plugin_shortcode( $elementor_data ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Cari kemunculan shortcode plugin di teks. Memakai has_shortcode()
	 * bila tersedia (WordPress nyata), jatuh kembali ke pencarian teks
	 * "[sb_..." supaya tetap bekerja di harness tes.
	 */
	public static function text_has_plugin_shortcode( string $text ): bool {
		foreach ( self::shortcodes() as $tag ) {
			if ( function_exists( 'has_shortcode' ) ) {
				if ( has_shortcode( $text, $tag ) ) {
					return true;
				}
			} elseif ( str_contains( $text, '[' . $tag ) ) {
				return true;
			}
		}
		return false;
	}
}
