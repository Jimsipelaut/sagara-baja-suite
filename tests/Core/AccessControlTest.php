<?php
namespace SagaraBaja\Tests\Core;

use SagaraBaja\Core\Auth\AccessControl;
use SagaraBaja\Core\Auth\Roles;

/**
 * AccessControlTest — kunci wp-admin Fase 1 Dashboard Depan (0.9.0).
 *
 * Yang diuji adalah keputusan murni AccessControl: peran operasional
 * dikunci, administrator + sb_owner lolos, admin-ajax/admin-post/REST
 * tidak pernah diblokir, admin bar disembunyikan, dan redirect login
 * menuju Dashboard Depan.
 */
class AccessControlTest {

	public function run(): void {
		$GLOBALS['_mock_filters'] = [];
		$this->test_default_locked_roles();
		$this->test_operational_roles_locked();
		$this->test_marketing_locked_and_redirected();
		$this->test_privileged_roles_never_locked();
		$this->test_privileged_wins_over_operational();
		$this->test_guest_not_locked();
		$this->test_admin_page_blocked_for_cashier();
		$this->test_ajax_and_admin_post_exempt();
		$this->test_rest_exempt();
		$this->test_profile_page_also_blocked();
		$this->test_admin_bar_visibility();
		$this->test_login_redirect_targets();
		$this->test_filter_can_change_locked_roles();
		$this->test_register_hooks();
	}

	private function ctx( string $pagenow = 'admin.php', bool $ajax = false, bool $rest = false ): array {
		return [ 'pagenow' => $pagenow, 'doing_ajax' => $ajax, 'doing_rest' => $rest ];
	}

	private function test_default_locked_roles(): void {
		$locked = AccessControl::locked_roles();
		foreach ( [ Roles::ROLE_ADMIN, Roles::ROLE_CASHIER, Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE, Roles::ROLE_EMPLOYEE, Roles::ROLE_MARKETING, Roles::ROLE_DRIVER, Roles::ROLE_KENEK ] as $role ) {
			assert( in_array( $role, $locked, true ), "Daftar kunci bawaan harus memuat {$role} (0.17.14: + sb_driver, sb_kenek, peran jabatan). Dapat: " . implode( ',', $locked ) );
		}
		assert( ! in_array( Roles::ROLE_OWNER, $locked, true ), 'sb_owner TIDAK boleh ada di daftar kunci.' );
		assert( ! in_array( 'administrator', $locked, true ), 'administrator TIDAK boleh ada di daftar kunci.' );
		assert( in_array( Roles::ROLE_MARKETING, $locked, true ), 'sb_marketing HARUS ada di daftar kunci (peran operasional).' );
		echo "  [PASS] test_default_locked_roles\n";
	}

	private function test_operational_roles_locked(): void {
		foreach ( [ Roles::ROLE_ADMIN, Roles::ROLE_CASHIER, Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE, Roles::ROLE_EMPLOYEE, Roles::ROLE_MARKETING, Roles::ROLE_DRIVER, Roles::ROLE_KENEK ] as $role ) {
			assert( AccessControl::user_is_locked( [ $role ] ), "Peran {$role} harus terkunci dari wp-admin." );
		}
		echo "  [PASS] test_operational_roles_locked\n";
	}

	/**
	 * 0.17.3 — Marketing dikunci dari wp-admin seperti peran operasional
	 * lain (login diarahkan ke Dashboard Depan, admin bar hilang), tapi
	 * admin-post tetap lolos agar Cetak PO dari front-end bisa dibuka.
	 */
	private function test_marketing_locked_and_redirected(): void {
		assert( AccessControl::user_is_locked( [ Roles::ROLE_MARKETING ] ), 'Marketing harus terkunci dari wp-admin.' );
		assert( AccessControl::should_block_access( [ Roles::ROLE_MARKETING ], $this->ctx( 'admin.php' ) ), 'Marketing membuka admin.php harus diblokir.' );
		assert( ! AccessControl::should_block_access( [ Roles::ROLE_MARKETING ], $this->ctx( 'admin-post.php' ) ), 'admin-post.php TIDAK boleh diblokir untuk Marketing (cetak PO front-end).' );
		assert( ! AccessControl::user_is_locked( [ Roles::ROLE_MARKETING, Roles::ROLE_OWNER ] ), 'Marketing + owner sekaligus harus LOLOS (peran istimewa menang).' );
		assert( AccessControl::admin_bar_visible( [ Roles::ROLE_MARKETING ], true ) === false, 'Admin bar harus hilang untuk Marketing.' );
		$redirect = AccessControl::redirect_after_login( [ Roles::ROLE_MARKETING ], 'http://example.test/wp-admin/' );
		assert( str_contains( $redirect, '/dashboard/' ), "Marketing setelah login harus ke Dashboard Depan. Dapat: {$redirect}" );
		echo "  [PASS] test_marketing_locked_and_redirected\n";
	}

