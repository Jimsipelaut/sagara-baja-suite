<?php
namespace SagaraBaja\Tests\Attendance;

use SagaraBaja\Modules\Attendance\Admin\AttendanceAdmin;
use SagaraBaja\Modules\Attendance\Frontend\ScanFrontend;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Attendance\Services\BarcodeService;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

/**
 * AttendanceAdminHandlerTest — pengetatan hak akses handler
 * AttendanceAdmin (0.17.6, temuan audit F1/F5/F3).
 *
 * Yang diuji: scan tanpa redirect_to sebagai non-manajer mengabaikan
 * employee_id POST (identitas selalu dari akun login); scan tanpa
 * redirect_to menolak akun belum tertaut; scan wp-admin oleh pemegang
 * MANAGE_EMPLOYEES atas nama karyawan lain tetap jalan; alur scan
 * front-end normal tetap jalan; check-in/out manual atas nama orang
 * lain ditolak untuk non-manajer (diri sendiri boleh, akun belum
 * tertaut ditolak, manajer boleh); ekspor CSV ditolak tanpa
 * sb_view_employees; pengajuan izin/cuti atas nama rekan ditolak
 * untuk non-manajer (diri sendiri boleh, manajer dan penyetuju
 * boleh).
 *
 * Jam buka mesin diubah ke 00:00 selama tes supaya alur scan tidak
 * bergantung pada jam dinding saat suite dijalankan (pola
 * BarcodeScanTest::test_open_time_setting), lalu dikembalikan.
 * Check-in/out manual memakai tanggal tetap 2026-12-10/11 supaya
 * tidak bentrok dengan baris scan "hari ini".
 */
class AttendanceAdminHandlerTest {
	private AttendanceService $service;
	private EmployeeRepository $employees;
	private int $linked_id = 0;
	private int $other_id = 0;
	private int $third_id = 0;

	public function __construct() {
	}

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_posts']    = [];
		$GLOBALS['_mock_post_seq'] = 100;
		$GLOBALS['_mock_options']  = [];
		$GLOBALS['_mock_filters']  = [];

		$this->service   = new AttendanceService();
		$this->employees = new EmployeeRepository();
		$this->linked_id = $this->employees->create( [ 'name' => 'Budi Santoso', 'position' => 'Kenek', 'user_id' => 1 ] );
		$this->other_id  = $this->employees->create( [ 'name' => 'Sari Wulandari', 'position' => 'Petugas Gudang' ] );
		$this->third_id  = $this->employees->create( [ 'name' => 'Agus Wijaya', 'position' => 'Driver' ] );
		( new BarcodeService() )->create( 'Toko Utama', 'BC-TOKO-01', -6.2, 106.8, 100 );

		update_option( 'sb_settings', [ 'sb_attendance_open_time' => '00:00' ] );

		$this->test_scan_tanpa_redirect_mengabaikan_employee_id_orang_lain();
		$this->test_scan_tanpa_redirect_menolak_akun_belum_tertaut();
		$this->test_scan_wp_admin_manajer_boleh_untuk_orang_lain();
		$this->test_scan_frontend_normal_tetap_jalan();
		$this->test_checkin_manual_untuk_orang_lain_ditolak();
		$this->test_checkin_manual_diri_sendiri_boleh();
		$this->test_checkout_manual_untuk_orang_lain_ditolak();
		$this->test_checkout_manual_diri_sendiri_boleh();
		$this->test_checkin_manual_manajer_untuk_orang_lain_boleh();
		$this->test_checkin_manual_akun_belum_tertaut_ditolak();
		$this->test_export_ditolak_tanpa_sb_view_employees();
		$this->test_izin_untuk_rekan_ditolak();
		$this->test_izin_diri_sendiri_boleh();
		$this->test_izin_manajer_untuk_orang_lain_boleh();
		$this->test_izin_penyetuju_untuk_orang_lain_boleh();

