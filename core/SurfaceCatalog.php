<?php
namespace SagaraBaja\Core;

use SagaraBaja\Core\Admin\AdminMenu;
use SagaraBaja\Core\Admin\SelfTestAdmin;
use SagaraBaja\Core\Auth\UserRolesAdmin;
use SagaraBaja\Core\Frontend\FlowMapFrontend;
use SagaraBaja\Core\Frontend\SelfTestFrontend;
use SagaraBaja\Core\Frontend\SettingsFrontend;
use SagaraBaja\Modules\Accounting\Admin\AccountingAdmin;
use SagaraBaja\Modules\Accounting\Frontend\ReportsFrontend;
use SagaraBaja\Modules\Attendance\Admin\AttendanceAdmin;
use SagaraBaja\Modules\Attendance\Frontend\ScanFrontend;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Hr\Admin\HrAdmin;
use SagaraBaja\Modules\Hr\Admin\PositionsAdmin;
use SagaraBaja\Modules\Hr\Frontend\HrFrontend;
use SagaraBaja\Modules\Inventory\Admin\InventoryAdmin;
use SagaraBaja\Modules\Inventory\Frontend\StockFrontend;
use SagaraBaja\Modules\Payroll\Admin\PayrollAdmin;
use SagaraBaja\Modules\Payroll\Admin\PayrollComponentAdmin;
use SagaraBaja\Modules\Payroll\Frontend\PayrollFrontend;
use SagaraBaja\Modules\Purchasing\Admin\PurchasingAdmin;
use SagaraBaja\Modules\Purchasing\Frontend\PurchasingFrontend;
use SagaraBaja\Modules\Sales\Admin\SalesAdmin;
use SagaraBaja\Modules\Sales\Frontend\CashierWorkspaceFrontend;
use SagaraBaja\Modules\Sales\Frontend\PosFrontend;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * Katalog komponen permukaan (basis monolit 0.17.69).
 *
 * Tahap pemecahan ini memindahkan kepemilikan registrasi ke plugin
 * role, sedangkan class permukaan campuran yang dipakai beberapa
 * role masih tinggal di Core agar slug/action/nonce tidak berubah.
 * Service/repository/database tetap Core. Pemindahan fisik file
 * campuran per role adalah tahap berikutnya yang dicatat di
 * PROGRESS.md; komponen di sini adalah batas registrasinya.
 */
class SurfaceCatalog {
    /** @return array<string,callable> */
    public static function registrars(): array {
        return [
            'admin_dashboard_menu' => static fn() => AdminMenu::register_dashboard(),
            'admin_settings_menu' => static fn() => AdminMenu::register_settings(),
            'admin_audit_menu' => static fn() => AdminMenu::register_audit(),
            'self_test_admin' => static fn() => SelfTestAdmin::register(),
            'user_roles_admin' => static fn() => UserRolesAdmin::register(),
            'inventory_admin' => static fn() => InventoryAdmin::register(),
            'sales_admin' => static fn() => SalesAdmin::register(),
            'purchasing_admin' => static fn() => PurchasingAdmin::register(),
            'accounting_admin' => static fn() => AccountingAdmin::register(),
            'hr_admin' => static fn() => HrAdmin::register(),
            'positions_admin' => static fn() => PositionsAdmin::register(),
            'attendance_admin' => static fn() => AttendanceAdmin::register(),
            'payroll_admin' => static fn() => PayrollAdmin::register(),
            'payroll_component_admin' => static fn() => PayrollComponentAdmin::register(),
            'dashboard_frontend' => static fn() => DashboardFrontend::register(),
            'sales_frontend' => static fn() => SalesFrontend::register(),
            'pos_frontend' => static fn() => PosFrontend::register(),
            // 0.17.89: meja kasir terpisah dari POS.
            'cashier_workspace_frontend' => static fn() => CashierWorkspaceFrontend::register(),
            'stock_frontend' => static fn() => StockFrontend::register(),
            'purchasing_frontend' => static fn() => PurchasingFrontend::register(),
            'reports_frontend' => static fn() => ReportsFrontend::register(),
            'hr_frontend' => static fn() => HrFrontend::register(),
            'payroll_frontend' => static fn() => PayrollFrontend::register(),
            'scan_frontend' => static fn() => ScanFrontend::register(),
            'settings_frontend' => static fn() => SettingsFrontend::register(),
            'self_test_frontend' => static fn() => SelfTestFrontend::register(),
            'flow_map_frontend' => static fn() => FlowMapFrontend::register(),
        ];
    }

    /** @return array<string,callable> */
    public static function page_ensurers(): array {
        return [
            'dashboard_frontend' => static fn() => DashboardFrontend::ensure_page(),
            'sales_frontend' => static fn() => SalesFrontend::ensure_page(),
            'pos_frontend' => static fn() => PosFrontend::ensure_pos_page( false ),
            'cashier_workspace_frontend' => static fn() => CashierWorkspaceFrontend::ensure_page(),
            'stock_frontend' => static fn() => StockFrontend::ensure_page(),
            'purchasing_frontend' => static fn() => PurchasingFrontend::ensure_page(),
            'reports_frontend' => static fn() => ReportsFrontend::ensure_page(),
            'hr_frontend' => static fn() => HrFrontend::ensure_page(),
            'payroll_frontend' => static fn() => PayrollFrontend::ensure_page(),
            'scan_frontend' => static fn() => ScanFrontend::ensure_page(),
            'settings_frontend' => static fn() => SettingsFrontend::ensure_page(),
            'self_test_frontend' => static fn() => SelfTestFrontend::ensure_page(),
            'flow_map_frontend' => static fn() => FlowMapFrontend::ensure_page(),
        ];
    }

    /** @param string[] $components */
    public static function register_components( array $components ): void {
        $registrars = self::registrars();
        $wanted = array_fill_keys( $components, true );
        foreach ( self::all_components() as $component ) {
            if ( ! isset( $wanted[ $component ] ) ) {
                continue;
            }
            if ( str_ends_with( $component, '_admin' ) || str_starts_with( $component, 'admin_' ) ) {
                if ( function_exists( 'is_admin' ) && ! is_admin() ) {
                    continue;
                }
            }
            if ( isset( $registrars[ $component ] ) ) {
                SurfaceRegistry::register_once( $component, $registrars[ $component ] );
            }
        }
    }

    /** @param string[] $components */
    public static function ensure_pages( array $components ): void {
        $ensurers = self::page_ensurers();
        $wanted = array_fill_keys( $components, true );
        foreach ( array_keys( $ensurers ) as $component ) {
            if ( ! isset( $wanted[ $component ] ) ) {
                continue;
            }
            if ( isset( $ensurers[ $component ] ) ) {
                SurfaceRegistry::ensure_page_once( $component, $ensurers[ $component ] );
            }
        }
    }

    /** @return string[] Urutan registrasi Plugin::init() monolit 0.17.69. */
    public static function all_components(): array {
        return [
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
            'pos_frontend',
            'cashier_workspace_frontend',
            'dashboard_frontend',
            'sales_frontend',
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
    }

}