	private function test_privileged_roles_never_locked(): void {
		assert( ! AccessControl::user_is_locked( [ 'administrator' ] ), 'administrator harus lolos wp-admin.' );
		assert( ! AccessControl::user_is_locked( [ Roles::ROLE_OWNER ] ), 'sb_owner (Super Admin / akun Owner Ramdan) harus lolos wp-admin.' );
		assert( ! AccessControl::should_block_access( [ 'administrator' ], $this->ctx() ), 'administrator tidak boleh diblokir.' );
		assert( ! AccessControl::should_block_access( [ Roles::ROLE_OWNER ], $this->ctx() ), 'sb_owner tidak boleh diblokir.' );
		echo "  [PASS] test_privileged_roles_never_locked\n";
	}

	private function test_privileged_wins_over_operational(): void {
		assert( ! AccessControl::user_is_locked( [ Roles::ROLE_CASHIER, Roles::ROLE_OWNER ] ), 'User kasir + owner sekaligus harus LOLOS (peran istimewa menang).' );
		assert( ! AccessControl::user_is_locked( [ Roles::ROLE_FINANCE, 'administrator' ] ), 'User finance + administrator sekaligus harus LOLOS.' );
		echo "  [PASS] test_privileged_wins_over_operational\n";
	}

	private function test_guest_not_locked(): void {
		assert( ! AccessControl::user_is_locked( [] ), 'Tanpa peran (tamu) tidak dikunci oleh AccessControl.' );
		assert( ! AccessControl::should_block_access( [], $this->ctx() ), 'Tamu tidak diblokir di sini (wp-login menanganinya).' );
		echo "  [PASS] test_guest_not_locked\n";
	}

	private function test_admin_page_blocked_for_cashier(): void {
		assert( AccessControl::should_block_access( [ Roles::ROLE_CASHIER ], $this->ctx( 'admin.php' ) ), 'Kasir membuka admin.php harus diblokir.' );
		assert( AccessControl::should_block_access( [ Roles::ROLE_WAREHOUSE ], $this->ctx( 'index.php' ) ), 'Gudang membuka dashboard wp-admin harus diblokir.' );
		assert( AccessControl::should_block_access( [ Roles::ROLE_FINANCE ], $this->ctx( 'edit.php' ) ), 'Keuangan membuka halaman admin harus diblokir.' );
		echo "  [PASS] test_admin_page_blocked_for_cashier\n";
	}

	private function test_ajax_and_admin_post_exempt(): void {
		assert( ! AccessControl::should_block_access( [ Roles::ROLE_CASHIER ], $this->ctx( 'admin-ajax.php', true ) ), 'admin-ajax.php TIDAK boleh diblokir (POS front-end memakainya).' );
		assert( ! AccessControl::should_block_access( [ Roles::ROLE_CASHIER ], $this->ctx( 'admin-ajax.php', false ) ), 'pagenow admin-ajax.php lolos walau flag ajax tidak terbaca.' );
		assert( ! AccessControl::should_block_access( [ Roles::ROLE_CASHIER ], $this->ctx( 'admin-post.php' ) ), 'admin-post.php TIDAK boleh diblokir (cetak invoice/surat jalan front-end).' );
		assert( ! AccessControl::should_block_access( [ Roles::ROLE_EMPLOYEE ], $this->ctx( 'admin-ajax.php', true ) ), 'AJAX karyawan (scan absensi) harus lolos.' );
		echo "  [PASS] test_ajax_and_admin_post_exempt\n";
	}

