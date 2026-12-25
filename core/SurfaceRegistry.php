<?php
namespace SagaraBaja\Core;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * Registry permukaan role (0.17.61).
 *
 * Komponen permukaan lama (menu, shortcode, handler) boleh diminta
 * oleh lebih dari satu plugin role, misalnya Penjualan dipakai
 * Marketing dan Kasir. Registry memastikan tiap komponen hanya
 * didaftarkan sekali per request sehingga hook/menu/shortcode tidak
 * dobel bila beberapa plugin role aktif bersamaan.
 */
class SurfaceRegistry {
    /** @var array<string,bool> */
    private static array $registered = [];

    /** @var array<string,bool> */
    private static array $pages_ensured = [];

    /** @var array<string,bool> */
    private static array $declared = [];

    private static bool $finalized = false;

    /** @var array<string,bool> */
    private static array $active_role_plugins = [];

    /** @var array<string,string> slug plugin role => versi headernya */
    private static array $role_plugin_versions = [];

    public static function register_once( string $component, callable $registrar ): bool {
        if ( isset( self::$registered[ $component ] ) ) {
            return false;
        }
        self::$registered[ $component ] = true;
        $registrar();
        return true;
    }

    public static function ensure_page_once( string $component, callable $ensurer ): bool {
        if ( isset( self::$pages_ensured[ $component ] ) ) {
            return false;
        }
        self::$pages_ensured[ $component ] = true;
        $ensurer();
        return true;
    }

    /** @param string[] $components */
    public static function declare_components( array $components ): void {
        foreach ( $components as $component ) {
            self::$declared[ $component ] = true;
        }
    }

    /** @return string[] */
    public static function declared_components(): array {
        return array_keys( self::$declared );
    }

    public static function is_declared( string $component ): bool {
        return isset( self::$declared[ $component ] );
    }

    public static function declare_role_plugin( string $slug, string $version = '' ): void {
        self::$active_role_plugins[ $slug ] = true;
        if ( $version !== '' ) {
            self::$role_plugin_versions[ $slug ] = $version;
        }
    }

    /** @return array<string,string> */
    public static function role_plugin_versions(): array {
        return self::$role_plugin_versions;
    }

    /** @return string[] */
    public static function active_role_plugins(): array {
        return array_keys( self::$active_role_plugins );
    }

    public static function is_role_plugin_active( string $slug ): bool {
        return isset( self::$active_role_plugins[ $slug ] );
    }

    public static function mark_finalized(): void {
        self::$finalized = true;
    }

    public static function is_finalized(): bool {
        return self::$finalized;
    }

    /** @return string[] */
    public static function registered_components(): array {
        return array_keys( self::$registered );
    }

    public static function reset_for_tests(): void {
        self::$registered = [];
        self::$pages_ensured = [];
        self::$declared = [];
        self::$finalized = false;
        self::$active_role_plugins = [];
        self::$role_plugin_versions = [];
    }
}
