<?php
namespace SagaraBaja\Core\Auth;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * Daftar konstanta Capability untuk otorisasi akses di Sagara Baja Suite.
 */
final class Capabilities {
    // Menu dasar
    public const ACCESS_DASHBOARD     = 'sb_access_dashboard';
    public const MANAGE_SETTINGS       = 'sb_manage_settings';
    public const VIEW_AUDIT_LOGS      = 'sb_view_audit_logs';
    // 0.17.63: tombol Uji Otomatis (alur nyata data uji berlabel,
    // dibersihkan otomatis) hanya Owner/Admin. Perlu nonaktifkan-
    // aktifkan sekali sesudah update agar peran tersimpan menerima
    // cap ini.
    public const RUN_SELF_TEST        = 'sb_run_self_test';
    // 0.17.64: halaman Peta Alur gaya n8n (diagram node + pipa
    // aliran data antar peran) hanya Owner/Admin.
    public const VIEW_FLOW_MAP        = 'sb_view_flow_map';
    // 0.17.69: tombol Kosongkan Data Uji khusus staging (hapus
    // seluruh data operasional sampai 0 seperti live) hanya
    // Owner/Admin. Capability saja tidak cukup: server juga
    // menolak bila situs bukan staging (judul mengandung STAGING
    // atau domain staging.*) dan kata konfirmasi tidak persis
    // KOSONGKAN. Perlu nonaktifkan-aktifkan sekali sesudah update
    // agar peran tersimpan menerima cap ini.
    public const WIPE_TEST_DATA       = 'sb_wipe_test_data';

    // Inventory & Gudang
    public const VIEW_INVENTORY       = 'sb_view_inventory';
    // 0.17.23 (T-01 audit menyeluruh Naufal): nilai stok/Harga
    // Pokok (kolom Nilai Mutasi + Saldo Nilai kartu stok) adalah
    // data margin — hanya Owner/Admin/Keuangan. sb_view_inventory
    // (Kasir/Marketing/Gudang) hanya melihat JUMLAH; server tidak
    // mengirim data nilai ke peran tanpa cap ini.
    public const VIEW_STOCK_VALUE     = 'sb_view_stock_value';
    public const MANAGE_INVENTORY     = 'sb_manage_inventory';
    public const MANAGE_PRODUCTS      = 'sb_manage_products';
    // SEDANG Tema 6 (0.17.34): menghapus master data (kategori/
    // satuan/konversi/gudang/kendaraan) bukan hak Gudang — Gudang
    // tetap membuat/mengubah master + transfer/adjust beralasan,
    // hapus hanya Owner/Admin (sekelas hapus produk yang sudah
    // sb_manage_products khusus Owner).
    public const DELETE_MASTER        = 'sb_delete_master';
    // 0.17.52: UI stock opname dibangun (tab Opname halaman Stok) —
    // cap persetujuan yang dihapus 0.17.6 karena belum ada alurnya
    // kini disambungkan: Gudang membuat draf (MANAGE_INVENTORY),
    // menyetujui hanya Owner/Admin. Perlu nonaktifkan-aktifkan
    // sekali sesudah update agar peran tersimpan menerima cap ini.
    public const APPROVE_STOCK_OPNAME = 'sb_approve_stock_opname';

    // Penjualan & POS
    public const ACCESS_POS           = 'sb_access_pos';
    public const VIEW_SALES           = 'sb_view_sales';
    public const PROCESS_SALE         = 'sb_process_sale';
    public const MANAGE_SHIFTS        = 'sb_manage_shifts';
    public const CREATE_SALES         = 'sb_create_sales';
    public const CREATE_INVOICE_RESMI = 'sb_create_invoice_resmi';
    public const CREATE_NOTA_NONRESMI = 'sb_create_nota_nonresmi';
    public const VOID_TRANSACTION     = 'sb_void_transaction';
    public const EDIT_POS_PRICE       = 'sb_edit_pos_price';
    // 0.17.13 (K4 audit 8 Des 2026): menetapkan pelanggan khusus/Mitra
    // atau mengubah persen diskonnya adalah keputusan Owner/Admin —
    // terpisah dari sb_process_sale agar kasir tidak bisa menjadikan
    // pelanggan Mitra diskon 100% sendiri.
    public const MANAGE_SPECIAL_CUSTOMERS = 'sb_manage_special_customers';
    // 0.17.61 (keputusan user 22 Des 2026): laba kotor/bersih hanya
    // Kasir + Owner. Marketing membuat penjualan tetapi TIDAK
    // melihat laba; cap ini membuka kartu laba dashboard + laporan
    // Laba Rugi saja (bukan neraca/jurnal).
    public const VIEW_PROFIT          = 'sb_view_profit';
    // 0.17.61: kasbon/tempo dari Marketing menunggu approve Ramdan
    // (Owner) sebelum penjualan terbit / uang diterima kasir.
    public const APPROVE_KASBON       = 'sb_approve_kasbon';
    // 0.17.61: retur dicatat Marketing, tukar barang saja (uang
    // tidak kembali). Kasir tidak mencatat retur.
    public const CREATE_SALE_RETURN   = 'sb_create_sale_return';
    // 0.17.61: harga modal/HPP master barang hanya Ramdan (Owner)
    // yang isi/ubah — Admin pun tidak. Tanpa bypass manage_options.
    public const MANAGE_COST_PRICE    = 'sb_manage_cost_price';
    // 0.17.62 (keputusan user 22 Des 2026): target penjualan +
    // bonus Marketing hanya Ramdan (Owner) yang atur. Marketing
    // hanya melihat progres target punya sendiri di dashboard.
    public const MANAGE_SALES_TARGET  = 'sb_manage_sales_target';