	private function test_rest_exempt(): void {
		assert( ! AccessControl::should_block_access( [ Roles::ROLE_CASHIER ], $this->ctx( 'index.php', false, true ) ), 'Request REST tidak boleh diblokir.' );
		echo "  [PASS] test_rest_exempt\n";
	}

	private function test_profile_page_also_blocked(): void {
		assert( AccessControl::should_block_access( [ Roles::ROLE_EMPLOYEE ], $this->ctx( 'profile.php' ) ), 'Halaman profil wp-admin ikut dikunci — profil sendiri tidak diperlukan di wp-admin.' );
		echo "  [PASS] test_profile_page_also_blocked\n";
	}

	private function test_admin_bar_visibility(): void {
		assert( AccessControl::admin_bar_visible( [ Roles::ROLE_CASHIER ], true ) === false, 'Admin bar harus hilang untuk kasir.' );
		assert( AccessControl::admin_bar_visible( [ Roles::ROLE_OWNER ], true ) === true, 'Admin bar tetap tampil untuk owner.' );
		assert( AccessControl::admin_bar_visible( [ 'administrator' ], true ) === true, 'Admin bar tetap tampil untuk administrator.' );
		echo "  [PASS] test_admin_bar_visibility\n";
	}

	private function test_login_redirect_targets(): void {
		$default = 'http://example.test/wp-admin/';
		$kasir   = AccessControl::redirect_after_login( [ Roles::ROLE_CASHIER ], $default );
		assert( str_contains( $kasir, '/kasir/' ), "Kasir murni setelah login langsung ke Meja Kasir. Dapat: {$kasir}" );
		assert( str_contains( AccessControl::redirect_after_login( [ Roles::ROLE_OWNER ], $default ), '/dashboard/' ), 'Owner setelah login ke Ringkasan Owner.' );
		assert( AccessControl::redirect_after_login( [ 'administrator' ], $default ) === $default, 'Administrator WordPress tetap ke tujuan bawaan.' );
		assert( AccessControl::redirect_after_login( [], $default ) === $default, 'Tanpa peran tetap ke tujuan bawaan.' );
		echo "  [PASS] test_login_redirect_targets\n";
	}

	private function test_filter_can_change_locked_roles(): void {
		$GLOBALS['_mock_filters'][ AccessControl::FILTER_LOCKED_ROLES ] = static fn( $defaults ) => [ Roles::ROLE_CASHIER ];
		assert( AccessControl::locked_roles() === [ Roles::ROLE_CASHIER ], 'Filter sb_locked_admin_roles harus mengganti daftar kunci.' );
		assert( AccessControl::user_is_locked( [ Roles::ROLE_CASHIER ] ), 'Kasir tetap terkunci lewat filter.' );
		assert( ! AccessControl::user_is_locked( [ Roles::ROLE_WAREHOUSE ] ), 'Gudang tidak terkunci bila filter mengeluarkannya.' );
		$GLOBALS['_mock_filters'] = [];
		assert( AccessControl::user_is_locked( [ Roles::ROLE_WAREHOUSE ] ), 'Setelah filter dibersihkan, daftar bawaan berlaku lagi.' );
		echo "  [PASS] test_filter_can_change_locked_roles\n";
	}

	private function test_register_hooks(): void {
		$GLOBALS['_mock_hooks'] = [];
		AccessControl::register();
		$tags = array_map( static fn( $h ) => $h[0] . ':' . $h[1], $GLOBALS['_mock_hooks'] );
		assert( in_array( 'action:admin_init', $tags, true ), 'AccessControl harus mengait admin_init.' );
		assert( in_array( 'filter:show_admin_bar', $tags, true ), 'AccessControl harus mengait show_admin_bar.' );
		assert( in_array( 'filter:login_redirect', $tags, true ), 'AccessControl harus mengait login_redirect.' );
		echo "  [PASS] test_register_hooks\n";
	}
}
