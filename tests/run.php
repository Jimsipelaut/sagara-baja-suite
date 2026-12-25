<?php
/**
 * Test Runner Sagara Baja Suite.
 */
require_once __DIR__ . '/bootstrap.php';

// Pengaman: seluruh suite memakai assert(). Di php.ini production
// zend.assertions = -1 membuat assert() TIDAK dieksekusi sama sekali,
// sehingga "SEMUA PENGUJIAN LULUS" akan tampil walau nilainya salah.
// Jalankan dengan: php -d zend.assertions=1 -d assert.exception=1 tests/run.php
if ( (int) ini_get( 'zend.assertions' ) !== 1 ) {
	fwrite( STDERR, "BERHENTI: assert() tidak aktif di PHP ini (zend.assertions=" . ini_get( 'zend.assertions' ) . ").\n" );
	fwrite( STDERR, "Jalankan: php -d zend.assertions=1 -d assert.exception=1 tests/run.php\n" );
	exit( 2 );
}
require_once __DIR__ . '/Core/NumberingServiceTest.php';
require_once __DIR__ . '/Core/TransactionTest.php';
require_once __DIR__ . '/Core/AuditLoggerTest.php';
require_once __DIR__ . '/Core/RolesTest.php';
require_once __DIR__ . '/Core/PluginSplitTest.php';
require_once __DIR__ . '/Core/RoleExperienceTest.php';
require_once __DIR__ . '/Core/UserRolesAdminTest.php';
require_once __DIR__ . '/Core/MoneyFormatTest.php';
require_once __DIR__ . '/Core/SettingsRepositoryTest.php';
require_once __DIR__ . '/Core/AccessControlTest.php';

// 0.17.14 Perbaikan T10+T2+T1 audit logika (migrasi gagal keras,
// kunci wp-admin Driver/Kenek/jabatan, bayar hutang gaji & titipan)
require_once __DIR__ . '/Core/AuditT10T2T1Test.php';
// 0.17.52 jalan pintas dashboard per peran + UI opname + pembalik wp-admin
require_once __DIR__ . '/Core/Release01752Test.php';

// Sprint 1 Inventory Test Suites
require_once __DIR__ . '/Inventory/UnitConversionTest.php';
require_once __DIR__ . '/Inventory/StockServiceTest.php';
// 0.17.33 SEDANG Tema 5: gudang fiktif/nonaktif ditolak + gerbang shift FOR UPDATE
require_once __DIR__ . '/Inventory/AuditSedangTema5Test.php';
require_once __DIR__ . '/Inventory/ProductRepositoryTest.php';
require_once __DIR__ . '/Inventory/InventoryAdminTest.php';
// 0.17.90 satu harga modal per barang, ubah modal HPP ikut audit+jurnal
require_once __DIR__ . '/Inventory/SingleCostPriceTest.php';
require_once __DIR__ . '/Inventory/ThicknessColorTest.php';
require_once __DIR__ . '/Inventory/CsvImportThicknessTest.php';
require_once __DIR__ . '/Inventory/CsvImportUiTest.php';
require_once __DIR__ . '/Inventory/StockOpnameTest.php';
require_once __DIR__ . '/Inventory/DummyDataSeederTest.php';
require_once __DIR__ . '/Inventory/VehicleDriverTest.php';

