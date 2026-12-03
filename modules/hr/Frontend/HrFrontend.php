<?php
namespace SagaraBaja\Modules\Hr\Frontend;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Attendance\Frontend\ScanFrontend;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * HrFrontend — halaman Karyawan & Absensi front-end (Fase 2 Dashboard
 * Depan, pola E-Knowledge).
 *
 * Shortcode: [sb_hr]
 * Halaman otomatis: /karyawan/ (id tersimpan di option
 * 'sb_hr_page_id', dibuat idempoten via PageManager).
 *
 * Seksi mengikuti capability back office (HrAdmin + AttendanceAdmin):
 *   - Daftar karyawan (sb_view_employees) — EmployeeRepository,
 *   - Rekap absensi bulanan (sb_record_attendance) —
 *     AttendanceService::monthlyRecap,
 *   - Izin & cuti (sb_record_attendance): daftar pengajuan dari
 *     AttendanceService::listLeaves; tombol Setujui/Tolak hanya untuk
 *     sb_approve_leave, lewat handler front-end dengan nonce yang sama
 *     seperti AttendanceAdmin (sb_leave_decide_action).
 *
 * Halaman scan absensi ada di front-end sendiri (/scan-absensi/,
 * ScanFrontend): pegawai scan untuk dirinya sendiri dari HP.
 * Halaman ini hanya menaut ke sana.
 */
class HrFrontend {

	public const PAGE_SLUG   = 'karyawan';
	public const PAGE_OPTION = 'sb_hr_page_id';
	public const PAGE_TITLE  = 'Karyawan & Absensi — Sagara Baja';

	public static function register(): void {
		add_shortcode( 'sb_hr', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
		add_action( 'admin_post_sb_fe_leave_decide', [ self::class, 'handleLeaveDecide' ] );
	}

	public static function ensure_page(): int {
		return PageManager::ensure_page( self::PAGE_SLUG, self::PAGE_TITLE, '[sb_hr]', self::PAGE_OPTION );
	}

	public static function maybe_ensure_page(): void {
		if ( (int) get_option( self::PAGE_OPTION, 0 ) <= 0 ) {
			self::ensure_page();
		}
	}

	public static function page_url(): string {
		return PageManager::page_url( self::PAGE_OPTION, self::PAGE_SLUG );
	}

	/** URL halaman Scan Absensi front-end (/scan-absensi/). */
	public static function scan_url(): string {
		return ScanFrontend::page_url();
	}

	// ── Data ─────────────────────────────────────────────────────────────────

	/**
	 * Daftar karyawan aktif (sumber sama dengan HrAdmin).
	 *
	 * @return array<int, array>
	 */
	public static function list_employees( string $search = '' ): array {
		return ( new EmployeeRepository() )->list( $search, 200, 0 );
	}

	/**
	 * Rekap absensi satu bulan (sumber sama dengan AttendanceAdmin).
	 *
	 * @return array<int, array>
	 */
	public static function monthly_recap( int $year, int $month ): array {
		return ( new AttendanceService() )->monthlyRecap( $year, $month );
	}

	/**
	 * Semua pengajuan izin/cuti (sumber sama dengan AttendanceAdmin).
	 *
	 * @return array<int, array>
	 */
	public static function list_leaves(): array {
		return ( new AttendanceService() )->listLeaves();
	}

	public static function leave_status_label( string $status ): string {
		return [
			'diajukan'  => 'Menunggu Keputusan',
			'disetujui' => 'Disetujui',
			'ditolak'   => 'Ditolak',
		][ $status ] ?? $status;
	}

	public static function leave_type_label( string $type ): string {
		return [
			'izin'  => 'Izin',
			'cuti'  => 'Cuti',
			'sakit' => 'Sakit',
		][ $type ] ?? $type;
	}

	// ── Render ───────────────────────────────────────────────────────────────

	public static function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		$can_employees  = current_user_can( 'sb_view_employees' );
		$can_attendance = current_user_can( 'sb_record_attendance' );
		if ( ! $can_employees && ! $can_attendance ) {
			return self::render_denied_view( 'Akun Anda tidak memiliki wewenang melihat karyawan & absensi.' );
		}

		ob_start();
		?>
		<h2 style="margin:0 0 16px;font-size:24px;">Karyawan &amp; Absensi</h2>
		<?php if ( isset( $_GET['leave_decided'] ) ) : ?><div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:12px 16px;margin-bottom:14px;">Keputusan izin/cuti berhasil disimpan.</div><?php endif; ?>
		<?php if ( ! empty( $_GET['leave_error'] ) ) : ?><div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:12px 16px;margin-bottom:14px;"><?php echo esc_html( sanitize_text_field( $_GET['leave_error'] ) ); ?></div><?php endif; ?>
		<?php
		if ( $can_employees ) {
			echo self::render_employees_section();
		}
		if ( $can_attendance ) {
			echo self::render_attendance_section();
			echo self::render_leaves_section();
		}
		?>
		<?php
		return self::wrap( ob_get_clean() );
	}

