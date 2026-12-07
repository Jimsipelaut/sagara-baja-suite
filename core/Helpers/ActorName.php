<?php
namespace SagaraBaja\Core\Helpers;

use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * ActorName — resolver nama pelaku transaksi untuk tanda tangan di
 * semua surat (0.17.8).
 *
 * Nama tanda tangan adalah NAMA PELAKU TRANSAKSI dari login saat
 * transaksi dilakukan, bukan siapa yang mencetak. Pelaku disimpan
 * bersama dokumen (shift_id / cashier_user_id / created_by), jadi
 * resolver ini TIDAK PERNAH membaca sesi pengguna saat ini.
 *
 * Resolusi nama:
 *   (a) nama karyawan yang TERTAUT ke akun pelaku (via user_id,
 *       EmployeeRepository::findByUserId);
 *   (b) bila akun belum tertaut ke karyawan, tampil JABATANNYA saja
 *       (mis. "Kasir") — bukan display_name WordPress.
 */
class ActorName {

    /**
     * Nama pelaku untuk satu user_id, dengan label jabatan sebagai
     * fallback bila akun belum tertaut ke karyawan.
     *
     * @return string|null null bila $user_id <= 0.
     */
    public static function forUserId( int $user_id, string $fallback_label, ?\wpdb $wpdb = null ): ?string {
        if ( $user_id <= 0 ) {
            return null;
        }
        $wpdb = $wpdb ?? ( $GLOBALS['wpdb'] ?? null );
        if ( $wpdb === null ) {
            return $fallback_label;
        }
        $employee = ( new EmployeeRepository( $wpdb ) )->findByUserId( $user_id );
        if ( $employee && trim( (string) ( $employee['name'] ?? '' ) ) !== '' ) {
            return (string) $employee['name'];
        }
        return $fallback_label;
    }

    /**
     * Label jabatan pertama yang dipegang pengguna, mengikuti urutan
     * definisi Roles::get_role_definitions() (Owner dulu, lalu Admin,
     * Kasir, ...). null bila pengguna tidak ada atau tidak memegang
     * peran apa pun.
     */
    public static function roleLabelForUser( int $user_id ): ?string {
        if ( $user_id <= 0 || ! function_exists( 'get_userdata' ) ) {
            return null;
        }
        $user = get_userdata( $user_id );
        if ( ! $user ) {
            return null;
        }
        $roles = (array) ( $user->roles ?? [] );
        if ( $roles === [] ) {
            return null;
        }
        foreach ( Roles::get_role_definitions() as $role_key => $definition ) {
            if ( in_array( $role_key, $roles, true ) ) {
                return (string) ( $definition['label'] ?? $role_key );
            }
        }
        return null;
    }

    /**
     * Nama penerbit surat jalan: pelaku dari $note['created_by'].
     * Tertaut ke karyawan → nama karyawan; belum tertaut → label
     * jabatannya; tanpa created_by / tanpa peran → null.
     */
    public static function issuerNameForDeliveryNote( array $note, ?\wpdb $wpdb = null ): ?string {
        $user_id = (int) ( $note['created_by'] ?? 0 );
        if ( $user_id <= 0 ) {
            return null;
        }
        $fallback = self::roleLabelForUser( $user_id );
        if ( $fallback === null ) {
            return null;
        }
        return self::forUserId( $user_id, $fallback, $wpdb );
    }

    /**
     * Label satu peran dari definisi Roles, dengan string harfiah
     * sebagai cadangan bila definisi peran itu tidak ada.
     */
    public static function labelForRole( string $role_key, string $literal_fallback ): string {
        $definitions = Roles::get_role_definitions();
        $label = $definitions[ $role_key ]['label'] ?? null;
        if ( ! is_string( $label ) || trim( $label ) === '' ) {
            return $literal_fallback;
        }
        return $label;
    }
}
