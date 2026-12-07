<?php
namespace SagaraBaja\Tests\Core;

use SagaraBaja\Core\Helpers\MoneyFormat;

/**
 * Tes helper format angka Indonesia (MoneyFormat).
 *
 * Meliputi: tampilan "Rp 13.000.000" dan "1.250,50", parse nilai POST
 * berformat (perangkap (int) "13.000.000" -> 13), serta keberadaan
 * helper JS format-live di blok script bersama.
 *
 * Catatan: perilaku format-live saat mengetik (JS di browser) TIDAK
 * bisa diuji harness PHP ini — hanya keberadaan helper dan aturan
 * parse-nya yang diuji di sini. Verifikasi ketik/kursor/paste dilakukan
 * manual di browser (lihat PROGRESS.md).
 */
class MoneyFormatTest {
    public function run(): void {
        $this->test_rupiah_formats();
        $this->test_decimal_formats();
        $this->test_parse_post_money();
        $this->test_parse_post_money_preserves_negative();
        $this->test_parse_post_decimal();
        $this->test_script_contains_helpers();
        $this->test_script_binds_data_attributes();
        $this->test_qty_trims_trailing_zeros();
    }

    private function test_rupiah_formats(): void {
        assert( MoneyFormat::rupiah( 13000000 ) === 'Rp 13.000.000', 'rupiah(13000000) harus "Rp 13.000.000". Dapat: ' . MoneyFormat::rupiah( 13000000 ) );
        assert( MoneyFormat::rupiah( 0 ) === 'Rp 0', 'rupiah(0) harus "Rp 0".' );
        assert( MoneyFormat::rupiah( 500 ) === 'Rp 500', 'rupiah(500) harus "Rp 500".' );
        assert( MoneyFormat::rupiah( 1000000 ) === 'Rp 1.000.000', 'rupiah(1000000) harus "Rp 1.000.000".' );
        echo "  [PASS] test_rupiah_formats\n";
    }

    private function test_decimal_formats(): void {
        assert( MoneyFormat::decimal( 1250.5 ) === '1.250,50', 'decimal(1250.5) harus "1.250,50". Dapat: ' . MoneyFormat::decimal( 1250.5 ) );
        assert( MoneyFormat::decimal( 2 ) === '2,00', 'decimal(2) harus "2,00".' );
        assert( MoneyFormat::decimal( 0 ) === '0,00', 'decimal(0) harus "0,00".' );
        echo "  [PASS] test_decimal_formats\n";
    }

    private function test_parse_post_money(): void {
        assert( MoneyFormat::parse_post_money( 'Rp 13.000.000' ) === 13000000, 'parse "Rp 13.000.000" harus 13000000.' );
        assert( MoneyFormat::parse_post_money( '13.000.000' ) === 13000000, 'parse "13.000.000" harus 13000000 (bukan 13 seperti (int)).' );
        assert( MoneyFormat::parse_post_money( '13000000' ) === 13000000, 'parse "13000000" harus 13000000.' );
        assert( MoneyFormat::parse_post_money( 50000 ) === 50000, 'parse int 50000 harus 50000.' );
        assert( MoneyFormat::parse_post_money( '' ) === 0, 'parse "" harus 0.' );
        assert( MoneyFormat::parse_post_money( null ) === 0, 'parse null harus 0.' );
        assert( MoneyFormat::parse_post_money( '0' ) === 0, 'parse "0" harus 0.' );
        assert( MoneyFormat::parse_post_money( '13.000.000,50' ) === 13000000, 'parse "13.000.000,50" harus 13000000 (sen dibuang, uang tidak punya sen).' );
        assert( MoneyFormat::parse_post_money( 'abc' ) === 0, 'parse "abc" harus 0.' );
        echo "  [PASS] test_parse_post_money\n";
    }

    private function test_parse_post_money_preserves_negative(): void {
        assert( MoneyFormat::parse_post_money( '-Rp 5.000' ) === -5000, 'parse "-Rp 5.000" harus -5000 supaya tetap ditolak validasi service.' );
        assert( MoneyFormat::parse_post_money( '-5000' ) === -5000, 'parse "-5000" harus -5000.' );
        echo "  [PASS] test_parse_post_money_preserves_negative\n";
    }

