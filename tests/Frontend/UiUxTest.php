<?php
namespace SagaraBaja\Tests\Frontend;

/**
 * Regresi UI/UX 0.17.7: kontras teks di atas banner biru + kuantitas
 * tanpa nol ekor ("10,000").
 *
 * Tes CSS di sini membaca berkas CSS plugin (bukan render browser):
 * yang diuji adalah aturan warna eksplisit, bukan hasil render akhir.
 * Verifikasi visual akhir (apakah banner benar-benar terbaca di
 * browser user) tetap manual — lihat PROGRESS.md §6 0.17.7.
 *
 * Tes guard sumber memastikan bug "pesan 10 tampil 10.000" tidak
 * kembali: nilai DECIMAL MySQL ("10.000") tidak boleh di-echo mentah.
 */
class UiUxTest {
    public function run(): void {
        $this->test_appbar_text_is_white_on_blue();
        $this->test_logout_button_is_solid();
        $this->test_po_quantities_use_qty();
        $this->test_pos_no_native_alert();
        $this->test_ux_pass_01758_plain_language();
    }

    private function test_appbar_text_is_white_on_blue(): void {
        $css = $this->frontend_css();
        foreach ( [ '.sb-brand-name', '.sb-brand-tag', '.sb-user-name' ] as $selector ) {
            $block = $this->css_block( $css, $selector );
            assert( $block !== '', "CSS harus memuat aturan {$selector}." );
            assert( str_contains( $block, 'color: #fff' ), "{$selector} harus berwarna putih eksplisit di atas banner biru (bukan hanya mewarisi)." );
        }
        echo "  [PASS] test_appbar_text_is_white_on_blue\n";
    }

    private function test_logout_button_is_solid(): void {
        $css   = $this->frontend_css();
        $block = $this->css_block( $css, '.sb-app .sb-user-logout' );
        assert( $block !== '', 'CSS harus memuat aturan .sb-app .sb-user-logout.' );
        assert( str_contains( $block, 'background: #fff' ), 'Tombol Keluar harus berlatar putih solid (bukan outline pudar).' );
        assert( str_contains( $block, 'color: var(--sb-blue-dark)' ), 'Teks tombol Keluar harus biru gelap di atas putih.' );
        echo "  [PASS] test_logout_button_is_solid\n";
    }

    private function test_po_quantities_use_qty(): void {
        // Regresi bug "pesan 10 tampil 10.000": qty PO pernah di-echo
        // mentah dari kolom DECIMAL(?,3) ("10.000"). Kuantitas PO wajib
        // lewat MoneyFormat::qty() (pangkas nol ekor).
        foreach ( [
            'modules/purchasing/Frontend/PurchasingFrontend.php',
            'modules/purchasing/Admin/PurchasingAdmin.php',
        ] as $rel ) {
            $src = file_get_contents( SB_PLUGIN_DIR . $rel );
            assert( $src !== false, "Tidak bisa membaca {$rel}." );
            $src = (string) $src;
            assert( str_contains( $src, 'MoneyFormat::qty(' ), "{$rel} harus memakai MoneyFormat::qty() untuk kuantitas." );
            assert( ! str_contains( $src, "(string) \$item['qty_ordered']" ), "{$rel} tidak boleh echo mentah qty_ordered (DECIMAL mentah tampil '10.000')." );
            assert( ! str_contains( $src, "(string) \$item['qty_received']" ), "{$rel} tidak boleh echo mentah qty_received." );
            assert( ! str_contains( $src, "(string) \$ri['qty_received']" ), "{$rel} tidak boleh echo mentah qty_received tanda terima." );
        }
        echo "  [PASS] test_po_quantities_use_qty\n";
    }

    // ── POS 0.17.9: alert() bawaan diganti SbNotify ────────────────────────

    private function test_pos_no_native_alert(): void {
        $pos = file_get_contents( SB_PLUGIN_DIR . 'modules/sales/Frontend/PosFrontend.php' );
        assert( $pos !== false, 'Tidak bisa membaca modules/sales/Frontend/PosFrontend.php.' );
        $pos = (string) $pos;
        assert( ! str_contains( $pos, 'alert(' ), 'PosFrontend.php tidak boleh lagi memakai alert() bawaan browser.' );
        assert( str_contains( $pos, 'SbNotify.show' ), 'POS harus memakai SbNotify.show() untuk pemberitahuan.' );
        assert( str_contains( $pos, 'sb-notify' ), 'POS harus memuat aset SbNotify.' );
        assert( ! str_contains( $pos, 'Pelanggan Khusus' ), 'Label UI POS harus "Pelanggan Mitra", bukan "Pelanggan Khusus".' );
        assert( str_contains( $pos, 'Pelanggan Mitra' ), 'POS harus memakai label "Pelanggan Mitra".' );
        echo "  [PASS] test_pos_no_native_alert\n";
    }

    private function frontend_css(): string {
        $css = file_get_contents( SB_PLUGIN_DIR . 'assets/css/sb-frontend.css' );
        assert( $css !== false, 'Tidak bisa membaca assets/css/sb-frontend.css.' );
        return (string) $css;
    }

    private function css_block( string $css, string $selector ): string {
        $pos = strpos( $css, $selector );
        if ( $pos === false ) {
            return '';
        }
        $open  = strpos( $css, '{', $pos );
        $close = $open === false ? false : strpos( $css, '}', $open );
        if ( $open === false || $close === false ) {
            return '';
        }
        return substr( $css, $open, $close - $open );
    }

    private function test_ux_pass_01758_plain_language(): void {
        // 0.17.58 UX: penjelasan halaman, istilah awam, empty state
        // berlangkah berikut, tanpa confirm() native, target sentuh 44px.
        $shell = (string) file_get_contents( SB_PLUGIN_DIR . 'core/Frontend/AppShell.php' );
        assert( str_contains( $shell, 'MODULE_INTRO' ) && str_contains( $shell, 'sb-pageintro' ), 'Kepala halaman harus memuat penjelasan satu kalimat per modul.' );
        assert( str_contains( $shell, '>Beranda</a>' ), 'Breadcrumb memakai kata Beranda.' );
        $dash = (string) file_get_contents( SB_PLUGIN_DIR . 'modules/dashboard/Frontend/DashboardFrontend.php' );
        assert( str_contains( $dash, 'Hitung Stok (Opname)' ) && str_contains( $dash, 'Kasir (POS)' ), 'Tile dashboard memakai label awam.' );
        $scan = (string) file_get_contents( SB_PLUGIN_DIR . 'modules/attendance/Frontend/ScanFrontend.php' );
        assert( ! str_contains( $scan, 'return confirm(' ), 'ScanFrontend tidak boleh memakai confirm() native.' );
        assert( str_contains( $scan, 'data-sb-twostep' ), 'Buat ulang QR memakai konfirmasi dua langkah.' );
        $stock = (string) file_get_contents( SB_PLUGIN_DIR . 'modules/inventory/Frontend/StockFrontend.php' );
        assert( str_contains( $stock, 'Belum pernah hitung stok. Mulai dari formulir di atas' ), 'Empty state opname memberi langkah berikutnya.' );
        $css = $this->frontend_css();
        assert( str_contains( $css, '.sb-pageintro' ) && str_contains( $css, 'min-height: 44px' ), 'CSS: intro halaman + target sentuh 44px.' );
        echo "  [PASS] test_ux_pass_01758_plain_language\n";
    }
}
