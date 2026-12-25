<?php
namespace SagaraBaja\Tests\Attendance;

use SagaraBaja\Modules\Attendance\Admin\AttendanceAdmin;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Attendance\Services\BarcodeService;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

/**
 * AuditSedangTema1Test — SEDANG Tema 1 audit menyeluruh Naufal
 * (0.17.29): titik absen hanya Owner, jeda minimum scan
 * masuk->pulang, absensi manual backdate wajib alasan, koreksi
 * jam absensi manajer beralasan + audit.
 */
class AuditSedangTema1Test {
	private AttendanceService $service;
	private EmployeeRepository $employees;
	private int $a = 0;
	private int $b = 0;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_options'] = [];
		unset( $GLOBALS['_mock_current_user_id'] );
		$this->service   = new AttendanceService();
		$this->employees = new EmployeeRepository();
		$this->a         = $this->employees->create( [ 'name' => 'Karyawan A', 'position' => 'Kenek', 'user_id' => 41 ] );
		$this->b         = $this->employees->create( [ 'name' => 'Karyawan B', 'position' => 'Driver' ] );
		( new BarcodeService() )->create( 'Toko Utama', 'SBTOKO-A1B2C3D4E5F60718' );

		try {
			$this->test_scan_ganda_tidak_langsung_pulang();
			$this->test_koreksi_jam_absensi();
			$this->test_titik_absen_hanya_owner();
			$this->test_manual_backdate_wajib_alasan();
			$this->test_tab_barcode_tidak_dibagikan();
		} finally {
			$GLOBALS['_mock_caps'] = [];
			$_GET = [];
			$_POST = [];
			unset( $GLOBALS['_mock_current_user_id'] );
		}
	}

	private function expectReject( callable $fn, string $needle, string $message ): void {
		try {
			$fn();
			assert( false, $message );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			assert( str_contains( $e->getMessage(), $needle ), $message . ' Pesan: ' . $e->getMessage() );
		}
	}

	public function test_scan_ganda_tidak_langsung_pulang(): void {
		$scan   = new ScanService();
		$result = $scan->scanCheckIn( $this->a, 'SBTOKO-A1B2C3D4E5F60718', 'dev-A', '2026-12-07 07:30:00' );
		assert( $result['action'] === 'check_in', 'Scan pertama harus check_in.' );

		$this->expectReject(
			fn() => $scan->scanCheckIn( $this->a, 'SBTOKO-A1B2C3D4E5F60718', 'dev-A', '2026-12-07 07:32:00' ),
			'jeda minimum',
			'Scan ganda 2 menit sesudah masuk tidak boleh jadi pulang.'
		);
		$row = $this->service->getDay( $this->a, '2026-12-07' );
		assert( $row !== null && empty( $row['check_out'] ), 'Jam pulang harus tetap kosong sesudah scan ganda ditolak.' );

		$out = $scan->scanCheckIn( $this->a, 'SBTOKO-A1B2C3D4E5F60718', 'dev-A', '2026-12-07 17:00:00' );
		assert( $out['action'] === 'check_out', 'Scan pulang sah sesudah jeda harus tetap jalan.' );
		echo "  [PASS] test_scan_ganda_tidak_langsung_pulang\n";
	}

	public function test_koreksi_jam_absensi(): void {
		$this->service->checkIn( $this->b, '2026-12-08 08:30:00', 'qr' );
		$row = $this->service->getDay( $this->b, '2026-12-08' );
		assert( ( $row['status'] ?? '' ) === 'late', 'Masuk 08:30 harus late sebelum koreksi.' );

		$this->expectReject(
			fn() => $this->service->correctAttendance( $this->b, '2026-12-08', '2026-12-08 07:55:00', '2026-12-08 17:00:00', '', 99 ),
			'Alasan koreksi',
			'Koreksi tanpa alasan harus ditolak.'
		);
		$this->expectReject(
			fn() => $this->service->correctAttendance( $this->b, '2026-12-08', '2026-12-08 07:55:00', '2026-12-08 07:00:00', 'Salah scan', 99 ),
			'setelah jam masuk',
			'Koreksi pulang sebelum masuk harus ditolak.'
		);
		// Manajer (aktor 41 tertaut Karyawan A) tidak mengoreksi diri.
		$this->expectReject(
			fn() => $this->service->correctAttendance( $this->a, '2026-12-07', '2026-12-07 07:25:00', '2026-12-07 17:00:00', 'Koreksi sendiri', 41 ),
			'sendiri',
			'Koreksi jam absensi sendiri harus ditolak.'
		);

		$result = $this->service->correctAttendance( $this->b, '2026-12-08', '2026-12-08 07:55:00', '2026-12-08 17:00:00', 'Scan masuk tercatat terlambat karena antre', 99 );
		assert( $result['old']['check_in'] === '2026-12-08 08:30:00', 'Nilai lama harus dikembalikan untuk audit.' );
		assert( $result['row']['check_in'] === '2026-12-08 07:55:00', 'Jam masuk koreksi harus tersimpan.' );
		assert( $result['row']['check_out'] === '2026-12-08 17:00:00', 'Jam pulang koreksi harus tersimpan.' );
		assert( ( $result['row']['status'] ?? '' ) === 'present', 'Status harus dihitung ulang jadi present.' );
		echo "  [PASS] test_koreksi_jam_absensi\n";
	}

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

	public function test_titik_absen_hanya_owner(): void {
		$_POST = [
			'barcode_id' => '0', 'name' => 'Barcode Baru', 'value' => 'SBTOKO-B2C3D4E5F6071829',
		];
		$_REQUEST['sb_barcode_save_nonce'] = wp_create_nonce( 'sb_barcode_save_action' );

		// Admin (kelola karyawan, tanpa pengaturan) ditolak.
		$GLOBALS['_mock_caps'] = array_fill_keys( [ 'sb_record_attendance', 'sb_manage_employees' ], true );
		$out = $this->callHandler( [ AttendanceAdmin::class, 'handle_barcode_save' ] );
		assert( isset( $out['die'] ), 'Admin tidak boleh mengubah barcode toko.' );
		assert( ( new BarcodeService() )->findByValue( 'SBTOKO-B2C3D4E5F6071829' ) === null, 'Barcode baru dari Admin tidak boleh tersimpan.' );

		// Owner (sb_manage_settings) boleh.
		$GLOBALS['_mock_caps'] = array_fill_keys( [ 'sb_record_attendance', 'sb_manage_employees', 'sb_manage_settings' ], true );
		$out = $this->callHandler( [ AttendanceAdmin::class, 'handle_barcode_save' ] );
		assert( isset( $out['redirect'] ) && str_contains( $out['redirect'], 'barcodesaved' ), 'Owner harus bisa menyimpan barcode toko. Didapat: ' . ( $out['redirect'] ?? $out['die'] ?? '' ) );
		assert( ( new BarcodeService() )->findByValue( 'SBTOKO-B2C3D4E5F6071829' ) !== null, 'Barcode baru dari Owner harus tersimpan.' );
		echo "  [PASS] test_titik_absen_hanya_owner\n";
	}

	public function test_manual_backdate_wajib_alasan(): void {
		global $wpdb;
		$GLOBALS['_mock_current_user_id'] = 99;
		$GLOBALS['_mock_caps']            = array_fill_keys( [ 'sb_record_attendance', 'sb_manage_employees' ], true );

		$_POST = [ 'employee_id' => $this->b, 'checkin_at' => '2026-12-06T07:30', 'manual_reason' => '' ];
		$_REQUEST['sb_attendance_checkin_nonce'] = wp_create_nonce( 'sb_attendance_checkin_action' );
		$out = $this->callHandler( [ AttendanceAdmin::class, 'handle_checkin' ] );
		assert( isset( $out['redirect'] ) && str_contains( urldecode( $out['redirect'] ), 'wajib disertai alasan' ), 'Backdate tanpa alasan harus ditolak berpesan. Didapat: ' . ( $out['redirect'] ?? '' ) );
		assert( $this->service->getDay( $this->b, '2026-12-06' ) === null, 'Backdate tanpa alasan tidak boleh tersimpan.' );

		$_POST['manual_reason'] = 'Karyawan lupa scan, disaksikan manajer';
		$out = $this->callHandler( [ AttendanceAdmin::class, 'handle_checkin' ] );
		assert( isset( $out['redirect'] ) && str_contains( $out['redirect'], 'checkedin' ), 'Backdate beralasan harus berhasil.' );
		$logs  = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}sb_audit_logs", ARRAY_A ) ?: [];
		$found = false;
		foreach ( $logs as $log ) {
			if ( ( $log['action'] ?? '' ) === 'attendance_checkin'
				&& str_contains( (string) ( $log['new_values'] ?? '' ), 'lupa scan' )
				&& str_contains( (string) ( $log['new_values'] ?? '' ), 'backdated' ) ) {
				$found = true;
			}
		}
		assert( $found, 'Backdate beralasan harus tercatat di audit log.' );
		echo "  [PASS] test_manual_backdate_wajib_alasan\n";
	}

	public function test_tab_barcode_tidak_dibagikan(): void {
		// Staf biasa membuka view=barcode: jatuh ke harian dan
		// nilai barcode tidak tampil.
		$GLOBALS['_mock_caps'] = array_fill_keys( [ 'sb_record_attendance' ], true );
		$_GET = [ 'view' => 'barcode', 'date' => '2026-12-07' ];
		ob_start();
		AttendanceAdmin::render_attendance_page();
		$html = (string) ob_get_clean();
		assert( ! str_contains( $html, 'SBTOKO-A1B2C3D4E5F60718' ), 'Nilai barcode tidak boleh tampil ke staf biasa.' );
		assert( ! str_contains( $html, 'view=barcode' ) && ! str_contains( $html, 'view%3Dbarcode' ), 'Tab Barcode tidak boleh tampil ke staf biasa.' );

		// Owner melihat tab + nilai.
		$GLOBALS['_mock_caps'] = array_fill_keys( [ 'sb_record_attendance', 'sb_manage_settings' ], true );
		ob_start();
		AttendanceAdmin::render_attendance_page();
		$html = (string) ob_get_clean();
		assert( str_contains( $html, 'SBTOKO-A1B2C3D4E5F60718' ), 'Owner harus tetap melihat nilai barcode.' );
		assert( str_contains( $html, 'Nama Barcode Toko' ) && str_contains( $html, 'name="value"' ), 'Form barcode Owner cukup nama dan nilai.' );
		assert( ! str_contains( $html, 'name="latitude"' ) && ! str_contains( $html, 'name="longitude"' ) && ! str_contains( $html, 'name="radius"' ), 'Form barcode tidak boleh punya field koordinat/radius.' );
		$_GET = [];
		echo "  [PASS] test_tab_barcode_tidak_dibagikan\n";
	}
}
