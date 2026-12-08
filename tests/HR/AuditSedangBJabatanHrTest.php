<?php
namespace SagaraBaja\Tests\Hr;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_032_EmployeeDeactivatedAt;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Attendance\Services\BarcodeService;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeHistoryRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Hr\Repositories\PositionRepository;
use SagaraBaja\Modules\Hr\Services\OrgChart;
use SagaraBaja\Modules\Payroll\Services\PayrollService;

/**
 * AuditSedangBJabatanHrTest — 0.17.19 batch B (kelompok SEDANG
 * audit logika 8 Des 2026): master Jabatan/HR.
 *
 * - Rename jabatan memperbarui position semua karyawan pemakai
 *   secara atomik (varian huruf/spasi + nonaktif ikut), bagan
 *   tidak terbelah, deteksi Driver mengikuti nama baru; hapus
 *   jabatan terpakai ditolak di repository.
 * - Rekap absensi & payroll memuat karyawan nonaktif tengah
 *   bulan untuk hari aktifnya, mengecualikan yang nonaktif
 *   sebelum periode, dan menangani data lama tanpa tanggal
 *   nonaktif dari bukti aktivitas (Migration_032).
 * - Check-out lintas tengah malam (manual + scan dini hari)
 *   tercatat pada baris hari masuk.
 * - Rentang izin dibatasi 366 hari.
 */
class AuditSedangBJabatanHrTest {

	public function run(): void {
		$this->test_rename_position_propagates_to_employees();
		$this->test_rename_position_driver_detection_follows();
		$this->test_delete_used_position_rejected();
		$this->test_deactivate_stamps_date_and_reactivate_clears();
		$this->test_monthly_recap_includes_mid_month_deactivated();
		$this->test_payroll_includes_mid_month_deactivated();
		$this->test_checkout_cross_midnight_manual();
		$this->test_scan_checkout_cross_midnight();
		$this->test_leave_range_capped();
		$this->test_migration_031_backfills_deactivated_at();
	}

	private function reset(): void {
		global $wpdb;
		$wpdb->reset();
	}

	private function employees(): EmployeeRepository {
		global $wpdb;
		return new EmployeeRepository( $wpdb );
	}

	/** Paksa status/tanggal nonaktif seolah terjadi pada tanggal itu. */
	private function force_deactivated( int $id, ?string $deactivated_at ): void {
		global $wpdb;
		$wpdb->update( 'wp_sb_employees', [
			'is_active'      => 0,
			'deactivated_at' => $deactivated_at,
		], [ 'id' => $id ] );
	}

	private function test_rename_position_propagates_to_employees(): void {
		$this->reset();
		$positions = new PositionRepository( $GLOBALS['wpdb'] );
		$employees = $this->employees();

		$mandor_id = $positions->create( 'Mandor', null, false );
		$a = $employees->create( [ 'name' => 'Karyawan A', 'position' => 'Mandor' ] );
		$b = $employees->create( [ 'name' => 'Karyawan B', 'position' => ' mandor ' ] );
		$c = $employees->create( [ 'name' => 'Karyawan C', 'position' => 'MANDOR' ] );
		$d = $employees->create( [ 'name' => 'Karyawan D', 'position' => 'Kenek' ] );
		$employees->deactivate( $c );

		$positions->update( $mandor_id, 'Pengawas', null );

		assert( $employees->find( $a )['position'] === 'Pengawas', 'Rename jabatan harus memperbarui karyawan aktif pemakai.' );
		assert( $employees->find( $b )['position'] === 'Pengawas', 'Varian spasi/huruf kecil jabatan harus ikut berpindah, tidak yatim.' );
		assert( $employees->find( $c )['position'] === 'Pengawas', 'Karyawan nonaktif pemakai jabatan harus ikut berpindah.' );
		assert( $employees->find( $d )['position'] === 'Kenek', 'Jabatan lain tidak boleh ikut berubah.' );
		assert( $positions->find_by_id( $mandor_id )['name'] === 'Pengawas', 'Master jabatan harus bernama baru.' );

		// Bagan: satu kelompok Pengawas, tidak terbelah Mandor/Pengawas.
		$chart = OrgChart::build( $employees->list( '', 500, 0 ), [] );
		$group_names = array_column( $chart['groups'], 'position' );
		assert( in_array( 'Pengawas', $group_names, true ), 'Bagan harus punya kelompok Pengawas.' );
		assert( ! in_array( 'Mandor', $group_names, true ) && ! in_array( ' mandor ', $group_names, true ), 'Bagan tidak boleh menyisakan kelompok nama lama.' );

		// Riwayat jabatan karyawan tercatat.
		$history = ( new EmployeeHistoryRepository( $GLOBALS['wpdb'] ) )->listByEmployee( $a );
		$events  = array_column( $history, 'event' );
		assert( in_array( EmployeeHistoryRepository::EVENT_POSITION_CHANGED, $events, true ), 'Rename jabatan harus tercatat di riwayat karyawan.' );

		echo "  [PASS] test_rename_position_propagates_to_employees\n";
	}

