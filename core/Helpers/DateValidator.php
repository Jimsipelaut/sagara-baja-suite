<?php
namespace SagaraBaja\Core\Helpers;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Validasi tanggal dokumen (0.17.21, kelompok RENDAH audit logika
 * 8 Des 2026): tanggal PO dan tanggal pembayaran supplier
 * sebelumnya diterima apa adanya — format rusak dan tanggal masa
 * depan lolos ke database dan jurnal. Pola mengikuti
 * PayrollService::normalizeDate (Y-m-d ketat, zona Asia/Jakarta),
 * dipusatkan di sini agar modul lain memakai aturan yang sama.
 */
final class DateValidator {

	/**
	 * Normalisasi tanggal 'Y-m-d' ketat (2026-02-30 ditolak, bukan
	 * digeser). Mengembalikan 'Y-m-d'.
	 *
	 * @throws \InvalidArgumentException
	 */
	public static function normalizeDate( string $value, string $label = 'Tanggal' ): string {
		$value = trim( $value );
		$date  = \DateTimeImmutable::createFromFormat( 'Y-m-d', $value, new \DateTimeZone( 'Asia/Jakarta' ) );
		if ( $date === false || $date->format( 'Y-m-d' ) !== $value ) {
			throw new \InvalidArgumentException( "{$label} tidak valid. Gunakan format YYYY-MM-DD." );
		}
		return $value;
	}

	/**
	 * Normalisasi tanggal-waktu: menerima 'Y-m-d' atau
	 * 'Y-m-d H:i:s' (default pembayaran lama memakai
	 * current_time('mysql')). Mengembalikan nilai ternormalisasi
	 * dengan bentuk yang sama seperti masukannya.
	 *
	 * @throws \InvalidArgumentException
	 */
	public static function normalizeDateTime( string $value, string $label = 'Tanggal' ): string {
		$value = trim( $value );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return self::normalizeDate( $value, $label );
		}
		$dt = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, new \DateTimeZone( 'Asia/Jakarta' ) );
		if ( $dt === false || $dt->format( 'Y-m-d H:i:s' ) !== $value ) {
			throw new \InvalidArgumentException( "{$label} tidak valid. Gunakan format YYYY-MM-DD." );
		}
		return $value;
	}

	/** Tanggal hari ini (Y-m-d) menurut jam situs. */
	public static function today(): string {
		if ( function_exists( 'current_time' ) ) {
			return substr( (string) current_time( 'mysql' ), 0, 10 );
		}
		return ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )->format( 'Y-m-d' );
	}

	/**
	 * Tolak tanggal dokumen yang masih di masa depan — dokumen
	 * yang sudah diterbitkan/dibayar tidak bisa bertanggal besok.
	 * Perbandingan string Y-m-d aman secara leksikografis.
	 *
	 * @throws \InvalidArgumentException
	 */
	public static function assertNotFuture( string $date, string $label = 'Tanggal' ): void {
		$day   = substr( $date, 0, 10 );
		$today = self::today();
		if ( $day > $today ) {
			throw new \InvalidArgumentException( "{$label} {$day} masih di masa depan (hari ini {$today}) — periksa tanggalnya." );
		}
	}
}
