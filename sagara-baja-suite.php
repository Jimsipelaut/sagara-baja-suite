<?php
/**
 * Plugin Name:       Sagara Baja Core
 * Plugin URI:        https://github.com/Jimsipelaut/sagara-baja-suite
 * Description:       Core Sagara Baja: database, role, service, repository, dan aturan bisnis bersama untuk plugin Owner/Admin/Marketing/Kasir/Karyawan.
 * Version:           0.17.81
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Author:            Sagara Baja Team
 * Text Domain:       sagara-baja-suite
 * Domain Path:       /languages
 * License:           Proprietary
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Minimal PHP 8.1
if ( version_compare( PHP_VERSION, '8.1.0', '<' ) ) {
    add_action( 'admin_notices', function() {
        echo '<div class="notice notice-error"><p>' . esc_html__( 'Sagara Baja Suite membutuhkan PHP minimal versi 8.1.', 'sagara-baja-suite' ) . '</p></div>';
    } );
    return;
}

// Definisi Konstanta Plugin
define( 'SB_VERSION', '0.17.81' );
define( 'SB_CORE_VERSION', '0.17.81' );
define( 'SB_CORE_API_VERSION', 1 );
define( 'SB_PLUGIN_FILE', __FILE__ );
define( 'SB_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SB_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SB_TABLE_PREFIX', 'sb_' );

// Registrasi Autoloader
require_once SB_PLUGIN_DIR . 'core/Autoloader.php';
\SagaraBaja\Core\Autoloader::register();

// Hook Aktivasi & Deaktivasi
register_activation_hook( __FILE__, [ \SagaraBaja\Core\Plugin::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ \SagaraBaja\Core\Plugin::class, 'deactivate' ] );

// Inisialisasi Plugin. Urutan plugins_loaded pemecahan plugin:
// prioritas 5 Core init + file plugin role menjadwalkan boot(),
// prioritas 10 plugin role mendeklarasikan komponen permukaannya,
// prioritas 20 Core mendaftarkan semua permukaan terdeklarasi sekali
// (menu, shortcode, handler). Tanpa langkah prioritas 20 ini
// permukaan tidak pernah terdaftar dan shortcode tampil mentah.
add_action( 'plugins_loaded', function() {
    \SagaraBaja\Core\Plugin::instance()->init();
}, 5 );
add_action( 'plugins_loaded', [ \SagaraBaja\Core\Plugin::class, 'register_declared_surfaces' ], 20 );