	private function test_rename_position_driver_detection_follows(): void {
		$this->reset();
		$positions = new PositionRepository( $GLOBALS['wpdb'] );
		$employees = $this->employees();

		$id = $positions->create( 'Pengemudi', null, false );
		$e  = $employees->create( [ 'name' => 'Karyawan E', 'position' => 'Pengemudi' ] );
		assert( $employees->listDrivers() === [], 'Pengemudi belum terdeteksi Driver sebelum rename.' );

		$positions->update( $id, 'Driver', null );
		$drivers = $employees->listDrivers();
		assert( count( $drivers ) === 1 && (int) $drivers[0]['id'] === $e, 'Sesudah rename ke Driver, karyawan harus terdeteksi Driver.' );

		$positions->update( $id, 'Pengemudi Utama', null );
		assert( $employees->listDrivers() === [], 'Sesudah rename menjauhi Driver, deteksi Driver harus lepas.' );
		assert( $employees->find( $e )['position'] === 'Pengemudi Utama', 'Teks jabatan karyawan harus mengikuti rename kedua.' );

		echo "  [PASS] test_rename_position_driver_detection_follows\n";
	}

	private function test_delete_used_position_rejected(): void {
		$this->reset();
		$positions = new PositionRepository( $GLOBALS['wpdb'] );
		$employees = $this->employees();

		$used_id   = $positions->create( 'Mandor', null, false );
		$unused_id = $positions->create( 'Magang', null, false );
		$e = $employees->create( [ 'name' => 'Karyawan F', 'position' => ' mandor' ] );

		assert( $positions->is_used_by_employee( 'Mandor' ), 'Varian spasi/huruf harus dihitung memakai jabatan.' );
		try {
			$positions->delete( $used_id );
			assert( false, 'Hapus jabatan yang masih dipakai karyawan harus ditolak di repository.' );
		} catch ( \InvalidArgumentException $ex ) {
			assert( true );
		}
		assert( $positions->find_by_id( $used_id ) !== null, 'Jabatan terpakai tidak boleh terhapus.' );

		// Karyawan nonaktif pun tetap mengikat jabatan.
		$employees->deactivate( $e );
		try {
			$positions->delete( $used_id );
			assert( false, 'Hapus jabatan yang dipakai karyawan nonaktif harus tetap ditolak.' );
		} catch ( \InvalidArgumentException $ex ) {
			assert( true );
		}

		assert( $positions->delete( $unused_id ), 'Jabatan yang tidak dipakai harus bisa dihapus.' );
		assert( $positions->find_by_id( $unused_id ) === null, 'Jabatan tak terpakai harus terhapus.' );

		echo "  [PASS] test_delete_used_position_rejected\n";
	}