// Sprint 2 Sales Test Suites
require_once __DIR__ . '/Sales/SalesTest.php';
require_once __DIR__ . '/Sales/KasbonShiftCheckoutTest.php';
// 0.17.47 Bug uji staging B1/B2/B7
require_once __DIR__ . '/Sales/BugStagingB1B2B7Test.php';
// 0.17.48 Bug uji staging B3/B4/B5
require_once __DIR__ . '/Sales/BugStagingB3B4B5Test.php';
// 0.17.49 Bug uji staging B6/B8
require_once __DIR__ . '/Core/BugStagingB6B8Test.php';
// 0.17.32 SEDANG Tema 4: transfer/QRIS checkout wajib lunas penuh di server
require_once __DIR__ . '/Sales/AuditSedangTema4Test.php';
// 0.17.71/0.17.78 shift terbuka dilanjutkan (resume)
require_once __DIR__ . '/Sales/ShiftResumeTest.php';
require_once __DIR__ . '/Sales/ReceivablesAgingTest.php';
require_once __DIR__ . '/Sales/DeliveryNoteTest.php';
require_once __DIR__ . '/Sales/DeliveryNoteRecipientQtyTest.php';
require_once __DIR__ . '/Sales/PosPriceOverrideTest.php';
require_once __DIR__ . '/Sales/SalesAccessControlTest.php';
require_once __DIR__ . '/Sales/CapabilitiesF7Test.php';
require_once __DIR__ . '/Sales/CustomerRequiredTest.php';
require_once __DIR__ . '/Sales/FaseBTest.php';
require_once __DIR__ . '/Sales/ActorSignatureTest.php';
// 0.17.54 tombol Terbitkan draf penjualan (wp-admin + frontend)
require_once __DIR__ . '/Sales/DraftPublishUiTest.php';
// B1 UAT: produk baru satuan dasar (bukan unit id 1) tanpa konversi
// harus bisa dijual di POS wp-admin, harga retail terisi otomatis
require_once __DIR__ . '/Sales/PosBaseUnitNewProductTest.php';
// Re-UAT 0.17.76: tombol Terbitkan ganda + gerbang shift POS
require_once __DIR__ . '/Sales/ReUatTerbitkanShiftPosTest.php';
// 0.17.61 alur Marketing -> Kasir, Ramdan approve PO/kasbon
require_once __DIR__ . '/Sales/MarketingKasirFlowTest.php';
// Kelompok C: modul Retur + T8/S4/S5/S8
require_once __DIR__ . '/Sales/ReturModuleCTest.php';
require_once __DIR__ . '/Frontend/PosModern0180Test.php';
require_once __DIR__ . '/Frontend/PosMarketing0183Test.php';
require_once __DIR__ . '/Frontend/LogoutLogin0181Test.php';
// 0.17.94 perbaikan 5 bug UAT 25 Des
require_once __DIR__ . '/Sales/Uat25DesFixTest.php';
// 0.18.7 cetak dot matrix 1 lembar continuous form 9,5x5,5
require_once __DIR__ . '/Sales/PrintDotMatrix0184Test.php';
// 0.17.96 perbaikan audit K1+K2+T2+T3+T4
require_once __DIR__ . '/Sales/AuditK1T4Test.php';
// Audit sisa kelompok A penjualan/uang (T1/T5/retur/HPP/cetak)
require_once __DIR__ . '/Sales/AuditFixATest.php';
// Kelompok B audit retur: dokumen/laporan T4-T7 + S9/S10
require_once __DIR__ . '/Sales/ReturDokumenLabaBTest.php';
// Audit kelompok B: split/Core sendiri/PageManager/admin-finance/shift/impor/target/banner/sync
require_once __DIR__ . '/Core/AuditPlatformBTest.php';
// 0.17.89 meja kasir terpisah dari POS (SJ ditahan, bukti BB-SB, rekap harian)
require_once __DIR__ . '/Sales/CashierWorkspaceTest.php';
// 0.17.62 target Marketing, kasbon sembunyi, scan kasir, gaji Ramdan
require_once __DIR__ . '/Sales/TargetKasbonScanPayrollTest.php';
// 0.17.63 tombol Uji Otomatis (Owner/Admin, data uji dibersihkan)
require_once __DIR__ . '/Core/SelfTestRunnerTest.php';
// 0.17.64 halaman Peta Alur gaya n8n (Owner/Admin)
require_once __DIR__ . '/Core/FlowMapTest.php';
// 0.17.69 Kosongkan Data Uji khusus staging (Owner/Admin, ketik KOSONGKAN)
require_once __DIR__ . '/Core/StagingDataWipeTest.php';
// UAT 0.17.75 B3/B4/B5: audit WIB, ringkasan absensi, hitungan pratinjau
require_once __DIR__ . '/Core/UatB3B4B5Test.php';

// Sprint 3 Purchasing Test Suites
require_once __DIR__ . '/Purchasing/PurchaseOrderTest.php';
require_once __DIR__ . '/Purchasing/GoodsReceiptTest.php';

// Sprint 4 (slice AP payment + Admin UI Purchasing) Test Suites
require_once __DIR__ . '/Purchasing/SupplierPaymentTest.php';
require_once __DIR__ . '/Purchasing/MarketingPoPrintTest.php';

// 0.17.11 Gelombang 2 (Pembelian & HPP — S3/S4/S5/M7/C-07)
require_once __DIR__ . '/Purchasing/Gelombang2Test.php';