	private static function render_employees_section(): string {
		$search    = sanitize_text_field( $_GET['s'] ?? '' );
		$employees = self::list_employees( $search );
		ob_start();
		?>
		<h3 style="margin:0 0 10px;">Daftar Karyawan</h3>
		<form method="get" style="margin-bottom:12px;font-size:14px;">
			<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="Cari nama atau kode…" style="padding:8px;border:1px solid #cbd5e1;border-radius:6px;min-width:240px;">
			<button type="submit" style="padding:8px 16px;background:#2563eb;color:#fff;border:none;border-radius:6px;font-weight:600;cursor:pointer;">Cari</button>
		</form>
		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow-x:auto;margin-bottom:18px;">
			<table style="width:100%;border-collapse:collapse;font-size:14px;">
				<thead><tr style="background:#f8fafc;text-align:left;"><th style="padding:12px;">Kode</th><th style="padding:12px;">Nama</th><th style="padding:12px;">Jabatan</th><th style="padding:12px;">Status</th></tr></thead>
				<tbody>
				<?php foreach ( $employees as $emp ) : ?>
					<tr style="border-top:1px solid #e2e8f0;">
						<td style="padding:12px;"><strong><?php echo esc_html( $emp['employee_code'] ); ?></strong></td>
						<td style="padding:12px;"><?php echo esc_html( $emp['name'] ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( $emp['position'] ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( ! empty( $emp['is_active'] ) ? 'Aktif' : 'Nonaktif' ); ?></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $employees ) : ?><tr><td colspan="4" style="padding:20px;text-align:center;color:#64748b;">Belum ada karyawan aktif.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function render_attendance_section(): string {
		$month_param = sanitize_text_field( $_GET['month'] ?? '' );
		if ( ! preg_match( '/^\d{4}-\d{2}$/', $month_param ) ) {
			$month_param = date( 'Y-m' );
		}
		[ $year, $month ] = array_map( 'intval', explode( '-', $month_param ) );
		$recap = self::monthly_recap( $year, $month );

		ob_start();
		?>
		<h3 style="margin:0 0 10px;">Rekap Absensi Bulanan</h3>
		<form method="get" style="margin-bottom:12px;font-size:14px;display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
			<label>Bulan: <input type="month" name="month" value="<?php echo esc_attr( $month_param ); ?>" style="padding:8px;border:1px solid #cbd5e1;border-radius:6px;"></label>
			<button type="submit" style="padding:8px 16px;background:#2563eb;color:#fff;border:none;border-radius:6px;font-weight:600;cursor:pointer;">Tampilkan</button>
			<a href="<?php echo esc_url( self::scan_url() ); ?>" style="color:#2563eb;">Buka Halaman Scan Absensi →</a>
		</form>
		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow-x:auto;margin-bottom:18px;">
			<table style="width:100%;border-collapse:collapse;font-size:14px;">
				<thead><tr style="background:#f8fafc;text-align:left;"><th style="padding:12px;">Karyawan</th><th style="padding:12px;">Hadir</th><th style="padding:12px;">Terlambat</th><th style="padding:12px;">Izin</th><th style="padding:12px;">Cuti</th><th style="padding:12px;">Sakit</th></tr></thead>
				<tbody>
				<?php foreach ( $recap as $row ) : ?>
					<tr style="border-top:1px solid #e2e8f0;">
						<td style="padding:12px;"><strong><?php echo esc_html( $row['name'] ); ?></strong> <span style="color:#64748b;">(<?php echo esc_html( $row['employee_code'] ); ?>)</span></td>
						<td style="padding:12px;"><?php echo esc_html( MoneyFormat::decimal( (float) $row['hadir'], 0 ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( MoneyFormat::decimal( (float) $row['terlambat'], 0 ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( MoneyFormat::decimal( (float) $row['izin'], 0 ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( MoneyFormat::decimal( (float) $row['cuti'], 0 ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( MoneyFormat::decimal( (float) $row['sakit'], 0 ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $recap ) : ?><tr><td colspan="6" style="padding:20px;text-align:center;color:#64748b;">Belum ada data rekap.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function render_leaves_section(): string {
		$leaves      = self::list_leaves();
		$can_approve = current_user_can( 'sb_approve_leave' );
		$names       = [];
		foreach ( ( new EmployeeRepository() )->list( '', 1000, 0 ) as $emp ) {
			$names[ (int) $emp['id'] ] = $emp['name'];
		}

		ob_start();
		?>
		<h3 style="margin:0 0 10px;">Pengajuan Izin &amp; Cuti</h3>
		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow-x:auto;">
			<table style="width:100%;border-collapse:collapse;font-size:14px;">
				<thead><tr style="background:#f8fafc;text-align:left;"><th style="padding:12px;">Karyawan</th><th style="padding:12px;">Jenis</th><th style="padding:12px;">Tanggal</th><th style="padding:12px;">Alasan</th><th style="padding:12px;">Status</th><th style="padding:12px;">Keputusan</th></tr></thead>
				<tbody>
				<?php foreach ( $leaves as $leave ) : ?>
					<tr style="border-top:1px solid #e2e8f0;">
						<td style="padding:12px;"><?php echo esc_html( $names[ (int) $leave['employee_id'] ] ?? ( '#' . (int) $leave['employee_id'] ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( self::leave_type_label( (string) $leave['type'] ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( $leave['start_date'] . ' s.d. ' . $leave['end_date'] ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( $leave['reason'] ?? '-' ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( self::leave_status_label( (string) $leave['status'] ) ); ?></td>
						<td style="padding:12px;white-space:nowrap;">
							<?php if ( $can_approve && (string) $leave['status'] === 'diajukan' ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
									<input type="hidden" name="action" value="sb_fe_leave_decide">
									<input type="hidden" name="sb_leave_decide_nonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_leave_decide_action' ) ); ?>">
									<input type="hidden" name="leave_id" value="<?php echo esc_attr( (int) $leave['id'] ); ?>">
									<button type="submit" name="decision" value="disetujui" style="padding:7px 12px;background:#059669;color:#fff;border:none;border-radius:6px;cursor:pointer;">Setujui</button>
								</form>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
									<input type="hidden" name="action" value="sb_fe_leave_decide">
									<input type="hidden" name="sb_leave_decide_nonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_leave_decide_action' ) ); ?>">
									<input type="hidden" name="leave_id" value="<?php echo esc_attr( (int) $leave['id'] ); ?>">
									<button type="submit" name="decision" value="ditolak" style="padding:7px 12px;background:#fff;border:1px solid #dc2626;color:#dc2626;border-radius:6px;cursor:pointer;">Tolak</button>
								</form>
							<?php else : ?>
								<span style="color:#64748b;">—</span>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $leaves ) : ?><tr><td colspan="6" style="padding:20px;text-align:center;color:#64748b;">Belum ada pengajuan izin/cuti.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return ob_get_clean();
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
			<div style="font-size:40px;margin-bottom:12px;">👥</div>
			<h2 style="margin:0 0 8px;font-size:22px;">Karyawan &amp; Absensi — <?php echo esc_html( $settings['store_name'] ); ?></h2>
			<p style="margin:0 0 22px;color:#64748b;font-size:14px;">Silakan masuk dengan akun staf Anda untuk melihat data karyawan, rekap absensi, dan pengajuan izin/cuti.</p>
			<a href="<?php echo esc_url( $login_url ); ?>" style="display:inline-block;background:#2563eb;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;">Masuk (Login)</a>
		</div>
		<?php
		return ob_get_clean();
	}

	// ── Handler admin-post (front-end) ───────────────────────────────────────

	public static function handleLeaveDecide(): void {
		if ( ! current_user_can( 'sb_approve_leave' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_leave_decide_action', 'sb_leave_decide_nonce' );

		$leave_id = (int) ( $_POST['leave_id'] ?? 0 );
		$decision = sanitize_text_field( wp_unslash( $_POST['decision'] ?? '' ) );
		try {
			( new AttendanceService() )->decideLeave( $leave_id, $decision, get_current_user_id() );
			AuditLogger::log( 'leave_decide', 'leave', (string) $leave_id, [ 'status' => 'diajukan' ], [ 'status' => $decision ] );
			wp_safe_redirect( self::page_url() . '?leave_decided=1' );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			wp_safe_redirect( self::page_url() . '?leave_error=' . urlencode( $e->getMessage() ) );
		}
		exit;
	}
}
