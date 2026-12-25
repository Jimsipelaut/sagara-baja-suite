<?php
namespace SagaraBaja\Core;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * Kontrak boot plugin role (0.17.61, diperbaiki 0.17.62). Plugin role
 * hanya mendaftarkan komponen permukaannya; data dan aturan bisnis
 * tetap milik Core.
 *
 * Urutan load file plugin aktif tidak dijamin WordPress: plugin role
 * dapat ter-include sebelum Core. Karena itu file plugin role
 * mendaftarkan hook aktivasi/deaktivasi sendiri saat di-include dan
 * menunda boot() sampai plugins_loaded, saat Core yang aktif pasti
 * sudah ter-include. boot() sendiri tidak boleh menilai keberadaan
 * Core dari keadaan saat file role pertama kali dimuat.
 */
class RolePlugin {
    public const CORE_API_VERSION = 1;

    /** Prioritas deklarasi komponen role pada plugins_loaded. */
    public const DECLARE_PRIORITY = 10;

    /** @var array<string,bool> */
    private static array $booted = [];

    /**
     * Jadwalkan deklarasi komponen role. Dipanggil dari callback
     * plugins_loaded prioritas 5 di file plugin role; deklarasi
     * berjalan pada prioritas 10 dan Core memfinalisasi registrasi
     * permukaan pada prioritas 20, sesudah semua role mendeklarasikan
     * komponennya.
     *
     * @param string[] $components
     */
    public static function boot( string $slug, string $label, array $components, string $plugin_file ): void {
        if ( isset( self::$booted[ $slug ] ) ) {
            return;
        }
        self::$booted[ $slug ] = true;

        $version = self::plugin_version( $plugin_file );
        add_action( 'plugins_loaded', static function() use ( $slug, $label, $components, $version ): void {
            if ( ! self::core_is_compatible() ) {
                add_action( 'admin_notices', static function() use ( $label ): void {
                    echo '<div class="notice notice-error"><p>'
                        . esc_html( sprintf( '%s membutuhkan Sagara Baja Core API %d. Aktifkan Core terlebih dahulu.', $label, self::CORE_API_VERSION ) )
                        . '</p></div>';
                } );
                return;
            }
            SurfaceRegistry::declare_role_plugin( $slug, $version );
            SurfaceRegistry::declare_components( $components );
            do_action( 'sb_role_plugin_loaded', $slug );
        }, self::DECLARE_PRIORITY );
    }

    /** Versi dari header file plugin role (untuk peringatan beda versi antar-plugin). */
    public static function plugin_version( string $plugin_file ): string {
        if ( function_exists( 'get_file_data' ) ) {
            $data = get_file_data( $plugin_file, [ 'Version' => 'Version' ] );
            if ( is_array( $data ) && ! empty( $data['Version'] ) ) {
                return trim( (string) $data['Version'] );
            }
        }
        if ( is_file( $plugin_file ) ) {
            $head = (string) file_get_contents( $plugin_file, false, null, 0, 8192 );
            if ( preg_match( '/^\s*\*?\s*Version:\s*(\S+)/m', $head, $m ) ) {
                return trim( $m[1] );
            }
        }
        return '';
    }

    public static function core_is_compatible(): bool {
        return defined( 'SB_CORE_API_VERSION' )
            && (int) SB_CORE_API_VERSION === self::CORE_API_VERSION
            && class_exists( SurfaceCatalog::class );
    }

    /** @param string[] $components */
    public static function activate( string $slug, string $label, array $components, string $plugin_file ): void {
        if ( ! self::core_is_compatible() ) {
            if ( function_exists( 'deactivate_plugins' ) && function_exists( 'plugin_basename' ) ) {
                deactivate_plugins( plugin_basename( $plugin_file ) );
            }
            wp_die( esc_html( sprintf( '%s tidak dapat diaktifkan sebelum Sagara Baja Core aktif.', $label ) ) );
        }
        SurfaceCatalog::ensure_pages( $components );
        do_action( 'sb_role_plugin_activated', $slug );
        flush_rewrite_rules();
        // 0.17.94: purge cache juga sesudah plugin role aktif —
        // purge Core saja menyisakan redirect basi /dashboard/
        // yang ter-cache sebelum semua permukaan terdeklarasi.
        if ( function_exists( 'do_action' ) ) {
            do_action( 'litespeed_purge_all' );
        }
    }

    public static function deactivate( string $slug ): void {
        // Deaktivasi plugin role tidak menghapus data, role, tabel,
        // option, atau halaman Core.
        do_action( 'sb_role_plugin_deactivated', $slug );
        flush_rewrite_rules();
    }

    public static function reset_for_tests(): void {
        self::$booted = [];
    }
}
