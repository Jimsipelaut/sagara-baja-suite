<?php
namespace SagaraBaja\Tests\Core;

use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\RolePlugin;
use SagaraBaja\Core\SurfaceCatalog;
use SagaraBaja\Core\SurfaceRegistry;

class PluginSplitTest {
    public function run(): void {
        $this->test_registry_deduplicates_components();
        $this->test_role_plugin_files_and_component_union();
        $this->test_core_bootstrap_contract();
        $this->test_legacy_role_migration_is_safe();
        $this->test_role_plugin_without_core_guard();
        $this->test_role_surface_mapping_contract();
        $this->test_plugin_load_order_both_ways();
        $this->test_zip_entry_permissions_forced();
    }

    private function test_zip_entry_permissions_forced(): void {
        // Regresi staging 0.17.87: file VM 0660 tersimpan apa adanya
        // di ZIP, hasil extract cPanel ikut 0660, aset publik kena
        // 403 dan dashboard tampil tanpa CSS (logo raksasa). Build
        // script wajib memaksa atribut Unix file 0100644 / folder
        // 040755 untuk setiap entri, apa pun izin lokal.
        $root = dirname( __DIR__, 2 );
        $build = (string) file_get_contents( $root . '/tools/build-plugin-packages.php' );
        assert( str_contains( $build, 'setExternalAttributesName' ), 'Build ZIP wajib mengatur external attributes entri.' );
        assert( str_contains( $build, 'ZipArchive::OPSYS_UNIX' ), 'Atribut entri ZIP wajib Unix.' );
        assert( str_contains( $build, '0100644' ), 'Izin file entri ZIP wajib 0100644.' );
        assert( str_contains( $build, '040755' ), 'Izin folder entri ZIP wajib 040755.' );
        assert( str_contains( $build, 'set_zip_permissions( $zip, $zip_path, false )' ), 'Setiap file ZIP wajib dipaksa izinnya.' );
        assert( str_contains( $build, "set_zip_permissions( \$zip, \$zip_path . '/', true )" ), 'Setiap folder ZIP wajib dipaksa izinnya.' );
        echo "  [PASS] test_zip_entry_permissions_forced\n";
    }

    private function test_registry_deduplicates_components(): void {
        SurfaceRegistry::reset_for_tests();
        $calls = 0;
        $registrar = static function() use ( &$calls ): void { $calls++; };
        assert( SurfaceRegistry::register_once( 'sales_frontend', $registrar ) === true );
        assert( SurfaceRegistry::register_once( 'sales_frontend', $registrar ) === false );
        assert( $calls === 1, 'Komponen bersama tidak boleh didaftarkan dua kali.' );
        assert( SurfaceRegistry::registered_components() === [ 'sales_frontend' ] );
        SurfaceRegistry::reset_for_tests();
        echo "  [PASS] test_registry_deduplicates_components\n";
    }

    private function test_role_plugin_files_and_component_union(): void {
        $root = dirname( __DIR__, 2 );
        $roles = [ 'owner', 'admin', 'marketing', 'kasir', 'karyawan' ];
        $union = [];
        foreach ( $roles as $role ) {
            $file = $root . '/plugins/sagara-baja-' . $role . '/sagara-baja-' . $role . '.php';
            assert( is_file( $file ), "Plugin role {$role} belum ada." );
            $source = (string) file_get_contents( $file );
            assert( str_contains( $source, 'Version:           0.17.95' ), "Versi plugin {$role} harus 0.17.95." );
            assert( str_contains( $source, 'Requires Plugins:  sagara-baja-core' ), "Plugin {$role} wajib menyatakan dependensi Core." );
            preg_match_all( "/'([a-z_]+_frontend|[a-z_]+_admin|admin_[a-z_]+_menu|user_roles_admin)'/", $source, $matches );
            $union = array_merge( $union, $matches[1] );
        }
        $union = array_values( array_unique( $union ) );
        sort( $union );
        $all = SurfaceCatalog::all_components();
        sort( $all );
        assert( $union === $all, 'Gabungan komponen lima plugin role harus sama persis katalog permukaan lama.' );
        foreach ( [ 'gudang', 'keuangan', 'driver', 'kenek' ] as $removed ) {
            assert( ! is_dir( $root . '/plugins/sagara-baja-' . $removed ), "Plugin {$removed} tidak boleh dibuat." );
        }
        echo "  [PASS] test_role_plugin_files_and_component_union\n";
    }