	private function test_deactivate_stamps_date_and_reactivate_clears(): void {
		$this->reset();
		$employees = $this->employees();
		$id = $employees->create( [ 'name' => 'Karyawan G', 'position' => 'Kenek' ] );

		$employees->deactivate( $id );
		$row = $employees->find( $id );
		assert( (int) $row['is_active'] === 0, 'Deaktivasi harus menonaktifkan.' );
		assert( EmployeeRepository::deactivatedDate( $row ) !== null, 'Deaktivasi harus mencatat tanggal nonaktif.' );

		// Deaktivasi ulang tidak menimpa tanggal asal.
		$this->force_deactivated( $id, '2026-12-15 10:00:00' );
		$employees->deactivate( $id );
		assert( EmployeeRepository::deactivatedDate( $employees->find( $id ) ) === '2026-12-15', 'Deaktivasi ulang tidak boleh menimpa tanggal nonaktif asal.' );

		// Aktifkan kembali lewat update: tanggal dibersihkan.
		$employees->update( $id, [ 'is_active' => 1 ] );
		$row = $employees->find( $id );
		assert( (int) $row['is_active'] === 1 && EmployeeRepository::deactivatedDate( $row ) === null, 'Pengaktifan kembali harus membersihkan tanggal nonaktif.' );

		// Nonaktifkan lewat update: tanggal + riwayat tercatat.
		$employees->update( $id, [ 'is_active' => 0 ] );
		$row = $employees->find( $id );
		assert( (int) $row['is_active'] === 0 && EmployeeRepository::deactivatedDate( $row ) !== null, 'Nonaktif lewat update harus mencatat tanggal nonaktif.' );
		$history = ( new EmployeeHistoryRepository( $GLOBALS['wpdb'] ) )->listByEmployee( $id );
		$status_events = array_filter( $history, static fn ( $h ) => $h['event'] === EmployeeHistoryRepository::EVENT_STATUS_CHANGED );
		assert( count( $status_events ) >= 3, 'Setiap transisi status harus tercatat di riwayat.' );

		echo "  [PASS] test_deactivate_stamps_date_and_reactivate_clears\n";
	}

	private function test_monthly_recap_includes_mid_month_deactivated(): void {
		$this->reset();
		global $wpdb;
		$employees = $this->employees();
		$service   = new AttendanceService( $wpdb );

		$active = $employees->create( [ 'name' => 'Aktif', 'position' => 'Kenek' ] );
		$mid    = $employees->create( [ 'name' => 'Nonaktif Tengah Bulan', 'position' => 'Kenek' ] );
		$old    = $employees->create( [ 'name' => 'Nonaktif Bulan Lalu', 'position' => 'Kenek' ] );
		$legacy = $employees->create( [ 'name' => 'Nonaktif Lama Ada Absensi', 'position' => 'Kenek' ] );
		$ghost  = $employees->create( [ 'name' => 'Nonaktif Lama Tanpa Bukti', 'position' => 'Kenek' ] );

		$service->checkIn( $active, '2026-12-02 07:50:00', 'manual' );
		$service->checkIn( $mid, '2026-12-02 07:50:00', 'manual' );
		$service->checkIn( $mid, '2026-12-03 08:30:00', 'manual' );
		$service->checkIn( $legacy, '2026-12-04 07:50:00', 'manual' );

		// Baris sesudah tanggal nonaktif tidak boleh terhitung.
		$wpdb->insert( 'wp_sb_attendances', [
			'employee_id' => $mid, 'work_date' => '2026-12-20',
			'check_in' => '2026-12-20 07:50:00', 'check_out' => null,
			'method' => 'manual', 'status' => 'present',
			'created_at' => '2026-12-20 07:50:00', 'updated_at' => '2026-12-20 07:50:00',
		] );
		$wpdb->insert( 'wp_sb_attendances', [
			'employee_id' => $old, 'work_date' => '2026-12-02',
			'check_in' => '2026-12-02 07:50:00', 'check_out' => null,
			'method' => 'manual', 'status' => 'present',
			'created_at' => '2026-12-02 07:50:00', 'updated_at' => '2026-12-02 07:50:00',
		] );

		$this->force_deactivated( $mid, '2026-12-15 10:00:00' );
		$this->force_deactivated( $old, '2026-11-20 10:00:00' );
		$this->force_deactivated( $legacy, null );
		$this->force_deactivated( $ghost, null );

		$by_id = [];
		foreach ( $service->monthlyRecap( 2026, 12 ) as $row ) {
			$by_id[ (int) $row['employee_id'] ] = $row;
		}
		assert( isset( $by_id[ $active ] ), 'Rekap harus memuat karyawan aktif.' );
		assert( isset( $by_id[ $mid ] ), 'Rekap harus memuat karyawan nonaktif tengah bulan.' );
		assert( (int) $by_id[ $mid ]['hadir'] === 2, 'Hadir nonaktif tengah bulan hanya hari aktifnya (2), baris sesudah nonaktif tidak terhitung.' );
		assert( (int) $by_id[ $mid ]['terlambat'] === 1, 'Terlambat hari aktif tetap terhitung.' );
		assert( $by_id[ $mid ]['deactivated_date'] === '2026-12-15', 'Rekap harus menyebut tanggal nonaktif.' );
		assert( ! isset( $by_id[ $old ] ), 'Karyawan nonaktif sebelum periode tidak boleh muncul di rekap.' );
		assert( isset( $by_id[ $legacy ] ) && (int) $by_id[ $legacy ]['hadir'] === 1, 'Nonaktif lama tanpa tanggal tetapi ada absensi periode ini harus muncul.' );
		assert( ! isset( $by_id[ $ghost ] ), 'Nonaktif lama tanpa tanggal dan tanpa bukti aktivitas tidak boleh muncul.' );

		$jan_ids = array_column( $service->monthlyRecap( 2027, 1 ), 'employee_id' );
		assert( ! in_array( $mid, array_map( 'intval', $jan_ids ), true ), 'Bulan sesudah nonaktif, karyawan tidak muncul lagi di rekap.' );

		echo "  [PASS] test_monthly_recap_includes_mid_month_deactivated\n";
	}

