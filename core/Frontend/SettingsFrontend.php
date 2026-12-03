<?php
namespace SagaraBaja\Core\Frontend;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * SettingsFrontend — halaman Pengaturan Toko front-end (Fase 3 Dashboard
 * Depan). Halaman depan resmi ke-10.
 *
 * Shortcode: [sb_settings]
 * Halaman otomatis: /pengaturan/ (id tersimpan di option
 * 'sb_settings_page_id', dibuat idempoten via PageManager).
 *
 * Sebelum Fase 3 form pengaturan toko hanya ada di wp-admin
 * (AdminMenu::render_settings). Sekarang permukaan utamanya di sini;
 * form wp-admin tetap ada sebagai jalur cadangan administrator/sb_owner.
 * Keduanya memakai SettingsRepository::update() yang sama (sanitasi
 * ketat di repository) dan hanya untuk pemegang sb_manage_settings.
 *
 * Simpan berjalan AJAX (wp_ajax_sb_fe_save_settings) tanpa reload lewat
 * mesin sinkron; tanpa JavaScript, fallback admin-post tetap bekerja dan
 * kembali ke halaman ini (bukan wp-admin).
 */
class SettingsFrontend {

	public const PAGE_SLUG   = 'pengaturan';
	public const PAGE_OPTION = 'sb_settings_page_id';
	public const PAGE_TITLE  = 'Pengaturan Toko — Sagara Baja';

	public static function register(): void {
		add_shortcode( 'sb_settings', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
		add_action( 'admin_post_sb_fe_save_settings', [ self::class, 'handleSave' ] );
		add_action( 'wp_ajax_sb_fe_save_settings', [ self::class, 'ajaxSave' ] );
	}

	public static function ensure_page(): int {
		return PageManager::ensure_page( self::PAGE_SLUG, self::PAGE_TITLE, '[sb_settings]', self::PAGE_OPTION );
	}

	public static function maybe_ensure_page(): void {
		if ( (int) get_option( self::PAGE_OPTION, 0 ) <= 0 ) {
			self::ensure_page();
		}
	}

	public static function page_url(): string {
		return PageManager::page_url( self::PAGE_OPTION, self::PAGE_SLUG );
	}

	// ── Proses simpan (dipakai jalur admin-post & AJAX) ─────────────────────

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processSave( array $post ): array {
		$old = SettingsRepository::get_all();
		SettingsRepository::update( $post );
		$new = SettingsRepository::get_all();
		AuditLogger::log( 'update_settings', 'settings', 'global', $old, $new );
		return [ 'message' => 'Pengaturan toko tersimpan.' ];
	}

	public static function handleSave(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}
		check_admin_referer( 'sb_fe_save_settings_action' );
		self::processSave( $_POST );
		wp_safe_redirect( add_query_arg( 'saved', '1', self::page_url() ) );
		exit;
	}

	public static function ajaxSave(): void {
		SyncEngine::handle_ajax(
			Capabilities::MANAGE_SETTINGS,
			'sb_fe_save_settings_action',
			static fn (): array => self::processSave( $_POST ),
			'settings'
		);
	}

	// ── Render ──────────────────────────────────────────────────────────────

