<?php

namespace SagaraBaja\Core\Auth;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\SafeError;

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
 *
 * Penjaga anti-fatal layar pengguna (0.17.46): temuan pemasangan
 * staging 14 Des 2026 — pembuatan pengguna menampilkan galat
 * kritis sesudah akun tersimpan. Di runtime VM (WP 7.2, PHP 8.1,
 * tema bawaan, id_ID, instalasi segar dari ZIP, seed dummy)
 * pembuatan 6 akun uji bersih 6/6, dan plugin tidak punya hook
 * pembuatan pengguna; gejala yang sama persis hanya tereproduksi
 * bila mailer hosting melempar Error saat notifikasi pengguna
 * baru dikirim. Apa pun penyebab di hosting, hook layar pengguna
 * plugin ini tidak boleh ikut menjatuhkan wp-admin: kegagalan
 * tak terduga dicatat ke log dan dijawab dengan fallback aman
 * (daftar peran/cap inti apa adanya, centang tidak dirender,
 * simpan peran dibatalkan berpesan bersih).
 */
class UserRolesAdmin {

    public const NONCE_ACTION = 'sb_save_user_roles';
    public const NONCE_FIELD  = 'sb_user_roles_nonce';
    public const FIELD        = 'sb_user_roles';

    public static function register(): void {
        self::register_guards();
        self::register_ui();
    }

    /** Penjaga global milik Core, aktif walau plugin Owner nonaktif. */
    public static function register_guards(): void {
        add_filter( 'editable_roles', [ self::class, 'editable_roles' ] );
        add_filter( 'map_meta_cap', [ self::class, 'map_meta_cap' ], 10, 4 );
    }

    /** Centang multi-peran milik permukaan Owner. */
    public static function register_ui(): void {
        add_action( 'show_user_profile', [ self::class, 'render_role_checkboxes' ] );
        add_action( 'edit_user_profile', [ self::class, 'render_role_checkboxes' ] );
        add_action( 'personal_options_update', [ self::class, 'handle_save_roles' ] );
        add_action( 'edit_user_profile_update', [ self::class, 'handle_save_roles' ] );
    }

    /** Meta-cap yang menyasar satu akun pengguna tertentu. */
    public const USER_META_CAPS = [ 'edit_user', 'delete_user', 'promote_user', 'remove_user' ];

    /**
     * Keputusan murni T-17: aktor bukan administrator tidak
     * boleh mengedit/menghapus/mempromosikan/mengeluarkan akun
     * yang memegang peran administrator — cap inti Owner
     * (edit_users dll.) tidak lagi bisa dipakai mengganti
     * email/kata sandi atau menghapus administrator dan
     * mengambil alih situs. Kelola pengguna biasa tidak berubah.
     *
     * @param string[] $caps         Cap hasil pemetaan inti.
     * @param string[] $actor_roles  Peran aktor.
     * @param string[] $target_roles Peran akun sasaran.
     * @return string[]
     */
    public static function meta_cap_guard( array $caps, string $cap, array $actor_roles, array $target_roles ): array {
        if ( ! in_array( $cap, self::USER_META_CAPS, true ) ) {
            return $caps;
        }
        // Audit B: akun sb_owner tidak boleh diedit/dihapus/
        // dipromosikan/dikeluarkan oleh aktor bukan sb_owner —
        // termasuk administrator WP (cabut Owner lewat wp-admin).
        if ( in_array( Roles::ROLE_OWNER, $target_roles, true )
            && ! in_array( Roles::ROLE_OWNER, $actor_roles, true ) ) {
            return [ 'do_not_allow' ];
        }
        if ( in_array( 'administrator', $actor_roles, true ) ) {
            return $caps;
        }
        if ( in_array( 'administrator', $target_roles, true ) ) {
            return [ 'do_not_allow' ];
        }
        return $caps;
    }

    /**
     * Filter map_meta_cap: terapkan meta_cap_guard() dengan
     * peran aktor/sasaran dari WordPress.
     *
     * @param string[] $caps
     * @param mixed    $user_id ID aktor.
     * @param array    $args    Argumen meta-cap (args[0] = ID sasaran).
     * @return string[]
     */
    public static function map_meta_cap( array $caps, string $cap, $user_id, array $args ): array {
        try {
            return static::map_meta_cap_inner( $caps, $cap, $user_id, $args );
        } catch ( \Throwable $e ) {
            SafeError::logThrowable( $e, 'Penjaga meta-cap pengguna gagal; cap inti dipakai apa adanya' );
            return $caps;
        }
    }

    protected static function map_meta_cap_inner( array $caps, string $cap, $user_id, array $args ): array {
        if ( ! in_array( $cap, self::USER_META_CAPS, true ) || empty( $args[0] ) ) {
            return $caps;
        }
        $actor  = function_exists( 'get_userdata' ) ? get_userdata( (int) $user_id ) : null;
        $target = function_exists( 'get_userdata' ) ? get_userdata( (int) $args[0] ) : null;
        if ( ! $actor || ! $target ) {
            return $caps;
        }
        return self::meta_cap_guard(
            $caps,
            $cap,
            is_array( $actor->roles ?? null ) ? $actor->roles : [],
            is_array( $target->roles ?? null ) ? $target->roles : []
        );
    }

