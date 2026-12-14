<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Auth\UserRolesAdmin;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Inventory\Seeders\DummyDataSeeder;
use SagaraBaja\Modules\Payroll\Frontend\PayrollFrontend;

/**
 * AuditT14T18Test — T-14 s.d. T-18 audit menyeluruh Naufal
 * (0.17.28): seeder dummy ditolak di instalasi bertransaksi,
 * peran jabatan kustom bisa diberikan, form item payroll hanya
 * komponen manual yang editable, Owner tidak bisa menyentuh
 * akun administrator, penonaktifan karyawan mencabut peran
 * akun tertaut.
 */
class AuditT14T18Test {
	public function run(): void {
		$this->test_t14_seeder_ditolak_bila_ada_transaksi();
		$this->test_t15_peran_jabatan_kustom_bisa_diberikan();
		$this->test_t16_form_payroll_komponen_otomatis_readonly();
		$this->test_t17_owner_tidak_bisa_sentuh_administrator();
		$this->test_t18_nonaktifkan_karyawan_cabut_peran();
	}

	private function test_t14_seeder_ditolak_bila_ada_transaksi(): void {
		global $wpdb;
		$wpdb->reset();
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [
			'id' => 1, 'doc_number' => 'INV-1', 'status' => 'lunas', 'grand_total' => 100000,
		] );
		$thrown = null;
		try {
			( new DummyDataSeeder( $wpdb ) )->run();
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T-14: seed di instalasi bertransaksi harus ditolak' );
		assert( str_contains( $thrown->getMessage(), 'transaksi penjualan' ), 'T-14: pesan menyebut transaksi penjualan' );
		echo "  [PASS] test_t14_seeder_ditolak_bila_ada_transaksi\n";
	}

	private function test_t15_peran_jabatan_kustom_bisa_diberikan(): void {
		global $wpdb;
		$wpdb->reset();
		$wpdb->insert( $wpdb->prefix . 'sb_positions', [
			'id' => 1, 'name' => 'Mandor', 'slug' => 'mandor', 'role_key' => 'sb_mandor', 'is_builtin' => 0,
		] );
		$assignable = Roles::assignable_role_keys();
		assert( in_array( 'sb_mandor', $assignable, true ), 'T-15: peran jabatan kustom masuk daftar assignable' );
		assert( in_array( Roles::ROLE_OWNER, $assignable, true ), 'T-15: peran bawaan tetap ada' );

		$editable = UserRolesAdmin::editable_roles( [] );
		assert( isset( $editable['sb_mandor'] ), 'T-15: jabatan kustom muncul di editable_roles' );
		echo "  [PASS] test_t15_peran_jabatan_kustom_bisa_diberikan\n";
	}

	private function test_t16_form_payroll_komponen_otomatis_readonly(): void {
		global $wpdb;
		$wpdb->reset();
		// Komponen manual (editable) + otomatis + lembur (read-only).
		$wpdb->insert( $wpdb->prefix . 'sb_payroll_components', [
			'id' => 1, 'code' => 'SERAGAM', 'name' => 'Seragam', 'kind' => 'potongan',
			'calc_type' => 'manual', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_payroll_components', [
			'id' => 2, 'code' => 'BPJSK', 'name' => 'BPJS Otomatis', 'kind' => 'potongan',
			'calc_type' => 'persen_gaji', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_payroll_components', [
			'id' => 3, 'code' => 'LEMBUR', 'name' => 'Lembur', 'kind' => 'lembur',
			'calc_type' => 'manual', 'is_active' => 1,
		] );
		foreach ( [ 1 => 50000, 2 => 60000, 3 => 70000 ] as $cid => $amount ) {
			$wpdb->insert( $wpdb->prefix . 'sb_payroll_item_components', [
				'id' => $cid, 'item_id' => 1, 'component_id' => $cid,
				'component_name' => 'K' . $cid, 'component_kind' => $cid === 3 ? 'lembur' : 'potongan',
				'amount' => $amount,
			] );
		}

		$method = new \ReflectionMethod( PayrollFrontend::class, 'render_item_edit_forms' );
		$method->setAccessible( true );
		$html = (string) $method->invoke( null, [ [
			'id' => 1, 'name' => 'Karyawan Uji', 'employee_code' => 'KRY-0001',
			'bpjs_amount' => 0, 'pph21_amount' => 0, 'other_deduction' => 0,
		] ], '2026-12' );

		assert( str_contains( $html, 'name="components[1]"' ), 'T-16: komponen manual editable' );
		assert( ! str_contains( $html, 'name="components[2]"' ), 'T-16: komponen otomatis tidak editable' );
		assert( ! str_contains( $html, 'name="components[3]"' ), 'T-16: komponen lembur tidak editable' );
		assert( str_contains( $html, 'otomatis' ), 'T-16: komponen read-only ditandai otomatis' );
		echo "  [PASS] test_t16_form_payroll_komponen_otomatis_readonly\n";
	}

	private function test_t17_owner_tidak_bisa_sentuh_administrator(): void {
		$owner = [ Roles::ROLE_OWNER ];
		$admin = [ 'administrator' ];
		$kasir = [ Roles::ROLE_CASHIER ];

		foreach ( UserRolesAdmin::USER_META_CAPS as $cap ) {
			assert(
				UserRolesAdmin::meta_cap_guard( [ 'edit_users' ], $cap, $owner, $admin ) === [ 'do_not_allow' ],
				"T-17: Owner {$cap} administrator harus ditolak"
			);
			assert(
				UserRolesAdmin::meta_cap_guard( [ 'edit_users' ], $cap, $owner, $kasir ) === [ 'edit_users' ],
				"T-17: Owner {$cap} pengguna biasa tetap boleh"
			);
			assert(
				UserRolesAdmin::meta_cap_guard( [ 'edit_users' ], $cap, $admin, $admin ) === [ 'edit_users' ],
				"T-17: administrator {$cap} administrator tetap boleh"
			);
		}
		assert(
			UserRolesAdmin::meta_cap_guard( [ 'read' ], 'read', $owner, $admin ) === [ 'read' ],
			'T-17: cap lain tidak disentuh'
		);
		echo "  [PASS] test_t17_owner_tidak_bisa_sentuh_administrator\n";
	}

	private function test_t18_nonaktifkan_karyawan_cabut_peran(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_users'] = [
			5 => [ 'roles' => [ Roles::ROLE_CASHIER, Roles::ROLE_DRIVER, 'subscriber' ] ],
		];
		$wpdb->insert( $wpdb->prefix . 'sb_employees', [
			'id' => 1, 'employee_code' => 'KRY-0001', 'name' => 'Karyawan Uji',
			'position' => 'Kasir', 'is_active' => 1, 'user_id' => 5,
		] );

		( new EmployeeRepository( $wpdb ) )->deactivate( 1 );

		$user = new \WP_User( 5 );
		assert( $user->roles === [ 'subscriber' ], 'T-18: peran SB dicabut, peran non-SB dipertahankan. Dapat: ' . json_encode( $user->roles ) );
		$GLOBALS['_mock_users'] = [];
		echo "  [PASS] test_t18_nonaktifkan_karyawan_cabut_peran\n";
	}
}
