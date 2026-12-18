<?php
namespace SagaraBaja\Tests\Payroll;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_012_Payroll;
use SagaraBaja\Core\Database\Migrations\Migration_014_PayrollComponents;
use SagaraBaja\Core\Database\Migrations\Migration_017_PayrollPayableAccount;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Payroll\Services\PayrollComponentService;
use SagaraBaja\Modules\Payroll\Services\PayrollService;

/**
 * PayrollComponentTest — Sprint 6 Fase 5 (komponen gaji sebagai data).
 *
 * Data karyawan memakai nama + gaji dummy saja (tanpa NIK/telepon).
 * Bagan akun di-seed lewat Migration_008::up(), tabel payroll lewat
 * Migration_012::up(), tabel komponen lewat Migration_014::up()
 * (ikut men-seed BPJS, PPh 21, Denda, Lembur) terhadap MockWPDB.
 *
 * Angka yang dipakai (diperiksa dengan tangan, lihat PROGRESS.md):
 *   A gaji 3000000, lembur biasa 120 menit = 17341 x 2 = 34682.
 *   B gaji 2000000, lembur jenis pengali 2 selama 60 menit:
 *     tarif/jam = round(2000000/173 x 2) = 23121, jumlah 23121.
 *   Potongan tetap 100000 + persen gaji 5%:
 *     A 100000 + 150000 = 250000; B 100000 + 100000 = 200000.
 */
class PayrollComponentTest {
	private PayrollService $service;
	private PayrollComponentService $components;
	private JournalService $journal;
	private EmployeeRepository $employees;
	private int $a;
	private int $b;
	private int $c;
	private int $tetap = 0;
	private int $koperasi = 0;
	private int $lembur_libur = 0;
	private int $denda = 0;
	private int $lembur_biasa = 0;
	private int $period_id_2026_12 = 0;
	private int $period_id_2027_01 = 0;

	public function __construct() {
	}

