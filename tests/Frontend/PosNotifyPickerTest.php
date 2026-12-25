<?php
namespace SagaraBaja\Tests\Frontend;

/**
 * Regresi POS 0.17.9: pop-up SbNotify + pemilih pelanggan bisa dicari.
 *
 * Tes sumber (bukan render browser): yang diuji adalah markup/JS yang
 * dirender PosFrontend.php dan berkas aset SbNotify. Verifikasi visual
 * akhir (apakah pop-up dan daftar turun tampil benar di browser kasir)
 * tetap manual di Laragon.
 *
 * Mekanisme diskon TIDAK diubah di sini: diskon pelanggan Mitra tetap
 * dibaca dari discount_pct tersimpan (specialDiscountFor) — dengan
 * kebijakan "semua pelanggan 0%" mekanisme itu tidak aktif dengan
 * sendirinya. Picker hanya menampilkan label diskon tersimpan apa adanya.
 */
class PosNotifyPickerTest {
    public function run(): void {
        $this->test_sb_notify_assets_exist();
        $this->test_pos_loads_sb_notify();
        $this->test_checkout_prints_before_notify();
        $this->test_pos_customer_picker_markup();
        $this->test_pos_customer_picker_behavior();
        $this->test_quick_add_stays_regular();
    }

    private function test_sb_notify_assets_exist(): void {
        $js = file_get_contents( SB_PLUGIN_DIR . 'assets/js/sb-notify.js' );
        assert( $js !== false, 'Tidak bisa membaca assets/js/sb-notify.js.' );
        $js = (string) $js;
        assert( str_contains( $js, 'SbNotify' ), 'sb-notify.js harus mendefinisikan SbNotify.' );
        assert( str_contains( $js, 'window.SbNotify = { show: show }' ), 'sb-notify.js harus mengekspos SbNotify.show.' );
        assert( str_contains( $js, 'sb-notify-overlay' ), 'SbNotify harus memakai overlay tengah layar.' );
        assert( str_contains( $js, 'sb-notify-open' ), 'SbNotify harus menandai dialog terbuka.' );
        assert( str_contains( $js, 'new Promise' ), 'SbNotify.show harus mengembalikan Promise (alur .then() setelah OK).' );
        assert( str_contains( $js, 'opts.lines' ), 'SbNotify harus mendukung baris pesan (mis. No. Dokumen, Total).' );
        assert( str_contains( $js, "opts.variant === 'error'" ), 'SbNotify harus punya varian sukses/gagal.' );

        $css = file_get_contents( SB_PLUGIN_DIR . 'assets/css/sb-notify.css' );
        assert( $css !== false, 'Tidak bisa membaca assets/css/sb-notify.css.' );
        $css = (string) $css;
        assert( str_contains( $css, '.sb-notify-dialog' ), 'CSS SbNotify harus ada.' );
        assert( str_contains( $css, '.sb-notify-success' ), 'CSS SbNotify harus punya varian sukses (hijau).' );
        assert( str_contains( $css, '.sb-notify-error' ), 'CSS SbNotify harus punya varian gagal (merah).' );
        assert( str_contains( $css, '@keyframes sb-notify-draw' ), 'Ikon SbNotify harus beranimasi (centang/silang digambar).' );
        echo "  [PASS] test_sb_notify_assets_exist\n";
    }

    private function test_pos_loads_sb_notify(): void {
        $pos = (string) file_get_contents( SB_PLUGIN_DIR . 'modules/sales/Frontend/PosFrontend.php' );
        // Dua tampilan POS memuat aset: buka shift + aplikasi kasir.
        assert( substr_count( $pos, 'sb-notify.js' ) >= 2, 'POS harus memuat sb-notify.js di tampilan buka shift dan aplikasi kasir.' );
        assert( substr_count( $pos, 'sb-notify.css' ) >= 2, 'POS harus memuat sb-notify.css di tampilan buka shift dan aplikasi kasir.' );
        assert( str_contains( $pos, 'SbNotify.show' ), 'POS harus memanggil SbNotify.show.' );
        echo "  [PASS] test_pos_loads_sb_notify\n";
    }

    private function test_checkout_prints_before_notify(): void {
        $pos = (string) file_get_contents( SB_PLUGIN_DIR . 'modules/sales/Frontend/PosFrontend.php' );
        $start = strpos( $pos, 'function proceedSale' );
        assert( $start !== false, 'PosFrontend.php harus punya proceedSale.' );
        $body = substr( $pos, (int) $start, 6000 );
        // B3 lanjutan (0.17.50): cetak otomatis iframe tersembunyi
        // DIHAPUS — print() iframe memanggil pratinjau cetak modal
        // Chrome yang memblokir halaman (dialog sukses terlihat tapi
        // OK/Enter tidak sampai, nota tidak tampil). Nota dibuka dari
        // tombol Cetak Nota di dialog (printUrl, tab baru, gestur klik).
        assert( ! str_contains( $pos, 'printReceipt' ), 'Cetak otomatis iframe tidak boleh kembali.' );
        assert( ! str_contains( $pos, 'receipt-frame' ), 'Iframe struk tersembunyi tidak boleh kembali.' );
        assert( str_contains( $body, 'printUrl:' ), 'Dialog sukses harus membawa printUrl nota.' );
        assert( str_contains( $body, 'SbNotify.show' ), 'Checkout sukses harus menampilkan dialog SbNotify.' );
        // B3 (0.17.48): keranjang dibersihkan langsung saat sukses,
        // tidak menunggu OK dialog (dialog macet = keranjang tertinggal).
        assert( str_contains( $body, 'resetAfterSale();' ), 'Reset keranjang harus langsung saat checkout sukses.' );
        assert( ! str_contains( $body, '}).then(resetAfterSale)' ), 'Reset keranjang tidak boleh menunggu OK dialog.' );
        echo "  [PASS] test_checkout_prints_before_notify\n";
    }

