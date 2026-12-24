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
        $this->test_owner_label_is_owner();
        $this->test_marketing_caps();
        $this->test_marketing_no_admin_caps();
        $this->test_marketing_label_and_slug();
        $this->test_role_labels_admin_cashier_driver_kenek();
        $this->test_driver_and_kenek_match_employee_caps();
        $this->test_assignable_roles_can_record_attendance();
        $this->test_owner_has_user_management_caps();
        $this->test_non_owner_cannot_manage_users();
        $this->test_assignable_role_keys();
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
            Roles::ROLE_DRIVER,
            Roles::ROLE_KENEK,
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
        // 0.17.89: kasir tidak lagi berjualan di POS — tanpa
        // ACCESS_POS / CREATE_SALES / MANAGE_SHIFTS; ia terima uang
        // di meja kasir (/kasir/).
        assert( empty( $cashier_caps[ Capabilities::ACCESS_POS ] ), "Pelanggaran: Kasir tidak boleh memiliki ACCESS_POS." );
        assert( empty( $cashier_caps[ Capabilities::CREATE_SALES ] ), "Pelanggaran: Kasir tidak boleh membuat penjualan." );
        assert( empty( $cashier_caps[ Capabilities::MANAGE_SHIFTS ] ), "Pelanggaran: Kasir tidak boleh mengelola shift." );
        assert( ! empty( $cashier_caps[ Capabilities::PROCESS_SALE ] ), "Gagal: Kasir wajib memiliki PROCESS_SALE." );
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

        assert( ! empty( $roles[ Roles::ROLE_OWNER ]['caps'][ Capabilities::MANAGE_SETTINGS ] ), 'Gagal: Owner (sb_owner) wajib memegang sb_manage_settings.' );
        foreach ( [ Roles::ROLE_ADMIN, Roles::ROLE_CASHIER, Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE, Roles::ROLE_EMPLOYEE, Roles::ROLE_MARKETING, Roles::ROLE_DRIVER, Roles::ROLE_KENEK ] as $role ) {
            assert( empty( $roles[ $role ]['caps'][ Capabilities::MANAGE_SETTINGS ] ), "Pelanggaran: peran {$role} tidak boleh memegang sb_manage_settings." );
        }
        echo "  [PASS] test_only_owner_can_manage_settings\n";
    }

    private function test_only_owner_can_manage_products(): void {
        $roles = Roles::get_role_definitions();

        assert( ! empty( $roles[ Roles::ROLE_OWNER ]['caps'][ Capabilities::MANAGE_PRODUCTS ] ), 'Gagal: Owner (sb_owner) wajib memegang sb_manage_products.' );
        foreach ( [ Roles::ROLE_ADMIN, Roles::ROLE_CASHIER, Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE, Roles::ROLE_EMPLOYEE, Roles::ROLE_MARKETING, Roles::ROLE_DRIVER, Roles::ROLE_KENEK ] as $role ) {
            assert( empty( $roles[ $role ]['caps'][ Capabilities::MANAGE_PRODUCTS ] ), "Pelanggaran: peran {$role} tidak boleh memegang sb_manage_products." );
        }
        echo "  [PASS] test_only_owner_can_manage_products\n";
    }

    private function test_owner_label_is_owner(): void {
        $roles = Roles::get_role_definitions();

        assert( Roles::ROLE_OWNER === 'sb_owner', 'Gagal: slug peran tertinggi harus tetap sb_owner.' );
        assert( $roles[ Roles::ROLE_OWNER ]['label'] === 'Owner', "Gagal: label peran tertinggi harus 'Owner'." );
        echo "  [PASS] test_owner_label_is_owner\n";
    }

    /**
     * 0.17.3 — Marketing: Dashboard + Penjualan (lihat) + Pembelian
     * (lihat + kelola PO) + absensi/data diri — dan hanya itu.
     * 0.17.20 — ditambah VIEW_INVENTORY (lihat stok saja) agar PO
     * tidak dibuat "buta" tanpa tahu sisa stok.
     */
    private function test_marketing_caps(): void {
        $roles = Roles::get_role_definitions();
        $caps  = $roles[ Roles::ROLE_MARKETING ]['caps'];

        foreach ( [
            Capabilities::ACCESS_DASHBOARD,
            Capabilities::VIEW_SALES,
            Capabilities::VIEW_INVENTORY,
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
     * maupun cap modul lain (POS/kasir, kelola inventory, akuntansi,
     * payroll, kelola karyawan, void, edit harga POS).
     * 0.17.20 — VIEW_INVENTORY (lihat stok) kini BOLEH; yang tetap
     * dilarang adalah MANAGE_INVENTORY dan kawan-kawannya.
     */
    private function test_marketing_no_admin_caps(): void {
        $roles = Roles::get_role_definitions();
        $caps  = $roles[ Roles::ROLE_MARKETING ]['caps'];

        foreach ( [
            Capabilities::MANAGE_SETTINGS,
            Capabilities::EDIT_POS_PRICE,
            Capabilities::ACCESS_POS,
            Capabilities::PROCESS_SALE,
            Capabilities::VOID_TRANSACTION,
            Capabilities::VIEW_PROFIT,
            Capabilities::APPROVE_PO,
            Capabilities::APPROVE_KASBON,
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

    /**
     * 0.17.7 — label peran tanpa 'SB': Admin, Kasir, Driver, Kenek;
     * slug tetap sb_*.
     * 0.17.20 — Gudang dan Keuangan ikut diselaraskan (sebelumnya
     * 'SB Petugas Gudang' / 'SB Keuangan & Akunting') karena kini
     * muncul di pemilih peran.
     */
    private function test_role_labels_admin_cashier_driver_kenek(): void {
        $roles = Roles::get_role_definitions();

        assert( Roles::ROLE_ADMIN === 'sb_admin', 'Gagal: slug peran Admin harus tetap sb_admin.' );
        assert( $roles[ Roles::ROLE_ADMIN ]['label'] === 'Admin', "Gagal: label peran Admin harus 'Admin'." );
        assert( Roles::ROLE_CASHIER === 'sb_cashier', 'Gagal: slug peran Kasir harus tetap sb_cashier.' );
        assert( $roles[ Roles::ROLE_CASHIER ]['label'] === 'Kasir', "Gagal: label peran Kasir harus 'Kasir'." );
        assert( Roles::ROLE_DRIVER === 'sb_driver', 'Gagal: slug peran Driver harus sb_driver.' );
        assert( $roles[ Roles::ROLE_DRIVER ]['label'] === 'Driver', "Gagal: label peran Driver harus 'Driver'." );
        assert( Roles::ROLE_KENEK === 'sb_kenek', 'Gagal: slug peran Kenek harus sb_kenek.' );
        assert( $roles[ Roles::ROLE_KENEK ]['label'] === 'Kenek', "Gagal: label peran Kenek harus 'Kenek'." );
        assert( Roles::ROLE_WAREHOUSE === 'sb_warehouse', 'Gagal: slug peran Gudang harus tetap sb_warehouse.' );
        assert( $roles[ Roles::ROLE_WAREHOUSE ]['label'] === 'Gudang', "Gagal: label peran Gudang harus 'Gudang'." );
        assert( Roles::ROLE_FINANCE === 'sb_finance', 'Gagal: slug peran Keuangan harus tetap sb_finance.' );
        assert( $roles[ Roles::ROLE_FINANCE ]['label'] === 'Keuangan', "Gagal: label peran Keuangan harus 'Keuangan'." );
        echo "  [PASS] test_role_labels_admin_cashier_driver_kenek\n";
    }

    /**
     * 0.17.7 — Driver & Kenek memegang tepat capability yang sama
     * dengan Karyawan (read + absensi + data diri), tidak lebih.
     */
    private function test_driver_and_kenek_match_employee_caps(): void {
        $roles = Roles::get_role_definitions();

        $employee_caps = array_keys( array_filter( $roles[ Roles::ROLE_EMPLOYEE ]['caps'] ) );
        sort( $employee_caps );
        assert( $employee_caps === [ 'read', Capabilities::RECORD_ATTENDANCE, Capabilities::VIEW_OWN_DATA ], 'Gagal: Karyawan wajib memegang tepat read + sb_record_attendance + sb_view_own_data.' );

        foreach ( [ Roles::ROLE_DRIVER, Roles::ROLE_KENEK ] as $role ) {
            $caps = array_keys( array_filter( $roles[ $role ]['caps'] ) );
            sort( $caps );
            assert( $caps === $employee_caps, "Gagal: peran {$role} wajib memegang tepat capability yang sama dengan Karyawan." );
        }
        echo "  [PASS] test_driver_and_kenek_match_employee_caps\n";
    }

    /**
     * 0.17.7 — semua peran yang bisa diberikan wajib bisa scan
     * absensi (sb_record_attendance).
     */
    private function test_assignable_roles_can_record_attendance(): void {
        $roles = Roles::get_role_definitions();

        foreach ( Roles::assignable_role_keys() as $role ) {
            assert( ! empty( $roles[ $role ]['caps'][ Capabilities::RECORD_ATTENDANCE ] ), "Gagal: peran {$role} wajib memegang sb_record_attendance." );
        }
        echo "  [PASS] test_assignable_roles_can_record_attendance\n";
    }

    /**
     * 0.17.7 — Owner memegang 6 capability inti WordPress untuk
     * kelola pengguna (memberi peran, dipakai Grup 2/3).
     */
    private function test_owner_has_user_management_caps(): void {
        $roles = Roles::get_role_definitions();
        $owner_caps = $roles[ Roles::ROLE_OWNER ]['caps'];

        foreach ( [ 'create_users', 'edit_users', 'list_users', 'promote_users', 'delete_users', 'remove_users' ] as $cap ) {
            assert( ! empty( $owner_caps[ $cap ] ), "Gagal: Owner wajib memegang capability WordPress {$cap}." );
        }
        echo "  [PASS] test_owner_has_user_management_caps\n";
    }

    /**
     * 0.17.7 — peran non-Owner tidak boleh memberi peran ke pengguna
     * lain (tanpa create_users / promote_users).
     */
    private function test_non_owner_cannot_manage_users(): void {
        $roles = Roles::get_role_definitions();

        foreach ( [ Roles::ROLE_ADMIN, Roles::ROLE_CASHIER, Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE, Roles::ROLE_EMPLOYEE, Roles::ROLE_MARKETING, Roles::ROLE_DRIVER, Roles::ROLE_KENEK ] as $role ) {
            assert( empty( $roles[ $role ]['caps']['create_users'] ), "Pelanggaran: peran {$role} tidak boleh memegang create_users." );
            assert( empty( $roles[ $role ]['caps']['promote_users'] ), "Pelanggaran: peran {$role} tidak boleh memegang promote_users." );
        }
        echo "  [PASS] test_non_owner_cannot_manage_users\n";
    }

    /**
     * 0.17.7 — assignable_role_keys() mengembalikan slug peran yang
     * bisa diberikan, urut Owner, Admin, Kasir, Marketing, Driver,
     * Kenek. 0.17.20 — Gudang dan Keuangan masuk di antara
     * Marketing dan Driver (tepat 8 slug) agar terima barang dan
     * bayar supplier bisa ditempelkan ke akun yang ada.
     */
    private function test_assignable_role_keys(): void {
        assert( Roles::assignable_role_keys() === [ Roles::ROLE_OWNER, Roles::ROLE_ADMIN, Roles::ROLE_CASHIER, Roles::ROLE_MARKETING, Roles::ROLE_EMPLOYEE ], 'Gagal: assignable_role_keys() wajib mengembalikan Owner, Admin, Kasir, Marketing, Karyawan; role legacy disembunyikan.' );
        echo "  [PASS] test_assignable_role_keys\n";
    }
}