// 0.17.11 Gelombang 3 (Retur / nota kredit — S10)
require_once __DIR__ . '/Sales/Gelombang3Test.php';

// 0.17.11 Gelombang 4 (Pengiriman & dokumen — S8/S9)
require_once __DIR__ . '/Sales/Gelombang4Test.php';

// 0.17.12 Perbaikan K1+K2 audit logika (retur vs diskon header, void ber-retur)
require_once __DIR__ . '/Sales/ReturDiskonVoidTest.php';
// Audit retur kelompok A T1/T2/T3/S1/S2/S3/S7/S11
require_once __DIR__ . '/Sales/ReturAuditKelompokATest.php';

// 0.17.13 Perbaikan T3+K4 audit logika (gerbang shift admin, cap Mitra, void sendiri, audit diskon)
require_once __DIR__ . '/Sales/OtorisasiT3K4Test.php';

// 0.17.15 Perbaikan K5+K3+T5 audit logika (idempotensi checkout, duplikat retur, SJ vs retur)
require_once __DIR__ . '/Sales/IdempotensiReturSjTest.php';

// 0.17.16 Perbaikan T4+T6+T8+T9 audit logika (gerbang SJ kasbon/kredit,
// harga per satuan, diskon PO, konversi satuan PO + tombol batal)
require_once __DIR__ . '/Core/AuditT4T6T8T9Test.php';

// 0.17.17 Perbaikan T7+T11+T12 audit logika (adjust stok berjurnal,
// segregasi tugas pembelian, kasbon dipotong saat kunci)
require_once __DIR__ . '/Core/AuditT7T11T12Test.php';
// 0.17.18 Kelompok SEDANG batch A (tulis DB kritis, idempotensi submit,
// penutupan periode, race keputusan/shift)
require_once __DIR__ . '/Core/AuditSedangATest.php';
// 0.17.22 Perbaikan deadlock klaim idempotensi bersamaan (upsert sentinel)
require_once __DIR__ . '/Core/IdempotencyRegistryTest.php';
// 0.17.19 Kelompok SEDANG batch B (persetujuan/HR/SyncEngine/error/master)
require_once __DIR__ . '/Core/AuditSedangBApprovalTest.php';
require_once __DIR__ . '/Core/AuditRendahTest.php';
// 0.17.23 Perbaikan T-01/T-02/T-03 audit menyeluruh Naufal
require_once __DIR__ . '/Core/AuditT01T02T03Test.php';
// 0.17.34 SEDANG Tema 6: master pelanggan/hapus master/harga beli PO diperketat
require_once __DIR__ . '/Core/AuditSedangTema6Test.php';
// 0.17.24 Perbaikan T-04/T-05/T-06 audit menyeluruh Naufal
require_once __DIR__ . '/Core/AuditT04T05T06Test.php';
// 0.17.25 Perbaikan balapan T-07/T-08/T-13 audit menyeluruh Naufal
require_once __DIR__ . '/Core/AuditT07T08T13Test.php';
// 0.17.26 Idempotensi T-09/T-10 audit menyeluruh Naufal
require_once __DIR__ . '/Core/AuditT09T10Test.php';
// 0.17.27 Fondasi T-11/T-12 audit menyeluruh Naufal
require_once __DIR__ . '/Core/AuditT11T12Test.php';
// 0.17.28 T-14 s.d. T-18 audit menyeluruh Naufal
require_once __DIR__ . '/Core/AuditT14T18Test.php';
require_once __DIR__ . '/HR/AuditSedangBJabatanHrTest.php';
require_once __DIR__ . '/Frontend/AuditSedangBSyncTest.php';
require_once __DIR__ . '/Core/AuditSedangBErrorTest.php';
require_once __DIR__ . '/Core/AuditSedangBMasterTest.php';

// 0.17.11 Gelombang 5 (Payroll — M26)
require_once __DIR__ . '/Payroll/Gelombang5Test.php';

// Slice A Accounting Test Suites
require_once __DIR__ . '/Accounting/JournalServiceTest.php';

// Slice B Accounting Test Suites (Kas & Bank + biaya operasional)
require_once __DIR__ . '/Accounting/CashBankExpenseTest.php';

// Slice C Accounting Test Suites (penutupan periode)
require_once __DIR__ . '/Accounting/PeriodCloseTest.php';

// Slice D Accounting Test Suites (laporan keuangan)
require_once __DIR__ . '/Accounting/ReportServiceTest.php';

