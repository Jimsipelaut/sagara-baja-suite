<?php
namespace SagaraBaja\Tests\Core;

use SagaraBaja\Core\Admin\SelfTestAdmin;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Helpers\SbTime;
use SagaraBaja\Core\SelfTest\StagingDataWipe;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;

/**
 * Regresi temuan UAT menyeluruh staging 0.17.75 (24 Des 2026):
 * B3 audit log berlabel WIB tetapi jam UTC mentah;
 * B4 ringkasan absensi total mengikuti baris absensi, bukan
 *    karyawan aktif (Hadir 1, Belum Absen 0, Total 1 dari 10 aktif);
 * B5 hitungan pratinjau Uji Otomatis/Kosongkan Data terbaca sebagai
 *    jumlah dokumen (karyawan 32 vs 10 aktif; penjualan 2 vs daftar
 *    kosong) padahal total baris semua tabel terkait.
 */
class UatB3B4B5Test {

	public function run(): void {
		$this->test_b3_audit_time_displayed_wib();
		$this->test_b4_daily_summary_basis_active_employees();
		$this->test_b5_wipe_preview_detail_matches_lists();
		$this->test_b5_dashboard_sales_today_uses_store_date();
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_logged_in'] = false;
	}

	private function test_b3_audit_time_displayed_wib(): void {
		// Data lama UTC dikonversi saat tampil, termasuk lintas tanggal.
		assert( SbTime::fromUtc( '2026-12-24 06:20:00' ) === '2026-12-24 13:20:00', '06:20 UTC harus tampil 13:20 WIB.' );
		assert( SbTime::fromUtc( '2026-12-24 17:30:00' ) === '2026-12-25 00:30:00', 'Konversi UTC ke WIB harus melewati tengah malam dengan benar.' );
		assert( SbTime::fromUtc( '' ) === '' && SbTime::fromUtc( null ) === '', 'Nilai kosong tetap kosong.' );
		assert( SbTime::fromUtc( 'bukan-tanggal' ) === 'bukan-tanggal', 'Nilai tidak valid dikembalikan apa adanya.' );

		// Penyimpanan tetap UTC kanonis (urutan per id tidak berubah).
		global $wpdb;
		$wpdb->reset();
		$wpdb->inserted_rows = [];
		( new AuditLogger( $wpdb ) )->record( 'uat_b3', 'audit', '1' );
		$created = (string) ( $wpdb->inserted_rows[0]['data']['created_at'] ?? '' );
		assert( abs( strtotime( $created . ' UTC' ) - time() ) < 120, 'AuditLogger tetap menyimpan UTC.' );

		// Halaman audit menampilkan hasil konversi, bukan mentah.
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/core/Admin/AdminMenu.php' );
		assert( str_contains( $src, "SbTime::fromUtc( (string) \$log['created_at'] )" ), 'AdminMenu wajib mengonversi created_at UTC ke WIB saat tampil.' );
		assert( str_contains( $src, 'ORDER BY id DESC' ), 'Urutan audit tetap per id menurun.' );
		echo "  [PASS] test_b3_audit_time_displayed_wib\n";
	}

