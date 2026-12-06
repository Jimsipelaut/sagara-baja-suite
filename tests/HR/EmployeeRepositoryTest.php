<?php
namespace SagaraBaja\Tests\Hr;

use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

class EmployeeRepositoryTest {
	private EmployeeRepository $repo;

	public function __construct() {
	}

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$this->repo = new EmployeeRepository();

		$this->test_create_success_auto_code();
		$this->test_create_with_explicit_code();
		$this->test_create_rejects_empty_name();
		$this->test_create_rejects_empty_position();
		$this->test_create_rejects_duplicate_nik();
		$this->test_create_rejects_short_nik();
		$this->test_create_rejects_nik_with_letters();
		$this->test_create_rejects_invalid_birth_date();
		$this->test_create_rejects_invalid_gender();
		$this->test_find_methods();
		$this->test_list_search_and_active_only();
		$this->test_update_name_and_rejects_duplicate_nik();
		$this->test_deactivate_hides_from_list();
		$this->test_find_by_user_id();
		$this->test_create_rejects_duplicate_user_link();
		$this->test_update_links_unlinks_and_rejects_duplicate();
	}

	public function test_create_success_auto_code(): void {
		$id1 = $this->repo->create( [
			'name'       => 'Budi Santoso',
			'position'   => 'Kenek',
			'birth_date' => '2003-06-26',
			'gender'     => 'L',
			'nik'        => '1111222233334444',
		] );
		assert( $id1 > 0, 'ID karyawan baru harus > 0.' );

		$first = $this->repo->find( $id1 );
		assert( $first !== null, 'Karyawan pertama harus ditemukan.' );
		assert( $first['employee_code'] === 'KRY-001', "Kode pertama harus KRY-001. Didapat: " . ( $first['employee_code'] ?? '-' ) );
		assert( $first['birth_date'] === '2003-06-26', 'Tanggal lahir harus tersimpan apa adanya.' );
		assert( (int) $first['is_active'] === 1, 'Karyawan baru harus aktif.' );

		$id2 = $this->repo->create( [
			'name'     => 'Siti Aminah',
			'position' => 'Marketing & Admin',
			'gender'   => 'P',
			'nik'      => '2222333344445555',
		] );
		$second = $this->repo->find( $id2 );
		assert( $second['employee_code'] === 'KRY-002', "Kode kedua harus KRY-002. Didapat: " . ( $second['employee_code'] ?? '-' ) );
		echo "  [PASS] test_create_success_auto_code\n";
	}

	public function test_create_with_explicit_code(): void {
		$id = $this->repo->create( [
			'employee_code' => 'KRY-900',
			'name'          => 'Agus Wijaya',
			'position'      => 'Driver',
			'nik'           => '3333444455556666',
		] );
		$row = $this->repo->find( $id );
		assert( $row['employee_code'] === 'KRY-900', 'Kode eksplisit harus dihormati.' );

		try {
			$this->repo->create( [
				'employee_code' => 'KRY-900',
				'name'          => 'Duplikat Kode',
				'position'      => 'Kenek',
			] );
			assert( false, 'Kode karyawan duplikat harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_create_with_explicit_code\n";
	}

	public function test_create_rejects_empty_name(): void {
		try {
			$this->repo->create( [ 'name' => '   ', 'position' => 'Kenek' ] );
			assert( false, 'Nama kosong harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_create_rejects_empty_name\n";
	}

	public function test_create_rejects_empty_position(): void {
		try {
			$this->repo->create( [ 'name' => 'Tanpa Jabatan', 'position' => '' ] );
			assert( false, 'Jabatan kosong harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_create_rejects_empty_position\n";
	}

	public function test_create_rejects_duplicate_nik(): void {
		try {
			$this->repo->create( [
				'name'     => 'NIK Sama',
				'position' => 'Kenek',
				'nik'      => '1111222233334444',
			] );
			assert( false, 'NIK duplikat harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_create_rejects_duplicate_nik\n";
	}

	public function test_create_rejects_short_nik(): void {
		try {
			$this->repo->create( [
				'name'     => 'NIK Pendek',
				'position' => 'Kenek',
				'nik'      => '12345',
			] );
			assert( false, 'NIK bukan 16 digit harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_create_rejects_short_nik\n";
	}

	public function test_create_rejects_nik_with_letters(): void {
		try {
			$this->repo->create( [
				'name'     => 'NIK Huruf',
				'position' => 'Kenek',
				'nik'      => '111122223333444A',
			] );
			assert( false, 'NIK berhuruf harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_create_rejects_nik_with_letters\n";
	}

	public function test_create_rejects_invalid_birth_date(): void {
		foreach ( [ '2026-02-30', '10-10-2007', '' ] as $bad_date ) {
			try {
				$this->repo->create( [
					'name'       => 'Tanggal Salah',
					'position'   => 'Kenek',
					'birth_date' => $bad_date,
				] );
				assert( false, "Tanggal lahir '{$bad_date}' harus ditolak." );
			} catch ( \InvalidArgumentException $e ) {
				assert( true );
			}
		}
		echo "  [PASS] test_create_rejects_invalid_birth_date\n";
	}

	public function test_create_rejects_invalid_gender(): void {
		try {
			$this->repo->create( [
				'name'     => 'Gender Salah',
				'position' => 'Kenek',
				'gender'   => 'X',
			] );
			assert( false, 'Gender selain L/P harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_create_rejects_invalid_gender\n";
	}

	public function test_find_methods(): void {
		$by_code = $this->repo->findByCode( 'KRY-001' );
		assert( $by_code !== null && $by_code['name'] === 'Budi Santoso', 'findByCode harus menemukan Budi Santoso.' );

		$by_nik = $this->repo->findByNik( '2222333344445555' );
		assert( $by_nik !== null && $by_nik['name'] === 'Siti Aminah', 'findByNik harus menemukan Siti Aminah.' );

		assert( $this->repo->find( 999999 ) === null, 'find() id yang tidak ada harus null.' );
		assert( $this->repo->findByCode( 'KRY-999' ) === null, 'findByCode kode yang tidak ada harus null.' );
		assert( $this->repo->findByNik( '9999888877776666' ) === null, 'findByNik NIK yang tidak ada harus null.' );
		echo "  [PASS] test_find_methods\n";
	}

	public function test_list_search_and_active_only(): void {
		$all = $this->repo->list();
		assert( count( $all ) === 3, 'Daftar harus berisi 3 karyawan aktif. Didapat: ' . count( $all ) );

		$found = $this->repo->list( 'Budi' );
		assert( count( $found ) === 1 && $found[0]['name'] === 'Budi Santoso', "Pencarian 'Budi' harus menemukan 1 karyawan." );

		$by_code = $this->repo->list( 'KRY-900' );
		assert( count( $by_code ) === 1 && $by_code[0]['name'] === 'Agus Wijaya', "Pencarian 'KRY-900' harus menemukan Agus Wijaya." );

		$none = $this->repo->list( 'Tidak Ada' );
		assert( count( $none ) === 0, 'Pencarian yang tidak cocok harus kosong.' );

		$names = array_column( $all, 'name' );
		$sorted = $names;
		sort( $sorted, SORT_STRING );
		assert( $names === $sorted, 'Daftar harus terurut nama ASC.' );
		echo "  [PASS] test_list_search_and_active_only\n";
	}

	public function test_update_name_and_rejects_duplicate_nik(): void {
		$budi = $this->repo->findByCode( 'KRY-001' );
		$this->repo->update( (int) $budi['id'], [ 'name' => 'Budi Santoso Baru' ] );
		$updated = $this->repo->find( (int) $budi['id'] );
		assert( $updated['name'] === 'Budi Santoso Baru', 'Nama harus berubah setelah update.' );
		assert( $updated['employee_code'] === 'KRY-001', 'Kode tidak boleh berubah setelah update.' );

		try {
			$this->repo->update( (int) $budi['id'], [ 'nik' => '2222333344445555' ] );
			assert( false, 'NIK milik karyawan lain harus ditolak saat update.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		// NIK sendiri boleh ditulis ulang.
		$this->repo->update( (int) $budi['id'], [ 'nik' => '1111222233334444' ] );
		$same = $this->repo->find( (int) $budi['id'] );
		assert( $same['nik'] === '1111222233334444', 'NIK sendiri harus boleh ditulis ulang.' );

		try {
			$this->repo->update( (int) $budi['id'], [ 'employee_code' => 'KRY-777' ] );
			assert( false, 'Kode karyawan tidak boleh diubah lewat update.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_update_name_and_rejects_duplicate_nik\n";
	}

	public function test_deactivate_hides_from_list(): void {
		$siti = $this->repo->findByCode( 'KRY-002' );
		$this->repo->deactivate( (int) $siti['id'] );

		$list = $this->repo->list();
		assert( count( $list ) === 2, 'Setelah 1 dinonaktifkan, daftar harus berisi 2 karyawan. Didapat: ' . count( $list ) );
		$names = array_column( $list, 'name' );
		assert( ! in_array( 'Siti Aminah', $names, true ), 'Karyawan nonaktif tidak boleh muncul di daftar.' );

		$still_there = $this->repo->find( (int) $siti['id'] );
		assert( $still_there !== null && (int) $still_there['is_active'] === 0, 'Karyawan nonaktif tetap tersimpan dengan is_active = 0.' );
		echo "  [PASS] test_deactivate_hides_from_list\n";
	}

	public function test_find_by_user_id(): void {
		$a = $this->repo->create( [ 'name' => 'Taut A', 'position' => 'Kenek', 'user_id' => 7 ] );
		$this->repo->create( [ 'name' => 'Taut B', 'position' => 'Driver' ] );

		$found = $this->repo->findByUserId( 7 );
		assert( $found !== null && (int) $found['id'] === $a, 'findByUserId harus menemukan karyawan yang ditautkan ke akun 7.' );
		assert( $this->repo->findByUserId( 999 ) === null, 'Akun yang belum ditautkan harus mengembalikan null.' );
		assert( $this->repo->findByUserId( 0 ) === null, 'user_id 0 harus mengembalikan null.' );
		echo "  [PASS] test_find_by_user_id\n";
	}

	public function test_create_rejects_duplicate_user_link(): void {
		$this->repo->create( [ 'name' => 'Taut C', 'position' => 'Kenek', 'user_id' => 8 ] );

		try {
			$this->repo->create( [ 'name' => 'Taut D', 'position' => 'Driver', 'user_id' => 8 ] );
			assert( false, 'Akun login yang sudah ditautkan ke karyawan lain harus ditolak saat create.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		echo "  [PASS] test_create_rejects_duplicate_user_link\n";
	}

	public function test_update_links_unlinks_and_rejects_duplicate(): void {
		$a = $this->repo->create( [ 'name' => 'Taut E', 'position' => 'Kenek' ] );
		$b = $this->repo->create( [ 'name' => 'Taut F', 'position' => 'Driver', 'user_id' => 9 ] );

		try {
			$this->repo->update( $a, [ 'user_id' => 9 ] );
			assert( false, 'Akun login milik karyawan lain harus ditolak saat update.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		// Tautkan akun 10, lalu lepas lagi — akun bebas dipakai karyawan lain.
		$this->repo->update( $a, [ 'user_id' => 10 ] );
		assert( (int) $this->repo->find( $a )['user_id'] === 10, 'Akun 10 harus tertaut ke karyawan E setelah update.' );
		$this->repo->update( $a, [ 'user_id' => null ] );
		assert( $this->repo->find( $a )['user_id'] === null, 'Akun harus terlepas (NULL) setelah update user_id null.' );
		assert( $this->repo->findByUserId( 10 ) === null, 'Akun 10 yang dilepas tidak boleh ditemukan lagi.' );

		// Tautan karyawan F ke akun 9 tidak terganggu.
		$still = $this->repo->findByUserId( 9 );
		assert( $still !== null && (int) $still['id'] === $b, 'Karyawan F harus tetap tertaut ke akun 9.' );
		echo "  [PASS] test_update_links_unlinks_and_rejects_duplicate\n";
	}
}
