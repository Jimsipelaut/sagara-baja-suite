<?php
namespace SagaraBaja\Tests\Frontend;

use SagaraBaja\Modules\Attendance\Admin\AttendanceAdmin;
use SagaraBaja\Modules\Attendance\Frontend\ScanFrontend;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Attendance\Services\BarcodeService;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

/**
 * ScanFrontendTest — halaman Scan Absensi front-end (0.13.0).
 *
 * Yang diuji: tamu → ajakan login; akun tanpa cap → ditolak; akun
 * belum ditautkan → pesan tautan; akun tertaut → form scan (tanpa
 * dropdown karyawan); identitas dari login (helper
 * employee_for_current_user); alur scan lewat handler admin-post
 * yang sudah ada — check-in lalu check-out, redirect kembali ke
 * /scan-absensi/; employee_id yang dikirim POST diabaikan (scan
 * tercatat untuk pegawai yang login, bukan yang dikirim); akun
 * belum ditautkan ditolak; redirect_to luar ditolak dan alur
 * kembali ke wp-admin seperti semula (identitas tetap dari akun
 * login, bukan dari POST); pembuatan halaman idempoten.
 *
 * Jam buka mesin diubah ke 00:00 selama tes supaya alur scan tidak
 * bergantung pada jam dinding saat suite dijalankan (pola
 * BarcodeScanTest::test_open_time_setting), lalu dikembalikan.
 */
class ScanFrontendTest {
	private EmployeeRepository $employees;
	private BarcodeService $barcodes;
	private int $linked_id = 0;
	private int $other_id = 0;
	private int $third_id = 0;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_posts']    = [];
		$GLOBALS['_mock_post_seq'] = 100;
		$GLOBALS['_mock_options']  = [];
		$GLOBALS['_mock_filters']  = [];

		$this->employees = new EmployeeRepository();
		$this->barcodes  = new BarcodeService();
		$this->linked_id = $this->employees->create( [ 'name' => 'Budi Santoso', 'position' => 'Kenek', 'user_id' => 1 ] );
		$this->other_id  = $this->employees->create( [ 'name' => 'Sari Wulandari', 'position' => 'Petugas Gudang' ] );
		$this->third_id  = $this->employees->create( [ 'name' => 'Agus Wijaya', 'position' => 'Driver' ] );
		$this->barcodes->create( 'Toko Utama', 'SBTOKO-9F3A7C1E8B2D4056' );

		// Jam buka 00:00 supaya scan tidak bergantung jam dinding.
		update_option( 'sb_settings', [ 'sb_attendance_open_time' => '00:00' ] );

		$this->test_guest_sees_login_invitation();
		$this->test_no_cap_access_denied();
		$this->test_employee_for_current_user();
		$this->test_linked_employee_sees_scan_form();
		$this->test_unlinked_user_sees_link_message();
		$this->test_scan_checkin_via_handler_redirects_to_frontend();
		$this->test_scan_checkout_second_scan();
		$this->test_frontend_scan_ignores_posted_employee_id();
		$this->test_frontend_scan_rejects_unlinked_user();
		$this->test_external_redirect_to_ignored();
		$this->test_register_hooks();
		$this->test_ensure_page_idempotent();
		$this->test_logo_shown_in_scan_and_login_views();

