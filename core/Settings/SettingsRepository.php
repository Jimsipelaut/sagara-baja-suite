<?php
namespace SagaraBaja\Core\Settings;

use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\MoneyFormat;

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
            // 0.17.53: cek GPS/radius pada scan QR oleh admin.
            // Bawaan mati (admin hadir fisik); menyala pun GPS
            // yang tidak tersedia tidak memblokir scan admin.
            'sb_attendance_admin_gps_check' => 0,
            // Konfigurasi payroll (SEDANG Tema 7, 0.17.35): dulu
            // kunci-kunci ini tidak punya default/UI dan TERHAPUS
            // setiap simpan pengaturan umum karena update()
            // membangun ulang array bersih tanpa mereka.
            'sb_payroll_overtime_divisor'    => 173,
            'sb_payroll_overtime_multiplier' => 1.0,
            'sb_payroll_bpjs_enabled'        => 0,
            'sb_payroll_pph21_enabled'       => 0,
            // Modal kas awal tetap (0.17.43): 0 = tidak ditetapkan,
            // kasir mengisi sendiri tiap buka shift. > 0 = form Buka
            // Shift menampilkan modal tetap toko dan total awal
            // terisi nilai ini (kasir tetap bisa mengubahnya).
            // Hanya Owner (sb_manage_settings) yang bisa mengubahnya
            // lewat halaman Pengaturan.
            'sb_fixed_opening_cash'          => 0,
            // 0.17.62: kasbon/tempo TIDAK dianjurkan — pilihan
            // kasbon disembunyikan dari Marketing secara bawaan.
            // Hanya Ramdan (sb_manage_settings) yang mengaktifkan
            // di Pengaturan; bila aktif, kasbon Marketing tetap
            // menunggu approve Ramdan (0.17.61).
            'sb_kasbon_enabled'              => 0,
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

        // SEDANG Tema 7 (0.17.35): kunci tersimpan yang tidak
        // dikenal form umum (mis. konfigurasi payroll lama atau
        // kunci modul lain) dipertahankan apa adanya — simpan
        // pengaturan umum tidak boleh menghapus konfigurasi lain.
        $known = [
            'store_name', 'store_tagline', 'store_address', 'store_phone',
            'store_email', 'currency', 'currency_symbol', 'timezone',
            'decimal_places', 'vat_enabled', 'vat_rate_pct',
            'sb_attendance_open_time', 'sb_attendance_start_time', 'sb_attendance_admin_gps_check', 'store_logo',
            'sb_payroll_overtime_divisor', 'sb_payroll_overtime_multiplier',
            'sb_payroll_bpjs_enabled', 'sb_payroll_pph21_enabled',
            'sb_fixed_opening_cash', 'sb_kasbon_enabled',
        ];
        $preserved = array_diff_key( $current, array_flip( $known ) );

        $clean = $preserved + [
            'store_name'      => sanitize_text_field( $data['store_name'] ?? $current['store_name'] ),
            'store_tagline'   => sanitize_text_field( $data['store_tagline'] ?? $current['store_tagline'] ),
            'store_address'   => sanitize_textarea_field( $data['store_address'] ?? $current['store_address'] ),
            'store_phone'     => sanitize_text_field( $data['store_phone'] ?? $current['store_phone'] ),
            'store_email'     => sanitize_email( $data['store_email'] ?? $current['store_email'] ),
            'currency'        => sanitize_text_field( $data['currency'] ?? $current['currency'] ),
            'currency_symbol' => sanitize_text_field( $data['currency_symbol'] ?? $current['currency_symbol'] ),
            'timezone'        => self::clean_timezone( $data['timezone'] ?? $current['timezone'], (string) $current['timezone'] ),
            'decimal_places'  => max( 0, min( 4, (int) ( $data['decimal_places'] ?? $current['decimal_places'] ) ) ),
            'vat_enabled'     => ! empty( $data['vat_enabled'] ) ? 1 : 0,
            'vat_rate_pct'    => max( 0.0, min( 100.0, (float) ( $data['vat_rate_pct'] ?? $current['vat_rate_pct'] ) ) ),
            'sb_attendance_open_time'  => self::clean_time( $data['sb_attendance_open_time'] ?? $current['sb_attendance_open_time'] ?? '07:00', '07:00' ),
            'sb_attendance_start_time' => self::clean_time( $data['sb_attendance_start_time'] ?? $current['sb_attendance_start_time'] ?? '08:00', '08:00' ),
            'sb_attendance_admin_gps_check' => array_key_exists( 'sb_attendance_admin_gps_check', $data ) ? ( ! empty( $data['sb_attendance_admin_gps_check'] ) ? 1 : 0 ) : (int) ( $current['sb_attendance_admin_gps_check'] ?? 0 ),
            'store_logo' => esc_url_raw( $data['store_logo'] ?? $current['store_logo'] ),
            // Konfigurasi payroll: hanya berubah bila form memang
            // mengirimnya; absen = nilai sekarang dipertahankan.
            'sb_payroll_overtime_divisor'    => self::clean_positive_int( $data['sb_payroll_overtime_divisor'] ?? null, (int) ( $current['sb_payroll_overtime_divisor'] ?? 173 ) ),
            'sb_payroll_overtime_multiplier' => self::clean_positive_float( $data['sb_payroll_overtime_multiplier'] ?? null, (float) ( $current['sb_payroll_overtime_multiplier'] ?? 1.0 ) ),
            'sb_payroll_bpjs_enabled'        => array_key_exists( 'sb_payroll_bpjs_enabled', $data ) ? ( ! empty( $data['sb_payroll_bpjs_enabled'] ) ? 1 : 0 ) : (int) ( $current['sb_payroll_bpjs_enabled'] ?? 0 ),
            'sb_payroll_pph21_enabled'       => array_key_exists( 'sb_payroll_pph21_enabled', $data ) ? ( ! empty( $data['sb_payroll_pph21_enabled'] ) ? 1 : 0 ) : (int) ( $current['sb_payroll_pph21_enabled'] ?? 0 ),
            // Modal kas awal tetap: hanya berubah bila form memang
            // mengirimnya; absen = dipertahankan. Negatif = 0
            // (tidak ditetapkan). Terima format "Rp 2.000.000".
            'sb_fixed_opening_cash'          => array_key_exists( 'sb_fixed_opening_cash', $data )
                ? max( 0, MoneyFormat::parse_post_money( $data['sb_fixed_opening_cash'] ) )
                : (int) ( $current['sb_fixed_opening_cash'] ?? 0 ),
            'sb_kasbon_enabled'              => array_key_exists( 'sb_kasbon_enabled', $data ) ? ( ! empty( $data['sb_kasbon_enabled'] ) ? 1 : 0 ) : (int) ( $current['sb_kasbon_enabled'] ?? 0 ),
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

    // RENDAH Batch B (0.17.39): zona waktu harus identifier sah;
    // nilai mustahil jatuh ke nilai sekarang, bukan tersimpan.
    /** Kasbon/tempo diizinkan tampil ke Marketing? Bawaan tidak. */
    public static function kasbonEnabled(): bool {
        return (int) self::get( 'sb_kasbon_enabled', 0 ) === 1;
    }

    private static function clean_timezone( mixed $value, string $fallback ): string {
        $value = is_string( $value ) ? trim( $value ) : '';
        if ( $value !== '' && in_array( $value, timezone_identifiers_list(), true ) ) {
            return $value;
        }
        return $fallback !== '' ? $fallback : 'Asia/Jakarta';
    }

    private static function clean_positive_int( mixed $value, int $fallback ): int {
        if ( $value === null || $value === '' ) {
            return $fallback > 0 ? $fallback : 173;
        }
        $value = (int) $value;
        return $value > 0 ? $value : ( $fallback > 0 ? $fallback : 173 );
    }

    private static function clean_positive_float( mixed $value, float $fallback ): float {
        if ( $value === null || $value === '' ) {
            return $fallback > 0 ? $fallback : 1.0;
        }
        // Terima koma desimal Indonesia ("1,5").
        $value = (float) str_replace( ',', '.', (string) $value );
        return $value > 0 ? $value : ( $fallback > 0 ? $fallback : 1.0 );
    }

    private static function clean_time( mixed $value, string $fallback ): string {
        $value = is_string( $value ) ? trim( $value ) : '';
        if ( preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $value ) ) {
            return $value;
        }
        return $fallback;
    }
}
