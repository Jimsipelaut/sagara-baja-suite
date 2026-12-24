<?php
namespace SagaraBaja\Core\Auth;

use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Frontend\RoleExperience;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * AccessControl — kunci wp-admin untuk peran operasional
 * (Fase 1 Dashboard Depan, pola E-Knowledge).
 *
 * Operasional harian berjalan di halaman front-end (Dashboard Depan,
 * POS, Penjualan, dst.). User ber-peran operasional TIDAK boleh masuk
 * /wp-admin sama sekali:
 *
 *   - request ke halaman wp-admin dialihkan ke Dashboard Depan,
 *   - admin bar disembunyikan,
 *   - setelah login, user diarahkan ke Dashboard Depan.
 *
 * Yang tetap boleh wp-admin: `administrator` bawaan WordPress dan
 * Super Admin `sb_owner` — peran "istimewa" ini MENANG atas peran
 * operasional bila satu user memegang keduanya.
 *
 * Yang TIDAK pernah dikunci (walau user-nya peran operasional):
 *   - admin-ajax.php  — POS front-end dan scan absensi memakainya,
 *   - admin-post.php  — cetak invoice / surat jalan dari front-end,
 *   - request REST / cron (tidak lewat admin_init, dan dijaga eksplisit).
 *
 * Daftar peran yang dikunci mudah diubah:
 *   - konstanta SB_LOCKED_ADMIN_ROLES (array atau string koma), atau
 *   - filter WordPress 'sb_locked_admin_roles'.
 */
class AccessControl {

	public const FILTER_LOCKED_ROLES = 'sb_locked_admin_roles';

	/** Peran yang tetap boleh masuk wp-admin. */
	public const PRIVILEGED_ROLES = [ 'administrator', Roles::ROLE_OWNER ];

	/** Halaman admin yang selalu lolos (endpoint, bukan layar admin). */
	public const EXEMPT_PAGES = [ 'admin-ajax.php', 'admin-post.php' ];

	public const DASHBOARD_OPTION = 'sb_dashboard_page_id';
	public const DASHBOARD_SLUG   = 'dashboard';

	public static function register(): void {
		add_action( 'admin_init', [ self::class, 'block_admin_access' ] );
		add_filter( 'show_admin_bar', [ self::class, 'filter_admin_bar' ] );
		add_filter( 'login_redirect', [ self::class, 'filter_login_redirect' ], 10, 3 );
	}

	// ── Daftar peran ─────────────────────────────────────────────────────────

	/**
	 * Peran operasional yang dikunci dari wp-admin.
	 *
	 * 0.17.14 (T2 audit logika): sb_driver + sb_kenek (0.17.7) ikut
	 * dikunci — sebelumnya Driver bisa masuk wp-admin dan mencatat
	 * absensi manual backdate. Peran kustom master Jabatan
	 * (sb_positions.role_key, mis. sb_mandor) juga dikunci: jabatan
	 * adalah peran operasional, bukan pengelola situs.
	 */
	public static function locked_roles(): array {
		if ( defined( 'SB_LOCKED_ADMIN_ROLES' ) ) {
			$roles = SB_LOCKED_ADMIN_ROLES;
			if ( is_string( $roles ) ) {
				$roles = array_filter( array_map( 'trim', explode( ',', $roles ) ) );
			}
			return array_values( (array) $roles );
		}

		$defaults = [
			Roles::ROLE_ADMIN,
			Roles::ROLE_CASHIER,
			Roles::ROLE_WAREHOUSE,
			Roles::ROLE_FINANCE,
			Roles::ROLE_EMPLOYEE,
			Roles::ROLE_MARKETING,
			Roles::ROLE_DRIVER,
			Roles::ROLE_KENEK,
		];

		$defaults = array_values( array_unique( array_merge( $defaults, self::position_role_keys() ) ) );

		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( self::FILTER_LOCKED_ROLES, $defaults );
			if ( is_array( $filtered ) ) {
				return array_values( $filtered );
			}
		}

