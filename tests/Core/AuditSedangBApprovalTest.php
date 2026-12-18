<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_011_Attendance;
use SagaraBaja\Core\Database\Migrations\Migration_012_Payroll;
use SagaraBaja\Core\Database\Migrations\Migration_014_PayrollComponents;
use SagaraBaja\Core\Database\Migrations\Migration_017_PayrollPayableAccount;
use SagaraBaja\Core\Database\Migrations\Migration_027_PayrollDeductionAccounts;
use SagaraBaja\Core\Database\Migrations\Migration_031_ApprovalRequestedBy;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Payroll\Services\PayrollComponentService;
use SagaraBaja\Modules\Payroll\Services\PayrollService;

/**
 * AuditSedangBApprovalTest — kelompok SEDANG audit logika 8 Des 2026,
 * batch B butir 1 (0.17.19): persetujuan/HR payroll.
 *
 * - Pembuat (requested_by, Migration_031) dan pemilik pengajuan
 *   (sb_employees.user_id) tidak bisa memutuskan pengajuan kasbon/
 *   lembur/izin sendiri; orang lain bisa. Tanpa pengecualian Owner.
 * - Kasbon karyawan yang sudah nonaktif tidak bisa disetujui
 *   (penolakan tetap boleh, tanpa jurnal).
 * - Lembur kumulatif per hari maksimal 1440 menit (diajukan +
 *   disetujui saat pengajuan; total disetujui saat persetujuan).
 * - Lembur bertanggal di periode gaji terkunci ditolak saat
 *   diajukan dan saat disetujui.
 * - Periode gaji masa depan tidak bisa diproses/dikunci.
 * - Kode komponen bpjs/pph21 terkunci (tidak bisa diganti, diambil
 *   komponen lain, diubah jenisnya, atau dihapus) agar klasifikasi
 *   jurnal Hutang BPJS 2103 / Hutang PPh 21 2104 tidak putus diam-diam.
 */
class AuditSedangBApprovalTest {

	public function run(): void {
		$this->test_migrasi_031_requested_by();
		$this->test_pembuat_tidak_bisa_memutuskan_sendiri();
		$this->test_pemilik_tidak_bisa_memutuskan_sendiri();
		$this->test_kasbon_karyawan_nonaktif_tidak_bisa_disetujui();
		$this->test_lembur_kumulatif_harian();
		$this->test_lembur_periode_terkunci_ditolak();
		$this->test_periode_masa_depan_ditolak();
		$this->test_kode_bpjs_pph21_terkunci();
		$this->test_klasifikasi_bpjs_ke_hutang_titipan();
	}

	// ── Setup ────────────────────────────────────────────────────────────