		update_option( 'sb_settings', [] );
	}

	private function resetRequest(): void {
		$_POST     = [];
		$_GET      = [];
		$_REQUEST  = [];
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

	private function redirect_params( string $url ): array {
		$params = [];
		$query  = parse_url( $url, PHP_URL_QUERY );
		if ( is_string( $query ) ) {
			parse_str( $query, $params );
		}
		return $params;
	}

	private function post_scan( array $overrides = [] ): string {
		$_POST = array_merge( [
			'barcode_value' => 'SBTOKO-9F3A7C1E8B2D4056',
			'redirect_to'   => ScanFrontend::page_url(),
		], $overrides );
		$_REQUEST['sb_scan_attendance_nonce'] = wp_create_nonce( 'sb_scan_attendance_action' );
		try {
			AttendanceAdmin::handle_scan();
		} catch ( \SB_Test_Redirect_Exception $e ) {
			return $e->url;
		}
		assert( false, 'Handler scan harus redirect (wp_safe_redirect).' );
		return '';
	}

	private function today(): string {
		return substr( (string) current_time( 'mysql' ), 0, 10 );
	}

	public function test_guest_sees_login_invitation(): void {
		$this->resetRequest();
		$html = ScanFrontend::render_shortcode();
		assert( str_contains( $html, 'Masuk (Login)' ), 'Tamu harus melihat ajakan login di halaman scan.' );
		assert( ! str_contains( $html, 'Nilai Barcode' ), 'Tamu tidak boleh melihat form scan.' );
		echo "  [PASS] test_guest_sees_login_invitation\n";
	}

	public function test_no_cap_access_denied(): void {
		$this->resetRequest();
		$this->loginWithCaps( [ 'sb_view_sales' ] );
		$html = ScanFrontend::render_shortcode();
		assert( str_contains( $html, 'Akses Ditolak' ), 'User tanpa sb_record_attendance harus ditolak di halaman scan.' );
		assert( ! str_contains( $html, 'Nilai Barcode' ), 'User tanpa cap tidak boleh melihat form scan.' );
		echo "  [PASS] test_no_cap_access_denied\n";
	}

	public function test_employee_for_current_user(): void {
		$this->resetRequest();
		$this->loginAsEmployee();
		$employee = ScanFrontend::employee_for_current_user();
		assert( $employee !== null && (int) $employee['id'] === $this->linked_id, 'Akun 1 (mock get_current_user_id) harus terpetakan ke Budi Santoso.' );

		$this->employees->update( $this->linked_id, [ 'user_id' => null ] );
		assert( ScanFrontend::employee_for_current_user() === null, 'Akun yang dilepas tautannya harus mengembalikan null.' );
		$this->employees->update( $this->linked_id, [ 'user_id' => 1 ] );
		assert( ScanFrontend::employee_for_current_user() !== null, 'Tautan yang dipasang lagi harus ditemukan.' );
		echo "  [PASS] test_employee_for_current_user\n";
	}

	public function test_linked_employee_sees_scan_form(): void {
		$this->resetRequest();
		$this->loginAsEmployee();
		$html = ScanFrontend::render_shortcode();
		assert( str_contains( $html, 'Budi Santoso' ), 'Form harus menampilkan nama pegawai yang login.' );
		assert( str_contains( $html, 'Nilai Barcode' ), 'Form scan harus tampil untuk pegawai tertaut.' );
		assert( ! str_contains( $html, 'Ambil GPS' ) && ! str_contains( $html, 'geolocation' ) && ! str_contains( $html, 'name="latitude"' ) && ! str_contains( $html, 'name="longitude"' ), 'Form scan mandiri tidak boleh meminta koordinat.' );
		assert( str_contains( $html, 'scan barcode toko' ), 'Form harus menjelaskan scan barcode toko untuk diri sendiri.' );
		assert( str_contains( $html, 'sb_scan_attendance' ), 'Form harus memakai handler sb_scan_attendance.' );
		assert( str_contains( $html, 'redirect_to' ), 'Form harus membawa redirect_to ke halaman front-end.' );
		assert( ! str_contains( $html, '<select' ), 'Form scan front-end TIDAK boleh punya dropdown pilih karyawan.' );
		assert( ! str_contains( $html, 'sb-scan-absensi' ), 'Halaman front-end tidak boleh menaut ke wp-admin.' );
		echo "  [PASS] test_linked_employee_sees_scan_form\n";
	}

	public function test_logo_shown_in_scan_and_login_views(): void {
		// Default: logo bawaan tampil di form scan + ajakan login.
		$this->resetRequest();
		$this->loginAsEmployee();
		$html = ScanFrontend::render_shortcode();
		assert( str_contains( $html, '<img' ) && str_contains( $html, 'assets/images/logo.png' ), 'Form scan harus memuat logo bawaan.' );

		$this->resetRequest();
		$html_guest = ScanFrontend::render_shortcode();
		assert( str_contains( $html_guest, '<img' ) && str_contains( $html_guest, 'assets/images/logo.png' ), 'Ajakan login scan harus memuat logo bawaan.' );

		// Logo dikosongkan: tidak ada gambar di form scan.
		update_option( 'sb_settings', [ 'sb_attendance_open_time' => '00:00', 'store_logo' => '' ] );
		$this->resetRequest();
		$this->loginAsEmployee();
		assert( ! str_contains( ScanFrontend::render_shortcode(), '<img' ), 'Tanpa store_logo, form scan tidak boleh memuat gambar.' );

		update_option( 'sb_settings', [ 'sb_attendance_open_time' => '00:00' ] );
		echo "  [PASS] test_logo_shown_in_scan_and_login_views\n";
	}

	public function test_unlinked_user_sees_link_message(): void {
		$this->resetRequest();
		$this->loginAsEmployee();
		$this->employees->update( $this->linked_id, [ 'user_id' => null ] );
		$html = ScanFrontend::render_shortcode();
		assert( str_contains( $html, 'Belum Ditautkan' ), 'Akun belum ditautkan harus melihat pesan tautan.' );
		assert( ! str_contains( $html, 'Nilai Barcode' ), 'Akun belum ditautkan tidak boleh melihat form scan.' );
		$this->employees->update( $this->linked_id, [ 'user_id' => 1 ] );
		echo "  [PASS] test_unlinked_user_sees_link_message\n";
	}

	public function test_scan_checkin_via_handler_redirects_to_frontend(): void {
		$this->resetRequest();
		$this->loginAsEmployee();
		$url    = $this->post_scan();
		$params = $this->redirect_params( $url );
		assert( str_starts_with( $url, ScanFrontend::page_url() ), 'Redirect setelah scan harus kembali ke halaman front-end. Didapat: ' . $url );
		assert( ( $params['notice'] ?? '' ) === 'scanin', 'Scan masuk harus redirect dengan notice=scanin. Didapat: ' . $url );

		$day = ( new AttendanceService() )->getDay( $this->linked_id, $this->today() );
		assert( $day !== null && ! empty( $day['check_in'] ), 'Absen masuk Budi harus tercatat hari ini.' );
		echo "  [PASS] test_scan_checkin_via_handler_redirects_to_frontend\n";
	}

	public function test_scan_checkout_second_scan(): void {
		global $wpdb;
		// Jam masuk dimundurkan ke 00:00 hari ini supaya scan pulang
		// ("sekarang") pasti lebih akhir: jam "sekarang" di harness
		// adalah UTC (mock current_time memakai gmdate), jadi 07:00
		// masih di masa depan saat suite dijalankan pagi hari WIB.
		$moved = $wpdb->update(
			$wpdb->prefix . 'sb_attendances',
			[ 'check_in' => $this->today() . ' 00:00:00' ],
			[ 'employee_id' => $this->linked_id, 'work_date' => $this->today() ]
		);
		assert( $moved === 1, 'Baris absen masuk hari ini harus ada untuk dimundurkan jamnya.' );

		$this->resetRequest();
		$this->loginAsEmployee();
		$url    = $this->post_scan();
		$params = $this->redirect_params( $url );
		assert( str_starts_with( $url, ScanFrontend::page_url() ), 'Redirect pulang harus kembali ke halaman front-end. Didapat: ' . $url );
		assert( ( $params['notice'] ?? '' ) === 'scanout', 'Scan kedua harus redirect dengan notice=scanout. Didapat: ' . $url );

		$day = ( new AttendanceService() )->getDay( $this->linked_id, $this->today() );
		assert( $day !== null && ! empty( $day['check_out'] ), 'Absen pulang Budi harus tercatat hari ini.' );
		echo "  [PASS] test_scan_checkout_second_scan\n";
	}

	public function test_frontend_scan_ignores_posted_employee_id(): void {
		// Pindahkan tautan akun 1 ke Agus, lalu kirim employee_id Budi
		// (orang lain) — scan harus tercatat untuk Agus, bukan Budi.
		$this->employees->update( $this->linked_id, [ 'user_id' => null ] );
		$this->employees->update( $this->third_id, [ 'user_id' => 1 ] );

		$this->resetRequest();
		// Agus memakai HP-nya sendiri (token perangkat berbeda dari
		// Budi) — satu perangkat hanya untuk satu karyawan.
		$_COOKIE[ ScanService::COOKIE_NAME ] = 'dev-agus-token';
		$this->loginAsEmployee();
		$url    = $this->post_scan( [ 'employee_id' => $this->linked_id ] );
		$params = $this->redirect_params( $url );
		assert( ( $params['notice'] ?? '' ) === 'scanin', 'Scan untuk Agus harus berhasil (notice=scanin). Didapat: ' . $url );

		$agus = ( new AttendanceService() )->getDay( $this->third_id, $this->today() );
		assert( $agus !== null && ! empty( $agus['check_in'] ), 'Absen masuk harus tercatat untuk Agus (pemilik akun login).' );
		$sari = ( new AttendanceService() )->getDay( $this->other_id, $this->today() );
		assert( $sari === null || empty( $sari['check_in'] ), 'Sari tidak boleh punya absen dari scan ini.' );

		// Kembalikan tautan akun 1 ke Budi untuk tes berikutnya.
		$this->employees->update( $this->third_id, [ 'user_id' => null ] );
		$this->employees->update( $this->linked_id, [ 'user_id' => 1 ] );
		echo "  [PASS] test_frontend_scan_ignores_posted_employee_id\n";
	}

	public function test_frontend_scan_rejects_unlinked_user(): void {
		$this->employees->update( $this->linked_id, [ 'user_id' => null ] );

		$this->resetRequest();
		$this->loginAsEmployee();
		$url    = $this->post_scan();
		$params = $this->redirect_params( $url );
		assert( str_starts_with( $url, ScanFrontend::page_url() ), 'Penolakan harus redirect kembali ke halaman front-end. Didapat: ' . $url );
		assert( str_contains( (string) ( $params['error'] ?? '' ), 'ditautkan' ), 'Pesan penolakan harus menyebut akun belum ditautkan. Didapat: ' . $url );

		$this->employees->update( $this->linked_id, [ 'user_id' => 1 ] );
		echo "  [PASS] test_frontend_scan_rejects_unlinked_user\n";
	}

	public function test_external_redirect_to_ignored(): void {
		// redirect_to ke URL luar harus diabaikan: alur kembali ke
		// wp-admin seperti semula, dan identitas tetap dari akun login
		// — POST employee_id (Agus) diabaikan. Akun 1 sementara
		// ditautkan ke Sari (belum absen hari ini) supaya scan masuk
		// berhasil dan tercatat untuk Sari, bukan Agus.
		$this->employees->update( $this->linked_id, [ 'user_id' => null ] );
		$this->employees->update( $this->other_id, [ 'user_id' => 1 ] );

		$this->resetRequest();
		// Sari memakai HP-nya sendiri (satu perangkat satu karyawan).
		$_COOKIE[ ScanService::COOKIE_NAME ] = 'dev-sari-token';
		$this->loginAsEmployee();
		$url    = $this->post_scan( [ 'redirect_to' => 'https://evil.example/x', 'employee_id' => $this->third_id ] );
		$params = $this->redirect_params( $url );
		assert( str_contains( $url, 'sb-scan-absensi' ), 'redirect_to luar harus diabaikan dan kembali ke wp-admin. Didapat: ' . $url );
		assert( ( $params['notice'] ?? '' ) === 'scanin', 'Scan masuk Sari harus tercatat (notice=scanin). Didapat: ' . $url );

		$sari = ( new AttendanceService() )->getDay( $this->other_id, $this->today() );
		assert( $sari !== null && ! empty( $sari['check_in'] ), 'Absen masuk harus tercatat untuk Sari (pemilik akun login), bukan Agus.' );
		$agus = ( new AttendanceService() )->getDay( $this->third_id, $this->today() );
		assert( $agus !== null && empty( $agus['check_out'] ), 'Agus tidak boleh tercatat pulang dari scan ini.' );

		// Kembalikan tautan akun 1 ke Budi untuk tes berikutnya.
		$this->employees->update( $this->other_id, [ 'user_id' => null ] );
		$this->employees->update( $this->linked_id, [ 'user_id' => 1 ] );
		echo "  [PASS] test_external_redirect_to_ignored\n";
	}

	public function test_register_hooks(): void {
		$GLOBALS['_mock_hooks'] = [];
		ScanFrontend::register();
		$tags = array_map( static fn( $h ) => $h[0] . ':' . $h[1], $GLOBALS['_mock_hooks'] );
		assert( in_array( 'shortcode:sb_scan_attendance', $tags, true ), 'Shortcode [sb_scan_attendance] harus terdaftar.' );
		echo "  [PASS] test_register_hooks\n";
	}

	public function test_ensure_page_idempotent(): void {
		$first  = ScanFrontend::ensure_page();
		$second = ScanFrontend::ensure_page();
		assert( $first > 0 && $first === $second, 'ensure_page scan harus idempoten.' );
		assert( (int) get_option( ScanFrontend::PAGE_OPTION ) === $first, 'Page id scan harus tersimpan di option.' );
		assert( str_contains( ScanFrontend::page_url(), '/scan-absensi/' ), 'URL scan harus /scan-absensi/.' );
		assert( $GLOBALS['_mock_posts'][ $first ]['post_content'] === '[sb_scan_attendance]', 'Konten halaman harus shortcode [sb_scan_attendance].' );
		echo "  [PASS] test_ensure_page_idempotent\n";
	}
}
