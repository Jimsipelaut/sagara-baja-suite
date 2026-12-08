<?php
namespace SagaraBaja\Core\Settings;

use SagaraBaja\Core\Frontend\DataVersion;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * Penyimpan dan pembaca konfigurasi global toko Sagara Baja.
 */
class SettingsRepository {
    public const OPTION_KEY = 'sb_settings';

    private ?\wpdb $wpdb;

    public function __construct( ?\wpdb $wpdb = null ) {
        $this->wpdb = $wpdb;
    }

    /**
     * Dapatkan semua setting (alias instans untuk kompatibilitas).
     */
    public function all(): array {
        return self::get_all();
    }

    /**
     * Konfigurasi bawaan sistem.
     */
    public static function defaults(): array {
        return [
            'store_name'      => 'Sagara Baja',
            'store_tagline'   => 'Toko Material & Logistik Bangunan',
            'store_address'   => 'Jl. Raya Setu, Bekasi, Jawa Barat',
            'store_phone'     => '',
            'store_email'     => '',
            'currency'        => 'IDR',
            'currency_symbol' => 'Rp',
            'timezone'        => 'Asia/Jakarta',
            'decimal_places'  => 0,
            'vat_enabled'     => 0,
            'vat_rate_pct'    => 11,
            'sb_attendance_open_time'  => '07:00',
            'sb_attendance_start_time' => '08:00',
            // Logo toko bawaan (file di repo: assets/images/logo.png).
            // Kosong = logo disembunyikan di semua tempat.
            'store_logo' => defined( 'SB_PLUGIN_URL' ) ? SB_PLUGIN_URL . 'assets/images/logo.png' : '',
        ];
    }

    /**
     * Dapatkan semua setting dengan fallback nilai bawaan.
     */
    public static function get_all(): array {
        $saved = get_option( self::OPTION_KEY, [] );
        return wp_parse_args( is_array( $saved ) ? $saved : [], self::defaults() );
    }

    /**
     * Dapatkan nilai satu item pengaturan.
     */
    public static function get( string $key, mixed $default = null ): mixed {
        $all = self::get_all();
        return $all[ $key ] ?? $default;
    }

    /**
     * Perbarui pengaturan toko dengan sanitasi ketat.
     */
    public static function update( array $data ): bool {
        $current = self::get_all();

        $clean = [
            'store_name'      => sanitize_text_field( $data['store_name'] ?? $current['store_name'] ),
            'store_tagline'   => sanitize_text_field( $data['store_tagline'] ?? $current['store_tagline'] ),
            'store_address'   => sanitize_textarea_field( $data['store_address'] ?? $current['store_address'] ),
            'store_phone'     => sanitize_text_field( $data['store_phone'] ?? $current['store_phone'] ),
            'store_email'     => sanitize_email( $data['store_email'] ?? $current['store_email'] ),
            'currency'        => sanitize_text_field( $data['currency'] ?? $current['currency'] ),
            'currency_symbol' => sanitize_text_field( $data['currency_symbol'] ?? $current['currency_symbol'] ),
            'timezone'        => sanitize_text_field( $data['timezone'] ?? $current['timezone'] ),
            'decimal_places'  => max( 0, min( 4, (int) ( $data['decimal_places'] ?? $current['decimal_places'] ) ) ),
            'vat_enabled'     => ! empty( $data['vat_enabled'] ) ? 1 : 0,
            'vat_rate_pct'    => max( 0, (float) ( $data['vat_rate_pct'] ?? $current['vat_rate_pct'] ) ),
            'sb_attendance_open_time'  => self::clean_time( $data['sb_attendance_open_time'] ?? $current['sb_attendance_open_time'] ?? '07:00', '07:00' ),
            'sb_attendance_start_time' => self::clean_time( $data['sb_attendance_start_time'] ?? $current['sb_attendance_start_time'] ?? '08:00', '08:00' ),
            'store_logo' => esc_url_raw( $data['store_logo'] ?? $current['store_logo'] ),
        ];

        // Bump SESUDAH tulis berhasil (sebelumnya bump mendahului
        // update_option, jadi kegagalan tulis tetap memicu
        // notifikasi palsu). Nilai yang tidak berubah bukan
        // peristiwa: tidak ditulis, tidak bump.
        // Perbandingan longgar: tipe bawaan (mis. vat_rate_pct int 11)
        // vs hasil sanitasi (float 11.0) bukan perubahan nyata.
        if ( $clean == $current ) {
            return false;
        }
        $saved = update_option( self::OPTION_KEY, $clean );
        if ( $saved ) {
            DataVersion::bump( 'settings' );
        }
        return $saved;
    }

    private static function clean_time( mixed $value, string $fallback ): string {
        $value = is_string( $value ) ? trim( $value ) : '';
        if ( preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $value ) ) {
            return $value;
        }
        return $fallback;
    }
}