    private function test_core_bootstrap_contract(): void {
        $root = dirname( __DIR__, 2 );
        $bootstrap = (string) file_get_contents( $root . '/sagara-baja-suite.php' );
        assert( str_contains( $bootstrap, 'Plugin Name:       Sagara Baja Core' ) );
        assert( str_contains( $bootstrap, "define( 'SB_CORE_API_VERSION', 1 );" ) );
        assert( str_contains( $bootstrap, "'register_declared_surfaces' ], 20" ), 'Core wajib memfinalisasi permukaan pada plugins_loaded prioritas 20.' );
        $plugin = (string) file_get_contents( $root . '/core/Plugin.php' );
        assert( ! str_contains( $plugin, 'SalesAdmin::register()' ), 'Core tidak boleh mendaftarkan permukaan Kasir/Admin sendiri.' );
        assert( ! str_contains( $plugin, 'DashboardFrontend::register()' ), 'Core tidak boleh mendaftarkan dashboard role sendiri.' );
        assert( str_contains( $plugin, "do_action( 'sb_core_activated' );" ) );
        echo "  [PASS] test_core_bootstrap_contract\n";
    }

    private function test_legacy_role_migration_is_safe(): void {
        global $wpdb;
        $wpdb->reset();
        $GLOBALS['_mock_users'] = [
            21 => [ 'roles' => [ Roles::ROLE_DRIVER ] ],
            22 => [ 'roles' => [ Roles::ROLE_KENEK, 'subscriber' ] ],
            23 => [ 'roles' => [ Roles::ROLE_WAREHOUSE ] ],
            24 => [ 'roles' => [ Roles::ROLE_FINANCE ] ],
        ];
        $wpdb->insert( $wpdb->prefix . 'sb_positions', [ 'id' => 1, 'name' => 'Driver', 'role_key' => Roles::ROLE_DRIVER ] );
        $wpdb->insert( $wpdb->prefix . 'sb_positions', [ 'id' => 2, 'name' => 'Gudang', 'role_key' => Roles::ROLE_WAREHOUSE ] );

        $result = Roles::migrate_legacy_employee_roles();

        assert( $result['migrated_users'] === 2 );
        assert( ( new \WP_User( 21 ) )->roles === [ Roles::ROLE_EMPLOYEE ] );
        assert( ( new \WP_User( 22 ) )->roles === [ 'subscriber', Roles::ROLE_EMPLOYEE ] );
        assert( ( new \WP_User( 23 ) )->roles === [ Roles::ROLE_WAREHOUSE ], 'Gudang tidak boleh otomatis naik Admin.' );
        assert( ( new \WP_User( 24 ) )->roles === [ Roles::ROLE_FINANCE ], 'Keuangan tidak boleh otomatis naik Admin.' );
        assert( $result['legacy_roles_pending_review'] === [ Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE ] );
        assert( ! in_array( Roles::ROLE_WAREHOUSE, Roles::assignable_role_keys(), true ) );
        assert( ! in_array( Roles::ROLE_DRIVER, Roles::assignable_role_keys(), true ) );
        $GLOBALS['_mock_users'] = [];
        echo "  [PASS] test_legacy_role_migration_is_safe\n";
    }

