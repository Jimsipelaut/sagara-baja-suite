<?php
namespace SagaraBaja\Tests\Payroll;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_011_Attendance;
use SagaraBaja\Core\Database\Migrations\Migration_012_Payroll;
use SagaraBaja\Core\Database\Migrations\Migration_014_PayrollComponents;
use SagaraBaja\Core\Database\Migrations\Migration_017_PayrollPayableAccount;
use SagaraBaja\Core\Database\Migrations\Migration_027_PayrollDeductionAccounts;
use SagaraBaja\Core\Database\Migrations\Migration_035_PayrollOvertimeSnapshot;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Payroll\Services\PayrollComponentService;
use SagaraBaja\Modules\Payroll\Services\PayrollService;
use SagaraBaja\Modules\Payroll\Services\PayslipService;

/**
 * AuditSedangTema7Test — SEDANG Tema 7 payroll audit menyeluruh
 * Naufal (0.17.35):
 * - lembur masa depan ditolak (ajukan + setujui; tolak tetap boleh);
 * - persetujuan lembur mewajibkan absensi masuk; lembur disetujui
 *   lama tanpa absensi tidak dibayar;
 * - tarif lembur di-snapshot saat persetujuan (Migration_035);
 * - potongan otomatis terpotong sebagian tercatat expected_amount
 *   dan tampil di slip;
 * - BPJS/PPh 21 legacy + komponen tidak bisa dobel;
 * - konfigurasi payroll tidak terhapus saat simpan pengaturan
 *   umum dan punya UI;
 * - slip merinci komponen dinamis.
 * Kasbon tanpa batas/pelunasan di luar gaji = kebijakan Owner,
 * dicatat tertahan di PROGRESS (tidak diuji/diubah di sini).
 */
class AuditSedangTema7Test {

	public function run(): void {
		$this->test_migrasi_035();
		$this->test_lembur_masa_depan_ditolak();
		$this->test_lembur_tanpa_absensi_tidak_disetujui_dan_tidak_dibayar();
		$this->test_tarif_lembur_snapshot_saat_persetujuan();
		$this->test_potongan_otomatis_terpotong_sebagian_tercatat_dan_tampil_slip();
		$this->test_bpjs_pph21_tidak_dobel();
		$this->test_konfigurasi_payroll_tidak_terhapus_dan_punya_ui();
		$this->test_slip_merinci_komponen_dinamis();
	}