	private function test_payroll_includes_mid_month_deactivated(): void {
		$this->reset();
		global $wpdb;
		$employees = $this->employees();
		$service   = new AttendanceService( $wpdb );
		$payroll   = new PayrollService( $wpdb, null, null, static fn(): string => '2027-02-01' );

		$active = $employees->create( [ 'name' => 'Aktif', 'position' => 'Kenek', 'base_salary' => 3000000 ] );
		$mid    = $employees->create( [ 'name' => 'Nonaktif Tengah Bulan', 'position' => 'Kenek', 'base_salary' => 2000000 ] );
		$old    = $employees->create( [ 'name' => 'Nonaktif Bulan Lalu', 'position' => 'Kenek', 'base_salary' => 2000000 ] );
		$legacy = $employees->create( [ 'name' => 'Nonaktif Lama Ada Absensi', 'position' => 'Kenek', 'base_salary' => 1000000 ] );
		$ghost  = $employees->create( [ 'name' => 'Nonaktif Lama Tanpa Bukti', 'position' => 'Kenek', 'base_salary' => 1000000 ] );

		$service->checkIn( $mid, '2026-12-02 07:50:00', 'manual' );
		$service->checkIn( $legacy, '2026-12-04 07:50:00', 'manual' );

		$this->force_deactivated( $mid, '2026-12-15 10:00:00' );
		$this->force_deactivated( $old, '2026-11-20 10:00:00' );
		$this->force_deactivated( $legacy, null );
		$this->force_deactivated( $ghost, null );

		$preview_ids = array_map( 'intval', array_column( $payroll->preview( '2026-12' )['items'], 'employee_id' ) );
		assert( in_array( $active, $preview_ids, true ), 'Pratinjau gaji harus memuat karyawan aktif.' );
		assert( in_array( $mid, $preview_ids, true ), 'Pratinjau gaji harus memuat karyawan nonaktif tengah bulan.' );
		assert( in_array( $legacy, $preview_ids, true ), 'Pratinjau gaji harus memuat nonaktif lama yang ada bukti absensi periode ini.' );
		assert( ! in_array( $old, $preview_ids, true ), 'Karyawan nonaktif sebelum periode tidak boleh masuk gaji.' );
		assert( ! in_array( $ghost, $preview_ids, true ), 'Nonaktif lama tanpa bukti tidak boleh masuk gaji.' );

		$processed = $payroll->process( '2026-12', 1 );
		$item_ids  = array_map( 'intval', array_column( $processed['items'], 'employee_id' ) );
		assert( in_array( $mid, $item_ids, true ), 'Proses gaji harus membuat item karyawan nonaktif tengah bulan.' );
		assert( ! in_array( $old, $item_ids, true ) && ! in_array( $ghost, $item_ids, true ), 'Proses gaji tidak boleh membuat item karyawan lama nonaktif.' );

		$jan_ids = array_map( 'intval', array_column( $payroll->process( '2027-01', 1 )['items'], 'employee_id' ) );
		assert( ! in_array( $mid, $jan_ids, true ), 'Bulan sesudah nonaktif, karyawan tidak masuk gaji lagi.' );
		assert( in_array( $active, $jan_ids, true ), 'Karyawan aktif tetap masuk gaji bulan berikutnya.' );

		echo "  [PASS] test_payroll_includes_mid_month_deactivated\n";
	}