    // Pembelian & Supplier
    // 0.17.17 (T11 audit 8 Des 2026): segregasi tugas PO → GR → bayar.
    // MANAGE_PURCHASING kini khusus PO (buat/ubah/setujui/batal) +
    // master supplier; penerimaan barang dan pembayaran hutang
    // supplier cap tersendiri agar satu peran tidak menguasai
    // seluruh rantai pembelian.
    public const VIEW_PURCHASING      = 'sb_view_purchasing';
    // SEDANG Tema 6 (0.17.34): harga beli PO (harga satuan, total
    // baris/PO, dibayar, sisa hutang, riwayat pembayaran, cetak PO)
    // adalah data margin sekelas Harga Pokok kartu stok (T-01) —
    // hanya Owner/Admin/Keuangan/Marketing (Marketing membuat PO).
    // Gudang (terima barang) melihat qty/status saja; server tidak
    // mengirim angka harga ke peran tanpa cap ini.
    public const VIEW_PURCHASE_PRICE  = 'sb_view_purchase_price';
    public const MANAGE_PURCHASING    = 'sb_manage_purchasing';
    public const RECEIVE_GOODS        = 'sb_receive_goods';
    public const PAY_SUPPLIER         = 'sb_pay_supplier';
    // 0.17.61: PO dibuat Marketing, di-approve Ramdan (Owner) saja.
    // Cap tersendiri agar pemegang MANAGE_PURCHASING (Marketing)
    // tidak bisa approve PO siapa pun; segregasi pembuat/pengedit
    // terakhir tetap ditegakkan PurchaseOrderService.
    public const APPROVE_PO           = 'sb_approve_po';

    // Akuntansi & Keuangan
    public const VIEW_ACCOUNTING      = 'sb_view_accounting';
    public const MANAGE_JOURNAL       = 'sb_manage_journal';
    public const CLOSE_PERIOD         = 'sb_close_period';
    public const VIEW_FINANCIAL_REPORTS = 'sb_view_financial_reports';

    // HR & Penggajian
    public const VIEW_EMPLOYEES       = 'sb_view_employees';
    public const MANAGE_EMPLOYEES     = 'sb_manage_employees';
    public const RECORD_ATTENDANCE    = 'sb_record_attendance';
    // 0.17.62: scan QR absensi karyawan dilakukan KASIR (Ramdan/
    // Owner tetap bisa; pemegang MANAGE_EMPLOYEES lama tetap bisa).
    public const SCAN_EMPLOYEE_QR     = 'sb_scan_employee_qr';
    public const APPROVE_LEAVE        = 'sb_approve_leave';
    public const APPROVE_OVERTIME     = 'sb_approve_overtime';
    public const VIEW_PAYROLL         = 'sb_view_payroll';
    public const PROCESS_PAYROLL      = 'sb_process_payroll';
    public const LOCK_PAYROLL         = 'sb_lock_payroll';
    // 0.17.73: dipakai resolver tampilan untuk tile Profil Saya
    // Karyawan saja. Filter rekap/daftar izin absensi TIDAK
    // memakai cap ini: karyawan biasa hanya melihat miliknya,
    // semua baris hanya untuk VIEW_EMPLOYEES/MANAGE_EMPLOYEES/
    // APPROVE_LEAVE (instruksi audit 25 Des 2026, membalik
    // keputusan F4 2026-12-07 yang membiarkan rekap terlihat
    // semua peran).
    public const VIEW_OWN_DATA        = 'sb_view_own_data';
}
