<?php
namespace SagaraBaja\Tests\Core;

use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Auth\Capabilities;

class RolesTest {
    public function run(): void {
        $this->test_all_roles_defined();
        $this->test_cashier_cannot_view_payroll();
        $this->test_warehouse_cannot_create_invoice();
        $this->test_owner_has_all_capabilities();
        $this->test_only_owner_can_manage_settings();
        $this->test_only_owner_can_manage_products();
        $this->test_owner_label_is_super_admin();
        $this->test_marketing_caps();
        $this->test_marketing_no_admin_caps();
        $this->test_marketing_label_and_slug();
    }

    private function test_all_roles_defined(): void {
        $roles = Roles::get_role_definitions();
        $expected = [
            Roles::ROLE_OWNER,
            Roles::ROLE_ADMIN,
            Roles::ROLE_CASHIER,
            Roles::ROLE_WAREHOUSE,
            Roles::ROLE_FINANCE,
            Roles::ROLE_EMPLOYEE,
            Roles::ROLE_MARKETING,
        ];

        foreach ( $expected as $role ) {
            assert( isset( $roles[ $role ] ), "Gagal: peran {$role} belum terdaftar." );
        }
        echo "  [PASS] test_all_roles_defined\n";
    }

    private function test_cashier_cannot_view_payroll(): void {
        $roles = Roles::get_role_definitions();
        $cashier_caps = $roles[ Roles::ROLE_CASHIER ]['caps'];

        assert( empty( $cashier_caps[ Capabilities::VIEW_PAYROLL ] ), "Pelanggaran: Kasir tidak boleh memiliki akses VIEW_PAYROLL." );
        assert( empty( $cashier_caps[ Capabilities::VIEW_ACCOUNTING ] ), "Pelanggaran: Kasir tidak boleh memiliki akses VIEW_ACCOUNTING." );
        assert( ! empty( $cashier_caps[ Capabilities::ACCESS_POS ] ), "Gagal: Kasir wajib memiliki ACCESS_POS." );
        echo "  [PASS] test_cashier_cannot_view_payroll\n";
    }

    private function test_warehouse_cannot_create_invoice(): void {
        $roles = Roles::get_role_definitions();
        $warehouse_caps = $roles[ Roles::ROLE_WAREHOUSE ]['caps'];

        assert( empty( $warehouse_caps[ Capabilities::CREATE_INVOICE_RESMI ] ), "Pelanggaran: Petugas gudang tidak boleh menerbitkan invoice resmi." );
        assert( empty( $warehouse_caps[ Capabilities::CREATE_NOTA_NONRESMI ] ), "Pelanggaran: Petugas gudang tidak boleh menerbitkan nota non-resmi." );
        assert( ! empty( $warehouse_caps[ Capabilities::VIEW_INVENTORY ] ), "Gagal: Petugas gudang wajib memiliki VIEW_INVENTORY." );
        echo "  [PASS] test_warehouse_cannot_create_invoice\n";
    }

    private function test_owner_has_all_capabilities(): void {
        $roles = Roles::get_role_definitions();
        $owner_caps = $roles[ Roles::ROLE_OWNER ]['caps'];
        $all_caps = Roles::get_all_capabilities();

        foreach ( $all_caps as $cap ) {
            assert( ! empty( $owner_caps[ $cap ] ), "Gagal: Owner wajib memiliki capability {$cap}." );
        }
        echo "  [PASS] test_owner_has_all_capabilities\n";
    }

    private function test_only_owner_can_manage_settings(): void {
        $roles = Roles::get_role_definitions();

        assert( ! empty( $roles[ Roles::ROLE_OWNER ]['caps'][ Capabilities::MANAGE_SETTINGS ] ), 'Gagal: Super Admin (sb_owner) wajib memegang sb_manage_settings.' );
        foreach ( [ Roles::ROLE_ADMIN, Roles::ROLE_CASHIER, Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE, Roles::ROLE_EMPLOYEE, Roles::ROLE_MARKETING ] as $role ) {
            assert( empty( $roles[ $role ]['caps'][ Capabilities::MANAGE_SETTINGS ] ), "Pelanggaran: peran {$role} tidak boleh memegang sb_manage_settings." );
        }
        echo "  [PASS] test_only_owner_can_manage_settings\n";
    }