    private function test_pos_customer_picker_markup(): void {
        $pos = (string) file_get_contents( SB_PLUGIN_DIR . 'modules/sales/Frontend/PosFrontend.php' );
        assert( str_contains( $pos, 'id="pos-customer-search"' ), 'POS harus punya kolom ketik pencarian pelanggan.' );
        assert( str_contains( $pos, 'id="pos-customer-list"' ), 'POS harus punya daftar turun pelanggan.' );
        assert( str_contains( $pos, 'id="pos-customer-picker"' ), 'POS harus punya wadah pemilih pelanggan.' );
        assert( str_contains( $pos, 'id="pos-customer"' ), 'Select pelanggan tersembunyi harus tetap ada (penyimpan nilai terpilih).' );
        assert( str_contains( $pos, 'style="display:none;"' ), 'Select pelanggan harus disembunyikan (diganti picker).' );
        assert( str_contains( $pos, 'Pelanggan Mitra — diskon otomatis' ), 'Grup Mitra harus berlabel "Pelanggan Mitra — diskon otomatis".' );
        assert( str_contains( $pos, 'Pelanggan Biasa' ), 'Grup Biasa harus tetap ada.' );
        assert( str_contains( $pos, '— Mitra, diskon ' ), 'Opsi Mitra harus menampilkan kode + label diskon.' );
        assert( ! str_contains( $pos, 'data-discount-pct' ) && ! str_contains( $pos, 'data-limit' ), 'Opsi tidak boleh dump persen diskon/batas kredit semua pelanggan.' );
        assert( str_contains( $pos, 'sb_pos_customer_terms' ), 'Persen Mitra diambil per pelanggan terpilih.' );
        echo "  [PASS] test_pos_customer_picker_markup\n";
    }

    private function test_pos_customer_picker_behavior(): void {
        $pos = (string) file_get_contents( SB_PLUGIN_DIR . 'modules/sales/Frontend/PosFrontend.php' );
        assert( str_contains( $pos, 'function buildCustomerPicker' ), 'POS harus membangun daftar picker dari opsi select.' );
        assert( str_contains( $pos, 'function filterCustomerPicker' ), 'POS harus punya filter ketik picker.' );
        assert( str_contains( $pos, 'function selectCustomer' ), 'POS harus punya pemilih pelanggan dari daftar turun.' );
        assert( str_contains( $pos, 'item.dataset.search' ), 'Filter picker harus mencocokkan nama/kode pelanggan.' );
        assert( str_contains( $pos, 'indexOf(q)' ), 'Filter picker harus menyaring saat mengetik.' );
        assert( str_contains( $pos, 'pos-customer-group' ), 'Daftar picker harus tetap berkelompok Biasa/Mitra.' );
        // Memilih pelanggan harus memicu perilaku lama (diskon khusus + total).
        $start = strpos( $pos, 'function selectCustomer' );
        $end   = strpos( $pos, 'function recalcTotals', (int) $start );
        assert( $start !== false, 'PosFrontend.php harus punya selectCustomer.' );
        $body = $end === false ? substr( $pos, (int) $start ) : substr( $pos, (int) $start, (int) $end - (int) $start );
        assert( str_contains( $body, 'onCustomerChange()' ), 'Memilih pelanggan harus memanggil onCustomerChange().' );
        assert( str_contains( $pos, 'selectedSpecialPct' ), 'JS POS harus tetap membaca persentase pelanggan terpilih.' );
        assert( str_contains( $pos, 'specialDiscountFor' ), 'JS POS harus tetap menghitung diskon khusus.' );
        echo "  [PASS] test_pos_customer_picker_behavior\n";
    }

    private function test_quick_add_stays_regular(): void {
        $pos = (string) file_get_contents( SB_PLUGIN_DIR . 'modules/sales/Frontend/PosFrontend.php' );
        // Daftar cepat SELALU membuat pelanggan Biasa (tanpa pilihan jenis).
        assert( str_contains( $pos, "opt.setAttribute('data-special', '0')" ), 'Daftar cepat harus menandai pelanggan baru sebagai Biasa.' );
        assert( str_contains( $pos, "getElementById('pos-group-regular')" ), 'Daftar cepat harus menambahkan opsi ke grup Biasa.' );
        assert( str_contains( $pos, 'buildCustomerPicker()' ), 'Daftar cepat harus membangun ulang daftar picker.' );
        assert( str_contains( $pos, 'selectCustomer(res.data.id)' ), 'Pelanggan baru harus langsung terpilih di picker.' );
        // Modal daftar cepat tetap hanya nama + alamat + telepon.
        assert( str_contains( $pos, 'id="qc-name"' ), 'Modal daftar cepat harus punya kolom nama.' );
        assert( str_contains( $pos, 'id="qc-address"' ), 'Modal daftar cepat harus punya kolom alamat.' );
        assert( str_contains( $pos, 'id="qc-phone"' ), 'Modal daftar cepat harus punya kolom telepon.' );
        echo "  [PASS] test_quick_add_stays_regular\n";
    }
}