	public static function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return self::render_denied_view( 'Halaman pengaturan toko hanya untuk Super Admin (sb_owner).' );
		}
		SyncEngine::enqueue();
		$notice = '';
		if ( isset( $_GET['saved'] ) && sanitize_text_field( wp_unslash( $_GET['saved'] ) ) === '1' ) {
			$notice = '<div style="background:#f0fdf4;border:1px solid #bbf7d0;color:#15803d;padding:12px 16px;border-radius:10px;margin-bottom:16px;">Pengaturan berhasil disimpan.</div>';
		}
		return self::wrap( $notice . '<div' . SyncEngine::fragment_attrs( 'settings' ) . '>' . self::render_fragment( [] ) . '</div>' );
	}

	/**
	 * Fragmen modul 'settings' untuk mesin sinkron: isi form pengaturan
	 * dengan nilai terbaru dari repository.
	 *
	 * @param array<string,mixed> $params
	 */
	public static function render_fragment( array $params ): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return self::render_denied_view( 'Halaman pengaturan toko hanya untuk Super Admin (sb_owner).' );
		}
		$s = SettingsRepository::get_all();
		ob_start();
		?>
		<h2 style="margin:0 0 6px;font-size:22px;">Pengaturan Toko</h2>
		<p style="margin:0 0 18px;color:#64748b;font-size:14px;">Nama, kontak, logo, dan jam operasional toko. Perubahan berlaku untuk semua dokumen dan halaman depan. Hanya Super Admin yang dapat mengubah halaman ini.</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card" style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:20px;display:grid;gap:14px;max-width:760px;">
			<input type="hidden" name="action" value="sb_fe_save_settings">
			<?php wp_nonce_field( 'sb_fe_save_settings_action' ); ?>
			<label style="display:grid;gap:6px;font-size:14px;">Nama Toko / Usaha
				<input type="text" name="store_name" value="<?php echo esc_attr( (string) ( $s['store_name'] ?? '' ) ); ?>" required style="padding:10px;border:1px solid #cbd5e1;border-radius:8px;">
			</label>
			<label style="display:grid;gap:6px;font-size:14px;">Slogan / Deskripsi Singkat
				<input type="text" name="store_tagline" value="<?php echo esc_attr( (string) ( $s['store_tagline'] ?? '' ) ); ?>" style="padding:10px;border:1px solid #cbd5e1;border-radius:8px;">
			</label>
			<label style="display:grid;gap:6px;font-size:14px;">Alamat Lengkap
				<textarea name="store_address" rows="3" style="padding:10px;border:1px solid #cbd5e1;border-radius:8px;"><?php echo esc_textarea( (string) ( $s['store_address'] ?? '' ) ); ?></textarea>
			</label>
			<div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
				<label style="display:grid;gap:6px;font-size:14px;">No. Telepon / WhatsApp
					<input type="text" name="store_phone" value="<?php echo esc_attr( (string) ( $s['store_phone'] ?? '' ) ); ?>" style="padding:10px;border:1px solid #cbd5e1;border-radius:8px;">
				</label>
				<label style="display:grid;gap:6px;font-size:14px;">Email Operasional
					<input type="email" name="store_email" value="<?php echo esc_attr( (string) ( $s['store_email'] ?? '' ) ); ?>" style="padding:10px;border:1px solid #cbd5e1;border-radius:8px;">
				</label>
			</div>
			<label style="display:grid;gap:6px;font-size:14px;">URL Logo Toko
				<input type="text" name="store_logo" value="<?php echo esc_attr( (string) ( $s['store_logo'] ?? '' ) ); ?>" style="padding:10px;border:1px solid #cbd5e1;border-radius:8px;">
				<span style="color:#64748b;font-size:12px;">Logo tampil di surat jalan, invoice/nota, slip gaji, kasir, Dashboard, dan Scan Absensi. Kosongkan untuk menyembunyikan logo.</span>
			</label>
			<?php if ( ! empty( $s['store_logo'] ) ) : ?>
				<p style="margin:0;"><img src="<?php echo esc_url( (string) $s['store_logo'] ); ?>" alt="Logo toko" style="max-height:60px;max-width:180px;object-fit:contain;"></p>
			<?php endif; ?>
			<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px;">
				<label style="display:grid;gap:6px;font-size:14px;">Zona Waktu
					<input type="text" name="timezone" value="<?php echo esc_attr( (string) ( $s['timezone'] ?? 'Asia/Jakarta' ) ); ?>" readonly style="padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:#f8fafc;">
				</label>
				<label style="display:grid;gap:6px;font-size:14px;">Jam Buka Mesin Absen
					<input type="time" name="sb_attendance_open_time" value="<?php echo esc_attr( (string) ( $s['sb_attendance_open_time'] ?? '07:00' ) ); ?>" required style="padding:10px;border:1px solid #cbd5e1;border-radius:8px;">
				</label>
				<label style="display:grid;gap:6px;font-size:14px;">Batas Terlambat
					<input type="time" name="sb_attendance_start_time" value="<?php echo esc_attr( (string) ( $s['sb_attendance_start_time'] ?? '08:00' ) ); ?>" required style="padding:10px;border:1px solid #cbd5e1;border-radius:8px;">
				</label>
			</div>
			<div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
				<label style="display:grid;gap:6px;font-size:14px;">Mata Uang
					<input type="text" name="currency" value="<?php echo esc_attr( (string) ( $s['currency'] ?? 'IDR' ) ); ?>" readonly style="padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:#f8fafc;">
				</label>
				<label style="display:grid;gap:6px;font-size:14px;">Simbol Mata Uang
					<input type="text" name="currency_symbol" value="<?php echo esc_attr( (string) ( $s['currency_symbol'] ?? 'Rp' ) ); ?>" readonly style="padding:10px;border:1px solid #cbd5e1;border-radius:8px;background:#f8fafc;">
				</label>
			</div>
			<p style="margin:4px 0 0;"><button type="submit" style="background:#0050f0;color:#fff;border:0;padding:11px 22px;border-radius:8px;cursor:pointer;font-size:14px;">Simpan Pengaturan</button></p>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	private static function wrap( string $inner ): string {
		return '<div class="sb-app sb-container" style="max-width:1100px;margin:0 auto;padding:24px 16px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;color:#0f172a;">'
			. '<p style="margin:0 0 14px;font-size:13px;"><a href="' . esc_url( DashboardFrontend::page_url() ) . '" style="color:#2563eb;text-decoration:none;">← Dashboard</a></p>'
			. $inner . '</div>';
	}

	private static function render_denied_view( string $message ): string {
		return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">' . esc_html( $message ) . '</p><p><a href="' . esc_url( wp_logout_url( home_url() ) ) . '">Keluar (Logout)</a></p></div>';
	}

	private static function render_login_view(): string {
		$settings  = SettingsRepository::get_all();
		$login_url = wp_login_url( self::page_url() );
		ob_start();
		?>
		<div class="sb-app sb-auth-card" style="max-width:480px;margin:60px auto;padding:36px;background:#fff;border:1px solid #e2e8f0;border-radius:16px;text-align:center;font-family:sans-serif;color:#0f172a;box-shadow:0 10px 30px rgba(15,23,42,.08);">
			<div style="font-size:40px;margin-bottom:12px;">⚙️</div>
			<h2 style="margin:0 0 8px;font-size:22px;">Pengaturan Toko — <?php echo esc_html( (string) ( $settings['store_name'] ?? '' ) ); ?></h2>
			<p style="margin:0 0 22px;color:#64748b;font-size:14px;">Silakan masuk dengan akun Super Admin untuk mengubah pengaturan toko.</p>
			<a href="<?php echo esc_url( $login_url ); ?>" style="display:inline-block;background:#0050f0;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;">Masuk (Login)</a>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