// Sprint 5 HR Test Suites
require_once __DIR__ . '/HR/EmployeeRepositoryTest.php';
require_once __DIR__ . '/HR/PositionsTest.php';
require_once __DIR__ . '/HR/EmployeeSeederTest.php';
require_once __DIR__ . '/HR/EmployeeDocumentRepositoryTest.php';
require_once __DIR__ . '/HR/OrgChartTest.php';
require_once __DIR__ . '/HR/EmployeeHistoryTest.php';
// 0.17.31 SEDANG Tema 3: bypass gaji sendiri unlink/relink ditutup
require_once __DIR__ . '/HR/AuditSedangTema3Test.php';
// 0.17.51: dropdown Akun Login karyawan + error form wp-admin
require_once __DIR__ . '/HR/EmployeeLoginLinkTest.php';
// 0.17.60: buat akun login sekalian + penanda/peringatan tertaut
require_once __DIR__ . '/HR/EmployeeAccountProvisioningTest.php';

// Sprint 5 Attendance Test Suites
require_once __DIR__ . '/Attendance/AttendanceServiceTest.php';
require_once __DIR__ . '/Attendance/BarcodeScanTest.php';
// 0.17.53: QR otomatis per karyawan + admin scan QR
require_once __DIR__ . '/Attendance/EmployeeQrAdminScanTest.php';
require_once __DIR__ . '/Attendance/AttendanceAdminHandlerTest.php';
// 0.17.29 SEDANG Tema 1: titik absen Owner, jeda scan, backdate beralasan, koreksi jam
require_once __DIR__ . '/Attendance/AuditSedangTema1Test.php';
// 0.17.30 SEDANG Tema 2: lampiran/dokumen nama acak + unduh ber-capability, alasan tersamar
require_once __DIR__ . '/Attendance/AuditSedangTema2Test.php';

// Sprint 6 Payroll Test Suites
require_once __DIR__ . '/Payroll/PayrollServiceTest.php';
require_once __DIR__ . '/Payroll/PayrollComponentTest.php';
// 0.17.35 SEDANG Tema 7: payroll lembur/absensi/snapshot/dobel/slip
require_once __DIR__ . '/Payroll/AuditSedangTema7Test.php';
// 0.17.36 SEDANG Tema 8: unique/index, laporan SQL, dump, Decimal
require_once __DIR__ . '/Core/AuditSedangTema8Test.php';
// 0.17.37 SEDANG Tema 9: escape POS, total berskala, kas shift negatif
require_once __DIR__ . '/Frontend/AuditSedangTema9Test.php';
// 0.17.38 RENDAH Batch A: guard ABSPATH, cookie aman, cap mati
require_once __DIR__ . '/Core/AuditRendahBatchATest.php';
// 0.17.39 RENDAH Batch B: SELECT * kolom eksplisit, validasi form
require_once __DIR__ . '/Core/AuditRendahBatchBTest.php';
// 0.17.40 RENDAH Batch C: retensi kunci idempotensi
require_once __DIR__ . '/Core/AuditRendahBatchCTest.php';
// 0.17.41 alur pembayaran sederhana (metode dicatat, tanpa gateway)
require_once __DIR__ . '/Sales/PaymentFlowSimpleTest.php';
// 0.17.43/0.17.44 kas awal tetap; buka/tutup shift cukup total (pecahan dibatalkan)
require_once __DIR__ . '/Sales/ShiftDenominationsTest.php';
require_once __DIR__ . '/Payroll/PayrollReportServiceTest.php';

// Fase 1 Dashboard Depan Test Suites (0.9.0)
require_once __DIR__ . '/Frontend/DashboardFrontendTest.php';
require_once __DIR__ . '/Frontend/SalesFrontendTest.php';

