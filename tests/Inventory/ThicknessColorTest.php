<?php
namespace SagaraBaja\Tests\Inventory;

use SagaraBaja\Modules\Inventory\Services\ThicknessColorService;

class ThicknessColorTest {
    public function __construct() {
    }

    public function run(): void {
        $this->test_mapped_thicknesses();
        $this->test_messy_string_normalization();
        $this->test_unmapped_thickness_has_no_color();
        $this->test_invalid_input_returns_null();
        $this->test_badge_style_white_has_border();
    }

    public function test_mapped_thicknesses(): void {
        $expected = [
            [ 0.8, 'kuning', '#FACC15' ],
            [ 1.0, 'merah',  '#EF4444' ],
            [ 1.2, 'biru',   '#3B82F6' ],
            [ 1.5, 'oranye', '#F97316' ], // keputusan pengguna 21 Des 2026
            [ 1.6, 'oranye', '#F97316' ], // pemetaan lama dipertahankan
            [ 2.0, 'putih',  '#FFFFFF' ],
        ];
        foreach ( $expected as [ $mm, $name, $hex ] ) {
            $color = ThicknessColorService::for_thickness( $mm );
            assert( $color !== null, "Ketebalan {$mm} mm harus terpetakan." );
            assert( $color['name'] === $name, "Ketebalan {$mm} mm harus '{$name}'. Didapat: " . ( $color['name'] ?? 'null' ) );
            assert( $color['hex'] === $hex, "Ketebalan {$mm} mm harus '{$hex}'. Didapat: " . ( $color['hex'] ?? 'null' ) );
            assert( ThicknessColorService::color_name( $mm ) === $name, "color_name({$mm}) harus '{$name}'." );
            assert( ThicknessColorService::color_hex( $mm ) === $hex, "color_hex({$mm}) harus '{$hex}'." );
        }
        echo "  [PASS] test_mapped_thicknesses\n";
    }

    public function test_messy_string_normalization(): void {
        // Format berantakan dari data stok nyata (kolom TBL) harus dinormalisasi.
        $cases = [
            [ '1,2 mm', 1.2, 'biru' ],
            [ '1,5MM',  1.5, 'oranye' ], // 1.5 oranye sejak 0.17.56
            [ '0,8mm',  0.8, 'kuning' ],
            [ '0.8 mm', 0.8, 'kuning' ],
            [ '2  MM',  2.0, 'putih' ],
            [ '1.2MM',  1.2, 'biru' ],
            [ '1 mm',   1.0, 'merah' ],
            [ '1,6',    1.6, 'oranye' ],
        ];
        foreach ( $cases as [ $input, $mm, $name ] ) {
            $norm = ThicknessColorService::normalize( $input );
            assert( $norm === $mm, "Normalisasi '{$input}' harus {$mm}. Didapat: " . var_export( $norm, true ) );
            assert( ThicknessColorService::color_name( $input ) === $name, "Warna '{$input}' harus " . var_export( $name, true ) . "." );
        }
        echo "  [PASS] test_messy_string_normalization\n";
    }

    public function test_unmapped_thickness_has_no_color(): void {
        // Ketebalan nyata yang belum diputuskan Owner warnanya: TANPA warna,
        // jangan ditebak.
        foreach ( [ 3, 4, '3MM', '4 MM' ] as $input ) {
            assert( ThicknessColorService::for_thickness( $input ) === null, "Ketebalan '{$input}' tidak boleh punya warna." );
            assert( ThicknessColorService::color_name( $input ) === null, "color_name('{$input}') harus null." );
            assert( ThicknessColorService::color_hex( $input ) === null, "color_hex('{$input}') harus null." );
        }
        echo "  [PASS] test_unmapped_thickness_has_no_color\n";
    }

    public function test_invalid_input_returns_null(): void {
        foreach ( [ 'ok', 'besar', 'kecil', '', null, -1, -0.8, [], new \stdClass() ] as $input ) {
            assert( ThicknessColorService::normalize( $input ) === null, "Normalisasi input invalid harus null." );
            assert( ThicknessColorService::for_thickness( $input ) === null, "Warna input invalid harus null." );
        }
        echo "  [PASS] test_invalid_input_returns_null\n";
    }

    public function test_badge_style_white_has_border(): void {
        // Putih harus tetap terlihat di latar terang: border abu-abu.
        $white = ThicknessColorService::badge_style( ThicknessColorService::for_thickness( 2.0 ) );
        assert( str_contains( $white, '#FFFFFF' ), "Lencana putih harus memakai latar #FFFFFF." );
        assert( str_contains( $white, '#9CA3AF' ), "Lencana putih harus punya border #9CA3AF." );
        assert( str_contains( $white, '#111827' ), "Teks di atas putih harus gelap (#111827)." );

        $blue = ThicknessColorService::badge_style( ThicknessColorService::for_thickness( 1.2 ) );
        assert( str_contains( $blue, '#3B82F6' ), "Lencana biru harus memakai latar #3B82F6." );
        assert( str_contains( $blue, 'transparent' ), "Lencana biru tidak perlu border terlihat." );
        assert( str_contains( $blue, '#FFFFFF' ), "Teks di atas biru harus putih." );

        assert( ThicknessColorService::badge_style( null ) === '', "Tanpa warna, tidak ada gaya lencana." );
        assert( ThicknessColorService::text_color( '#FACC15' ) === '#111827', "Teks di atas kuning harus gelap." );
        assert( ThicknessColorService::text_color( '#EF4444' ) === '#FFFFFF', "Teks di atas merah harus putih." );
        echo "  [PASS] test_badge_style_white_has_border\n";
    }
}