		update_option( 'sb_settings', [] );
	}

	private function resetRequest(): void {
		$_POST     = [];
		$_GET      = [];
		$_REQUEST  = [];
		$_FILES    = [];
		$_COOKIE   = [ ScanService::COOKIE_NAME => 'dev-test-token' ];
		$GLOBALS['_mock_caps']         = [];
		$GLOBALS['_mock_logged_in']    = false;
		$GLOBALS['_mock_redirect_url'] = null;
	}

	private function loginWithCaps( array $caps ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = array_fill_keys( $caps, true );
	}

	private function loginAsEmployee(): void {
		$this->loginWithCaps( [ 'sb_record_attendance' ] );
	}

	private function loginAsManager(): void {
		$this->loginWithCaps( [ 'sb_record_attendance', 'sb_manage_employees' ] );
	}

	private function redirect_params( string $url ): array {
		$params = [];
		$query  = parse_url( $url, PHP_URL_QUERY );
		if ( is_string( $query ) ) {
			parse_str( $query, $params );
		}
		return $params;
	}

	private function today(): string {
		return substr( (string) current_time( 'mysql' ), 0, 10 );
	}

	/**
	 * Jalankan satu handler admin-post; kembalikan ['redirect' => url]
	 * atau ['die' => pesan] (harness melempar untuk keduanya).
	 */
	private function callHandler( callable $handler ): array {
		try {
			$handler();
		} catch ( \SB_Test_Redirect_Exception $e ) {
			return [ 'redirect' => $e->url ];
		} catch ( \SB_Test_Wp_Die_Exception $e ) {
			return [ 'die' => $e->getMessage() ];
		}
		assert( false, 'Handler harus redirect atau wp_die.' );
		return [];
	}

	private function post_scan( array $overrides = [] ): array {
		$_POST = array_merge( [
			'barcode_value' => 'BC-TOKO-01',
			'latitude'      => '-6.2',
			'longitude'     => '106.8',
		], $overrides );
		$_REQUEST['sb_scan_attendance_nonce'] = wp_create_nonce( 'sb_scan_attendance_action' );
		return $this->callHandler( [ AttendanceAdmin::class, 'handle_scan' ] );
	}

	private function post_checkin( array $overrides = [] ): array {
		$_POST = array_merge( [ 'employee_id' => $this->linked_id ], $overrides );
		$_REQUEST['sb_attendance_checkin_nonce'] = wp_create_nonce( 'sb_attendance_checkin_action' );
		return $this->callHandler( [ AttendanceAdmin::class, 'handle_checkin' ] );
	}

	private function post_checkout( array $overrides = [] ): array {
		$_POST = array_merge( [ 'employee_id' => $this->linked_id ], $overrides );
		$_REQUEST['sb_attendance_checkout_nonce'] = wp_create_nonce( 'sb_attendance_checkout_action' );
		return $this->callHandler( [ AttendanceAdmin::class, 'handle_checkout' ] );
	}

	private function post_leave( array $overrides = [] ): array {
		$_POST = array_merge( [
			'employee_id' => $this->linked_id,
			'type'        => 'izin',
			'start_date'  => '2026-12-16',
			'end_date'    => '2026-12-16',
			'reason'      => 'Keperluan keluarga',
		], $overrides );
		$_REQUEST['sb_leave_save_nonce'] = wp_create_nonce( 'sb_leave_save_action' );
		return $this->callHandler( [ AttendanceAdmin::class, 'handle_leave_save' ] );
	}

	public function test_scan_tanpa_redirect_mengabaikan_employee_id_orang_lain(): void {
		// F1: POST tanpa redirect_to sebagai non-manajer dengan
		// employee_id Sari — scan harus tercatat untuk Budi (akun
		// login), bukan Sari; redirect kembali ke wp-admin.
		$this->resetRequest();
		$this->loginAsEmployee();
		$out = $this->post_scan( [ 'employee_id' => $this->other_id ] );
		assert( isset( $out['redirect'] ), 'Scan harus redirect, bukan wp_die.' );
		$params = $this->redirect_params( $out['redirect'] );
		assert( str_contains( $out['redirect'], 'sb-scan-absensi' ), 'Scan tanpa redirect_to harus kembali ke wp-admin. Didapat: ' . $out['redirect'] );
		assert( ( $params['notice'] ?? '' ) === 'scanin', 'Scan masuk harus notice=scanin. Didapat: ' . $out['redirect'] );

		$mine = $this->service->getDay( $this->linked_id, $this->today() );
		assert( $mine !== null && ! empty( $mine['check_in'] ), 'Absen masuk harus tercatat untuk Budi (pemilik akun login).' );
		assert( $this->service->getDay( $this->other_id, $this->today() ) === null, 'Sari tidak boleh punya absen dari scan ini.' );
		echo "  [PASS] test_scan_tanpa_redirect_mengabaikan_employee_id_orang_lain\n";
	}

	public function test_scan_tanpa_redirect_menolak_akun_belum_tertaut(): void {
		$this->employees->update( $this->linked_id, [ 'user_id' => null ] );

		$this->resetRequest();
		$this->loginAsEmployee();
		$out = $this->post_scan( [ 'employee_id' => $this->other_id ] );
		assert( isset( $out['redirect'] ), 'Penolakan akun belum tertaut harus redirect, bukan wp_die.' );
		$params = $this->redirect_params( $out['redirect'] );
		assert( str_contains( $out['redirect'], 'sb-scan-absensi' ), 'Penolakan harus kembali ke wp-admin. Didapat: ' . $out['redirect'] );
		assert( str_contains( (string) ( $params['error'] ?? '' ), 'ditautkan' ), 'Pesan penolakan harus menyebut akun belum ditautkan. Didapat: ' . $out['redirect'] );
		assert( $this->service->getDay( $this->other_id, $this->today() ) === null, 'Sari tetap tidak boleh punya absen dari scan yang ditolak.' );

		$this->employees->update( $this->linked_id, [ 'user_id' => 1 ] );
		echo "  [PASS] test_scan_tanpa_redirect_menolak_akun_belum_tertaut\n";
	}

	public function test_scan_wp_admin_manajer_boleh_untuk_orang_lain(): void {
		// F1 cabang wp-admin: pemegang MANAGE_EMPLOYEES boleh scan
		// atas nama karyawan lain lewat POST employee_id.
		$this->resetRequest();
		$this->loginAsManager();
		$out = $this->post_scan( [ 'employee_id' => $this->other_id ] );
		assert( isset( $out['redirect'] ), 'Scan manajer harus redirect, bukan wp_die.' );
		$params = $this->redirect_params( $out['redirect'] );
		assert( str_contains( $out['redirect'], 'sb-scan-absensi' ), 'Scan manajer harus kembali ke wp-admin. Didapat: ' . $out['redirect'] );
		assert( ( $params['notice'] ?? '' ) === 'scanin', 'Scan masuk Sari harus notice=scanin. Didapat: ' . $out['redirect'] );

		$sari = $this->service->getDay( $this->other_id, $this->today() );
		assert( $sari !== null && ! empty( $sari['check_in'] ), 'Absen masuk harus tercatat untuk Sari (yang discan manajer).' );
		echo "  [PASS] test_scan_wp_admin_manajer_boleh_untuk_orang_lain\n";
	}

	public function test_scan_frontend_normal_tetap_jalan(): void {
		// F1 (b): alur scan front-end normal — akun 1 sementara
		// ditautkan ke Agus (belum absen hari ini), redirect_to ke
		// /scan-absensi/, scan masuk berhasil dan kembali ke sana.
		$this->employees->update( $this->linked_id, [ 'user_id' => null ] );
		$this->employees->update( $this->third_id, [ 'user_id' => 1 ] );

		$this->resetRequest();
		$this->loginAsEmployee();
		$out = $this->post_scan( [ 'redirect_to' => ScanFrontend::page_url() ] );
		assert( isset( $out['redirect'] ), 'Scan front-end harus redirect, bukan wp_die.' );
		$params = $this->redirect_params( $out['redirect'] );
		assert( str_starts_with( $out['redirect'], ScanFrontend::page_url() ), 'Redirect setelah scan harus kembali ke halaman front-end. Didapat: ' . $out['redirect'] );
		assert( ( $params['notice'] ?? '' ) === 'scanin', 'Scan masuk Agus harus notice=scanin. Didapat: ' . $out['redirect'] );

		$agus = $this->service->getDay( $this->third_id, $this->today() );
		assert( $agus !== null && ! empty( $agus['check_in'] ), 'Absen masuk Agus harus tercatat hari ini.' );

		$this->employees->update( $this->third_id, [ 'user_id' => null ] );
		$this->employees->update( $this->linked_id, [ 'user_id' => 1 ] );
		echo "  [PASS] test_scan_frontend_normal_tetap_jalan\n";
	}

	public function test_checkin_manual_untuk_orang_lain_ditolak(): void {
		// F5: non-manajer check-in manual atas nama Sari ditolak.
		$this->resetRequest();
		$this->loginAsEmployee();
		$out = $this->post_checkin( [ 'employee_id' => $this->other_id, 'checkin_at' => '2026-12-10T07:30' ] );
		assert( isset( $out['redirect'] ), 'Penolakan harus redirect dengan pesan error, bukan wp_die.' );
		$params = $this->redirect_params( $out['redirect'] );
		assert( str_contains( (string) ( $params['error'] ?? '' ), 'diri sendiri' ), 'Pesan penolakan harus menyebut hanya untuk diri sendiri. Didapat: ' . $out['redirect'] );
		assert( $this->service->getDay( $this->other_id, '2026-12-10' ) === null, 'Sari tidak boleh punya baris absen 2026-12-10 dari percobaan ini.' );
		echo "  [PASS] test_checkin_manual_untuk_orang_lain_ditolak\n";
	}

	public function test_checkin_manual_diri_sendiri_boleh(): void {
		$this->resetRequest();
		$this->loginAsEmployee();
		$out = $this->post_checkin( [ 'checkin_at' => '2026-12-10T07:30' ] );
		assert( isset( $out['redirect'] ), 'Check-in diri sendiri harus redirect, bukan wp_die.' );
		$params = $this->redirect_params( $out['redirect'] );
		assert( ( $params['notice'] ?? '' ) === 'checkedin', 'Check-in harus notice=checkedin. Didapat: ' . $out['redirect'] );

		$day = $this->service->getDay( $this->linked_id, '2026-12-10' );
		assert( $day !== null && $day['check_in'] === '2026-12-10 07:30:00', 'Jam masuk Budi 2026-12-10 harus tersimpan.' );
		assert( $day['method'] === 'manual', "Method harus 'manual'." );
		echo "  [PASS] test_checkin_manual_diri_sendiri_boleh\n";
	}

	public function test_checkout_manual_untuk_orang_lain_ditolak(): void {
		// F5: non-manajer check-out manual atas nama Sari ditolak.
		$this->resetRequest();
		$this->loginAsEmployee();
		$out = $this->post_checkout( [ 'employee_id' => $this->other_id, 'checkout_at' => '2026-12-10T17:00' ] );
		assert( isset( $out['redirect'] ), 'Penolakan harus redirect dengan pesan error, bukan wp_die.' );
		$params = $this->redirect_params( $out['redirect'] );
		assert( str_contains( (string) ( $params['error'] ?? '' ), 'diri sendiri' ), 'Pesan penolakan harus menyebut hanya untuk diri sendiri. Didapat: ' . $out['redirect'] );
		assert( $this->service->getDay( $this->other_id, '2026-12-10' ) === null, 'Sari tidak boleh punya baris absen 2026-12-10 dari percobaan ini.' );
		echo "  [PASS] test_checkout_manual_untuk_orang_lain_ditolak\n";
	}

	public function test_checkout_manual_diri_sendiri_boleh(): void {
		$this->resetRequest();
		$this->loginAsEmployee();
		$out = $this->post_checkout( [ 'checkout_at' => '2026-12-10T17:00' ] );
		assert( isset( $out['redirect'] ), 'Check-out diri sendiri harus redirect, bukan wp_die.' );
		$params = $this->redirect_params( $out['redirect'] );
		assert( ( $params['notice'] ?? '' ) === 'checkedout', 'Check-out harus notice=checkedout. Didapat: ' . $out['redirect'] );

		$day = $this->service->getDay( $this->linked_id, '2026-12-10' );
		assert( $day !== null && $day['check_out'] === '2026-12-10 17:00:00', 'Jam pulang Budi 2026-12-10 harus tersimpan.' );
		echo "  [PASS] test_checkout_manual_diri_sendiri_boleh\n";
	}

	public function test_checkin_manual_manajer_untuk_orang_lain_boleh(): void {
		$this->resetRequest();
		$this->loginAsManager();
		$out = $this->post_checkin( [ 'employee_id' => $this->other_id, 'checkin_at' => '2026-12-11T07:30' ] );
		assert( isset( $out['redirect'] ), 'Check-in manajer harus redirect, bukan wp_die.' );
		$params = $this->redirect_params( $out['redirect'] );
		assert( ( $params['notice'] ?? '' ) === 'checkedin', 'Check-in Sari oleh manajer harus notice=checkedin. Didapat: ' . $out['redirect'] );

		$day = $this->service->getDay( $this->other_id, '2026-12-11' );
		assert( $day !== null && $day['check_in'] === '2026-12-11 07:30:00', 'Jam masuk Sari 2026-12-11 harus tersimpan.' );
		echo "  [PASS] test_checkin_manual_manajer_untuk_orang_lain_boleh\n";
	}

	public function test_checkin_manual_akun_belum_tertaut_ditolak(): void {
		$this->employees->update( $this->linked_id, [ 'user_id' => null ] );

		$this->resetRequest();
		$this->loginAsEmployee();
		$out = $this->post_checkin( [ 'checkin_at' => '2026-12-10T07:30' ] );
		assert( isset( $out['redirect'] ), 'Penolakan akun belum tertaut harus redirect, bukan wp_die.' );
		$params = $this->redirect_params( $out['redirect'] );
		assert( str_contains( (string) ( $params['error'] ?? '' ), 'ditautkan' ), 'Pesan penolakan harus menyebut akun belum ditautkan. Didapat: ' . $out['redirect'] );

		$this->employees->update( $this->linked_id, [ 'user_id' => 1 ] );
		echo "  [PASS] test_checkin_manual_akun_belum_tertaut_ditolak\n";
	}

	public function test_export_ditolak_tanpa_sb_view_employees(): void {
		// F5: ekspor CSV absensi seluruh karyawan kini memakai
		// sb_view_employees — pemegang sb_record_attendance saja
		// (kasir/gudang/karyawan/marketing) harus ditolak wp_die.
		$this->resetRequest();
		$this->loginAsEmployee();
		$_POST = [];
		$_REQUEST['sb_attendance_export_nonce'] = wp_create_nonce( 'sb_attendance_export_action' );
		$out = $this->callHandler( [ AttendanceAdmin::class, 'handle_export' ] );
		assert( isset( $out['die'] ), 'Ekspor tanpa sb_view_employees harus wp_die, bukan redirect.' );
		assert( str_contains( (string) $out['die'], 'wewenang' ), 'Pesan wp_die harus menyebut wewenang. Didapat: ' . ( $out['die'] ?? '' ) );
		echo "  [PASS] test_export_ditolak_tanpa_sb_view_employees\n";
	}

	public function test_izin_untuk_rekan_ditolak(): void {
		// F3: pegawai mengajukan izin untuk Sari ditolak.
		$this->resetRequest();
		$this->loginAsEmployee();
		$out = $this->post_leave( [ 'employee_id' => $this->other_id, 'start_date' => '2026-12-14', 'end_date' => '2026-12-15' ] );
		assert( isset( $out['redirect'] ), 'Penolakan harus redirect dengan pesan error, bukan wp_die.' );
		$params = $this->redirect_params( $out['redirect'] );
		assert( str_contains( (string) ( $params['error'] ?? '' ), 'diri sendiri' ), 'Pesan penolakan harus menyebut hanya untuk diri sendiri. Didapat: ' . $out['redirect'] );
		assert( $this->service->getDay( $this->other_id, '2026-12-14' ) === null, 'Sari tidak boleh punya baris izin 2026-12-14 dari percobaan ini.' );
		assert( $this->service->getDay( $this->other_id, '2026-12-15' ) === null, 'Sari tidak boleh punya baris izin 2026-12-15 dari percobaan ini.' );
		echo "  [PASS] test_izin_untuk_rekan_ditolak\n";
	}

	public function test_izin_diri_sendiri_boleh(): void {
		$this->resetRequest();
		$this->loginAsEmployee();
		$out = $this->post_leave();
		assert( isset( $out['redirect'] ), 'Pengajuan izin diri sendiri harus redirect, bukan wp_die.' );
		$params = $this->redirect_params( $out['redirect'] );
		assert( ( $params['notice'] ?? '' ) === 'leavesaved', 'Pengajuan izin harus notice=leavesaved. Didapat: ' . $out['redirect'] );

		$day = $this->service->getDay( $this->linked_id, '2026-12-16' );
		assert( $day !== null && $day['status'] === 'pending_excused', 'Izin Budi 2026-12-16 harus pending_excused.' );
		echo "  [PASS] test_izin_diri_sendiri_boleh\n";
	}

	public function test_izin_manajer_untuk_orang_lain_boleh(): void {
		$this->resetRequest();
		$this->loginAsManager();
		$out = $this->post_leave( [ 'employee_id' => $this->other_id, 'start_date' => '2026-12-17', 'end_date' => '2026-12-17' ] );
		assert( isset( $out['redirect'] ), 'Pengajuan manajer harus redirect, bukan wp_die.' );
		$params = $this->redirect_params( $out['redirect'] );
		assert( ( $params['notice'] ?? '' ) === 'leavesaved', 'Pengajuan izin Sari oleh manajer harus notice=leavesaved. Didapat: ' . $out['redirect'] );

		$day = $this->service->getDay( $this->other_id, '2026-12-17' );
		assert( $day !== null && $day['status'] === 'pending_excused', 'Izin Sari 2026-12-17 harus pending_excused.' );
		echo "  [PASS] test_izin_manajer_untuk_orang_lain_boleh\n";
	}

	public function test_izin_penyetuju_untuk_orang_lain_boleh(): void {
		// F3: pemegang APPROVE_LEAVE tanpa MANAGE_EMPLOYEES juga
		// boleh mengajukan izin atas nama karyawan lain.
		$this->resetRequest();
		$this->loginWithCaps( [ 'sb_record_attendance', 'sb_approve_leave' ] );
		$out = $this->post_leave( [ 'employee_id' => $this->third_id, 'start_date' => '2026-12-18', 'end_date' => '2026-12-18' ] );
		assert( isset( $out['redirect'] ), 'Pengajuan penyetuju harus redirect, bukan wp_die.' );
		$params = $this->redirect_params( $out['redirect'] );
		assert( ( $params['notice'] ?? '' ) === 'leavesaved', 'Pengajuan izin Agus oleh penyetuju harus notice=leavesaved. Didapat: ' . $out['redirect'] );

		$day = $this->service->getDay( $this->third_id, '2026-12-18' );
		assert( $day !== null && $day['status'] === 'pending_excused', 'Izin Agus 2026-12-18 harus pending_excused.' );
		echo "  [PASS] test_izin_penyetuju_untuk_orang_lain_boleh\n";
	}
}
