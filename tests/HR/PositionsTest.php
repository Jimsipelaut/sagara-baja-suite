<?php
namespace SagaraBaja\Tests\Hr;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Database\Migrations\Migration_023_Positions;
use SagaraBaja\Modules\Hr\Admin\HrAdmin;
use SagaraBaja\Modules\Hr\Admin\PositionsAdmin;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Hr\Repositories\PositionRepository;

class PositionsTest {
	private PositionRepository $repo;

	public function run(): void {
		$this->test_repository_create_list_find();
		$this->test_repository_rejects_duplicate_name_case_insensitive();
		$this->test_repository_rejects_empty_name();
		$this->test_repository_update_name_and_role();
		$this->test_repository_delete_removes_position();
		$this->test_repository_is_used_by_employee();
		$this->test_repository_is_used_by_account();
		$this->test_repository_find_returns_null_for_missing();

		$this->test_admin_create_copy_mode();
		$this->test_admin_create_custom_mode_strips_manage_settings();
		$this->test_admin_create_none_mode();
		$this->test_admin_create_rejects_slug_collision_with_role();
		$this->test_admin_create_rejects_copy_owner();
		$this->test_admin_update_syncs_role_name_and_caps();
		$this->test_admin_delete_rejected_when_used_by_employee();
		$this->test_admin_delete_rejected_when_used_by_account();
		$this->test_admin_builtin_cannot_be_edited_or_deleted();
		$this->test_admin_non_owner_rejected();

		$this->test_migration_normalize_position();
		$this->test_migration_map_position_to_role();
		$this->test_migration_up_seeds_and_migrates();
		$this->test_migration_up_is_idempotent();

		$this->test_employee_form_renders_position_dropdown();
		$this->test_employee_form_keeps_unknown_position_as_extra_option();
		$this->test_save_employee_rejects_position_outside_master();
	}

	private function reset_state(): void {
		global $wpdb;

		$wpdb->reset();

		$GLOBALS['wp_roles']->roles = [];
		$GLOBALS['_mock_users']     = [];
		$GLOBALS['_mock_caps']      = [];
		$GLOBALS['_mock_options']   = [];

		$_POST    = [];
		$_REQUEST = [];
		$_GET     = [];

		$this->seed_roles();

		$this->repo = new PositionRepository();
	}

	private function seed_roles(): void {
		$definitions = Roles::get_role_definitions();

		foreach ( [ 'sb_owner', 'sb_admin', 'sb_cashier', 'sb_marketing', 'sb_driver', 'sb_kenek' ] as $key ) {
			$caps  = isset( $definitions[ $key ] ) ? (array) $definitions[ $key ]['caps'] : [ 'read' => true ];
			$label = isset( $definitions[ $key ] ) ? (string) $definitions[ $key ]['label'] : $key;

			add_role( $key, $label, $caps );
		}
	}

	private function as_owner(): void {
		$GLOBALS['_mock_caps'] = [
			Capabilities::MANAGE_SETTINGS  => true,
			Capabilities::MANAGE_EMPLOYEES => true,
		];
	}

	private function as_nobody(): void {
		$GLOBALS['_mock_caps'] = [];
	}

	private function set_post( array $post, string $nonce_action, string $nonce_field ): void {
		$_POST    = $post;
		$_REQUEST = [ $nonce_field => 'nonce-' . $nonce_action ];
	}

	private function redirect_url( callable $call ): string {
		try {
			$call();
		} catch ( \SB_Test_Redirect_Exception $e ) {
			return $e->url;
		}

		assert( false, 'Handler harus redirect (sukses atau error).' );

		return '';
	}

