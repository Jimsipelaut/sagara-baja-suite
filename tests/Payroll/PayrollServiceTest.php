<?php
namespace SagaraBaja\Tests\Payroll;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_012_Payroll;
use SagaraBaja\Core\Database\Migrations\Migration_017_PayrollPayableAccount;
use SagaraBaja\Core\Database\Migrations\Migration_027_PayrollDeductionAccounts;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Payroll\Services\PayrollService;
use SagaraBaja\Modules\Payroll\Services\PayslipService;

/**
 * PayrollServiceTest — Sprint 6 Fase 3.
 *
 * Data karyawan memakai nama + gaji dummy saja (tanpa NIK/telepon).
 * Bagan akun di-seed lewat Migration_008::up() dan tabel payroll lewat
 * Migration_012::up() terhadap MockWPDB (CREATE TABLE dicatat saja,
 * ALTER base_salary lewat SHOW COLUMNS yang kosong di mock).
 */
class PayrollServiceTest {
	private PayrollService $service;
	private JournalService $journal;
	private EmployeeRepository $employees;
	private int $a;
	private int $b;
	private int $c;
	private int $advance_a = 0;
	private int $advance_b = 0;
	private int $period_id_2026_12 = 0;

	public function __construct() {
	}

	public function run(): void {
		global $wpdb;
		$wpdb->reset();

		$migration_acc = new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' );
		$migration_acc->up();
		$migration_pay = new Migration_012_Payroll( $wpdb, $wpdb->prefix . 'sb_' );
		$migration_pay->up();
		// Akun Hutang Gaji 2102 datang dari Migration_017 (bukan seed 008).
		$migration_payable = new Migration_017_PayrollPayableAccount( $wpdb, $wpdb->prefix . 'sb_' );
		$migration_payable->up();
		// Akun 2103 Hutang BPJS, 2104 Hutang PPh 21, 1105 Piutang
		// Karyawan datang dari Migration_027 (0.17.11 Gel.5, M26).
		$migration_deductions = new Migration_027_PayrollDeductionAccounts( $wpdb, $wpdb->prefix . 'sb_' );
		$migration_deductions->up();

		$this->journal   = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		// Skenario memakai periode 2027-01/02: injeksi 'hari ini' sesudahnya (0.17.19 menolak proses/kunci periode masa depan).
		$this->service   = new PayrollService( $wpdb, $this->journal, null, static fn(): string => '2027-03-01' );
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

		$this->test_payable_account_migration_idempotent();
		$this->test_base_salary_and_overtime_rate();
		$this->test_overtime_request_and_decision();
		$this->test_preview_without_writing();
		$this->test_cash_advance_request_and_decision();
		$this->test_process_december();
		$this->test_preview_after_process_is_pure();
		$this->test_update_draft_item();
		$this->test_reprocess_draft_reverses_advances();
		$this->test_lock_posts_journal_and_freezes();
		$this->test_inactive_employee_excluded_and_advance_carryover();
		$this->test_invalid_periods_rejected();
		$this->test_payslip();
		$this->test_payslip_signer_from_locked_by();
		$this->test_late_overtime_approval_not_in_locked_period();
	}

