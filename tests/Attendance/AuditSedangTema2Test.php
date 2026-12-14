<?php
namespace SagaraBaja\Tests\Attendance;

use SagaraBaja\Core\Helpers\ProtectedUpload;
use SagaraBaja\Modules\Attendance\Admin\AttendanceAdmin;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Hr\Admin\HrAdmin;
use SagaraBaja\Modules\Hr\Frontend\HrFrontend;
use SagaraBaja\Modules\Hr\Repositories\EmployeeDocumentRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

/**
 * AuditSedangTema2Test — SEDANG Tema 2 audit menyeluruh Naufal
 * (0.17.30): lampiran izin/sakit nama acak + unduh handler
 * ber-capability/nonce (bukan URL publik), dokumen karyawan
 * nama acak + perlindungan folder, alasan izin hanya
 * manajer/HR/Owner/Admin atau pemiliknya.
 */
class AuditSedangTema2Test {
	private AttendanceService $service;
	private EmployeeRepository $employees;
	private int $sari = 0;
	private int $budi = 0;
	private string $upload_base = '';
	private int $attendance_id = 0;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_options'] = [];
		unset( $GLOBALS['_mock_current_user_id'] );
		$this->upload_base = sys_get_temp_dir() . '/sb-tema2-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->upload_base, 0777, true );
		$GLOBALS['_mock_upload_basedir'] = $this->upload_base;

		$this->service   = new AttendanceService();
		$this->employees = new EmployeeRepository();
		$this->sari      = $this->employees->create( [ 'name' => 'Sari Wulandari', 'position' => 'Petugas Gudang' ] );
		$this->budi      = $this->employees->create( [ 'name' => 'Budi Santoso', 'position' => 'Driver', 'user_id' => 42 ] );

		try {
			$this->test_nama_acak_dan_perlindungan_folder();
			$this->test_lampiran_izin_nama_acak();
			$this->test_unduh_lampiran_bercapability();
			$this->test_alasan_izin_tersamar();
			$this->test_dokumen_karyawan_nama_acak();
		} finally {
			$GLOBALS['_mock_caps'] = [];
			$_GET = [];
			$_POST = [];
			$_FILES = [];
			unset( $GLOBALS['_mock_current_user_id'], $GLOBALS['_mock_upload_basedir'] );
		}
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

	private function tempUpload( string $name, string $content ): array {
		$tmp = tempnam( sys_get_temp_dir(), 'sbup' );
		file_put_contents( $tmp, $content );
		return [
			'name'     => $name,
			'type'     => 'application/pdf',
			'tmp_name' => $tmp,
			'error'    => UPLOAD_ERR_OK,
			'size'     => strlen( $content ),
		];
	}

	public function test_nama_acak_dan_perlindungan_folder(): void {
		$name = ProtectedUpload::random_file_name( 'pdf' );
		assert( preg_match( '/^[0-9a-f]{32}\.pdf$/', $name ) === 1, 'Nama acak harus 32 hex + ekstensi. Didapat: ' . $name );
		assert( ProtectedUpload::random_file_name( 'pdf' ) !== $name, 'Dua nama acak tidak boleh sama.' );

		$dir = $this->upload_base . '/sb-leaves';
		mkdir( $dir, 0777, true );
		ProtectedUpload::protect_directory( $dir );
		assert( file_exists( $dir . '/index.php' ), 'index.php perlindungan harus ada.' );
		assert( str_contains( (string) file_get_contents( $dir . '/.htaccess' ), 'Require all denied' ), '.htaccess harus menolak akses (Apache 2.4).' );
		assert( file_exists( $dir . '/web.config' ), 'web.config perlindungan (IIS) harus ada.' );

		assert( ProtectedUpload::resolve_inside( $this->upload_base, '../etc/passwd' ) === null, 'Path traversal harus ditolak.' );
		echo "  [PASS] test_nama_acak_dan_perlindungan_folder\n";
	}

