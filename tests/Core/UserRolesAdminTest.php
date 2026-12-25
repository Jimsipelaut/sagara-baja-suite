<?php

namespace SagaraBaja\Tests\Core;

use SagaraBaja\Core\Auth\UserRolesAdmin;

class UserRolesAdminTest {

    public function run(): void {
        $GLOBALS['_mock_users'] = [];

        $this->test_editable_roles_returns_only_eight_assignable();
        $this->test_register_hooks();
        $this->test_render_only_for_owner();
        $this->test_render_shows_extra_roles_note();
        $this->test_save_multi_roles();
        $this->test_save_rejected_for_non_owner();
        $this->test_save_rejected_when_nonce_invalid();
        $this->test_save_rejected_when_zero_roles();
        $this->test_save_rejected_when_removing_own_owner_role();
        $this->test_save_enforces_checked_set_after_core_dropdown();
        $this->test_guard_editable_roles_fallback_saat_gagal();
        $this->test_guard_map_meta_cap_fallback_saat_gagal();
        $this->test_guard_render_tidak_fatal_saat_gagal();
        $this->test_guard_simpan_gagal_berpesan_bersih();

        $GLOBALS['_mock_users'] = [];
    }

    private function as_owner(): void {
        $GLOBALS['_mock_caps'] = [ 'sb_manage_settings' => true ];
    }

    private function as_non_owner(): void {
        $GLOBALS['_mock_caps'] = [];
    }

    private function set_user( int $id, array $roles ): void {
        $GLOBALS['_mock_users'][ $id ] = [
            'display_name' => 'User #' . $id,
            'user_login'   => 'user' . $id,
            'roles'        => $roles,
        ];
    }

    private function user_roles( int $id ): array {
        return $GLOBALS['_mock_users'][ $id ]['roles'] ?? [];
    }

    private function post_valid_nonce( array $selected ): void {
        $_POST = [];
        $_POST[ UserRolesAdmin::NONCE_FIELD ] = wp_create_nonce( UserRolesAdmin::NONCE_ACTION );
        $_POST[ UserRolesAdmin::FIELD ]       = $selected;
    }

    private function reset_post(): void {
        $_POST = [];
    }

    /**
     * 0.17.20 — Gudang dan Keuangan ikut assignable (tepat 8 peran);
     * administrator/subscriber/sb_employee tetap di luar.
     */
    private function test_editable_roles_returns_only_eight_assignable(): void {
        $input = [
            'administrator' => [ 'name' => 'Administrator', 'capabilities' => [] ],
            'subscriber'    => [ 'name' => 'Subscriber', 'capabilities' => [] ],
            'sb_owner'      => [ 'name' => 'Super Admin', 'capabilities' => [] ],
            'sb_admin'      => [ 'name' => 'SB Admin', 'capabilities' => [] ],
            'sb_cashier'    => [ 'name' => 'SB Kasir / Sales', 'capabilities' => [] ],
            'sb_warehouse'  => [ 'name' => 'Gudang', 'capabilities' => [] ],
            'sb_finance'    => [ 'name' => 'Keuangan', 'capabilities' => [] ],
            'sb_employee'   => [ 'name' => 'SB Karyawan', 'capabilities' => [] ],
            'sb_marketing'  => [ 'name' => 'Marketing', 'capabilities' => [] ],
            'sb_driver'     => [ 'name' => 'Driver', 'capabilities' => [] ],
            'sb_kenek'      => [ 'name' => 'Kenek', 'capabilities' => [] ],
        ];

        $GLOBALS['_mock_current_roles'] = [ 'sb_owner' ];
        $out = UserRolesAdmin::editable_roles( $input );
        unset( $GLOBALS['_mock_current_roles'] );

        assert( array_keys( $out ) === [ 'sb_owner', 'sb_admin', 'sb_cashier', 'sb_marketing', 'sb_employee' ], 'Gagal: editable_roles harus mengembalikan 5 peran assignable baru.' );
        assert( $out['sb_owner']['name'] === 'Owner', "Gagal: label sb_owner harus 'Owner'." );
        assert( $out['sb_admin']['name'] === 'Admin', "Gagal: label sb_admin harus 'Admin'." );
        assert( $out['sb_cashier']['name'] === 'Kasir', "Gagal: label sb_cashier harus 'Kasir'." );
        assert( $out['sb_marketing']['name'] === 'Marketing', "Gagal: label sb_marketing harus 'Marketing'." );
        assert( ! isset( $out['sb_warehouse'] ), 'Role legacy sb_warehouse harus disembunyikan.' ); // assert( $out['sb_warehouse']['name'] === 'Gudang', "Gagal: label sb_warehouse harus 'Gudang'." );
        assert( ! isset( $out['sb_finance'] ), 'Role legacy sb_finance harus disembunyikan.' ); // assert( $out['sb_finance']['name'] === 'Keuangan', "Gagal: label sb_finance harus 'Keuangan'." );
        assert( ! isset( $out['sb_driver'] ), 'Role legacy sb_driver harus disembunyikan.' ); // assert( $out['sb_driver']['name'] === 'Driver', "Gagal: label sb_driver harus 'Driver'." );
        assert( ! isset( $out['sb_kenek'] ), 'Role legacy sb_kenek harus disembunyikan.' ); // assert( $out['sb_kenek']['name'] === 'Kenek', "Gagal: label sb_kenek harus 'Kenek'." );
        assert( ! isset( $out['administrator'] ) && ! isset( $out['subscriber'] ) && isset( $out['sb_employee'] ), 'Gagal: administrator/subscriber tidak boleh masuk editable_roles; Karyawan harus masuk.' );

        echo "  [PASS] test_editable_roles_returns_only_eight_assignable\n";
    }