	public function test_payable_account_migration_idempotent(): void {
		global $wpdb;
		$acc = $this->journal->getAccountByCode( '2102' );
		assert( $acc !== null, 'Akun 2102 Hutang Gaji harus ada setelah Migration_017.' );
		assert( $acc['name'] === 'Hutang Gaji' && $acc['type'] === 'liability' && $acc['normal_balance'] === 'credit', 'Akun 2102 harus liability saldo normal kredit.' );

		// Jalan kedua tidak boleh menggandakan akun.
		( new Migration_017_PayrollPayableAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$count = 0;
		foreach ( $wpdb->tables['wp_sb_accounts'] as $row ) {
			if ( ( $row['code'] ?? '' ) === '2102' ) {
				$count++;
			}
		}
		assert( $count === 1, 'Migration_017 harus idempoten — tepat 1 akun 2102.' );
		echo "  [PASS] test_payable_account_migration_idempotent\n";
	}

	public function test_base_salary_and_overtime_rate(): void {
		assert( $this->service->overtimeHourlyRate( 3000000 ) === 17341, 'Tarif lembur per jam harus 3000000/173 dibulatkan = 17341.' );
		assert( $this->service->overtimeHourlyRate( 0 ) === 0, 'Tarif lembur gaji 0 harus 0.' );
		assert( $this->service->overtimeHourlyRate( 2000000 ) === 11561, 'Tarif lembur per jam harus 2000000/173 dibulatkan = 11561.' );

		$this->service->setBaseSalary( $this->c, 1500000 );
		$emp = $this->employees->find( $this->c );
		assert( (int) ( $emp['base_salary'] ?? 0 ) === 1500000, 'Gaji pokok C harus tersimpan 1500000.' );
		$this->service->setBaseSalary( $this->c, 0 );

		try {
			$this->service->setBaseSalary( $this->a, -1000 );
			assert( false, 'Gaji pokok negatif harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->service->setBaseSalary( 999999, 1000000 );
			assert( false, 'Set gaji karyawan yang tidak ada harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_base_salary_and_overtime_rate\n";
	}

	public function test_overtime_request_and_decision(): void {
		$id_a = $this->service->requestOvertime( $this->a, '2026-12-10', 120, 'Bongkar muat malam' );
		$this->service->decideOvertime( $id_a, 'disetujui', 1 );

		$id_b = $this->service->requestOvertime( $this->b, '2026-12-15', 60, 'Antar barang' );

		assert( $this->service->approvedOvertimeMinutes( $this->a, '2026-12-01', '2026-12-31' ) === 120, 'Lembur A yang disetujui harus 120 menit.' );
		assert( $this->service->approvedOvertimeMinutes( $this->b, '2026-12-01', '2026-12-31' ) === 0, 'Lembur B masih diajukan, harus 0 menit.' );

		$row_b = $this->service->findOvertimeRequest( $id_b );
		assert( (string) ( $row_b['status'] ?? '' ) === 'diajukan', 'Lembur B harus berstatus diajukan.' );

		try {
			$this->service->decideOvertime( $id_a, 'ditolak', 1 );
			assert( false, 'Putusan kedua atas lembur yang sama harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		try {
			$this->service->requestOvertime( $this->a, '2026-12-11', 0 );
			assert( false, 'Lembur 0 menit harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->service->requestOvertime( $this->a, '2026-12-11', 1441 );
			assert( false, 'Lembur lebih dari 24 jam harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->service->requestOvertime( $this->a, '2026-13-01', 60 );
			assert( false, 'Tanggal lembur tidak valid harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_overtime_request_and_decision\n";
	}

	public function test_preview_without_writing(): void {
		assert( $this->service->findPeriod( '2026-12' ) === null, 'Periode 2026-12 belum diproses, harus null.' );

		$preview = $this->service->preview( '2026-12' );
		assert( count( $preview['items'] ) === 3, 'Pratinjau harus memuat 3 karyawan aktif.' );

		$by_id = [];
		foreach ( $preview['items'] as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}
		assert( (int) $by_id[ $this->a ]['overtime_minutes'] === 120, 'Pratinjau A harus 120 menit lembur.' );
		assert( (int) $by_id[ $this->a ]['overtime_amount'] === 34682, 'Lembur A harus 17341 x 2 jam = 34682.' );
		assert( (int) $by_id[ $this->a ]['gross'] === 3034682, 'Bruto A harus 3000000 + 34682.' );
		assert( (int) $by_id[ $this->a ]['net'] === 3034682, 'Neto A tanpa potongan harus sama dengan bruto.' );
		assert( (int) $by_id[ $this->b ]['overtime_amount'] === 0, 'Lembur B yang belum disetujui harus 0.' );
		assert( (int) $by_id[ $this->b ]['gross'] === 2000000, 'Bruto B harus 2000000.' );
		assert( (int) $by_id[ $this->c ]['gross'] === 0, 'Bruto C tanpa gaji pokok harus 0.' );
		assert( (int) $preview['total_gross'] === 5034682, 'Total bruto pratinjau harus 5034682.' );

		assert( $this->service->findPeriod( '2026-12' ) === null, 'Pratinjau tidak boleh menulis periode.' );
		echo "  [PASS] test_preview_without_writing\n";
	}

	public function test_cash_advance_request_and_decision(): void {
		$this->advance_a = $this->service->requestCashAdvance( $this->a, 500000, '2026-12-05', 'Keperluan keluarga' );
		$this->service->decideCashAdvance( $this->advance_a, 'disetujui', 1 );

		$this->advance_b = $this->service->requestCashAdvance( $this->b, 5000000, '2026-12-06', 'Biaya mendesak' );
		$this->service->decideCashAdvance( $this->advance_b, 'disetujui', 1 );

		$this->service->requestCashAdvance( $this->c, 100000, '2026-12-07', 'Belum disetujui' );

		$row_a = $this->service->findCashAdvance( $this->advance_a );
		assert( (string) ( $row_a['status'] ?? '' ) === 'disetujui', 'Kasbon A harus berstatus disetujui.' );
		assert( (int) ( $row_a['deducted_amount'] ?? -1 ) === 0, 'Kasbon A belum dipotong.' );

		try {
			$this->service->decideCashAdvance( $this->advance_a, 'ditolak', 1 );
			assert( false, 'Putusan kedua atas kasbon yang sama harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		try {
			$this->service->requestCashAdvance( $this->a, 0, '2026-12-08' );
			assert( false, 'Kasbon 0 harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_cash_advance_request_and_decision\n";
	}

	public function test_process_december(): void {
		$result = $this->service->process( '2026-12', 1 );
		assert( (string) ( $result['status'] ?? '' ) === 'draft', 'Periode hasil proses harus draft.' );
		assert( count( $result['items'] ) === 3, 'Proses harus membuat 3 item gaji.' );
		$this->period_id_2026_12 = (int) $result['id'];

		$by_id = [];
		foreach ( $result['items'] as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}
		assert( (int) $by_id[ $this->a ]['cash_advance_deduction'] === 500000, 'Kasbon A harus memotong 500000 dari gaji.' );
		assert( (int) $by_id[ $this->a ]['net'] === 2534682, 'Neto A harus 3034682 - 500000 = 2534682.' );
		assert( (int) $by_id[ $this->b ]['cash_advance_deduction'] === 2000000, 'Kasbon B dipotong sebatas bruto 2000000, neto tidak boleh negatif.' );
		assert( (int) $by_id[ $this->b ]['net'] === 0, 'Neto B harus 0 (kasbon menelan seluruh bruto).' );
		assert( (int) $by_id[ $this->c ]['cash_advance_deduction'] === 0, 'Kasbon C yang belum disetujui tidak boleh dipotong.' );
		assert( (int) $result['total_gross'] === 5034682, 'Total bruto periode harus 5034682.' );
		assert( (int) $result['total_deductions'] === 2500000, 'Total potongan periode harus 2500000.' );
		assert( (int) $result['total_net'] === 2534682, 'Total neto periode harus 2534682.' );

		// T12 (0.17.17): draft hanya MERENCANAKAN potongan — status
		// dan deducted_amount kasbon belum berubah sampai dikunci.
		$adv_a = $this->service->findCashAdvance( $this->advance_a );
		assert( (string) ( $adv_a['status'] ?? '' ) === 'disetujui', 'Draft: kasbon A harus tetap disetujui (belum lunas).' );
		assert( (int) ( $adv_a['deducted_amount'] ?? -1 ) === 0, 'Draft: kasbon A belum tercatat dipotong.' );
		$adv_b = $this->service->findCashAdvance( $this->advance_b );
		assert( (string) ( $adv_b['status'] ?? '' ) === 'disetujui', 'Draft: kasbon B harus tetap disetujui.' );
		assert( (int) ( $adv_b['deducted_amount'] ?? -1 ) === 0, 'Draft: kasbon B belum tercatat dipotong.' );
		echo "  [PASS] test_process_december\n";
	}

	public function test_preview_after_process_is_pure(): void {
		$preview = $this->service->preview( '2026-12' );
		$by_id   = [];
		foreach ( $preview['items'] as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}
		// T12 (0.17.17): pratinjau murni terhadap kasbon yang sudah
		// DITERAPKAN (terkunci); rencana draft bukan reservasi, jadi
		// pratinjau sesudah draft menampilkan potongan yang sama lagi.
		assert( (int) $by_id[ $this->a ]['cash_advance_deduction'] === 500000, 'Pratinjau A: draft belum mengunci, kasbon masih utuh 500000.' );
		assert( (int) $by_id[ $this->b ]['cash_advance_deduction'] === 2000000, 'Pratinjau B: kasbon 5000000, kapasitas bruto 2000000.' );
		assert( (int) $preview['total_deductions'] === 2500000, 'Total potongan pratinjau harus 2500000.' );

		$stored = $this->service->findPeriod( '2026-12' );
		assert( (int) ( $stored['total_deductions'] ?? -1 ) === 2500000, 'Pratinjau tidak boleh mengubah total tersimpan (tetap 2500000).' );
		echo "  [PASS] test_preview_after_process_is_pure\n";
	}

	public function test_update_draft_item(): void {
		$items = $this->service->listItems( $this->period_id_2026_12 );
		$by_id = [];
		foreach ( $items as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}

		$updated = $this->service->updateDraftItem( (int) $by_id[ $this->a ]['id'], [ 'bpjs_amount' => 50000 ] );
		assert( (int) $updated['bpjs_amount'] === 50000, 'BPJS A harus tersimpan 50000.' );
		assert( (int) $updated['total_deductions'] === 550000, 'Total potongan A harus 500000 kasbon + 50000 BPJS.' );
		assert( (int) $updated['net'] === 2484682, 'Neto A harus 3034682 - 550000 = 2484682.' );

		try {
			$this->service->updateDraftItem( (int) $by_id[ $this->a ]['id'], [ 'bpjs_amount' => -1 ] );
			assert( false, 'Potongan negatif harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->service->updateDraftItem( (int) $by_id[ $this->b ]['id'], [ 'bpjs_amount' => 100000 ] );
			assert( false, 'Total potongan melebihi bruto harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->service->updateDraftItem( (int) $by_id[ $this->a ]['id'], [] );
			assert( false, 'Update tanpa field harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_update_draft_item\n";
	}

	public function test_reprocess_draft_reverses_advances(): void {
		$result = $this->service->process( '2026-12', 1 );
		assert( (string) ( $result['status'] ?? '' ) === 'draft', 'Proses ulang periode draft harus tetap draft.' );
		assert( (int) $result['id'] === $this->period_id_2026_12, 'Proses ulang tidak boleh membuat periode baru.' );
		assert( count( $result['items'] ) === 3, 'Proses ulang harus tetap 3 item.' );

		$by_id = [];
		foreach ( $result['items'] as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}
		assert( (int) $by_id[ $this->a ]['bpjs_amount'] === 50000, 'Hitung ulang harus mempertahankan BPJS manual A 50000.' );
		assert( (int) $by_id[ $this->a ]['cash_advance_deduction'] === 500000, 'Kasbon A harus dipotong lagi 500000 setelah dibalik.' );
		assert( (int) $by_id[ $this->a ]['net'] === 2484682, 'Neto A setelah hitung ulang harus tetap 2484682.' );

		// T12 (0.17.17): hitung ulang draft mengganti rencana saja;
		// kasbon sendiri belum tersentuh sama sekali.
		$adv_a = $this->service->findCashAdvance( $this->advance_a );
		assert( (int) ( $adv_a['deducted_amount'] ?? -1 ) === 0, 'Kasbon A belum terpotong sebelum kunci.' );
		assert( (string) ( $adv_a['status'] ?? '' ) === 'disetujui', 'Kasbon A harus tetap disetujui sebelum kunci.' );
		$adv_b = $this->service->findCashAdvance( $this->advance_b );
		assert( (int) ( $adv_b['deducted_amount'] ?? -1 ) === 0, 'Kasbon B belum terpotong sebelum kunci.' );
		assert( (string) ( $adv_b['status'] ?? '' ) === 'disetujui', 'Kasbon B harus tetap disetujui sebelum kunci.' );
		echo "  [PASS] test_reprocess_draft_reverses_advances\n";
	}

	public function test_lock_posts_journal_and_freezes(): void {
		$locked = $this->service->lock( '2026-12', 1 );
		assert( (string) ( $locked['status'] ?? '' ) === 'terkunci', 'Periode harus terkunci.' );
		assert( ! empty( $locked['journal_id'] ), 'Periode terkunci harus punya jurnal.' );
		assert( (int) $locked['total_gross'] === 5034682, 'Total bruto terkunci harus 5034682.' );

		// T12 (0.17.17): rencana kasbon baru diterapkan saat kunci.
		$adv_a = $this->service->findCashAdvance( $this->advance_a );
		assert( (string) ( $adv_a['status'] ?? '' ) === 'lunas', 'Setelah kunci kasbon A harus lunas.' );
		assert( (int) ( $adv_a['deducted_amount'] ?? 0 ) === 500000, 'Setelah kunci kasbon A tercatat dipotong 500000.' );
		$adv_b = $this->service->findCashAdvance( $this->advance_b );
		assert( (string) ( $adv_b['status'] ?? '' ) === 'dipotong', 'Setelah kunci kasbon B harus dipotong (sisa belum lunas).' );
		assert( (int) ( $adv_b['deducted_amount'] ?? 0 ) === 2000000, 'Setelah kunci kasbon B tercatat dipotong 2000000.' );

		$journal = $this->journal->findByRef( 'payroll', $this->period_id_2026_12 );
		assert( $journal !== null, 'Jurnal gaji harus ditemukan lewat ref payroll.' );
		// 0.17.11 Gel.5 (M26): jurnal gaji dipecah per akun tujuan —
		// Dr 5102 bruto; Cr 2102 neto 2484682, Cr 2103 BPJS 50000,
		// Cr 1105 kasbon 2500000. 4 baris, tetap balance.
		assert( count( $journal['lines'] ) === 4, 'Jurnal gaji harus 4 baris.' );
		$acc_expense = $this->journal->getAccountByCode( '5102' );
		$acc_payable = $this->journal->getAccountByCode( '2102' );
		$acc_bpjs    = $this->journal->getAccountByCode( '2103' );
		$acc_emp     = $this->journal->getAccountByCode( '1105' );
		$by_account  = [];
		foreach ( $journal['lines'] as $line ) {
			$by_account[ (int) $line['account_id'] ] = $line;
		}
		assert( (int) $by_account[ (int) $acc_expense['id'] ]['debit'] === 5034682, 'Jurnal harus Dr Beban Gaji 5102 sebesar bruto.' );
		assert( (int) $by_account[ (int) $acc_payable['id'] ]['credit'] === 2484682, 'Jurnal harus Cr Hutang Gaji 2102 sebesar neto.' );
		assert( (int) $by_account[ (int) $acc_bpjs['id'] ]['credit'] === 50000, 'Jurnal harus Cr Hutang BPJS 2103 sebesar potongan BPJS.' );
		assert( (int) $by_account[ (int) $acc_emp['id'] ]['credit'] === 2500000, 'Jurnal harus Cr Piutang Karyawan 1105 sebesar potongan kasbon.' );
		assert( (string) $journal['journal_date'] === '2026-12-31', 'Jurnal gaji bertanggal akhir bulan periode.' );

		// Piutang Karyawan 1105 setelah kunci: Dr 5500000 dari dua
		// pencairan kasbon yang disetujui (500000 + 5000000) dikurangi
		// Cr 2500000 potongan kasbon periode ini = saldo debit 3000000
		// (sisa kasbon B yang belum terpotong).
		$emp_receivable_balance = 0;
		foreach ( [ $this->advance_a, $this->advance_b ] as $advance_id ) {
			$ca_journal = $this->journal->findByRef( 'cash_advance', $advance_id );
			assert( $ca_journal !== null, 'Pencairan kasbon yang disetujui harus punya jurnal.' );
			foreach ( $ca_journal['lines'] as $line ) {
				if ( (int) $line['account_id'] === (int) $acc_emp['id'] ) {
					$emp_receivable_balance += (int) $line['debit'] - (int) $line['credit'];
				}
			}
		}
		foreach ( $journal['lines'] as $line ) {
			if ( (int) $line['account_id'] === (int) $acc_emp['id'] ) {
				$emp_receivable_balance += (int) $line['debit'] - (int) $line['credit'];
			}
		}
		assert( $emp_receivable_balance === 3000000, 'Saldo Piutang Karyawan 1105 harus debit 3000000 setelah kunci.' );

		$items = $this->service->listItems( $this->period_id_2026_12 );
		foreach ( $items as $item ) {
			assert( (string) $item['status'] === 'terkunci', 'Semua item harus ikut terkunci.' );
		}

		try {
			$this->service->lock( '2026-12', 1 );
			assert( false, 'Kunci kedua harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		try {
			$this->service->process( '2026-12', 1 );
			assert( false, 'Proses periode terkunci harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		try {
			$this->service->updateDraftItem( (int) $items[0]['id'], [ 'bpjs_amount' => 1000 ] );
			assert( false, 'Ubah item periode terkunci harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		$journal_again = $this->journal->findByRef( 'payroll', $this->period_id_2026_12 );
		assert( (int) $journal_again['id'] === (int) $journal['id'], 'Tidak boleh ada jurnal kedua untuk periode yang sama.' );
		echo "  [PASS] test_lock_posts_journal_and_freezes\n";
	}

	public function test_inactive_employee_excluded_and_advance_carryover(): void {
		$d = $this->employees->create( [ 'name' => 'Karyawan D', 'position' => 'Kenek', 'base_salary' => 1000000 ] );
		$this->employees->deactivate( $d );

		$jan = $this->service->process( '2027-01', 1 );
		$ids = array_column( $jan['items'], 'employee_id' );
		assert( ! in_array( $d, $ids, true ), 'Karyawan nonaktif tidak boleh masuk proses gaji.' );
		assert( count( $jan['items'] ) === 3, 'Periode Januari harus tetap 3 item (A, B, C).' );

		$by_id = [];
		foreach ( $jan['items'] as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}
		assert( (int) $by_id[ $this->b ]['cash_advance_deduction'] === 2000000, 'Sisa kasbon B dibawa ke Januari: potong lagi 2000000.' );
		assert( (int) $by_id[ $this->b ]['net'] === 0, 'Neto B Januari harus 0.' );
		assert( (int) $by_id[ $this->a ]['bpjs_amount'] === 0, 'BPJS manual Desember tidak boleh terbawa ke Januari.' );
		assert( (int) $by_id[ $this->a ]['net'] === 3000000, 'Neto A Januari harus 3000000 (tanpa lembur/kasbon).' );

		// T12 (0.17.17): draft Januari belum menerapkan apa pun —
		// kasbon B masih tercatat potongan Desember saja sampai
		// Januari dikunci.
		$adv_b = $this->service->findCashAdvance( $this->advance_b );
		assert( (int) ( $adv_b['deducted_amount'] ?? -1 ) === 2000000, 'Draft Januari: kasbon B masih tercatat 2000000 (Desember).' );
		$this->service->lock( '2027-01', 1 );
		$adv_b = $this->service->findCashAdvance( $this->advance_b );
		assert( (int) ( $adv_b['deducted_amount'] ?? -1 ) === 4000000, 'Kasbon B total dipotong harus 4000000 setelah Januari dikunci.' );
		assert( (string) ( $adv_b['status'] ?? '' ) === 'dipotong', 'Kasbon B masih dipotong (sisa 1000000).' );

		$feb = $this->service->process( '2027-02', 1 );
		$by_id = [];
		foreach ( $feb['items'] as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}
		assert( (int) $by_id[ $this->b ]['cash_advance_deduction'] === 1000000, 'Sisa kasbon B 1000000 lunas di Februari.' );
		assert( (int) $by_id[ $this->b ]['net'] === 1000000, 'Neto B Februari harus 2000000 - 1000000.' );
		$adv_b = $this->service->findCashAdvance( $this->advance_b );
		assert( (string) ( $adv_b['status'] ?? '' ) === 'dipotong', 'Draft Februari: kasbon B belum lunas sebelum kunci.' );
		$this->service->lock( '2027-02', 1 );
		$adv_b = $this->service->findCashAdvance( $this->advance_b );
		assert( (string) ( $adv_b['status'] ?? '' ) === 'lunas', 'Kasbon B harus lunas setelah Februari dikunci.' );
		assert( (int) ( $adv_b['deducted_amount'] ?? -1 ) === 5000000, 'Kasbon B total dipotong harus 5000000.' );
		echo "  [PASS] test_inactive_employee_excluded_and_advance_carryover\n";
	}

	public function test_invalid_periods_rejected(): void {
		try {
			$this->service->preview( '2026-13' );
			assert( false, 'Periode bulan 13 harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->service->process( '26-12' );
			assert( false, 'Periode format pendek harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->service->lock( '2027-03', 1 );
			assert( false, 'Kunci periode yang belum diproses harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_invalid_periods_rejected\n";
	}

	public function test_payslip(): void {
		$items = $this->service->listItems( $this->period_id_2026_12 );
		$by_id = [];
		foreach ( $items as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}
		$payslip = $this->service->getPayslip( (int) $by_id[ $this->a ]['id'] );
		assert( (string) $payslip['period']['period'] === '2026-12', 'Slip harus dari periode 2026-12.' );
		assert( (string) $payslip['period']['status'] === 'terkunci', 'Slip harus dari periode terkunci.' );
		assert( (int) $payslip['item']['net'] === 2484682, 'Slip A harus memuat neto 2484682.' );

		$render = new PayslipService();
		$html   = $render->render( $payslip['item'], $payslip['period'], $payslip['employee'], [ 'store_name' => 'Sagara Baja', 'store_address' => 'Jl. Raya Setu' ] );
		assert( str_contains( $html, 'SLIP GAJI' ), 'Slip harus berjudul SLIP GAJI.' );
		assert( str_contains( $html, 'Desember 2026' ), 'Slip harus memuat label periode Desember 2026.' );
		assert( str_contains( $html, 'Karyawan A' ), 'Slip harus memuat nama karyawan.' );
		assert( str_contains( $html, 'Rp 2.484.682' ), 'Slip harus memuat neto terformat Rp 2.484.682.' );
		assert( str_contains( $html, '2 jam' ), 'Slip harus memuat durasi lembur 2 jam.' );
		assert( str_contains( $html, 'TERKUNCI' ), 'Slip periode terkunci harus berlabel TERKUNCI.' );
		assert( ! str_contains( $html, '<img' ), 'Tanpa store_logo, slip gaji tidak boleh memuat gambar.' );

		$html_logo = $render->render( $payslip['item'], $payslip['period'], $payslip['employee'], [ 'store_name' => 'Sagara Baja', 'store_address' => 'Jl. Raya Setu', 'store_logo' => 'https://example.test/logo.png' ] );
		assert( str_contains( $html_logo, '<img' ) && str_contains( $html_logo, 'https://example.test/logo.png' ), 'Slip gaji harus memuat logo bila store_logo terisi.' );

		assert( PayslipService::periodLabel( '2027-01' ) === 'Januari 2027', 'Label periode 2027-01 harus Januari 2027.' );
		assert( PayslipService::minutesLabel( 90 ) === '1 jam 30 menit', 'Label 90 menit harus 1 jam 30 menit.' );
		assert( PayslipService::minutesLabel( 45 ) === '45 menit', 'Label 45 menit harus 45 menit.' );
		assert( PayslipService::minutesLabel( 0 ) === '0 menit', 'Label 0 menit harus 0 menit.' );

		try {
			$this->service->getPayslip( 999999 );
			assert( false, 'Slip item yang tidak ada harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_payslip\n";
	}

	/**
	 * Penanda tangan slip gaji (0.17.8): "Diterima oleh" tetap snapshot
	 * nama karyawan di item; "Hormat Kami" diisi pengunci periode
	 * (locked_by) — nama karyawan tertaut bila ada, bila belum
	 * tertaut label perannya; periode belum terkunci tetap garis
	 * kosong.
	 */
	public function test_payslip_signer_from_locked_by(): void {
		global $wpdb;
		$prev_users = $GLOBALS['_mock_users'] ?? [];
		$GLOBALS['_mock_users'] = [
			1 => [ 'display_name' => 'Ramdan Owner', 'user_login' => 'ramdan', 'roles' => [ Roles::ROLE_OWNER ] ],
			2 => [ 'display_name' => 'Andi Admin', 'user_login' => 'andi', 'roles' => [ Roles::ROLE_ADMIN ] ],
		];
		$wpdb->insert( $wpdb->prefix . 'sb_employees', [
			'id'            => 900,
			'employee_code' => 'KRY-900',
			'name'          => 'Ramdan Fauzi',
			'position'      => 'Owner',
			'user_id'       => 1,
			'is_active'     => 1,
		] );

		$item = [
			'employee_code' => 'KRY-001', 'name' => 'Karyawan A', 'position' => 'Kenek',
			'status' => 'terkunci', 'base_salary' => 3000000, 'overtime_minutes' => 0,
			'overtime_amount' => 0, 'gross' => 3000000, 'cash_advance_deduction' => 0,
			'bpjs_amount' => 0, 'pph21_amount' => 0, 'other_deduction' => 0,
			'total_deductions' => 0, 'net' => 3000000,
		];
		$store  = [ 'store_name' => 'Sagara Baja', 'store_address' => 'Jl. Raya Setu' ];
		$render = new PayslipService();

		$seg = static fn ( string $html, string $label ): string => substr( $html, (int) strpos( $html, $label ), 300 );

		// Pengunci tertaut ke karyawan → nama karyawan.
		$period = [ 'period' => '2026-12', 'status' => 'terkunci', 'locked_by' => 1 ];
		$html   = $render->render( $item, $period, null, $store, $wpdb );
		assert( str_contains( $seg( $html, 'Hormat Kami,' ), '( Ramdan Fauzi )' ), 'Hormat Kami harus memuat nama karyawan pengunci (Ramdan Fauzi).' );
		assert( str_contains( $seg( $html, 'Diterima oleh,' ), '( Karyawan A )' ), 'Diterima oleh harus tetap snapshot nama karyawan di item.' );

		// Pengunci belum tertaut → label perannya saja, bukan display_name.
		$period = [ 'period' => '2026-12', 'status' => 'terkunci', 'locked_by' => 2 ];
		$html   = $render->render( $item, $period, null, $store, $wpdb );
		assert( str_contains( $seg( $html, 'Hormat Kami,' ), '( Admin )' ), "Pengunci tanpa karyawan tertaut harus tampil label perannya ('Admin')." );
		assert( ! str_contains( $seg( $html, 'Hormat Kami,' ), 'Andi Admin' ), 'display_name pengunci tidak boleh tampil di Hormat Kami.' );

		// Periode belum terkunci (locked_by kosong) → garis kosong.
		$period = [ 'period' => '2027-01', 'status' => 'draft', 'locked_by' => 0 ];
		$html   = $render->render( $item, $period, null, $store, $wpdb );
		assert( str_contains( $seg( $html, 'Hormat Kami,' ), '( ____________________ )' ), 'Periode belum terkunci harus tetap garis kosong di Hormat Kami.' );

		$GLOBALS['_mock_users'] = $prev_users;
		echo "  [PASS] test_payslip_signer_from_locked_by\n";
	}

	public function test_late_overtime_approval_not_in_locked_period(): void {
		// 0.17.19: lembur bertanggal di periode gaji yang sudah
		// terkunci ditolak saat diajukan (dulu diterima + disetujui
		// tetapi tidak pernah terbayar).
		try {
			$this->service->requestOvertime( $this->a, '2026-12-20', 60, 'Disetujui terlambat' );
			assert( false, 'Lembur pada periode gaji terkunci harus ditolak saat diajukan.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( str_contains( $e->getMessage(), 'terkunci' ), 'Pesan penolakan lembur periode terkunci harus menyebut periode terkunci.' );
		}

		$stored = $this->service->listItems( $this->period_id_2026_12 );
		$by_id  = [];
		foreach ( $stored as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}
		assert( (int) $by_id[ $this->a ]['overtime_minutes'] === 120, 'Item terkunci tetap 120 menit — lembur terlambat tidak masuk periode terkunci.' );
		echo "  [PASS] test_late_overtime_approval_not_in_locked_period\n";
	}
}