    private function test_parse_post_decimal(): void {
        assert( MoneyFormat::parse_post_decimal( '1.250,5' ) === 1250.5, 'parse "1.250,5" harus 1250.5.' );
        assert( MoneyFormat::parse_post_decimal( '2,5' ) === 2.5, 'parse "2,5" harus 2.5.' );
        assert( MoneyFormat::parse_post_decimal( '2.5' ) === 2.5, 'parse "2.5" harus 2.5 (titik desimal).' );
        assert( MoneyFormat::parse_post_decimal( '1.250' ) === 1250.0, 'parse "1.250" harus 1250 (titik ribuan).' );
        assert( MoneyFormat::parse_post_decimal( '1250' ) === 1250.0, 'parse "1250" harus 1250.' );
        assert( MoneyFormat::parse_post_decimal( '1.250.000,75' ) === 1250000.75, 'parse "1.250.000,75" harus 1250000.75.' );
        assert( MoneyFormat::parse_post_decimal( '' ) === 0.0, 'parse "" harus 0.0.' );
        assert( MoneyFormat::parse_post_decimal( null ) === 0.0, 'parse null harus 0.0.' );
        assert( MoneyFormat::parse_post_decimal( '-2,5' ) === -2.5, 'parse "-2,5" harus -2.5.' );
        echo "  [PASS] test_parse_post_decimal\n";
    }

    private function test_script_contains_helpers(): void {
        $js = MoneyFormat::script();
        foreach ( [ 'parseRupiah', 'formatRupiah', 'formatMoneyInput', 'setMoneyInput', 'parseDecimal', 'formatDecimal', 'formatDecimalInput' ] as $helper ) {
            assert( str_contains( $js, $helper ), "Blok script bersama harus memuat helper JS {$helper}." );
        }
        assert( str_contains( $js, '__sbNumberFormatLoaded' ), 'Blok script harus punya guard anti-duplikasi.' );
        echo "  [PASS] test_script_contains_helpers\n";
    }

    private function test_qty_trims_trailing_zeros(): void {
        // Regresi laporan user 7 Des 2026: pesan 10 barang tampil
        // "10,000" (echo mentah DECIMAL). qty() memangkas nol ekor:
        // bilangan bulat tanpa desimal, pecahan tanpa ",00".
        assert( MoneyFormat::qty( 10 ) === '10', 'qty(10) harus "10", bukan "10,00"/"10,000". Dapat: ' . MoneyFormat::qty( 10 ) );
        assert( MoneyFormat::qty( 10.5 ) === '10,5', 'qty(10.5) harus "10,5". Dapat: ' . MoneyFormat::qty( 10.5 ) );
        assert( MoneyFormat::qty( 2.75 ) === '2,75', 'qty(2.75) harus "2,75". Dapat: ' . MoneyFormat::qty( 2.75 ) );
        assert( MoneyFormat::qty( 1000 ) === '1.000', 'qty(1000) harus "1.000". Dapat: ' . MoneyFormat::qty( 1000 ) );
        assert( MoneyFormat::qty( 0 ) === '0', 'qty(0) harus "0". Dapat: ' . MoneyFormat::qty( 0 ) );
        assert( MoneyFormat::qty( -2.5 ) === '-2,5', 'qty(-2.5) harus "-2,5". Dapat: ' . MoneyFormat::qty( -2.5 ) );
        assert( ! str_contains( MoneyFormat::qty( 10 ), ',' ), 'qty bilangan bulat tidak boleh mengandung koma desimal.' );
        assert( ! str_contains( MoneyFormat::rupiah( 10000 ), ',' ), 'rupiah tidak boleh mengandung koma desimal.' );
        echo "  [PASS] test_qty_trims_trailing_zeros\n";
    }

    private function test_script_binds_data_attributes(): void {
        $js = MoneyFormat::script();
        assert( str_contains( $js, 'data-sb-money' ), 'Blok script harus mengikat input data-sb-money.' );
        assert( str_contains( $js, 'data-sb-decimal' ), 'Blok script harus mengikat input data-sb-decimal.' );
        assert( str_contains( $js, "addEventListener('submit'" ), 'Blok script harus strip format sebelum submit (fase capture).' );
        assert( str_contains( $js, "addEventListener('input'" ), 'Blok script harus format-live saat mengetik (delegation).' );
        echo "  [PASS] test_script_binds_data_attributes\n";
    }
}