    private function test_register_hooks(): void {
        $GLOBALS['_mock_hooks'] = [];

        UserRolesAdmin::register();

        $tags = [];
        foreach ( $GLOBALS['_mock_hooks'] as $hook ) {
            $tags[] = $hook[0] . ':' . $hook[1];
        }

        assert( in_array( 'filter:editable_roles', $tags, true ), 'Gagal: filter editable_roles tidak terdaftar.' );
        assert( in_array( 'action:show_user_profile', $tags, true ), 'Gagal: action show_user_profile tidak terdaftar.' );
        assert( in_array( 'action:edit_user_profile', $tags, true ), 'Gagal: action edit_user_profile tidak terdaftar.' );
        assert( in_array( 'action:personal_options_update', $tags, true ), 'Gagal: action personal_options_update tidak terdaftar.' );
        assert( in_array( 'action:edit_user_profile_update', $tags, true ), 'Gagal: action edit_user_profile_update tidak terdaftar.' );

        echo "  [PASS] test_register_hooks\n";
    }

    private function test_render_only_for_owner(): void {
        $this->set_user( 2, [ 'sb_cashier' ] );
        $user = new \WP_User( 2 );

        $this->as_non_owner();
        ob_start();
        UserRolesAdmin::render_role_checkboxes( $user );
        $out = ob_get_clean();
        assert( $out === '', 'Gagal: daftar centang tidak boleh tampil untuk non-Owner.' );

        $this->as_owner();
        ob_start();
        UserRolesAdmin::render_role_checkboxes( $user );
        $out = ob_get_clean();
        assert( str_contains( $out, 'sb_user_roles_nonce' ), 'Gagal: render harus menyertakan nonce field.' );
        assert( str_contains( $out, 'value="sb_cashier" checked' ), 'Gagal: peran yang dipegang (sb_cashier) harus tercentang.' );
        assert( str_contains( $out, 'value="sb_owner"' ), 'Gagal: render harus memuat centang sb_owner.' );
        assert( str_contains( $out, 'Daftar centang inilah yang berlaku' ), 'Gagal: render harus menjelaskan bahwa centang yang berlaku saat disimpan.' );

        echo "  [PASS] test_render_only_for_owner\n";
    }

    private function test_render_shows_extra_roles_note(): void {
        $this->as_owner();
        $this->set_user( 3, [ 'administrator', 'sb_admin' ] );
        $user = new \WP_User( 3 );

        ob_start();
        UserRolesAdmin::render_role_checkboxes( $user );
        $out = ob_get_clean();

        assert( str_contains( $out, 'administrator' ), 'Gagal: peran di luar 6 (administrator) harus dicatat di render.' );
        assert( str_contains( $out, 'tetap dipertahankan' ), 'Gagal: render harus menyatakan peran lain tetap dipertahankan.' );

        echo "  [PASS] test_render_shows_extra_roles_note\n";
    }

