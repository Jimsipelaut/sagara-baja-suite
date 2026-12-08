<?php
namespace SagaraBaja\Tests\Payroll;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_012_Payroll;
use SagaraBaja\Core\Database\Migrations\Migration_014_PayrollComponents;
use SagaraBaja\Core\Database\Migrations\Migration_017_PayrollPayableAccount;
use SagaraBaja\Core\Database\Migrations\Migration_027_PayrollDeductionAccounts;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Payroll\Services\PayrollComponentService;
use SagaraBaja\Modules\Payroll\Services\PayrollService;

/**
 * Gelombang 5 (0.17.11) — Payroll (M26).
 *
 * Aturan yang dibuktikan di sini (keputusan user 8 Des 2026 butir 6:
 * "potongan BPJS/PPh 21 dicatat sebagai hutang titipan sampai disetor;
 * potongan kasbon mengurangi piutang karyawan"):
 * - Migration_027 menambah 2103 Hutang BPJS (liability, kredit),
 *   2104 Hutang PPh 21 (liability, kredit), dan 1105 Piutang
 *   Karyawan (asset, debit); idempoten, COA menjadi 18 akun.
 * - Kasbon yang disetujui dijurnal Dr 1105 / Cr 1101 Kas saat
 *   putusan disetujui; kasbon yang ditolak tidak menjurnal apa pun.
 * - Jurnal kunci periode memecah potongan per akun tujuan:
 *   Dr 5102 bruto; Cr 2102 neto; Cr 2103 BPJS; Cr 2104 PPh 21;
 *   Cr 1105 kasbon; Cr 5102 potongan lain (denda/komponen kustom
 *   yang ditahan perusahaan). Baris yang 0 tidak dibuat.
 * - Periode tanpa potongan tetap menjurnal 2 baris (Dr 5102 / Cr 2102).
 *
 * Angka fixture (karyawan dibuat berurutan, process() selalu
 * memproses SEMUA karyawan — total dihitung dari semuanya):
 * - K1 (gaji 2.000.000): kasbon disetujui 400.000.
 * - K2 (gaji 2.000.000): kasbon ditolak, tanpa potongan.
 * - D  (gaji 4.000.000): kasbon disetujui 300.000, PPh 21 200.000,
 *   denda 25.000.
 * - E  (gaji 1.500.000): tanpa potongan.
 * - F  (gaji 1.000.000, baru di periode 2027-01): tanpa potongan.
 * Periode 2026-12: bruto 9.500.000, potongan 925.000, neto 8.575.000.
 * Periode 2027-01: bruto 10.500.000, tanpa potongan.
 */
