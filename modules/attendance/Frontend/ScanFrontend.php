<?php
namespace SagaraBaja\Modules\Attendance\Frontend;

use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Attendance\Admin\AttendanceAdmin;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * ScanFrontend — halaman Scan Absensi front-end (0.13.0).
 *
 * Shortcode: [sb_scan_attendance]
 * Halaman otomatis: /scan-absensi/ (id tersimpan di option
 * 'sb_scan_page_id', dibuat idempoten via PageManager).
 *
 * Pegawai login dengan akunnya sendiri lalu scan barcode untuk
 * DIRINYA SENDIRI — tidak ada dropdown pilih karyawan di halaman
 * ini (anti titip absen). Identitas pegawai diambil dari tautan
 * akun login ↔ data karyawan (kolom user_id di sb_employees,
 * Migration_018; ditautkan admin di form karyawan).
 *
 * Pengiriman memakai handler admin-post sb_scan_attendance yang
 * sudah ada (AttendanceAdmin::handle_scan) dengan parameter
 * redirect_to ke halaman ini; validasi GPS → barcode → device
 * binding → jarak → jam buka tetap berjalan di ScanService.
 * Halaman scan wp-admin untuk admin/owner tidak berubah.
 */
class ScanFrontend {

	public const PAGE_SLUG   = 'scan-absensi';
	public const PAGE_OPTION = 'sb_scan_page_id';
	public const PAGE_TITLE  = 'Scan Absensi — Sagara Baja';

	public static function register(): void {
		add_shortcode( 'sb_scan_attendance', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
	}

	public static function ensure_page(): int {
		return PageManager::ensure_page( self::PAGE_SLUG, self::PAGE_TITLE, '[sb_scan_attendance]', self::PAGE_OPTION );
	}

	public static function maybe_ensure_page(): void {
		if ( (int) get_option( self::PAGE_OPTION, 0 ) <= 0 ) {
			self::ensure_page();
		}
	}

	public static function page_url(): string {
		return PageManager::page_url( self::PAGE_OPTION, self::PAGE_SLUG );
	}

	/**
	 * Data karyawan yang tertaut ke akun WP yang sedang login, atau
	 * null bila akun belum ditautkan. Dipakai render halaman ini dan
	 * (lewat repository yang sama) handler scan front-end — identitas
	 * selalu dari login, bukan dari POST.
	 */
	public static function employee_for_current_user(): ?array {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $user_id <= 0 ) {
			return null;
		}
		return ( new EmployeeRepository() )->findByUserId( $user_id );
	}

	// ── Render ───────────────────────────────────────────────────────────────

