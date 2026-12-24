<?php
namespace SagaraBaja\Core\Helpers;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Waktu bisnis toko (B6, uji staging 18 Des 2026).
 *
 * Dulu cap waktu bisnis memakai current_time('mysql') yang mengikuti
 * zona waktu WordPress — di staging zona itu UTC sehingga jam tampil
 * mundur 7 jam (10:20 WIB tertulis 03:20 di nota, mutasi stok, dan
 * absensi). Sekarang semua cap waktu bisnis memakai zona waktu
 * pengaturan plugin (bawaan Asia/Jakarta), apa pun zona WordPress.
 * Baris lama tidak diubah.
 */
class SbTime {
	public static function timezone(): \DateTimeZone {
		$tz = 'Asia/Jakarta';
		if ( function_exists( 'get_option' ) ) {
			$settings = get_option( 'sb_settings', [] );
			if ( is_array( $settings ) && ! empty( $settings['timezone'] )
				&& in_array( $settings['timezone'], timezone_identifiers_list(), true ) ) {
				$tz = (string) $settings['timezone'];
			}
		}
		return new \DateTimeZone( $tz );
	}

	/** Sekarang dalam zona toko, format mysql 'Y-m-d H:i:s'. */
	public static function now(): string {
		return ( new \DateTimeImmutable( 'now', self::timezone() ) )->format( 'Y-m-d H:i:s' );
	}

	/** Tanggal hari ini dalam zona toko ('Y-m-d'). */
	public static function today(): string {
		return ( new \DateTimeImmutable( 'now', self::timezone() ) )->format( 'Y-m-d' );
	}

	/** Format bebas dari waktu sekarang dalam zona toko. */
	public static function format( string $format ): string {
		return ( new \DateTimeImmutable( 'now', self::timezone() ) )->format( $format );
	}

	/**
	 * Konversi cap waktu UTC tersimpan ('Y-m-d H:i:s', mis.
	 * audit_logs.created_at dari current_time('mysql', true)) ke
	 * zona toko untuk DITAMPILKAN (B3 UAT 24 Des 2026: kolom
	 * berlabel WIB tetapi isinya jam UTC mentah, mundur 7 jam).
	 * Penyimpanan tetap UTC dan urutan tetap per id, jadi data
	 * lama ikut benar tanpa migrasi. Nilai kosong/tidak valid
	 * dikembalikan apa adanya.
	 */
	public static function fromUtc( ?string $utc ): string {
		$value = trim( (string) $utc );
		if ( $value === '' ) {
			return '';
		}
		$parsed = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		if ( $parsed === false ) {
			return $value;
		}
		return $parsed->setTimezone( self::timezone() )->format( 'Y-m-d H:i:s' );
	}
}