    private function test_only_owner_can_manage_products(): void {
        $roles = Roles::get_role_definitions();

        assert( ! empty( $roles[ Roles::ROLE_OWNER ]['caps'][ Capabilities::MANAGE_PRODUCTS ] ), 'Gagal: Super Admin (sb_owner) wajib memegang sb_manage_products.' );
        foreach ( [ Roles::ROLE_ADMIN, Roles::ROLE_CASHIER, Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE, Roles::ROLE_EMPLOYEE, Roles::ROLE_MARKETING ] as $role ) {
            assert( empty( $roles[ $role ]['caps'][ Capabilities::MANAGE_PRODUCTS ] ), "Pelanggaran: peran {$role} tidak boleh memegang sb_manage_products." );
        }
        echo "  [PASS] test_only_owner_can_manage_products\n";
    }

    private function test_owner_label_is_super_admin(): void {
        $roles = Roles::get_role_definitions();

        assert( Roles::ROLE_OWNER === 'sb_owner', 'Gagal: slug peran tertinggi harus tetap sb_owner.' );
        assert( $roles[ Roles::ROLE_OWNER ]['label'] === 'Super Admin', "Gagal: label peran tertinggi harus 'Super Admin'." );
        echo "  [PASS] test_owner_label_is_super_admin\n";
    }

    /**
     * 0.17.3 — Marketing: Dashboard + Penjualan (lihat) + Pembelian
     * (lihat + kelola PO) + absensi/data diri — dan hanya itu.
     */
    private function test_marketing_caps(): void {
        $roles = Roles::get_role_definitions();
        $caps  = $roles[ Roles::ROLE_MARKETING ]['caps'];

        foreach ( [
            Capabilities::ACCESS_DASHBOARD,
            Capabilities::VIEW_SALES,
            Capabilities::VIEW_PURCHASING,
            Capabilities::MANAGE_PURCHASING,
            Capabilities::RECORD_ATTENDANCE,
            Capabilities::VIEW_OWN_DATA,
        ] as $cap ) {
            assert( ! empty( $caps[ $cap ] ), "Gagal: Marketing wajib memegang {$cap}." );
        }
        echo "  [PASS] test_marketing_caps\n";
    }

    /**
     * 0.17.3 — Marketing TIDAK boleh memegang cap admin/super-admin
     * maupun cap modul lain (POS/kasir, inventory, akuntansi, payroll,
     * kelola karyawan, void, edit harga POS).
     */
    private function test_marketing_no_admin_caps(): void {
        $roles = Roles::get_role_definitions();
        $caps  = $roles[ Roles::ROLE_MARKETING ]['caps'];

        foreach ( [
            Capabilities::MANAGE_SETTINGS,
            Capabilities::EDIT_POS_PRICE,
            Capabilities::ACCESS_POS,
            Capabilities::PROCESS_SALE,
            Capabilities::CREATE_SALES,
            Capabilities::CREATE_INVOICE_RESMI,
            Capabilities::CREATE_NOTA_NONRESMI,
            Capabilities::VOID_TRANSACTION,
            Capabilities::VIEW_INVENTORY,
            Capabilities::MANAGE_INVENTORY,
            Capabilities::MANAGE_PRODUCTS,
            Capabilities::VIEW_ACCOUNTING,
            Capabilities::MANAGE_JOURNAL,
            Capabilities::VIEW_FINANCIAL_REPORTS,
            Capabilities::VIEW_EMPLOYEES,
            Capabilities::MANAGE_EMPLOYEES,
            Capabilities::VIEW_PAYROLL,
            Capabilities::PROCESS_PAYROLL,
            Capabilities::VIEW_AUDIT_LOGS,
        ] as $cap ) {
            assert( empty( $caps[ $cap ] ), "Pelanggaran: Marketing tidak boleh memegang {$cap}." );
        }
        echo "  [PASS] test_marketing_no_admin_caps\n";
    }

    private function test_marketing_label_and_slug(): void {
        $roles = Roles::get_role_definitions();

        assert( Roles::ROLE_MARKETING === 'sb_marketing', 'Gagal: slug peran Marketing harus sb_marketing.' );
        assert( $roles[ Roles::ROLE_MARKETING ]['label'] === 'Marketing', "Gagal: label peran Marketing harus 'Marketing' (muncul di pemilih peran wp-admin)." );
        echo "  [PASS] test_marketing_label_and_slug\n";
    }
}
