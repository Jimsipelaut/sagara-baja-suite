<?php
namespace SagaraBaja\Core\Frontend;

use SagaraBaja\Core\Admin\SelfTestAdmin;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Settings\SettingsRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * SelfTestFrontend — halaman depan "Uji Otomatis" (0.17.63).
 *
 * Shortcode: [sb_self_test]
 * Halaman otomatis: /uji-otomatis/ (id tersimpan di option
 * 'sb_self_test_page_id', dibuat idempoten via PageManager).
 *
 * Ini permukaan utama tombol Uji Otomatis karena peran Admin
 * terkunci dari wp-admin (AccessControl); Owner/Admin membuka
 * halaman ini dari tile Dashboard. Hanya pemegang
 * sb_run_self_test (Owner/Admin). Isi + handler sama persis dengan
 * submenu wp-admin cadangan (SelfTestAdmin).
 */
class SelfTestFrontend {

	public const PAGE_SLUG   = 'uji-otomatis';
	public const PAGE_OPTION = 'sb_self_test_page_id';
	public const PAGE_TITLE  = 'Uji Otomatis';

	public static function register(): void {
		add_shortcode( 'sb_self_test', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
	}

	public static function ensure_page(): int {
		return PageManager::ensure_page( self::PAGE_SLUG, self::PAGE_TITLE, '[sb_self_test]', self::PAGE_OPTION );
	}

	public static function maybe_ensure_page(): void {
		if ( (int) get_option( self::PAGE_OPTION, 0 ) <= 0 ) {
			self::ensure_page();
		}
	}

	public static function page_url(): string {
		return PageManager::page_url( self::PAGE_OPTION, self::PAGE_SLUG );
	}

	public static function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( Capabilities::RUN_SELF_TEST ) ) {
			return self::render_denied_view();
		}
		SyncEngine::enqueue();
		return AppShell::page( 'uji-otomatis', 'selftest', [], self::render_fragment( [] ) );
	}

	/**
	 * Fragmen modul 'selftest' untuk mesin sinkron.
	 *
	 * @param array<string,mixed> $params
	 */
	public static function render_fragment( array $params ): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( Capabilities::RUN_SELF_TEST ) ) {
			return self::render_denied_view();
		}
		return AppShell::head( 'Uji Otomatis', self::page_url() )
			. SelfTestAdmin::render_body( 'frontend' );
	}

	private static function render_denied_view(): string {
		return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">'
			. esc_html__( 'Halaman Uji Otomatis hanya untuk Owner/Admin.', 'sagara-baja-suite' )
			. '</p><p><a href="' . esc_url( wp_logout_url( home_url() ) ) . '">Keluar (Logout)</a></p></div>';
	}

	private static function render_login_view(): string {
		$settings  = SettingsRepository::get_all();
		$login_url = wp_login_url( self::page_url() );
		ob_start();
		?>
		<div class="sb-app sb-auth-card" style="max-width:480px;margin:60px auto;padding:36px;background:#fff;border:1px solid #e2e8f0;border-radius:16px;text-align:center;font-family:sans-serif;color:#0f172a;box-shadow:0 10px 30px rgba(15,23,42,.08);">
			<div style="font-size:40px;margin-bottom:12px;">✅</div>
			<h2 style="margin:0 0 8px;font-size:22px;">Uji Otomatis — <?php echo esc_html( (string) ( $settings['store_name'] ?? '' ) ); ?></h2>
			<p style="margin:0 0 22px;color:#64748b;font-size:14px;">Silakan masuk dengan akun Owner/Admin untuk menjalankan uji otomatis.</p>
			<a href="<?php echo esc_url( $login_url ); ?>" style="display:inline-block;background:#0050f0;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;">Masuk (Login)</a>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
