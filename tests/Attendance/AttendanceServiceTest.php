<?php
namespace SagaraBaja\Tests\Attendance;

use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

class AttendanceServiceTest {
	private AttendanceService $service;
	private EmployeeRepository $employees;
	private int $a;
	private int $b;
	private int $c;
	private int $leave_izin_id = 0;

	public function __construct() {
	}

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$this->service   = new AttendanceService();
		$this->employees = new EmployeeRepository();

		$this->a = $this->employees->create( [ 'name' => 'Karyawan A', 'position' => 'Kenek' ] );
		$this->b = $this->employees->create( [ 'name' => 'Karyawan B', 'position' => 'Driver' ] );
		$this->c = $this->employees->create( [ 'name' => 'Karyawan C', 'position' => 'Kenek' ] );

		$this->test_checkin_success();
		$this->test_checkin_duplicate_rejected();
		$this->test_checkout_without_checkin_rejected();
		$this->test_checkout_before_checkin_rejected();
		$this->test_checkout_success();
		$this->test_checkin_method_values();
		$this->test_checkin_unknown_or_inactive_employee_rejected();
		$this->test_record_leave_validation();
		$this->test_decide_leave();
		$this->test_monthly_recap();
		$this->test_checkin_on_approved_leave_rejected();
	}

	public function test_checkin_success(): void {
		$row = $this->service->checkIn( $this->a, '2026-12-02 08:05:00', 'manual' );
		assert( (int) $row['employee_id'] === $this->a, 'Check-in harus milik karyawan A.' );
		assert( $row['work_date'] === '2026-12-02', "work_date harus 2026-12-02. Didapat: " . ( $row['work_date'] ?? '-' ) );
		assert( $row['check_in'] === '2026-12-02 08:05:00', 'Jam masuk harus tersimpan apa adanya.' );
		assert( $row['method'] === 'manual', "Method harus 'manual'. Didapat: " . ( $row['method'] ?? '-' ) );
		assert( $row['status'] === 'late', "Masuk 08:05 harus berstatus 'late'. Didapat: " . ( $row['status'] ?? '-' ) );
		assert( $row['check_out'] === null, 'Jam pulang harus kosong setelah check-in.' );

		$again = $this->service->getDay( $this->a, '2026-12-02' );
		assert( $again !== null && $again['check_in'] === '2026-12-02 08:05:00', 'getDay harus membaca kembali baris check-in.' );
		assert( $this->service->getDay( $this->a, '2026-12-31' ) === null, 'getDay tanggal tanpa absensi harus null.' );
		echo "  [PASS] test_checkin_success\n";
	}

	public function test_checkin_duplicate_rejected(): void {
		try {
			$this->service->checkIn( $this->a, '2026-12-02 08:10:00', 'manual' );
			assert( false, 'Check-in ganda di hari yang sama harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		echo "  [PASS] test_checkin_duplicate_rejected\n";
	}

	public function test_checkout_without_checkin_rejected(): void {
		try {
			$this->service->checkOut( $this->b, '2026-12-02 17:00:00' );
			assert( false, 'Check-out tanpa check-in harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		echo "  [PASS] test_checkout_without_checkin_rejected\n";
	}

	public function test_checkout_before_checkin_rejected(): void {
		$this->service->checkIn( $this->c, '2026-12-03 08:00:00', 'manual' );
		try {
			$this->service->checkOut( $this->c, '2026-12-03 07:00:00' );
			assert( false, 'Check-out sebelum check-in harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		echo "  [PASS] test_checkout_before_checkin_rejected\n";
	}

	public function test_checkout_success(): void {
		$row = $this->service->checkOut( $this->a, '2026-12-02 17:05:00' );
		assert( $row['check_out'] === '2026-12-02 17:05:00', 'Jam pulang harus tersimpan apa adanya.' );
		assert( $row['check_in'] === '2026-12-02 08:05:00', 'Jam masuk harus tetap utuh setelah check-out.' );

		try {
			$this->service->checkOut( $this->a, '2026-12-02 17:30:00' );
			assert( false, 'Check-out kedua di hari yang sama harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		echo "  [PASS] test_checkout_success\n";
	}

	public function test_checkin_method_values(): void {
		$hp = $this->service->checkIn( $this->c, '2026-12-04 08:00:00', 'hp' );
		assert( $hp['method'] === 'hp', "Method 'hp' harus tersimpan." );
		assert( $hp['status'] === 'present', "Masuk tepat 08:00 harus berstatus 'present'. Didapat: " . ( $hp['status'] ?? '-' ) );

		$qr = $this->service->checkIn( $this->c, '2026-12-05 08:00:00', 'qr' );
		assert( $qr['method'] === 'qr', "Method 'qr' harus tersimpan." );

		try {
			$this->service->checkIn( $this->c, '2026-12-06 08:00:00', 'fingerprint' );
			assert( false, 'Method absensi yang tidak dikenal harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_checkin_method_values\n";
	}

	public function test_checkin_unknown_or_inactive_employee_rejected(): void {
		try {
			$this->service->checkIn( 999999, '2026-12-02 08:00:00', 'manual' );
			assert( false, 'Check-in karyawan yang tidak ada harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		$this->employees->deactivate( $this->b );
		try {
			$this->service->checkIn( $this->b, '2026-12-02 08:00:00', 'manual' );
			assert( false, 'Check-in karyawan nonaktif harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_checkin_unknown_or_inactive_employee_rejected\n";
	}

	public function test_record_leave_validation(): void {
		$id = $this->service->recordLeave( $this->a, 'izin', '2026-12-07', '2026-12-07', 'Keperluan keluarga' );
		assert( $id > 0, 'ID pengajuan izin harus > 0.' );
		$this->leave_izin_id = $id;

		$leave = $this->service->findLeave( $id );
		assert( $leave !== null && $leave['status'] === 'diajukan', 'Pengajuan baru harus berstatus diajukan.' );
		assert( $leave['type'] === 'izin' && $leave['start_date'] === '2026-12-07' && $leave['end_date'] === '2026-12-07', 'Isi pengajuan harus tersimpan apa adanya.' );

		$pending = $this->service->getDay( $this->a, '2026-12-07' );
		assert( $pending !== null && $pending['status'] === 'pending_excused', "Pengajuan harus membuat baris pending_excused. Didapat: " . ( $pending['status'] ?? '-' ) );
		assert( empty( $pending['check_in'] ), 'Baris pending tidak boleh punya jam masuk.' );

		try {
			$this->service->recordLeave( $this->a, 'izin', '2026-12-12', '2026-12-12', '' );
			assert( false, 'Pengajuan tanpa keterangan harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		try {
			$this->service->recordLeave( $this->a, 'izin', '2026-12-12', '2026-12-12', 'Keperluan keluarga', 'bukti.exe' );
			assert( false, 'Lampiran dengan ekstensi yang tidak diizinkan harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		try {
			$this->service->recordLeave( $this->a, 'cuti', '2026-12-02', '2026-12-02', 'Cuti mendadak' );
			assert( false, 'Pengajuan pada hari yang sudah ada absensi harus ditolak saat pengajuan.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}

		try {
			$this->service->recordLeave( $this->a, 'cuti', '2026-12-10', '2026-12-09', null );
			assert( false, 'Tanggal selesai sebelum tanggal mulai harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		try {
			$this->service->recordLeave( $this->a, 'libur', '2026-12-10', '2026-12-10', null );
			assert( false, 'Jenis izin/cuti yang tidak dikenal harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		try {
			$this->service->recordLeave( $this->a, 'izin', '2026-12-32', '2026-12-32', null );
			assert( false, 'Tanggal pengajuan yang tidak valid harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		try {
			$this->service->recordLeave( 999999, 'izin', '2026-12-10', '2026-12-10', null );
			assert( false, 'Pengajuan untuk karyawan yang tidak ada harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_record_leave_validation\n";
	}

	public function test_decide_leave(): void {
		$this->service->decideLeave( $this->leave_izin_id, 'disetujui', 1 );
		$approved = $this->service->findLeave( $this->leave_izin_id );
		assert( $approved !== null && $approved['status'] === 'disetujui', 'Pengajuan yang disetujui harus berstatus disetujui.' );
		assert( (int) $approved['decided_by'] === 1, 'decided_by harus tercatat.' );
		assert( ! empty( $approved['decided_at'] ), 'decided_at harus tercatat.' );
		$excused = $this->service->getDay( $this->a, '2026-12-07' );
		assert( $excused !== null && $excused['status'] === 'excused', "Baris pending harus berubah jadi 'excused' setelah disetujui. Didapat: " . ( $excused['status'] ?? '-' ) );

		$rejected_id = $this->service->recordLeave( $this->a, 'cuti', '2026-12-09', '2026-12-09', 'Cuti keluarga' );
		assert( $this->service->getDay( $this->a, '2026-12-09' ) !== null, 'Pengajuan cuti harus membuat baris pending.' );
		$this->service->decideLeave( $rejected_id, 'ditolak', 1 );
		$rejected = $this->service->findLeave( $rejected_id );
		assert( $rejected !== null && $rejected['status'] === 'ditolak', 'Pengajuan yang ditolak harus berstatus ditolak.' );
		assert( $this->service->getDay( $this->a, '2026-12-09' ) === null, 'Baris pending harus dihapus setelah pengajuan ditolak.' );

		$sick_id = $this->service->recordLeave( $this->c, 'sakit', '2026-12-15', '2026-12-16', 'Demam' );
		$this->service->decideLeave( $sick_id, 'disetujui', 1 );
		assert( $this->service->getDay( $this->c, '2026-12-15' )['status'] === 'sick', 'Hari pertama sakit harus berstatus sick.' );
		assert( $this->service->getDay( $this->c, '2026-12-16' )['status'] === 'sick', 'Hari kedua sakit harus berstatus sick.' );

		try {
			$this->service->decideLeave( $this->leave_izin_id, 'ditolak', 1 );
			assert( false, 'Putusan kedua atas pengajuan yang sama harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}

		try {
			$this->service->decideLeave( $rejected_id, 'mungkin', 1 );
			assert( false, 'Keputusan selain disetujui/ditolak harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		try {
			$this->service->decideLeave( 999999, 'disetujui', 1 );
			assert( false, 'Putusan atas pengajuan yang tidak ada harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		$clash_id = $this->service->recordLeave( $this->a, 'cuti', '2026-12-11', '2026-12-11', 'Cuti mendadak' );
		global $wpdb;
		$wpdb->insert( 'wp_sb_attendances', [
			'employee_id' => $this->a,
			'work_date'   => '2026-12-11',
			'check_in'    => '2026-12-11 08:00:00',
			'check_out'   => null,
			'method'      => 'manual',
			'status'      => 'present',
			'created_at'  => '2026-12-11 08:00:00',
			'updated_at'  => '2026-12-11 08:00:00',
		] );
		$inserted_id = (int) $wpdb->insert_id;
		try {
			$this->service->decideLeave( $clash_id, 'disetujui', 1 );
			assert( false, 'Menyetujui cuti yang bentrok dengan hari sudah check-in harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		$still = $this->service->findLeave( $clash_id );
		assert( $still !== null && $still['status'] === 'diajukan', 'Pengajuan yang gagal disetujui harus tetap diajukan.' );
		$wpdb->delete( 'wp_sb_attendances', [ 'id' => $inserted_id ] );
		$this->service->decideLeave( $clash_id, 'ditolak', 1 );
		echo "  [PASS] test_decide_leave\n";
	}

	public function test_monthly_recap(): void {
		$this->service->checkIn( $this->a, '2026-12-01 07:50:00', 'manual' );

		$cuti_id = $this->service->recordLeave( $this->a, 'cuti', '2026-12-08', '2026-12-08', 'Cuti tahunan' );
		$this->service->decideLeave( $cuti_id, 'disetujui', 1 );

		$rows = $this->service->monthlyRecap( 2026, 12 );
		$by_id = [];
		foreach ( $rows as $row ) {
			$by_id[ (int) $row['employee_id'] ] = $row;
		}

		assert( isset( $by_id[ $this->a ] ), 'Rekap harus memuat karyawan A.' );
		$a = $by_id[ $this->a ];
		assert( (int) $a['hadir'] === 2, "Karyawan A harus hadir 2 hari. Didapat: {$a['hadir']}" );
		assert( (int) $a['terlambat'] === 1, "Karyawan A harus terlambat 1 hari (masuk 08:05). Didapat: {$a['terlambat']}" );
		assert( (int) $a['izin'] === 1, "Karyawan A harus izin 1 hari. Didapat: {$a['izin']}" );
		assert( (int) $a['cuti'] === 1, "Karyawan A harus cuti 1 hari. Didapat: {$a['cuti']}" );
		assert( (int) $a['sakit'] === 0, "Karyawan A harus sakit 0 hari. Didapat: {$a['sakit']}" );

		assert( isset( $by_id[ $this->c ] ), 'Rekap harus memuat karyawan C.' );
		$c = $by_id[ $this->c ];
		assert( (int) $c['hadir'] === 3, "Karyawan C harus hadir 3 hari. Didapat: {$c['hadir']}" );
		assert( (int) $c['terlambat'] === 0, "Karyawan C masuk tepat 08:00, tidak boleh dihitung terlambat. Didapat: {$c['terlambat']}" );

		// 0.17.19 batch B: B dinonaktifkan di tengah bulan rekap
		// ini (tanggal nonaktif = hari ini), jadi hari aktifnya
		// tetap ter-rekap — sebelumnya ia hilang dari rekap.
		// Karyawan yang nonaktif SEBELUM bulan rekap tetap tidak
		// muncul (lihat AuditSedangBJabatanHrTest).
		assert( isset( $by_id[ $this->b ] ), 'Karyawan B yang nonaktif tengah bulan harus tetap muncul di rekap.' );
		assert( (int) $by_id[ $this->b ]['is_active'] === 0, 'Baris rekap B harus menandai status nonaktif.' );

		try {
			$this->service->monthlyRecap( 2026, 13 );
			assert( false, 'Bulan rekap yang tidak valid harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_monthly_recap\n";
	}

	public function test_checkin_on_approved_leave_rejected(): void {
		$leave_id = $this->service->recordLeave( $this->a, 'izin', '2026-12-10', '2026-12-10', 'Keperluan keluarga' );
		$this->service->decideLeave( $leave_id, 'disetujui', 1 );

		try {
			$this->service->checkIn( $this->a, '2026-12-10 08:00:00', 'manual' );
			assert( false, 'Check-in pada tanggal cuti yang sudah disetujui harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		$day = $this->service->getDay( $this->a, '2026-12-10' );
		assert( $day !== null && $day['status'] === 'excused' && empty( $day['check_in'] ), 'Tanggal cuti yang disetujui harus tetap berstatus excused tanpa jam masuk.' );
		echo "  [PASS] test_checkin_on_approved_leave_rejected\n";
	}
}
