<?php
namespace SagaraBaja\Tests\Attendance;

use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Attendance\Services\BarcodeService;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

class BarcodeScanTest {
	private AttendanceService $service;
	private BarcodeService $barcodes;
	private ScanService $scan;
	private EmployeeRepository $employees;
	private int $a;
	private int $b;
	private int $c;
	private int $barcode_id = 0;

	public function __construct() {
	}

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$this->service   = new AttendanceService();
		$this->barcodes  = new BarcodeService();
		$this->scan      = new ScanService();
		$this->employees = new EmployeeRepository();

		$this->a = $this->employees->create( [ 'name' => 'Karyawan A', 'position' => 'Kenek' ] );
		$this->b = $this->employees->create( [ 'name' => 'Karyawan B', 'position' => 'Driver' ] );
		$this->c = $this->employees->create( [ 'name' => 'Karyawan C', 'position' => 'Kenek' ] );

		$this->test_barcode_crud();
		$this->test_haversine();
		$this->test_scan_rejections();
		$this->test_scan_checkin_present();
		$this->test_scan_late();
		$this->test_scan_checkout();
		$this->test_device_binding();
		$this->test_open_time_setting();
		$this->test_leave_pending_flow();
		$this->test_monthly_recap_counts();
		$this->test_list_report();
		$this->test_barcode_delete_used_rejected();
	}

	public function test_barcode_crud(): void {
		$this->barcode_id = $this->barcodes->create( 'Toko Utama', 'BC-TOKO-01', -6.2, 106.8, 100 );
		assert( $this->barcode_id > 0, 'ID barcode harus > 0.' );

		$found = $this->barcodes->findByValue( 'BC-TOKO-01' );
		assert( $found !== null && (int) $found['id'] === $this->barcode_id, 'findByValue harus menemukan barcode.' );
		assert( $this->barcodes->findByValue( 'BC-TIDAK-ADA' ) === null, 'findByValue barcode yang tidak ada harus null.' );

		try {
			$this->barcodes->create( 'Titik Lain', 'BC-TOKO-01', -6.2, 106.8, 100 );
			assert( false, 'Nilai barcode duplikat harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		try {
			$this->barcodes->create( 'Lintang Salah', 'BC-X1', 91.0, 106.8, 100 );
			assert( false, 'Lintang di atas 90 harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		try {
			$this->barcodes->create( 'Bujur Salah', 'BC-X2', -6.2, 181.0, 100 );
			assert( false, 'Bujur di atas 180 harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		try {
			$this->barcodes->create( 'Radius Nol', 'BC-X3', -6.2, 106.8, 0 );
			assert( false, 'Radius 0 harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		$upd = $this->barcodes->create( 'Titik Ubah', 'BC-UPD', -6.2, 106.8, 50 );
		try {
			$this->barcodes->update( $upd, [ 'value' => 'BC-TOKO-01' ] );
			assert( false, 'Ubah nilai barcode menjadi duplikat harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		$this->barcodes->update( $upd, [ 'radius' => 150 ] );
		assert( (int) $this->barcodes->find( $upd )['radius'] === 150, 'Radius barcode harus berubah menjadi 150.' );

		$del = $this->barcodes->create( 'Titik Hapus', 'BC-HAPUS', -6.2, 106.8, 50 );
		$this->barcodes->delete( $del );
		assert( $this->barcodes->find( $del ) === null, 'Barcode yang dihapus harus tidak ditemukan.' );

		try {
			$this->barcodes->delete( 999999 );
			assert( false, 'Hapus barcode yang tidak ada harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_barcode_crud\n";
	}

	public function test_haversine(): void {
		assert( ScanService::haversineMeters( -6.2, 106.8, -6.2, 106.8 ) === 0, 'Jarak titik yang sama harus 0 meter.' );

		$one_km_lat = ScanService::haversineMeters( -6.2, 106.8, -6.199, 106.8 );
		assert( $one_km_lat >= 110 && $one_km_lat <= 112, "Selisih lintang 0,001 derajat harus sekitar 111 meter. Didapat: {$one_km_lat}" );
		echo "  [PASS] test_haversine\n";
	}

	public function test_scan_rejections(): void {
		try {
			$this->scan->scanCheckIn( $this->a, 'BC-TOKO-01', null, null, 'dev-A', '2026-12-03 07:30:00' );
			assert( false, 'Scan tanpa GPS harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}

		try {
			$this->scan->scanCheckIn( $this->a, 'BC-SALAH', -6.2, 106.8, 'dev-A', '2026-12-03 07:30:00' );
			assert( false, 'Scan barcode yang tidak dikenal harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}

		$this->barcodes->create( 'Titik Tanpa Lokasi', 'BC-NOLOC', null, null, 50 );
		try {
			$this->scan->scanCheckIn( $this->a, 'BC-NOLOC', -6.2, 106.8, 'dev-A', '2026-12-03 07:30:00' );
			assert( false, 'Scan barcode tanpa lat/lng harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}

		try {
			$this->scan->scanCheckIn( $this->a, 'BC-TOKO-01', -6.201, 106.8, 'dev-A', '2026-12-03 07:30:00' );
			assert( false, 'Scan dari jarak lebih dari radius harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( str_contains( $e->getMessage(), '111m' ), "Pesan penolakan jarak harus menyebut 111m. Didapat: {$e->getMessage()}" );
			assert( str_contains( $e->getMessage(), 'Maks: 100m' ), "Pesan penolakan jarak harus menyebut Maks: 100m. Didapat: {$e->getMessage()}" );
		}

		try {
			$this->scan->scanCheckIn( $this->a, 'BC-TOKO-01', -6.2, 106.8, 'dev-A', '2026-12-03 06:59:00' );
			assert( false, 'Scan sebelum jam buka 07:00 harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( str_contains( $e->getMessage(), '07:00' ), "Pesan penolakan jam buka harus menyebut 07:00. Didapat: {$e->getMessage()}" );
		}
		assert( $this->service->getDay( $this->a, '2026-12-03' ) === null, 'Scan yang ditolak tidak boleh membentuk baris absensi.' );
		echo "  [PASS] test_scan_rejections\n";
	}

	public function test_scan_checkin_present(): void {
		$result = $this->scan->scanCheckIn( $this->a, 'BC-TOKO-01', -6.2, 106.8, 'dev-A', '2026-12-02 07:30:00' );
		assert( $result['action'] === 'check_in', "Aksi scan pertama harus check_in. Didapat: {$result['action']}" );
		assert( $result['status'] === 'present', "Masuk 07:30 harus berstatus present. Didapat: {$result['status']}" );
		assert( $result['distance_m'] === 0, 'Jarak dari titik yang sama harus 0 meter.' );
		assert( $result['barcode_id'] === $this->barcode_id, 'barcode_id hasil scan harus cocok.' );

		$row = $this->service->getDay( $this->a, '2026-12-02' );
		assert( $row !== null && $row['check_in'] === '2026-12-02 07:30:00', 'Jam masuk hasil scan harus tersimpan.' );
		assert( (int) $row['barcode_id'] === $this->barcode_id, 'barcode_id harus tersimpan di baris absensi.' );
		assert( (float) $row['latitude'] === -6.2, 'Lintang GPS harus tersimpan di baris absensi.' );
		assert( $row['method'] === 'qr', "Method hasil scan harus 'qr'." );
		echo "  [PASS] test_scan_checkin_present\n";
	}

	public function test_scan_late(): void {
		$result = $this->scan->scanCheckIn( $this->b, 'BC-TOKO-01', -6.2005, 106.8, 'dev-B', '2026-12-02 08:05:00' );
		assert( $result['action'] === 'check_in', 'Aksi scan harus check_in.' );
		assert( $result['status'] === 'late', "Masuk 08:05 harus berstatus late. Didapat: {$result['status']}" );
		assert( $result['distance_m'] > 0 && $result['distance_m'] <= 100, "Jarak 0,0005 derajat lintang harus dalam radius 100m. Didapat: {$result['distance_m']}" );
		echo "  [PASS] test_scan_late\n";
	}

	public function test_scan_checkout(): void {
		$result = $this->scan->scanCheckIn( $this->a, 'BC-TOKO-01', -6.2, 106.8, 'dev-A', '2026-12-02 17:00:00' );
		assert( $result['action'] === 'check_out', "Scan kedua di hari yang sama harus check_out. Didapat: {$result['action']}" );

		$row = $this->service->getDay( $this->a, '2026-12-02' );
		assert( $row !== null && $row['check_out'] === '2026-12-02 17:00:00', 'Jam pulang hasil scan kedua harus tersimpan.' );
		assert( $row['check_in'] === '2026-12-02 07:30:00', 'Jam masuk harus tetap utuh setelah scan pulang.' );

		try {
			$this->scan->scanCheckIn( $this->a, 'BC-TOKO-01', -6.2, 106.8, 'dev-A', '2026-12-02 17:30:00' );
			assert( false, 'Scan ketiga di hari yang sama harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		echo "  [PASS] test_scan_checkout\n";
	}

	public function test_device_binding(): void {
		$result = $this->scan->scanCheckIn( $this->c, 'BC-TOKO-01', -6.2, 106.8, 'dev-C1', '2026-12-04 07:30:00' );
		assert( $result['action'] === 'check_in', 'Scan pertama perangkat baru harus mengikat dan berhasil.' );
		assert( $this->scan->hasDevice( $this->c ), 'Karyawan C harus sudah terikat ke perangkat setelah scan pertama.' );

		try {
			$this->scan->scanCheckIn( $this->c, 'BC-TOKO-01', -6.2, 106.8, 'dev-C2', '2026-12-04 17:00:00' );
			assert( false, 'Scan dari perangkat lain harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( str_contains( $e->getMessage(), 'Dilarang titip absen' ), "Penolakan titip absen harus menyebut larangan. Didapat: {$e->getMessage()}" );
		}

		$out = $this->scan->scanCheckIn( $this->c, 'BC-TOKO-01', -6.2, 106.8, 'dev-C1', '2026-12-04 17:00:00' );
		assert( $out['action'] === 'check_out', 'Scan dari perangkat yang sama harus tetap boleh pulang.' );

		$this->scan->resetDevice( $this->c );
		assert( ! $this->scan->hasDevice( $this->c ), 'Reset perangkat harus melepas ikatan.' );
		echo "  [PASS] test_device_binding\n";
	}

	public function test_open_time_setting(): void {
		global $_mock_options;
		update_option( 'sb_settings', [ 'sb_attendance_open_time' => '06:30', 'sb_attendance_start_time' => '08:00' ] );
		assert( $this->scan->openTime() === '06:30', 'Jam buka harus mengikuti pengaturan 06:30.' );

		$result = $this->scan->scanCheckIn( $this->b, 'BC-TOKO-01', -6.2, 106.8, 'dev-B', '2026-12-05 06:45:00' );
		assert( $result['action'] === 'check_in' && $result['status'] === 'present', 'Scan 06:45 harus berhasil bila jam buka diubah ke 06:30.' );

		update_option( 'sb_settings', [] );
		assert( $this->scan->openTime() === '07:00', 'Jam buka harus kembali ke default 07:00 setelah pengaturan dikosongkan.' );
		echo "  [PASS] test_open_time_setting\n";
	}

	public function test_leave_pending_flow(): void {
		$id = $this->service->recordLeave( $this->a, 'izin', '2026-12-07', '2026-12-08', 'Keperluan keluarga' );
		assert( $id > 0, 'ID pengajuan izin harus > 0.' );
		assert( $this->service->getDay( $this->a, '2026-12-07' )['status'] === 'pending_excused', 'Hari pertama izin harus pending_excused.' );
		assert( $this->service->getDay( $this->a, '2026-12-08' )['status'] === 'pending_excused', 'Hari kedua izin harus pending_excused.' );

		$this->service->decideLeave( $id, 'disetujui', 1 );
		assert( $this->service->getDay( $this->a, '2026-12-07' )['status'] === 'excused', 'Izin yang disetujui harus jadi excused.' );
		assert( $this->service->getDay( $this->a, '2026-12-08' )['status'] === 'excused', 'Hari kedua izin yang disetujui harus jadi excused.' );

		$sick_id = $this->service->recordLeave( $this->c, 'sakit', '2026-12-09', '2026-12-10', 'Demam' );
		assert( $this->service->getDay( $this->c, '2026-12-09' )['status'] === 'pending_sick', 'Hari sakit harus pending_sick.' );
		$this->service->decideLeave( $sick_id, 'ditolak', 1 );
		assert( $this->service->getDay( $this->c, '2026-12-09' ) === null, 'Baris pending sakit harus dihapus setelah ditolak.' );
		assert( $this->service->getDay( $this->c, '2026-12-10' ) === null, 'Baris pending sakit hari kedua harus dihapus setelah ditolak.' );

		try {
			$this->service->recordLeave( $this->a, 'cuti', '2026-12-02', '2026-12-02', 'Cuti mendadak' );
			assert( false, 'Pengajuan pada hari yang sudah absen harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		echo "  [PASS] test_leave_pending_flow\n";
	}

	public function test_monthly_recap_counts(): void {
		$rows  = $this->service->monthlyRecap( 2026, 12 );
		$by_id = [];
		foreach ( $rows as $row ) {
			$by_id[ (int) $row['employee_id'] ] = $row;
		}

		$a = $by_id[ $this->a ];
		assert( (int) $a['hadir'] === 1, "Karyawan A harus hadir 1 hari. Didapat: {$a['hadir']}" );
		assert( (int) $a['terlambat'] === 0, "Karyawan A harus terlambat 0 hari. Didapat: {$a['terlambat']}" );
		assert( (int) $a['izin'] === 2, "Karyawan A harus izin 2 hari. Didapat: {$a['izin']}" );
		assert( (int) $a['cuti'] === 0, "Karyawan A harus cuti 0 hari. Didapat: {$a['cuti']}" );
		assert( (int) $a['sakit'] === 0, "Karyawan A harus sakit 0 hari. Didapat: {$a['sakit']}" );

		$b = $by_id[ $this->b ];
		assert( (int) $b['hadir'] === 2, "Karyawan B harus hadir 2 hari. Didapat: {$b['hadir']}" );
		assert( (int) $b['terlambat'] === 1, "Karyawan B harus terlambat 1 hari. Didapat: {$b['terlambat']}" );

		$c = $by_id[ $this->c ];
		assert( (int) $c['hadir'] === 1, "Karyawan C harus hadir 1 hari. Didapat: {$c['hadir']}" );
		assert( (int) $c['sakit'] === 0, "Karyawan C harus sakit 0 hari (pengajuan ditolak). Didapat: {$c['sakit']}" );
		echo "  [PASS] test_monthly_recap_counts\n";
	}

	public function test_list_report(): void {
		$day = $this->service->listReport( [ 'from' => '2026-12-02', 'to' => '2026-12-02' ] );
		assert( count( $day ) === 2, 'Laporan satu tanggal 2026-12-02 harus memuat 2 baris. Didapat: ' . count( $day ) );

		$only_a = $this->service->listReport( [ 'from' => '2026-12-01', 'to' => '2026-12-31', 'employee_id' => $this->a ] );
		assert( count( $only_a ) === 3, 'Laporan karyawan A sebulan harus memuat 3 baris (masuk + 2 izin). Didapat: ' . count( $only_a ) );

		$leave_days = $this->service->listReport( [ 'from' => '2026-12-07', 'to' => '2026-12-08' ] );
		assert( count( $leave_days ) === 2, 'Laporan 7-8 Desember harus memuat 2 baris izin. Didapat: ' . count( $leave_days ) );
		echo "  [PASS] test_list_report\n";
	}

	public function test_barcode_delete_used_rejected(): void {
		try {
			$this->barcodes->delete( $this->barcode_id );
			assert( false, 'Hapus barcode yang sudah dipakai absensi harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		assert( $this->barcodes->find( $this->barcode_id ) !== null, 'Barcode yang gagal dihapus harus tetap ada.' );
		echo "  [PASS] test_barcode_delete_used_rejected\n";
	}
}