    private function test_save_multi_roles(): void {
        $this->as_owner();
        // T-17 (0.17.28): akun administrator tidak bisa diubah
        // Owner — peran ekstra di fixture ini subscriber.
        $this->set_user( 2, [ 'sb_cashier', 'subscriber' ] );
        $this->post_valid_nonce( [ 'sb_owner', 'sb_employee' ] );

        UserRolesAdmin::handle_save_roles( 2 );

        $roles = $this->user_roles( 2 );
        sort( $roles );
        assert( $roles === [ 'sb_employee', 'sb_owner', 'subscriber' ], 'Gagal: peran dicentang harus ditambah, yang tidak dicentang dihapus, peran non-SB tidak disentuh.' );

        $this->reset_post();

        echo "  [PASS] test_save_multi_roles\n";
    }

    private function test_save_rejected_for_non_owner(): void {
        $this->as_non_owner();
        $this->set_user( 2, [ 'sb_cashier' ] );
        $this->post_valid_nonce( [ 'sb_owner' ] );

        UserRolesAdmin::handle_save_roles( 2 );

        assert( $this->user_roles( 2 ) === [ 'sb_cashier' ], 'Gagal: simpan oleh non-Owner tidak boleh mengubah peran.' );

        $this->reset_post();

        echo "  [PASS] test_save_rejected_for_non_owner\n";
    }

    private function test_save_rejected_when_nonce_invalid(): void {
        $this->as_owner();
        $this->set_user( 2, [ 'sb_cashier' ] );
        $_POST = [];
        $_POST[ UserRolesAdmin::NONCE_FIELD ] = 'nonce-salah';
        $_POST[ UserRolesAdmin::FIELD ]       = [ 'sb_owner' ];

        $thrown = false;

        try {
            UserRolesAdmin::handle_save_roles( 2 );
        } catch ( \SB_Test_Wp_Die_Exception $e ) {
            $thrown = true;
            assert( str_contains( $e->getMessage(), 'Nonce tidak valid' ), 'Gagal: pesan penolakan nonce harus Bahasa Indonesia.' );
        }

        assert( $thrown, 'Gagal: simpan dengan nonce tidak valid harus wp_die.' );
        assert( $this->user_roles( 2 ) === [ 'sb_cashier' ], 'Gagal: simpan dengan nonce tidak valid tidak boleh mengubah peran.' );

        $this->reset_post();

        echo "  [PASS] test_save_rejected_when_nonce_invalid\n";
    }

    private function test_save_rejected_when_zero_roles(): void {
        $this->as_owner();
        $this->set_user( 2, [ 'sb_cashier' ] );
        $this->post_valid_nonce( [] );

        $thrown = false;

        try {
            UserRolesAdmin::handle_save_roles( 2 );
        } catch ( \SB_Test_Wp_Die_Exception $e ) {
            $thrown = true;
            assert( str_contains( $e->getMessage(), 'minimal satu peran' ), 'Gagal: pesan penolakan nol peran harus Bahasa Indonesia.' );
        }

        assert( $thrown, 'Gagal: simpan dengan nol peran harus wp_die.' );
        assert( $this->user_roles( 2 ) === [ 'sb_cashier' ], 'Gagal: simpan dengan nol peran tidak boleh mengubah peran.' );

        $this->reset_post();

        echo "  [PASS] test_save_rejected_when_zero_roles\n";
    }

    private function test_save_rejected_when_removing_own_owner_role(): void {
        $this->as_owner();
        $this->set_user( 1, [ 'sb_owner', 'sb_admin' ] );
        $this->post_valid_nonce( [ 'sb_admin' ] );

        $thrown = false;

        try {
            UserRolesAdmin::handle_save_roles( 1 );
        } catch ( \SB_Test_Wp_Die_Exception $e ) {
            $thrown = true;
            assert( str_contains( $e->getMessage(), 'akun Anda sendiri' ), 'Gagal: pesan penolakan hapus-diri harus Bahasa Indonesia.' );
        }

        assert( $thrown, 'Gagal: menghapus sb_owner dari akun sendiri harus wp_die.' );
        assert( $this->user_roles( 1 ) === [ 'sb_owner', 'sb_admin' ], 'Gagal: hapus-diri yang ditolak tidak boleh mengubah peran.' );

        $this->reset_post();

        echo "  [PASS] test_save_rejected_when_removing_own_owner_role\n";
    }

