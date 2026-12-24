<?php
namespace SagaraBaja\Tests\Attendance;

use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Attendance\Services\EmployeeQrService;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

/**
 * 0.17.53: QR unik otomatis per karyawan + admin scan QR karyawan.
 */
class EmployeeQrAdminScanTest {
	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$employees = new EmployeeRepository();
		$qr        = new EmployeeQrService();
		$scan      = new ScanService();

		// Karyawan baru otomatis punya QR unik.
		$a = $employees->create( [ 'name' => 'Karyawan QR A', 'position' => 'Kasir' ] );
		$b = $employees->create( [ 'name' => 'Karyawan QR B', 'position' => 'Gudang' ] );
		$code_a = (string) ( $employees->find( $a )['qr_code'] ?? '' );
		$code_b = (string) ( $employees->find( $b )['qr_code'] ?? '' );
		assert( $code_a !== '' && str_starts_with( $code_a, 'SBQR-' ), 'Karyawan baru harus otomatis punya QR.' );
		assert( $code_b !== '' && $code_b !== $code_a, 'QR tiap karyawan harus unik.' );
		assert( $qr->ensureForEmployee( $a ) === $code_a, 'ensure tidak mengganti QR yang sudah ada.' );

		echo "  [PASS] employee_qr_" . __LINE__ . "\n";
		// Karyawan lama tanpa QR dibuatkan saat pertama dibutuhkan.
		$wpdb->update( 'wp_sb_employees', [ 'qr_code' => null ], [ 'id' => $b ] );
		$code_b2 = $qr->ensureForEmployee( $b );
		assert( $code_b2 !== '' && $code_b2 !== $code_a, 'Backfill QR karyawan lama harus jalan.' );

		echo "  [PASS] employee_qr_" . __LINE__ . "\n";
		// Admin scan: masuk lalu pulang tanpa koordinat.
		$in = $scan->adminScanQr( $code_a, '2026-12-21 07:30:00' );
		assert( $in['action'] === 'check_in' && (int) $in['employee']['id'] === $a, 'Scan admin pertama = masuk karyawan pemilik QR.' );
		assert( $in['status'] === 'present', 'Masuk 07:30 sebelum batas 08:00 = present.' );
		try {
			$scan->adminScanQr( $code_a, '2026-12-21 07:32:00' );
			assert( false, 'Scan pulang <5 menit harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		$out = $scan->adminScanQr( $code_a, '2026-12-21 17:00:00' );
		assert( $out['action'] === 'check_out', 'Scan admin kedua = pulang.' );
		try {
			$scan->adminScanQr( $code_a, '2026-12-21 18:00:00' );
			assert( false, 'Scan ketiga sesudah pulang harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}

		echo "  [PASS] employee_qr_" . __LINE__ . "\n";
		// QR tidak dikenal + sebelum jam buka + terlambat.
		try {
			$scan->adminScanQr( 'SBQR-TIDAKADA', '2026-12-21 07:30:00' );
			assert( false, 'QR tidak dikenal harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		try {
			$scan->adminScanQr( $code_b2, '2026-12-21 06:30:00' );
			assert( false, 'Check-in sebelum jam buka harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		$late = $scan->adminScanQr( $code_b2, '2026-12-21 08:30:00' );
		assert( $late['status'] === 'late', 'Masuk 08:30 sesudah batas 08:00 = late.' );

		echo "  [PASS] employee_qr_" . __LINE__ . "\n";
		// Regenerasi: kode lama mati, kode baru jalan.
		$new_code = $qr->regenerate( $b );
		assert( $new_code !== $code_b2, 'Regenerasi harus mengganti kode.' );
		assert( $qr->findEmployeeByCode( $code_b2 ) === null, 'Kode lama harus mati sesudah regenerasi.' );
		assert( (int) $qr->findEmployeeByCode( $new_code )['id'] === $b, 'Kode baru harus menunjuk karyawan yang sama.' );

		echo "  [PASS] employee_qr_" . __LINE__ . "\n";
		// Karyawan nonaktif ditolak.
		$employees->deactivate( $b );
		try {
			$scan->adminScanQr( $new_code, '2026-12-22 07:30:00' );
			assert( false, 'Karyawan nonaktif harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		echo "  [PASS] employee_qr_" . __LINE__ . "\n";
		// Pengaturan GPS lama tidak berpengaruh dan dibuang saat simpan.
		update_option( 'sb_settings', [ 'sb_attendance_admin_gps_check' => 1 ] );
		SettingsRepository::update( [ 'sb_attendance_admin_gps_check' => 1 ] );
		assert( ! array_key_exists( 'sb_attendance_admin_gps_check', SettingsRepository::defaults() ), 'Default pengaturan GPS admin harus sudah dihapus.' );
		assert( ! array_key_exists( 'sb_attendance_admin_gps_check', get_option( 'sb_settings', [] ) ), 'Nilai pengaturan GPS lama harus dibuang saat pengaturan disimpan.' );
		$scan_tanpa_koordinat = $scan->adminScanQr( $code_a, '2026-12-22 07:30:00' );
		assert( $scan_tanpa_koordinat['action'] === 'check_in', 'Scan QR oleh admin harus berhasil tanpa koordinat.' );
		echo "  [PASS] employee_qr_admin_scan_done\n";
	}
}
