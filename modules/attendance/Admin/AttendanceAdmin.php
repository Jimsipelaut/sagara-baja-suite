<?php
namespace SagaraBaja\Modules\Attendance\Admin;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Helpers\ProtectedUpload;
use SagaraBaja\Core\Helpers\StatusLabel;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Attendance\Services\BarcodeService;
use SagaraBaja\Modules\Attendance\Services\EmployeeQrService;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Halaman admin WordPress untuk absensi: daftar absensi harian
 * (check-in/check-out), pengajuan izin/cuti + persetujuan, dan
 * rekap bulanan.
 *
 * Pemetaan capability (mengikuti Roles.php yang sudah ada):
 * halaman + scan + izin/cuti memakai sb_record_attendance; tombol
 * Setujui/Tolak izin memakai sb_approve_leave (hanya Owner/Admin).
 * Check-in/out MANUAL (0.17.14, T2 audit logika) hanya pemegang
 * sb_manage_employees (manajer/HR): jam bebas (checkin_at) di tangan
 * pemegang sb_record_attendance biasa adalah jalur absensi backdate
 * yang melewati barcode/device binding — karyawan biasa absen
 * lewat scan. Identitas pencatatan (scan, izin/cuti) selalu dari
 * akun yang login, kecuali pemegang sb_manage_employees (boleh atas
 * nama karyawan lain) dan — khusus pengajuan izin/cuti — pemegang
 * sb_approve_leave; ekspor CSV absensi memakai sb_view_employees
 * (hanya Owner/Admin).
 *
 * Rekap/daftar absensi + izin: karyawan biasa hanya melihat
 * baris miliknya sendiri; yang boleh melihat semua adalah
 * pemegang VIEW_EMPLOYEES / MANAGE_EMPLOYEES / APPROVE_LEAVE
 * (Owner/Admin). Kasir tetap bisa memindai QR karyawan, tetapi
 * itu tidak memberinya rekap semua orang. Ini membalik
 * keputusan lama F4 (rekap terlihat semua peran) sesuai
 * instruksi audit 25 Des 2026.
 *
 * SEDANG Tema 1 (0.17.29): barcode toko hanya Owner
 * (sb_manage_settings) — tab Barcode tidak tampil dan handler
 * simpan/hapus menolak Admin, supaya nilai barcode tidak
 * dibagikan ke semua staf. Absensi
 * manual bertanggal lampau (backdate) wajib alasan + tercatat
 * audit; manajer tidak mencatat manual/koreksi untuk dirinya
 * sendiri; koreksi jam absensi lewat handler khusus beralasan.
 */
class AttendanceAdmin {
	public static function register(): void {
		add_action( 'admin_menu', [ self::class, 'add_menus' ], 20 );
		add_action( 'admin_post_sb_attendance_checkin', [ self::class, 'handle_checkin' ] );
		add_action( 'admin_post_sb_attendance_checkout', [ self::class, 'handle_checkout' ] );
		add_action( 'admin_post_sb_leave_save', [ self::class, 'handle_leave_save' ] );
		add_action( 'admin_post_sb_leave_decide', [ self::class, 'handle_leave_decide' ] );
		add_action( 'admin_post_sb_scan_attendance', [ self::class, 'handle_scan' ] );
		add_action( 'admin_post_sb_admin_qr_scan', [ self::class, 'handle_admin_qr_scan' ] );
		add_action( 'admin_post_sb_employee_qr_regenerate', [ self::class, 'handle_employee_qr_regenerate' ] );
		add_action( 'admin_post_sb_barcode_save', [ self::class, 'handle_barcode_save' ] );
		add_action( 'admin_post_sb_barcode_delete', [ self::class, 'handle_barcode_delete' ] );
		add_action( 'admin_post_sb_attendance_export', [ self::class, 'handle_export' ] );
		add_action( 'admin_post_sb_attendance_correct', [ self::class, 'handle_correct' ] );
		add_action( 'admin_post_sb_leave_attachment_download', [ self::class, 'handle_leave_attachment_download' ] );
	}

	public static function add_menus(): void {
		add_submenu_page(
			'sagara-baja',
			__( 'Absensi', 'sagara-baja-suite' ),
			__( 'Absensi', 'sagara-baja-suite' ),
			Capabilities::RECORD_ATTENDANCE,
			'sb-attendance',
			[ self::class, 'render_attendance_page' ]
		);
		add_submenu_page(
			'sagara-baja',
			__( 'Scan Absensi', 'sagara-baja-suite' ),
			__( 'Scan Absensi', 'sagara-baja-suite' ),
			Capabilities::RECORD_ATTENDANCE,
			'sb-scan-absensi',
			[ self::class, 'render_scan_page' ]
		);
	}

