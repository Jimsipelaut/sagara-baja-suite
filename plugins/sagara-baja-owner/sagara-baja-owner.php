<?php
/**
 * Plugin Name:       Sagara Baja Owner
 * Description:       Pengaturan, persetujuan, payroll, laporan penuh, audit, dan seluruh permukaan operasional Sagara Baja.
 * Version:           0.17.99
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

$sagara_baja_owner_components = [
        'admin_dashboard_menu',
        'admin_settings_menu',
        'admin_audit_menu',
        'self_test_admin',
        'user_roles_admin',
        'inventory_admin',
        'sales_admin',
        'purchasing_admin',
        'accounting_admin',
        'hr_admin',
        'positions_admin',
        'attendance_admin',
        'payroll_admin',
        'payroll_component_admin',
        'dashboard_frontend',
        'sales_frontend',
        'pos_frontend',
        // Audit B: Owner/Admin memegang sb_process_sale — meja
        // kasir tetap bisa dipakai terima uang walau plugin
        // Kasir nonaktif.
        'cashier_workspace_frontend',
        'stock_frontend',
        'purchasing_frontend',
        'reports_frontend',
        'hr_frontend',
        'payroll_frontend',
        'scan_frontend',
        'settings_frontend',
        'self_test_frontend',
        'flow_map_frontend',
];

// Urutan file plugin aktif tidak dijamin WordPress. Plugin role ini
// bisa dimuat sebelum Core, jadi keberadaan Core TIDAK boleh dinilai
// saat file ini di-include. Hook aktivasi/deaktivasi dan listener
// aktivasi Core didaftarkan sekarang; pemeriksaan Core dilakukan
// saat hook itu benar-benar berjalan, sesudah semua plugin aktif
// selesai dimuat.
register_activation_hook( __FILE__, static function() use ( $sagara_baja_owner_components ): void {
    if ( defined( 'SB_CORE_API_VERSION' ) && class_exists( '\SagaraBaja\Core\RolePlugin' ) ) {
        \SagaraBaja\Core\RolePlugin::activate(
            'sagara-baja-owner',
            'Sagara Baja Owner',
            $sagara_baja_owner_components,
            __FILE__
        );
        return;
    }
    if ( function_exists( 'deactivate_plugins' ) && function_exists( 'plugin_basename' ) ) {
        deactivate_plugins( plugin_basename( __FILE__ ) );
    }
    wp_die( esc_html__( 'Sagara Baja Owner membutuhkan Sagara Baja Core aktif terlebih dahulu.', 'sagara-baja-suite' ) );
} );
register_deactivation_hook( __FILE__, static function(): void {
    if ( class_exists( '\SagaraBaja\Core\RolePlugin' ) ) {
        \SagaraBaja\Core\RolePlugin::deactivate( 'sagara-baja-owner' );
    } elseif ( function_exists( 'flush_rewrite_rules' ) ) {
        flush_rewrite_rules();
    }
} );
add_action( 'sb_core_activated', static function() use ( $sagara_baja_owner_components ): void {
    if ( class_exists( '\SagaraBaja\Core\SurfaceCatalog' ) ) {
        \SagaraBaja\Core\SurfaceCatalog::ensure_pages( $sagara_baja_owner_components );
    }
} );

// Boot ditunda sampai plugins_loaded: pada titik ini Core yang aktif
// pasti sudah ter-include, apa pun urutan load file pluginnya.
add_action( 'plugins_loaded', static function() use ( $sagara_baja_owner_components ): void {
    if ( defined( 'SB_CORE_API_VERSION' ) && class_exists( '\SagaraBaja\Core\RolePlugin' ) ) {
        \SagaraBaja\Core\RolePlugin::boot(
            'sagara-baja-owner',
            'Sagara Baja Owner',
            $sagara_baja_owner_components,
            __FILE__
        );
        return;
    }
    add_action( 'admin_notices', static function(): void {
        echo '<div class="notice notice-error"><p>'
            . esc_html__( 'Sagara Baja Owner membutuhkan Sagara Baja Core aktif terlebih dahulu.', 'sagara-baja-suite' )
            . '</p></div>';
    } );
}, 5 );