	public function test_lampiran_izin_nama_acak(): void {
		$GLOBALS['_mock_current_user_id'] = 99;
		$GLOBALS['_mock_caps']            = array_fill_keys( [ 'sb_record_attendance', 'sb_manage_employees', 'sb_approve_leave' ], true );
		$_POST = [
			'employee_id' => $this->sari,
			'type'        => 'sakit',
			'start_date'  => '2026-12-20',
			'end_date'    => '2026-12-20',
			'reason'      => 'Demam tinggi, surat dokter terlampir',
		];
		$_FILES['attachment'] = $this->tempUpload( 'surat-sakit-sari.pdf', '%PDF-surat-sakit' );
		$_REQUEST['sb_leave_save_nonce'] = wp_create_nonce( 'sb_leave_save_action' );
		$out = $this->callHandler( [ AttendanceAdmin::class, 'handle_leave_save' ] );
		assert( isset( $out['redirect'] ) && str_contains( $out['redirect'], 'leavesaved' ), 'Pengajuan sakit berlampiran harus tersimpan. Didapat: ' . ( $out['redirect'] ?? $out['die'] ?? '' ) );

		$row = $this->service->getDay( $this->sari, '2026-12-20' );
		assert( $row !== null && ! empty( $row['attachment'] ), 'Lampiran harus tercatat di baris absensi.' );
		$this->attendance_id = (int) $row['id'];
		assert( preg_match( '#^sb-leaves/[0-9a-f]{32}\.pdf$#', (string) $row['attachment'] ) === 1, 'Path lampiran harus nama acak. Didapat: ' . $row['attachment'] );
		assert( ! str_contains( (string) $row['attachment'], 'sari' ), 'Nama asli tidak boleh bocor ke path.' );
		assert( file_exists( $this->upload_base . '/' . $row['attachment'] ), 'Berkas lampiran harus ada di folder sb-leaves.' );
		assert( file_exists( $this->upload_base . '/sb-leaves/.htaccess' ), 'Folder sb-leaves harus terlindungi sesudah unggah.' );
		echo "  [PASS] test_lampiran_izin_nama_acak\n";
	}

	public function test_unduh_lampiran_bercapability(): void {
		$_GET = [ 'attendance_id' => $this->attendance_id ];
		$_REQUEST['sb_leave_attachment_download_nonce'] = wp_create_nonce( 'sb_leave_attachment_download_action' );

		// Driver (sb_record_attendance saja, bukan pemilik) ditolak.
		$GLOBALS['_mock_current_user_id'] = 42;
		$GLOBALS['_mock_caps']            = array_fill_keys( [ 'sb_record_attendance' ], true );
		$out = $this->callHandler( [ AttendanceAdmin::class, 'handle_leave_attachment_download' ] );
		assert( isset( $out['die'] ) && str_contains( $out['die'], 'wewenang' ), 'Driver tidak boleh mengunduh lampiran sakit rekan. Didapat: ' . ( $out['die'] ?? $out['redirect'] ?? '' ) );

		// Tanpa nonce sah manajer pun ditolak.
		$GLOBALS['_mock_caps'] = array_fill_keys( [ 'sb_record_attendance', 'sb_approve_leave' ], true );
		$_REQUEST['sb_leave_attachment_download_nonce'] = 'nonce-salah';
		$out = $this->callHandler( [ AttendanceAdmin::class, 'handle_leave_attachment_download' ] );
		assert( isset( $out['die'] ) && str_contains( $out['die'], 'Nonce' ), 'Unduh tanpa nonce sah harus ditolak.' );

		// Manajer + nonce sah lolos gerbang: berkas dihapus dulu
		// supaya handler berhenti di "tidak ditemukan" (unduhan
		// sukses berakhir exit, tidak bisa diasersi di harness).
		$row = $this->service->findAttendance( $this->attendance_id );
		unlink( $this->upload_base . '/' . $row['attachment'] );
		$_REQUEST['sb_leave_attachment_download_nonce'] = wp_create_nonce( 'sb_leave_attachment_download_action' );
		$out = $this->callHandler( [ AttendanceAdmin::class, 'handle_leave_attachment_download' ] );
		assert( isset( $out['die'] ) && str_contains( $out['die'], 'tidak ditemukan' ), 'Manajer ber-nonce harus lolos gerbang unduh. Didapat: ' . ( $out['die'] ?? '' ) );
		echo "  [PASS] test_unduh_lampiran_bercapability\n";
	}