	/**
	 * @return array{0:\MockWPDB,1:PayrollService,2:AttendanceService,3:EmployeeRepository,4:JournalService,5:PayrollComponentService}
	 */
	private function freshServices( string $today = '2027-01-10' ): array {
		global $wpdb;
		$wpdb = new \MockWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_011_Attendance( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_012_Payroll( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_014_PayrollComponents( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_017_PayrollPayableAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_027_PayrollDeductionAccounts( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$journal    = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		$payroll    = new PayrollService( $wpdb, $journal, null, static fn(): string => $today );
		$attendance = new AttendanceService( $wpdb );
		$employees  = new EmployeeRepository( $wpdb );
		$components = new PayrollComponentService( $wpdb );
		return [ $wpdb, $payroll, $attendance, $employees, $journal, $components ];
	}

	// SEDANG Tema 7 (0.17.35): persetujuan lembur mewajibkan
	// absensi masuk pada tanggal lembur.
	private function seedAttendance( $wpdb, int $emp, string $date ): void {
		$wpdb->insert( $wpdb->prefix . 'sb_attendances', [
			'employee_id' => $emp, 'work_date' => $date,
			'check_in' => $date . ' 08:00:00', 'check_out' => $date . ' 17:00:00',
			'method' => 'manual', 'notes' => null,
			'created_at' => $date . ' 08:00:00', 'updated_at' => $date . ' 17:00:00',
		] );
	}

	private function expectThrows( callable $fn, string $class, string $message ): void {
		try {
			$fn();
		} catch ( \Throwable $e ) {
			assert( $e instanceof $class, $message . ' (dapat ' . get_class( $e ) . ': ' . $e->getMessage() . ')' );
			return;
		}
		assert( false, $message );
	}

	// ── Tes ──────────────────────────────────────────────────────────────

	private function test_migrasi_031_requested_by(): void {
		global $wpdb;
		$wpdb = new \MockWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		( new Migration_031_ApprovalRequestedBy( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$alters = array_values( array_filter(
			$wpdb->queries,
			static fn( $q ) => str_contains( (string) $q, 'ADD COLUMN `requested_by`' )
		) );
		assert( count( $alters ) === 3, 'Migration_031 harus menambah requested_by ke 3 tabel pengajuan.' );
		foreach ( [ 'sb_leaves', 'sb_cash_advances', 'sb_overtime_requests' ] as $table ) {
			$found = array_filter( $alters, static fn( $q ) => str_contains( (string) $q, $table ) );
			assert( count( $found ) === 1, "Migration_031 harus menambah requested_by ke {$table}." );
		}
		echo "  [PASS] test_migrasi_031_requested_by\n";
	}

	private function test_pembuat_tidak_bisa_memutuskan_sendiri(): void {
		[ $wpdb, $payroll, $attendance, $employees ] = $this->freshServices();
		$emp = $employees->create( [ 'name' => 'Karyawan Uji', 'position' => 'Kenek', 'base_salary' => 2000000 ] );
		$this->seedAttendance( $wpdb, $emp, '2026-12-10' );

		// Kasbon dibuat user 7: user 7 tidak bisa menyetujui/menolak,
		// user 9 bisa.
		$adv = $payroll->requestCashAdvance( $emp, 300000, '2026-12-05', 'Keperluan', 7 );
		assert( (int) ( $payroll->findCashAdvance( $adv )['requested_by'] ?? 0 ) === 7, 'requested_by kasbon harus tersimpan.' );
		$this->expectThrows( fn() => $payroll->decideCashAdvance( $adv, 'disetujui', 7 ), \RuntimeException::class, 'Pembuat kasbon tidak boleh menyetujui kasbonnya sendiri.' );
		$this->expectThrows( fn() => $payroll->decideCashAdvance( $adv, 'ditolak', 7 ), \RuntimeException::class, 'Pembuat kasbon tidak boleh menolak kasbonnya sendiri.' );
		assert( $payroll->findCashAdvance( $adv )['status'] === 'diajukan', 'Kasbon harus tetap diajukan sesudah keputusan sendiri ditolak.' );
		$payroll->decideCashAdvance( $adv, 'disetujui', 9 );
		assert( $payroll->findCashAdvance( $adv )['status'] === 'disetujui', 'Orang lain harus bisa menyetujui kasbon.' );

		// Lembur dibuat user 7.
		$ot = $payroll->requestOvertime( $emp, '2026-12-10', 60, 'Bongkar muat', null, 7 );
		assert( (int) ( $payroll->findOvertimeRequest( $ot )['requested_by'] ?? 0 ) === 7, 'requested_by lembur harus tersimpan.' );
		$this->expectThrows( fn() => $payroll->decideOvertime( $ot, 'disetujui', 7 ), \RuntimeException::class, 'Pembuat lembur tidak boleh menyetujui lemburnya sendiri.' );
		$payroll->decideOvertime( $ot, 'disetujui', 9 );
		assert( $payroll->findOvertimeRequest( $ot )['status'] === 'disetujui', 'Orang lain harus bisa menyetujui lembur.' );

		// Izin dibuat user 7.
		$leave = $attendance->recordLeave( $emp, 'izin', '2026-12-14', '2026-12-14', 'Keperluan keluarga', null, 7 );
		assert( (int) ( $attendance->findLeave( $leave )['requested_by'] ?? 0 ) === 7, 'requested_by izin harus tersimpan.' );
		$this->expectThrows( fn() => $attendance->decideLeave( $leave, 'disetujui', 7 ), \RuntimeException::class, 'Pembuat izin tidak boleh menyetujui izinnya sendiri.' );
		$attendance->decideLeave( $leave, 'disetujui', 9 );
		assert( $attendance->findLeave( $leave )['status'] === 'disetujui', 'Orang lain harus bisa menyetujui izin.' );

		echo "  [PASS] test_pembuat_tidak_bisa_memutuskan_sendiri\n";
	}

	private function test_pemilik_tidak_bisa_memutuskan_sendiri(): void {
		[ $wpdb, $payroll, $attendance, $employees ] = $this->freshServices();
		// Karyawan tertaut akun login user 5; pengajuan lama tanpa
		// requested_by (dibuat tanpa parameter pembuat).
		$emp = $employees->create( [ 'name' => 'Pemilik Uji', 'position' => 'Admin', 'base_salary' => 3000000, 'user_id' => 5 ] );
		$this->seedAttendance( $wpdb, $emp, '2026-12-10' );

		$adv = $payroll->requestCashAdvance( $emp, 200000, '2026-12-05', 'Keperluan' );
		$this->expectThrows( fn() => $payroll->decideCashAdvance( $adv, 'disetujui', 5 ), \RuntimeException::class, 'Pemilik kasbon tidak boleh menyetujui kasbonnya sendiri walau tanpa requested_by.' );
		$payroll->decideCashAdvance( $adv, 'disetujui', 9 );

		$ot = $payroll->requestOvertime( $emp, '2026-12-10', 60, 'Bongkar muat' );
		$this->expectThrows( fn() => $payroll->decideOvertime( $ot, 'ditolak', 5 ), \RuntimeException::class, 'Pemilik lembur tidak boleh memutuskan lemburnya sendiri.' );
		$payroll->decideOvertime( $ot, 'disetujui', 9 );

		$leave = $attendance->recordLeave( $emp, 'cuti', '2026-12-15', '2026-12-15', 'Cuti tahunan' );
		$this->expectThrows( fn() => $attendance->decideLeave( $leave, 'disetujui', 5 ), \RuntimeException::class, 'Pemilik izin tidak boleh menyetujui izinnya sendiri.' );
		$attendance->decideLeave( $leave, 'disetujui', 9 );

		echo "  [PASS] test_pemilik_tidak_bisa_memutuskan_sendiri\n";
	}

	private function test_kasbon_karyawan_nonaktif_tidak_bisa_disetujui(): void {
		[ $wpdb, $payroll, , $employees, $journal ] = $this->freshServices();
		$emp = $employees->create( [ 'name' => 'Karyawan Keluar', 'position' => 'Kenek', 'base_salary' => 2000000 ] );
		$adv = $payroll->requestCashAdvance( $emp, 400000, '2026-12-05', 'Keperluan', 7 );
		$employees->deactivate( $emp );

		$this->expectThrows( fn() => $payroll->decideCashAdvance( $adv, 'disetujui', 9 ), \RuntimeException::class, 'Kasbon karyawan nonaktif tidak boleh disetujui.' );
		assert( $payroll->findCashAdvance( $adv )['status'] === 'diajukan', 'Kasbon nonaktif harus tetap diajukan sesudah persetujuan ditolak.' );
		assert( $journal->findByRef( 'cash_advance', $adv ) === null, 'Kasbon nonaktif yang gagal disetujui tidak boleh berjurnal.' );

		// Penolakan tetap boleh untuk membersihkan pengajuan lama.
		$payroll->decideCashAdvance( $adv, 'ditolak', 9 );
		assert( $payroll->findCashAdvance( $adv )['status'] === 'ditolak', 'Kasbon karyawan nonaktif harus tetap bisa ditolak.' );
		assert( $journal->findByRef( 'cash_advance', $adv ) === null, 'Penolakan kasbon tidak boleh berjurnal.' );

		echo "  [PASS] test_kasbon_karyawan_nonaktif_tidak_bisa_disetujui\n";
	}

	private function test_lembur_kumulatif_harian(): void {
		[ $wpdb, $payroll, , $employees ] = $this->freshServices();
		$emp = $employees->create( [ 'name' => 'Karyawan Uji', 'position' => 'Kenek', 'base_salary' => 2000000 ] );
		$this->seedAttendance( $wpdb, $emp, '2026-12-12' );

		// 1000 + 441 > 1440: pengajuan kedua ditolak walau sendiri
		// di bawah 24 jam.
		$payroll->requestOvertime( $emp, '2026-12-10', 1000, 'Shift panjang', null, 7 );
		$this->expectThrows( fn() => $payroll->requestOvertime( $emp, '2026-12-10', 441, 'Tambahan', null, 7 ), \InvalidArgumentException::class, 'Total lembur harian diajukan+disetujui tidak boleh melebihi 1440 menit.' );
		// Tepat 1440 boleh.
		$second = $payroll->requestOvertime( $emp, '2026-12-10', 440, 'Tambahan', null, 7 );
		assert( $second > 0, 'Total lembur tepat 1440 menit harus boleh diajukan.' );
		// Hari lain tidak ikut terhitung.
		$payroll->requestOvertime( $emp, '2026-12-11', 1440, 'Hari lain', null, 7 );
		// Pengajuan yang ditolak tidak memakan jatah hari itu.
		$payroll->decideOvertime( $second, 'ditolak', 9 );
		$payroll->requestOvertime( $emp, '2026-12-10', 440, 'Pengganti', null, 7 );

		// Baris lama yang masuk sebelum batas kumulatif ada (insert
		// langsung): persetujuan kedua yang membuat total disetujui
		// > 1440 ditolak, penolakannya tetap boleh.
		foreach ( [ 1000, 1000 ] as $minutes ) {
			$wpdb->insert( $wpdb->prefix . 'sb_overtime_requests', [
				'employee_id' => $emp, 'work_date' => '2026-12-12', 'minutes' => $minutes,
				'reason' => 'Baris lama', 'status' => 'diajukan',
				'created_at' => '2026-12-01 08:00:00', 'updated_at' => '2026-12-01 08:00:00',
			] );
		}
		$legacy = array_values( array_filter(
			$payroll->listOvertimeRequests( 'diajukan' ),
			static fn( $r ) => (string) $r['work_date'] === '2026-12-12'
		) );
		assert( count( $legacy ) === 2, 'Harus ada 2 baris lembur lama.' );
		$payroll->decideOvertime( (int) $legacy[0]['id'], 'disetujui', 9 );
		$this->expectThrows( fn() => $payroll->decideOvertime( (int) $legacy[1]['id'], 'disetujui', 9 ), \RuntimeException::class, 'Persetujuan yang membuat total lembur disetujui > 1440 menit sehari harus ditolak.' );
		$payroll->decideOvertime( (int) $legacy[1]['id'], 'ditolak', 9 );

		echo "  [PASS] test_lembur_kumulatif_harian\n";
	}

	private function test_lembur_periode_terkunci_ditolak(): void {
		[ , $payroll, , $employees ] = $this->freshServices();
		$emp = $employees->create( [ 'name' => 'Karyawan Uji', 'position' => 'Kenek', 'base_salary' => 2000000 ] );

		// Pengajuan dibuat sebelum periode dikunci, lalu periode
		// dikunci: persetujuan sesudahnya ditolak, penolakan boleh.
		$ot = $payroll->requestOvertime( $emp, '2026-12-10', 60, 'Bongkar muat', null, 7 );
		$payroll->process( '2026-12', 9 );
		$payroll->lock( '2026-12', 9 );

		$this->expectThrows( fn() => $payroll->decideOvertime( $ot, 'disetujui', 9 ), \InvalidArgumentException::class, 'Lembur pada periode gaji terkunci tidak boleh disetujui.' );
		assert( $payroll->findOvertimeRequest( $ot )['status'] === 'diajukan', 'Lembur periode terkunci harus tetap diajukan sesudah persetujuan ditolak.' );
		$payroll->decideOvertime( $ot, 'ditolak', 9 );
		assert( $payroll->findOvertimeRequest( $ot )['status'] === 'ditolak', 'Lembur periode terkunci harus tetap bisa ditolak.' );

		// Pengajuan baru bertanggal di periode terkunci langsung
		// ditolak; tanggal di periode berikutnya yang belum
		// terkunci tetap boleh.
		$this->expectThrows( fn() => $payroll->requestOvertime( $emp, '2026-12-20', 60, 'Terlambat', null, 7 ), \InvalidArgumentException::class, 'Pengajuan lembur pada periode gaji terkunci harus ditolak.' );
		$next = $payroll->requestOvertime( $emp, '2027-01-05', 60, 'Periode berikut', null, 7 );
		assert( $next > 0, 'Lembur periode berikutnya yang belum terkunci harus boleh diajukan.' );

		echo "  [PASS] test_lembur_periode_terkunci_ditolak\n";
	}

	private function test_periode_masa_depan_ditolak(): void {
		[ $wpdb, $payroll, , $employees ] = $this->freshServices( '2026-12-08' );
		$employees->create( [ 'name' => 'Karyawan Uji', 'position' => 'Kenek', 'base_salary' => 2000000 ] );

		$this->expectThrows( fn() => $payroll->process( '2027-01', 9 ), \InvalidArgumentException::class, 'Proses periode gaji masa depan harus ditolak.' );
		assert( $payroll->findPeriod( '2027-01' ) === null, 'Periode masa depan yang ditolak tidak boleh tersimpan.' );
		$this->expectThrows( fn() => $payroll->lock( '2027-01', 9 ), \InvalidArgumentException::class, 'Kunci periode gaji masa depan harus ditolak.' );

		// Draft masa depan lama (insert langsung) juga tidak bisa
		// dikunci.
		$wpdb->insert( $wpdb->prefix . 'sb_payroll_periods', [
			'period' => '2027-02', 'status' => 'draft', 'total_gross' => 0,
			'total_deductions' => 0, 'total_net' => 0,
			'created_at' => '2026-12-08 08:00:00', 'updated_at' => '2026-12-08 08:00:00',
		] );
		$this->expectThrows( fn() => $payroll->lock( '2027-02', 9 ), \InvalidArgumentException::class, 'Draft periode masa depan tidak boleh dikunci.' );
		assert( $payroll->findPeriod( '2027-02' )['status'] === 'draft', 'Draft masa depan harus tetap draft sesudah kunci ditolak.' );

		// Bulan berjalan boleh diproses + dikunci; pratinjau masa
		// depan tetap boleh (murni hitung, tanpa menulis).
		$preview = $payroll->preview( '2027-01' );
		assert( (string) $preview['period'] === '2027-01', 'Pratinjau periode masa depan tetap boleh.' );
		$result = $payroll->process( '2026-12', 9 );
		assert( (string) $result['status'] === 'draft', 'Proses bulan berjalan harus boleh.' );
		$locked = $payroll->lock( '2026-12', 9 );
		assert( (string) $locked['status'] === 'terkunci', 'Kunci bulan berjalan harus boleh.' );

		echo "  [PASS] test_periode_masa_depan_ditolak\n";
	}

	private function test_kode_bpjs_pph21_terkunci(): void {
		[ , , , , , $components ] = $this->freshServices();
		$bpjs  = $components->getComponentByCode( 'bpjs' );
		$pph21 = $components->getComponentByCode( 'pph21' );
		assert( $bpjs !== null && $pph21 !== null, 'Seed bpjs/pph21 harus ada.' );

		// Ganti kode terlarang ditolak walau komponen belum dipakai.
		$this->expectThrows( fn() => $components->updateComponent( (int) $bpjs['id'], [ 'code' => 'bpjs_kesehatan' ] ), \RuntimeException::class, 'Kode bpjs tidak boleh diganti.' );
		$this->expectThrows( fn() => $components->updateComponent( (int) $pph21['id'], [ 'code' => 'pajak' ] ), \RuntimeException::class, 'Kode pph21 tidak boleh diganti.' );
		assert( (string) $components->getComponent( (int) $bpjs['id'] )['code'] === 'bpjs', 'Kode bpjs harus tetap bpjs sesudah penggantian ditolak.' );

		// Komponen lain tidak boleh mengambil kode terlarang.
		$lain = $components->createComponent( [ 'code' => 'potongan_lain', 'name' => 'Potongan Lain', 'kind' => 'potongan', 'calc_type' => 'manual' ] );
		$this->expectThrows( fn() => $components->updateComponent( $lain, [ 'code' => 'bpjs' ] ), \RuntimeException::class, 'Komponen lain tidak boleh mengambil kode bpjs.' );

		// Jenis dan penghapusan komponen terlarang juga terkunci.
		$this->expectThrows( fn() => $components->updateComponent( (int) $bpjs['id'], [ 'kind' => 'lembur', 'calc_type' => 'pengali', 'calc_value' => 1 ] ), \RuntimeException::class, 'Jenis komponen bpjs tidak boleh diubah menjadi lembur.' );
		$this->expectThrows( fn() => $components->deleteComponent( (int) $bpjs['id'] ), \RuntimeException::class, 'Komponen bpjs tidak boleh dihapus.' );
		$this->expectThrows( fn() => $components->deleteComponent( (int) $pph21['id'] ), \RuntimeException::class, 'Komponen pph21 tidak boleh dihapus.' );

		// Nama + kode yang sama tetap boleh diubah (form handler
		// mengirim kind/calc_type penuh).
		$updated = $components->updateComponent( (int) $bpjs['id'], [
			'code' => 'bpjs', 'name' => 'BPJS Kesehatan', 'kind' => 'potongan', 'calc_type' => 'manual',
		] );
		assert( (string) $updated['name'] === 'BPJS Kesehatan', 'Nama komponen bpjs harus boleh diubah.' );
		assert( (string) $updated['code'] === 'bpjs', 'Kode bpjs harus tetap bpjs.' );

		// Membuat kode terlarang sebagai lembur ditolak; sebagai
		// potongan (memulihkan seed hilang) boleh.
		// DB kosong untuk jalur pembuatan kode terlarang.
		global $wpdb;
		$wpdb = new \MockWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		$empty = new PayrollComponentService( $wpdb );
		$this->expectThrows( fn() => $empty->createComponent( [ 'code' => 'bpjs', 'name' => 'BPJS', 'kind' => 'lembur', 'calc_type' => 'pengali', 'calc_value' => 1 ] ), \InvalidArgumentException::class, 'Kode bpjs tidak boleh dibuat sebagai lembur.' );
		$id = $empty->createComponent( [ 'code' => 'bpjs', 'name' => 'BPJS', 'kind' => 'potongan', 'calc_type' => 'manual' ] );
		assert( $id > 0, 'Kode bpjs sebagai potongan harus boleh dibuat.' );

		echo "  [PASS] test_kode_bpjs_pph21_terkunci\n";
	}

	private function test_klasifikasi_bpjs_ke_hutang_titipan(): void {
		[ , $payroll, , $employees, $journal, $components ] = $this->freshServices();
		$emp = $employees->create( [ 'name' => 'Karyawan Uji', 'position' => 'Kenek', 'base_salary' => 3000000 ] );
		$bpjs = $components->getComponentByCode( 'bpjs' );
		assert( $bpjs !== null, 'Komponen bpjs harus ada dari seed.' );

		$result = $payroll->process( '2026-12', 9 );
		$item   = $result['items'][0];
		$payroll->updateDraftItem( (int) $item['id'], [ 'components' => [ (int) $bpjs['id'] => 50000 ] ] );
		$payroll->lock( '2026-12', 9 );

		$journal_row = $journal->findByRef( 'payroll', (int) $result['id'] );
		assert( $journal_row !== null, 'Jurnal gaji harus ada sesudah kunci.' );
		$accounts = [];
		foreach ( $journal->listAccounts() as $acc ) {
			$accounts[ (int) $acc['id'] ] = (string) $acc['code'];
		}
		$credit_2103 = 0;
		foreach ( $journal_row['lines'] as $line ) {
			if ( ( $accounts[ (int) $line['account_id'] ] ?? '' ) === '2103' ) {
				$credit_2103 += (int) $line['credit'];
			}
		}
		assert( $credit_2103 === 50000, 'Potongan komponen bpjs harus dikreditkan ke Hutang BPJS 2103.' );
		assert( (int) $emp > 0, 'Karyawan uji harus tercipta.' );

		echo "  [PASS] test_klasifikasi_bpjs_ke_hutang_titipan\n";
	}
}
