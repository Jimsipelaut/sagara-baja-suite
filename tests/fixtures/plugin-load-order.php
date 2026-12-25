<?php
/**
 * Simulasi urutan load plugin WordPress untuk regresi pemecahan plugin.
 *
 * Pemakaian:
 *   php tests/fixtures/plugin-load-order.php role-first
 *   php tests/fixtures/plugin-load-order.php core-first
 *
 * Fixture ini meng-include file plugin role dan Core sungguhan dalam
 * urutan yang diminta, lalu menembakkan plugins_loaded mengikuti
 * prioritas hook (callback yang ditambahkan saat dispatch berjalan
 * pada prioritas berikutnya, seperti WP_Hook). Kegagalan staging
 * 0.17.61 terjadi karena plugin role menilai keberadaan Core saat
 * file-nya di-include dan finalisasi permukaan tidak pernah di-hook;
 * fixture ini gagal pada kedua keadaan itu.
 */

$order = $argv[1] ?? '';
if ( ! in_array( $order, [ 'role-first', 'core-first' ], true ) ) {
    fwrite( STDERR, "Urutan tidak dikenal: {$order}\n" );
    exit( 2 );
}

define( 'ABSPATH', '/tmp/sb-load-order/' );
define( 'HOUR_IN_SECONDS', 3600 );

class wpdb {
    public string $prefix = 'wp_';
}
$GLOBALS['wpdb'] = new wpdb();
$GLOBALS['sb_hooks'] = [];
$GLOBALS['sb_shortcodes'] = [];
$GLOBALS['sb_activation_hooks'] = [];
$GLOBALS['sb_deactivation_hooks'] = [];

function sb_record_hook( string $tag, $callback, int $priority ): void {
    $GLOBALS['sb_hooks'][ $tag ][ $priority ][] = $callback;
}
function add_action( $tag, $callback = null, $priority = 10, $args = 1 ) {
    sb_record_hook( (string) $tag, $callback, (int) $priority );
    return true;
}
function add_filter( $tag, $callback = null, $priority = 10, $args = 1 ) {
    sb_record_hook( (string) $tag, $callback, (int) $priority );
    return true;
}
function do_action( $tag, ...$args ) {
    $tag = (string) $tag;
    $done_priority = null;
    while ( true ) {
        $priorities = array_keys( $GLOBALS['sb_hooks'][ $tag ] ?? [] );
        sort( $priorities, SORT_NUMERIC );
        $next = null;
        foreach ( $priorities as $priority ) {
            if ( $done_priority === null || $priority > $done_priority ) {
                $next = $priority;
                break;
            }
        }
        if ( $next === null ) {
            return;
        }
        $callbacks = $GLOBALS['sb_hooks'][ $tag ][ $next ] ?? [];
        foreach ( $callbacks as $callback ) {
            if ( is_callable( $callback ) ) {
                $callback( ...$args );
            }
        }
        $done_priority = $next;
    }
}
function add_shortcode( $tag, $callback = null ) {
    $GLOBALS['sb_shortcodes'][] = (string) $tag;
    return true;
}
function register_activation_hook( $file, $callback ) {
    $GLOBALS['sb_activation_hooks'][] = basename( (string) $file );
}
function register_deactivation_hook( $file, $callback ) {
    $GLOBALS['sb_deactivation_hooks'][] = basename( (string) $file );
}
function plugin_dir_path( $file ) {
    return dirname( (string) $file ) . '/';
}
function plugin_dir_url( $file ) {
    return 'http://example.test/wp-content/plugins/' . basename( dirname( (string) $file ) ) . '/';
}
function plugin_basename( $file ) {
    return basename( dirname( (string) $file ) ) . '/' . basename( (string) $file );
}
function load_plugin_textdomain( ...$args ) {
    return true;
}
function esc_html__( $text, $domain = 'default' ) {
    return $text;
}
function __( $text, $domain = 'default' ) {
    return $text;
}
function is_admin() {
    return true;
}
function wp_next_scheduled( $hook ) {
    return 1234567890;
}

