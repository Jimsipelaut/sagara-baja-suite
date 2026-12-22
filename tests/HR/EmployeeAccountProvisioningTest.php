<?php
namespace SagaraBaja\Tests\Hr;

use SagaraBaja\Modules\Hr\Services\EmployeeAccountProvisioning;

/**
 * 0.17.60 — "Buat akun login sekalian" di form Tambah Karyawan,
 * penanda belum tertaut akun, dan peringatan jabatan-peran.
 *
 * Yang dites logika murninya: siapa boleh membuatkan akun,
 * validasi username/email/peran, deteksi jabatan-peran tidak
 * selaras, dan penanda daftar karyawan. Pembuatan akun nyata
 * (wp_insert_user) diverifikasi manual di WordPress lokal.
 */
class EmployeeAccountProvisioningTest {

	private const ALLOWED = [ 'sb_owner', 'sb_admin', 'sb_cashier', 'sb_marketing', 'sb_warehouse', 'sb_finance', 'sb_driver', 'sb_kenek' ];

	public function run(): void {
		$this->test_only_owner_or_administrator_can_provision();
		$this->test_validate_new_account_accepts_valid_input();
		$this->test_validate_new_account_rejects_bad_username();
		$this->test_validate_new_account_rejects_taken_username_and_email();
		$this->test_validate_new_account_rejects_bad_email_and_roles();
		$this->test_position_role_warning();
		$this->test_unlinked_badge_only_for_active_unlinked();
	}

	private function test_only_owner_or_administrator_can_provision(): void {
		assert( EmployeeAccountProvisioning::can_provision( [ 'sb_owner' ] ), 'Owner boleh membuatkan akun login.' );
		assert( EmployeeAccountProvisioning::can_provision( [ 'administrator' ] ), 'Administrator WordPress boleh membuatkan akun login.' );
		assert( ! EmployeeAccountProvisioning::can_provision( [ 'sb_admin' ] ), 'Admin biasa tidak boleh memberi peran dari form karyawan.' );
		assert( ! EmployeeAccountProvisioning::can_provision( [ 'sb_cashier', 'sb_marketing' ] ), 'Peran operasional tidak boleh membuatkan akun.' );
		assert( ! EmployeeAccountProvisioning::can_provision( [] ), 'Tanpa peran tidak boleh membuatkan akun.' );
		echo "  [PASS] test_only_owner_or_administrator_can_provision\n";
	}

	private function test_validate_new_account_accepts_valid_input(): void {
		$error = EmployeeAccountProvisioning::validate_new_account(
			' Jimi.Kasir ',
			'jimi@contoh.id',
			[ 'sb_cashier' ],
			self::ALLOWED,
			false,
			false
		);
		assert( $error === null, 'Isian akun yang valid harus lolos: ' . (string) $error );
		assert(
			EmployeeAccountProvisioning::normalize_username( ' Jimi.Kasir ' ) === 'jimi.kasir',
			'Username dinormalisasi huruf kecil tanpa spasi tepi.'
		);

		$multi = EmployeeAccountProvisioning::validate_new_account(
			'putri',
			'putri@contoh.id',
			[ 'sb_marketing', 'sb_admin', 'sb_marketing' ],
			self::ALLOWED,
			false,
			false
		);
		assert( $multi === null, 'Multi-peran (termasuk centang dobel) harus lolos.' );
		echo "  [PASS] test_validate_new_account_accepts_valid_input\n";
	}

	private function test_validate_new_account_rejects_bad_username(): void {
		foreach ( [ '', 'ab', 'jimi kasir', 'jimi@kasir', str_repeat( 'a', 61 ) ] as $bad ) {
			$error = EmployeeAccountProvisioning::validate_new_account(
				$bad,
				'jimi@contoh.id',
				[ 'sb_cashier' ],
				self::ALLOWED,
				false,
				false
			);
			assert( $error !== null, "Username '{$bad}' harus ditolak." );
		}
		echo "  [PASS] test_validate_new_account_rejects_bad_username\n";
	}

