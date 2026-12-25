<?php
namespace SagaraBaja\Tests\Frontend;
class Simple01813Test {
    public function run(): void {
        $root = dirname(__DIR__, 2);
        $read = static fn($f) => (string) file_get_contents($root . '/' . $f);
        assert(str_contains($read('modules/accounting/Admin/AccountingAdmin.php'), 'sb_open_period_admin'));
        assert(str_contains($read('modules/accounting/Admin/AccountingAdmin.php'), 'Buka Periode Baru'));
        assert(str_contains($read('modules/payroll/Services/PayrollService.php'), 'function bpjsEnabled(): bool { return false; }'));
        assert(!str_contains($read('modules/payroll/Frontend/PayrollFrontend.php'), 'name="bpjs_amount"'));
        assert(!str_contains($read('modules/payroll/Frontend/PayrollFrontend.php'), 'name="source_account"'));
        assert(str_contains($read('modules/sales/Frontend/PosFrontend.php'), 'position:fixed'));
        assert(str_contains($read('modules/attendance/Frontend/ScanFrontend.php'), 'sb_pwa_manifest'));
        assert(str_contains($read('modules/attendance/Frontend/ScanFrontend.php'), 'Unduh Aplikasi Absen'));
        echo "  [PASS] Simple01813Test\n";
    }
}
