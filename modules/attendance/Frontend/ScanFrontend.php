<?php
namespace SagaraBaja\Modules\Attendance\Frontend;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Attendance\Admin\AttendanceAdmin;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Hr\Frontend\HrFrontend;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Core\Helpers\SbTime;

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
	public const PAGE_TITLE  = 'Scan Absensi';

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
		$today   = substr( (string) SbTime::now(), 0, 10 );
		$day     = $service->getDay( (int) $employee['id'], $today );

		ob_start();
		echo AppShell::head( 'Scan Absensi', self::page_url() );
		?>
		<p style="margin:0 0 16px;color:#475569;font-size:15px;"><?php echo esc_html( $employee['name'] . ' (' . $employee['employee_code'] . ')' ); ?> — <?php echo esc_html( $employee['position'] ); ?></p>

		<?php if ( $notice === 'scanin' ) : ?><div class="sb-notice sb-notice-success">Absen masuk berhasil dicatat (<?php echo esc_html( AttendanceAdmin::status_label( $scan_status ) ); ?>).</div><?php endif; ?>
		<?php if ( $notice === 'scanout' ) : ?><div class="sb-notice sb-notice-success">Absen pulang berhasil dicatat.</div><?php endif; ?>
		<?php if ( $error !== '' ) : ?><div class="sb-notice sb-notice-error"><?php echo esc_html( $error ); ?></div><?php endif; ?>

		<p style="margin:0 0 8px;color:#475569;font-size:14px;">Mesin absen buka pukul <?php echo esc_html( $scan->openTime() ); ?>; masuk setelah <?php echo esc_html( $service->startTime() ); ?> dihitung terlambat. Scan kedua di hari yang sama tercatat sebagai pulang (jeda minimum 5 menit sesudah masuk).</p>
		<p style="margin:0 0 18px;font-size:14px;"><strong>Status hari ini:</strong>
		<?php if ( ! $day || empty( $day['check_in'] ) ) : ?>
			<?php echo esc_html( $day ? AttendanceAdmin::status_label( (string) ( $day['status'] ?? '' ) ) : 'Belum masuk' ); ?>
		<?php elseif ( empty( $day['check_out'] ) ) : ?>
			<?php echo esc_html( sprintf( 'Sudah masuk pukul %s (%s)', substr( (string) $day['check_in'], 11 ), AttendanceAdmin::status_label( (string) ( $day['status'] ?? '' ) ) ) ); ?>
		<?php else : ?>
			<?php echo esc_html( sprintf( 'Sudah pulang pukul %s', substr( (string) $day['check_out'], 11 ) ) ); ?>
		<?php endif; ?>
		</p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sb-card">
			<input type="hidden" name="action" value="sb_scan_attendance">
			<input type="hidden" name="redirect_to" value="<?php echo esc_attr( self::page_url() ); ?>">
			<?php wp_nonce_field( 'sb_scan_attendance_action', 'sb_scan_attendance_nonce' ); ?>
			<div style="margin-bottom:16px;">
				<label for="sb-fe-scan-barcode" style="display:block;font-weight:600;margin-bottom:6px;font-size:15px;">Nilai Barcode</label>
				<input type="text" id="sb-fe-scan-barcode" name="barcode_value" required autocomplete="off" placeholder="Scan atau ketik nilai barcode" autofocus style="width:100%;box-sizing:border-box;padding:14px;font-size:17px;">
			</div>
			<div style="margin-bottom:16px;">
				<span style="display:block;font-weight:600;margin-bottom:6px;font-size:15px;">Lokasi GPS</span>
				<button type="button" id="sb-fe-scan-gps" class="sb-btn sb-btn-secondary" style="padding:12px 20px;font-size:15px;">Ambil GPS</button>
				<span id="sb-fe-scan-gps-msg" style="color:#64748b;font-size:14px;margin-left:8px;"></span><br>
				<input type="text" id="sb-fe-scan-lat" name="latitude" readonly placeholder="Lintang" style="width:48%;box-sizing:border-box;padding:10px;font-size:15px;margin-top:8px;">
				<input type="text" id="sb-fe-scan-lng" name="longitude" readonly placeholder="Bujur" style="width:48%;box-sizing:border-box;padding:10px;font-size:15px;margin-top:8px;">
			</div>
			<button type="submit" class="sb-btn sb-btn-primary" style="width:100%;padding:15px;font-size:17px;">Scan</button>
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
		<div class="sb-card" style="text-align:center;">
			<h2 style="margin:0 0 10px;font-size:20px;">Akun Belum Ditautkan</h2>
			<p style="margin:0 0 8px;color:#475569;font-size:15px;">Akun login Anda belum ditautkan ke data karyawan, jadi halaman ini belum bisa dipakai untuk scan.</p>
			<p style="margin:0;color:#475569;font-size:15px;">Minta admin menautkan akun Anda di halaman Karyawan (kolom Akun Login).</p>
			<?php if ( current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) : ?>
				<p style="margin:18px 0 0;"><a class="sb-btn sb-btn-primary" href="<?php echo esc_url( HrFrontend::page_url() ); ?>">Buka Daftar Karyawan</a></p>
				<p style="margin:10px 0 0;color:#64748b;font-size:13px;">Anda pengelola karyawan: cari nama karyawan di daftar — baris yang belum tertaut ditandai — lalu tautkan akunnya di form Ubah (kolom Akun Login).</p>
			<?php endif; ?>
		</div>
		<?php
		return self::wrap( ob_get_clean() );
	}

	private static function wrap( string $inner ): string {
		// Kerangka aplikasi yang sama seperti halaman lain (Fase 3.1),
		// dalam container sempit khas halaman kios scan. Alur scan tetap
		// redirect admin-post — halaman ini memang tanpa fragmen AJAX.
		return '<div class="sb-app sb-container sb-container-narrow">'
			. AppShell::bar( 'scan' )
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