	/** @return array{0:\MockWPDB,1:PayrollService,2:EmployeeRepository,3:PayrollComponentService} */
	private function fresh( string $today = '2026-12-31' ): array {
		global $wpdb;
		$wpdb = new \MockWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		$GLOBALS['_mock_options'] = [];
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_011_Attendance( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_012_Payroll( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_014_PayrollComponents( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_017_PayrollPayableAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_027_PayrollDeductionAccounts( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_035_PayrollOvertimeSnapshot( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$journal = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		$payroll = new PayrollService( $wpdb, $journal, null, static fn(): string => $today );
		return [ $wpdb, $payroll, new EmployeeRepository( $wpdb ), new PayrollComponentService( $wpdb ) ];
	}

	private function seedAttendance( $wpdb, int $emp, string $date, bool $checkIn = true ): void {
		$wpdb->insert( $wpdb->prefix . 'sb_attendances', [
			'employee_id' => $emp, 'work_date' => $date,
			'check_in' => $checkIn ? $date . ' 08:00:00' : null,
			'check_out' => $date . ' 17:00:00', 'method' => 'manual', 'notes' => null,
			'created_at' => $date . ' 08:00:00', 'updated_at' => $date . ' 17:00:00',
		] );
	}

	private function expectThrows( callable $fn, string $needle, string $message ): void {
		try {
			$fn();
		} catch ( \Throwable $e ) {
			assert( str_contains( $e->getMessage(), $needle ), $message . ' (pesan: ' . $e->getMessage() . ')' );
			return;
		}
		assert( false, $message );
	}

	private function test_migrasi_035(): void {
		global $wpdb;
		$wpdb = new \MockWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		( new Migration_035_PayrollOvertimeSnapshot( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$queries = implode( "\n", array_map( 'strval', $wpdb->queries ) );
		assert( str_contains( $queries, 'sb_overtime_requests' ) && str_contains( $queries, 'ADD COLUMN `hourly_rate`' ), 'Migration_035 harus menambah hourly_rate ke sb_overtime_requests.' );
		assert( str_contains( $queries, 'sb_payroll_item_components' ) && str_contains( $queries, 'ADD COLUMN `expected_amount`' ), 'Migration_035 harus menambah expected_amount ke sb_payroll_item_components.' );
		echo "  [PASS] test_migrasi_035\n";
	}

	private function test_lembur_masa_depan_ditolak(): void {
		[ $wpdb, $payroll, $employees ] = $this->fresh( '2026-12-15' );
		$emp = $employees->create( [ 'name' => 'Karyawan Uji', 'position' => 'Kenek', 'base_salary' => 2000000 ] );
		$this->expectThrows(
			fn() => $payroll->requestOvertime( $emp, '2026-12-16', 60, 'Besok' ),
			'masa depan',
			'Lembur masa depan harus ditolak saat diajukan.'
		);
		// Baris lama masa depan (insert langsung): persetujuan
		// ditolak, penolakan tetap boleh.
		$wpdb->insert( $wpdb->prefix . 'sb_overtime_requests', [
			'employee_id' => $emp, 'work_date' => '2026-12-20', 'minutes' => 60,
			'reason' => 'Baris lama', 'status' => 'diajukan',
			'created_at' => '2026-12-01 08:00:00', 'updated_at' => '2026-12-01 08:00:00',
		] );
		$legacy = (int) $wpdb->insert_id;
		$this->seedAttendance( $wpdb, $emp, '2026-12-20' );
		$this->expectThrows(
			fn() => $payroll->decideOvertime( $legacy, 'disetujui', 9 ),
			'masa depan',
			'Lembur masa depan tidak boleh disetujui.'
		);
		$payroll->decideOvertime( $legacy, 'ditolak', 9 );
		assert( $payroll->findOvertimeRequest( $legacy )['status'] === 'ditolak', 'Penolakan lembur masa depan harus tetap boleh.' );
		echo "  [PASS] test_lembur_masa_depan_ditolak\n";
	}

	private function test_lembur_tanpa_absensi_tidak_disetujui_dan_tidak_dibayar(): void {
		[ $wpdb, $payroll, $employees ] = $this->fresh();
		$emp = $employees->create( [ 'name' => 'Karyawan Uji', 'position' => 'Kenek', 'base_salary' => 1730000 ] );

		$ot = $payroll->requestOvertime( $emp, '2026-12-10', 60, 'Tanpa absensi' );
		$this->expectThrows(
			fn() => $payroll->decideOvertime( $ot, 'disetujui', 9 ),
			'absensi masuk',
			'Lembur tanpa absensi masuk tidak boleh disetujui.'
		);
		// Baris absensi tanpa check_in juga tidak dihitung hadir.
		$this->seedAttendance( $wpdb, $emp, '2026-12-10', false );
		$this->expectThrows(
			fn() => $payroll->decideOvertime( $ot, 'disetujui', 9 ),
			'absensi masuk',
			'Absensi tanpa check_in tidak boleh meloloskan lembur.'
		);
		$payroll->decideOvertime( $ot, 'ditolak', 9 );

		// Lembur disetujui LAMA tanpa absensi (sebelum aturan ini):
		// tidak ikut dibayar saat gaji dihitung.
		$wpdb->insert( $wpdb->prefix . 'sb_overtime_requests', [
			'employee_id' => $emp, 'work_date' => '2026-12-11', 'minutes' => 120,
			'reason' => 'Disetujui lama', 'status' => 'disetujui',
			'created_at' => '2026-12-01 08:00:00', 'updated_at' => '2026-12-01 08:00:00',
		] );
		$preview = $payroll->preview( '2026-12' );
		assert( (int) $preview['items'][0]['overtime_minutes'] === 0, 'Lembur lama tanpa absensi tidak boleh masuk menit terbayar.' );
		assert( (int) $preview['items'][0]['overtime_amount'] === 0, 'Lembur lama tanpa absensi tidak boleh dibayar.' );

		// Dengan absensi masuk, persetujuan + pembayaran jalan.
		$this->seedAttendance( $wpdb, $emp, '2026-12-12' );
		$ot2 = $payroll->requestOvertime( $emp, '2026-12-12', 60, 'Hadir' );
		$payroll->decideOvertime( $ot2, 'disetujui', 9 );
		$preview = $payroll->preview( '2026-12' );
		assert( (int) $preview['items'][0]['overtime_amount'] === 10000, 'Lembur 60 menit tarif 10000/jam harus dibayar 10000.' );
		echo "  [PASS] test_lembur_tanpa_absensi_tidak_disetujui_dan_tidak_dibayar\n";
	}

	private function test_tarif_lembur_snapshot_saat_persetujuan(): void {
		[ $wpdb, $payroll, $employees, $components ] = $this->fresh();
		$emp = $employees->create( [ 'name' => 'Karyawan Uji', 'position' => 'Kenek', 'base_salary' => 1730000 ] );
		$type = $components->createComponent( [ 'code' => 'lembur_malam', 'name' => 'Lembur Malam', 'kind' => 'lembur', 'calc_type' => 'pengali', 'calc_value' => 2 ] );
		$this->seedAttendance( $wpdb, $emp, '2026-12-10' );
		$ot = $payroll->requestOvertime( $emp, '2026-12-10', 60, 'Malam', $type );
		$payroll->decideOvertime( $ot, 'disetujui', 9 );
		assert( (int) $payroll->findOvertimeRequest( $ot )['hourly_rate'] === 20000, 'Snapshot tarif harus 1730000/173*2 = 20000.' );

		// Gaji naik + jenis dinonaktifkan + konfigurasi berubah
		// sesudah persetujuan: nilai lembur tidak berubah.
		$payroll->setBaseSalary( $emp, 3460000 );
		$components->setActive( $type, false );
		SettingsRepository::update( [ 'sb_payroll_overtime_divisor' => 100 ] );
		$preview = $payroll->preview( '2026-12' );
		assert( (int) $preview['items'][0]['overtime_amount'] === 20000, 'Lembur harus dibayar dari snapshot 20000, bukan tarif berjalan.' );
		echo "  [PASS] test_tarif_lembur_snapshot_saat_persetujuan\n";
	}

	private function test_potongan_otomatis_terpotong_sebagian_tercatat_dan_tampil_slip(): void {
		[ $wpdb, $payroll, $employees, $components ] = $this->fresh();
		$emp = $employees->create( [ 'name' => 'Karyawan Uji', 'position' => 'Kenek', 'base_salary' => 1000000 ] );
		$components->createComponent( [ 'code' => 'koperasi_besar', 'name' => 'Koperasi Besar', 'kind' => 'potongan', 'calc_type' => 'tetap', 'calc_value' => 1500000 ] );
		$result = $payroll->process( '2026-12', 9 );
		$items = $payroll->listItems( (int) $result['id'] );
		$rows = $components->listItemComponents( (int) $items[0]['id'] );
		$found = null;
		foreach ( $rows as $row ) {
			if ( (string) $row['component_name'] === 'Koperasi Besar' ) {
				$found = $row;
			}
		}
		assert( $found !== null, 'Potongan otomatis terpotong sebagian harus tetap tercatat.' );
		assert( (int) $found['amount'] === 1000000 && (int) $found['expected_amount'] === 1500000, 'amount harus sisa bruto 1000000 dan expected_amount nilai penuh 1500000.' );
		assert( (int) $items[0]['net'] === 0, 'Neto tidak boleh negatif.' );

		$payslip = $payroll->getPayslip( (int) $items[0]['id'] );
		$html = ( new PayslipService() )->render( $payslip['item'], $payslip['period'], $payslip['employee'], SettingsRepository::get_all(), $wpdb, $payslip['components'] );
		assert( str_contains( $html, 'Koperasi Besar' ) && str_contains( $html, 'seharusnya Rp 1.500.000' ), 'Slip harus menampilkan potongan terpotong sebagian dengan nilai penuhnya.' );
		echo "  [PASS] test_potongan_otomatis_terpotong_sebagian_tercatat_dan_tampil_slip\n";
	}

	private function test_bpjs_pph21_tidak_dobel(): void {
		[ $wpdb, $payroll, $employees, $components ] = $this->fresh();
		$emp = $employees->create( [ 'name' => 'Karyawan Uji', 'position' => 'Kenek', 'base_salary' => 3000000 ] );
		$bpjs = $components->getComponentByCode( 'bpjs' );
		assert( $bpjs !== null, 'Komponen BPJS seed harus ada.' );
		$result = $payroll->process( '2026-12', 9 );
		$item = $payroll->listItems( (int) $result['id'] )[0];

		// Komponen BPJS terisi, lalu kolom legacy diisi: ditolak.
		$payroll->updateDraftItem( (int) $item['id'], [ 'components' => [ (int) $bpjs['id'] => 50000 ] ] );
		$this->expectThrows(
			fn() => $payroll->updateDraftItem( (int) $item['id'], [ 'bpjs_amount' => 40000 ] ),
			'dobel',
			'Kolom BPJS legacy tidak boleh diisi saat komponen BPJS terisi.'
		);
		// Arah sebaliknya: nolkan komponen, isi legacy, lalu
		// komponen lagi: ditolak.
		$payroll->updateDraftItem( (int) $item['id'], [ 'components' => [ (int) $bpjs['id'] => 0 ] ] );
		$payroll->updateDraftItem( (int) $item['id'], [ 'bpjs_amount' => 40000 ] );
		$this->expectThrows(
			fn() => $payroll->updateDraftItem( (int) $item['id'], [ 'components' => [ (int) $bpjs['id'] => 50000 ] ] ),
			'dobel',
			'Komponen BPJS tidak boleh diisi saat kolom BPJS legacy terisi.'
		);
		// Hitung ulang dengan data lama yang sudah dobel (disuntik
		// langsung): proses ulang ditolak berpesan, bukan dobel bayar.
		$wpdb->insert( $wpdb->prefix . 'sb_payroll_item_components', [
			'item_id' => (int) $item['id'], 'component_id' => (int) $bpjs['id'],
			'component_name' => 'BPJS', 'component_kind' => 'potongan', 'amount' => 50000,
		] );
		$this->expectThrows(
			fn() => $payroll->process( '2026-12', 9 ),
			'dobel',
			'Hitung ulang dengan BPJS dobel tersimpan harus ditolak.'
		);
		echo "  [PASS] test_bpjs_pph21_tidak_dobel\n";
	}

	private function test_konfigurasi_payroll_tidak_terhapus_dan_punya_ui(): void {
		$this->fresh();
		SettingsRepository::update( [
			'sb_payroll_overtime_divisor' => 160,
			'sb_payroll_overtime_multiplier' => '1,5',
			'sb_payroll_bpjs_enabled' => 1,
			'sb_payroll_pph21_enabled' => 1,
		] );
		// Simpan pengaturan umum TANPA kunci payroll (form lama):
		// konfigurasi payroll tidak boleh terhapus.
		SettingsRepository::update( [ 'store_name' => 'Sagara Baja Baru' ] );
		$all = SettingsRepository::get_all();
		assert( (int) $all['sb_payroll_overtime_divisor'] === 160, 'Pembagi lembur tidak boleh terhapus simpan umum.' );
		assert( (float) $all['sb_payroll_overtime_multiplier'] === 1.5, 'Pengali lembur koma desimal harus tersimpan 1.5 dan awet.' );
		assert( (int) $all['sb_payroll_bpjs_enabled'] === 1 && (int) $all['sb_payroll_pph21_enabled'] === 1, 'Saklar BPJS/PPh21 tidak boleh terhapus simpan umum.' );
		// Nilai tidak valid tidak menimpa nilai baik.
		SettingsRepository::update( [ 'sb_payroll_overtime_divisor' => 0, 'sb_payroll_overtime_multiplier' => -2 ] );
		$all = SettingsRepository::get_all();
		assert( (int) $all['sb_payroll_overtime_divisor'] === 160 && (float) $all['sb_payroll_overtime_multiplier'] === 1.5, 'Nilai payroll tidak valid harus ditolak, nilai lama dipertahankan.' );

		foreach ( [ 'core/Frontend/SettingsFrontend.php', 'core/Admin/AdminMenu.php' ] as $file ) {
			$source = (string) file_get_contents( __DIR__ . '/../../' . $file );
			foreach ( [ 'sb_payroll_overtime_divisor', 'sb_payroll_overtime_multiplier', 'sb_payroll_bpjs_enabled', 'sb_payroll_pph21_enabled' ] as $field ) {
				assert( str_contains( $source, 'name="' . $field . '"' ), "{$file} harus punya field UI {$field}." );
			}
		}
		echo "  [PASS] test_konfigurasi_payroll_tidak_terhapus_dan_punya_ui\n";
	}

	private function test_slip_merinci_komponen_dinamis(): void {
		[ $wpdb, $payroll, $employees, $components ] = $this->fresh();
		$emp = $employees->create( [ 'name' => 'Karyawan Uji', 'position' => 'Kenek', 'base_salary' => 3000000 ] );
		$components->createComponent( [ 'code' => 'koperasi', 'name' => 'Koperasi', 'kind' => 'potongan', 'calc_type' => 'tetap', 'calc_value' => 100000 ] );
		$result = $payroll->process( '2026-12', 9 );
		$item = $payroll->listItems( (int) $result['id'] )[0];
		$payslip = $payroll->getPayslip( (int) $item['id'] );
		assert( ! empty( $payslip['components'] ), 'getPayslip harus menyertakan komponen dinamis.' );
		$html = ( new PayslipService() )->render( $payslip['item'], $payslip['period'], $payslip['employee'], SettingsRepository::get_all(), $wpdb, $payslip['components'] );
		assert( str_contains( $html, 'Koperasi' ) && str_contains( $html, '- Rp 100.000' ), 'Slip harus merinci komponen Koperasi Rp100.000.' );
		assert( str_contains( $html, 'Total Potongan' ), 'Slip tetap menampilkan total potongan.' );
		echo "  [PASS] test_slip_merinci_komponen_dinamis\n";
	}
}