	private function test_repository_create_list_find(): void {
		$this->reset_state();

		$id1 = $this->repo->create( 'Supervisor', 'sb_cashier', false );
		$id2 = $this->repo->create( 'Driver', 'sb_driver', true );

		assert( $id1 > 0 && $id2 > 0, 'ID jabatan baru harus > 0.' );

		$list  = $this->repo->list();
		$names = array_column( $list, 'name' );

		assert( $names === [ 'Driver', 'Supervisor' ], 'Daftar jabatan harus urut nama ASC. Didapat: ' . implode( ', ', $names ) );

		$by_id = $this->repo->find_by_id( $id1 );

		assert( $by_id !== null && $by_id['name'] === 'Supervisor', 'find_by_id harus menemukan Supervisor.' );
		assert( $by_id['slug'] === 'sb_supervisor', "Slug Supervisor harus 'sb_supervisor'. Didapat: " . ( $by_id['slug'] ?? '-' ) );
		assert( (int) $by_id['is_builtin'] === 0, 'Supervisor buatan admin bukan bawaan.' );

		$by_slug = $this->repo->find_by_slug( 'sb_driver' );

		assert( $by_slug !== null && $by_slug['name'] === 'Driver', 'find_by_slug harus menemukan Driver.' );

		$by_name = $this->repo->find_by_name( 'Driver' );

		assert( $by_name !== null && (int) $by_name['id'] === $id2, 'find_by_name harus menemukan Driver.' );

		echo "  [PASS] test_repository_create_list_find\n";
	}