    private function test_role_plugin_without_core_guard(): void {
        assert( RolePlugin::CORE_API_VERSION === 1 );
        $root = dirname( __DIR__, 2 );
        foreach ( [ 'owner', 'admin', 'marketing', 'kasir', 'karyawan' ] as $role ) {
            $source = (string) file_get_contents( $root . '/plugins/sagara-baja-' . $role . '/sagara-baja-' . $role . '.php' );
            assert( str_contains( $source, 'membutuhkan Sagara Baja Core aktif terlebih dahulu' ) );
            assert( str_contains( $source, 'deactivate_plugins' ) );
            // Regresi staging 0.17.61: keberadaan Core tidak boleh
            // dinilai saat file role di-include, karena plugin role
            // dapat dimuat sebelum Core. Boot wajib ditunda ke
            // plugins_loaded dan hook aktivasi didaftarkan di muka.
            assert( str_contains( $source, "add_action( 'plugins_loaded'" ), "Boot plugin {$role} wajib ditunda ke plugins_loaded." );
            assert( str_contains( $source, 'register_activation_hook( __FILE__' ), "Hook aktivasi plugin {$role} wajib didaftarkan saat file dimuat." );
            assert( ! str_contains( $source, "} else {\n    register_activation_hook" ), "Plugin {$role} tidak boleh bercabang pada keberadaan Core saat include." );
        }
        echo "  [PASS] test_role_plugin_without_core_guard\n";
    }
    private function test_role_surface_mapping_contract(): void {
        $root = dirname( __DIR__, 2 );
        $read = static fn( string $role ): string => (string) file_get_contents( $root . '/plugins/sagara-baja-' . $role . '/sagara-baja-' . $role . '.php' );
        assert( str_contains( $read( 'marketing' ), "'hr_frontend'" ) );
        assert( str_contains( $read( 'marketing' ), "'admin_dashboard_menu'" ) );
        assert( str_contains( $read( 'kasir' ), "'hr_frontend'" ) );
        assert( str_contains( $read( 'kasir' ), "'purchasing_frontend'" ), 'Kasir approve PO sementara (0.17.62 monolit) wajib memicu permukaan Pembelian.' );
        assert( str_contains( $read( 'kasir' ), "'purchasing_admin'" ) );
        foreach ( [ 'owner', 'admin' ] as $role ) {
            assert( str_contains( $read( $role ), "'self_test_admin'" ), "Plugin {$role} wajib memicu Uji Otomatis wp-admin." );
            assert( str_contains( $read( $role ), "'self_test_frontend'" ), "Plugin {$role} wajib memicu Uji Otomatis frontend." );
            assert( str_contains( $read( $role ), "'flow_map_frontend'" ), "Plugin {$role} wajib memicu Peta Alur." );
        }
        foreach ( [ 'marketing', 'kasir', 'karyawan' ] as $role ) {
            assert( ! str_contains( $read( $role ), "'self_test_frontend'" ), "Uji Otomatis hanya Owner/Admin, bukan {$role}." );
            assert( ! str_contains( $read( $role ), "'flow_map_frontend'" ), "Peta Alur hanya Owner/Admin, bukan {$role}." );
        }
        assert( ! str_contains( $read( 'karyawan' ), "'payroll_frontend'" ) );
        assert( ! str_contains( $read( 'admin' ), "'positions_admin'" ) );
        assert( ! str_contains( $read( 'admin' ), "'payroll_frontend'" ) );
        SurfaceRegistry::reset_for_tests();
        SurfaceRegistry::declare_components( [ 'dashboard_frontend', 'hr_frontend' ] );
        SurfaceRegistry::mark_finalized();
        $routes = \SagaraBaja\Core\Frontend\SyncEngine::fragment_routes();
        assert( array_keys( $routes ) === [ 'dashboard', 'hr' ], 'Fragmen modul plugin nonaktif tidak boleh bocor.' );
        SurfaceRegistry::reset_for_tests();
        echo "  [PASS] test_role_surface_mapping_contract\n";
    }

    private function test_plugin_load_order_both_ways(): void {
        $fixture = dirname( __DIR__ ) . '/fixtures/plugin-load-order.php';
        foreach ( [ 'role-first', 'core-first' ] as $order ) {
            $output = [];
            $exit = 0;
            exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $fixture ) . ' ' . escapeshellarg( $order ) . ' 2>&1', $output, $exit );
            assert( $exit === 0, "Urutan load {$order} gagal: " . implode( "\n", $output ) );
            assert( str_contains( implode( "\n", $output ), "OK {$order}" ) );
        }
        echo "  [PASS] test_plugin_load_order_both_ways\n";
    }
}
