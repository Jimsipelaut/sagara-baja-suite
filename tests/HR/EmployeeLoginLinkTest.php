<?php
namespace SagaraBaja\Tests\Hr;

use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Modules\Hr\Admin\HrAdmin;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

/**
 * 0.17.51 — dropdown Akun Login form karyawan + error form.
 *
 * Bug asal: dropdown hanya menawarkan pemegang peran sb_employee,
 * padahal akun operasional (Kasir/Admin/dll.) tidak pernah diberi
 * peran itu, sehingga akun tidak bisa ditautkan ke data karyawan
 * dan nama pelaku di cetakan jatuh ke label jabatan.
 */
class EmployeeLoginLinkTest {

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_users']       = [];
		$GLOBALS['_mock_owner_users'] = [];
		$GLOBALS['_mock_transients']  = [];

		$this->test_linkable_role_keys();
		$this->test_dropdown_lists_operational_roles();
		$this->test_dropdown_excludes_linked_elsewhere();
		$this->test_option_label_format();
		$this->test_form_error_transient_round_trip();

		$GLOBALS['_mock_users']      = [];
		$GLOBALS['_mock_transients'] = [];
	}

	private function test_linkable_role_keys(): void {
		$keys = Roles::linkable_role_keys();
		foreach ( [ 'sb_owner', 'sb_admin', 'sb_cashier', 'sb_marketing', 'sb_warehouse', 'sb_finance', 'sb_driver', 'sb_kenek', 'sb_employee' ] as $expected ) {
			assert( in_array( $expected, $keys, true ), "Peran {$expected} harus bisa ditautkan ke karyawan." );
		}
		assert( ! in_array( 'administrator', $keys, true ), 'Administrator WordPress murni tidak ditawarkan untuk ditautkan.' );
		echo "  [PASS] test_linkable_role_keys\n";
	}

	private function seedUsers(): void {
		$GLOBALS['_mock_users'] = [
			11 => [ 'display_name' => 'Jimi', 'user_login' => 'jimi.kasir', 'roles' => [ 'sb_cashier' ] ],
			12 => [ 'display_name' => 'Putri', 'user_login' => 'putri', 'roles' => [ 'sb_marketing', 'sb_admin' ] ],
			13 => [ 'display_name' => 'Didan', 'user_login' => 'didan', 'roles' => [ 'sb_driver' ] ],
			14 => [ 'display_name' => 'Admin WP', 'user_login' => 'adminwp', 'roles' => [ 'administrator' ] ],
			15 => [ 'display_name' => 'Karyawan Biasa', 'user_login' => 'biasa', 'roles' => [ 'sb_employee' ] ],
		];
	}

	private function test_dropdown_lists_operational_roles(): void {
		$this->seedUsers();
		$users = HrAdmin::employee_login_users( 0 );
		$ids   = array_map( static fn( $u ): int => (int) $u->ID, $users );

		assert( in_array( 11, $ids, true ), 'Akun Kasir harus muncul di dropdown Akun Login.' );
		assert( in_array( 12, $ids, true ), 'Akun Marketing/Admin harus muncul di dropdown Akun Login.' );
		assert( in_array( 13, $ids, true ), 'Akun Driver harus muncul di dropdown Akun Login.' );
		assert( in_array( 15, $ids, true ), 'Akun SB Karyawan tetap muncul di dropdown Akun Login.' );
		assert( ! in_array( 14, $ids, true ), 'Akun administrator murni tidak boleh muncul di dropdown Akun Login.' );
		assert( count( $ids ) === count( array_unique( $ids ) ), 'Akun multi-peran tidak boleh dobel di dropdown.' );
		echo "  [PASS] test_dropdown_lists_operational_roles\n";
	}

	private function test_dropdown_excludes_linked_elsewhere(): void {
		$this->seedUsers();
		$repo = new EmployeeRepository();
		$repo->create( [ 'name' => 'Jimi', 'position' => 'Kasir', 'user_id' => 11 ] );

		$ids_new = array_map(
			static fn( $u ): int => (int) $u->ID,
			HrAdmin::employee_login_users( 0 )
		);
		assert( ! in_array( 11, $ids_new, true ), 'Akun yang sudah tertaut ke karyawan lain tidak ditawarkan lagi.' );
		assert( in_array( 12, $ids_new, true ), 'Akun yang belum tertaut tetap ditawarkan.' );

		$ids_edit = array_map(
			static fn( $u ): int => (int) $u->ID,
			HrAdmin::employee_login_users( 11 )
		);
		assert( in_array( 11, $ids_edit, true ), 'Akun yang sedang tertaut ke karyawan ini tetap tampil saat form ubah dibuka.' );
		echo "  [PASS] test_dropdown_excludes_linked_elsewhere\n";
	}

	private function test_option_label_format(): void {
		$kasir = (object) [ 'ID' => 11, 'display_name' => 'Jimi', 'user_login' => 'jimi.kasir', 'roles' => [ 'sb_cashier' ] ];
		assert(
			HrAdmin::login_user_option_label( $kasir ) === 'Jimi - Kasir',
			'Label opsi harus "Nama - Peran" tanpa tanda kurung/username.'
		);

		$multi = (object) [ 'ID' => 12, 'display_name' => 'Putri', 'user_login' => 'putri', 'roles' => [ 'sb_marketing', 'sb_cashier' ] ];
		assert(
			HrAdmin::login_user_option_label( $multi ) === 'Putri - Kasir, Marketing',
			'Label multi-peran harus "Nama - Peran1, Peran2" urut definisi Roles.'
		);
		echo "  [PASS] test_option_label_format\n";
	}

	private function test_form_error_transient_round_trip(): void {
		assert(
			HrAdmin::employee_form_query_args( 0 ) === [ 'page' => 'sb-employees', 'action' => 'new' ],
			'Error form tambah harus kembali ke action=new.'
		);
		assert(
			HrAdmin::employee_form_query_args( 7 ) === [ 'page' => 'sb-employees', 'action' => 'edit', 'id' => 7 ],
			'Error form ubah harus kembali ke action=edit&id karyawan itu.'
		);

		$GLOBALS['_mock_current_user_id'] = 99;
		set_transient(
			'sb_emp_form_error_99',
			[ 'employee_id' => 0, 'error' => 'NIK sudah terdaftar untuk karyawan lain.', 'values' => [ 'name' => 'Jimi' ] ],
			120
		);

		assert( HrAdmin::take_employee_form_error( 7 ) === null, 'Error milik form tambah tidak boleh muncul di form ubah karyawan lain.' );

		$taken = HrAdmin::take_employee_form_error( 0 );
		assert( $taken !== null && $taken['error'] === 'NIK sudah terdaftar untuk karyawan lain.', 'Pesan error harus terbaca sekali dari transient.' );
		assert( ( $taken['values']['name'] ?? '' ) === 'Jimi', 'Isian form harus ikut kembali sesudah error.' );
		assert( HrAdmin::take_employee_form_error( 0 ) === null, 'Error form hanya boleh tampil sekali (transient terhapus sesudah dibaca).' );

		unset( $GLOBALS['_mock_current_user_id'] );
		echo "  [PASS] test_form_error_transient_round_trip\n";
	}
}
