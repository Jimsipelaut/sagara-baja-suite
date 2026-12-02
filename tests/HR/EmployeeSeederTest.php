<?php
namespace SagaraBaja\Tests\Hr;

use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Hr\Seeders\EmployeeSeeder;

class EmployeeSeederTest {
	private EmployeeSeeder $seeder;
	private EmployeeRepository $repo;

	public function __construct() {
	}

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$this->seeder = new EmployeeSeeder();
		$this->repo   = new EmployeeRepository();

		$this->test_first_run_creates_three();
		$this->test_second_run_creates_none();
		$this->test_deactivated_employee_is_not_reseeded();
	}

	public function test_first_run_creates_three(): void {
		$result = $this->seeder->run();

		assert( $result['created'] === 3, 'Seed pertama harus membuat 3 karyawan contoh. Didapat: ' . $result['created'] );
		assert( $result['skipped'] === 0, 'Seed pertama tidak boleh ada yang dilewati.' );
		assert( $result['codes'] === [ 'KRY-001', 'KRY-002', 'KRY-003' ], 'Kode harus KRY-001 s.d. KRY-003 berurutan.' );

		$first = $this->repo->findByCode( 'KRY-001' );
		assert( $first !== null && $first['name'] === 'Karyawan Contoh 1', 'KRY-001 harus Karyawan Contoh 1.' );

		$third = $this->repo->findByCode( 'KRY-003' );
		assert( $third !== null && $third['name'] === 'Karyawan Contoh 3', 'KRY-003 harus Karyawan Contoh 3.' );

		assert( count( $this->repo->list() ) === 3, 'Daftar aktif harus berisi 3 karyawan contoh.' );
		echo "  [PASS] test_first_run_creates_three\n";
	}

	public function test_second_run_creates_none(): void {
		$result = $this->seeder->run();

		assert( $result['created'] === 0, 'Seed kedua tidak boleh menambah karyawan. Didapat: ' . $result['created'] );
		assert( $result['skipped'] === 3, 'Seed kedua harus melewati 3 karyawan. Didapat: ' . $result['skipped'] );
		assert( $result['codes'] === [], 'Seed kedua tidak boleh menerbitkan kode baru.' );
		assert( count( $this->repo->list() ) === 3, 'Total karyawan tetap 3 setelah seed kedua.' );
		echo "  [PASS] test_second_run_creates_none\n";
	}

	public function test_deactivated_employee_is_not_reseeded(): void {
		$third = $this->repo->findByCode( 'KRY-003' );
		assert( $third !== null, 'KRY-003 harus ada sebelum dinonaktifkan.' );
		$this->repo->deactivate( (int) $third['id'] );

		$result = $this->seeder->run();

		assert( $result['created'] === 0, 'Karyawan nonaktif tidak boleh di-seed ulang. Didapat: ' . $result['created'] );
		assert( $result['skipped'] === 3, 'Seed harus tetap melewati 3 karyawan. Didapat: ' . $result['skipped'] );
		assert( count( $this->repo->list() ) === 2, 'Karyawan aktif harus tinggal 2. Didapat: ' . count( $this->repo->list() ) );

		$deactivated = $this->repo->find( (int) $third['id'] );
		assert( $deactivated !== null && (int) $deactivated['is_active'] === 0, 'Karyawan yang dinonaktifkan tetap nonaktif.' );
		echo "  [PASS] test_deactivated_employee_is_not_reseeded\n";
	}
}