	public function test_alasan_izin_tersamar(): void {
		// wp-admin daftar izin sebagai Driver: alasan Sari tersamar,
		// tidak ada URL publik uploads.
		$GLOBALS['_mock_current_user_id'] = 42;
		$GLOBALS['_mock_caps']            = array_fill_keys( [ 'sb_record_attendance' ], true );
		$_GET = [ 'view' => 'leaves' ];
		ob_start();
		AttendanceAdmin::render_attendance_page();
		$html = (string) ob_get_clean();
		assert( ! str_contains( $html, 'Demam tinggi' ), 'Alasan sakit rekan tidak boleh tampil ke Driver (wp-admin).' );
		assert( ! str_contains( $html, 'wp-content/uploads/sb-leaves' ), 'URL publik lampiran tidak boleh tampil.' );
		assert( ! str_contains( $html, 'sb_leave_attachment_download' ), 'Tautan lampiran tidak boleh tampil ke Driver.' );

		// Manajer melihat alasan + tautan handler.
		$GLOBALS['_mock_caps'] = array_fill_keys( [ 'sb_record_attendance', 'sb_approve_leave' ], true );
		ob_start();
		AttendanceAdmin::render_attendance_page();
		$html = (string) ob_get_clean();
		assert( str_contains( $html, 'Demam tinggi' ), 'Manajer harus melihat alasan izin.' );
		assert( str_contains( $html, 'sb_leave_attachment_download' ), 'Manajer harus melihat tautan unduh handler.' );
		assert( ! str_contains( $html, 'wp-content/uploads/sb-leaves' ), 'Manajer pun tidak diberi URL publik lampiran.' );

		// Front-end Karyawan & Absensi sebagai Driver: tersamar.
		$GLOBALS['_mock_logged_in']       = true;
		$GLOBALS['_mock_current_user_id'] = 42;
		$GLOBALS['_mock_caps']            = array_fill_keys( [ 'sb_record_attendance' ], true );
		$html = HrFrontend::render_shortcode();
		assert( ! str_contains( $html, 'Demam tinggi' ), 'Alasan sakit rekan tidak boleh tampil ke Driver (front-end).' );
		$GLOBALS['_mock_logged_in'] = false;
		echo "  [PASS] test_alasan_izin_tersamar\n";
	}

	public function test_dokumen_karyawan_nama_acak(): void {
		$GLOBALS['_mock_current_user_id'] = 99;
		$GLOBALS['_mock_caps']            = array_fill_keys( [ 'sb_view_employees', 'sb_manage_employees' ], true );
		$_POST = [ 'employee_id' => $this->sari, 'doc_type' => 'KTP', 'label' => 'KTP Sari' ];
		$_FILES['document_file'] = $this->tempUpload( 'ktp-sari-wulandari.pdf', '%PDF-ktp' );
		$_REQUEST['sb_upload_employee_document_nonce'] = wp_create_nonce( 'sb_upload_employee_document_action' );
		$out = $this->callHandler( [ HrAdmin::class, 'handle_upload_employee_document' ] );
		assert( isset( $out['redirect'] ) && str_contains( $out['redirect'], 'uploaded=1' ), 'Unggah dokumen harus berhasil. Didapat: ' . ( $out['redirect'] ?? $out['die'] ?? '' ) );

		$docs = ( new EmployeeDocumentRepository() )->listByEmployee( $this->sari );
		assert( count( $docs ) === 1, 'Satu dokumen harus tercatat.' );
		assert( preg_match( '#^sb-employee-docs/[0-9a-f]{32}\.pdf$#', (string) $docs[0]['file_path'] ) === 1, 'Path dokumen harus nama acak. Didapat: ' . $docs[0]['file_path'] );
		assert( file_exists( $this->upload_base . '/sb-employee-docs/.htaccess' ), 'Folder dokumen harus terlindungi.' );
		assert( file_exists( $this->upload_base . '/sb-employee-docs/web.config' ), 'Folder dokumen harus punya web.config.' );
		echo "  [PASS] test_dokumen_karyawan_nama_acak\n";
	}
}