	private function test_checkout_cross_midnight_manual(): void {
		$this->reset();
		global $wpdb;
		$employees = $this->employees();
		$service   = new AttendanceService( $wpdb );
		$id = $employees->create( [ 'name' => 'Shift Malam', 'position' => 'Kenek' ] );

		$service->checkIn( $id, '2026-12-02 22:00:00', 'manual' );
		$row = $service->checkOut( $id, '2026-12-03 02:00:00' );
		assert( $row['work_date'] === '2026-12-02', 'Pulang lintas tengah malam harus tercatat pada baris hari masuk.' );
		assert( $row['check_out'] === '2026-12-03 02:00:00', 'Jam pulang dini hari harus tersimpan apa adanya.' );
		assert( $service->getDay( $id, '2026-12-03' ) === null, 'Pulang lintas tengah malam tidak boleh membuat baris hari baru.' );

		// Hari baru tetap bisa check-in normal.
		$next = $service->checkIn( $id, '2026-12-03 08:00:00', 'manual' );
		assert( $next['work_date'] === '2026-12-03', 'Check-in hari berikutnya harus membuat baris hari itu.' );
		$service->checkOut( $id, '2026-12-03 17:00:00' );

		// Di luar jendela 24 jam ditolak jelas, baris tetap terbuka.
		$service->checkIn( $id, '2026-12-04 08:00:00', 'manual' );
		try {
			$service->checkOut( $id, '2026-12-05 09:00:00' );
			assert( false, 'Pulang lebih dari 24 jam sejak masuk harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		assert( empty( $service->getDay( $id, '2026-12-04' )['check_out'] ), 'Penolakan pulang terlambat tidak boleh menutup baris.' );
		$late = $service->checkOut( $id, '2026-12-05 07:00:00' );
		assert( $late['work_date'] === '2026-12-04' && $late['check_out'] === '2026-12-05 07:00:00', 'Pulang dalam 24 jam lintas hari harus menutup baris hari masuk.' );

		// Dinonaktifkan sesudah check-in: pulang tetap bisa dicatat.
		$service->checkIn( $id, '2026-12-06 22:00:00', 'manual' );
		$employees->deactivate( $id );
		$out = $service->checkOut( $id, '2026-12-07 01:00:00' );
		assert( $out['work_date'] === '2026-12-06' && $out['check_out'] === '2026-12-07 01:00:00', 'Karyawan yang baru dinonaktifkan tetap bisa dicatat pulangnya.' );

		echo "  [PASS] test_checkout_cross_midnight_manual\n";
	}

	private function test_scan_checkout_cross_midnight(): void {
		$this->reset();
		global $wpdb;
		$employees = $this->employees();
		$service   = new AttendanceService( $wpdb );
		$barcodes  = new BarcodeService( $wpdb );
		$scan      = new ScanService( $wpdb );
		$barcodes->create( 'Toko Utama', 'BC-MALAM', -6.2, 106.8, 100 );
		$id = $employees->create( [ 'name' => 'Scan Malam', 'position' => 'Kenek' ] );

		$in = $scan->scanCheckIn( $id, 'BC-MALAM', -6.2, 106.8, 'dev-malam', '2026-12-02 21:00:00' );
		assert( $in['action'] === 'check_in', 'Scan malam pertama harus check_in.' );

		$out = $scan->scanCheckIn( $id, 'BC-MALAM', -6.2, 106.8, 'dev-malam', '2026-12-03 02:00:00' );
		assert( $out['action'] === 'check_out', 'Scan dini hari sesudah shift malam harus check_out, bukan ditolak jam buka.' );
		assert( $out['row']['work_date'] === '2026-12-02', 'Scan pulang lintas tengah malam menutup baris hari masuk.' );
		assert( $service->getDay( $id, '2026-12-03' ) === null, 'Scan pulang dini hari tidak boleh membuat baris hari baru.' );

		// Dini hari tanpa baris terbuka: tetap ditolak jam buka.
		try {
			$scan->scanCheckIn( $id, 'BC-MALAM', -6.2, 106.8, 'dev-malam', '2026-12-03 03:00:00' );
			assert( false, 'Scan check-in dini hari tanpa baris terbuka harus ditolak jam buka.' );
		} catch ( \RuntimeException $e ) {
			assert( str_contains( $e->getMessage(), '07:00' ), 'Penolakan dini hari harus menyebut jam buka.' );
		}

		// Pagi hari baru: check-in normal.
		$morning = $scan->scanCheckIn( $id, 'BC-MALAM', -6.2, 106.8, 'dev-malam', '2026-12-03 08:00:00' );
		assert( $morning['action'] === 'check_in' && $morning['row']['work_date'] === '2026-12-03', 'Scan pagi hari baru harus check_in hari itu.' );

		// Lupa pulang kemarin + scan pagi: check-in hari ini,
		// bukan tertelan jadi pulang kemarin.
		$scan->scanCheckIn( $id, 'BC-MALAM', -6.2, 106.8, 'dev-malam', '2026-12-04 08:00:00' );
		$next = $scan->scanCheckIn( $id, 'BC-MALAM', -6.2, 106.8, 'dev-malam', '2026-12-05 08:00:00' );
		assert( $next['action'] === 'check_in' && $next['row']['work_date'] === '2026-12-05', 'Scan pagi sesudah lupa pulang harus check_in hari baru.' );

		echo "  [PASS] test_scan_checkout_cross_midnight\n";
	}

	private function test_leave_range_capped(): void {
		$this->reset();
		global $wpdb;
		$employees = $this->employees();
		$service   = new AttendanceService( $wpdb );
		$id = $employees->create( [ 'name' => 'Cuti Panjang', 'position' => 'Kenek' ] );

		try {
			$service->recordLeave( $id, 'cuti', '2027-01-01', '2028-01-02', 'Cuti sangat panjang' );
			assert( false, 'Rentang izin 367 hari harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( str_contains( $e->getMessage(), '366' ), 'Penolakan rentang harus menyebut batas 366 hari.' );
		}
		assert( $service->listLeaves() === [], 'Pengajuan yang ditolak tidak boleh membuat baris izin.' );
		assert( $service->listMonthAttendances( $id, '2027-01-01', '2027-01-31' ) === [], 'Pengajuan yang ditolak tidak boleh membuat baris absensi.' );

		try {
			AttendanceService::eachDateInRange( '2027-01-01', '2028-01-02' );
			assert( false, 'eachDateInRange di atas 366 hari harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		// Tepat 366 hari (inklusif) masih boleh.
		$leave_id = $service->recordLeave( $id, 'cuti', '2027-01-01', '2028-01-01', 'Cuti satu tahun' );
		assert( $leave_id > 0, 'Rentang tepat 366 hari harus diterima.' );
		assert( count( $service->listMonthAttendances( $id, '2027-01-01', '2027-12-31' ) ) === 365, 'Baris pending 2027 harus 365 hari.' );

		echo "  [PASS] test_leave_range_capped\n";
	}

	private function test_migration_031_backfills_deactivated_at(): void {
		$this->reset();
		global $wpdb;
		$employees = $this->employees();

		$old    = $employees->create( [ 'name' => 'Nonaktif Lama', 'position' => 'Kenek' ] );
		$filled = $employees->create( [ 'name' => 'Sudah Terisi', 'position' => 'Kenek' ] );
		$active = $employees->create( [ 'name' => 'Masih Aktif', 'position' => 'Kenek' ] );

		$this->force_deactivated( $old, null );
		$this->force_deactivated( $filled, '2026-10-01 09:00:00' );
		$wpdb->insert( 'wp_sb_employee_history', [
			'employee_id' => $old,
			'event'       => EmployeeHistoryRepository::EVENT_STATUS_CHANGED,
			'old_value'   => 'Aktif',
			'new_value'   => 'Nonaktif',
			'note'        => null,
			'changed_by'  => null,
			'created_at'  => '2026-11-20 10:00:00',
		] );

		$migration = new Migration_032_EmployeeDeactivatedAt( $wpdb, $wpdb->prefix . 'sb_' );
		$migration->up();
		$migration->up();

		assert( EmployeeRepository::deactivatedDate( $employees->find( $old ) ) === '2026-11-20', 'Migration_032 harus mengisi tanggal nonaktif dari riwayat status.' );
		assert( EmployeeRepository::deactivatedDate( $employees->find( $filled ) ) === '2026-10-01', 'Tanggal nonaktif yang sudah terisi tidak boleh ditimpa backfill.' );
		assert( EmployeeRepository::deactivatedDate( $employees->find( $active ) ) === null, 'Karyawan aktif tidak boleh diisi tanggal nonaktif.' );

		echo "  [PASS] test_migration_031_backfills_deactivated_at\n";
	}
}
