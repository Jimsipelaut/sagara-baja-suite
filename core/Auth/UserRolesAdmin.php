<?php

namespace SagaraBaja\Core\Auth;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * Manajemen peran pengguna di wp-admin (0.17.7).
 *
 * Satu akun boleh memegang beberapa peran sekaligus (dipilih lewat
 * centang di halaman profil/pengguna), dan daftar peran yang bisa
 * diberikan dibatasi hanya ke 8 peran assignable (sejak 0.17.20
 * termasuk Gudang dan Keuangan).
 *
 * Urutan simpan yang benar (terverifikasi dari WordPress inti):
 * di wp-admin/user-edit.php, action 'edit_user_profile_update' /
 * 'personal_options_update' dipanggil SEBELUM edit_user() — jadi
 * handler di sini berjalan sebelum penyimpanan inti, BUKAN sesudahnya.
 * Karena itu handler menghapus $_POST['role'] setelah menerapkan
 * himpunan centang, supaya edit_user() yang berjalan sesudahnya
 * tidak punya lagi input peran untuk diterapkan (edit_user() hanya
 * membaca peran bila $_POST['role'] ada). Hasil akhir = himpunan
 * yang dicentang, apa pun isi dropdown inti.
 */
class UserRolesAdmin {

    public const NONCE_ACTION = 'sb_save_user_roles';
    public const NONCE_FIELD  = 'sb_user_roles_nonce';
    public const FIELD        = 'sb_user_roles';

    public static function register(): void {
        add_filter( 'editable_roles', [ self::class, 'editable_roles' ] );
        add_action( 'show_user_profile', [ self::class, 'render_role_checkboxes' ] );
        add_action( 'edit_user_profile', [ self::class, 'render_role_checkboxes' ] );
        add_action( 'personal_options_update', [ self::class, 'handle_save_roles' ] );
        add_action( 'edit_user_profile_update', [ self::class, 'handle_save_roles' ] );
    }

    /**
     * Saring daftar peran yang bisa diberikan/dipilih hanya ke
     * 8 peran assignable (Owner, Admin, Kasir, Marketing, Gudang,
     * Keuangan, Driver, Kenek). Berlaku untuk semua pengguna, termasuk saat pembuatan
     * pengguna baru (dropdown user-new.php).
     */
    public static function editable_roles( array $roles ): array {
        $definitions = Roles::get_role_definitions();
        $out         = [];

        foreach ( Roles::assignable_role_keys() as $key ) {
            if ( ! isset( $definitions[ $key ] ) ) {
                continue;
            }

            $out[ $key ] = [
                'name'         => $definitions[ $key ]['label'],
                'capabilities' => $definitions[ $key ]['caps'],
            ];
        }

        return $out;
    }

    /**
     * Daftar centang 8 peran di halaman profil/pengguna.
     * Hanya tampil untuk pemegang sb_manage_settings (praktisnya
     * hanya Owner). Peran di luar 8 itu tidak diubah di sini dan
     * dicatat agar tidak hilang diam-diam.
     */
    public static function render_role_checkboxes( \WP_User $user ): void {
        if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
            return;
        }

        $assignable  = Roles::assignable_role_keys();
        $definitions = Roles::get_role_definitions();
        $held        = is_array( $user->roles ) ? $user->roles : [];
        $extra       = array_values( array_diff( $held, $assignable ) );

        echo '<h2>' . esc_html__( 'Peran Pengguna', 'sagara-baja-suite' ) . '</h2>';
        echo '<table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'Peran', 'sagara-baja-suite' ) . '</th><td>';

        wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

        foreach ( $assignable as $key ) {
            if ( ! isset( $definitions[ $key ] ) ) {
                continue;
            }

            $checked = in_array( $key, $held, true ) ? ' checked' : '';
            echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD ) . '[]" value="' . esc_attr( $key ) . '"' . $checked . ' /> ' . esc_html( $definitions[ $key ]['label'] ) . '</label><br />';
        }

        echo '<p class="description">' . esc_html__( 'Satu akun boleh memegang beberapa peran. Daftar centang inilah yang berlaku saat profil disimpan — pilihan pada daftar peran bawaan WordPress di atas akan ditimpa oleh daftar ini.', 'sagara-baja-suite' ) . '</p>';

        if ( ! empty( $extra ) ) {
            echo '<p class="description">' . esc_html__( 'Peran lain yang sudah dipegang akun ini tetap dipertahankan dan tidak diubah di sini: ', 'sagara-baja-suite' ) . esc_html( implode( ', ', $extra ) ) . '</p>';
        }

        echo '</td></tr></table>';
    }

    /**
     * Terapkan himpunan peran dari centang saat profil disimpan.
     * Berjalan sebelum edit_user() inti (lihat docblock kelas):
     * $_POST['role'] dihapus supaya dropdown inti tidak menimpa
     * hasil centang sesudahnya.
     */
    public static function handle_save_roles( int $user_id ): void {
        if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
            return;
        }

        $nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_key( wp_unslash( (string) $_POST[ self::NONCE_FIELD ] ) ) : '';

        if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
            wp_die( 'Nonce tidak valid. Perubahan peran dibatalkan.' );
        }

        $user = new \WP_User( $user_id );

        if ( empty( $user->ID ) ) {
            return;
        }

        $assignable = Roles::assignable_role_keys();
        $posted     = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? $_POST[ self::FIELD ] : [];
        $selected   = [];

        foreach ( $posted as $key ) {
            $key = sanitize_key( wp_unslash( (string) $key ) );

            if ( in_array( $key, $assignable, true ) && ! in_array( $key, $selected, true ) ) {
                $selected[] = $key;
            }
        }

        if ( empty( $selected ) ) {
            wp_die( 'Pengguna harus memegang minimal satu peran. Perubahan peran dibatalkan.' );
        }

        $held = is_array( $user->roles ) ? $user->roles : [];

        if ( $user_id === get_current_user_id() && in_array( Roles::ROLE_OWNER, $held, true ) && ! in_array( Roles::ROLE_OWNER, $selected, true ) ) {
            wp_die( 'Anda tidak dapat menghapus peran Owner dari akun Anda sendiri. Perubahan peran dibatalkan.' );
        }

        foreach ( $assignable as $key ) {
            if ( in_array( $key, $selected, true ) ) {
                $user->add_role( $key );
            } else {
                $user->remove_role( $key );
            }
        }

        // Bump hanya bila himpunan peran assignable benar-benar
        // berubah — simpan profil tanpa mengubah centang bukan
        // peristiwa. Sesudah add/remove_role berhasil diterapkan.
        $held_assignable = array_values( array_intersect( $held, $assignable ) );
        sort( $held_assignable );
        $selected_sorted = $selected;
        sort( $selected_sorted );
        if ( $held_assignable !== $selected_sorted ) {
            ChangeLog::note( 'settings', 'Peran pengguna #' . $user_id . ' diubah.' );
            DataVersion::bump( 'settings' );
        }

        unset( $_POST['role'] );
    }
}
