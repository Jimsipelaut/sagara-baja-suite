<?php
namespace SagaraBaja\Modules\Hr\Frontend;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Helpers\ProtectedUpload;
use SagaraBaja\Core\Helpers\SbTime;
use SagaraBaja\Core\Helpers\StatusLabel;
use SagaraBaja\Modules\Attendance\Admin\AttendanceAdmin;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Attendance\Frontend\ScanFrontend;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Hr\Admin\HrAdmin;
use SagaraBaja\Modules\Hr\Repositories\EmployeeDocumentRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeHistoryRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Hr\Services\EmployeeAccountProvisioning;
use SagaraBaja\Modules\Hr\Services\OrgChart;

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
 *     AttendanceService::monthlyRecap, tersaring: karyawan biasa
 *     hanya baris miliknya, semua baris hanya pihak berhak
 *     (VIEW_EMPLOYEES/MANAGE_EMPLOYEES/APPROVE_LEAVE),
 *   - Izin & cuti (sb_record_attendance): daftar pengajuan dari
 *     AttendanceService::listLeaves dengan saringan yang sama;
 *     tombol Setujui/Tolak hanya untuk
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
	public const PAGE_TITLE  = 'Karyawan & Absensi';

	public static function register(): void {
		add_shortcode( 'sb_hr', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
		add_action( 'admin_post_sb_fe_leave_decide', [ self::class, 'handleLeaveDecide' ] );
		add_action( 'wp_ajax_sb_fe_leave_decide',    [ self::class, 'ajaxLeaveDecide' ] );
		// Fase 3: pengajuan izin + master karyawan penuh (CRUD, dokumen, riwayat).
		add_action( 'admin_post_sb_fe_leave_submit', [ self::class, 'handleLeaveSubmit' ] );
		add_action( 'wp_ajax_sb_fe_leave_submit',    [ self::class, 'ajaxLeaveSubmit' ] );
		add_action( 'admin_post_sb_fe_employee_save', [ self::class, 'handleEmployeeSave' ] );
		add_action( 'wp_ajax_sb_fe_employee_save',    [ self::class, 'ajaxEmployeeSave' ] );
		add_action( 'admin_post_sb_fe_employee_deactivate', [ self::class, 'handleEmployeeDeactivate' ] );
		add_action( 'wp_ajax_sb_fe_employee_deactivate',    [ self::class, 'ajaxEmployeeDeactivate' ] );
		add_action( 'admin_post_sb_fe_employee_reset_device', [ self::class, 'handleEmployeeResetDevice' ] );
		add_action( 'wp_ajax_sb_fe_employee_reset_device',    [ self::class, 'ajaxEmployeeResetDevice' ] );
		add_action( 'admin_post_sb_fe_employee_document_upload', [ self::class, 'handleDocumentUpload' ] );
		add_action( 'wp_ajax_sb_fe_employee_document_upload',    [ self::class, 'ajaxDocumentUpload' ] );
		add_action( 'admin_post_sb_fe_employee_document_delete', [ self::class, 'handleDocumentDelete' ] );
		add_action( 'wp_ajax_sb_fe_employee_document_delete',    [ self::class, 'ajaxDocumentDelete' ] );
		add_action( 'admin_post_sb_fe_employee_document_download', [ self::class, 'handleDocumentDownload' ] );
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
		return AttendanceAdmin::filter_rows_own( ( new AttendanceService() )->monthlyRecap( $year, $month ) );
	}

	/**
	 * Semua pengajuan izin/cuti (sumber sama dengan AttendanceAdmin).
	 *
	 * @return array<int, array>
	 */
	public static function list_leaves(): array {
		return AttendanceAdmin::filter_rows_own( ( new AttendanceService() )->listLeaves() );
	}

	public static function leave_status_label( string $status ): string {
		return [
			'diajukan'  => 'Menunggu Keputusan',
			'disetujui' => 'Disetujui',
			'ditolak'   => 'Ditolak',
		][ $status ] ?? StatusLabel::label( $status );
	}

	public static function leave_type_label( string $type ): string {
		return [
			'izin'  => 'Izin',
			'cuti'  => 'Cuti',
			'sakit' => 'Sakit',
		][ $type ] ?? StatusLabel::label( $type );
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
		SyncEngine::enqueue();
		$params = self::current_params();
		return AppShell::page( 'karyawan', 'hr', $params, self::render_fragment( $params ) );
	}

	/**
	 * Konteks halaman saat ini dari query string.
	 *
	 * @return array<string,mixed>
	 */
	private static function current_params(): array {
		$section = sanitize_key( wp_unslash( $_GET['section'] ?? '' ) );
		return [
			'view'        => sanitize_text_field( wp_unslash( $_GET['view'] ?? '' ) ) === 'employee' ? 'employee' : '',
			'employee_id' => (int) ( $_GET['employee_id'] ?? 0 ),
			'tab'         => sanitize_key( wp_unslash( $_GET['tab'] ?? 'data' ) ),
			'section'     => in_array( $section, [ 'karyawan', 'absensi', 'struktur' ], true ) ? $section : '',
			'month'       => sanitize_text_field( wp_unslash( $_GET['month'] ?? '' ) ),
			's'           => sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ),
		];
	}

	/**
	 * Tab modul Karyawan (Fase 3.1): Karyawan | Absensi & Izin | Struktur
	 * Organisasi (0.17.4, Fase D) — hanya tab yang user berhak lihat yang
	 * ditawarkan. Bagan struktur memakai cap lihat karyawan yang sama.
	 */
	private static function render_section_tabs( string $active, bool $can_employees, bool $can_attendance, array $params ): string {
		$base  = [ 'view' => '', 'employee_id' => 0, 'tab' => 'data', 'month' => (string) ( $params['month'] ?? '' ), 's' => '' ];
		$items = [];
		if ( $can_employees ) {
			$items[] = [
				'key'    => 'karyawan',
				'label'  => 'Karyawan',
				'url'    => self::page_url(),
				'params' => array_merge( $base, [ 'section' => 'karyawan' ] ),
			];
			$items[] = [
				'key'    => 'struktur',
				'label'  => 'Struktur Organisasi',
				'url'    => add_query_arg( 'section', 'struktur', self::page_url() ),
				'params' => array_merge( $base, [ 'section' => 'struktur' ] ),
			];
		}
		if ( $can_attendance ) {
			$items[] = [
				'key'    => 'absensi',
				'label'  => 'Absensi & Izin',
				'url'    => add_query_arg( 'section', 'absensi', self::page_url() ),
				'params' => array_merge( $base, [ 'section' => 'absensi' ] ),
			];
		}
		if ( count( $items ) < 2 ) {
			return '';
		}
		return AppShell::tabs( $items, $active );
	}

	/**
	 * Fragmen modul 'hr' untuk mesin sinkron (Fase 3).
	 *
	 * @param array<string,mixed> $params
	 */
	public static function render_fragment( array $params ): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		$can_employees  = current_user_can( 'sb_view_employees' );
		$can_attendance = current_user_can( 'sb_record_attendance' );
		if ( ! $can_employees && ! $can_attendance ) {
			return self::render_denied_view( 'Akun Anda tidak memiliki wewenang melihat karyawan & absensi.' );
		}
		if ( ( $params['view'] ?? '' ) === 'employee' && $can_employees ) {
			return self::render_employee_detail_inner( (int) ( $params['employee_id'] ?? 0 ), (string) ( $params['tab'] ?? 'data' ) );
		}

		// Tab aktif: param section menang; tanpa param, Karyawan dulu bila
		// berhak, selain itu Absensi & Izin.
		$section = (string) ( $params['section'] ?? '' );
		if ( $section !== 'absensi' && $section !== 'karyawan' && $section !== 'struktur' ) {
			$section = $can_employees ? 'karyawan' : 'absensi';
		}
		if ( $section === 'struktur' && ! $can_employees ) {
			$section = 'karyawan';
		}
		if ( $section === 'karyawan' && ! $can_employees ) {
			$section = 'absensi';
		}
		if ( $section === 'absensi' && ! $can_attendance ) {
			$section = 'karyawan';
		}

		ob_start();
		$flash = '';
		if ( ! $is_new && function_exists( 'get_transient' ) ) {
			$key = 'sb_emp_flash_' . get_current_user_id() . '_' . $employee_id;
			$flash = (string) get_transient( $key );
			if ( $flash !== '' ) { delete_transient( $key ); }
		}
		echo AppShell::head( 'Karyawan & Absensi', self::page_url() );
		echo self::render_section_tabs( $section, $can_employees, $can_attendance, $params );
		?>
		<?php if ( isset( $_GET['leave_decided'] ) ) : ?><div class="sb-notice sb-notice-success">Keputusan izin/cuti berhasil disimpan.</div><?php endif; ?>
		<?php if ( ! empty( $_GET['leave_error'] ) ) : ?><div class="sb-notice sb-notice-error"><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['leave_error'] ) ) ); ?></div><?php endif; ?>
		<?php
		if ( $section === 'karyawan' ) {
			echo self::render_employees_section( $params );
		} elseif ( $section === 'struktur' ) {
			echo self::render_structure_section();
		} else {
			echo self::render_attendance_section( $params );
			echo self::render_leaves_section();
		}
		?>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Seksi bagan struktur organisasi (0.17.4, Fase D): Ramdan di puncak
	 * sebagai Owner sekaligus Admin, karyawan di bawahnya per jabatan.
	 */
	private static function render_structure_section(): string {
		ob_start();
		?>
		<h3>Struktur Organisasi</h3>
		<p style="color:#64748b;margin:0 0 16px;">Ramdan sebagai Owner sekaligus Admin Sagara Baja di puncak bagan; karyawan di bawahnya dikelompokkan per jabatan.</p>
		<?php echo OrgChart::render( OrgChart::load() ); ?>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * @param array<string,mixed> $params
	 */
	private static function render_employees_section( array $params = [] ): string {
		$search    = (string) ( $params['s'] ?? '' );
		$employees = self::list_employees( $search );
		$can_manage = current_user_can( Capabilities::MANAGE_EMPLOYEES );
		ob_start();
		?>
		<h3>Daftar Karyawan</h3>
		<?php if ( $can_manage ) : ?>
			<p class="sb-actions" style="margin-bottom:12px;"><a class="sb-btn sb-btn-primary" href="<?php echo esc_url( add_query_arg( [ 'view' => 'employee', 'employee_id' => 0 ], self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'employee', 'employee_id' => 0, 'tab' => 'data', 'section' => 'karyawan', 'month' => '', 's' => '' ] ); ?>>+ Tambah Karyawan</a></p>
		<?php endif; ?>
		<form method="get" class="sb-filterbar" data-sb-nav-form>
			<input type="hidden" name="section" value="karyawan">
			<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="Cari nama atau kode…" style="min-width:240px;">
			<button type="submit" class="sb-btn">Cari</button>
		</form>
		<div class="sb-table-wrap sb-section">
			<table>
				<thead><tr><th>Kode</th><th>Nama</th><th>Jabatan</th><th>Akun Login</th><th>Status</th></tr></thead>
				<tbody>
				<?php foreach ( $employees as $emp ) : ?>
					<tr>
						<td><strong><?php echo esc_html( $emp['employee_code'] ); ?></strong></td>
						<td><a href="<?php echo esc_url( add_query_arg( [ 'view' => 'employee', 'employee_id' => (int) $emp['id'] ], self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'employee', 'employee_id' => (int) $emp['id'], 'tab' => 'data', 'section' => 'karyawan', 'month' => '', 's' => '' ] ); ?>><strong><?php echo esc_html( $emp['name'] ); ?></strong></a></td>
						<td><?php echo esc_html( $emp['position'] ); ?></td>
						<td>
							<?php if ( ! empty( $emp['user_id'] ) ) : ?>
								Tertaut
							<?php elseif ( $can_manage ) : ?>
								<a href="<?php echo esc_url( add_query_arg( [ 'view' => 'employee', 'employee_id' => (int) $emp['id'] ], self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'employee', 'employee_id' => (int) $emp['id'], 'tab' => 'data', 'section' => 'karyawan', 'month' => '', 's' => '' ] ); ?> style="color:#b91c1c;font-weight:600;">Belum tertaut akun — tautkan</a>
							<?php else : ?>
								<span style="color:#b91c1c;">Belum tertaut akun</span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( ! empty( $emp['is_active'] ) ? 'Aktif' : 'Nonaktif' ); ?></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $employees ) : ?><tr><td colspan="5" style="padding:20px;text-align:center;color:#64748b;">Belum ada karyawan aktif. Tambahkan karyawan pertama — QR absensinya dibuat otomatis.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * @param array<string,mixed> $params
	 */
	private static function render_attendance_section( array $params = [] ): string {
		$month_param = (string) ( $params['month'] ?? '' );
		if ( ! preg_match( '/^\d{4}-\d{2}$/', $month_param ) ) {
			$month_param = SbTime::format( 'Y-m' );
		}
		[ $year, $month ] = array_map( 'intval', explode( '-', $month_param ) );
		$recap = self::monthly_recap( $year, $month );

		ob_start();
		?>
		<h3>Rekap Absensi Bulanan</h3>
		<form method="get" class="sb-filterbar" data-sb-nav-form>
			<input type="hidden" name="section" value="absensi">
			<label>Bulan: <input type="month" name="month" value="<?php echo esc_attr( $month_param ); ?>"></label>
			<button type="submit" class="sb-btn">Tampilkan</button>
			<a href="<?php echo esc_url( self::scan_url() ); ?>">Buka Halaman Scan Absensi →</a>
		</form>
		<div class="sb-table-wrap sb-section">
			<table>
				<thead><tr><th>Karyawan</th><th>Hadir</th><th>Terlambat</th><th>Izin</th><th>Cuti</th><th>Sakit</th></tr></thead>
				<tbody>
				<?php foreach ( $recap as $row ) : ?>
					<tr>
						<td><strong><?php echo esc_html( $row['name'] ); ?></strong> <span style="color:#64748b;">(<?php echo esc_html( $row['employee_code'] ); ?>)</span></td>
						<td><?php echo esc_html( MoneyFormat::decimal( (float) $row['hadir'], 0 ) ); ?></td>
						<td><?php echo esc_html( MoneyFormat::decimal( (float) $row['terlambat'], 0 ) ); ?></td>
						<td><?php echo esc_html( MoneyFormat::decimal( (float) $row['izin'], 0 ) ); ?></td>
						<td><?php echo esc_html( MoneyFormat::decimal( (float) $row['cuti'], 0 ) ); ?></td>
						<td><?php echo esc_html( MoneyFormat::decimal( (float) $row['sakit'], 0 ) ); ?></td>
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
		// 0.17.6, temuan audit F3 front-end: dropdown pengajuan izin
		// hanya berisi karyawan yang boleh diajukan pengirim — semua
		// karyawan aktif untuk manajer/penyetuju, dirinya sendiri
		// untuk non-manajer, dan pesan bila akun belum ditautkan.
		$can_act_for_others = $can_approve || current_user_can( Capabilities::MANAGE_EMPLOYEES );
		$linked             = $can_act_for_others ? null : ( new EmployeeRepository() )->findByUserId( get_current_user_id() );
		// SEDANG Tema 2 (0.17.30): alasan izin hanya manajer/
		// penyetuju atau pemilik pengajuan sendiri.
		$own_employee_id    = $can_act_for_others
			? 0
			: ( $linked ? (int) $linked['id'] : 0 );
		$leave_employees    = [];
		if ( $can_act_for_others ) {
			foreach ( ( new EmployeeRepository() )->list( '', 1000, 0 ) as $emp ) {
				if ( ! empty( $emp['is_active'] ) ) {
					$leave_employees[] = $emp;
				}
			}
		} elseif ( $linked && ! empty( $linked['is_active'] ) ) {
			$leave_employees[] = $linked;
		}
		$names       = [];
		$name_source = AttendanceAdmin::can_view_all_attendance()
			? ( new EmployeeRepository() )->list( '', 1000, 0 )
			: AttendanceAdmin::filter_employees_own( ( new EmployeeRepository() )->list( '', 1000, 0 ) );
		foreach ( $name_source as $emp ) {
			$names[ (int) $emp['id'] ] = $emp['name'];
		}

		ob_start();
		?>
		<h3>Pengajuan Izin &amp; Cuti</h3>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card sb-section">
			<input type="hidden" name="action" value="sb_fe_leave_submit">
			<?php wp_nonce_field( 'sb_fe_leave_submit_action' ); ?>
			<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
			<h4 style="margin:0 0 12px;">Ajukan Izin / Cuti / Sakit</h4>
			<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;">
				<label style="font-size:13px;">Karyawan<br>
					<?php if ( $leave_employees ) : ?>
					<select name="employee_id" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
						<?php foreach ( $leave_employees as $emp ) : ?><option value="<?php echo esc_attr( (int) $emp['id'] ); ?>"><?php echo esc_html( $emp['name'] . ' (' . $emp['employee_code'] . ')' ); ?></option><?php endforeach; ?>
					</select>
					<?php else : ?>
					<span style="display:block;padding:9px;border:1px solid #fecaca;border-radius:6px;background:#fef2f2;color:#b91c1c;">Akun Anda belum ditautkan ke data karyawan. Minta admin menautkannya di halaman Karyawan.</span>
					<?php endif; ?></label>
				<label style="font-size:13px;">Jenis<br>
					<select name="type" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"><option value="izin">Izin</option><option value="cuti">Cuti</option><option value="sakit">Sakit</option></select></label>
				<label style="font-size:13px;">Mulai<br><input type="date" name="start_date" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;">Selesai<br><input type="date" name="end_date" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;">Alasan<br><input type="text" name="reason" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
			</div>
			<p style="margin:12px 0 0;"><button type="submit" class="sb-btn">Kirim Pengajuan</button></p>
		</form>
		<div class="sb-table-wrap">
			<table>
				<thead><tr><th>Karyawan</th><th>Jenis</th><th>Tanggal</th><th>Alasan</th><th>Status</th><th>Keputusan</th></tr></thead>
				<tbody>
				<?php foreach ( $leaves as $leave ) : ?>
					<tr>
						<td><?php echo esc_html( $names[ (int) $leave['employee_id'] ] ?? ( '#' . (int) $leave['employee_id'] ) ); ?></td>
						<td><?php echo esc_html( self::leave_type_label( (string) $leave['type'] ) ); ?></td>
						<td><?php echo esc_html( $leave['start_date'] . ' s.d. ' . $leave['end_date'] ); ?></td>
						<td><?php echo ( $can_act_for_others || (int) $leave['employee_id'] === $own_employee_id ) ? esc_html( $leave['reason'] ?? '-' ) : '—'; ?></td>
						<td><?php echo esc_html( self::leave_status_label( (string) $leave['status'] ) ); ?></td>
						<td style="white-space:nowrap;">
							<?php if ( $can_approve && (string) $leave['status'] === 'diajukan' ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form style="display:inline;">
									<input type="hidden" name="action" value="sb_fe_leave_decide">
									<input type="hidden" name="sb_leave_decide_nonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_leave_decide_action' ) ); ?>">
									<input type="hidden" name="leave_id" value="<?php echo esc_attr( (int) $leave['id'] ); ?>">
									<input type="hidden" name="decision" value="disetujui">
									<button type="submit" class="sb-btn" style="padding:10px 18px;font-size:15px;font-weight:700;background:#16a34a;color:#fff;">✓ Setujui</button>
								</form>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form style="display:inline;">
									<input type="hidden" name="action" value="sb_fe_leave_decide">
									<input type="hidden" name="sb_leave_decide_nonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_leave_decide_action' ) ); ?>">
									<input type="hidden" name="leave_id" value="<?php echo esc_attr( (int) $leave['id'] ); ?>">
									<input type="hidden" name="decision" value="ditolak">
									<button type="submit" class="sb-btn sb-btn-danger" style="padding:10px 18px;font-size:15px;font-weight:700;">✕ Tolak</button>
								</form>
							<?php else : ?>
								<span style="color:#64748b;">—</span>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $leaves ) : ?><tr><td colspan="6" style="padding:20px;text-align:center;color:#64748b;">Belum ada pengajuan izin/cuti. Pengajuan karyawan akan muncul di sini untuk disetujui.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function wrap( string $inner ): string {
		return '<div class="sb-app sb-container">'
			. '<p style="margin:0 0 14px;font-size:13px;"><a href="' . esc_url( DashboardFrontend::page_url() ) . '" style="color:#2563eb;text-decoration:none;">← Dashboard</a></p>'
			. $inner . '</div>';
	}

	private static function render_denied_view( string $message ): string {
		return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">' . esc_html( $message ) . '</p><p><a href="' . esc_url( AppShell::logout_url() ) . '">Keluar (Logout)</a></p></div>';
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

	// ── Detail karyawan (Fase 3: data + dokumen + riwayat) ───────────────────

	private static function detail_url( int $employee_id, string $tab = 'data' ): string {
		return add_query_arg( [ 'view' => 'employee', 'employee_id' => $employee_id, 'tab' => $tab ], self::page_url() );
	}

	private static function render_employee_detail_inner( int $employee_id, string $tab ): string {
		$can_manage = current_user_can( Capabilities::MANAGE_EMPLOYEES );
		$repo       = new EmployeeRepository();
		$employee   = $employee_id > 0 ? $repo->find( $employee_id ) : null;
		if ( $employee_id > 0 && ! $employee ) {
			return '<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:16px;">Karyawan tidak ditemukan. <a href="' . esc_url( self::page_url() ) . '">Kembali ke daftar</a></div>';
		}
		if ( ! in_array( $tab, [ 'data', 'dokumen', 'riwayat' ], true ) ) {
			$tab = 'data';
		}
		$is_new = $employee === null;

		ob_start();
		echo AppShell::head( 'Karyawan & Absensi', self::page_url(), $is_new ? 'Tambah Karyawan' : $employee['name'] . ' (' . $employee['employee_code'] . ')' );
		?>
		<?php if ( $flash !== '' ) : ?><div class="sb-notice sb-notice-success"><?php echo esc_html( $flash ); ?></div><?php endif; ?>
		<?php if ( ! $is_new ) : ?>
			<div class="sb-pills">
				<?php foreach ( [ 'data' => 'Data Karyawan', 'dokumen' => 'Dokumen', 'riwayat' => 'Riwayat' ] as $key => $label ) : ?>
					<a class="sb-pill<?php echo $tab === $key ? ' is-active' : ''; ?>" href="<?php echo esc_url( self::detail_url( $employee_id, $key ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'employee', 'employee_id' => $employee_id, 'tab' => $key, 'section' => 'karyawan', 'month' => '', 's' => '' ] ); ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
		<?php
		if ( $tab === 'dokumen' && ! $is_new ) {
			echo self::render_employee_documents( $employee, $can_manage );
		} elseif ( $tab === 'riwayat' && ! $is_new ) {
			echo self::render_employee_history( $employee );
		} else {
			echo self::render_employee_form( $employee, $can_manage );
			if ( ! $is_new && $can_manage ) {
				echo ScanFrontend::render_qr_card( $employee, true );
			}
		}
		return (string) ob_get_clean();
	}

	/**
	 * @param array|null $employee
	 */
	private static function render_employee_form( ?array $employee, bool $can_manage ): string {
		$e = $employee ?: [];
		ob_start();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card" style="max-width:720px;">
			<input type="hidden" name="action" value="sb_fe_employee_save">
			<?php wp_nonce_field( 'sb_fe_employee_save_action' ); ?>
			<input type="hidden" name="employee_id" value="<?php echo esc_attr( (int) ( $e['id'] ?? 0 ) ); ?>">
			<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;">
				<?php if ( empty( $e['id'] ) ) : ?>
					<label style="font-size:13px;">Kode Karyawan (kosong = otomatis)<br><input type="text" name="employee_code" value="" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<?php endif; ?>
				<label style="font-size:13px;">Nama<br><input type="text" name="name" value="<?php echo esc_attr( (string) ( $e['name'] ?? '' ) ); ?>" required <?php echo $can_manage ? '' : 'readonly'; ?> style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;">Jabatan<br><input type="text" name="position" value="<?php echo esc_attr( (string) ( $e['position'] ?? '' ) ); ?>" required <?php echo $can_manage ? '' : 'readonly'; ?> style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;">NIK (KTP)<br><input type="text" name="nik" value="<?php echo esc_attr( (string) ( $e['nik'] ?? '' ) ); ?>" <?php echo $can_manage ? '' : 'readonly'; ?> style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;">Tempat Lahir<br><input type="text" name="birth_place" value="<?php echo esc_attr( (string) ( $e['birth_place'] ?? '' ) ); ?>" <?php echo $can_manage ? '' : 'readonly'; ?> style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;">Tanggal Lahir<br><input type="date" name="birth_date" value="<?php echo esc_attr( (string) ( $e['birth_date'] ?? '' ) ); ?>" <?php echo $can_manage ? '' : 'readonly'; ?> style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;">Jenis Kelamin<br>
					<select name="gender" <?php echo $can_manage ? '' : 'disabled'; ?> style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
						<option value="">—</option>
						<option value="L" <?php echo ( $e['gender'] ?? '' ) === 'L' ? 'selected' : ''; ?>>Laki-laki (L)</option>
						<option value="P" <?php echo ( $e['gender'] ?? '' ) === 'P' ? 'selected' : ''; ?>>Perempuan (P)</option>
					</select></label>
				<label style="font-size:13px;">Agama<br><input type="text" name="religion" value="<?php echo esc_attr( (string) ( $e['religion'] ?? '' ) ); ?>" <?php echo $can_manage ? '' : 'readonly'; ?> style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;">Telepon<br><input type="text" name="phone" value="<?php echo esc_attr( (string) ( $e['phone'] ?? '' ) ); ?>" <?php echo $can_manage ? '' : 'readonly'; ?> style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;">Akun Login (WordPress)<br>
					<select name="user_id" <?php echo $can_manage ? '' : 'disabled'; ?> style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
						<option value="0">— Tidak ditautkan —</option>
						<?php foreach ( HrAdmin::employee_login_users( (int) ( $e['user_id'] ?? 0 ) ) as $u ) : ?>
							<option value="<?php echo esc_attr( (int) $u->ID ); ?>" <?php echo (int) ( $e['user_id'] ?? 0 ) === (int) $u->ID ? 'selected' : ''; ?>><?php echo esc_html( HrAdmin::login_user_option_label( $u ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<?php if ( ! $can_manage ) : ?><input type="hidden" name="user_id" value="<?php echo esc_attr( (string) ( $e['user_id'] ?? 0 ) ); ?>"><?php endif; ?>
					<span style="color:#64748b;">Akun dipakai scan absensi; satu akun satu karyawan.</span></label>
				<?php $actor = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null; $actor_roles = $actor ? (array) ( $actor->roles ?? [] ) : []; ?>
				<?php if ( $can_manage && empty( $e['id'] ) && EmployeeAccountProvisioning::can_provision( $actor_roles ) ) : ?>
				<div style="grid-column:1/-1;border:1px solid #e2e8f0;border-radius:8px;padding:12px;">
					<label style="font-size:14px;"><input type="checkbox" id="sb-fe-create-account" name="create_account" value="1"> <strong>Buat akun login sekalian</strong></label>
					<p style="margin:6px 0;color:#64748b;font-size:13px;">Akun dibuatkan sistem, langsung tertaut, kata sandi awal tampil sekali sesudah simpan. Kosongkan Akun Login di atas bila memakai opsi ini.</p>
					<div id="sb-fe-account-fields" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;">
						<label style="font-size:13px;">Username<br><input type="text" name="account_username" autocomplete="off" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
						<label style="font-size:13px;">Kata Sandi Awal (opsional)<br><input type="password" name="account_password" autocomplete="new-password" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"><span style="color:#64748b;">Kosong = acak tampil sekali. Isi = minimal 8 karakter.</span></label>
						<label style="font-size:13px;">Email<br><input type="email" name="account_email" autocomplete="off" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
						<div style="font-size:13px;">Peran Sagara (boleh lebih dari satu):<br>
						<?php foreach ( EmployeeAccountProvisioning::allowed_roles_for( $actor_roles, Roles::assignable_role_keys() ) as $role_key ) : ?>
							<label style="display:inline-block;margin:4px 12px 4px 0;"><input type="checkbox" name="account_roles[]" value="<?php echo esc_attr( $role_key ); ?>"> <?php echo esc_html( Roles::role_label( $role_key ) ); ?></label>
						<?php endforeach; ?></div>
					</div>
					<script>(function(){var c=document.getElementById('sb-fe-create-account'),f=document.getElementById('sb-fe-account-fields');if(c&&f){c.addEventListener('change',function(){f.style.display=c.checked?'grid':'none';});}})();</script>
				</div>
				<?php endif; ?>
				<label style="font-size:13px;grid-column:1/-1;">Alamat<br><textarea name="address" rows="2" <?php echo $can_manage ? '' : 'readonly'; ?> style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"><?php echo esc_textarea( (string) ( $e['address'] ?? '' ) ); ?></textarea></label>
			</div>
			<?php if ( $can_manage ) : ?>
				<p style="margin:14px 0 0;"><button type="submit" style="padding:10px 18px;background:#0050f0;color:#fff;border:none;border-radius:8px;font-weight:600;cursor:pointer;">Simpan Karyawan</button></p>
			<?php endif; ?>
		</form>
		<?php if ( $can_manage && ! empty( $e['id'] ) ) : ?>
			<div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:16px;">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-confirm="Reset perangkat absensi karyawan ini? Pegawai harus menautkan ulang HP-nya saat scan berikutnya." style="margin:0;">
					<input type="hidden" name="action" value="sb_fe_employee_reset_device">
					<?php wp_nonce_field( 'sb_fe_employee_reset_device_action' ); ?>
					<input type="hidden" name="employee_id" value="<?php echo esc_attr( (int) $e['id'] ); ?>">
					<button type="submit" style="padding:10px 16px;background:#fff;border:1px solid #d97706;color:#92400e;border-radius:8px;font-weight:600;cursor:pointer;">Reset Perangkat Absensi</button>
				</form>
				<?php if ( ! empty( $e['is_active'] ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-confirm="Nonaktifkan karyawan ini?" style="margin:0;">
						<input type="hidden" name="action" value="sb_fe_employee_deactivate">
						<?php wp_nonce_field( 'sb_fe_employee_deactivate_action' ); ?>
						<input type="hidden" name="employee_id" value="<?php echo esc_attr( (int) $e['id'] ); ?>">
						<button type="submit" style="padding:10px 16px;background:#fff;border:1px solid #dc2626;color:#dc2626;border-radius:8px;font-weight:600;cursor:pointer;">Nonaktifkan Karyawan</button>
					</form>
				<?php endif; ?>
			</div>
		<?php endif; ?>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * @param array $employee
	 */
	private static function render_employee_documents( array $employee, bool $can_manage ): string {
		$docs = ( new EmployeeDocumentRepository() )->listByEmployee( (int) $employee['id'] );
		ob_start();
		?>
		<?php if ( $can_manage ) : ?>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;margin-bottom:18px;max-width:640px;">
				<input type="hidden" name="action" value="sb_fe_employee_document_upload">
				<?php wp_nonce_field( 'sb_fe_employee_document_upload_action' ); ?>
				<input type="hidden" name="employee_id" value="<?php echo esc_attr( (int) $employee['id'] ); ?>">
				<h3 style="margin:0 0 12px;font-size:16px;">Unggah Dokumen</h3>
				<div style="display:grid;gap:10px;">
					<label style="font-size:13px;">Jenis Dokumen<br>
						<select name="doc_type" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
							<option value="ktp">KTP</option><option value="kk">KK</option><option value="npwp">NPWP</option><option value="ijazah">Ijazah</option><option value="kontrak">Kontrak</option><option value="lainnya">Lainnya</option>
						</select></label>
					<label style="font-size:13px;">Label<br><input type="text" name="label" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Berkas (PDF/JPG/PNG, maks 5 MB)<br><input type="file" name="document_file" required accept=".pdf,.jpg,.jpeg,.png" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				</div>
				<p style="margin:14px 0 0;"><button type="submit" style="padding:10px 18px;background:#0050f0;color:#fff;border:none;border-radius:8px;font-weight:600;cursor:pointer;">Unggah</button></p>
			</form>
		<?php endif; ?>
		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:6px 16px;">
			<?php if ( ! $docs ) : ?>
				<p style="font-size:14px;color:#64748b;">Belum ada dokumen untuk karyawan ini.</p>
			<?php else : ?>
				<?php foreach ( $docs as $doc ) : ?>
					<?php $dl = admin_url( 'admin-post.php?action=sb_fe_employee_document_download&document_id=' . (int) $doc['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_fe_employee_document_download' ) ); ?>
					<p style="font-size:14px;border-bottom:1px dashed #e2e8f0;padding:10px 0;margin:0;display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
						<strong><?php echo esc_html( (string) $doc['label'] ); ?></strong>
						<span style="color:#64748b;"><?php echo esc_html( (string) $doc['doc_type'] ); ?> · <?php echo esc_html( number_format( (int) $doc['file_size'] / 1024, 0, ',', '.' ) ); ?> KB · <?php echo esc_html( (string) $doc['created_at'] ); ?></span>
						<a href="<?php echo esc_url( $dl ); ?>" style="color:#2563eb;">Unduh</a>
						<?php if ( $can_manage ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-confirm="Hapus dokumen ini?" style="display:inline;margin:0;">
								<input type="hidden" name="action" value="sb_fe_employee_document_delete">
								<?php wp_nonce_field( 'sb_fe_employee_document_delete_action' ); ?>
								<input type="hidden" name="document_id" value="<?php echo esc_attr( (int) $doc['id'] ); ?>">
								<input type="hidden" name="employee_id" value="<?php echo esc_attr( (int) $employee['id'] ); ?>">
								<button type="submit" style="background:none;border:none;color:#dc2626;cursor:pointer;padding:0;font-size:14px;">Hapus</button>
							</form>
						<?php endif; ?>
					</p>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * @param array $employee
	 */
	private static function render_employee_history( array $employee ): string {
		$rows = ( new EmployeeHistoryRepository() )->listByEmployee( (int) $employee['id'] );
		ob_start();
		?>
		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:6px 16px;">
			<?php if ( ! $rows ) : ?>
				<p style="font-size:14px;color:#64748b;">Belum ada riwayat perubahan.</p>
			<?php else : ?>
				<?php foreach ( $rows as $row ) : ?>
					<p style="font-size:14px;border-bottom:1px dashed #e2e8f0;padding:10px 0;margin:0;">
						<strong><?php echo esc_html( (string) $row['event'] ); ?></strong>
						<span style="color:#64748b;"><?php echo esc_html( (string) $row['created_at'] ); ?></span><br>
						<?php if ( ! empty( $row['old_value'] ) || ! empty( $row['new_value'] ) ) : ?><span><?php echo esc_html( (string) ( $row['old_value'] ?? '' ) ); ?> → <?php echo esc_html( (string) ( $row['new_value'] ?? '' ) ); ?></span><br><?php endif; ?>
						<?php if ( ! empty( $row['note'] ) ) : ?><span style="color:#64748b;"><?php echo esc_html( (string) $row['note'] ); ?></span><?php endif; ?>
					</p>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	// ── Proses (dipakai jalur admin-post & AJAX) ─────────────────────────────

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processLeaveDecide( array $post ): array {
		$leave_id = (int) ( $post['leave_id'] ?? 0 );
		$decision = sanitize_text_field( wp_unslash( $post['decision'] ?? '' ) );
		( new AttendanceService() )->decideLeave( $leave_id, $decision, get_current_user_id() );
		AuditLogger::log( 'leave_decide', 'leave', (string) $leave_id, [ 'status' => 'diajukan' ], [ 'status' => $decision ] );
		return [ 'message' => 'Keputusan izin/cuti berhasil disimpan.' ];
	}

	/**
	 * employee_id untuk pengajuan izin/cuti front-end (0.17.6, temuan
	 * audit F3): pemegang MANAGE_EMPLOYEES atau APPROVE_LEAVE boleh
	 * mengajukan atas nama karyawan lain; non-manajer hanya untuk
	 * karyawan yang tertaut ke akun login. POST kosong (0) berarti
	 * diri sendiri. Pelanggaran ditolak dengan pesan Indonesia.
	 */
	private static function resolve_leave_employee_id( int $posted_id ): int {
		if ( current_user_can( Capabilities::MANAGE_EMPLOYEES ) || current_user_can( Capabilities::APPROVE_LEAVE ) ) {
			return $posted_id;
		}
		$linked = ( new EmployeeRepository() )->findByUserId( get_current_user_id() );
		if ( ! $linked ) {
			throw new \InvalidArgumentException( 'Akun Anda belum ditautkan ke data karyawan. Minta admin menautkannya di halaman Karyawan.' );
		}
		if ( $posted_id !== 0 && $posted_id !== (int) $linked['id'] ) {
			throw new \InvalidArgumentException( 'Anda hanya boleh mengajukan izin/cuti untuk diri sendiri.' );
		}
		return (int) $linked['id'];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processLeaveSubmit( array $post ): array {
		( new AttendanceService() )->recordLeave(
			self::resolve_leave_employee_id( (int) ( $post['employee_id'] ?? 0 ) ),
			sanitize_text_field( wp_unslash( $post['type'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $post['start_date'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $post['end_date'] ?? '' ) ),
			sanitize_textarea_field( wp_unslash( $post['reason'] ?? '' ) ) ?: null,
			null,
			get_current_user_id(),
			sanitize_text_field( wp_unslash( $post['idempotency_key'] ?? '' ) ) ?: null
		);
		return [ 'message' => 'Pengajuan izin/cuti berhasil dikirim.' ];
	}

	/**
	 * Data karyawan dari kiriman form (pola HrAdmin::handle_save_employee).
	 *
	 * @param array<string,mixed> $post
	 * @return array<string,mixed>
	 */
	public static function employee_data_from_post( array $post ): array {
		$data = [
			'name'        => sanitize_text_field( wp_unslash( $post['name'] ?? '' ) ),
			'position'    => sanitize_text_field( wp_unslash( $post['position'] ?? '' ) ),
			'birth_place' => sanitize_text_field( wp_unslash( $post['birth_place'] ?? '' ) ),
			'birth_date'  => sanitize_text_field( wp_unslash( $post['birth_date'] ?? '' ) ) ?: null,
			'gender'      => sanitize_text_field( wp_unslash( $post['gender'] ?? '' ) ) ?: null,
			'religion'    => sanitize_text_field( wp_unslash( $post['religion'] ?? '' ) ),
			'address'     => sanitize_textarea_field( wp_unslash( $post['address'] ?? '' ) ),
			'nik'         => sanitize_text_field( wp_unslash( $post['nik'] ?? '' ) ) ?: null,
			'phone'       => sanitize_text_field( wp_unslash( $post['phone'] ?? '' ) ),
			'user_id'     => (int) ( $post['user_id'] ?? 0 ) ?: null,
		];
		return $data;
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processEmployeeSave( array $post ): array {
		$employee_id = (int) ( $post['employee_id'] ?? 0 );
		$data        = self::employee_data_from_post( $post );
		$repo        = new EmployeeRepository();
		$new_account = null;
		$account_input = null;
		// 0.18.13 samakan backend: buat akun login sekalian hanya
		// karyawan baru + Owner/administrator (can_provision).
		if ( $employee_id === 0 && ! empty( $post['create_account'] ) ) {
			$actor       = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
			$actor_roles = $actor ? (array) ( $actor->roles ?? [] ) : [];
			if ( ! EmployeeAccountProvisioning::can_provision( $actor_roles ) ) {
				throw new \InvalidArgumentException( 'Hanya Owner yang boleh membuatkan akun login dan memberi peran dari form karyawan.' );
			}
			if ( (int) ( $data['user_id'] ?? 0 ) > 0 ) {
				throw new \InvalidArgumentException( 'Pilih salah satu: tautkan akun yang sudah ada, atau buat akun login baru — bukan keduanya.' );
			}
			if ( trim( (string) $data['name'] ) === '' ) {
				throw new \InvalidArgumentException( 'Nama karyawan wajib diisi.' );
			}
			if ( ! empty( $data['nik'] ) && $repo->findByNik( (string) $data['nik'] ) ) {
				throw new \InvalidArgumentException( 'NIK sudah terdaftar untuk karyawan lain.' );
			}
			$account_input = [
				'account_username' => sanitize_text_field( wp_unslash( $post['account_username'] ?? '' ) ),
				'account_email'    => sanitize_email( wp_unslash( $post['account_email'] ?? '' ) ),
				'account_password' => (string) wp_unslash( $post['account_password'] ?? '' ),
				'account_roles'    => isset( $post['account_roles'] ) && is_array( $post['account_roles'] ) ? array_map( 'sanitize_text_field', wp_unslash( $post['account_roles'] ) ) : [],
			];
			$account_error = EmployeeAccountProvisioning::validate_new_account(
				$account_input['account_username'],
				$account_input['account_email'],
				$account_input['account_roles'],
				EmployeeAccountProvisioning::allowed_roles_for( $actor_roles, Roles::assignable_role_keys() ),
				function_exists( 'username_exists' ) && (bool) username_exists( EmployeeAccountProvisioning::normalize_username( $account_input['account_username'] ) ),
				function_exists( 'email_exists' ) && (bool) email_exists( $account_input['account_email'] ),
				$account_input['account_password']
			);
			if ( $account_error !== null ) {
				throw new \InvalidArgumentException( $account_error );
			}
			$created_account = EmployeeAccountProvisioning::create_account( $account_input['account_username'], $account_input['account_email'], (string) $data['name'], $account_input['account_roles'], $account_input['account_password'] );
			if ( is_string( $created_account ) ) {
				throw new \InvalidArgumentException( $created_account );
			}
			$new_account    = $created_account;
			$data['user_id'] = $new_account['user_id'];
		}
		try {
		if ( $employee_id > 0 ) {
			$repo->update( $employee_id, $data );
			$message = 'Data karyawan berhasil diubah.';
			$id      = $employee_id;
		} else {
			$code = sanitize_text_field( wp_unslash( $post['employee_code'] ?? '' ) );
			if ( $code !== '' ) {
				$data['employee_code'] = $code;
			}
			$id      = $repo->create( $data );
			$message = 'Karyawan baru berhasil ditambahkan.';
			if ( $new_account !== null ) {
				$created = $repo->find( $id );
				AuditLogger::log( 'create_employee_account', 'employee', (string) ( $created['employee_code'] ?? $id ), null, [ 'username' => EmployeeAccountProvisioning::normalize_username( $account_input['account_username'] ), 'roles' => array_values( $account_input['account_roles'] ) ] );
				$message .= ' Akun login ' . EmployeeAccountProvisioning::normalize_username( $account_input['account_username'] ) . ' dibuat, kata sandi awal: ' . $new_account['password'] . ' — catat sekarang, hanya tampil sekali.';
			}
		}
		} catch ( \Throwable $e ) {
			if ( $new_account !== null ) {
				EmployeeAccountProvisioning::delete_account( (int) $new_account['user_id'] );
			}
			throw $e;
		}
		return [
			'message'     => $message,
			'frag_params' => [ 'view' => 'employee', 'employee_id' => $id, 'tab' => 'data' ],
		];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processEmployeeDeactivate( array $post ): array {
		$employee_id = (int) ( $post['employee_id'] ?? 0 );
		( new EmployeeRepository() )->deactivate( $employee_id );
		return [
			'message'     => 'Karyawan dinonaktifkan.',
			'frag_params' => [ 'view' => 'employee', 'employee_id' => $employee_id, 'tab' => 'data' ],
		];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processEmployeeResetDevice( array $post ): array {
		$employee_id = (int) ( $post['employee_id'] ?? 0 );
		if ( $employee_id <= 0 || ! ( new EmployeeRepository() )->find( $employee_id ) ) {
			throw new \InvalidArgumentException( 'Karyawan tidak ditemukan.' );
		}
		( new ScanService() )->resetDevice( $employee_id );
		return [ 'message' => 'Perangkat absensi karyawan berhasil direset.' ];
	}

	/**
	 * Unggah dokumen karyawan — validasi sama dengan HrAdmin
	 * (tipe pdf/jpg/png, maks 5 MB, folder terlindungi sb-employee-docs).
	 *
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processDocumentUpload( array $post ): array {
		$employee_id = (int) ( $post['employee_id'] ?? 0 );
		$employee    = ( new EmployeeRepository() )->find( $employee_id );
		if ( ! $employee ) {
			throw new \InvalidArgumentException( 'Karyawan tidak ditemukan.' );
		}
		$doc_type = sanitize_text_field( wp_unslash( $post['doc_type'] ?? '' ) );
		$label    = sanitize_text_field( wp_unslash( $post['label'] ?? '' ) );
		if ( $label === '' ) {
			$label = $doc_type;
		}
		$moved = self::handle_document_upload_file();
		( new EmployeeDocumentRepository() )->create( $employee_id, [
			'doc_type'    => $doc_type,
			'label'       => $label,
			'file_path'   => $moved['file_path'],
			'file_size'   => $moved['file_size'],
			'mime_type'   => $moved['mime_type'],
			'uploaded_by' => get_current_user_id(),
		] );
		AuditLogger::log( 'upload_employee_document', 'employee_document', (string) $employee['employee_code'], null, [ 'doc_type' => $doc_type, 'label' => $label ] );
		return [
			'message'     => 'Dokumen berhasil diunggah.',
			'frag_params' => [ 'view' => 'employee', 'employee_id' => $employee_id, 'tab' => 'dokumen' ],
		];
	}

	/**
	 * @return array{file_path:string, file_size:int, mime_type:string}
	 */
	private static function handle_document_upload_file(): array {
		if ( empty( $_FILES['document_file'] ) || ! is_array( $_FILES['document_file'] ) ) {
			throw new \InvalidArgumentException( 'Pilih berkas dokumen yang akan diunggah.' );
		}
		$file = $_FILES['document_file'];
		if ( (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) === UPLOAD_ERR_NO_FILE ) {
			throw new \InvalidArgumentException( 'Pilih berkas dokumen yang akan diunggah.' );
		}
		if ( (int) $file['error'] !== UPLOAD_ERR_OK ) {
			throw new \RuntimeException( 'Gagal mengunggah dokumen.' );
		}
		if ( (int) $file['size'] > EmployeeDocumentRepository::MAX_SIZE ) {
			throw new \InvalidArgumentException( 'Dokumen maksimal 5 MB.' );
		}
		$ext = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, [ 'jpg', 'jpeg', 'png', 'pdf' ], true ) ) {
			throw new \InvalidArgumentException( 'Dokumen harus berupa file pdf, jpg, jpeg, atau png.' );
		}
		// SEDANG Tema 2 (0.17.30): nama berkas acak, bukan nama asli.
		$file['name'] = ProtectedUpload::random_file_name( $ext );
		add_filter( 'upload_dir', [ HrAdmin::class, 'employee_document_upload_dir' ] );
		$moved = wp_handle_upload( $file, [
			'test_form' => false,
			'mimes'     => [ 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf' ],
		] );
		remove_filter( 'upload_dir', [ HrAdmin::class, 'employee_document_upload_dir' ] );
		if ( ! empty( $moved['error'] ) ) {
			throw new \RuntimeException( (string) $moved['error'] );
		}
		self::ensure_docs_protection();
		$uploads = wp_upload_dir();
		$base    = rtrim( (string) $uploads['basedir'], '/' ) . '/';
		return [
			'file_path' => ltrim( str_replace( $base, '', (string) $moved['file'] ), '/' ),
			'file_size' => (int) $file['size'],
			'mime_type' => (string) ( $moved['type'] ?? '' ),
		];
	}

	/** Perlindungan folder dokumen (index/.htaccess/web.config). */
	private static function ensure_docs_protection(): void {
		$uploads = wp_upload_dir();
		ProtectedUpload::protect_directory( rtrim( (string) $uploads['basedir'], '/' ) . '/sb-employee-docs' );
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processDocumentDelete( array $post ): array {
		$document_id = (int) ( $post['document_id'] ?? 0 );
		$employee_id = (int) ( $post['employee_id'] ?? 0 );
		$deleted     = ( new EmployeeDocumentRepository() )->delete( $document_id );
		if ( ! $deleted ) {
			throw new \InvalidArgumentException( 'Dokumen tidak ditemukan.' );
		}
		$uploads = wp_upload_dir();
		$path    = rtrim( (string) $uploads['basedir'], '/' ) . '/' . ltrim( (string) $deleted['file_path'], '/' );
		$real    = realpath( $path );
		$base    = realpath( rtrim( (string) $uploads['basedir'], '/' ) );
		if ( $real !== false && $base !== false && strpos( $real, $base ) === 0 && is_file( $real ) ) {
			unlink( $real );
		}
		$employee = ( new EmployeeRepository() )->find( $employee_id );
		AuditLogger::log( 'delete_employee_document', 'employee_document', $employee ? (string) $employee['employee_code'] : null, [ 'label' => (string) $deleted['label'] ], null );
		return [
			'message'     => 'Dokumen berhasil dihapus.',
			'frag_params' => [ 'view' => 'employee', 'employee_id' => $employee_id, 'tab' => 'dokumen' ],
		];
	}

	// ── Handler admin-post (front-end, fallback tanpa JavaScript) ────────────

	public static function handleLeaveDecide(): void {
		if ( ! current_user_can( 'sb_approve_leave' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_leave_decide_action', 'sb_leave_decide_nonce' );
		try {
			self::processLeaveDecide( $_POST );
			wp_safe_redirect( self::page_url() . '?leave_decided=1' );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			wp_safe_redirect( self::page_url() . '?leave_error=' . urlencode( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleLeaveSubmit(): void {
		if ( ! current_user_can( Capabilities::RECORD_ATTENDANCE ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_fe_leave_submit_action' );
		try {
			self::processLeaveSubmit( $_POST );
			wp_safe_redirect( self::page_url() . '?leave_decided=1' );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			wp_safe_redirect( self::page_url() . '?leave_error=' . urlencode( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleEmployeeSave(): void {
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_fe_employee_save_action' );
		try {
			$result = self::processEmployeeSave( $_POST );
			// 0.18.13: sandi awal tampil sekali juga jalur non-AJAX
			// lewat transient 5 menit (bukan URL/log).
			if ( function_exists( 'set_transient' ) && ! empty( $result['message'] ) ) {
				set_transient( 'sb_emp_flash_' . get_current_user_id() . '_' . (int) $result['frag_params']['employee_id'], (string) $result['message'], 300 );
			}
			wp_safe_redirect( self::detail_url( (int) $result['frag_params']['employee_id'] ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleEmployeeDeactivate(): void {
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_fe_employee_deactivate_action' );
		try {
			self::processEmployeeDeactivate( $_POST );
			wp_safe_redirect( self::page_url() );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleEmployeeResetDevice(): void {
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_fe_employee_reset_device_action' );
		$employee_id = (int) ( $_POST['employee_id'] ?? 0 );
		try {
			self::processEmployeeResetDevice( $_POST );
			wp_safe_redirect( self::detail_url( $employee_id ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleDocumentUpload(): void {
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_fe_employee_document_upload_action' );
		$employee_id = (int) ( $_POST['employee_id'] ?? 0 );
		try {
			self::processDocumentUpload( $_POST );
			wp_safe_redirect( self::detail_url( $employee_id, 'dokumen' ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleDocumentDelete(): void {
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_fe_employee_document_delete_action' );
		$employee_id = (int) ( $_POST['employee_id'] ?? 0 );
		try {
			self::processDocumentDelete( $_POST );
			wp_safe_redirect( self::detail_url( $employee_id, 'dokumen' ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleDocumentDownload(): void {
		if ( ! current_user_can( Capabilities::VIEW_EMPLOYEES ) ) wp_die( 'Akses ditolak.' );
		$document_id = (int) ( $_GET['document_id'] ?? 0 );
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'sb_fe_employee_document_download' ) ) {
			wp_die( 'Sesi tidak valid.' );
		}
		$doc = ( new EmployeeDocumentRepository() )->find( $document_id );
		if ( ! $doc ) {
			wp_die( 'Dokumen tidak ditemukan.' );
		}
		$uploads  = wp_upload_dir();
		$relative = ltrim( (string) $doc['file_path'], '/' );
		$real     = str_starts_with( $relative, 'sb-employee-docs/' )
			? ProtectedUpload::resolve_inside( (string) $uploads['basedir'], $relative )
			: null;
		if ( $real === null ) {
			wp_die( 'Berkas dokumen tidak ditemukan.' );
		}
		nocache_headers();
		header( 'Content-Type: ' . (string) $doc['mime_type'] );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( basename( (string) $doc['file_path'] ) ) . '"' );
		header( 'Content-Length: ' . (string) filesize( $real ) );
		readfile( $real );
		exit;
	}

	// ── Handler AJAX (tanpa reload, Fase 3) ──────────────────────────────────

	public static function ajaxLeaveDecide(): void {
		SyncEngine::handle_ajax_nonce_field( Capabilities::APPROVE_LEAVE, 'sb_leave_decide_action', 'sb_leave_decide_nonce', static fn (): array => self::processLeaveDecide( $_POST ), 'hr' );
	}

	public static function ajaxLeaveSubmit(): void {
		SyncEngine::handle_ajax( Capabilities::RECORD_ATTENDANCE, 'sb_fe_leave_submit_action', static fn (): array => self::processLeaveSubmit( $_POST ), 'hr' );
	}

	public static function ajaxEmployeeSave(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_EMPLOYEES, 'sb_fe_employee_save_action', static fn (): array => self::processEmployeeSave( $_POST ), 'hr' );
	}

	public static function ajaxEmployeeDeactivate(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_EMPLOYEES, 'sb_fe_employee_deactivate_action', static fn (): array => self::processEmployeeDeactivate( $_POST ), 'hr' );
	}

	public static function ajaxEmployeeResetDevice(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_EMPLOYEES, 'sb_fe_employee_reset_device_action', static fn (): array => self::processEmployeeResetDevice( $_POST ), 'hr' );
	}

	public static function ajaxDocumentUpload(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_EMPLOYEES, 'sb_fe_employee_document_upload_action', static fn (): array => self::processDocumentUpload( $_POST ), 'hr' );
	}

	public static function ajaxDocumentDelete(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_EMPLOYEES, 'sb_fe_employee_document_delete_action', static fn (): array => self::processDocumentDelete( $_POST ), 'hr' );
	}
}