	public static function handle_checkin(): void {
		// 0.17.14 (T2): absensi manual hanya manajer/HR
		// (sb_manage_employees) — lihat docblock kelas.
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_attendance_checkin_action', 'sb_attendance_checkin_nonce' );

		$employee_id = self::resolve_self_employee_id( isset( $_POST['employee_id'] ) ? (int) $_POST['employee_id'] : 0, current_user_can( Capabilities::MANAGE_EMPLOYEES ), __( 'Anda hanya boleh mencatat absensi untuk diri sendiri.', 'sagara-baja-suite' ), self::posted_redirect_context() );
		$when        = self::posted_datetime( 'checkin_at' );
		$reason      = self::posted_manual_reason();
		self::assert_manual_allowed( $employee_id, $when, $reason );
		$service     = new AttendanceService();

		try {
			$row = $service->checkIn( $employee_id, $when, 'manual' );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), self::posted_redirect_context() );
		}

		$employee = ( new EmployeeRepository() )->find( $employee_id );
		AuditLogger::log( 'attendance_checkin', 'attendance', (string) ( $employee['employee_code'] ?? $employee_id ), null, [ 'work_date' => $row['work_date'], 'check_in' => $row['check_in'], 'method' => 'manual', 'reason' => $reason, 'backdated' => self::is_backdated( $when ), 'recorded_by' => get_current_user_id() ] );

		self::redirect_with_notice( 'checkedin', self::posted_redirect_context() );
	}

	public static function handle_checkout(): void {
		// 0.17.14 (T2): absensi manual hanya manajer/HR
		// (sb_manage_employees) — lihat docblock kelas.
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_attendance_checkout_action', 'sb_attendance_checkout_nonce' );

		$employee_id = self::resolve_self_employee_id( isset( $_POST['employee_id'] ) ? (int) $_POST['employee_id'] : 0, current_user_can( Capabilities::MANAGE_EMPLOYEES ), __( 'Anda hanya boleh mencatat absensi untuk diri sendiri.', 'sagara-baja-suite' ), self::posted_redirect_context() );
		$when        = self::posted_datetime( 'checkout_at' );
		$reason      = self::posted_manual_reason();
		self::assert_manual_allowed( $employee_id, $when, $reason );
		$service     = new AttendanceService();

		try {
			$row = $service->checkOut( $employee_id, $when );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), self::posted_redirect_context() );
		}

		$employee = ( new EmployeeRepository() )->find( $employee_id );
		AuditLogger::log( 'attendance_checkout', 'attendance', (string) ( $employee['employee_code'] ?? $employee_id ), null, [ 'work_date' => $row['work_date'], 'check_out' => $row['check_out'], 'reason' => $reason, 'backdated' => self::is_backdated( $when ), 'recorded_by' => get_current_user_id() ] );

		self::redirect_with_notice( 'checkedout', self::posted_redirect_context() );
	}

	private static function posted_manual_reason(): string {
		return isset( $_POST['manual_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['manual_reason'] ) ) : '';
	}

	private static function is_backdated( ?string $when ): bool {
		if ( $when === null ) {
			return false;
		}
		return substr( $when, 0, 10 ) < substr( (string) SbTime::now(), 0, 10 );
	}

	/**
	 * Penjaga absensi manual (SEDANG Tema 1, 0.17.29): tanggal
	 * lampau wajib alasan, jam masa depan ditolak, dan manajer
	 * tidak mencatat manual untuk dirinya sendiri (Owner =
	 * pemegang sb_manage_settings dikecualikan).
	 */
	private static function assert_manual_allowed( int $employee_id, ?string $when, string $reason ): void {
		if ( $when !== null && $when > (string) SbTime::now() ) {
			self::redirect_with_error( __( 'Jam absensi manual tidak boleh di masa depan.', 'sagara-baja-suite' ), self::posted_redirect_context() );
		}
		if ( self::is_backdated( $when ) && trim( $reason ) === '' ) {
			self::redirect_with_error( __( 'Absensi manual bertanggal lampau wajib disertai alasan.', 'sagara-baja-suite' ), self::posted_redirect_context() );
		}
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			$linked = ( new EmployeeRepository() )->findByUserId( get_current_user_id() );
			if ( $linked && (int) $linked['id'] === $employee_id ) {
				self::redirect_with_error( __( 'Anda tidak boleh mencatat absensi manual untuk diri sendiri — minta Owner/manajer lain.', 'sagara-baja-suite' ), self::posted_redirect_context() );
			}
		}
	}

	/**
	 * Koreksi jam absensi manajer (SEDANG Tema 1, 0.17.29):
	 * alasan wajib, nilai lama/baru + alasan masuk audit log.
	 */
	public static function handle_correct(): void {
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_attendance_correct_action', 'sb_attendance_correct_nonce' );

		$employee_id = isset( $_POST['employee_id'] ) ? (int) $_POST['employee_id'] : 0;
		$work_date   = isset( $_POST['work_date'] ) ? sanitize_text_field( wp_unslash( $_POST['work_date'] ) ) : '';
		$check_in    = self::posted_datetime( 'correct_checkin_at' );
		$check_out   = self::posted_datetime( 'correct_checkout_at' );
		$reason      = isset( $_POST['correct_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['correct_reason'] ) ) : '';
		$service     = new AttendanceService();

		try {
			if ( $check_in === null ) {
				throw new \InvalidArgumentException( 'Jam masuk koreksi wajib diisi.' );
			}
			$result = $service->correctAttendance( $employee_id, $work_date, $check_in, $check_out, $reason, get_current_user_id() );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), self::posted_redirect_context() );
		}

		$employee = ( new EmployeeRepository() )->find( $employee_id );
		AuditLogger::log(
			'attendance_correct',
			'attendance',
			(string) ( $employee['employee_code'] ?? $employee_id ),
			$result['old'],
			[ 'work_date' => $work_date, 'check_in' => $result['row']['check_in'], 'check_out' => $result['row']['check_out'], 'status' => $result['row']['status'], 'reason' => $reason, 'corrected_by' => get_current_user_id() ]
		);

		self::redirect_with_notice( 'corrected', self::posted_redirect_context() );
	}

	/**
	 * Boleh melihat alasan + lampiran izin karyawan ini?
	 * (SEDANG Tema 2, 0.17.30) Manajer/HR/Owner/Admin
	 * (sb_approve_leave / sb_manage_employees /
	 * sb_view_employees — ketiganya Owner/Admin) atau karyawan
	 * pemilik pengajuan sendiri. Pemegang sb_record_attendance
	 * lain (termasuk Driver/Kenek) hanya melihat jenis/tanggal/
	 * status, bukan alasan sakit dan bukan lampirannya.
	 */
	public static function can_view_leave_details( int $employee_id ): bool {
		if ( current_user_can( Capabilities::APPROVE_LEAVE )
			|| current_user_can( Capabilities::MANAGE_EMPLOYEES )
			|| current_user_can( Capabilities::VIEW_EMPLOYEES ) ) {
			return true;
		}
		$linked = ( new EmployeeRepository() )->findByUserId( get_current_user_id() );
		return $linked !== null && (int) $linked['id'] === $employee_id;
	}

	/**
	 * Boleh melihat rekap/daftar absensi + izin SEMUA karyawan?
	 * Hanya pihak berhak (Owner/Admin); kasir pemindai QR dan
	 * karyawan biasa tidak termasuk.
	 */
	public static function can_view_all_attendance(): bool {
		return current_user_can( Capabilities::VIEW_EMPLOYEES )
			|| current_user_can( Capabilities::MANAGE_EMPLOYEES )
			|| current_user_can( Capabilities::APPROVE_LEAVE );
	}

	/**
	 * employee_id yang boleh dilihat pengguna saat ini:
	 * null = semua (pihak berhak), 0 = tidak tertaut (tidak
	 * melihat siapa pun), >0 = hanya dirinya sendiri.
	 */
	public static function visible_employee_id(): ?int {
		if ( self::can_view_all_attendance() ) {
			return null;
		}
		$linked = ( new EmployeeRepository() )->findByUserId( get_current_user_id() );
		return $linked ? (int) $linked['id'] : 0;
	}

	/**
	 * Saring baris (absensi/izin/rekap) ke karyawan yang boleh
	 * dilihat pengguna saat ini.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	public static function filter_rows_own( array $rows, string $key = 'employee_id' ): array {
		$visible = self::visible_employee_id();
		if ( $visible === null ) {
			return $rows;
		}
		return array_values( array_filter(
			$rows,
			static fn( array $row ): bool => (int) ( $row[ $key ] ?? 0 ) === $visible
		) );
	}

	/**
	 * Saring daftar karyawan (dropdown/tabel) ke yang boleh
	 * dilihat pengguna saat ini.
	 *
	 * @param array<int,array<string,mixed>> $employees
	 * @return array<int,array<string,mixed>>
	 */
	public static function filter_employees_own( array $employees ): array {
		return self::filter_rows_own( $employees, 'id' );
	}

	private static function leave_attachment_url( int $attendance_id ): string {
		return wp_nonce_url(
			add_query_arg( [ 'action' => 'sb_leave_attachment_download', 'attendance_id' => $attendance_id ], admin_url( 'admin-post.php' ) ),
			'sb_leave_attachment_download_action',
			'sb_leave_attachment_download_nonce'
		);
	}

	/**
	 * Unduh lampiran izin lewat handler ber-capability + nonce
	 * (SEDANG Tema 2, 0.17.30) — menggantikan URL publik
	 * uploads/sb-leaves/. Berkas lama pun hanya keluar lewat
	 * jalur ini dari aplikasi.
	 */
	public static function handle_leave_attachment_download(): void {
		check_admin_referer( 'sb_leave_attachment_download_action', 'sb_leave_attachment_download_nonce' );

		$attendance_id = isset( $_GET['attendance_id'] ) ? (int) $_GET['attendance_id'] : 0;
		$row           = ( new AttendanceService() )->findAttendance( $attendance_id );
		if ( ! $row || empty( $row['attachment'] ) ) {
			wp_die( esc_html__( 'Lampiran tidak ditemukan.', 'sagara-baja-suite' ) );
		}
		if ( ! self::can_view_leave_details( (int) $row['employee_id'] ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}
		$relative = ltrim( (string) $row['attachment'], '/' );
		if ( ! str_starts_with( $relative, 'sb-leaves/' ) ) {
			wp_die( esc_html__( 'Lampiran tidak ditemukan.', 'sagara-baja-suite' ) );
		}
		$uploads = wp_upload_dir();
		$real    = ProtectedUpload::resolve_inside( (string) $uploads['basedir'], $relative );
		if ( $real === null ) {
			wp_die( esc_html__( 'Berkas lampiran tidak ditemukan.', 'sagara-baja-suite' ) );
		}
		$ext = strtolower( pathinfo( $real, PATHINFO_EXTENSION ) );
		nocache_headers();
		header( 'Content-Type: ' . ProtectedUpload::mime_for_extension( $ext ) );
		header( 'Content-Disposition: attachment; filename="lampiran-izin.' . $ext . '"' );
		header( 'Content-Length: ' . (string) filesize( $real ) );
		readfile( $real );
		exit;
	}

	public static function handle_leave_save(): void {
		if ( ! current_user_can( Capabilities::RECORD_ATTENDANCE ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_leave_save_action', 'sb_leave_save_nonce' );

		$employee_id = self::resolve_self_employee_id( isset( $_POST['employee_id'] ) ? (int) $_POST['employee_id'] : 0, current_user_can( Capabilities::MANAGE_EMPLOYEES ) || current_user_can( Capabilities::APPROVE_LEAVE ), __( 'Anda hanya boleh mengajukan izin/cuti untuk diri sendiri.', 'sagara-baja-suite' ), [ 'view' => 'leaves' ] );
		$type        = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : '';
		$start_date  = isset( $_POST['start_date'] ) ? sanitize_text_field( wp_unslash( $_POST['start_date'] ) ) : '';
		$end_date    = isset( $_POST['end_date'] ) ? sanitize_text_field( wp_unslash( $_POST['end_date'] ) ) : '';
		$reason      = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';
		$service     = new AttendanceService();

		try {
			$attachment = self::handle_leave_attachment();
			$leave_id   = $service->recordLeave( $employee_id, $type, $start_date, $end_date, $reason, $attachment, get_current_user_id(), sanitize_text_field( wp_unslash( $_POST['idempotency_key'] ?? '' ) ) ?: null );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), [ 'view' => 'leaves' ] );
		}

		$employee = ( new EmployeeRepository() )->find( $employee_id );
		AuditLogger::log( 'leave_create', 'leave', (string) $leave_id, null, [ 'employee_code' => (string) ( $employee['employee_code'] ?? $employee_id ), 'type' => $type, 'start_date' => $start_date, 'end_date' => $end_date ] );

		self::redirect_with_notice( 'leavesaved', [ 'view' => 'leaves' ] );
	}

	public static function handle_leave_decide(): void {
		if ( ! current_user_can( Capabilities::APPROVE_LEAVE ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_leave_decide_action', 'sb_leave_decide_nonce' );

		$leave_id = isset( $_POST['leave_id'] ) ? (int) $_POST['leave_id'] : 0;
		$decision = isset( $_POST['decision'] ) ? sanitize_text_field( wp_unslash( $_POST['decision'] ) ) : '';
		$service  = new AttendanceService();

		try {
			$service->decideLeave( $leave_id, $decision, get_current_user_id() );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), [ 'view' => 'leaves' ] );
		}

		AuditLogger::log( 'leave_decide', 'leave', (string) $leave_id, [ 'status' => 'diajukan' ], [ 'status' => $decision ] );

		self::redirect_with_notice( 'leavedecided', [ 'view' => 'leaves' ] );
	}

	public static function handle_scan(): void {
		if ( ! current_user_can( Capabilities::RECORD_ATTENDANCE ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_scan_attendance_action', 'sb_scan_attendance_nonce' );

		// Identitas scan SELALU dari akun yang sedang login, apa pun
		// isi POST dan dari mana pun request datang — employee_id
		// yang dikirim form diabaikan supaya tidak bisa titip absen
		// lewat POST buatan. Hanya pemegang MANAGE_EMPLOYEES yang
		// boleh scan atas nama karyawan lain (cabang wp-admin).
		// redirect_to tetap dipakai hanya sebagai tujuan redirect.
		$frontend_url = self::validated_frontend_redirect();
		$linked       = ( new EmployeeRepository() )->findByUserId( get_current_user_id() );
		if ( current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) {
			$employee_id = isset( $_POST['employee_id'] ) ? (int) $_POST['employee_id'] : 0;
		} else {
			if ( ! $linked ) {
				self::redirect_scan_outcome( 'error', __( 'Akun Anda belum ditautkan ke data karyawan. Minta admin menautkannya di halaman Karyawan.', 'sagara-baja-suite' ), [], 'sb-scan-absensi', $frontend_url );
			}
			$employee_id = (int) $linked['id'];
		}
		// Manajer memindai ATAS NAMA karyawan lain adalah alur sah
		// (seperti kasir memindai banyak QR): perangkat manajer
		// TIDAK diperiksa/dikat ke karyawan itu dan cookie
		// perangkat tidak diterbitkan/diperpanjang untuknya —
		// kalau tidak, karyawan terkunci ke HP/browser manajer dan
		// HP-nya sendiri ditolak. Scan untuk diri sendiri tetap
		// mengikat perangkat seperti biasa.
		$for_other   = current_user_can( Capabilities::MANAGE_EMPLOYEES )
			&& ( ! $linked || $employee_id !== (int) $linked['id'] );
		$bind_device = ! $for_other;

		$barcode_value = isset( $_POST['barcode_value'] ) ? sanitize_text_field( wp_unslash( $_POST['barcode_value'] ) ) : '';

		$token = isset( $_COOKIE[ ScanService::COOKIE_NAME ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ ScanService::COOKIE_NAME ] ) ) : '';
		if ( $token === '' ) {
			$token = ScanService::newDeviceToken();
		}

		$service = new ScanService();
		try {
			$result = $service->scanCheckIn( $employee_id, $barcode_value, $token, null, $bind_device );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			// Scan gagal TIDAK menerbitkan/memperpanjang cookie
			// token perangkat (sebelumnya setcookie jalan sebelum
			// validasi, jadi scan gagal pun mengikat browser).
			self::redirect_scan_outcome( 'error', $e->getMessage(), [ 'employee_id' => $employee_id ], 'sb-scan-absensi', $frontend_url );
		}

		if ( $bind_device ) {
			// RENDAH Batch A (0.17.38): cookie token perangkat aman —
			// HttpOnly (tidak ada JS yang membacanya; hanya handler
			// ini), SameSite=Lax (form scan same-site), Secure bila
			// situs HTTPS. Diterbitkan HANYA sesudah scan berhasil
			// divalidasi + dicatat, dengan token yang sama supaya
			// cookie lama tanpa flag ikut naik kelas dan masa
			// berlakunya diperpanjang selama perangkat aktif dipakai.
			setcookie( ScanService::COOKIE_NAME, $token, [
				'expires'  => time() + ( defined( 'YEAR_IN_SECONDS' ) ? YEAR_IN_SECONDS : 31536000 ),
				'path'     => defined( 'COOKIEPATH' ) ? COOKIEPATH : '/',
				'secure'   => function_exists( 'is_ssl' ) ? is_ssl() : false,
				'httponly' => true,
				'samesite' => 'Lax',
			] );
			$_COOKIE[ ScanService::COOKIE_NAME ] = $token;
		}

		$employee = ( new EmployeeRepository() )->find( $employee_id );
		AuditLogger::log( 'attendance_scan', 'attendance', (string) ( $employee['employee_code'] ?? $employee_id ), null, [ 'action' => $result['action'], 'status' => $result['status'], 'barcode_id' => $result['barcode_id'] ] );

		self::redirect_scan_outcome( 'notice', $result['action'] === 'check_out' ? 'scanout' : 'scanin', [ 'employee_id' => $employee_id, 'scan_status' => $result['status'] ], 'sb-scan-absensi', $frontend_url );
	}

	/**
	 * Alur utama 0.17.53: admin (sb_manage_employees = Owner/Admin)
	 * men-scan QR karyawan. Audit mencatat admin pelaku (AuditLogger
	 * mengambil user login) + karyawan + aksi masuk/pulang.
	 */
	public static function handle_admin_qr_scan(): void {
		// 0.17.62: kasir men-scan QR karyawan; Ramdan/pengelola tetap bisa.
		if ( ! current_user_can( Capabilities::SCAN_EMPLOYEE_QR ) && ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}
		check_admin_referer( 'sb_admin_qr_scan_action', 'sb_admin_qr_scan_nonce' );
		$frontend_url = self::validated_frontend_redirect();
		$qr_code      = isset( $_POST['qr_code'] ) ? sanitize_text_field( wp_unslash( $_POST['qr_code'] ) ) : '';
		try {
			$result = ( new ScanService() )->adminScanQr( $qr_code );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_scan_outcome( 'error', $e->getMessage(), [], 'sb-scan-absensi', $frontend_url );
		}
		$employee = $result['employee'];
		AuditLogger::log( 'attendance_admin_qr_scan', 'attendance', (string) ( $employee['employee_code'] ?? $employee['id'] ), null, [
			'action'       => $result['action'],
			'status'       => $result['status'],
			'employee_id'  => (int) $employee['id'],
			'admin_user_id' => get_current_user_id(),
		] );
		self::redirect_scan_outcome( 'notice', $result['action'] === 'check_out' ? 'adminscanout' : 'adminscanin', [
			'scan_status'   => $result['status'],
			'employee_name' => (string) ( $employee['name'] ?? '' ),
		], 'sb-scan-absensi', $frontend_url );
	}

	/**
	 * Regenerasi QR karyawan (Owner/Admin) — kode lama mati.
	 */
	public static function handle_employee_qr_regenerate(): void {
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}
		check_admin_referer( 'sb_employee_qr_regenerate_action', 'sb_employee_qr_regenerate_nonce' );
		$employee_id = isset( $_POST['employee_id'] ) ? (int) $_POST['employee_id'] : 0;
		$employee    = ( new EmployeeRepository() )->find( $employee_id );
		if ( ! $employee ) {
			wp_die( esc_html__( 'Karyawan tidak ditemukan.', 'sagara-baja-suite' ) );
		}
		( new EmployeeQrService() )->regenerate( $employee_id );
		AuditLogger::log( 'employee_qr_regenerate', 'employee', (string) ( $employee['employee_code'] ?? $employee_id ), null, [ 'admin_user_id' => get_current_user_id() ] );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}

	/**
	 * employee_id untuk pencatatan manual: bila $may_act_for_others
	 * (pemegang MANAGE_EMPLOYEES, atau — khusus izin/cuti — pemegang
	 * APPROVE_LEAVE), ID dari POST dipakai apa adanya; bila tidak,
	 * identitas selalu dari akun yang login. POST kosong (0) berarti
	 * diri sendiri. Pelanggaran dialihkan dengan pesan error.
	 */
	private static function resolve_self_employee_id( int $posted_id, bool $may_act_for_others, string $other_message, array $error_context ): int {
		if ( $may_act_for_others ) {
			return $posted_id;
		}
		$linked = ( new EmployeeRepository() )->findByUserId( get_current_user_id() );
		if ( ! $linked ) {
			self::redirect_with_error( __( 'Akun Anda belum ditautkan ke data karyawan. Minta admin menautkannya di halaman Karyawan.', 'sagara-baja-suite' ), $error_context );
		}
		if ( $posted_id !== 0 && $posted_id !== (int) $linked['id'] ) {
			self::redirect_with_error( $other_message, $error_context );
		}
		return (int) $linked['id'];
	}

	public static function handle_barcode_save(): void {
		// SEDANG Tema 1 (0.17.29): barcode toko hanya Owner.
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_barcode_save_action', 'sb_barcode_save_nonce' );

		$id        = isset( $_POST['barcode_id'] ) ? (int) $_POST['barcode_id'] : 0;
		$name      = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$value     = isset( $_POST['value'] ) ? sanitize_text_field( wp_unslash( $_POST['value'] ) ) : '';
		$service   = new BarcodeService();

		try {
			if ( $id > 0 ) {
				$service->update( $id, [ 'name' => $name, 'value' => $value ] );
				AuditLogger::log( 'barcode_update', 'barcode', (string) $id, null, [ 'name' => $name ] ); // Nilai barcode rahasia: jangan masuk audit log.
			} else {
				$new_id = $service->create( $name, $value );
				AuditLogger::log( 'barcode_create', 'barcode', (string) $new_id, null, [ 'name' => $name ] ); // Nilai barcode rahasia: jangan masuk audit log.
			}
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), [ 'view' => 'barcode' ] );
		}

		self::redirect_with_notice( 'barcodesaved', [ 'view' => 'barcode' ] );
	}

	public static function handle_barcode_delete(): void {
		// SEDANG Tema 1 (0.17.29): barcode toko hanya Owner.
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_barcode_delete_action', 'sb_barcode_delete_nonce' );

		$id      = isset( $_POST['barcode_id'] ) ? (int) $_POST['barcode_id'] : 0;
		$service = new BarcodeService();

		try {
			$service->delete( $id );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), [ 'view' => 'barcode' ] );
		}

		AuditLogger::log( 'barcode_delete', 'barcode', (string) $id );
		self::redirect_with_notice( 'barcodedeleted', [ 'view' => 'barcode' ] );
	}

	public static function handle_export(): void {
		if ( ! current_user_can( Capabilities::VIEW_EMPLOYEES ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_attendance_export_action', 'sb_attendance_export_nonce' );

		$range       = self::report_range( $_POST );
		$employee_id = isset( $_POST['employee_id'] ) ? (int) $_POST['employee_id'] : 0;
		$service     = new AttendanceService();
		$rows        = $service->listReport( [ 'from' => $range['from'], 'to' => $range['to'], 'employee_id' => $employee_id ] );
		$names       = self::employee_names( array_column( $rows, 'employee_id' ) );
		$codes       = self::employee_codes( array_column( $rows, 'employee_id' ) );
		$barcodes    = self::barcode_names( array_column( $rows, 'barcode_id' ) );

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="sb-absensi-' . SbTime::format( 'Ymd-His' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, [ 'Tanggal', 'Kode', 'Nama', 'Masuk', 'Pulang', 'Status', 'Metode', 'Barcode', 'Keterangan' ] );
		foreach ( $rows as $row ) {
			fputcsv( $out, [
				(string) $row['work_date'],
				$codes[ (int) $row['employee_id'] ] ?? ( '#' . (int) $row['employee_id'] ),
				$names[ (int) $row['employee_id'] ] ?? '',
				! empty( $row['check_in'] ) ? substr( (string) $row['check_in'], 11 ) : '',
				! empty( $row['check_out'] ) ? substr( (string) $row['check_out'], 11 ) : '',
				self::status_label( (string) ( $row['status'] ?? '' ) ),
				StatusLabel::label( (string) $row['method'] ),
				$barcodes[ (int) ( $row['barcode_id'] ?? 0 ) ] ?? '',
				(string) ( $row['note'] ?? $row['notes'] ?? '' ),
			] );
		}
		fclose( $out );
		exit;
	}

	public static function render_scan_page(): void {
		if ( ! current_user_can( Capabilities::RECORD_ATTENDANCE ) ) {
			wp_die( esc_html__( 'Akses ditolak.', 'sagara-baja-suite' ) );
		}

		$service     = new AttendanceService();
		$scan        = new ScanService();
		$repo        = new EmployeeRepository();
		// Karyawan biasa hanya melihat/memilih dirinya; dropdown
		// + status karyawan lain hanya untuk manajer. Kasir yang
		// memindai QR banyak karyawan memakai alur scan QR
		// front-end, bukan halaman ini.
		$employees   = current_user_can( Capabilities::MANAGE_EMPLOYEES )
			? $repo->list( '', 1000, 0 )
			: self::filter_employees_own( $repo->list( '', 1000, 0 ) );
		$employee_id = isset( $_GET['employee_id'] ) ? (int) $_GET['employee_id'] : 0;
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) {
			$visible     = self::visible_employee_id();
			$employee_id = $visible !== null && $visible > 0 ? $visible : 0;
		}
		$notice      = isset( $_GET['notice'] ) ? sanitize_text_field( wp_unslash( $_GET['notice'] ) ) : '';
		$error       = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		$scan_status = isset( $_GET['scan_status'] ) ? sanitize_text_field( wp_unslash( $_GET['scan_status'] ) ) : '';
		$day         = $employee_id > 0 ? $service->getDay( $employee_id, SbTime::today() ) : null;
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Scan Absensi', 'sagara-baja-suite' ); ?></h1>

			<?php if ( $notice === 'scanin' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf( __( 'Absen masuk berhasil dicatat (%s).', 'sagara-baja-suite' ), self::status_label( $scan_status ) ) ); ?></p></div>
			<?php elseif ( $notice === 'scanout' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Absen pulang berhasil dicatat.', 'sagara-baja-suite' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $error !== '' ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>

			<p><?php echo esc_html( sprintf( __( 'Mesin absen buka pukul %s; masuk setelah %s dihitung terlambat. Scan kedua di hari yang sama tercatat sebagai pulang (jeda minimum 5 menit sesudah masuk).', 'sagara-baja-suite' ), $scan->openTime(), $service->startTime() ) ); ?></p>
			<p class="description"><?php esc_html_e( 'Scan barcode toko untuk diri sendiri: perangkat ini diikat ke akun Anda pada scan pertama yang berhasil (satu perangkat satu karyawan, anti titip absen). Manajer yang memindai atas nama karyawan lain tidak mengikat perangkatnya. Bila ganti HP, admin melepas ikatan dari halaman Karyawan.', 'sagara-baja-suite' ); ?></p>

			<?php if ( $employee_id > 0 ) : ?>
				<p><strong><?php esc_html_e( 'Status hari ini:', 'sagara-baja-suite' ); ?></strong>
				<?php if ( ! $day || empty( $day['check_in'] ) ) : ?>
					<?php echo esc_html( $day ? self::status_label( (string) ( $day['status'] ?? '' ) ) : __( 'Belum masuk', 'sagara-baja-suite' ) ); ?>
				<?php elseif ( empty( $day['check_out'] ) ) : ?>
					<?php echo esc_html( sprintf( __( 'Sudah masuk pukul %s (%s)', 'sagara-baja-suite' ), substr( (string) $day['check_in'], 11 ), self::status_label( (string) ( $day['status'] ?? '' ) ) ) ); ?>
				<?php else : ?>
					<?php echo esc_html( sprintf( __( 'Sudah pulang pukul %s', 'sagara-baja-suite' ), substr( (string) $day['check_out'], 11 ) ) ); ?>
				<?php endif; ?>
				</p>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width: 640px; margin-top: 15px;">
				<input type="hidden" name="action" value="sb_scan_attendance">
				<?php wp_nonce_field( 'sb_scan_attendance_action', 'sb_scan_attendance_nonce' ); ?>
				<table class="form-table">
					<tr>
						<th scope="row"><label for="sb-scan-employee"><?php esc_html_e( 'Karyawan', 'sagara-baja-suite' ); ?></label></th>
						<td>
							<select id="sb-scan-employee" name="employee_id" required onchange="window.location.href='<?php echo esc_url( add_query_arg( [ 'page' => 'sb-scan-absensi' ], admin_url( 'admin.php' ) ) ); ?>&employee_id='+this.value;">
								<option value=""><?php esc_html_e( '— Pilih —', 'sagara-baja-suite' ); ?></option>
								<?php foreach ( $employees as $emp ) : ?>
									<option value="<?php echo esc_attr( (int) $emp['id'] ); ?>" <?php selected( $employee_id, (int) $emp['id'] ); ?>><?php echo esc_html( $emp['name'] . ' (' . $emp['employee_code'] . ')' ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sb-scan-barcode"><?php esc_html_e( 'Nilai Barcode', 'sagara-baja-suite' ); ?></label></th>
						<td><input type="text" id="sb-scan-barcode" name="barcode_value" class="regular-text" required autocomplete="off" placeholder="<?php esc_attr_e( 'Scan atau ketik nilai barcode', 'sagara-baja-suite' ); ?>"></td>
					</tr>
				</table>
				<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Scan', 'sagara-baja-suite' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	public static function render_attendance_page(): void {
		if ( ! current_user_can( Capabilities::RECORD_ATTENDANCE ) ) {
			wp_die( esc_html__( 'Akses ditolak.', 'sagara-baja-suite' ) );
		}

		$view = isset( $_GET['view'] ) ? sanitize_text_field( wp_unslash( $_GET['view'] ) ) : 'today';
		if ( ! in_array( $view, [ 'today', 'leaves', 'recap', 'barcode', 'report' ], true ) ) {
			$view = 'today';
		}
		// SEDANG Tema 1 (0.17.29): tab Barcode toko hanya Owner.
		$can_barcode = current_user_can( Capabilities::MANAGE_SETTINGS );
		if ( $view === 'barcode' && ! $can_barcode ) {
			$view = 'today';
		}

		$notice = isset( $_GET['notice'] ) ? sanitize_text_field( wp_unslash( $_GET['notice'] ) ) : '';
		$error  = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Absensi', 'sagara-baja-suite' ); ?></h1>

			<?php if ( $notice === 'checkedin' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Jam masuk berhasil dicatat.', 'sagara-baja-suite' ); ?></p></div>
			<?php elseif ( $notice === 'checkedout' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Jam pulang berhasil dicatat.', 'sagara-baja-suite' ); ?></p></div>
			<?php elseif ( $notice === 'leavesaved' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Pengajuan izin/cuti berhasil disimpan.', 'sagara-baja-suite' ); ?></p></div>
			<?php elseif ( $notice === 'leavedecided' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Pengajuan izin/cuti berhasil diputuskan.', 'sagara-baja-suite' ); ?></p></div>
			<?php elseif ( $notice === 'barcodesaved' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Barcode berhasil disimpan.', 'sagara-baja-suite' ); ?></p></div>
			<?php elseif ( $notice === 'corrected' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Jam absensi berhasil dikoreksi.', 'sagara-baja-suite' ); ?></p></div>
			<?php elseif ( $notice === 'barcodedeleted' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Barcode berhasil dihapus.', 'sagara-baja-suite' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $error !== '' ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper" style="margin-top:15px;">
				<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-attendance', 'view' => 'today' ], admin_url( 'admin.php' ) ) ); ?>" class="nav-tab <?php echo $view === 'today' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Absensi Harian', 'sagara-baja-suite' ); ?></a>
				<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-attendance', 'view' => 'leaves' ], admin_url( 'admin.php' ) ) ); ?>" class="nav-tab <?php echo $view === 'leaves' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Izin / Cuti', 'sagara-baja-suite' ); ?></a>
				<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-attendance', 'view' => 'recap' ], admin_url( 'admin.php' ) ) ); ?>" class="nav-tab <?php echo $view === 'recap' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Rekap Bulanan', 'sagara-baja-suite' ); ?></a>
				<?php if ( $can_barcode ) : ?><a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-attendance', 'view' => 'barcode' ], admin_url( 'admin.php' ) ) ); ?>" class="nav-tab <?php echo $view === 'barcode' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Barcode', 'sagara-baja-suite' ); ?></a><?php endif; ?>
				<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-attendance', 'view' => 'report' ], admin_url( 'admin.php' ) ) ); ?>" class="nav-tab <?php echo $view === 'report' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Laporan', 'sagara-baja-suite' ); ?></a>
			</nav>

			<?php
			if ( $view === 'leaves' ) {
				self::render_leaves_view();
			} elseif ( $view === 'recap' ) {
				self::render_recap_view();
			} elseif ( $view === 'barcode' ) {
				self::render_barcode_view();
			} elseif ( $view === 'report' ) {
				self::render_report_view();
			} else {
				self::render_today_view();
			}
			?>
		</div>
		<?php
	}

	private static function render_today_view(): void {
		$service = new AttendanceService();
		$date    = isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( $_GET['date'] ) ) : '';
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! checkdate( (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ) ) ) {
			$date = SbTime::today();
		}

		$repo      = new EmployeeRepository();
		$employees = self::filter_employees_own( $repo->list( '', 1000, 0 ) );
		$by_id     = [];
		foreach ( self::filter_rows_own( $service->listDay( $date ) ) as $att ) {
			$by_id[ (int) $att['employee_id'] ] = $att;
		}
		$now_local = SbTime::format( 'Y-m-d\TH:i' );
		// 0.17.14 (T2): form check-in/out manual hanya untuk
		// manajer/HR; karyawan biasa absen lewat scan.
		$can_manual = current_user_can( Capabilities::MANAGE_EMPLOYEES );
		?>
		<form method="get" style="margin-top: 15px;">
			<input type="hidden" name="page" value="sb-attendance">
			<input type="hidden" name="view" value="today">
			<label for="sb-att-date"><?php esc_html_e( 'Tanggal', 'sagara-baja-suite' ); ?></label>
			<input type="date" id="sb-att-date" name="date" value="<?php echo esc_attr( $date ); ?>">
			<button type="submit" class="button"><?php esc_html_e( 'Tampilkan', 'sagara-baja-suite' ); ?></button>
		</form>

		<p><?php echo esc_html( sprintf( __( 'Mesin absen buka pukul %s; terlambat = masuk setelah %s.', 'sagara-baja-suite' ), ( new ScanService() )->openTime(), $service->startTime() ) ); ?></p>

		<?php if ( self::can_view_all_attendance() ) : $summary = $service->dailySummary( $date ); ?>
		<p><strong><?php esc_html_e( 'Ringkasan:', 'sagara-baja-suite' ); ?></strong>
			<?php echo esc_html( sprintf(
				__( 'Hadir %1$d (terlambat %2$d) · Izin/Cuti/Sakit %3$d · Belum Absen %4$d · Total Karyawan Aktif %5$d', 'sagara-baja-suite' ),
				$summary['hadir'],
				$summary['terlambat'],
				$summary['izin_cuti_sakit'],
				$summary['belum_absen'],
				$summary['total']
			) ); ?>
		</p>
		<?php endif; ?>

		<table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
			<thead>
				<tr>
					<th style="width: 100px;"><?php esc_html_e( 'Kode', 'sagara-baja-suite' ); ?></th>
					<th><?php esc_html_e( 'Nama', 'sagara-baja-suite' ); ?></th>
					<th style="width: 110px;"><?php esc_html_e( 'Masuk', 'sagara-baja-suite' ); ?></th>
					<th style="width: 110px;"><?php esc_html_e( 'Pulang', 'sagara-baja-suite' ); ?></th>
					<th style="width: 90px;"><?php esc_html_e( 'Metode', 'sagara-baja-suite' ); ?></th>
					<th style="width: 150px;"><?php esc_html_e( 'Status', 'sagara-baja-suite' ); ?></th>
					<th style="width: 340px;"><?php esc_html_e( 'Aksi', 'sagara-baja-suite' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $employees ) ) : ?>
					<tr><td colspan="7"><?php esc_html_e( 'Belum ada karyawan aktif.', 'sagara-baja-suite' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $employees as $emp ) : ?>
						<?php $att = $by_id[ (int) $emp['id'] ] ?? null; ?>
						<tr>
							<td><strong><?php echo esc_html( $emp['employee_code'] ); ?></strong></td>
							<td><?php echo esc_html( $emp['name'] ); ?></td>
							<td><?php echo $att && ! empty( $att['check_in'] ) ? esc_html( substr( (string) $att['check_in'], 11 ) ) : '-'; ?></td>
							<td><?php echo $att && ! empty( $att['check_out'] ) ? esc_html( substr( (string) $att['check_out'], 11 ) ) : '-'; ?></td>
							<td><?php echo $att ? esc_html( StatusLabel::label( (string) $att['method'] ) ) : '-'; ?></td>
							<td><?php echo esc_html( $att ? self::status_label( (string) ( $att['status'] ?? '' ) ) : __( 'Belum absen', 'sagara-baja-suite' ) ); ?></td>
							<td>
								<?php if ( ! $can_manual ) : ?>
									<span style="color:#64748b;"><?php esc_html_e( 'Absen lewat scan', 'sagara-baja-suite' ); ?></span>
								<?php elseif ( ! $att || empty( $att['check_in'] ) ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
										<input type="hidden" name="action" value="sb_attendance_checkin">
										<?php wp_nonce_field( 'sb_attendance_checkin_action', 'sb_attendance_checkin_nonce' ); ?>
										<input type="hidden" name="employee_id" value="<?php echo esc_attr( (int) $emp['id'] ); ?>">
										<input type="hidden" name="view" value="today">
										<input type="hidden" name="date" value="<?php echo esc_attr( $date ); ?>">
										<input type="datetime-local" name="checkin_at" value="<?php echo esc_attr( $now_local ); ?>">
										<input type="text" name="manual_reason" placeholder="<?php esc_attr_e( 'Alasan (wajib bila tanggal lampau)', 'sagara-baja-suite' ); ?>">
										<button type="submit" class="button button-primary"><?php esc_html_e( 'Check-in', 'sagara-baja-suite' ); ?></button>
									</form>
								<?php elseif ( empty( $att['check_out'] ) ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
										<input type="hidden" name="action" value="sb_attendance_checkout">
										<?php wp_nonce_field( 'sb_attendance_checkout_action', 'sb_attendance_checkout_nonce' ); ?>
										<input type="hidden" name="employee_id" value="<?php echo esc_attr( (int) $emp['id'] ); ?>">
										<input type="hidden" name="view" value="today">
										<input type="hidden" name="date" value="<?php echo esc_attr( $date ); ?>">
										<input type="datetime-local" name="checkout_at" value="<?php echo esc_attr( $now_local ); ?>">
										<input type="text" name="manual_reason" placeholder="<?php esc_attr_e( 'Alasan (wajib bila tanggal lampau)', 'sagara-baja-suite' ); ?>">
										<button type="submit" class="button button-primary"><?php esc_html_e( 'Check-out', 'sagara-baja-suite' ); ?></button>
									</form>
								<?php else : ?>
									<?php esc_html_e( 'Selesai', 'sagara-baja-suite' ); ?>
								<?php endif; ?>
								<?php if ( $can_manual && $att && ! empty( $att['check_in'] ) ) : ?>
									<details style="margin-top:6px;">
										<summary><?php esc_html_e( 'Koreksi jam', 'sagara-baja-suite' ); ?></summary>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
											<input type="hidden" name="action" value="sb_attendance_correct">
											<?php wp_nonce_field( 'sb_attendance_correct_action', 'sb_attendance_correct_nonce' ); ?>
											<input type="hidden" name="employee_id" value="<?php echo esc_attr( (int) $emp['id'] ); ?>">
											<input type="hidden" name="work_date" value="<?php echo esc_attr( $date ); ?>">
											<input type="hidden" name="view" value="today">
											<input type="hidden" name="date" value="<?php echo esc_attr( $date ); ?>">
											<label><?php esc_html_e( 'Masuk', 'sagara-baja-suite' ); ?> <input type="datetime-local" name="correct_checkin_at" value="<?php echo esc_attr( str_replace( ' ', 'T', substr( (string) $att['check_in'], 0, 16 ) ) ); ?>" required></label><br>
											<label><?php esc_html_e( 'Pulang', 'sagara-baja-suite' ); ?> <input type="datetime-local" name="correct_checkout_at" value="<?php echo esc_attr( ! empty( $att['check_out'] ) ? str_replace( ' ', 'T', substr( (string) $att['check_out'], 0, 16 ) ) : '' ); ?>"></label><br>
											<input type="text" name="correct_reason" placeholder="<?php esc_attr_e( 'Alasan koreksi (wajib)', 'sagara-baja-suite' ); ?>" required>
											<button type="submit" class="button"><?php esc_html_e( 'Simpan Koreksi', 'sagara-baja-suite' ); ?></button>
										</form>
									</details>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_leaves_view(): void {
		$service   = new AttendanceService();
		$repo      = new EmployeeRepository();
		$employees = ( current_user_can( Capabilities::MANAGE_EMPLOYEES ) || current_user_can( Capabilities::APPROVE_LEAVE ) )
			? $repo->list( '', 1000, 0 )
			: self::filter_employees_own( $repo->list( '', 1000, 0 ) );
		$leaves    = self::filter_rows_own( $service->listLeaves() );
		$names     = self::employee_names( array_column( $leaves, 'employee_id' ) );
		$can_decide = current_user_can( Capabilities::APPROVE_LEAVE );
		// SEDANG Tema 2 (0.17.30): lampiran dirujuk per baris
		// absensi untuk handler unduh ber-capability, bukan URL
		// publik uploads/.
		$leave_attachments = [];
		foreach ( $leaves as $leave ) {
			$leave_attachments[ (int) $leave['id'] ] = 0;
			foreach ( $service->listMonthAttendances( (int) $leave['employee_id'], (string) $leave['start_date'], (string) $leave['end_date'] ) as $att ) {
				if ( ! empty( $att['attachment'] ) ) {
					$leave_attachments[ (int) $leave['id'] ] = (int) $att['id'];
					break;
				}
			}
		}
		?>
		<h2 style="margin-top:15px;"><?php esc_html_e( 'Ajukan Izin / Cuti', 'sagara-baja-suite' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
			<input type="hidden" name="action" value="sb_leave_save">
			<?php wp_nonce_field( 'sb_leave_save_action', 'sb_leave_save_nonce' ); ?>
			<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
			<table class="form-table">
				<tr>
					<th scope="row"><label for="sb-leave-employee"><?php esc_html_e( 'Karyawan', 'sagara-baja-suite' ); ?></label></th>
					<td>
						<select id="sb-leave-employee" name="employee_id" required>
							<option value=""><?php esc_html_e( '— Pilih —', 'sagara-baja-suite' ); ?></option>
							<?php foreach ( $employees as $emp ) : ?>
								<option value="<?php echo esc_attr( (int) $emp['id'] ); ?>"><?php echo esc_html( $emp['name'] . ' (' . $emp['employee_code'] . ')' ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sb-leave-type"><?php esc_html_e( 'Jenis', 'sagara-baja-suite' ); ?></label></th>
					<td>
						<select id="sb-leave-type" name="type" required>
							<option value="izin"><?php esc_html_e( 'Izin', 'sagara-baja-suite' ); ?></option>
							<option value="cuti"><?php esc_html_e( 'Cuti', 'sagara-baja-suite' ); ?></option>
							<option value="sakit"><?php esc_html_e( 'Sakit', 'sagara-baja-suite' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sb-leave-start"><?php esc_html_e( 'Tanggal Mulai', 'sagara-baja-suite' ); ?></label></th>
					<td><input type="date" id="sb-leave-start" name="start_date" required></td>
				</tr>
				<tr>
					<th scope="row"><label for="sb-leave-end"><?php esc_html_e( 'Tanggal Selesai', 'sagara-baja-suite' ); ?></label></th>
					<td><input type="date" id="sb-leave-end" name="end_date" required></td>
				</tr>
				<tr>
					<th scope="row"><label for="sb-leave-reason"><?php esc_html_e( 'Alasan', 'sagara-baja-suite' ); ?></label></th>
					<td><textarea id="sb-leave-reason" name="reason" rows="3" class="large-text" required></textarea></td>
				</tr>
				<tr>
					<th scope="row"><label for="sb-leave-attachment"><?php esc_html_e( 'Lampiran', 'sagara-baja-suite' ); ?></label></th>
					<td><input type="file" id="sb-leave-attachment" name="attachment" accept=".jpg,.jpeg,.png,.pdf">
					<p class="description"><?php esc_html_e( 'Opsional. JPG, JPEG, PNG, atau PDF, maksimal 3 MB.', 'sagara-baja-suite' ); ?></p></td>
				</tr>
			</table>
			<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Simpan Pengajuan', 'sagara-baja-suite' ); ?></button></p>
		</form>

		<h2><?php esc_html_e( 'Daftar Pengajuan', 'sagara-baja-suite' ); ?></h2>
		<table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Karyawan', 'sagara-baja-suite' ); ?></th>
					<th style="width: 80px;"><?php esc_html_e( 'Jenis', 'sagara-baja-suite' ); ?></th>
					<th style="width: 200px;"><?php esc_html_e( 'Rentang', 'sagara-baja-suite' ); ?></th>
					<th><?php esc_html_e( 'Alasan', 'sagara-baja-suite' ); ?></th>
					<th style="width: 90px;"><?php esc_html_e( 'Lampiran', 'sagara-baja-suite' ); ?></th>
					<th style="width: 100px;"><?php esc_html_e( 'Status', 'sagara-baja-suite' ); ?></th>
					<th style="width: 170px;"><?php esc_html_e( 'Aksi', 'sagara-baja-suite' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $leaves ) ) : ?>
					<tr><td colspan="7"><?php esc_html_e( 'Belum ada pengajuan izin/cuti.', 'sagara-baja-suite' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $leaves as $leave ) : ?>
						<tr>
							<td><?php echo esc_html( $names[ (int) $leave['employee_id'] ] ?? ( '#' . (int) $leave['employee_id'] ) ); ?></td>
							<td><?php echo esc_html( StatusLabel::label( (string) $leave['type'] ) ); ?></td>
							<td><?php echo esc_html( (string) $leave['start_date'] . ' s.d. ' . (string) $leave['end_date'] ); ?></td>
							<?php $can_details = self::can_view_leave_details( (int) $leave['employee_id'] ); ?>
							<td><?php echo $can_details ? esc_html( (string) ( $leave['reason'] ?? '-' ) ) : '—'; ?></td>
							<td><?php echo $can_details && ! empty( $leave_attachments[ (int) $leave['id'] ] ) ? '<a href="' . esc_url( self::leave_attachment_url( $leave_attachments[ (int) $leave['id'] ] ) ) . '" target="_blank">' . esc_html__( 'Lihat', 'sagara-baja-suite' ) . '</a>' : '-'; ?></td>
							<td><?php echo esc_html( StatusLabel::label( (string) $leave['status'] ) ); ?></td>
							<td>
								<?php if ( $leave['status'] === 'diajukan' && $can_decide ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
										<input type="hidden" name="action" value="sb_leave_decide">
										<?php wp_nonce_field( 'sb_leave_decide_action', 'sb_leave_decide_nonce' ); ?>
										<input type="hidden" name="leave_id" value="<?php echo esc_attr( (int) $leave['id'] ); ?>">
										<input type="hidden" name="decision" value="disetujui">
										<button type="submit" class="button button-primary"><?php esc_html_e( 'Setujui', 'sagara-baja-suite' ); ?></button>
									</form>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
										<input type="hidden" name="action" value="sb_leave_decide">
										<?php wp_nonce_field( 'sb_leave_decide_action', 'sb_leave_decide_nonce' ); ?>
										<input type="hidden" name="leave_id" value="<?php echo esc_attr( (int) $leave['id'] ); ?>">
										<input type="hidden" name="decision" value="ditolak">
										<button type="submit" class="button"><?php esc_html_e( 'Tolak', 'sagara-baja-suite' ); ?></button>
									</form>
								<?php else : ?>
									-
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_recap_view(): void {
		$service = new AttendanceService();
		$year    = isset( $_GET['year'] ) ? (int) $_GET['year'] : (int) SbTime::format( 'Y' );
		$month   = isset( $_GET['month'] ) ? (int) $_GET['month'] : (int) SbTime::format( 'n' );
		if ( $month < 1 || $month > 12 ) {
			$month = (int) SbTime::format( 'n' );
		}
		if ( $year < 2000 || $year > 2100 ) {
			$year = (int) SbTime::format( 'Y' );
		}
		$months = [ 1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember' ];
		$rows   = self::filter_rows_own( $service->monthlyRecap( $year, $month ) );
		?>
		<form method="get" style="margin-top: 15px;">
			<input type="hidden" name="page" value="sb-attendance">
			<input type="hidden" name="view" value="recap">
			<label for="sb-recap-month"><?php esc_html_e( 'Bulan', 'sagara-baja-suite' ); ?></label>
			<select id="sb-recap-month" name="month">
				<?php foreach ( $months as $num => $label ) : ?>
					<option value="<?php echo esc_attr( $num ); ?>" <?php selected( $month, $num ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<label for="sb-recap-year"><?php esc_html_e( 'Tahun', 'sagara-baja-suite' ); ?></label>
			<input type="number" id="sb-recap-year" name="year" value="<?php echo esc_attr( $year ); ?>" min="2000" max="2100" style="width: 90px;">
			<button type="submit" class="button"><?php esc_html_e( 'Tampilkan', 'sagara-baja-suite' ); ?></button>
		</form>

		<p><?php echo esc_html( sprintf( __( 'Rekap %s %d — jam mulai kerja %s; "alpa" tidak dihitung karena kalender hari kerja belum diputuskan.', 'sagara-baja-suite' ), $months[ $month ], $year, $service->startTime() ) ); ?></p>

		<table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
			<thead>
				<tr>
					<th style="width: 100px;"><?php esc_html_e( 'Kode', 'sagara-baja-suite' ); ?></th>
					<th><?php esc_html_e( 'Nama', 'sagara-baja-suite' ); ?></th>
					<th style="width: 80px;"><?php esc_html_e( 'Hadir', 'sagara-baja-suite' ); ?></th>
					<th style="width: 90px;"><?php esc_html_e( 'Terlambat', 'sagara-baja-suite' ); ?></th>
					<th style="width: 80px;"><?php esc_html_e( 'Izin', 'sagara-baja-suite' ); ?></th>
					<th style="width: 80px;"><?php esc_html_e( 'Cuti', 'sagara-baja-suite' ); ?></th>
					<th style="width: 80px;"><?php esc_html_e( 'Sakit', 'sagara-baja-suite' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="7"><?php esc_html_e( 'Belum ada karyawan aktif.', 'sagara-baja-suite' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $row['employee_code'] ); ?></strong></td>
							<td><?php echo esc_html( $row['name'] ); ?></td>
							<td><?php echo esc_html( (string) $row['hadir'] ); ?></td>
							<td><?php echo esc_html( (string) $row['terlambat'] ); ?></td>
							<td><?php echo esc_html( (string) $row['izin'] ); ?></td>
							<td><?php echo esc_html( (string) $row['cuti'] ); ?></td>
							<td><?php echo esc_html( (string) $row['sakit'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_barcode_view(): void {
		// SEDANG Tema 1 (0.17.29): hanya Owner yang melihat nilai
		// barcode toko.
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'Akses ditolak.', 'sagara-baja-suite' ) );
		}
		$service    = new BarcodeService();
		$barcodes   = $service->list();
		$can_manage = true;
		$edit_id    = isset( $_GET['barcode_id'] ) ? (int) $_GET['barcode_id'] : 0;
		$edit       = $edit_id > 0 ? $service->find( $edit_id ) : null;
		// Barcode baru: nilai acak aman disediakan sistem supaya
		// Owner tidak memakai kata/nomor yang mudah ditebak.
		$prefill    = $edit ? (string) $edit['value'] : BarcodeService::generateValue();
		?>
		<h2 style="margin-top:15px;"><?php echo $edit ? esc_html__( 'Ubah Barcode', 'sagara-baja-suite' ) : esc_html__( 'Tambah Barcode', 'sagara-baja-suite' ); ?></h2>
		<?php if ( $can_manage ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="sb_barcode_save">
			<?php wp_nonce_field( 'sb_barcode_save_action', 'sb_barcode_save_nonce' ); ?>
			<input type="hidden" name="barcode_id" value="<?php echo esc_attr( $edit ? (int) $edit['id'] : 0 ); ?>">
			<table class="form-table">
				<tr>
					<th scope="row"><label for="sb-barcode-name"><?php esc_html_e( 'Nama Barcode Toko', 'sagara-baja-suite' ); ?></label></th>
					<td><input type="text" id="sb-barcode-name" name="name" value="<?php echo esc_attr( $edit ? (string) $edit['name'] : '' ); ?>" class="regular-text" required></td>
				</tr>
				<tr>
					<th scope="row"><label for="sb-barcode-value"><?php esc_html_e( 'Nilai Barcode', 'sagara-baja-suite' ); ?></label></th>
					<td><input type="text" id="sb-barcode-value" name="value" value="<?php echo esc_attr( $prefill ); ?>" class="regular-text" required>
						<p class="description"><?php esc_html_e( 'Nilai acak dari sistem — jangan diganti kata/nomor yang mudah ditebak. Nilai ini rahasia: cetak sebagai barcode fisik di toko, jangan dibagikan ke staf.', 'sagara-baja-suite' ); ?></p></td>
				</tr>
			</table>
			<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Simpan Barcode', 'sagara-baja-suite' ); ?></button></p>
		</form>
		<?php endif; ?>

		<p class="description"><?php esc_html_e( 'Barcode yang sudah dipakai absensi tidak dapat dihapus — riwayat absensi harus tetap utuh. Gunakan nilai barcode acak yang panjang dan jangan bagikan nilainya ke staf — karyawan cukup memindai barcode fisik di toko, atau menunjukkan QR karyawan ke admin/kasir.', 'sagara-baja-suite' ); ?></p>
		<table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Nama', 'sagara-baja-suite' ); ?></th>
					<th style="width: 140px;"><?php esc_html_e( 'Nilai', 'sagara-baja-suite' ); ?></th>
					<th style="width: 150px;"><?php esc_html_e( 'Aksi', 'sagara-baja-suite' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $barcodes ) ) : ?>
					<tr><td colspan="3"><?php esc_html_e( 'Belum ada barcode.', 'sagara-baja-suite' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $barcodes as $barcode ) : ?>
						<tr>
							<td><?php echo esc_html( (string) $barcode['name'] ); ?></td>
							<td><code><?php echo esc_html( (string) $barcode['value'] ); ?></code></td>
							<td>
								<?php if ( $can_manage ) : ?>
									<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-attendance', 'view' => 'barcode', 'barcode_id' => (int) $barcode['id'] ], admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Ubah', 'sagara-baja-suite' ); ?></a>
									|
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
										<input type="hidden" name="action" value="sb_barcode_delete">
										<?php wp_nonce_field( 'sb_barcode_delete_action', 'sb_barcode_delete_nonce' ); ?>
										<input type="hidden" name="barcode_id" value="<?php echo esc_attr( (int) $barcode['id'] ); ?>">
										<button type="submit" class="button-link" data-sb-confirm="<?php echo esc_attr( __( 'Hapus barcode ini?', 'sagara-baja-suite' ) ); ?>"><?php esc_html_e( 'Hapus', 'sagara-baja-suite' ); ?></button>
									</form>
								<?php else : ?>
									-
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_report_view(): void {
		$service   = new AttendanceService();
		$repo      = new EmployeeRepository();
		$employees = self::filter_employees_own( $repo->list( '', 1000, 0 ) );
		$input     = array_merge( $_GET, [ 'mode' => isset( $_GET['mode'] ) ? sanitize_text_field( wp_unslash( $_GET['mode'] ) ) : 'tanggal' ] );
		$range     = self::report_range( $input );
		$employee_id = isset( $_GET['employee_id'] ) ? (int) $_GET['employee_id'] : 0;
		$visible     = self::visible_employee_id();
		if ( $visible !== null ) {
			$employee_id = $visible;
		}
		$rows      = self::filter_rows_own( $service->listReport( [ 'from' => $range['from'], 'to' => $range['to'], 'employee_id' => $employee_id ] ) );
		$names     = self::employee_names( array_column( $rows, 'employee_id' ) );
		$barcodes  = self::barcode_names( array_column( $rows, 'barcode_id' ) );
		$mode      = $range['mode'];
		$date      = $range['date'];
		$year      = $range['year'];
		$month     = $range['month'];
		?>
		<form method="get" style="margin-top: 15px;">
			<input type="hidden" name="page" value="sb-attendance">
			<input type="hidden" name="view" value="report">
			<label for="sb-report-mode"><?php esc_html_e( 'Periode', 'sagara-baja-suite' ); ?></label>
			<select id="sb-report-mode" name="mode">
				<option value="tanggal" <?php selected( $mode, 'tanggal' ); ?>><?php esc_html_e( 'Tanggal', 'sagara-baja-suite' ); ?></option>
				<option value="minggu" <?php selected( $mode, 'minggu' ); ?>><?php esc_html_e( 'Minggu (mulai tanggal)', 'sagara-baja-suite' ); ?></option>
				<option value="bulan" <?php selected( $mode, 'bulan' ); ?>><?php esc_html_e( 'Bulan', 'sagara-baja-suite' ); ?></option>
				<option value="tahun" <?php selected( $mode, 'tahun' ); ?>><?php esc_html_e( 'Tahun', 'sagara-baja-suite' ); ?></option>
			</select>
			<label for="sb-report-date"><?php esc_html_e( 'Tanggal', 'sagara-baja-suite' ); ?></label>
			<input type="date" id="sb-report-date" name="date" value="<?php echo esc_attr( $date ); ?>">
			<label for="sb-report-month"><?php esc_html_e( 'Bulan', 'sagara-baja-suite' ); ?></label>
			<input type="number" id="sb-report-month" name="month" value="<?php echo esc_attr( $month ); ?>" min="1" max="12" style="width: 70px;">
			<label for="sb-report-year"><?php esc_html_e( 'Tahun', 'sagara-baja-suite' ); ?></label>
			<input type="number" id="sb-report-year" name="year" value="<?php echo esc_attr( $year ); ?>" min="2000" max="2100" style="width: 90px;">
			<label for="sb-report-employee"><?php esc_html_e( 'Karyawan', 'sagara-baja-suite' ); ?></label>
			<select id="sb-report-employee" name="employee_id">
				<option value="0"><?php esc_html_e( 'Semua karyawan', 'sagara-baja-suite' ); ?></option>
				<?php foreach ( $employees as $emp ) : ?>
					<option value="<?php echo esc_attr( (int) $emp['id'] ); ?>" <?php selected( $employee_id, (int) $emp['id'] ); ?>><?php echo esc_html( $emp['name'] . ' (' . $emp['employee_code'] . ')' ); ?></option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Tampilkan', 'sagara-baja-suite' ); ?></button>
		</form>

		<?php if ( current_user_can( Capabilities::VIEW_EMPLOYEES ) ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:10px;">
			<input type="hidden" name="action" value="sb_attendance_export">
			<?php wp_nonce_field( 'sb_attendance_export_action', 'sb_attendance_export_nonce' ); ?>
			<input type="hidden" name="mode" value="<?php echo esc_attr( $mode ); ?>">
			<input type="hidden" name="date" value="<?php echo esc_attr( $date ); ?>">
			<input type="hidden" name="month" value="<?php echo esc_attr( $month ); ?>">
			<input type="hidden" name="year" value="<?php echo esc_attr( $year ); ?>">
			<input type="hidden" name="employee_id" value="<?php echo esc_attr( $employee_id ); ?>">
			<button type="submit" class="button"><?php esc_html_e( 'Export CSV (hasil filter ini)', 'sagara-baja-suite' ); ?></button>
		</form>
		<?php endif; ?>

		<p><?php echo esc_html( sprintf( __( 'Laporan %s s.d. %s — %d baris.', 'sagara-baja-suite' ), $range['from'], $range['to'], count( $rows ) ) ); ?></p>

		<table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
			<thead>
				<tr>
					<th style="width: 110px;"><?php esc_html_e( 'Tanggal', 'sagara-baja-suite' ); ?></th>
					<th><?php esc_html_e( 'Karyawan', 'sagara-baja-suite' ); ?></th>
					<th style="width: 90px;"><?php esc_html_e( 'Masuk', 'sagara-baja-suite' ); ?></th>
					<th style="width: 90px;"><?php esc_html_e( 'Pulang', 'sagara-baja-suite' ); ?></th>
					<th style="width: 150px;"><?php esc_html_e( 'Status', 'sagara-baja-suite' ); ?></th>
					<th style="width: 80px;"><?php esc_html_e( 'Metode', 'sagara-baja-suite' ); ?></th>
					<th style="width: 120px;"><?php esc_html_e( 'Barcode', 'sagara-baja-suite' ); ?></th>
					<th><?php esc_html_e( 'Keterangan / Lampiran', 'sagara-baja-suite' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="8"><?php esc_html_e( 'Tidak ada absensi pada periode ini.', 'sagara-baja-suite' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<td><?php echo esc_html( (string) $row['work_date'] ); ?></td>
							<td><?php echo esc_html( $names[ (int) $row['employee_id'] ] ?? ( '#' . (int) $row['employee_id'] ) ); ?></td>
							<td><?php echo ! empty( $row['check_in'] ) ? esc_html( substr( (string) $row['check_in'], 11 ) ) : '-'; ?></td>
							<td><?php echo ! empty( $row['check_out'] ) ? esc_html( substr( (string) $row['check_out'], 11 ) ) : '-'; ?></td>
							<td><?php echo esc_html( self::status_label( (string) ( $row['status'] ?? '' ) ) ); ?></td>
							<td><?php echo esc_html( StatusLabel::label( (string) $row['method'] ) ); ?></td>
							<td><?php echo esc_html( $barcodes[ (int) ( $row['barcode_id'] ?? 0 ) ] ?? '-' ); ?></td>
							<?php $can_details = self::can_view_leave_details( (int) $row['employee_id'] ); ?>
							<td><?php echo $can_details ? esc_html( (string) ( $row['note'] ?? $row['notes'] ?? '' ) ) : '—'; ?><?php echo $can_details && ! empty( $row['attachment'] ) ? ' <a href="' . esc_url( self::leave_attachment_url( (int) $row['id'] ) ) . '" target="_blank">' . esc_html__( 'Lampiran', 'sagara-baja-suite' ) . '</a>' : ''; ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Label status absensi untuk tampilan. Dipakai juga halaman scan
	 * front-end (ScanFrontend) supaya labelnya satu sumber.
	 */
	public static function status_label( string $status ): string {
		$labels = [
			'present'         => 'Hadir',
			'late'            => 'Terlambat',
			'excused'         => 'Izin/Cuti disetujui',
			'sick'            => 'Sakit disetujui',
			'absent'          => 'Belum absen',
			'pending_excused' => 'Menunggu ACC (izin/cuti)',
			'pending_sick'    => 'Menunggu ACC (sakit)',
		];
		return $labels[ $status ] ?? StatusLabel::label( $status );
	}

	/**
	 * @param array $input Nilai mentah $_GET/$_POST (mode, date, month, year).
	 * @return array{mode:string, date:string, month:int, year:int, from:string, to:string}
	 */
	private static function report_range( array $input ): array {
		$tz    = new \DateTimeZone( 'Asia/Jakarta' );
		$mode  = isset( $input['mode'] ) ? sanitize_text_field( wp_unslash( (string) $input['mode'] ) ) : 'tanggal';
		if ( ! in_array( $mode, [ 'tanggal', 'minggu', 'bulan', 'tahun' ], true ) ) {
			$mode = 'tanggal';
		}
		$date  = isset( $input['date'] ) ? sanitize_text_field( wp_unslash( (string) $input['date'] ) ) : '';
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! checkdate( (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ) ) ) {
			$date = SbTime::today();
		}
		$year  = isset( $input['year'] ) ? (int) $input['year'] : (int) substr( $date, 0, 4 );
		$month = isset( $input['month'] ) ? (int) $input['month'] : (int) substr( $date, 5, 2 );
		if ( $year < 2000 || $year > 2100 ) {
			$year = (int) substr( $date, 0, 4 );
		}
		if ( $month < 1 || $month > 12 ) {
			$month = (int) substr( $date, 5, 2 );
		}
		$start = new \DateTimeImmutable( $date, $tz );
		if ( $mode === 'minggu' ) {
			$from = $start->format( 'Y-m-d' );
			$to   = $start->modify( '+6 days' )->format( 'Y-m-d' );
		} elseif ( $mode === 'bulan' ) {
			$first = new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), $tz );
			$from  = $first->format( 'Y-m-d' );
			$to    = $first->modify( 'last day of this month' )->format( 'Y-m-d' );
		} elseif ( $mode === 'tahun' ) {
			$from = sprintf( '%04d-01-01', $year );
			$to   = sprintf( '%04d-12-31', $year );
		} else {
			$from = $date;
			$to   = $date;
		}
		return [ 'mode' => $mode, 'date' => $date, 'month' => $month, 'year' => $year, 'from' => $from, 'to' => $to ];
	}

	private static function barcode_names( array $ids ): array {
		$service = new BarcodeService();
		$names   = [];
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id <= 0 ) {
				continue;
			}
			$barcode = $service->find( $id );
			if ( $barcode ) {
				// SEDANG Tema 1 (0.17.29): nilai barcode tidak
				// dibagikan ke laporan/ekspor — nama titik saja.
				$names[ $id ] = (string) $barcode['name'];
			}
		}
		return $names;
	}

	private static function employee_codes( array $ids ): array {
		$repo  = new EmployeeRepository();
		$codes = [];
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id <= 0 ) {
				continue;
			}
			$emp = $repo->find( $id );
			if ( $emp ) {
				$codes[ $id ] = (string) $emp['employee_code'];
			}
		}
		return $codes;
	}

	/**
	 * Unggah lampiran izin ke subdirektori uploads/sb-leaves.
	 * SEDANG Tema 2 (0.17.30): nama berkas diganti acak 128-bit
	 * (nama asli tidak bisa ditebak jadi URL) dan folder diberi
	 * perlindungan index/.htaccess/web.config; unduhan hanya
	 * lewat handle_leave_attachment_download().
	 */
	private static function handle_leave_attachment(): ?string {
		if ( empty( $_FILES['attachment'] ) || ! is_array( $_FILES['attachment'] ) ) {
			return null;
		}
		$file = $_FILES['attachment'];
		if ( (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) === UPLOAD_ERR_NO_FILE ) {
			return null;
		}
		if ( (int) $file['error'] !== UPLOAD_ERR_OK ) {
			throw new \RuntimeException( 'Gagal mengunggah lampiran.' );
		}
		if ( (int) $file['size'] > 3 * 1024 * 1024 ) {
			throw new \InvalidArgumentException( 'Lampiran maksimal 3 MB.' );
		}
		$ext = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, [ 'jpg', 'jpeg', 'png', 'pdf' ], true ) ) {
			throw new \InvalidArgumentException( 'Lampiran harus berupa file jpg, jpeg, png, atau pdf.' );
		}
		$file['name'] = ProtectedUpload::random_file_name( $ext );
		add_filter( 'upload_dir', [ self::class, 'leave_upload_dir' ] );
		$moved = wp_handle_upload( $file, [
			'test_form' => false,
			'mimes'     => [ 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf' ],
		] );
		remove_filter( 'upload_dir', [ self::class, 'leave_upload_dir' ] );
		if ( ! empty( $moved['error'] ) ) {
			throw new \RuntimeException( (string) $moved['error'] );
		}
		$uploads = wp_upload_dir();
		ProtectedUpload::protect_directory( rtrim( (string) $uploads['basedir'], '/' ) . '/sb-leaves' );
		$base    = rtrim( (string) $uploads['basedir'], '/' ) . '/';
		return ltrim( str_replace( $base, '', (string) $moved['file'] ), '/' );
	}

	public static function leave_upload_dir( array $dirs ): array {
		$dirs['subdir'] = '/sb-leaves';
		$dirs['path']   = $dirs['basedir'] . '/sb-leaves';
		$dirs['url']    = $dirs['baseurl'] . '/sb-leaves';
		return $dirs;
	}

	private static function employee_names( array $ids ): array {
		$repo  = new EmployeeRepository();
		$names = [];
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id <= 0 ) {
				continue;
			}
			$emp = $repo->find( $id );
			if ( $emp ) {
				$names[ $id ] = (string) $emp['name'] . ' (' . (string) $emp['employee_code'] . ')';
			}
		}
		return $names;
	}

	private static function posted_datetime( string $key ): ?string {
		if ( ! isset( $_POST[ $key ] ) ) {
			return null;
		}
		$value = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
		if ( $value === '' ) {
			return null;
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value ) ) {
			return str_replace( 'T', ' ', $value ) . ':00';
		}
		return null;
	}

	private static function posted_redirect_context(): array {
		$context = [];
		if ( isset( $_POST['view'] ) ) {
			$view = sanitize_text_field( wp_unslash( $_POST['view'] ) );
			if ( in_array( $view, [ 'today', 'leaves', 'recap', 'barcode', 'report' ], true ) ) {
				$context['view'] = $view;
			}
		}
		if ( isset( $_POST['date'] ) ) {
			$date = sanitize_text_field( wp_unslash( $_POST['date'] ) );
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				$context['date'] = $date;
			}
		}
		return $context;
	}

	private static function redirect_with_notice( string $notice, array $extra = [], string $page = 'sb-attendance' ): void {
		wp_safe_redirect( add_query_arg( array_merge( [ 'page' => $page, 'notice' => $notice ], $extra ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function redirect_with_error( string $message, array $extra = [], string $page = 'sb-attendance' ): void {
		wp_safe_redirect( add_query_arg( array_merge( [ 'page' => $page, 'error' => $message ], $extra ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Redirect hasil scan: ke halaman front-end bila request datang
	 * dari sana (redirect_to tervalidasi), atau ke halaman wp-admin
	 * seperti semula bila tidak ada.
	 */
	private static function redirect_scan_outcome( string $kind, string $value, array $extra, string $page, ?string $frontend_url ): void {
		if ( $frontend_url !== null ) {
			$args = $kind === 'notice'
				? array_merge( [ 'notice' => $value ], $extra )
				: array_merge( [ 'error' => $value ], $extra );
			wp_safe_redirect( add_query_arg( $args, $frontend_url ) );
			exit;
		}
		if ( $kind === 'notice' ) {
			self::redirect_with_notice( $value, $extra, $page );
		} else {
			self::redirect_with_error( $value, $extra, $page );
		}
	}

	/**
	 * URL front-end dari POST yang tervalidasi sebagai URL internal,
	 * atau null bila request bukan dari front-end. Hanya URL yang
	 * berawalan home_url('/') yang diterima — URL luar ditolak dan
	 * alur kembali ke wp-admin seperti semula.
	 */
	private static function validated_frontend_redirect(): ?string {
		$url = isset( $_POST['redirect_to'] ) ? sanitize_text_field( wp_unslash( $_POST['redirect_to'] ) ) : '';
		if ( $url === '' ) {
			return null;
		}
		return str_starts_with( $url, home_url( '/' ) ) ? $url : null;
	}
}