class Gelombang5Test {
	private PayrollService $service;
	private JournalService $journal;
	private PayrollComponentService $components;
	private EmployeeRepository $employees;
	private int $advance_k1 = 0;
	private int $advance_d = 0;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();

		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_012_Payroll( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_014_PayrollComponents( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_017_PayrollPayableAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_027_PayrollDeductionAccounts( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$this->journal    = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		// Skenario memakai periode 2027-01/02: injeksi 'hari ini' sesudahnya (0.17.19 menolak proses/kunci periode masa depan).
		$this->service    = new PayrollService( $wpdb, $this->journal, null, static fn(): string => '2027-03-01' );
		$this->components = new PayrollComponentService( $wpdb );
		$this->employees  = new EmployeeRepository( $wpdb );

		$this->test_migration_accounts_exist_and_idempotent();
		$this->test_cash_advance_approval_posts_disbursement_journal();
		$this->test_cash_advance_rejection_posts_nothing();
		$this->test_lock_splits_deductions_to_withheld_liabilities();
		$this->test_lock_zero_deductions_posts_two_line_journal();
	}

	/**
	 * Baris jurnal dipetakan kode akun => baris. Pengecualian: akun
	 * 5102 bisa muncul dua kali (Dr bruto dan Cr potongan lain);
	 * kemunculan kedua dipetakan ke kunci '5102_credit'.
	 *
	 * @return array<string, array>
	 */
	private function linesByCode( array $journal ): array {
		$accounts = [];
		foreach ( $this->journal->listAccounts() as $acc ) {
			$accounts[ (int) $acc['id'] ] = (string) $acc['code'];
		}
		$by_code = [];
		foreach ( $journal['lines'] as $line ) {
			$code = $accounts[ (int) $line['account_id'] ] ?? '';
			if ( $code === '5102' && isset( $by_code['5102'] ) ) {
				$by_code['5102_credit'] = $line;
			} else {
				$by_code[ $code ] = $line;
			}
		}
		return $by_code;
	}

	/**
	 * Saldo (debit − kredit) satu akun di semua jurnal yang dirujuk.
	 *
	 * @param array<int, array{ref_type:string, ref_id:int}> $refs
	 */
	private function accountBalance( string $code, array $refs ): int {
		$account = $this->journal->getAccountByCode( $code );
		assert( $account !== null, "Akun {$code} harus ada." );
		$balance = 0;
		foreach ( $refs as $ref ) {
			$journal = $this->journal->findByRef( $ref['ref_type'], $ref['ref_id'] );
			if ( $journal === null ) {
				continue;
			}
			foreach ( $journal['lines'] as $line ) {
				if ( (int) $line['account_id'] === (int) $account['id'] ) {
					$balance += (int) $line['debit'] - (int) $line['credit'];
				}
			}
		}
		return $balance;
	}

	public function test_migration_accounts_exist_and_idempotent(): void {
		$bpjs = $this->journal->getAccountByCode( '2103' );
		assert( $bpjs !== null, 'Akun 2103 Hutang BPJS harus ada setelah Migration_027.' );
		assert( (string) ( $bpjs['name'] ?? '' ) === 'Hutang BPJS', 'Nama akun 2103 harus Hutang BPJS.' );
		assert( (string) ( $bpjs['type'] ?? '' ) === 'liability', 'Akun 2103 harus liability.' );
		assert( (string) ( $bpjs['normal_balance'] ?? '' ) === 'credit', 'Saldo normal 2103 harus kredit.' );

		$pph21 = $this->journal->getAccountByCode( '2104' );
		assert( $pph21 !== null, 'Akun 2104 Hutang PPh 21 harus ada setelah Migration_027.' );
		assert( (string) ( $pph21['type'] ?? '' ) === 'liability', 'Akun 2104 harus liability.' );
		assert( (string) ( $pph21['normal_balance'] ?? '' ) === 'credit', 'Saldo normal 2104 harus kredit.' );

		$emp = $this->journal->getAccountByCode( '1105' );
		assert( $emp !== null, 'Akun 1105 Piutang Karyawan harus ada setelah Migration_027.' );
		assert( (string) ( $emp['name'] ?? '' ) === 'Piutang Karyawan', 'Nama akun 1105 harus Piutang Karyawan.' );
		assert( (string) ( $emp['type'] ?? '' ) === 'asset', 'Akun 1105 harus asset.' );
		assert( (string) ( $emp['normal_balance'] ?? '' ) === 'debit', 'Saldo normal 1105 harus debit.' );

		// COA: 14 akun seed + 2102 + 2103 + 2104 + 1105 = 18 akun.
		$accounts = $this->journal->listAccounts();
		assert( count( $accounts ) === 18, 'Bagan akun harus 18 akun setelah Migration_027.' );

		// Idempoten: jalankan up() lagi — tidak boleh ada duplikat.
		global $wpdb;
		( new Migration_027_PayrollDeductionAccounts( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$again = $this->journal->listAccounts();
		assert( count( $again ) === 18, 'Migration_027 kedua kalinya tidak boleh menambah akun.' );
		$codes = array_column( $again, 'code' );
		assert( count( array_keys( $codes, '2103' ) ) === 1, 'Akun 2103 tidak boleh ganda.' );
		assert( count( array_keys( $codes, '2104' ) ) === 1, 'Akun 2104 tidak boleh ganda.' );
		assert( count( array_keys( $codes, '1105' ) ) === 1, 'Akun 1105 tidak boleh ganda.' );
		echo "  [PASS] test_migration_accounts_exist_and_idempotent\n";
	}

	public function test_cash_advance_approval_posts_disbursement_journal(): void {
		$k1 = $this->employees->create( [ 'name' => 'Karyawan K1', 'position' => 'Kenek', 'base_salary' => 2000000 ] );
		$this->advance_k1 = $this->service->requestCashAdvance( $k1, 400000, '2026-12-05', 'Keperluan keluarga' );
		$this->service->decideCashAdvance( $this->advance_k1, 'disetujui', 1 );

		$journal = $this->journal->findByRef( 'cash_advance', $this->advance_k1 );
		assert( $journal !== null, 'Kasbon yang disetujui harus punya jurnal pencairan.' );
		assert( count( $journal['lines'] ) === 2, 'Jurnal pencairan kasbon harus 2 baris.' );
		$by_code = $this->linesByCode( $journal );
		assert( (int) $by_code['1105']['debit'] === 400000, 'Pencairan harus Dr Piutang Karyawan 1105 sebesar kasbon.' );
		assert( (int) $by_code['1105']['credit'] === 0, 'Pencairan tidak boleh mengkredit 1105.' );
		assert( (int) $by_code['1101']['credit'] === 400000, 'Pencairan harus Cr Kas 1101 sebesar kasbon.' );
		assert( (int) $by_code['1101']['debit'] === 0, 'Pencairan tidak boleh mendebit Kas.' );
		echo "  [PASS] test_cash_advance_approval_posts_disbursement_journal\n";
	}

	public function test_cash_advance_rejection_posts_nothing(): void {
		$k2 = $this->employees->create( [ 'name' => 'Karyawan K2', 'position' => 'Kenek', 'base_salary' => 2000000 ] );
		$adv = $this->service->requestCashAdvance( $k2, 100000, '2026-12-06', 'Belum disetujui' );
		$this->service->decideCashAdvance( $adv, 'ditolak', 1 );

		$journal = $this->journal->findByRef( 'cash_advance', $adv );
		assert( $journal === null, 'Kasbon yang ditolak tidak boleh punya jurnal.' );
		echo "  [PASS] test_cash_advance_rejection_posts_nothing\n";
	}

	public function test_lock_splits_deductions_to_withheld_liabilities(): void {
		$d = $this->employees->create( [ 'name' => 'Karyawan D', 'position' => 'Driver', 'base_salary' => 4000000 ] );
		$e = $this->employees->create( [ 'name' => 'Karyawan E', 'position' => 'Kenek', 'base_salary' => 1500000 ] );
		$this->advance_d = $this->service->requestCashAdvance( $d, 300000, '2026-12-07', 'Biaya mendesak' );
		$this->service->decideCashAdvance( $this->advance_d, 'disetujui', 1 );

		$result = $this->service->process( '2026-12', 1 );
		$period_id = (int) $result['id'];
		$by_emp = [];
		foreach ( $this->service->listItems( $period_id ) as $item ) {
			$by_emp[ (int) $item['employee_id'] ] = $item;
		}
		// PPh 21 manual + denda (komponen potongan 'manual' dari master).
		$denda = $this->components->getComponentByCode( 'denda' );
		assert( $denda !== null, 'Komponen denda harus ada dari seed Migration_014.' );
		$updated = $this->service->updateDraftItem( (int) $by_emp[ $d ]['id'], [
			'pph21_amount' => 200000,
			'components'   => [ (int) $denda['id'] => 25000 ],
		] );
		assert( (int) $updated['total_deductions'] === 525000, 'Total potongan D harus 300000 kasbon + 200000 PPh 21 + 25000 denda.' );
		assert( (int) $updated['net'] === 3475000, 'Neto D harus 4000000 - 525000 = 3475000.' );

		$locked = $this->service->lock( '2026-12', 1 );
		assert( (string) ( $locked['status'] ?? '' ) === 'terkunci', 'Periode harus terkunci.' );
		assert( (int) $locked['total_gross'] === 9500000, 'Total bruto periode harus 9500000.' );
		assert( (int) $locked['total_deductions'] === 925000, 'Total potongan periode harus 925000.' );
		assert( (int) $locked['total_net'] === 8575000, 'Total neto periode harus 8575000.' );

		$journal = $this->journal->findByRef( 'payroll', $period_id );
		assert( $journal !== null, 'Jurnal gaji harus ditemukan lewat ref payroll.' );
		assert( count( $journal['lines'] ) === 5, 'Jurnal gaji harus 5 baris.' );
		$by_code = $this->linesByCode( $journal );
		assert( (int) $by_code['5102']['debit'] === 9500000, 'Jurnal harus Dr Beban Gaji 5102 sebesar bruto.' );
		assert( (int) $by_code['2102']['credit'] === 8575000, 'Jurnal harus Cr Hutang Gaji 2102 sebesar neto.' );
		assert( (int) $by_code['2104']['credit'] === 200000, 'Jurnal harus Cr Hutang PPh 21 2104 sebesar potongan PPh 21.' );
		assert( (int) $by_code['1105']['credit'] === 700000, 'Jurnal harus Cr Piutang Karyawan 1105 sebesar potongan kasbon (400000 + 300000).' );
		assert( (int) $by_code['5102_credit']['credit'] === 25000, 'Jurnal harus Cr Beban Gaji 5102 sebesar denda yang ditahan perusahaan.' );
		assert( ! isset( $by_code['2103'] ), 'Tanpa potongan BPJS, jurnal tidak boleh punya baris 2103.' );

		// Jurnal balance: debit 9500000 = kredit 8575000 + 200000 + 700000 + 25000.
		$debit_total  = array_sum( array_column( $journal['lines'], 'debit' ) );
		$credit_total = array_sum( array_column( $journal['lines'], 'credit' ) );
		assert( (int) $debit_total === (int) $credit_total, 'Jurnal gaji harus balance.' );
		assert( (int) $debit_total === 9500000, 'Total debit jurnal harus 9500000.' );

		// Piutang Karyawan lunas: Dr 400000 + 300000 pencairan dikurangi
		// Cr 700000 potongan kasbon = saldo 0.
		$emp_balance = $this->accountBalance( '1105', [
			[ 'ref_type' => 'cash_advance', 'ref_id' => $this->advance_k1 ],
			[ 'ref_type' => 'cash_advance', 'ref_id' => $this->advance_d ],
			[ 'ref_type' => 'payroll', 'ref_id' => $period_id ],
		] );
		assert( $emp_balance === 0, 'Saldo Piutang Karyawan 1105 harus 0 setelah kasbon terpotong penuh.' );
		echo "  [PASS] test_lock_splits_deductions_to_withheld_liabilities\n";
	}

	public function test_lock_zero_deductions_posts_two_line_journal(): void {
		$this->employees->create( [ 'name' => 'Karyawan F', 'position' => 'Kenek', 'base_salary' => 1000000 ] );
		// Kasbon K1 dan D sudah lunas di periode 2026-12; periode baru
		// ini tidak punya potongan apa pun untuk siapa pun.
		$result = $this->service->process( '2027-01', 1 );
		$period_id = (int) $result['id'];
		assert( (int) $result['total_gross'] === 10500000, 'Total bruto periode 2027-01 harus 10500000.' );
		assert( (int) $result['total_deductions'] === 0, 'Periode 2027-01 tidak boleh punya potongan.' );

		$locked = $this->service->lock( '2027-01', 1 );
		assert( (string) ( $locked['status'] ?? '' ) === 'terkunci', 'Periode 2027-01 harus terkunci.' );

		$journal = $this->journal->findByRef( 'payroll', $period_id );
		assert( $journal !== null, 'Jurnal gaji 2027-01 harus ditemukan lewat ref payroll.' );
		assert( count( $journal['lines'] ) === 2, 'Jurnal tanpa potongan harus 2 baris.' );
		$by_code = $this->linesByCode( $journal );
		assert( (int) $by_code['5102']['debit'] === 10500000, 'Jurnal harus Dr Beban Gaji 5102 sebesar bruto.' );
		assert( (int) $by_code['2102']['credit'] === 10500000, 'Jurnal harus Cr Hutang Gaji 2102 sebesar bruto.' );
		echo "  [PASS] test_lock_zero_deductions_posts_two_line_journal\n";
	}
}
