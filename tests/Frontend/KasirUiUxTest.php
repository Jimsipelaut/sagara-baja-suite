<?php
namespace SagaraBaja\Tests\Frontend;
/** 0.17.84: UI/UX kasir total. */
class KasirUiUxTest {
	public function run(): void {
		$root = dirname( __DIR__, 2 );
		$read = static fn( string $f ): string => (string) file_get_contents( $root . '/' . $f );
		$css = $read( 'assets/css/sb-frontend.css' );
		assert( str_contains( $css, '0.17.84 UI/UX kasir total' ) && str_contains( $css, 'max-width:1280px' ), 'Kasir 1280.' );
		assert( str_contains( $css, '.sb-pos-main{display:grid!important' ) && str_contains( $css, '@media (max-width:1100px)' ), 'POS grid + sempit menumpuk.' );
		assert( str_contains( $css, '.sb-pos-pay{position:sticky' ) && str_contains( $css, '#btn-submit-sale{min-height:60px' ), 'Pembayaran sticky tombol besar.' );
		assert( str_contains( $css, '.sb-pay-methods label' ) && str_contains( $css, '.sb-kasir-pay-btn' ), 'Cara bayar + antrean tombol besar.' );
		$pos = $read( 'modules/sales/Frontend/PosFrontend.php' );
		assert( str_contains( $pos, 'sb-pos-steps' ) && str_contains( $pos, 'Pilih barang' ) && str_contains( $pos, 'sb-cart-controls' ), 'Langkah + keranjang membungkus.' );
		assert( str_contains( $pos, 'width:44px;height:44px' ), 'Stepper qty 44px tidak kepotong.' );
		$sales = $read( 'modules/sales/Frontend/SalesFrontend.php' );
		assert( str_contains( $sales, 'pelanggan belum bayar' ) && str_contains( $sales, 'Terima Uang Rp' ), 'Antrean jelas 1 klik.' );
		assert( str_contains( $sales, 'name="method" value="tunai" checked' ) && str_contains( $sales, 'Terima Uang — Lunas Rp' ), 'Terima uang 2 klik: cara bayar + tombol lunas.' );
		assert( str_contains( $css, 'max-width:1600px' ) && str_contains( $css, '.sb-pos-options-grid' ), 'Katalog lebar + opsi tidak kepotong.' );
		assert( str_contains( $pos, 'pos-category' ), 'Kategori dropdown POS (0.18.6).' );
		// 0.17.86 regresi scroll POS: kategori pill scroll-x satu baris,
		// halaman tidak terkunci 100dvh, produk tidak terjepit, bayar sticky.
		assert( str_contains( $css, '0.17.86 POS bisa scroll lagi' ), 'Blok perbaikan scroll POS 0.17.86 ada.' );
		assert( str_contains( $css, '.sb-pos-categories{display:flex;flex-wrap:nowrap' ) && str_contains( $css, 'overflow-x:auto;overflow-y:hidden' ), 'Kategori pill horizontal scroll-x, bukan grid membungkus.' );
		assert( str_contains( $css, '#sb-pos-app{height:auto!important;min-height:100dvh}' ) && str_contains( $css, '.sb-pos-main{overflow:visible!important' ), 'Halaman POS scroll normal, tidak terkunci.' );
		assert( str_contains( $css, '#products-grid{overflow:visible!important;flex:none!important}' ), 'Grid produk mengalir, tidak terjepit kategori.' );
		assert( str_contains( $css, '#pos-right-panel{position:sticky;top:0;max-height:100dvh' ) && str_contains( $css, '.sb-pos-pay{position:sticky;bottom:0' ), 'Panel kanan + pembayaran sticky.' );
		// 0.17.87 regresi logo raksasa gerbang POS: login + shift
		// memakai class sb-pos-gate, logo class khusus maks 64px
		// !important di CSS aplikasi DAN style wrapper sesudah
		// wp_head(), kartu gerbang terkunci lebarnya.
		assert( str_contains( $css, '0.17.87 logo gerbang POS tidak raksasa' ), 'Blok perbaikan logo gerbang POS 0.17.87 ada.' );
		assert( str_contains( $css, '.sb-pos-gate img,.sb-pos-gate img.sb-pos-gate-logo{width:auto!important;height:auto!important;max-width:64px!important;max-height:64px!important;object-fit:contain!important}' ), 'Logo gerbang POS maks 64px proporsional apa pun CSS tema.' );
		assert( str_contains( $css, '.sb-pos-gate--login .sb-pos-gate-card{max-width:420px!important}' ) && str_contains( $css, '.sb-pos-gate--shift .sb-pos-gate-card{max-width:480px!important}' ), 'Kartu gerbang login/shift tidak melebar.' );
		assert( str_contains( $pos, 'sb-pos-gate sb-pos-gate--login' ) && str_contains( $pos, 'sb-pos-gate sb-pos-gate--shift' ), 'Wrapper gerbang login + shift berclass sb-pos-gate.' );
		assert( str_contains( $pos, 'class="sb-pos-gate-logo" width="64" height="64"' ), 'Logo gerbang login berclass khusus + atribut 64x64.' );
		assert( str_contains( $pos, '.sb-pos-gate img, .sb-pos-gate img.sb-pos-gate-logo { width: auto !important; height: auto !important; max-width: 64px !important; max-height: 64px !important; object-fit: contain !important; }' ), 'Aturan logo gerbang dicetak inline sesudah wp_head() di wrapper fullscreen.' );
		assert( str_contains( $pos, 'filterGrade' ) && str_contains( $pos, 'Semua Grade' ), 'Pemilihan grade POS.' );
		assert( str_contains( $read('modules/sales/Services/PdfInvoiceService.php'), ' — Grade ' ), 'Nota tampil grade.' );
		echo "  [PASS] test_kasir_ui_ux\n";
	}
}
