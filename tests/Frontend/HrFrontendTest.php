<?php
namespace SagaraBaja\Tests\Frontend;

use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Hr\Frontend\HrFrontend;

/**
 * HrFrontendTest — halaman Karyawan & Absensi front-end (Fase 2, 0.10.0).
 *
 * Data dibangun lewat repository/service asli. Yang diuji: tamu →
 * ajakan login; tanpa cap → ditolak; daftar karyawan untuk
 * sb_view_employees; rekap absensi + daftar izin untuk
 * sb_record_attendance; tombol keputusan hanya untuk sb_approve_leave;
 * alur kritis handler (decideLeave lewat AttendanceService) mengubah
 * status pengajuan; tautan scan menunjuk halaman Scan Absensi
 * front-end (/scan-absensi/); pembuatan halaman /karyawan/ idempoten;
 * hook terdaftar.
 */
class HrFrontendTest {

	private int $employee_id = 0;
	private int $leave_id = 0;

	public function run(): void {
		$this->setupData();
		$this->test_guest_sees_login_invitation();
		$this->test_no_cap_access_denied();
		$this->test_employee_list_for_view_cap();
		$this->test_recap_and_leaves_for_attendance_cap();
		$this->test_decide_buttons_only_for_approve_cap();
		$this->test_leave_decision_flow();
		$this->test_register_hooks();
		$this->test_ensure_page_idempotent();
	}

	private function resetState(): void {
		$GLOBALS['_mock_caps']      = [];
		$GLOBALS['_mock_logged_in'] = false;
		unset( $_GET['month'], $_GET['s'] );
	}

	private function loginWithCaps( array $caps ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = array_fill_keys( $caps, true );
	}

	private function setupData(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_posts']    = [];
		$GLOBALS['_mock_post_seq'] = 100;
		$GLOBALS['_mock_options']  = [];
		$GLOBALS['_mock_filters']  = [];
		$this->resetState();

		$repo = new EmployeeRepository();
		$this->employee_id = $repo->create( [ 'name' => 'Budi Santoso', 'position' => 'Kasir', 'base_salary' => 3000000 ] );
		$repo->create( [ 'name' => 'Sari Wulandari', 'position' => 'Petugas Gudang', 'base_salary' => 2500000 ] );

		$service = new AttendanceService();
		$today   = date( 'Y-m-d' );
		$service->checkIn( $this->employee_id, $today . ' 07:55:00', 'manual' );
		$this->leave_id = $service->recordLeave(
			$this->employee_id,
			'izin',
			date( 'Y-m-d', strtotime( '+7 days' ) ),
			date( 'Y-m-d', strtotime( '+7 days' ) ),
			'Urusan keluarga'
		);
	}

	private function test_guest_sees_login_invitation(): void {
		$GLOBALS['_mock_logged_in'] = false;
		$html = HrFrontend::render_shortcode();
		assert( str_contains( $html, 'Masuk (Login)' ), 'Tamu harus melihat ajakan login di halaman karyawan.' );
		assert( ! str_contains( $html, 'Budi Santoso' ), 'Tamu tidak boleh melihat data karyawan.' );
		echo "  [PASS] test_guest_sees_login_invitation\n";
	}

	private function test_no_cap_access_denied(): void {
		$this->loginWithCaps( [ 'sb_view_sales' ] );
		$html = HrFrontend::render_shortcode();
		assert( str_contains( $html, 'Akses Ditolak' ), 'User tanpa cap karyawan/absensi harus ditolak.' );
		assert( ! str_contains( $html, 'Budi Santoso' ), 'User tanpa cap tidak boleh melihat karyawan.' );
		echo "  [PASS] test_no_cap_access_denied\n";
	}

	private function test_employee_list_for_view_cap(): void {
		$this->loginWithCaps( [ 'sb_view_employees' ] );
		$list = HrFrontend::list_employees();
		assert( count( $list ) === 2, 'Daftar karyawan harus memuat 2 karyawan uji.' );

		$html = HrFrontend::render_shortcode();
		assert( str_contains( $html, 'Budi Santoso' ) && str_contains( $html, 'Sari Wulandari' ), 'Daftar harus memuat nama karyawan.' );
		assert( str_contains( $html, 'Daftar Karyawan' ), 'Seksi daftar karyawan harus tampil.' );
		// Tanpa sb_record_attendance, seksi absensi tidak tampil.
		assert( ! str_contains( $html, 'Rekap Absensi Bulanan' ), 'Tanpa sb_record_attendance rekap TIDAK boleh tampil.' );
		echo "  [PASS] test_employee_list_for_view_cap\n";
	}