	public function run(): void {
		global $wpdb;
		$wpdb->reset();

		$migration_acc = new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' );
		$migration_acc->up();
		$migration_pay = new Migration_012_Payroll( $wpdb, $wpdb->prefix . 'sb_' );
		$migration_pay->up();
		$migration_cmp = new Migration_014_PayrollComponents( $wpdb, $wpdb->prefix . 'sb_' );
		$migration_cmp->up();
		( new Migration_017_PayrollPayableAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$this->journal    = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		// Skenario memakai periode 2027-01/02: injeksi 'hari ini' sesudahnya (0.17.19 menolak proses/kunci periode masa depan).
		$this->service    = new PayrollService( $wpdb, $this->journal, null, static fn(): string => '2027-03-01' );
		$this->components = new PayrollComponentService( $wpdb );
		$this->employees  = new EmployeeRepository( $wpdb );

		$this->a = $this->employees->create( [ 'name' => 'Karyawan A', 'position' => 'Kenek', 'base_salary' => 3000000 ] );
		$this->b = $this->employees->create( [ 'name' => 'Karyawan B', 'position' => 'Driver', 'base_salary' => 2000000 ] );
		$this->c = $this->employees->create( [ 'name' => 'Karyawan C', 'position' => 'Kenek' ] );

		// SEDANG Tema 7 (0.17.35): persetujuan lembur mewajibkan
		// absensi masuk pada tanggal lembur — semai kehadiran
		// untuk tanggal-tanggal lembur skenario ini.
		foreach ( [ [ $this->a, '2026-12-10' ], [ $this->b, '2026-12-15' ], [ $this->c, '2027-02-10' ] ] as [ $seed_emp, $seed_date ] ) {
			$wpdb->insert( $wpdb->prefix . 'sb_attendances', [
				'employee_id' => $seed_emp, 'work_date' => $seed_date,
				'check_in' => $seed_date . ' 08:00:00', 'check_out' => $seed_date . ' 17:00:00',
				'method' => 'manual', 'notes' => null,
				'created_at' => $seed_date . ' 08:00:00', 'updated_at' => $seed_date . ' 17:00:00',
			] );
		}

		$this->test_seed_defaults();
		$this->test_crud_components();
		$this->test_overtime_type_validation();
		$this->test_preview_and_process_use_active_components();
		$this->test_update_draft_item_components();
		$this->test_locked_period_unchanged_by_component_changes();
		$this->test_inactive_component_not_used_in_new_period();
		$this->test_reprocess_draft_preserves_manual_components();
		$this->test_delete_component_used_by_overtime_request();
	}

	public function test_seed_defaults(): void {
		$all = $this->components->listComponents();
		assert( count( $all ) === 4, 'Seed harus membuat tepat 4 komponen.' );

		$bpjs = $this->components->getComponentByCode( 'bpjs' );
		assert( $bpjs !== null && (string) $bpjs['kind'] === 'potongan' && (string) $bpjs['calc_type'] === 'manual', 'Seed BPJS harus potongan manual.' );
		assert( $bpjs['calc_value'] === null, 'Seed BPJS manual tidak punya nilai master.' );
		$pph21 = $this->components->getComponentByCode( 'pph21' );
		assert( $pph21 !== null && (string) $pph21['calc_type'] === 'manual', 'Seed PPh 21 harus potongan manual.' );
		$this->denda = (int) $this->components->getComponentByCode( 'denda' )['id'];
		assert( $this->denda > 0, 'Seed Denda harus ada.' );

		$lembur = $this->components->getComponentByCode( 'lembur' );
		assert( $lembur !== null && (string) $lembur['kind'] === 'lembur' && (string) $lembur['calc_type'] === 'pengali', 'Seed Lembur harus lembur pengali.' );
		assert( (float) $lembur['calc_value'] === 1.0, 'Seed Lembur harus berpengali 1.' );
		$this->lembur_biasa = (int) $lembur['id'];

		assert( $this->components->getComponentByCode( 'tidak_ada' ) === null, 'Kode yang tidak ada harus null.' );
		assert( $this->components->getComponent( 999999 ) === null, 'ID yang tidak ada harus null.' );
		echo "  [PASS] test_seed_defaults\n";
	}

	public function test_crud_components(): void {
		$this->tetap = $this->components->createComponent( [ 'code' => 'tetap_test', 'name' => 'Potongan Tetap', 'kind' => 'potongan', 'calc_type' => 'tetap', 'calc_value' => 100000 ] );
		$this->koperasi = $this->components->createComponent( [ 'code' => 'koperasi', 'name' => 'Iuran Koperasi', 'kind' => 'potongan', 'calc_type' => 'persen_gaji', 'calc_value' => 5 ] );
		$this->lembur_libur = $this->components->createComponent( [ 'code' => 'lembur_libur', 'name' => 'Lembur Libur', 'kind' => 'lembur', 'calc_type' => 'pengali', 'calc_value' => 2 ] );

		$tetap = $this->components->getComponent( $this->tetap );
		assert( (string) $tetap['name'] === 'Potongan Tetap' && (int) $tetap['calc_value'] === 100000, 'Komponen tetap harus tersimpan dengan nilai 100000.' );
		assert( (int) $tetap['is_active'] === 1, 'Komponen baru harus aktif.' );

		$manual = $this->components->createComponent( [ 'code' => 'manual_test', 'name' => 'Manual Test', 'kind' => 'potongan', 'calc_type' => 'manual', 'calc_value' => 5000 ] );
		$row = $this->components->getComponent( $manual );
		assert( $row['calc_value'] === null, 'Komponen manual menyimpan NULL walau diberi nilai.' );
		$this->components->deleteComponent( $manual );

		try {
			$this->components->createComponent( [ 'code' => 'tetap_test', 'name' => 'Duplikat', 'kind' => 'potongan', 'calc_type' => 'tetap', 'calc_value' => 1 ] );
			assert( false, 'Kode komponen duplikat harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->components->createComponent( [ 'code' => 'kode buruk!', 'name' => 'Buruk', 'kind' => 'potongan', 'calc_type' => 'tetap', 'calc_value' => 1 ] );
			assert( false, 'Kode dengan karakter tidak valid harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->components->createComponent( [ 'code' => 'bonus', 'name' => 'Bonus', 'kind' => 'bonus', 'calc_type' => 'tetap', 'calc_value' => 1 ] );
			assert( false, 'Jenis komponen asing harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->components->createComponent( [ 'code' => 'salah1', 'name' => 'Salah', 'kind' => 'potongan', 'calc_type' => 'pengali', 'calc_value' => 2 ] );
			assert( false, 'Cara hitung pengali untuk potongan harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->components->createComponent( [ 'code' => 'salah2', 'name' => 'Salah', 'kind' => 'lembur', 'calc_type' => 'tetap', 'calc_value' => 1000 ] );
			assert( false, 'Cara hitung tetap untuk lembur harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->components->createComponent( [ 'code' => 'negatif', 'name' => 'Negatif', 'kind' => 'potongan', 'calc_type' => 'tetap', 'calc_value' => -1 ] );
			assert( false, 'Nilai tetap negatif harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->components->createComponent( [ 'code' => 'persen0', 'name' => 'Nol', 'kind' => 'potongan', 'calc_type' => 'persen_gaji', 'calc_value' => 0 ] );
			assert( false, 'Persen 0 harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->components->createComponent( [ 'code' => 'persen101', 'name' => 'Lebih', 'kind' => 'potongan', 'calc_type' => 'persen_gaji', 'calc_value' => 101 ] );
			assert( false, 'Persen di atas 100 harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->components->createComponent( [ 'code' => 'pengali0', 'name' => 'Nol', 'kind' => 'lembur', 'calc_type' => 'pengali', 'calc_value' => 0 ] );
			assert( false, 'Pengali 0 harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->components->createComponent( [ 'code' => 'tanpa_nama', 'name' => '', 'kind' => 'potongan', 'calc_type' => 'manual' ] );
			assert( false, 'Nama kosong harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		$updated = $this->components->updateComponent( $this->koperasi, [ 'name' => 'Iuran Koperasi 2027', 'calc_value' => 5 ] );
		assert( (string) $updated['name'] === 'Iuran Koperasi 2027', 'Nama komponen harus berubah.' );
		assert( (float) $updated['calc_value'] === 5.0, 'Nilai persen harus tetap 5.' );
		try {
			$this->components->updateComponent( $this->koperasi, [ 'code' => 'tetap_test' ] );
			assert( false, 'Ubah kode menjadi kode yang sudah dipakai harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->components->updateComponent( 999999, [ 'name' => 'Hantu' ] );
			assert( false, 'Ubah komponen yang tidak ada harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->components->deleteComponent( 999999 );
			assert( false, 'Hapus komponen yang tidak ada harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		$hapus = $this->components->createComponent( [ 'code' => 'hapus_saya', 'name' => 'Hapus Saya', 'kind' => 'potongan', 'calc_type' => 'manual' ] );
		$this->components->deleteComponent( $hapus );
		assert( $this->components->getComponent( $hapus ) === null, 'Komponen yang belum dipakai harus bisa dihapus.' );

		$nonaktif = $this->components->createComponent( [ 'code' => 'nonaktif_saya', 'name' => 'Nonaktif Saya', 'kind' => 'potongan', 'calc_type' => 'manual' ] );
		$this->components->deactivateComponent( $nonaktif );
		$active = $this->components->listComponents( null, true );
		$codes  = array_column( $active, 'code' );
		assert( ! in_array( 'nonaktif_saya', $codes, true ), 'Komponen nonaktif tidak boleh masuk daftar aktif.' );
		$all   = $this->components->listComponents();
		$codes = array_column( $all, 'code' );
		assert( in_array( 'nonaktif_saya', $codes, true ), 'Komponen nonaktif tetap ada di daftar lengkap.' );
		$this->components->deleteComponent( $nonaktif );

		$potongan = $this->components->listComponents( 'potongan' );
		assert( count( $potongan ) === 5, 'Harus ada 5 komponen potongan (3 seed + tetap + koperasi).' );
		$lembur = $this->components->listComponents( 'lembur', true );
		assert( count( $lembur ) === 2, 'Harus ada 2 jenis lembur aktif (seed + libur).' );
		echo "  [PASS] test_crud_components\n";
	}

	public function test_overtime_type_validation(): void {
		$id_a = $this->service->requestOvertime( $this->a, '2026-12-10', 120, 'Bongkar muat malam' );
		$this->service->decideOvertime( $id_a, 'disetujui', 1 );

		$id_b = $this->service->requestOvertime( $this->b, '2026-12-15', 60, 'Antar barang libur', $this->lembur_libur );
		$this->service->decideOvertime( $id_b, 'disetujui', 1 );

		$grouped_a = $this->service->approvedOvertimeByComponent( $this->a, '2026-12-01', '2026-12-31' );
		assert( count( $grouped_a ) === 1 && $grouped_a[0]['component_id'] === null && (int) $grouped_a[0]['minutes'] === 120, 'Lembur A tanpa jenis harus 120 menit dengan component_id null.' );
		$grouped_b = $this->service->approvedOvertimeByComponent( $this->b, '2026-12-01', '2026-12-31' );
		assert( count( $grouped_b ) === 1 && (int) $grouped_b[0]['component_id'] === $this->lembur_libur && (int) $grouped_b[0]['minutes'] === 60, 'Lembur B harus 60 menit jenis lembur libur.' );

		assert( $this->service->overtimeHourlyRateForComponent( 2000000, $this->components->getComponent( $this->lembur_libur ) ) === 23121, 'Tarif per jam B jenis pengali 2 harus 23121.' );
		assert( $this->service->overtimeHourlyRateForComponent( 2000000, null ) === 11561, 'Tarif per jam tanpa jenis harus sama dengan tarif global 11561.' );

		try {
			$this->service->requestOvertime( $this->a, '2026-12-11', 60, null, 999999 );
			assert( false, 'Pengajuan lembur dengan jenis yang tidak ada harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->service->requestOvertime( $this->a, '2026-12-11', 60, null, $this->tetap );
			assert( false, 'Pengajuan lembur dengan komponen potongan harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		$mati = $this->components->createComponent( [ 'code' => 'lembur_mati', 'name' => 'Lembur Mati', 'kind' => 'lembur', 'calc_type' => 'pengali', 'calc_value' => 3 ] );
		$this->components->deactivateComponent( $mati );
		try {
			$this->service->requestOvertime( $this->a, '2026-12-11', 60, null, $mati );
			assert( false, 'Pengajuan lembur dengan jenis nonaktif harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		$this->components->deleteComponent( $mati );
		echo "  [PASS] test_overtime_type_validation\n";
	}

	public function test_preview_and_process_use_active_components(): void {
		$preview = $this->service->preview( '2026-12' );
		$by_id   = [];
		foreach ( $preview['items'] as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}
		assert( (int) $by_id[ $this->a ]['overtime_amount'] === 34682, 'Pratinjau A: lembur tanpa jenis harus 34682 (pengali 1).' );
		assert( (int) $by_id[ $this->a ]['gross'] === 3034682, 'Pratinjau A bruto harus 3034682.' );
		assert( (int) $by_id[ $this->a ]['total_deductions'] === 250000, 'Pratinjau A potongan harus 100000 tetap + 150000 persen.' );
		assert( (int) $by_id[ $this->a ]['net'] === 2784682, 'Pratinjau A neto harus 2784682.' );
		assert( (int) $by_id[ $this->b ]['overtime_amount'] === 23121, 'Pratinjau B: lembur pengali 2 harus 23121.' );
		assert( (int) $by_id[ $this->b ]['gross'] === 2023121, 'Pratinjau B bruto harus 2023121.' );
		assert( (int) $by_id[ $this->b ]['total_deductions'] === 200000, 'Pratinjau B potongan harus 100000 tetap + 100000 persen.' );
		assert( (int) $by_id[ $this->b ]['net'] === 1823121, 'Pratinjau B neto harus 1823121.' );
		assert( (int) $by_id[ $this->c ]['gross'] === 0, 'Pratinjau C bruto harus 0.' );
		assert( (int) $by_id[ $this->c ]['total_deductions'] === 0, 'Pratinjau C: potongan tetap dibatasi sisa bruto 0.' );
		assert( (int) $preview['total_gross'] === 5057803, 'Total bruto pratinjau harus 5057803.' );
		assert( (int) $preview['total_deductions'] === 450000, 'Total potongan pratinjau harus 450000.' );
		assert( (int) $preview['total_net'] === 4607803, 'Total neto pratinjau harus 4607803.' );

		$result = $this->service->process( '2026-12', 1 );
		$this->period_id_2026_12 = (int) $result['id'];
		assert( (int) $result['total_gross'] === 5057803, 'Total bruto proses harus 5057803.' );
		assert( (int) $result['total_deductions'] === 450000, 'Total potongan proses harus 450000.' );
		assert( (int) $result['total_net'] === 4607803, 'Total neto proses harus 4607803.' );

		$by_id = [];
		foreach ( $result['items'] as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}
		$rows_a = $this->components->listItemComponents( (int) $by_id[ $this->a ]['id'] );
		assert( count( $rows_a ) === 2, 'Item A harus menyimpan 2 baris komponen (tetap + persen).' );
		$map_a = [];
		foreach ( $rows_a as $row ) {
			$map_a[ (int) $row['component_id'] ] = $row;
		}
		assert( (int) $map_a[ $this->tetap ]['amount'] === 100000, 'Item A: potongan tetap 100000.' );
		assert( (string) $map_a[ $this->tetap ]['component_name'] === 'Potongan Tetap', 'Item A: nama komponen di-snapshot.' );
		assert( (int) $map_a[ $this->koperasi ]['amount'] === 150000, 'Item A: persen gaji 5% dari 3000000 = 150000.' );

		$rows_b = $this->components->listItemComponents( (int) $by_id[ $this->b ]['id'] );
		assert( count( $rows_b ) === 3, 'Item B harus menyimpan 3 baris komponen (lembur libur + tetap + persen).' );
		$map_b = [];
		foreach ( $rows_b as $row ) {
			$map_b[ (int) $row['component_id'] ] = $row;
		}
		assert( (int) $map_b[ $this->lembur_libur ]['amount'] === 23121, 'Item B: lembur libur 23121.' );
		assert( (string) $map_b[ $this->lembur_libur ]['component_kind'] === 'lembur', 'Item B: jenis komponen lembur di-snapshot.' );
		assert( (int) $map_b[ $this->koperasi ]['amount'] === 100000, 'Item B: persen gaji 5% dari 2000000 = 100000.' );

		$rows_c = $this->components->listItemComponents( (int) $by_id[ $this->c ]['id'] );
		// SEDANG Tema 7 (0.17.35): potongan otomatis yang terpotong
		// jadi 0 karena bruto 0 kini TETAP tercatat dengan
		// expected_amount penuhnya — tidak hilang diam-diam.
		assert( count( $rows_c ) >= 1, 'Item C (bruto 0) harus mencatat baris potongan terpotong sebagian.' );
		foreach ( $rows_c as $row_c ) {
			assert( (int) $row_c['amount'] === 0 && (int) ( $row_c['expected_amount'] ?? 0 ) > 0, 'Baris C harus amount 0 dengan expected_amount > 0.' );
		}
		echo "  [PASS] test_preview_and_process_use_active_components\n";
	}

	public function test_update_draft_item_components(): void {
		$items = $this->service->listItems( $this->period_id_2026_12 );
		$by_id = [];
		foreach ( $items as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}

		$updated = $this->service->updateDraftItem( (int) $by_id[ $this->a ]['id'], [ 'components' => [ $this->denda => 50000 ] ] );
		assert( (int) $updated['total_deductions'] === 300000, 'Total potongan A harus 250000 + denda 50000.' );
		assert( (int) $updated['net'] === 2734682, 'Neto A harus 3034682 - 300000 = 2734682.' );
		$rows = $this->components->listItemComponents( (int) $by_id[ $this->a ]['id'] );
		$map  = [];
		foreach ( $rows as $row ) {
			$map[ (int) $row['component_id'] ] = (int) $row['amount'];
		}
		assert( ( $map[ $this->denda ] ?? -1 ) === 50000, 'Denda A 50000 harus tersimpan sebagai baris komponen.' );

		try {
			$this->service->updateDraftItem( (int) $by_id[ $this->a ]['id'], [ 'components' => [ $this->tetap => 1000 ] ] );
			assert( false, 'Mengubah komponen tetap per item harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->service->updateDraftItem( (int) $by_id[ $this->a ]['id'], [ 'components' => [ $this->lembur_libur => 1000 ] ] );
			assert( false, 'Mengubah komponen lembur per item harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->service->updateDraftItem( (int) $by_id[ $this->a ]['id'], [ 'components' => [ 999999 => 1000 ] ] );
			assert( false, 'Mengubah komponen yang tidak ada harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->service->updateDraftItem( (int) $by_id[ $this->b ]['id'], [ 'components' => [ $this->denda => 9999999 ] ] );
			assert( false, 'Total potongan melebihi bruto harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		try {
			$this->service->updateDraftItem( (int) $by_id[ $this->a ]['id'], [ 'components' => [ $this->denda => -1 ] ] );
			assert( false, 'Nilai komponen negatif harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		$updated_c = $this->service->updateDraftItem( (int) $by_id[ $this->c ]['id'], [ 'components' => [ $this->denda => 0 ] ] );
		assert( (int) $updated_c['net'] === 0, 'Denda 0 pada C tidak mengubah neto 0.' );
		$denda_rows = array_filter( $this->components->listItemComponents( (int) $by_id[ $this->c ]['id'] ), fn( $r ) => (int) $r['component_id'] === $this->denda );
		assert( count( $denda_rows ) === 0, 'Denda 0 tidak membuat baris komponen denda (baris otomatis terpotong sebagian tetap tercatat, Tema 7).' );

		$check = $this->service->findItem( (int) $by_id[ $this->a ]['id'] );
		assert( (int) $check['net'] === 2734682, 'Penolakan di atas tidak boleh mengubah item A (tetap 2734682).' );
		echo "  [PASS] test_update_draft_item_components\n";
	}

	public function test_locked_period_unchanged_by_component_changes(): void {
		$locked = $this->service->lock( '2026-12', 1 );
		assert( (string) ( $locked['status'] ?? '' ) === 'terkunci', 'Periode harus terkunci.' );
		assert( (int) $locked['total_gross'] === 5057803, 'Total bruto terkunci harus 5057803.' );
		assert( (int) $locked['total_deductions'] === 500000, 'Total potongan terkunci harus 500000 (450000 + denda 50000).' );
		assert( (int) $locked['total_net'] === 4557803, 'Total neto terkunci harus 4557803.' );

		$this->components->updateComponent( $this->tetap, [ 'calc_value' => 200000 ] );
		$this->components->deactivateComponent( $this->koperasi );

		try {
			$this->components->deleteComponent( $this->tetap );
			assert( false, 'Hapus komponen tetap yang sudah dipakai harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		try {
			$this->components->deleteComponent( $this->lembur_libur );
			assert( false, 'Hapus jenis lembur yang sudah dipakai harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		try {
			$this->components->deleteComponent( $this->denda );
			assert( false, 'Hapus komponen denda yang sudah dipakai harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		try {
			$this->components->updateComponent( $this->tetap, [ 'kind' => 'lembur' ] );
			assert( false, 'Ubah jenis komponen yang sudah dipakai harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		try {
			$this->components->updateComponent( $this->tetap, [ 'code' => 'kode_baru' ] );
			assert( false, 'Ubah kode komponen yang sudah dipakai harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}

		$stored = $this->service->listItems( $this->period_id_2026_12 );
		$by_id  = [];
		foreach ( $stored as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}
		assert( (int) $by_id[ $this->a ]['net'] === 2734682, 'Item A terkunci tetap 2734682 setelah master diubah.' );
		assert( (int) $by_id[ $this->b ]['net'] === 1823121, 'Item B terkunci tetap 1823121 setelah master diubah.' );
		assert( (int) $by_id[ $this->a ]['total_deductions'] === 300000, 'Total potongan A terkunci tetap 300000.' );
		$rows_a = $this->components->listItemComponents( (int) $by_id[ $this->a ]['id'] );
		$map_a  = [];
		foreach ( $rows_a as $row ) {
			$map_a[ (int) $row['component_id'] ] = (int) $row['amount'];
		}
		assert( ( $map_a[ $this->tetap ] ?? -1 ) === 100000, 'Nilai tetap tersimpan di item terkunci tetap 100000 (bukan 200000).' );
		assert( ( $map_a[ $this->koperasi ] ?? -1 ) === 150000, 'Nilai koperasi tersimpan di item terkunci tetap 150000 walau sudah nonaktif.' );
		assert( ( $map_a[ $this->denda ] ?? -1 ) === 50000, 'Denda tersimpan di item terkunci tetap 50000.' );

		$period = $this->service->findPeriod( '2026-12' );
		assert( (int) $period['total_net'] === 4557803, 'Total neto periode terkunci tetap 4557803.' );
		echo "  [PASS] test_locked_period_unchanged_by_component_changes\n";
	}

	public function test_inactive_component_not_used_in_new_period(): void {
		$jan = $this->service->process( '2027-01', 1 );
		$this->period_id_2027_01 = (int) $jan['id'];
		$by_id = [];
		foreach ( $jan['items'] as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}
		assert( (int) $by_id[ $this->a ]['total_deductions'] === 200000, 'Januari A: hanya tetap 200000 (koperasi nonaktif, tanpa denda).' );
		assert( (int) $by_id[ $this->a ]['net'] === 2800000, 'Januari A neto harus 2800000.' );
		assert( (int) $by_id[ $this->b ]['net'] === 1800000, 'Januari B neto harus 1800000.' );
		assert( (int) $by_id[ $this->c ]['net'] === 0, 'Januari C neto harus 0.' );
		assert( (int) $jan['total_gross'] === 5000000, 'Total bruto Januari harus 5000000.' );
		assert( (int) $jan['total_deductions'] === 400000, 'Total potongan Januari harus 400000.' );
		assert( (int) $jan['total_net'] === 4600000, 'Total neto Januari harus 4600000.' );

		$rows_a = $this->components->listItemComponents( (int) $by_id[ $this->a ]['id'] );
		$ids    = array_column( $rows_a, 'component_id' );
		assert( in_array( $this->tetap, $ids, true ), 'Januari A harus memuat baris tetap.' );
		assert( ! in_array( $this->koperasi, $ids, true ), 'Januari A tidak boleh memuat baris koperasi (nonaktif).' );
		assert( ! in_array( $this->denda, $ids, true ), 'Januari A tidak boleh memuat baris denda (manual 0).' );
		echo "  [PASS] test_inactive_component_not_used_in_new_period\n";
	}

	public function test_reprocess_draft_preserves_manual_components(): void {
		$items = $this->service->listItems( $this->period_id_2027_01 );
		$by_id = [];
		foreach ( $items as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}

		$updated = $this->service->updateDraftItem( (int) $by_id[ $this->a ]['id'], [ 'components' => [ $this->denda => 25000 ] ] );
		assert( (int) $updated['net'] === 2775000, 'Neto A Januari setelah denda 25000 harus 2775000.' );

		$result = $this->service->process( '2027-01', 1 );
		assert( (int) $result['id'] === $this->period_id_2027_01, 'Proses ulang tidak boleh membuat periode baru.' );
		$by_id = [];
		foreach ( $result['items'] as $item ) {
			$by_id[ (int) $item['employee_id'] ] = $item;
		}
		assert( (int) $by_id[ $this->a ]['net'] === 2775000, 'Hitung ulang harus mempertahankan denda manual 25000.' );
		assert( (int) $by_id[ $this->a ]['total_deductions'] === 225000, 'Total potongan A harus 200000 tetap + 25000 denda.' );
		assert( (int) $by_id[ $this->b ]['net'] === 1800000, 'Neto B Januari tetap 1800000.' );
		assert( (int) $result['total_deductions'] === 425000, 'Total potongan Januari setelah hitung ulang harus 425000.' );
		assert( (int) $result['total_net'] === 4575000, 'Total neto Januari setelah hitung ulang harus 4575000.' );

		$rows_a = $this->components->listItemComponents( (int) $by_id[ $this->a ]['id'] );
		$map_a  = [];
		foreach ( $rows_a as $row ) {
			$map_a[ (int) $row['component_id'] ] = (int) $row['amount'];
		}
		assert( ( $map_a[ $this->tetap ] ?? -1 ) === 200000, 'Hitung ulang memakai nilai tetap master saat itu (200000).' );
		assert( ( $map_a[ $this->denda ] ?? -1 ) === 25000, 'Hitung ulang mempertahankan denda manual 25000.' );
		echo "  [PASS] test_reprocess_draft_preserves_manual_components\n";
	}

	public function test_delete_component_used_by_overtime_request(): void {
		$type = $this->components->createComponent( [ 'code' => 'lembur_uas', 'name' => 'Lembur UAS', 'kind' => 'lembur', 'calc_type' => 'pengali', 'calc_value' => 2 ] );
		$req  = $this->service->requestOvertime( $this->c, '2027-02-10', 60, 'Jaga malam', $type );
		$this->service->decideOvertime( $req, 'disetujui', 1 );
		try {
			$this->components->deleteComponent( $type );
			assert( false, 'Hapus jenis lembur yang sudah dipakai pengajuan lembur yang disetujui harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		assert( $this->components->getComponent( $type ) !== null, 'Jenis lembur yang gagal dihapus harus tetap ada.' );

		$type2 = $this->components->createComponent( [ 'code' => 'lembur_tunda', 'name' => 'Lembur Tunda', 'kind' => 'lembur', 'calc_type' => 'pengali', 'calc_value' => 1.5 ] );
		$this->service->requestOvertime( $this->c, '2027-02-11', 30, 'Jaga siang', $type2 );
		try {
			$this->components->deleteComponent( $type2 );
			assert( false, 'Hapus jenis lembur yang sudah dipakai pengajuan yang masih diajukan harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		echo "  [PASS] test_delete_component_used_by_overtime_request\n";
	}
}
