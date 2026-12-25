<?php
namespace SagaraBaja\Modules\Inventory\Services;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * ThicknessColorService — Kategori warna berdasarkan ketebalan bahan.
 *
 * Pemetaan resmi dari Owner (30 Nov 2026), dilengkapi keputusan
 * pengguna 21 Des 2026 ("0.8mm: kuning, 1mm: merah, 1.2mm: biru,
 * 1.5mm: orange, 2mm: putih"):
 *   0.8 mm → kuning  #FACC15
 *   1.0 mm → merah   #EF4444
 *   1.2 mm → biru    #3B82F6
 *   1.6 mm → oranye  #F97316 (pemetaan lama dipertahankan — data lama
 *            mungkin memakainya)
 *   2.0 mm → putih   #FFFFFF
 *
 * Ketebalan lain yang ada di data nyata (mis. 3, 4 mm) TIDAK dipetakan —
 * warnanya belum diputuskan Owner, jadi for_thickness() mengembalikan null
 * dan produk tampil tanpa warna (bukan warna tebakan). Lihat PROGRESS.md §4.
 *
 * Normalisasi menerima format berantakan dari data stok nyata, mis.
 * '1,2 mm', '1,5MM', '0,8mm', '2  MM' → 1.2 / 1.5 / 0.8 / 2.0.
 * Nilai non-angka ('ok', 'besar', 'kecil') dan negatif → null.
 */
class ThicknessColorService {
    /**
     * Pemetaan ketebalan (mm, 1 desimal) → [nama warna Indonesia, kode hex].
     */
    public const MAP = [
        '0.8' => [ 'name' => 'kuning', 'hex' => '#FACC15' ],
        '1.0' => [ 'name' => 'merah',  'hex' => '#EF4444' ],
        '1.2' => [ 'name' => 'biru',   'hex' => '#3B82F6' ],
        '1.6' => [ 'name' => 'oranye', 'hex' => '#F97316' ],
        '2.0' => [ 'name' => 'putih',  'hex' => '#FFFFFF' ],
    ];

    /**
     * Normalisasi nilai ketebalan apa pun menjadi float 1 desimal, atau null.
     *
     * @param mixed $value float, int, atau string seperti '1,2 mm' / '1.5MM'.
     * @return float|null Ketebalan dalam mm (dibulatkan 1 desimal), null bila tidak valid.
     */
    public static function normalize( $value ): ?float {
        if ( $value === null || $value === '' ) {
            return null;
        }
        if ( is_float( $value ) || is_int( $value ) ) {
            $num = (float) $value;
        } elseif ( is_string( $value ) ) {
            $s = trim( $value );
            // Buang satuan 'mm' (huruf besar/kecil, spasi berapa pun) di akhir.
            $s = preg_replace( '/\s*mm\s*$/i', '', $s );
            // Koma desimal Indonesia → titik.
            $s = str_replace( ',', '.', $s );
            $s = trim( $s );
            if ( $s === '' || ! is_numeric( $s ) ) {
                return null;
            }
            $num = (float) $s;
        } else {
            return null;
        }
        if ( $num < 0 ) {
            return null;
        }
        return round( $num, 1 );
    }

    /**
     * Kunci pemetaan untuk nilai ketebalan ('0.8', '1.0', dst.), atau null.
     */
    public static function map_key( $value ): ?string {
        $num = self::normalize( $value );
        if ( $num === null ) {
            return null;
        }
        $key = number_format( $num, 1, '.', '' );
        return isset( self::MAP[ $key ] ) ? $key : null;
    }

    /**
     * Warna untuk ketebalan: ['name' => ..., 'hex' => ...], atau null bila
     * ketebalan tidak terpetakan / tidak valid.
     *
     * @param mixed $value
     * @return array{name: string, hex: string}|null
     */
    public static function for_thickness( $value ): ?array {
        $key = self::map_key( $value );
        return $key !== null ? self::MAP[ $key ] : null;
    }

    /**
     * Nama warna Indonesia untuk ketebalan, atau null.
     */
    public static function color_name( $value ): ?string {
        $color = self::for_thickness( $value );
        return $color['name'] ?? null;
    }

    /**
     * Kode hex warna untuk ketebalan, atau null.
     */
    public static function color_hex( $value ): ?string {
        $color = self::for_thickness( $value );
        return $color['hex'] ?? null;
    }

    /**
     * Warna teks yang terbaca di atas warna latar lencana: gelap untuk warna
     * terang (kuning, putih), putih untuk warna gelap (merah, biru, oranye).
     */
    public static function text_color( string $hex ): string {
        $hex = strtoupper( $hex );
        return in_array( $hex, [ '#FACC15', '#FFFFFF' ], true ) ? '#111827' : '#FFFFFF';
    }

    /**
     * Gaya inline lengkap untuk lencana warna. Putih selalu diberi border
     * abu-abu supaya tetap terlihat di latar terang; warna lain tanpa border
     * (border transparan menjaga ukuran lencana konsisten).
     */
    /** Opsi grade dari master barang. @return float[] */
    /** Grade resmi user (25 Des 2026): hanya lima ini. Ketebalan
     *  lain (0,7/1,5/3/4 dst) bukan grade — tidak jadi chip/filter. */
    public const GRADES = [ 0.8, 1.0, 1.2, 1.6, 2.0 ];
    public static function is_grade( $value ): bool {
        $num = self::normalize( $value );
        return $num !== null && in_array( $num, self::GRADES, true );
    }
    public static function grade_options( $wpdb ): array {
        return self::GRADES;
    }
    /** HTML select filter grade (name=grade). */
    public static function grade_select_html( $wpdb, string $current ): string {
        $html = '<label>Grade / Ketebalan: <select name="grade" onchange="this.form.submit()"><option value="">— Semua grade —</option>';
        foreach ( self::grade_options( $wpdb ) as $g ) {
            $val = number_format( $g, 1, '.', '' );
            $html .= '<option value="' . $val . '"' . ( $current === $val ? ' selected' : '' ) . '>' . str_replace( '.', ',', $val ) . ' mm</option>';
        }
        $html .= '<option value="none"' . ( $current === 'none' ? ' selected' : '' ) . '>Tanpa ketebalan</option></select></label>';
        return $html;
    }
    /** Validasi nilai grade dari query. */
    public static function valid_grade( $wpdb, string $grade ): string {
        if ( $grade === '' || $grade === 'none' ) return $grade;
        return in_array( round( (float) $grade, 1 ), self::grade_options( $wpdb ), true ) ? number_format( (float) $grade, 1, '.', '' ) : '';
    }
    public static function badge_style( ?array $color ): string {
        if ( $color === null ) {
            return '';
        }
        $border = strtoupper( $color['hex'] ) === '#FFFFFF' ? '#9CA3AF' : 'transparent';
        return sprintf(
            'display:inline-block;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:600;background:%s;color:%s;border:1px solid %s;white-space:nowrap;',
            $color['hex'],
            self::text_color( $color['hex'] ),
            $border
        );
    }
}