	private function test_recap_and_leaves_for_attendance_cap(): void {
		$this->loginWithCaps( [ 'sb_record_attendance' ] );
		$recap = HrFrontend::monthly_recap( (int) date( 'Y' ), (int) date( 'm' ) );
		$mine  = null;
		foreach ( $recap as $row ) {
			if ( (int) $row['employee_id'] === $this->employee_id ) {
				$mine = $row;
				break;
			}
		}
		assert( $mine !== null && (int) $mine['hadir'] === 1, 'Rekap harus mencatat 1 kehadiran Budi bulan ini.' );

		$html = HrFrontend::render_shortcode();
		assert( str_contains( $html, 'Rekap Absensi Bulanan' ), 'Seksi rekap harus tampil untuk sb_record_attendance.' );
		assert( str_contains( $html, 'Pengajuan Izin &amp; Cuti' ) || str_contains( $html, 'Pengajuan Izin & Cuti' ), 'Seksi izin/cuti harus tampil.' );
		assert( str_contains( $html, 'Urusan keluarga' ), 'Daftar izin harus memuat pengajuan uji.' );
		assert( str_contains( $html, '/scan-absensi/' ), 'Tautan harus menunjuk halaman Scan Absensi front-end (/scan-absensi/).' );
		// Tanpa sb_view_employees, daftar karyawan tidak tampil.
		assert( ! str_contains( $html, 'Daftar Karyawan' ), 'Tanpa sb_view_employees daftar karyawan TIDAK boleh tampil.' );
		echo "  [PASS] test_recap_and_leaves_for_attendance_cap\n";
	}

	private function test_decide_buttons_only_for_approve_cap(): void {
		$this->loginWithCaps( [ 'sb_record_attendance' ] );
		$html = HrFrontend::render_shortcode();
		assert( ! str_contains( $html, 'sb_fe_leave_decide' ), 'Tanpa sb_approve_leave tombol keputusan TIDAK boleh tampil.' );

		$this->loginWithCaps( [ 'sb_record_attendance', 'sb_approve_leave' ] );
		$html = HrFrontend::render_shortcode();
		assert( str_contains( $html, 'sb_fe_leave_decide' ), 'Pemegang sb_approve_leave harus melihat tombol keputusan front-end.' );
		assert( str_contains( $html, 'Setujui' ) && str_contains( $html, 'Tolak' ), 'Tombol Setujui/Tolak harus tampil untuk pengajuan menunggu.' );
		echo "  [PASS] test_decide_buttons_only_for_approve_cap\n";
	}

	private function test_leave_decision_flow(): void {
		// Alur yang sama dengan HrFrontend::handleLeaveDecide.
		$service = new AttendanceService();
		$service->decideLeave( $this->leave_id, 'disetujui', 1 );
		$leave = $service->findLeave( $this->leave_id );
		assert( $leave !== null && $leave['status'] === 'disetujui', 'Pengajuan harus berstatus disetujui setelah diputuskan.' );

		$this->loginWithCaps( [ 'sb_record_attendance', 'sb_approve_leave' ] );
		$html = HrFrontend::render_shortcode();
		assert( ! str_contains( $html, 'sb_fe_leave_decide' ), 'Pengajuan yang sudah diputuskan tidak boleh menampilkan tombol lagi.' );
		echo "  [PASS] test_leave_decision_flow\n";
	}

	private function test_register_hooks(): void {
		$GLOBALS['_mock_hooks'] = [];
		HrFrontend::register();
		$tags = array_map( static fn( $h ) => $h[0] . ':' . $h[1], $GLOBALS['_mock_hooks'] );
		assert( in_array( 'shortcode:sb_hr', $tags, true ), 'Shortcode [sb_hr] harus terdaftar.' );
		assert( in_array( 'action:admin_post_sb_fe_leave_decide', $tags, true ), 'Handler keputusan izin front-end harus terdaftar.' );
		echo "  [PASS] test_register_hooks\n";
	}

	private function test_ensure_page_idempotent(): void {
		$first  = HrFrontend::ensure_page();
		$second = HrFrontend::ensure_page();
		assert( $first > 0 && $first === $second, 'ensure_page karyawan harus idempoten.' );
		assert( (int) get_option( HrFrontend::PAGE_OPTION ) === $first, 'Page id karyawan harus tersimpan di option.' );
		assert( str_contains( HrFrontend::page_url(), '/karyawan/' ), 'URL karyawan harus /karyawan/.' );
		assert( $GLOBALS['_mock_posts'][ $first ]['post_content'] === '[sb_hr]', 'Konten halaman harus shortcode [sb_hr].' );
		echo "  [PASS] test_ensure_page_idempotent\n";
	}
}
