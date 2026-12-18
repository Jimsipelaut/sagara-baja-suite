<?php
namespace SagaraBaja\Tests\Payroll;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_012_Payroll;
use SagaraBaja\Core\Database\Migrations\Migration_017_PayrollPayableAccount;
use SagaraBaja\Core\Database\Migrations\Migration_027_PayrollDeductionAccounts;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Payroll\Services\PayrollReportService;
use SagaraBaja\Modules\Payroll\Services\PayrollService;

/**
 * PayrollReportServiceTest — Sprint 7 Fase 4 (laporan penggajian).
 *
 * Data disiapkan lewat PayrollService seperti PayrollServiceTest
 * (proses + kunci periode Desember, kasbon, karyawan nonaktif),
 * supaya laporan diuji terhadap angka tersimpan yang sebenarnya.
 * Data karyawan memakai nama + gaji dummy saja (tanpa NIK/telepon).
 */
class PayrollReportServiceTest {
	private PayrollService $service;
	private PayrollReportService $reports;
	private EmployeeRepository $employees;
	private int $a;
	private int $b;
	private int $c;
	private int $advance_a = 0;
	private int $advance_b = 0;

	public function __construct() {
	}

	public function run(): void {
		global $wpdb;
		$wpdb->reset();

		$migration_acc = new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' );
		$migration_acc->up();
		$migration_pay = new Migration_012_Payroll( $wpdb, $wpdb->prefix . 'sb_' );
		$migration_pay->up();
		( new Migration_017_PayrollPayableAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		// Akun 2103/2104/1105 dari Migration_027 (0.17.11 Gel.5, M26) —
		// lock() periode ini memotong kasbon, jadi jurnalnya butuh 1105.
		( new Migration_027_PayrollDeductionAccounts( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$journal       = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		// Skenario memakai periode 2027-01/02: injeksi 'hari ini' sesudahnya (0.17.19 menolak proses/kunci periode masa depan).
		$this->service = new PayrollService( $wpdb, $journal, null, static fn(): string => '2027-03-01' );
		$this->reports = new PayrollReportService( $this->service );
		$this->employees = new EmployeeRepository( $wpdb );

		$this->a = $this->employees->create( [ 'name' => 'Karyawan A', 'position' => 'Kenek', 'base_salary' => 3000000 ] );
		$this->b = $this->employees->create( [ 'name' => 'Karyawan B', 'position' => 'Driver', 'base_salary' => 2000000 ] );
		$this->c = $this->employees->create( [ 'name' => 'Karyawan C', 'position' => 'Kenek' ] );

		// SEDANG Tema 7 (0.17.35): persetujuan lembur mewajibkan
		// absensi masuk pada tanggal lembur — semai kehadiran
		// untuk tanggal-tanggal lembur skenario ini.
		foreach ( [ [ $this->a, '2026-12-10' ], [ $this->b, '2026-12-15' ] ] as [ $seed_emp, $seed_date ] ) {
			$wpdb->insert( $wpdb->prefix . 'sb_attendances', [
				'employee_id' => $seed_emp, 'work_date' => $seed_date,
				'check_in' => $seed_date . ' 08:00:00', 'check_out' => $seed_date . ' 17:00:00',
				'method' => 'manual', 'notes' => null,
				'created_at' => $seed_date . ' 08:00:00', 'updated_at' => $seed_date . ' 17:00:00',
			] );
		}

		$this->test_empty_summary_for_unprocessed_period();
		$this->test_setup_overtime_and_advances();
		$this->test_summary_draft_matches_stored_items();
		$this->test_summary_locked_keeps_totals();
		$this->test_outstanding_advances_after_lock();
		$this->test_inactive_employee_excluded_from_new_summary();
		$this->test_outstanding_empty_after_february();
		$this->test_invalid_periods_rejected();
	}

	public function test_empty_summary_for_unprocessed_period(): void {
		$summary = $this->reports->periodSummary( '2026-11' );
		assert( (string) $summary['period'] === '2026-11', 'Ringkasan harus menyebut periode yang diminta.' );
		assert( $summary['status'] === null, 'Periode yang belum diproses harus berstatus null.' );
		assert( (int) $summary['employee_count'] === 0, 'Periode yang belum diproses harus 0 karyawan.' );
		assert( (int) $summary['total_gross'] === 0, 'Periode yang belum diproses harus bruto 0.' );
		assert( (int) $summary['total_deductions'] === 0, 'Periode yang belum diproses harus potongan 0.' );
		assert( (int) $summary['total_net'] === 0, 'Periode yang belum diproses harus neto 0.' );
		assert( $summary['journal_id'] === null, 'Periode yang belum diproses harus tanpa jurnal.' );
		assert( $summary['items'] === [], 'Periode yang belum diproses harus tanpa item.' );
		echo "  [PASS] test_empty_summary_for_unprocessed_period\n";
	}

	public function test_setup_overtime_and_advances(): void {
		$id_a = $this->service->requestOvertime( $this->a, '2026-12-10', 120, 'Bongkar muat malam' );
		$this->service->decideOvertime( $id_a, 'disetujui', 1 );
		$this->service->requestOvertime( $this->b, '2026-12-15', 60, 'Antar barang' );

		$this->advance_a = $this->service->requestCashAdvance( $this->a, 500000, '2026-12-05', 'Keperluan keluarga' );
		$this->service->decideCashAdvance( $this->advance_a, 'disetujui', 1 );

		$this->advance_b = $this->service->requestCashAdvance( $this->b, 5000000, '2026-12-06', 'Biaya mendesak' );
		$this->service->decideCashAdvance( $this->advance_b, 'disetujui', 1 );

		$this->service->requestCashAdvance( $this->c, 100000, '2026-12-07', 'Belum disetujui' );

		$adv_a = $this->service->findCashAdvance( $this->advance_a );
		assert( (string) ( $adv_a['status'] ?? '' ) === 'disetujui', 'Kasbon A harus berstatus disetujui sebelum proses.' );
		echo "  [PASS] test_setup_overtime_and_advances\n";
	}

	public function test_summary_draft_matches_stored_items(): void {
		$this->service->process( '2026-12', 1 );

		$summary = $this->reports->periodSummary( '2026-12' );
		assert( (string) $summary['status'] === 'draft', 'Ringkasan periode draft harus berstatus draft.' );
		assert( (int) $summary['employee_count'] === 3, 'Ringkasan Desember harus memuat 3 karyawan.' );
		assert( count( $summary['items'] ) === 3, 'Ringkasan harus memuat 3 baris item.' );
		assert( (int) $summary['total_gross'] === 5034682, 'Total bruto ringkasan harus 5034682.' );
		assert( (int) $summary['total_deductions'] === 2500000, 'Total potongan ringkasan harus 2500000.' );
		assert( (int) $summary['total_net'] === 2534682, 'Total neto ringkasan harus 2534682.' );
		assert( $summary['journal_id'] === null, 'Periode draft belum punya jurnal.' );

		$by_id = [];
		foreach ( $summary['items'] as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}
		assert( (int) $by_id[ $this->a ]['gross'] === 3034682, 'Item A harus bruto 3034682.' );
		assert( (int) $by_id[ $this->a ]['net'] === 2534682, 'Item A harus neto 2534682.' );
		assert( (int) $by_id[ $this->b ]['net'] === 0, 'Item B harus neto 0 (kasbon menelan bruto).' );
		assert( (int) array_sum( array_column( $summary['items'], 'gross' ) ) === (int) $summary['total_gross'], 'Jumlah bruto item harus sama dengan total bruto tersimpan.' );
		assert( (int) array_sum( array_column( $summary['items'], 'total_deductions' ) ) === (int) $summary['total_deductions'], 'Jumlah potongan item harus sama dengan total potongan tersimpan.' );
		assert( (int) array_sum( array_column( $summary['items'], 'net' ) ) === (int) $summary['total_net'], 'Jumlah neto item harus sama dengan total neto tersimpan.' );
		echo "  [PASS] test_summary_draft_matches_stored_items\n";
	}

	public function test_summary_locked_keeps_totals(): void {
		$locked = $this->service->lock( '2026-12', 1 );
		assert( (string) ( $locked['status'] ?? '' ) === 'terkunci', 'Periode harus terkunci.' );

		$summary = $this->reports->periodSummary( '2026-12' );
		assert( (string) $summary['status'] === 'terkunci', 'Ringkasan periode terkunci harus berstatus terkunci.' );
		assert( (int) $summary['employee_count'] === 3, 'Ringkasan terkunci harus tetap 3 karyawan.' );
		assert( (int) $summary['total_gross'] === 5034682, 'Total bruto terkunci harus tetap 5034682.' );
		assert( (int) $summary['total_deductions'] === 2500000, 'Total potongan terkunci harus tetap 2500000.' );
		assert( (int) $summary['total_net'] === 2534682, 'Total neto terkunci harus tetap 2534682.' );
		assert( ! empty( $summary['journal_id'] ), 'Ringkasan terkunci harus memuat jurnal gaji.' );
		assert( (int) $summary['journal_id'] === (int) $locked['journal_id'], 'Jurnal ringkasan harus sama dengan jurnal hasil kunci.' );
		echo "  [PASS] test_summary_locked_keeps_totals\n";
	}

	public function test_outstanding_advances_after_lock(): void {
		$outstanding = $this->reports->outstandingAdvances();
		assert( count( $outstanding ) === 1, 'Setelah kunci Desember hanya kasbon B yang masih berjalan.' );
		assert( (int) $outstanding[0]['id'] === $this->advance_b, 'Kasbon berjalan harus milik B.' );
		assert( (string) $outstanding[0]['status'] === 'dipotong', 'Kasbon B harus berstatus dipotong.' );
		assert( (int) $outstanding[0]['amount'] === 5000000, 'Kasbon B harus berjumlah 5000000.' );
		assert( (int) $outstanding[0]['deducted_amount'] === 2000000, 'Kasbon B sudah dipotong 2000000.' );
		assert( (int) $outstanding[0]['remaining'] === 3000000, 'Sisa kasbon B harus 3000000.' );

		$adv_a = $this->service->findCashAdvance( $this->advance_a );
		assert( (string) ( $adv_a['status'] ?? '' ) === 'lunas', 'Kasbon A sudah lunas — tidak boleh masuk kasbon berjalan.' );

		$new_advance = $this->service->requestCashAdvance( $this->a, 200000, '2027-01-05', 'Keperluan mendesak' );
		$this->service->decideCashAdvance( $new_advance, 'disetujui', 1 );

		$outstanding = $this->reports->outstandingAdvances();
		assert( count( $outstanding ) === 2, 'Setelah kasbon baru A disetujui, kasbon berjalan harus 2.' );
		assert( (int) $outstanding[0]['id'] === $this->advance_b, 'Kasbon berjalan urut pengajuan tertua dulu: B (Des) sebelum A (Jan).' );
		assert( (int) $outstanding[1]['id'] === $new_advance, 'Kasbon baru A harus kedua.' );
		assert( (string) $outstanding[1]['status'] === 'disetujui', 'Kasbon baru A harus berstatus disetujui.' );
		assert( (int) $outstanding[1]['remaining'] === 200000, 'Sisa kasbon baru A harus 200000.' );
		assert( (int) array_sum( array_column( $outstanding, 'remaining' ) ) === 3200000, 'Total sisa kasbon berjalan harus 3200000.' );

		$ids = array_column( $outstanding, 'id' );
		assert( ! in_array( $this->advance_a, $ids, true ), 'Kasbon A yang lunas tidak boleh masuk kasbon berjalan.' );
		echo "  [PASS] test_outstanding_advances_after_lock\n";
	}

	public function test_inactive_employee_excluded_from_new_summary(): void {
		$d = $this->employees->create( [ 'name' => 'Karyawan D', 'position' => 'Kenek', 'base_salary' => 1000000 ] );
		$this->employees->deactivate( $d );

		$jan = $this->service->process( '2027-01', 1 );
		$ids = array_column( $jan['items'], 'employee_id' );
		assert( ! in_array( $d, $ids, true ), 'Karyawan nonaktif tidak boleh masuk proses gaji Januari.' );

		$summary = $this->reports->periodSummary( '2027-01' );
		assert( (string) $summary['status'] === 'draft', 'Ringkasan Januari harus berstatus draft.' );
		assert( (int) $summary['employee_count'] === 3, 'Ringkasan Januari harus tetap 3 karyawan (A, B, C).' );
		assert( (int) $summary['total_gross'] === 5000000, 'Total bruto Januari harus 5000000.' );
		assert( (int) $summary['total_deductions'] === 2200000, 'Total potongan Januari harus 2200000 (kasbon A 200000 + kasbon B 2000000).' );
		assert( (int) $summary['total_net'] === 2800000, 'Total neto Januari harus 2800000.' );

		$by_id = [];
		foreach ( $summary['items'] as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}
		assert( (int) $by_id[ $this->a ]['cash_advance_deduction'] === 200000, 'Kasbon baru A harus dipotong 200000 di Januari.' );
		assert( (int) $by_id[ $this->a ]['net'] === 2800000, 'Neto A Januari harus 2800000.' );
		assert( (int) $by_id[ $this->b ]['cash_advance_deduction'] === 2000000, 'Sisa kasbon B dibawa ke Januari: potong lagi 2000000.' );
		assert( (int) $by_id[ $this->b ]['net'] === 0, 'Neto B Januari harus 0.' );
		echo "  [PASS] test_inactive_employee_excluded_from_new_summary\n";
	}

	public function test_outstanding_empty_after_february(): void {
		// T12 (0.17.17): Januari harus dikunci dulu agar rencana
		// kasbonnya diterapkan; Februari lalu hanya memotong sisa.
		$this->service->lock( '2027-01', 1 );
		$feb = $this->service->process( '2027-02', 1 );

		$summary = $this->reports->periodSummary( '2027-02' );
		assert( (int) $summary['total_gross'] === 5000000, 'Total bruto Februari harus 5000000.' );
		assert( (int) $summary['total_deductions'] === 1000000, 'Total potongan Februari harus 1000000 (sisa kasbon B).' );
		assert( (int) $summary['total_net'] === 4000000, 'Total neto Februari harus 4000000.' );

		$this->service->lock( '2027-02', 1 );
		$adv_b = $this->service->findCashAdvance( $this->advance_b );
		assert( (string) ( $adv_b['status'] ?? '' ) === 'lunas', 'Kasbon B harus lunas setelah Februari dikunci.' );
		assert( (int) ( $adv_b['deducted_amount'] ?? -1 ) === 5000000, 'Kasbon B total dipotong harus 5000000.' );

		$outstanding = $this->reports->outstandingAdvances();
		assert( $outstanding === [], 'Setelah semua kasbon lunas, kasbon berjalan harus kosong (kasbon C yang diajukan tidak masuk).' );
		echo "  [PASS] test_outstanding_empty_after_february\n";
	}

	public function test_invalid_periods_rejected(): void {
		try {
			$this->reports->periodSummary( '2026-13' );
			assert( false, 'Periode bulan 13 harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->reports->periodSummary( '26-12' );
			assert( false, 'Periode format pendek harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->reports->periodSummary( '' );
			assert( false, 'Periode kosong harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_invalid_periods_rejected\n";
	}
}