	private function test_b4_daily_summary_basis_active_employees(): void {
		global $wpdb;
		$wpdb->reset();
		// 10 karyawan aktif + 1 nonaktif (kasus UAT).
		for ( $i = 1; $i <= 10; $i++ ) {
			$wpdb->insert( $wpdb->prefix . 'sb_employees', [
				'id' => $i, 'employee_code' => 'KRY-' . $i, 'name' => 'Karyawan ' . $i,
				'position' => 'Kenek', 'is_active' => 1,
			] );
		}
		$wpdb->insert( $wpdb->prefix . 'sb_employees', [
			'id' => 99, 'employee_code' => 'KRY-99', 'name' => 'Nonaktif',
			'position' => 'Kenek', 'is_active' => 0,
		] );
		$date = '2026-12-24';
		// 1 hadir tepat waktu, 1 terlambat, 1 izin; sisanya belum absen.
		$wpdb->insert( $wpdb->prefix . 'sb_attendances', [ 'id' => 1, 'employee_id' => 1, 'work_date' => $date, 'check_in' => $date . ' 07:30:00', 'status' => 'present', 'method' => 'qr' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_attendances', [ 'id' => 2, 'employee_id' => 2, 'work_date' => $date, 'check_in' => $date . ' 08:30:00', 'status' => 'late', 'method' => 'qr' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_attendances', [ 'id' => 3, 'employee_id' => 3, 'work_date' => $date, 'check_in' => null, 'status' => 'excused', 'method' => 'manual' ] );
		// Baris karyawan nonaktif dan baris ganda tidak boleh menggeser total.
		$wpdb->insert( $wpdb->prefix . 'sb_attendances', [ 'id' => 4, 'employee_id' => 99, 'work_date' => $date, 'check_in' => $date . ' 07:00:00', 'status' => 'present', 'method' => 'qr' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_attendances', [ 'id' => 5, 'employee_id' => 1, 'work_date' => $date, 'check_in' => null, 'status' => 'absent', 'method' => 'manual' ] );

		$sum = ( new AttendanceService( $wpdb ) )->dailySummary( $date );
		assert( $sum['total'] === 10, 'Total harus 10 karyawan aktif, dapat ' . $sum['total'] );
		assert( $sum['hadir'] === 2, 'Hadir (termasuk terlambat) harus 2, dapat ' . $sum['hadir'] );
		assert( $sum['terlambat'] === 1, 'Terlambat subset hadir harus 1, dapat ' . $sum['terlambat'] );
		assert( $sum['izin_cuti_sakit'] === 1, 'Izin/cuti/sakit harus 1, dapat ' . $sum['izin_cuti_sakit'] );
		assert( $sum['belum_absen'] === 7, 'Belum absen = 10 - 2 - 1 = 7, dapat ' . $sum['belum_absen'] );
		assert( $sum['hadir'] + $sum['izin_cuti_sakit'] + $sum['belum_absen'] === $sum['total'], 'Ringkasan harus menjumlah ke total aktif.' );

		// Kasus persis UAT: 1 hadir dari 10 aktif, tanpa status lain.
		$wpdb->tables['wp_sb_attendances'] = [
			[ 'id' => 1, 'employee_id' => 1, 'work_date' => $date, 'check_in' => $date . ' 13:20:00', 'status' => 'late', 'method' => 'qr' ],
		];
		$sum = ( new AttendanceService( $wpdb ) )->dailySummary( $date );
		assert( $sum === [ 'date' => $date, 'total' => 10, 'hadir' => 1, 'terlambat' => 1, 'izin_cuti_sakit' => 0, 'belum_absen' => 9 ],
			'Kasus UAT harus Hadir 1, Belum Absen 9, Total 10. Dapat: ' . json_encode( $sum ) );
		echo "  [PASS] test_b4_daily_summary_basis_active_employees\n";
	}

	private function test_b5_wipe_preview_detail_matches_lists(): void {
		global $wpdb;
		$wpdb->reset();
		// Kasus UAT: 10 karyawan aktif, tetapi kelompok karyawan &
		// absensi 32 baris; kelompok penjualan 2 baris (shift),
		// dokumen penjualan 0 (daftar penjualan kosong).
		for ( $i = 1; $i <= 10; $i++ ) {
			$wpdb->insert( $wpdb->prefix . 'sb_employees', [ 'id' => $i, 'employee_code' => 'KRY-' . $i, 'name' => 'Karyawan ' . $i, 'position' => 'Kenek', 'is_active' => 1 ] );
			$wpdb->insert( $wpdb->prefix . 'sb_employee_history', [ 'id' => $i, 'employee_id' => $i ] );
		}
		for ( $i = 1; $i <= 12; $i++ ) {
			$wpdb->insert( $wpdb->prefix . 'sb_attendances', [ 'id' => $i, 'employee_id' => ( $i % 10 ) + 1, 'work_date' => '2026-12-24', 'status' => 'present', 'method' => 'qr' ] );
		}
		$wpdb->insert( $wpdb->prefix . 'sb_cashier_shifts', [ 'id' => 1, 'cashier_user_id' => 1, 'status' => 'closed' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_cashier_shifts', [ 'id' => 2, 'cashier_user_id' => 2, 'status' => 'closed' ] );

		$wipe   = new StagingDataWipe( $wpdb, 'STAGING - Sagara Baja', 'https://staging.sagarabaja.com/' );
		$detail = $wipe->counts_detail();

		$hr = $detail['Karyawan & absensi'];
		assert( $hr['total'] === 32, 'Total baris kelompok karyawan & absensi harus 32, dapat ' . $hr['total'] );
		assert( str_contains( $hr['detail'], '10 karyawan (10 aktif)' ), 'Rincian harus menyebut 10 karyawan (10 aktif): ' . $hr['detail'] );
		assert( str_contains( $hr['detail'], '12 baris absensi' ), 'Rincian harus menyebut baris absensi: ' . $hr['detail'] );

		$sales = $detail['Penjualan, retur & surat jalan'];
		assert( $sales['total'] === 2, 'Total baris kelompok penjualan harus 2, dapat ' . $sales['total'] );
		assert( str_contains( $sales['detail'], '0 dokumen penjualan' ), 'Rincian harus menyebut 0 dokumen penjualan (cocok daftar kosong): ' . $sales['detail'] );
		assert( str_contains( $sales['detail'], '2 shift kasir' ), 'Rincian harus menyebut 2 shift kasir: ' . $sales['detail'] );

		// Total rincian tetap sama dengan counts() lama (hasil wipe).
		foreach ( $wipe->counts() as $label => $count ) {
			assert( $detail[ $label ]['total'] === $count, "Total rincian {$label} harus sama dengan counts()." );
		}

		// UI pratinjau menampilkan rincian + label total baris.
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps'] = [ Capabilities::WIPE_TEST_DATA => true ];
		$html = SelfTestAdmin::render_wipe_section( 'frontend', $wipe );
		assert( str_contains( $html, 'Total baris yang akan dihapus' ), 'Kolom pratinjau harus berlabel total baris yang akan dihapus.' );
		assert( str_contains( $html, '10 karyawan (10 aktif)' ), 'Pratinjau harus menampilkan rincian karyawan aktif.' );
		assert( str_contains( $html, '0 dokumen penjualan' ), 'Pratinjau harus menampilkan 0 dokumen penjualan.' );
		echo "  [PASS] test_b5_wipe_preview_detail_matches_lists\n";
	}

	private function test_b5_dashboard_sales_today_uses_store_date(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_caps'] = [ 'sb_view_sales' => true ];
		// sale_date adalah tanggal bisnis toko (WIB); dashboard tidak
		// boleh memakai date() server (UTC di staging).
		$today = SbTime::today();
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [ 'id' => 1, 'doc_number' => 'NOT-1', 'sale_date' => $today, 'status' => 'lunas', 'grand_total' => 100000 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [ 'id' => 2, 'doc_number' => 'NOT-2', 'sale_date' => $today, 'status' => 'draft', 'grand_total' => 999999 ] );
		$sum = DashboardFrontend::sales_today_summary();
		assert( $sum['count'] === 1 && $sum['total'] === 100000, 'Penjualan hari ini (tanggal toko, terbit/lunas) harus 1 dokumen Rp100.000.' );
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/modules/dashboard/Frontend/DashboardFrontend.php' );
		assert( str_contains( $src, 'SbTime::today()' ), 'Dashboard wajib memakai tanggal toko SbTime::today().' );
		echo "  [PASS] test_b5_dashboard_sales_today_uses_store_date\n";
	}
}