$root = dirname( __DIR__, 2 );
$role_files = [];
foreach ( [ 'owner', 'admin', 'marketing', 'kasir', 'karyawan' ] as $role ) {
    $role_files[] = $root . '/plugins/sagara-baja-' . $role . '/sagara-baja-' . $role . '.php';
}
$core_file = $root . '/sagara-baja-suite.php';

if ( $order === 'role-first' ) {
    foreach ( $role_files as $file ) {
        require $file;
    }
    require $core_file;
} else {
    require $core_file;
    foreach ( $role_files as $file ) {
        require $file;
    }
}

do_action( 'plugins_loaded' );

$failures = [];

// Hook aktivasi/deaktivasi tiap plugin role wajib terdaftar saat
// file-nya di-include, apa pun urutan load-nya; hook yang baru
// didaftarkan pada plugins_loaded tidak akan pernah berjalan pada
// request aktivasi plugin role itu sendiri.
foreach ( [ 'owner', 'admin', 'marketing', 'kasir', 'karyawan' ] as $role ) {
    $file = 'sagara-baja-' . $role . '.php';
    if ( ! in_array( $file, $GLOBALS['sb_activation_hooks'], true ) ) {
        $failures[] = "Hook aktivasi {$file} tidak terdaftar.";
    }
    if ( ! in_array( $file, $GLOBALS['sb_deactivation_hooks'], true ) ) {
        $failures[] = "Hook deaktivasi {$file} tidak terdaftar.";
    }
}

// Tidak boleh ada notice "membutuhkan Core" bila Core aktif, walau
// plugin role dimuat lebih dulu.
$notice_callbacks = 0;
foreach ( $GLOBALS['sb_hooks']['admin_notices'] ?? [] as $callbacks ) {
    $notice_callbacks += count( $callbacks );
}
// Tiga callback sah: schema_guard_notice + version_mismatch_notice
// + roles_caps_notice (S5) Core.
if ( $notice_callbacks !== 3 ) {
    $failures[] = "Callback admin_notices berjumlah {$notice_callbacks}, diharapkan 3 (penjaga skema + beda versi Core + sinkronisasi capability peran).";
}

// Semua komponen permukaan terdaftar tepat sekali.
$registered = \SagaraBaja\Core\SurfaceRegistry::registered_components();
sort( $registered );
$expected = \SagaraBaja\Core\SurfaceCatalog::all_components();
sort( $expected );
if ( $registered !== $expected ) {
    $failures[] = 'Komponen terdaftar tidak sama katalog: ' . implode( ',', $registered );
}
if ( ! \SagaraBaja\Core\SurfaceRegistry::is_finalized() ) {
    $failures[] = 'Registry permukaan tidak difinalisasi.';
}

// Shortcode frontend terdaftar tepat sekali, tidak tampil mentah.
$shortcodes = $GLOBALS['sb_shortcodes'];
sort( $shortcodes );
$expected_shortcodes = [
    'sb_dashboard', 'sb_hr', 'sb_payroll', 'sb_pos', 'sb_kasir', 'sb_purchasing',
    'sb_reports', 'sb_sales', 'sb_scan_attendance', 'sb_settings', 'sb_stock',
    'sb_self_test', 'sb_flow_map',
];
sort( $expected_shortcodes );
if ( $shortcodes !== $expected_shortcodes ) {
    $failures[] = 'Shortcode terdaftar tidak sesuai: ' . implode( ',', $shortcodes );
}

// Menu admin: callback admin_menu terdaftar (parent Core + submenu role).
$admin_menu_callbacks = 0;
foreach ( $GLOBALS['sb_hooks']['admin_menu'] ?? [] as $callbacks ) {
    $admin_menu_callbacks += count( $callbacks );
}
if ( $admin_menu_callbacks < 10 ) {
    $failures[] = "Callback admin_menu hanya {$admin_menu_callbacks}; submenu role tidak terdaftar.";
}

if ( $failures !== [] ) {
    fwrite( STDERR, "GAGAL ({$order}):\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo "OK {$order}: " . count( $registered ) . ' komponen, '
    . count( $shortcodes ) . " shortcode, {$admin_menu_callbacks} callback admin_menu\n";