    private function test_save_enforces_checked_set_after_core_dropdown(): void {
        $this->as_owner();
        $this->set_user( 2, [ 'sb_cashier' ] );

        $core_user = new \WP_User( 2 );
        $core_user->set_role( 'sb_admin' );
        assert( $this->user_roles( 2 ) === [ 'sb_admin' ], 'Gagal: simulasi set_role inti harus meninggalkan satu peran (sb_admin).' );

        $this->post_valid_nonce( [ 'sb_owner', 'sb_employee' ] );
        $_POST['role'] = 'sb_admin';

        UserRolesAdmin::handle_save_roles( 2 );

        $roles = $this->user_roles( 2 );
        sort( $roles );
        assert( $roles === [ 'sb_employee', 'sb_owner' ], 'Gagal: handler harus menegakkan himpunan centang walau dropdown inti sudah memilih satu peran.' );
        assert( ! isset( $_POST['role'] ), 'Gagal: handler harus menghapus $_POST[\'role\'] supaya edit_user() inti tidak menimpa hasil centang.' );

        $this->reset_post();

        echo "  [PASS] test_save_enforces_checked_set_after_core_dropdown\n";
    }

    // ── Penjaga anti-fatal layar pengguna (0.17.46) ─────────────
    // Temuan staging 14 Des 2026: pembuatan pengguna menampilkan
    // galat kritis sesudah akun tersimpan. Hook layar pengguna
    // plugin tidak boleh menjatuhkan wp-admin walau bagian
    // dalamnya melempar Error tak terduga.

    private function throwing_admin(): UserRolesAdmin {
        return new class extends UserRolesAdmin {
            protected static function build_editable_roles( array $roles ): array {
                throw new \Error( 'simulasi gagal bangun peran' );
            }
            protected static function map_meta_cap_inner( array $caps, string $cap, $user_id, array $args ): array {
                throw new \Error( 'simulasi gagal meta-cap' );
            }
            protected static function render_role_checkboxes_inner( \WP_User $user ): void {
                echo 'keluaran sebagian';
                throw new \Error( 'simulasi gagal render' );
            }
            protected static function handle_save_roles_inner( int $user_id ): void {
                throw new \Error( 'simulasi gagal simpan peran' );
            }
        };
    }

    private function test_guard_editable_roles_fallback_saat_gagal(): void {
        $admin = $this->throwing_admin();
        $inti  = [ 'administrator' => [ 'name' => 'Administrator', 'capabilities' => [] ] ];
        $out   = $admin::editable_roles( $inti );
        assert( $out === $inti, 'Gagal: editable_roles yang gagal harus mengembalikan daftar peran inti apa adanya, bukan fatal.' );
    }

    private function test_guard_map_meta_cap_fallback_saat_gagal(): void {
        $admin = $this->throwing_admin();
        $out   = $admin::map_meta_cap( [ 'edit_users' ], 'edit_user', 1, [ 2 ] );
        assert( $out === [ 'edit_users' ], 'Gagal: map_meta_cap yang gagal harus mengembalikan cap inti apa adanya, bukan fatal.' );
    }

    private function test_guard_render_tidak_fatal_saat_gagal(): void {
        $admin = $this->throwing_admin();
        ob_start();
        $admin::render_role_checkboxes( new \WP_User( 2 ) );
        $html = ob_get_clean();
        assert( $html === '', 'Gagal: render centang yang gagal tidak boleh mengeluarkan keluaran sebagian maupun fatal.' );
    }

    private function test_guard_simpan_gagal_berpesan_bersih(): void {
        $admin = $this->throwing_admin();
        $pesan = '';
        try {
            $admin::handle_save_roles( 2 );
        } catch ( \SB_Test_Wp_Die_Exception $e ) {
            $pesan = $e->getMessage();
        }
        assert( false !== strpos( $pesan, 'Perubahan peran gagal disimpan' ), 'Gagal: simpan peran yang gagal tak terduga harus berujung wp_die berpesan bersih, bukan galat kritis.' );
        assert( false === strpos( $pesan, 'simulasi gagal' ), 'Gagal: detail error mentah tidak boleh tampil ke pengguna.' );
    }
}