    /**
     * Saring daftar peran yang bisa diberikan/dipilih hanya ke
     * 8 peran assignable (Owner, Admin, Kasir, Marketing, Gudang,
     * Keuangan, Driver, Kenek). Berlaku untuk semua pengguna, termasuk saat pembuatan
     * pengguna baru (dropdown user-new.php).
     */
    public static function editable_roles( array $roles ): array {
        try {
            return static::build_editable_roles( $roles );
        } catch ( \Throwable $e ) {
            SafeError::logThrowable( $e, 'Daftar peran assignable gagal dibangun; daftar peran inti dipakai apa adanya' );
            return $roles;
        }
    }

    /**
     * Aktor semasa adalah Owner? Peran sb_owner menentukan;
     * administrator tanpa sb_owner BUKAN Owner walau cap lama
     * sb_manage_settings masih tersimpan sebelum reaktivasi.
     * Konteks tanpa peran terbaca (harness) memakai cap
     * sb_manage_settings sebagai penanda Owner.
     */
    public static function actor_is_owner(): bool {
        $actor = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
        $roles = $actor && is_array( $actor->roles ?? null ) ? $actor->roles : [];
        if ( in_array( Roles::ROLE_OWNER, $roles, true ) ) {
            return true;
        }
        if ( in_array( 'administrator', $roles, true ) ) {
            return false;
        }
        return function_exists( 'current_user_can' )
            && current_user_can( Capabilities::MANAGE_SETTINGS );
    }

    protected static function build_editable_roles( array $roles ): array {
        $definitions = Roles::get_role_definitions();
        $out         = [];

        foreach ( Roles::assignable_role_keys() as $key ) {
            // Audit B: sb_owner hanya boleh diberikan Owner —
            // administrator tidak bisa mengangkat dirinya (atau
            // akun lain) menjadi Owner lewat dropdown inti.
            if ( $key === Roles::ROLE_OWNER && ! self::actor_is_owner() ) {
                continue;
            }
            if ( isset( $definitions[ $key ] ) ) {
                $out[ $key ] = [
                    'name'         => $definitions[ $key ]['label'],
                    'capabilities' => $definitions[ $key ]['caps'],
                ];
                continue;
            }
            // T-15 (0.17.28): jabatan kustom — label + cap dari
            // peran WP yang dibuat master Jabatan.
            $role = function_exists( 'get_role' ) ? get_role( $key ) : null;
            $out[ $key ] = [
                'name'         => Roles::role_label( $key ),
                'capabilities' => $role && isset( $role->capabilities ) && is_array( $role->capabilities )
                    ? $role->capabilities
                    : [ 'read' => true ],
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
        ob_start();
        try {
            static::render_role_checkboxes_inner( $user );
            echo ob_get_clean();
        } catch ( \Throwable $e ) {
            ob_end_clean();
            SafeError::logThrowable( $e, 'Centang peran pengguna gagal dirender; bagian peran dilewati' );
        }
    }

    protected static function render_role_checkboxes_inner( \WP_User $user ): void {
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
            if ( $key === Roles::ROLE_OWNER && ! self::actor_is_owner() ) {
                continue;
            }
            $checked = in_array( $key, $held, true ) ? ' checked' : '';
            echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD ) . '[]" value="' . esc_attr( $key ) . '"' . $checked . ' /> ' . esc_html( Roles::role_label( $key ) ) . '</label><br />';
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
        try {
            static::handle_save_roles_inner( $user_id );
        } catch ( \Throwable $e ) {
            // wp_die() adalah alur kontrol yang disengaja (pesan
            // bersih sudah dipilih di dalam), bukan kegagalan.
            if ( false !== stripos( get_class( $e ), 'wp_die' ) || false !== stripos( get_class( $e ), 'wpdie' ) ) {
                throw $e;
            }
            SafeError::logThrowable( $e, 'Simpan peran pengguna gagal tak terduga; perubahan peran dibatalkan' );
            wp_die( 'Perubahan peran gagal disimpan. Coba lagi; bila berulang, periksa log server.' );
        }
    }

    protected static function handle_save_roles_inner( int $user_id ): void {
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

        // T-17 (0.17.28): peran akun administrator tidak diubah
        // lewat centang ini oleh aktor bukan administrator.
        $actor = function_exists( 'get_userdata' ) ? get_userdata( get_current_user_id() ) : null;
        $actor_roles = $actor && is_array( $actor->roles ?? null ) ? $actor->roles : [];
        if ( in_array( 'administrator', is_array( $user->roles ) ? $user->roles : [], true )
            && ! in_array( 'administrator', $actor_roles, true ) ) {
            wp_die( 'Akun administrator WordPress tidak dapat diubah oleh peran Sagara Baja.' );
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

        // Audit B: aktor bukan Owner tidak bisa menambah maupun
        // mencabut sb_owner — status Owner sasaran dipertahankan
        // apa adanya walau centang/kiriman POST berkata lain.
        if ( ! self::actor_is_owner() ) {
            $selected = array_values( array_diff( $selected, [ Roles::ROLE_OWNER ] ) );
            if ( in_array( Roles::ROLE_OWNER, $held, true ) ) {
                $selected[] = Roles::ROLE_OWNER;
            }
            if ( empty( $selected ) ) {
                wp_die( 'Pengguna harus memegang minimal satu peran. Perubahan peran dibatalkan.' );
            }
        }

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