	private function test_validate_new_account_rejects_taken_username_and_email(): void {
		$taken_username = EmployeeAccountProvisioning::validate_new_account(
			'jimi.kasir',
			'jimi@contoh.id',
			[ 'sb_cashier' ],
			self::ALLOWED,
			true,
			false
		);
		assert( $taken_username !== null && str_contains( $taken_username, 'sudah dipakai' ), 'Username yang sudah dipakai harus ditolak.' );

		$taken_email = EmployeeAccountProvisioning::validate_new_account(
			'jimi.kasir',
			'jimi@contoh.id',
			[ 'sb_cashier' ],
			self::ALLOWED,
			false,
			true
		);
		assert( $taken_email !== null && str_contains( $taken_email, 'sudah dipakai' ), 'Email yang sudah dipakai harus ditolak.' );
		echo "  [PASS] test_validate_new_account_rejects_taken_username_and_email\n";
	}

	private function test_validate_new_account_rejects_bad_email_and_roles(): void {
		foreach ( [ '', 'bukan-email', 'jimi@' ] as $bad_email ) {
			$error = EmployeeAccountProvisioning::validate_new_account(
				'jimi.kasir',
				$bad_email,
				[ 'sb_cashier' ],
				self::ALLOWED,
				false,
				false
			);
			assert( $error !== null, "Email '{$bad_email}' harus ditolak." );
		}

		$no_role = EmployeeAccountProvisioning::validate_new_account(
			'jimi.kasir',
			'jimi@contoh.id',
			[],
			self::ALLOWED,
			false,
			false
		);
		assert( $no_role !== null, 'Tanpa peran terpilih harus ditolak.' );

		$forbidden = EmployeeAccountProvisioning::validate_new_account(
			'jimi.kasir',
			'jimi@contoh.id',
			[ 'administrator' ],
			self::ALLOWED,
			false,
			false
		);
		assert( $forbidden !== null, 'Peran administrator tidak boleh diberikan dari form karyawan.' );
		echo "  [PASS] test_validate_new_account_rejects_bad_email_and_roles\n";
	}

	private function test_position_role_warning(): void {
		assert(
			EmployeeAccountProvisioning::position_role_warning( 'Kasir', [ 'sb_driver' ] ) !== null,
			'Jabatan Kasir dengan akun Driver harus diperingatkan.'
		);
		assert(
			EmployeeAccountProvisioning::position_role_warning( 'Kasir', [ 'sb_cashier' ] ) === null,
			'Jabatan Kasir dengan akun Kasir tidak perlu peringatan.'
		);
		assert(
			EmployeeAccountProvisioning::position_role_warning( 'Marketing', [ 'sb_marketing', 'sb_admin' ] ) === null,
			'Multi-peran yang memuat peran jabatannya tidak perlu peringatan.'
		);
		assert(
			EmployeeAccountProvisioning::position_role_warning( 'Karyawan', [ 'sb_driver' ] ) === null,
			'Jabatan di luar label peran tidak pernah diperingatkan.'
		);
		assert(
			EmployeeAccountProvisioning::position_role_warning( 'Kenek', [] ) !== null,
			'Jabatan Kenek tanpa peran Kenek harus diperingatkan.'
		);
		echo "  [PASS] test_position_role_warning\n";
	}

	private function test_unlinked_badge_only_for_active_unlinked(): void {
		assert(
			EmployeeAccountProvisioning::needs_unlinked_badge( [ 'is_active' => 1, 'user_id' => 0 ] ),
			'Karyawan aktif tanpa akun harus ditandai belum tertaut.'
		);
		assert(
			EmployeeAccountProvisioning::needs_unlinked_badge( [ 'is_active' => 1, 'user_id' => null ] ),
			'user_id NULL sama dengan belum tertaut.'
		);
		assert(
			! EmployeeAccountProvisioning::needs_unlinked_badge( [ 'is_active' => 1, 'user_id' => 11 ] ),
			'Karyawan tertaut akun tidak ditandai.'
		);
		assert(
			! EmployeeAccountProvisioning::needs_unlinked_badge( [ 'is_active' => 0, 'user_id' => 0 ] ),
			'Karyawan nonaktif tidak ditandai belum tertaut.'
		);
		echo "  [PASS] test_unlinked_badge_only_for_active_unlinked\n";
	}
}