// Fase 2 Dashboard Depan Test Suites (0.10.0)
require_once __DIR__ . '/Frontend/StockFrontendTest.php';
require_once __DIR__ . '/Frontend/PurchasingFrontendTest.php';
require_once __DIR__ . '/Frontend/ReportsFrontendTest.php';
require_once __DIR__ . '/Frontend/GradeFilterKasirUiTest.php';
require_once __DIR__ . '/Frontend/KasirUiUxTest.php';
require_once __DIR__ . '/Frontend/HrFrontendTest.php';
require_once __DIR__ . '/Frontend/PayrollFrontendTest.php';
require_once __DIR__ . '/Frontend/ScanFrontendTest.php';
require_once __DIR__ . '/Frontend/ScanCameraRobustTest.php';
require_once __DIR__ . '/Frontend/FrontendAssetsTest.php';
require_once __DIR__ . '/Frontend/Fase3FrontendTest.php';
require_once __DIR__ . '/Frontend/Fase31ShellTest.php';
require_once __DIR__ . '/Frontend/Fase32CanvasTest.php';
require_once __DIR__ . '/Frontend/ChangeLogNotifTest.php';
require_once __DIR__ . '/Frontend/FaseABugfixTest.php';
require_once __DIR__ . '/Frontend/UiUxTest.php';
require_once __DIR__ . '/Frontend/Simple01813Test.php';
require_once __DIR__ . '/Frontend/PosNotifyPickerTest.php';
// Audit sisa kelompok C: HR/UX (perangkat, barcode, audience, angka)
require_once __DIR__ . '/Core/AuditHrUxCTest.php';

echo "=== Menjalankan Test Suite Sagara Baja Suite ===\n\n";