	public static function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( 'sb_record_attendance' ) ) {
			return self::render_denied_view( 'Akun Anda tidak memiliki wewenang absensi.' );
		}

		$employee = self::employee_for_current_user();
		if ( $employee === null ) {
			return self::render_unlinked_view();
		}
		if ( (int) ( $employee['is_active'] ?? 0 ) !== 1 ) {
			return self::render_denied_view( 'Akun Anda terhubung ke data karyawan yang sudah nonaktif. Hubungi admin.' );
		}

		return self::render_scan_view( $employee );
	}

	private static function render_scan_view( array $employee ): string {
		$notice      = isset( $_GET['notice'] ) ? sanitize_text_field( wp_unslash( $_GET['notice'] ) ) : '';
		$error       = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		$scan_status = isset( $_GET['scan_status'] ) ? sanitize_text_field( wp_unslash( $_GET['scan_status'] ) ) : '';

		$scan    = new ScanService();
		$service = new AttendanceService();
		$today   = substr( (string) current_time( 'mysql' ), 0, 10 );
		$day     = $service->getDay( (int) $employee['id'], $today );
		$store   = SettingsRepository::get_all();

		ob_start();
		?>
		<?php if ( ! empty( $store['store_logo'] ) ) : ?>
			<img src="<?php echo esc_url( $store['store_logo'] ); ?>" alt="Logo Sagara Baja" style="max-height:56px;max-width:180px;object-fit:contain;margin-bottom:10px;">
		<?php endif; ?>
		<h2 style="margin:0 0 6px;font-size:24px;">Scan Absensi</h2>
		<p style="margin:0 0 16px;color:#475569;font-size:15px;"><?php echo esc_html( $employee['name'] . ' (' . $employee['employee_code'] . ')' ); ?> — <?php echo esc_html( $employee['position'] ); ?></p>

		<?php if ( $notice === 'scanin' ) : ?><div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:12px 16px;margin-bottom:14px;">Absen masuk berhasil dicatat (<?php echo esc_html( AttendanceAdmin::status_label( $scan_status ) ); ?>).</div><?php endif; ?>
		<?php if ( $notice === 'scanout' ) : ?><div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:12px 16px;margin-bottom:14px;">Absen pulang berhasil dicatat.</div><?php endif; ?>
		<?php if ( $error !== '' ) : ?><div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:12px 16px;margin-bottom:14px;"><?php echo esc_html( $error ); ?></div><?php endif; ?>

		<p style="margin:0 0 8px;color:#475569;font-size:14px;">Mesin absen buka pukul <?php echo esc_html( $scan->openTime() ); ?>; masuk setelah <?php echo esc_html( $service->startTime() ); ?> dihitung terlambat. Scan kedua di hari yang sama tercatat sebagai pulang.</p>
		<p style="margin:0 0 18px;font-size:14px;"><strong>Status hari ini:</strong>
		<?php if ( ! $day || empty( $day['check_in'] ) ) : ?>
			<?php echo esc_html( $day ? AttendanceAdmin::status_label( (string) ( $day['status'] ?? '' ) ) : 'Belum masuk' ); ?>
		<?php elseif ( empty( $day['check_out'] ) ) : ?>
			<?php echo esc_html( sprintf( 'Sudah masuk pukul %s (%s)', substr( (string) $day['check_in'], 11 ), AttendanceAdmin::status_label( (string) ( $day['status'] ?? '' ) ) ) ); ?>
		<?php else : ?>
			<?php echo esc_html( sprintf( 'Sudah pulang pukul %s', substr( (string) $day['check_out'], 11 ) ) ); ?>
		<?php endif; ?>
		</p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:20px;">
			<input type="hidden" name="action" value="sb_scan_attendance">
			<input type="hidden" name="redirect_to" value="<?php echo esc_attr( self::page_url() ); ?>">
			<?php wp_nonce_field( 'sb_scan_attendance_action', 'sb_scan_attendance_nonce' ); ?>
			<div style="margin-bottom:16px;">
				<label for="sb-fe-scan-barcode" style="display:block;font-weight:600;margin-bottom:6px;font-size:15px;">Nilai Barcode</label>
				<input type="text" id="sb-fe-scan-barcode" name="barcode_value" required autocomplete="off" placeholder="Scan atau ketik nilai barcode" autofocus style="width:100%;box-sizing:border-box;padding:14px;font-size:17px;border:1px solid #cbd5e1;border-radius:8px;">
			</div>
			<div style="margin-bottom:16px;">
				<span style="display:block;font-weight:600;margin-bottom:6px;font-size:15px;">Lokasi GPS</span>
				<button type="button" id="sb-fe-scan-gps" style="padding:12px 20px;background:#fff;border:1px solid #2563eb;color:#2563eb;border-radius:8px;font-weight:600;cursor:pointer;font-size:15px;">Ambil GPS</button>
				<span id="sb-fe-scan-gps-msg" style="color:#64748b;font-size:14px;margin-left:8px;"></span><br>
				<input type="text" id="sb-fe-scan-lat" name="latitude" readonly placeholder="Lintang" style="width:48%;box-sizing:border-box;padding:10px;font-size:15px;border:1px solid #e2e8f0;border-radius:8px;margin-top:8px;">
				<input type="text" id="sb-fe-scan-lng" name="longitude" readonly placeholder="Bujur" style="width:48%;box-sizing:border-box;padding:10px;font-size:15px;border:1px solid #e2e8f0;border-radius:8px;margin-top:8px;">
			</div>
			<button type="submit" style="width:100%;padding:15px;background:#2563eb;color:#fff;border:none;border-radius:8px;font-weight:700;font-size:17px;cursor:pointer;">Scan</button>
		</form>
		<p style="margin:14px 0 0;color:#64748b;font-size:13px;">Perangkat ini diikat ke akun Anda pada scan pertama (anti titip absen). Bila ganti HP, minta admin melepas ikatan dari halaman Karyawan.</p>
		<script>
		(function () {
			var btn = document.getElementById( 'sb-fe-scan-gps' );
			var msg = document.getElementById( 'sb-fe-scan-gps-msg' );
			if ( ! btn ) { return; }
			btn.addEventListener( 'click', function () {
				if ( ! navigator.geolocation ) {
					msg.textContent = 'Perangkat ini tidak mendukung GPS.';
					return;
				}
				msg.textContent = 'Mengambil lokasi...';
				navigator.geolocation.getCurrentPosition( function ( pos ) {
					document.getElementById( 'sb-fe-scan-lat' ).value = pos.coords.latitude;
					document.getElementById( 'sb-fe-scan-lng' ).value = pos.coords.longitude;
					msg.textContent = 'Lokasi didapat.';
				}, function () {
					msg.textContent = 'Gagal mengambil lokasi. Izinkan akses lokasi di browser.';
				} );
			} );
		})();
		</script>
		<?php
		return self::wrap( ob_get_clean() );
	}

	private static function render_unlinked_view(): string {
		ob_start();
		?>
		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:24px;text-align:center;">
			<h2 style="margin:0 0 10px;font-size:20px;">Akun Belum Ditautkan</h2>
			<p style="margin:0 0 8px;color:#475569;font-size:15px;">Akun login Anda belum ditautkan ke data karyawan, jadi halaman ini belum bisa dipakai untuk scan.</p>
			<p style="margin:0;color:#475569;font-size:15px;">Minta admin menautkan akun Anda di halaman Karyawan (kolom Akun Login).</p>
		</div>
		<?php
		return self::wrap( ob_get_clean() );
	}

	private static function wrap( string $inner ): string {
		return '<div class="sb-app sb-container sb-container-narrow" style="max-width:680px;margin:0 auto;padding:24px 16px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;color:#0f172a;">'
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
			<?php if ( ! empty( $settings['store_logo'] ) ) : ?>
				<img src="<?php echo esc_url( $settings['store_logo'] ); ?>" alt="Logo Sagara Baja" style="max-height:64px;max-width:200px;object-fit:contain;margin-bottom:12px;">
			<?php else : ?>
				<div style="font-size:40px;margin-bottom:12px;">📱</div>
			<?php endif; ?>
			<h2 style="margin:0 0 8px;font-size:22px;">Scan Absensi — <?php echo esc_html( $settings['store_name'] ); ?></h2>
			<p style="margin:0 0 22px;color:#64748b;font-size:14px;">Silakan masuk dengan akun karyawan Anda untuk scan absensi masuk dan pulang dari HP.</p>
			<a href="<?php echo esc_url( $login_url ); ?>" style="display:inline-block;background:#2563eb;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;">Masuk (Login)</a>
		</div>
		<?php
		return ob_get_clean();
	}
}
