<?php
/**
 * Plugin Name:       Sagara Baja Kasir
 * Description:       Meja kasir, penjualan, pembayaran, persetujuan sementara, dan absensi sendiri untuk Kasir Sagara Baja. Kasir tidak lagi berjualan di POS (0.17.91).
 * Version:           0.17.97
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Requires Plugins:  sagara-baja-core
 * Author:            Sagara Baja Team
 * Text Domain:       sagara-baja-suite
 * License:           Proprietary
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$sagara_baja_kasir_components = [
        'dashboard_frontend',
        // 0.17.91: kasir memakai meja kasir (/kasir/), bukan POS.
        'cashier_workspace_frontend',
        // Audit B: tile Shift + handler shift POS milik Kasir;
        // kasir murni tetap ditolak berjualan di POS (gerbang
        // is_cashier_only_scope), komponennya saja yang dideklarasi.
        'pos_frontend',
        'sales_frontend',
        'stock_frontend',
        'hr_frontend',
        'scan_frontend',
        'purchasing_frontend',
        'sales_admin',
        'purchasing_admin',
        'attendance_admin',
];

// Urutan file plugin aktif tidak dijamin WordPress. Plugin role ini
// bisa dimuat sebelum Core, jadi keberadaan Core TIDAK boleh dinilai
// saat file ini di-include. Hook aktivasi/deaktivasi dan listener
// aktivasi Core didaftarkan sekarang; pemeriksaan Core dilakukan
// saat hook itu benar-benar berjalan, sesudah semua plugin aktif
// selesai dimuat.
register_activation_hook( __FILE__, static function() use ( $sagara_baja_kasir_components ): void {
    if ( defined( 'SB_CORE_API_VERSION' ) && class_exists( '\SagaraBaja\Core\RolePlugin' ) ) {
        \SagaraBaja\Core\RolePlugin::activate(
            'sagara-baja-kasir',
            'Sagara Baja Kasir',
            $sagara_baja_kasir_components,
            __FILE__
        );
        return;
    }
    if ( function_exists( 'deactivate_plugins' ) && function_exists( 'plugin_basename' ) ) {
        deactivate_plugins( plugin_basename( __FILE__ ) );
    }
    wp_die( esc_html__( 'Sagara Baja Kasir membutuhkan Sagara Baja Core aktif terlebih dahulu.', 'sagara-baja-suite' ) );
} );
register_deactivation_hook( __FILE__, static function(): void {
    if ( class_exists( '\SagaraBaja\Core\RolePlugin' ) ) {
        \SagaraBaja\Core\RolePlugin::deactivate( 'sagara-baja-kasir' );
    } elseif ( function_exists( 'flush_rewrite_rules' ) ) {
        flush_rewrite_rules();
    }
} );
add_action( 'sb_core_activated', static function() use ( $sagara_baja_kasir_components ): void {
    if ( class_exists( '\SagaraBaja\Core\SurfaceCatalog' ) ) {
        \SagaraBaja\Core\SurfaceCatalog::ensure_pages( $sagara_baja_kasir_components );
    }
} );

// Boot ditunda sampai plugins_loaded: pada titik ini Core yang aktif
// pasti sudah ter-include, apa pun urutan load file pluginnya.
add_action( 'plugins_loaded', static function() use ( $sagara_baja_kasir_components ): void {
    if ( defined( 'SB_CORE_API_VERSION' ) && class_exists( '\SagaraBaja\Core\RolePlugin' ) ) {
        \SagaraBaja\Core\RolePlugin::boot(
            'sagara-baja-kasir',
            'Sagara Baja Kasir',
            $sagara_baja_kasir_components,
            __FILE__
        );
        return;
    }
    add_action( 'admin_notices', static function(): void {
        echo '<div class="notice notice-error"><p>'
            . esc_html__( 'Sagara Baja Kasir membutuhkan Sagara Baja Core aktif terlebih dahulu.', 'sagara-baja-suite' )
            . '</p></div>';
    } );
}, 5 );