	private function test_repository_rejects_duplicate_name_case_insensitive(): void {
		$this->reset_state();

		$this->repo->create( 'Supervisor', null, false );

		try {
			$this->repo->create( 'SUPERVISOR', null, false );
			assert( false, 'Nama jabatan duplikat (beda huruf besar/kecil) harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		try {
			$this->repo->create( 'Supervisor!', null, false );
			assert( false, 'Nama yang menghasilkan slug sama harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		assert( count( $this->repo->list() ) === 1, 'Hanya 1 jabatan boleh tersimpan setelah penolakan duplikat.' );

		echo "  [PASS] test_repository_rejects_duplicate_name_case_insensitive\n";
	}

	private function test_repository_rejects_empty_name(): void {
		$this->reset_state();

		try {
			$this->repo->create( '   ', null, false );
			assert( false, 'Nama jabatan kosong harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		echo "  [PASS] test_repository_rejects_empty_name\n";
	}

	private function test_repository_update_name_and_role(): void {
		$this->reset_state();

		$id = $this->repo->create( 'Supervisor', 'sb_cashier', false );

		$this->repo->update( $id, 'Pengawas Lapangan', 'sb_marketing' );

		$updated = $this->repo->find_by_id( $id );

		assert( $updated['name'] === 'Pengawas Lapangan', 'Nama jabatan harus berubah setelah update.' );
		assert( $updated['slug'] === 'sb_supervisor', 'Slug tidak boleh berubah setelah update.' );
		assert( $updated['role_key'] === 'sb_marketing', 'Peran tertaut harus berubah setelah update.' );

		$other = $this->repo->create( 'Mandor', null, false );

		try {
			$this->repo->update( $other, 'Pengawas Lapangan', null );
			assert( false, 'Nama milik jabatan lain harus ditolak saat update.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		try {
			$this->repo->update( 999999, 'Tidak Ada', null );
			assert( false, 'Update jabatan yang tidak ada harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		echo "  [PASS] test_repository_update_name_and_role\n";
	}

	private function test_repository_delete_removes_position(): void {
		$this->reset_state();

		$id = $this->repo->create( 'Magang', null, false );

		assert( $this->repo->delete( $id ), 'Hapus jabatan harus mengembalikan true.' );
		assert( $this->repo->find_by_id( $id ) === null, 'Jabatan yang dihapus tidak boleh ditemukan lagi.' );

		try {
			$this->repo->delete( $id );
			assert( false, 'Hapus jabatan yang sudah tidak ada harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		echo "  [PASS] test_repository_delete_removes_position\n";
	}

	private function test_repository_is_used_by_employee(): void {
		$this->reset_state();

		$this->repo->create( 'Mandor', null, false );

		assert( ! $this->repo->is_used_by_employee( 'Mandor' ), 'Jabatan tanpa karyawan harus dilaporkan tidak dipakai.' );

		( new EmployeeRepository() )->create( [ 'name' => 'Pekerja Mandor', 'position' => 'Mandor' ] );

		assert( $this->repo->is_used_by_employee( 'Mandor' ), 'Jabatan yang dipakai karyawan harus dilaporkan dipakai.' );
		assert( ! $this->repo->is_used_by_employee( 'Supervisor' ), 'Jabatan lain yang tidak dipakai harus dilaporkan tidak dipakai.' );

		echo "  [PASS] test_repository_is_used_by_employee\n";
	}

	private function test_repository_is_used_by_account(): void {
		$this->reset_state();

		assert( ! $this->repo->is_used_by_account( null ), 'role_key null tidak dipakai akun mana pun.' );
		assert( ! $this->repo->is_used_by_account( '' ), 'role_key kosong tidak dipakai akun mana pun.' );
		assert( ! $this->repo->is_used_by_account( 'sb_cashier' ), 'Peran tanpa pemegang harus dilaporkan tidak dipakai.' );

		$GLOBALS['_mock_users'][11] = [ 'display_name' => 'Kasir Satu', 'user_login' => 'kasir1', 'roles' => [ 'sb_cashier' ] ];

		assert( $this->repo->is_used_by_account( 'sb_cashier' ), 'Peran yang dipegang akun harus dilaporkan dipakai.' );

		echo "  [PASS] test_repository_is_used_by_account\n";
	}

	private function test_repository_find_returns_null_for_missing(): void {
		$this->reset_state();

		assert( $this->repo->find_by_id( 999999 ) === null, 'find_by_id id yang tidak ada harus null.' );
		assert( $this->repo->find_by_slug( 'sb_tidak_ada' ) === null, 'find_by_slug slug yang tidak ada harus null.' );
		assert( $this->repo->find_by_name( 'Tidak Ada' ) === null, 'find_by_name nama yang tidak ada harus null.' );

		echo "  [PASS] test_repository_find_returns_null_for_missing\n";
	}

	private function test_admin_create_copy_mode(): void {
		$this->reset_state();
		$this->as_owner();

		$this->set_post(
			[ 'position_id' => 0, 'name' => 'Supervisor', 'mode' => 'copy', 'copy_role_key' => 'sb_cashier' ],
			'sb_position_save_action',
			'sb_position_save_nonce'
		);

		$url = $this->redirect_url( [ PositionsAdmin::class, 'handle_save_position' ] );

		assert( str_contains( $url, 'notice=positionsaved' ), "Buat jabatan mode salin harus redirect sukses. URL: {$url}" );

		$row = $this->repo->find_by_name( 'Supervisor' );

		assert( $row !== null, 'Jabatan Supervisor harus tersimpan.' );
		assert( $row['slug'] === 'sb_supervisor', "Slug harus 'sb_supervisor'." );
		assert( $row['role_key'] === 'sb_supervisor', "Peran tertaut harus 'sb_supervisor'." );

		$role      = get_role( 'sb_supervisor' );
		$cashier   = get_role( 'sb_cashier' );

		assert( $role !== null, 'Peran sb_supervisor harus tercipta.' );
		assert( $role->capabilities == $cashier->capabilities, 'Peran salinan harus memegang capability yang sama dengan sb_cashier.' );
		assert( empty( $role->capabilities[ Capabilities::MANAGE_SETTINGS ] ), 'Peran salinan tidak boleh memegang sb_manage_settings.' );

		echo "  [PASS] test_admin_create_copy_mode\n";
	}

	private function test_admin_create_custom_mode_strips_manage_settings(): void {
		$this->reset_state();
		$this->as_owner();

		$this->set_post(
			[
				'position_id' => 0,
				'name'        => 'Pengawas',
				'mode'        => 'custom',
				'caps'        => [ Capabilities::VIEW_SALES, Capabilities::MANAGE_SETTINGS, Capabilities::VIEW_INVENTORY ],
			],
			'sb_position_save_action',
			'sb_position_save_nonce'
		);

		$url = $this->redirect_url( [ PositionsAdmin::class, 'handle_save_position' ] );

		assert( str_contains( $url, 'notice=positionsaved' ), "Buat jabatan mode kustom harus redirect sukses. URL: {$url}" );

		$role = get_role( 'sb_pengawas' );

		assert( $role !== null, 'Peran sb_pengawas harus tercipta.' );
		assert( ! empty( $role->capabilities['read'] ), 'Peran kustom wajib memegang read.' );
		assert( ! empty( $role->capabilities[ Capabilities::VIEW_SALES ] ), 'Peran kustom harus memegang cap yang dicentang.' );
		assert( ! empty( $role->capabilities[ Capabilities::VIEW_INVENTORY ] ), 'Peran kustom harus memegang cap yang dicentang.' );
		assert( empty( $role->capabilities[ Capabilities::MANAGE_SETTINGS ] ), 'sb_manage_settings yang ikut terkirim harus dipaksa keluar.' );

		$row = $this->repo->find_by_name( 'Pengawas' );

		assert( $row !== null && $row['role_key'] === 'sb_pengawas', 'Jabatan Pengawas harus tertaut ke peran sb_pengawas.' );

		echo "  [PASS] test_admin_create_custom_mode_strips_manage_settings\n";
	}

	private function test_admin_create_none_mode(): void {
		$this->reset_state();
		$this->as_owner();

		$this->set_post(
			[ 'position_id' => 0, 'name' => 'Magang', 'mode' => 'none' ],
			'sb_position_save_action',
			'sb_position_save_nonce'
		);

		$url = $this->redirect_url( [ PositionsAdmin::class, 'handle_save_position' ] );

		assert( str_contains( $url, 'notice=positionsaved' ), "Buat jabatan tanpa peran harus redirect sukses. URL: {$url}" );

		$row = $this->repo->find_by_name( 'Magang' );

		assert( $row !== null && $row['role_key'] === null, 'Jabatan tanpa peran harus tersimpan dengan role_key NULL.' );
		assert( get_role( 'sb_magang' ) === null, 'Mode tanpa peran tidak boleh membuat peran WordPress.' );

		echo "  [PASS] test_admin_create_none_mode\n";
	}

	private function test_admin_create_rejects_slug_collision_with_role(): void {
		$this->reset_state();
		$this->as_owner();

		$this->set_post(
			[ 'position_id' => 0, 'name' => 'Admin', 'mode' => 'none' ],
			'sb_position_save_action',
			'sb_position_save_nonce'
		);

		$url = $this->redirect_url( [ PositionsAdmin::class, 'handle_save_position' ] );

		assert( str_contains( $url, 'error=' ), "Nama yang slug-nya bentrok dengan peran harus ditolak. URL: {$url}" );
		assert( $this->repo->find_by_name( 'Admin' ) === null, 'Jabatan yang ditolak tidak boleh tersimpan.' );

		echo "  [PASS] test_admin_create_rejects_slug_collision_with_role\n";
	}

	private function test_admin_create_rejects_copy_owner(): void {
		$this->reset_state();
		$this->as_owner();

		$this->set_post(
			[ 'position_id' => 0, 'name' => 'Atasan', 'mode' => 'copy', 'copy_role_key' => 'sb_owner' ],
			'sb_position_save_action',
			'sb_position_save_nonce'
		);

		$url = $this->redirect_url( [ PositionsAdmin::class, 'handle_save_position' ] );

		assert( str_contains( $url, 'error=' ), "Menyalin peran Owner harus ditolak. URL: {$url}" );
		assert( $this->repo->find_by_name( 'Atasan' ) === null, 'Jabatan yang ditolak tidak boleh tersimpan.' );
		assert( get_role( 'sb_atasan' ) === null, 'Peran untuk jabatan yang ditolak tidak boleh tercipta.' );

		echo "  [PASS] test_admin_create_rejects_copy_owner\n";
	}

	private function test_admin_update_syncs_role_name_and_caps(): void {
		$this->reset_state();
		$this->as_owner();

		$id = $this->repo->create( 'Pengawas', 'sb_pengawas', false );

		add_role( 'sb_pengawas', 'Pengawas', [ 'read' => true, Capabilities::VIEW_SALES => true ] );

		$this->set_post(
			[
				'position_id' => $id,
				'name'        => 'Pengawas Lapangan',
				'mode'        => 'custom',
				'caps'        => [ Capabilities::VIEW_INVENTORY ],
			],
			'sb_position_save_action',
			'sb_position_save_nonce'
		);

		$url = $this->redirect_url( [ PositionsAdmin::class, 'handle_save_position' ] );

		assert( str_contains( $url, 'notice=positionsaved' ), "Ubah jabatan harus redirect sukses. URL: {$url}" );

		$row = $this->repo->find_by_id( $id );

		assert( $row['name'] === 'Pengawas Lapangan', 'Nama jabatan harus berubah.' );
		assert( $row['slug'] === 'sb_pengawas', 'Slug tidak boleh berubah saat ubah jabatan.' );
		assert( $row['role_key'] === 'sb_pengawas', 'Peran tertaut harus tetap sb_pengawas.' );

		$role = get_role( 'sb_pengawas' );

		assert( $role !== null, 'Peran sb_pengawas harus tetap ada.' );
		assert( $GLOBALS['wp_roles']->roles['sb_pengawas']['name'] === 'Pengawas Lapangan', 'Nama tampil peran harus ikut berubah.' );
		assert( ! empty( $role->capabilities[ Capabilities::VIEW_INVENTORY ] ), 'Cap baru yang dipilih harus ditambahkan ke peran.' );
		assert( empty( $role->capabilities[ Capabilities::VIEW_SALES ] ), 'Cap sb_* yang tidak lagi dipilih harus dicabut dari peran.' );
		assert( ! empty( $role->capabilities['read'] ), 'Cap read harus tetap ada di peran.' );

		echo "  [PASS] test_admin_update_syncs_role_name_and_caps\n";
	}

	private function test_admin_delete_rejected_when_used_by_employee(): void {
		$this->reset_state();
		$this->as_owner();

		$id = $this->repo->create( 'Mandor', null, false );

		( new EmployeeRepository() )->create( [ 'name' => 'Pekerja Mandor', 'position' => 'Mandor' ] );

		$this->set_post(
			[ 'position_id' => $id ],
			'sb_delete_position_action',
			'sb_delete_position_nonce'
		);

		$url = $this->redirect_url( [ PositionsAdmin::class, 'handle_delete_position' ] );

		assert( str_contains( $url, 'error=' ), "Hapus jabatan yang dipakai karyawan harus ditolak. URL: {$url}" );
		assert( $this->repo->find_by_id( $id ) !== null, 'Jabatan yang ditolak hapusnya harus tetap ada.' );

		echo "  [PASS] test_admin_delete_rejected_when_used_by_employee\n";
	}

	private function test_admin_delete_rejected_when_used_by_account(): void {
		$this->reset_state();
		$this->as_owner();

		$id = $this->repo->create( 'Pengawas', 'sb_pengawas', false );

		add_role( 'sb_pengawas', 'Pengawas', [ 'read' => true ] );

		$GLOBALS['_mock_users'][11] = [ 'display_name' => 'Pengawas Satu', 'user_login' => 'pengawas1', 'roles' => [ 'sb_pengawas' ] ];

		$this->set_post(
			[ 'position_id' => $id ],
			'sb_delete_position_action',
			'sb_delete_position_nonce'
		);

		$url = $this->redirect_url( [ PositionsAdmin::class, 'handle_delete_position' ] );

		assert( str_contains( $url, 'error=' ), "Hapus jabatan yang dipegang akun harus ditolak. URL: {$url}" );
		assert( $this->repo->find_by_id( $id ) !== null, 'Jabatan yang ditolak hapusnya harus tetap ada.' );

		echo "  [PASS] test_admin_delete_rejected_when_used_by_account\n";
	}

	private function test_admin_builtin_cannot_be_edited_or_deleted(): void {
		$this->reset_state();
		$this->as_owner();

		$id = $this->repo->create( 'Kasir', 'sb_cashier', true );

		$this->set_post(
			[ 'position_id' => $id, 'name' => 'Kasir Baru', 'mode' => 'none' ],
			'sb_position_save_action',
			'sb_position_save_nonce'
		);

		$url = $this->redirect_url( [ PositionsAdmin::class, 'handle_save_position' ] );

		assert( str_contains( $url, 'error=' ), "Ubah jabatan bawaan harus ditolak. URL: {$url}" );
		assert( $this->repo->find_by_id( $id )['name'] === 'Kasir', 'Nama jabatan bawaan tidak boleh berubah.' );

		$this->set_post(
			[ 'position_id' => $id ],
			'sb_delete_position_action',
			'sb_delete_position_nonce'
		);

		$url = $this->redirect_url( [ PositionsAdmin::class, 'handle_delete_position' ] );

		assert( str_contains( $url, 'error=' ), "Hapus jabatan bawaan harus ditolak. URL: {$url}" );
		assert( $this->repo->find_by_id( $id ) !== null, 'Jabatan bawaan harus tetap ada.' );

		echo "  [PASS] test_admin_builtin_cannot_be_edited_or_deleted\n";
	}

	private function test_admin_non_owner_rejected(): void {
		$this->reset_state();
		$this->as_nobody();

		$this->set_post(
			[ 'position_id' => 0, 'name' => 'Supervisor', 'mode' => 'none' ],
			'sb_position_save_action',
			'sb_position_save_nonce'
		);

		try {
			PositionsAdmin::handle_save_position();
			assert( false, 'Simpan jabatan tanpa sb_manage_settings harus ditolak.' );
		} catch ( \SB_Test_Wp_Die_Exception $e ) {
			assert( true );
		}

		$this->set_post(
			[ 'position_id' => 1 ],
			'sb_delete_position_action',
			'sb_delete_position_nonce'
		);

		try {
			PositionsAdmin::handle_delete_position();
			assert( false, 'Hapus jabatan tanpa sb_manage_settings harus ditolak.' );
		} catch ( \SB_Test_Wp_Die_Exception $e ) {
			assert( true );
		}

		try {
			PositionsAdmin::render_page();
			assert( false, 'Buka halaman Jabatan tanpa sb_manage_settings harus ditolak.' );
		} catch ( \SB_Test_Wp_Die_Exception $e ) {
			assert( true );
		}

		assert( $this->repo->list() === [], 'Tidak ada jabatan boleh tersimpan dari percobaan tanpa wewenang.' );

		echo "  [PASS] test_admin_non_owner_rejected\n";
	}

	private function test_migration_normalize_position(): void {
		assert( Migration_023_Positions::normalize_position( 'Marketing & Admin' ) === 'Marketing', "Normalisasi 'Marketing & Admin' harus 'Marketing'." );
		assert( Migration_023_Positions::normalize_position( 'marketing & admin' ) === 'Marketing', "Normalisasi huruf kecil 'marketing & admin' harus 'Marketing'." );
		assert( Migration_023_Positions::normalize_position( '  driver ' ) === 'Driver', "Normalisasi '  driver ' harus 'Driver'." );
		assert( Migration_023_Positions::normalize_position( 'DRIVER' ) === 'Driver', "Normalisasi 'DRIVER' harus 'Driver'." );
		assert( Migration_023_Positions::normalize_position( 'Karyawan' ) === 'Karyawan', "Normalisasi 'Karyawan' harus tetap 'Karyawan'." );
		assert( Migration_023_Positions::normalize_position( 'Mandor' ) === 'Mandor', "Nilai tak dikenal harus dipertahankan apa adanya (dirapikan)." );
		assert( Migration_023_Positions::normalize_position( '   ' ) === '', 'Nilai kosong harus menjadi string kosong.' );

		echo "  [PASS] test_migration_normalize_position\n";
	}

	private function test_migration_map_position_to_role(): void {
		assert( Migration_023_Positions::map_position_to_role( 'Karyawan' ) === 'sb_employee', "'Karyawan' harus memetakan ke sb_employee." );
		assert( Migration_023_Positions::map_position_to_role( 'Kasir' ) === 'sb_cashier', "'Kasir' harus memetakan ke sb_cashier." );
		assert( Migration_023_Positions::map_position_to_role( 'Marketing' ) === 'sb_marketing', "'Marketing' harus memetakan ke sb_marketing." );
		assert( Migration_023_Positions::map_position_to_role( 'Driver' ) === 'sb_driver', "'Driver' harus memetakan ke sb_driver." );
		assert( Migration_023_Positions::map_position_to_role( 'Kenek' ) === 'sb_kenek', "'Kenek' harus memetakan ke sb_kenek." );
		assert( Migration_023_Positions::map_position_to_role( 'Mandor' ) === null, "Nilai tak dikenal harus memetakan ke null (label saja)." );

		echo "  [PASS] test_migration_map_position_to_role\n";
	}

	private function test_migration_up_seeds_and_migrates(): void {
		$this->reset_state();

		$GLOBALS['_mock_users'][5] = [ 'display_name' => 'Putri', 'user_login' => 'putri', 'roles' => [ 'sb_marketing' ] ];

		$employees = new EmployeeRepository();
		$employees->create( [ 'name' => 'Putri Novy Yani', 'position' => 'Marketing & Admin', 'user_id' => 5 ] );
		$employees->create( [ 'name' => 'Zainul Muttaqin', 'position' => 'Karyawan' ] );
		$employees->create( [ 'name' => 'Mandor Satu', 'position' => 'Mandor' ] );
		$employees->create( [ 'name' => 'Didan Sulamarela', 'position' => 'driver' ] );

		global $wpdb;

		$migration = new Migration_023_Positions( $wpdb, 'wp_sb_' );
		$migration->up();

		$names = array_column( $this->repo->list(), 'name' );

		foreach ( [ 'Kasir', 'Marketing', 'Driver', 'Kenek', 'Karyawan', 'Mandor' ] as $expected ) {
			assert( in_array( $expected, $names, true ), "Master jabatan harus berisi '{$expected}'. Didapat: " . implode( ', ', $names ) );
		}

		$kasir = $this->repo->find_by_name( 'Kasir' );

		assert( (int) $kasir['is_builtin'] === 1 && $kasir['role_key'] === 'sb_cashier', 'Seed Kasir harus bawaan dengan peran sb_cashier.' );

		$marketing = $this->repo->find_by_name( 'Marketing' );

		assert( (int) $marketing['is_builtin'] === 1 && $marketing['role_key'] === 'sb_marketing', 'Seed Marketing harus bawaan dengan peran sb_marketing.' );

		$karyawan = $this->repo->find_by_name( 'Karyawan' );

		assert( (int) $karyawan['is_builtin'] === 0 && $karyawan['role_key'] === 'sb_employee', "'Karyawan' migrasi harus berperan sb_employee (bukan bawaan)." );

		$mandor = $this->repo->find_by_name( 'Mandor' );

		assert( (int) $mandor['is_builtin'] === 0 && $mandor['role_key'] === null, "'Mandor' tak dikenal harus jadi label saja (role_key NULL)." );

		$putri = $employees->findByCode( 'KRY-001' );

		assert( $putri['position'] === 'Marketing', "Posisi Putri harus ditulis ulang jadi 'Marketing'. Didapat: " . ( $putri['position'] ?? '-' ) );

		$didin = $employees->findByCode( 'KRY-004' );

		assert( $didin['position'] === 'Driver', "Posisi 'driver' harus ditulis ulang jadi 'Driver'. Didapat: " . ( $didin['position'] ?? '-' ) );

		$user5 = get_user_by( 'id', 5 );

		assert( $user5 !== false && in_array( 'sb_admin', (array) $user5->roles, true ), 'Akun Putri yang tertaut harus mendapat peran sb_admin.' );
		assert( in_array( 'sb_marketing', (array) $user5->roles, true ), 'Peran sb_marketing Putri yang lama harus tetap ada.' );

		echo "  [PASS] test_migration_up_seeds_and_migrates\n";
	}

	private function test_migration_up_is_idempotent(): void {
		$this->reset_state();

		( new EmployeeRepository() )->create( [ 'name' => 'Zainul Muttaqin', 'position' => 'Karyawan' ] );

		global $wpdb;

		$migration = new Migration_023_Positions( $wpdb, 'wp_sb_' );
		$migration->up();
		$migration->up();

		$names = array_column( $this->repo->list(), 'name' );

		sort( $names );

		assert( $names === [ 'Driver', 'Karyawan', 'Kasir', 'Kenek', 'Marketing' ], 'Jalan dua kali tidak boleh menggandakan jabatan. Didapat: ' . implode( ', ', $names ) );

		echo "  [PASS] test_migration_up_is_idempotent\n";
	}

	private function render_employee_form_html( ?array $employee ): string {
		$method = new \ReflectionMethod( HrAdmin::class, 'render_employee_form' );
		$method->setAccessible( true );

		ob_start();

		$method->invoke( null, $employee, '', [] );

		return (string) ob_get_clean();
	}

	private function test_employee_form_renders_position_dropdown(): void {
		$this->reset_state();
		$this->as_owner();

		$this->repo->create( 'Kasir', 'sb_cashier', true );
		$this->repo->create( 'Driver', 'sb_driver', true );
		$this->repo->create( 'Kenek', 'sb_kenek', true );

		$html = $this->render_employee_form_html( null );

		assert( str_contains( $html, '<select id="sb-emp-position" name="position"' ), 'Form karyawan harus memakai <select name="position">.' );
		assert( str_contains( $html, '<option value="Kasir"' ), 'Dropdown harus berisi opsi Kasir.' );
		assert( str_contains( $html, '<option value="Driver"' ), 'Dropdown harus berisi opsi Driver.' );
		assert( str_contains( $html, '<option value="Kenek"' ), 'Dropdown harus berisi opsi Kenek.' );
		assert( ! str_contains( $html, '<input type="text" id="sb-emp-position"' ), 'Input teks bebas jabatan harus sudah hilang.' );

		echo "  [PASS] test_employee_form_renders_position_dropdown\n";
	}

	private function test_employee_form_keeps_unknown_position_as_extra_option(): void {
		$this->reset_state();
		$this->as_owner();

		$this->repo->create( 'Driver', 'sb_driver', true );

		$html = $this->render_employee_form_html( [
			'id'            => 1,
			'employee_code' => 'KRY-001',
			'name'          => 'Karyawan Lama',
			'position'      => 'Mandor Lama',
			'user_id'       => 0,
		] );

		assert( str_contains( $html, '<option value="Mandor Lama" selected' ), 'Posisi lama di luar master harus tampil sebagai opsi terpilih tambahan.' );
		assert( str_contains( $html, 'tidak ada di master' ), 'Opsi tambahan harus ditandai tidak ada di master.' );

		echo "  [PASS] test_employee_form_keeps_unknown_position_as_extra_option\n";
	}

	private function test_save_employee_rejects_position_outside_master(): void {
		$this->reset_state();
		$this->as_owner();

		$this->repo->create( 'Driver', 'sb_driver', true );

		$this->set_post(
			[ 'name' => 'Karyawan Asing', 'position' => 'Jabatan Asing' ],
			'sb_employee_save_action',
			'sb_employee_save_nonce'
		);

		ob_start();

		$redirect_url = '';

		try {
			HrAdmin::handle_save_employee();
		} catch ( \SB_Test_Redirect_Exception $e ) {
			$redirect_url = $e->url;
		}

		$html = (string) ob_get_clean();

		// 0.17.51: error validasi redirect kembali ke form wp-admin
		// (bukan render polos dari admin-post.php, bukan redirect sukses).
		assert( str_contains( $redirect_url, 'action=new' ) && ! str_contains( $redirect_url, 'saved=1' ), "Simpan dengan jabatan di luar master harus redirect kembali ke form, bukan sukses. URL: {$redirect_url}" );
		$form_error = HrAdmin::take_employee_form_error( 0 );
		assert( $form_error !== null && str_contains( $form_error['error'], 'Jabatan wajib dipilih dari daftar master Jabatan.' ), 'Form harus menampilkan pesan jabatan di luar master.' );
		assert( ( new EmployeeRepository() )->list() === [], 'Karyawan dengan jabatan di luar master tidak boleh tersimpan.' );

		$this->set_post(
			[ 'name' => 'Karyawan Sah', 'position' => 'Driver' ],
			'sb_employee_save_action',
			'sb_employee_save_nonce'
		);

		try {
			HrAdmin::handle_save_employee();
			assert( false, 'Simpan dengan jabatan dari master harus redirect sukses.' );
		} catch ( \SB_Test_Redirect_Exception $e ) {
			assert( str_contains( $e->url, 'saved=1' ), "Simpan sah harus redirect dengan saved=1. URL: {$e->url}" );
		}

		$saved = ( new EmployeeRepository() )->list();

		assert( count( $saved ) === 1 && $saved[0]['position'] === 'Driver', 'Karyawan dengan jabatan dari master harus tersimpan.' );

		echo "  [PASS] test_save_employee_rejects_position_outside_master\n";
	}
}