$tests = [
    'Roles & Capabilities' => new \SagaraBaja\Tests\Core\RolesTest(),
    'PluginSplit'          => new \SagaraBaja\Tests\Core\PluginSplitTest(),
    'RoleExperience'       => new \SagaraBaja\Tests\Core\RoleExperienceTest(),
    'UserRolesAdmin'       => new \SagaraBaja\Tests\Core\UserRolesAdminTest(),
    'MoneyFormat'          => new \SagaraBaja\Tests\Core\MoneyFormatTest(),
    'NumberingService'     => new \SagaraBaja\Tests\Core\NumberingServiceTest(),
    'Transaction'          => new \SagaraBaja\Tests\Core\TransactionTest(),
    'AuditLogger'          => new \SagaraBaja\Tests\Core\AuditLoggerTest(),
    'SettingsRepository'   => new \SagaraBaja\Tests\Core\SettingsRepositoryTest(),
    'UnitConversion'       => new \SagaraBaja\Tests\Inventory\UnitConversionTest(),
    'StockService'         => new \SagaraBaja\Tests\Inventory\StockServiceTest(),
    'AuditSedangTema5'     => new \SagaraBaja\Tests\Inventory\AuditSedangTema5Test(),
    'ProductRepository'    => new \SagaraBaja\Tests\Inventory\ProductRepositoryTest(),
    'InventoryAdmin'       => new \SagaraBaja\Tests\Inventory\InventoryAdminTest(),
    'SingleCostPrice'      => new \SagaraBaja\Tests\Inventory\SingleCostPriceTest(),
    'ThicknessColor'       => new \SagaraBaja\Tests\Inventory\ThicknessColorTest(),
    'CsvImportThickness'   => new \SagaraBaja\Tests\Inventory\CsvImportThicknessTest(),
    'CsvImportUi'          => new \SagaraBaja\Tests\Inventory\CsvImportUiTest(),
    'StockOpname'          => new \SagaraBaja\Tests\Inventory\StockOpnameTest(),
    'DummyDataSeeder'      => new \SagaraBaja\Tests\Inventory\DummyDataSeederTest(),
    'VehicleDriver'        => new \SagaraBaja\Tests\Inventory\VehicleDriverTest(),
    'CustomerRepository'   => new \SagaraBaja\Tests\Sales\CustomerRepositoryTest(),
    'SupplierRepository'   => new \SagaraBaja\Tests\Sales\SupplierRepositoryTest(),
    'ShiftService'         => new \SagaraBaja\Tests\Sales\ShiftServiceTest(),
    'SaleService'          => new \SagaraBaja\Tests\Sales\SaleServiceTest(),
    'KasbonShiftCheckout'  => new \SagaraBaja\Tests\Sales\KasbonShiftCheckoutTest(),
    'BugStagingB1B2B7'     => new \SagaraBaja\Tests\Sales\BugStagingB1B2B7Test(),
    'BugStagingB3B4B5'     => new \SagaraBaja\Tests\Sales\BugStagingB3B4B5Test(),
    'BugStagingB6B8'       => new \SagaraBaja\Tests\Core\BugStagingB6B8Test(),
    'AuditSedangTema4'     => new \SagaraBaja\Tests\Sales\AuditSedangTema4Test(),
    'ShiftResume'          => new \SagaraBaja\Tests\Sales\ShiftResumeTest(),
    'ReceivablesAging'     => new \SagaraBaja\Tests\Sales\ReceivablesAgingTest(),
    'DeliveryNoteService'  => new \SagaraBaja\Tests\Sales\DeliveryNoteServiceTest(),
    'PosPriceOverride'     => new \SagaraBaja\Tests\Sales\PosPriceOverrideTest(),
    'SalesAccessControl'   => new \SagaraBaja\Tests\Sales\SalesAccessControlTest(),
    'CapabilitiesF7'       => new \SagaraBaja\Tests\Sales\CapabilitiesF7Test(),
    'CustomerRequired'     => new \SagaraBaja\Tests\Sales\CustomerRequiredTest(),
    'FaseB'                => new \SagaraBaja\Tests\Sales\FaseBTest(),
    'ActorSignature'       => new \SagaraBaja\Tests\Sales\ActorSignatureTest(),
    'DraftPublishUi'       => new \SagaraBaja\Tests\Sales\DraftPublishUiTest(),
    'PosBaseUnitNewProduct' => new \SagaraBaja\Tests\Sales\PosBaseUnitNewProductTest(),
    'ReUatTerbitkanShiftPos' => new \SagaraBaja\Tests\Sales\ReUatTerbitkanShiftPosTest(),
    'MarketingKasirFlow'   => new \SagaraBaja\Tests\Sales\MarketingKasirFlowTest(),
    'ReturModuleC'         => new \SagaraBaja\Tests\Sales\ReturModuleCTest(),
    'Uat25DesFix'          => new \SagaraBaja\Tests\Sales\Uat25DesFixTest(),
    'PrintDotMatrix0184'   => new \SagaraBaja\Tests\Sales\PrintDotMatrix0184Test(),
    'AuditK1T4'            => new \SagaraBaja\Tests\Sales\AuditK1T4Test(),
    'AuditFixA'            => new \SagaraBaja\Tests\Sales\AuditFixATest(),
    'ReturDokumenLabaB'    => new \SagaraBaja\Tests\Sales\ReturDokumenLabaBTest(),
    'AuditPlatformB'       => new \SagaraBaja\Tests\Core\AuditPlatformBTest(),
    'CashierWorkspace'     => new \SagaraBaja\Tests\Sales\CashierWorkspaceTest(),
    'TargetKasbonScanPayroll' => new \SagaraBaja\Tests\Sales\TargetKasbonScanPayrollTest(),
    'SelfTestRunner'       => new \SagaraBaja\Tests\Core\SelfTestRunnerTest(),
    'FlowMap'              => new \SagaraBaja\Tests\Core\FlowMapTest(),
    'StagingDataWipe'      => new \SagaraBaja\Tests\Core\StagingDataWipeTest(),
    'UatB3B4B5'            => new \SagaraBaja\Tests\Core\UatB3B4B5Test(),
    'DeliveryNotePrint'    => new \SagaraBaja\Tests\Sales\DeliveryNotePrintServiceTest(),
    'DeliveryNoteRecipientQty' => new \SagaraBaja\Tests\Sales\DeliveryNoteRecipientQtyTest(),
    'PdfInvoiceService'    => new \SagaraBaja\Tests\Sales\PdfInvoiceServiceTest(),
    'PurchaseOrderService' => new \SagaraBaja\Tests\Purchasing\PurchaseOrderTest(),
    'GoodsReceiptService'  => new \SagaraBaja\Tests\Purchasing\GoodsReceiptTest(),
    'SupplierPaymentService' => new \SagaraBaja\Tests\Purchasing\SupplierPaymentTest(),
    'Gelombang2PurchasingHpp' => new \SagaraBaja\Tests\Purchasing\Gelombang2Test(),
    'Gelombang3SaleReturns' => new \SagaraBaja\Tests\Sales\Gelombang3Test(),
    'Gelombang4Delivery' => new \SagaraBaja\Tests\Sales\Gelombang4Test(),
    'ReturDiskonVoidK1K2' => new \SagaraBaja\Tests\Sales\ReturDiskonVoidTest(),
    'ReturAuditKelompokA' => new \SagaraBaja\Tests\Sales\ReturAuditKelompokATest(),
    'OtorisasiT3K4' => new \SagaraBaja\Tests\Sales\OtorisasiT3K4Test(),
    'IdempotensiReturSjK5K3T5' => new \SagaraBaja\Tests\Sales\IdempotensiReturSjTest(),
    'AuditT4T6T8T9' => new \SagaraBaja\Tests\Core\AuditT4T6T8T9Test(),
    'AuditT7T11T12' => new \SagaraBaja\Tests\Core\AuditT7T11T12Test(),
    'AuditSedangA' => new \SagaraBaja\Tests\Core\AuditSedangATest(),
    'IdempotencyRegistry' => new \SagaraBaja\Tests\Core\IdempotencyRegistryTest(),
    'AuditSedangBApproval' => new \SagaraBaja\Tests\Core\AuditSedangBApprovalTest(),
    'AuditRendah' => new \SagaraBaja\Tests\Core\AuditRendahTest(),
    'AuditT01T02T03' => new \SagaraBaja\Tests\Core\AuditT01T02T03Test(),
    'AuditSedangTema6' => new \SagaraBaja\Tests\Core\AuditSedangTema6Test(),
    'AuditT04T05T06' => new \SagaraBaja\Tests\Core\AuditT04T05T06Test(),
    'AuditT07T08T13' => new \SagaraBaja\Tests\Core\AuditT07T08T13Test(),
    'AuditT09T10' => new \SagaraBaja\Tests\Core\AuditT09T10Test(),
    'AuditT11T12' => new \SagaraBaja\Tests\Core\AuditT11T12Test(),
    'AuditT14T18' => new \SagaraBaja\Tests\Core\AuditT14T18Test(),
    'AuditSedangBJabatanHr' => new \SagaraBaja\Tests\Hr\AuditSedangBJabatanHrTest(),
    'AuditSedangBSync' => new \SagaraBaja\Tests\Frontend\AuditSedangBSyncTest(),
    'AuditSedangBError' => new \SagaraBaja\Tests\Core\AuditSedangBErrorTest(),
    'AuditSedangBMaster' => new \SagaraBaja\Tests\Core\AuditSedangBMasterTest(),
    'Gelombang5Payroll' => new \SagaraBaja\Tests\Payroll\Gelombang5Test(),
    'MarketingPoPrint' => new \SagaraBaja\Tests\Purchasing\MarketingPoPrintTest(),
    'JournalService'       => new \SagaraBaja\Tests\Accounting\JournalServiceTest(),
    'CashBankExpense'      => new \SagaraBaja\Tests\Accounting\CashBankExpenseTest(),
    'PeriodClose'          => new \SagaraBaja\Tests\Accounting\PeriodCloseTest(),
    'ReportService'        => new \SagaraBaja\Tests\Accounting\ReportServiceTest(),
    'EmployeeRepository'         => new \SagaraBaja\Tests\Hr\EmployeeRepositoryTest(),
    'Positions'                  => new \SagaraBaja\Tests\Hr\PositionsTest(),
    'EmployeeSeeder'             => new \SagaraBaja\Tests\Hr\EmployeeSeederTest(),
    'EmployeeDocumentRepository' => new \SagaraBaja\Tests\Hr\EmployeeDocumentRepositoryTest(),
    'EmployeeHistory'            => new \SagaraBaja\Tests\Hr\EmployeeHistoryTest(),
    'AuditSedangTema3'           => new \SagaraBaja\Tests\Hr\AuditSedangTema3Test(),
    'EmployeeLoginLink'          => new \SagaraBaja\Tests\Hr\EmployeeLoginLinkTest(),
    'EmployeeAccountProvisioning' => new \SagaraBaja\Tests\Hr\EmployeeAccountProvisioningTest(),
    'OrgChart'                   => new \SagaraBaja\Tests\Hr\OrgChartTest(),
    'AttendanceService'    => new \SagaraBaja\Tests\Attendance\AttendanceServiceTest(),
    'BarcodeScan'          => new \SagaraBaja\Tests\Attendance\BarcodeScanTest(),
    'EmployeeQrAdminScan'  => new \SagaraBaja\Tests\Attendance\EmployeeQrAdminScanTest(),
    'AttendanceAdminHandler' => new \SagaraBaja\Tests\Attendance\AttendanceAdminHandlerTest(),
    'AuditSedangTema1'     => new \SagaraBaja\Tests\Attendance\AuditSedangTema1Test(),
    'AuditSedangTema2'     => new \SagaraBaja\Tests\Attendance\AuditSedangTema2Test(),
    'PayrollService'       => new \SagaraBaja\Tests\Payroll\PayrollServiceTest(),
    'PayrollComponent'     => new \SagaraBaja\Tests\Payroll\PayrollComponentTest(),
    'AuditSedangTema7'     => new \SagaraBaja\Tests\Payroll\AuditSedangTema7Test(),
    'AuditSedangTema8'     => new \SagaraBaja\Tests\Core\AuditSedangTema8Test(),
    'AuditSedangTema9'     => new \SagaraBaja\Tests\Frontend\AuditSedangTema9Test(),
    'AuditRendahBatchA'    => new \SagaraBaja\Tests\Core\AuditRendahBatchATest(),
    'AuditRendahBatchB'    => new \SagaraBaja\Tests\Core\AuditRendahBatchBTest(),
    'AuditRendahBatchC'    => new \SagaraBaja\Tests\Core\AuditRendahBatchCTest(),
    'PaymentFlowSimple'    => new \SagaraBaja\Tests\Sales\PaymentFlowSimpleTest(),
    'ShiftFixedCash'       => new \SagaraBaja\Tests\Sales\ShiftFixedCashTest(),
    'PayrollReportService' => new \SagaraBaja\Tests\Payroll\PayrollReportServiceTest(),
    'AccessControl'        => new \SagaraBaja\Tests\Core\AccessControlTest(),
    'AuditT10T2T1'         => new \SagaraBaja\Tests\Core\AuditT10T2T1Test(),
    'Release01752'         => new \SagaraBaja\Tests\Core\Release01752Test(),
    'DashboardFrontend'    => new \SagaraBaja\Tests\Frontend\DashboardFrontendTest(),
    'SalesFrontend'        => new \SagaraBaja\Tests\Frontend\SalesFrontendTest(),
    'StockFrontend'        => new \SagaraBaja\Tests\Frontend\StockFrontendTest(),
    'PurchasingFrontend'   => new \SagaraBaja\Tests\Frontend\PurchasingFrontendTest(),
    'ReportsFrontend'      => new \SagaraBaja\Tests\Frontend\ReportsFrontendTest(),
    'GradeFilterKasirUi' => new \SagaraBaja\Tests\Frontend\GradeFilterKasirUiTest(),
    'KasirUiUx' => new \SagaraBaja\Tests\Frontend\KasirUiUxTest(),
    'HrFrontend'           => new \SagaraBaja\Tests\Frontend\HrFrontendTest(),
    'PayrollFrontend'      => new \SagaraBaja\Tests\Frontend\PayrollFrontendTest(),
    'ScanFrontend'         => new \SagaraBaja\Tests\Frontend\ScanFrontendTest(),
    'ScanCameraRobust'     => new \SagaraBaja\Tests\Frontend\ScanCameraRobustTest(),
    'FrontendAssets'       => new \SagaraBaja\Tests\Frontend\FrontendAssetsTest(),
    'Fase3Frontend'        => new \SagaraBaja\Tests\Frontend\Fase3FrontendTest(),
    'Fase31Shell'          => new \SagaraBaja\Tests\Frontend\Fase31ShellTest(),
    'Fase32Canvas'         => new \SagaraBaja\Tests\Frontend\Fase32CanvasTest(),
    'ChangeLogNotif'       => new \SagaraBaja\Tests\Frontend\ChangeLogNotifTest(),
    'FaseABugfix'          => new \SagaraBaja\Tests\Frontend\FaseABugfixTest(),
    'UiUx'                 => new \SagaraBaja\Tests\Frontend\UiUxTest(),
    'Simple01813'          => new \SagaraBaja\Tests\Frontend\Simple01813Test(),
    'PosNotifyPicker'      => new \SagaraBaja\Tests\Frontend\PosNotifyPickerTest(),
    'AuditHrUxC'           => new \SagaraBaja\Tests\Core\AuditHrUxCTest(),
];

$failed = 0;
foreach ( $tests as $name => $test ) {
    echo "Pengujian [{$name}]:\n";
    try {
        $test->run();
    } catch ( \Throwable $e ) {
        echo "  [FAIL] " . $e->getMessage() . "\n";
        echo "         " . $e->getFile() . ":" . $e->getLine() . "\n";
        $failed++;
    }
    echo "\n";
}

if ( $failed === 0 ) {
    echo "HASIL: SEMUA PENGUJIAN LULUS (100% OK).\n";
    exit( 0 );
} else {
    echo "HASIL: ADA {$failed} PENGUJIAN YANG GAGAL.\n";
    exit( 1 );
}