		return $defaults;
	}

	/**
	 * role_key semua jabatan master (peran kustom Jabatan), kecuali
	 * peran istimewa. Tabel sb_positions mungkin belum ada sebelum
	 * migrasi 023 jalan — keadaan itu bukan alasan membuka kunci
	 * peran bawaan, jadi kegagalan baca menghasilkan daftar kosong.
	 *
	 * @return string[]
	 */
	private static function position_role_keys(): array {
		if ( ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
			return [];
		}
		$wpdb  = $GLOBALS['wpdb'];
		$table = $wpdb->prefix . 'sb_positions';
		try {
			$check = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
			if ( ! $check ) {
				return [];
			}
			$keys = $wpdb->get_col(
				"SELECT DISTINCT role_key FROM `{$table}` WHERE role_key IS NOT NULL AND role_key <> ''"
			);
		} catch ( \Throwable $e ) {
			return [];
		}
		if ( ! is_array( $keys ) ) {
			return [];
		}
		return array_values( array_filter(
			array_map( static fn( $k ): string => trim( (string) $k ), $keys ),
			static fn( string $k ): bool => $k !== '' && ! in_array( $k, self::PRIVILEGED_ROLES, true )
		) );
	}

	/**
	 * Keputusan murni (bisa diuji tanpa WordPress): apakah sekumpulan
	 * peran user termasuk yang dikunci dari wp-admin? Peran istimewa
	 * (administrator / sb_owner) selalu menang.
	 *
	 * @param string[] $user_roles
	 */
	public static function user_is_locked( array $user_roles ): bool {
		if ( array_intersect( $user_roles, self::PRIVILEGED_ROLES ) ) {
			return false;
		}
		return (bool) array_intersect( $user_roles, self::locked_roles() );
	}

	/**
	 * Keputusan murni: apakah request admin ini harus diblokir?
	 *
	 * @param string[] $user_roles
	 * @param array{pagenow?:string, doing_ajax?:bool, doing_rest?:bool} $context
	 */
	public static function should_block_access( array $user_roles, array $context ): bool {
		if ( ! empty( $context['doing_ajax'] ) || ! empty( $context['doing_rest'] ) ) {
			return false;
		}
		$pagenow = (string) ( $context['pagenow'] ?? '' );
		if ( $pagenow !== '' && in_array( $pagenow, self::EXEMPT_PAGES, true ) ) {
			return false;
		}
		return self::user_is_locked( $user_roles );
	}

	/**
	 * Tujuan redirect setelah login: Dashboard Depan untuk user yang
	 * dikunci, tujuan bawaan untuk user lain.
	 *
	 * @param string[] $user_roles
	 */
	public static function redirect_after_login( array $user_roles, string $default ): string {
		$caps = [];
		$definitions = Roles::get_role_definitions();
		foreach ( $user_roles as $role ) {
			foreach ( array_keys( array_filter( $definitions[ $role ]['caps'] ?? [] ) ) as $cap ) {
				$caps[] = $cap;
			}
		}
		return RoleExperience::landing_url_for( $user_roles, array_values( array_unique( $caps ) ), null, $default );
	}

	/**
	 * Admin bar tampil hanya untuk user yang tidak dikunci.
	 *
	 * @param string[] $user_roles
	 */
	public static function admin_bar_visible( array $user_roles, bool $default ): bool {
		return self::user_is_locked( $user_roles ) ? false : $default;
	}

	public static function dashboard_url(): string {
		return PageManager::page_url( self::DASHBOARD_OPTION, self::DASHBOARD_SLUG );
	}

	// ── Integrasi WordPress ──────────────────────────────────────────────────

	/**
	 * @return string[]
	 */
	private static function current_user_roles(): array {
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			return [];
		}
		$user = wp_get_current_user();
		return isset( $user->roles ) && is_array( $user->roles ) ? $user->roles : [];
	}

	/**
	 * Hook admin_init: alihkan user operasional yang mencoba membuka
	 * halaman wp-admin ke Dashboard Depan.
	 */
	public static function block_admin_access(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		$context = [
			'pagenow'    => isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '',
			'doing_ajax' => defined( 'DOING_AJAX' ) && DOING_AJAX,
			'doing_rest' => defined( 'REST_REQUEST' ) && REST_REQUEST,
		];

		if ( self::should_block_access( self::current_user_roles(), $context ) ) {
			wp_safe_redirect( self::redirect_after_login( self::current_user_roles(), home_url( '/' ) ) );
			exit;
		}
	}

	public static function filter_admin_bar( bool $show ): bool {
		return self::admin_bar_visible( self::current_user_roles(), $show );
	}

	/**
	 * @param mixed $user WP_User|null dari filter login_redirect.
	 */
	public static function filter_login_redirect( string $redirect_to, string $request, $user = null ): string {
		$roles = ( is_object( $user ) && isset( $user->roles ) && is_array( $user->roles ) ) ? $user->roles : [];
		$caps  = [];
		if ( is_object( $user ) && isset( $user->allcaps ) && is_array( $user->allcaps ) ) {
			$caps = array_keys( array_filter( $user->allcaps ) );
		}
		if ( $caps === [] ) {
			return self::redirect_after_login( $roles, $redirect_to );
		}
		return RoleExperience::landing_url_for( $roles, $caps, null, $redirect_to );
	}
}
