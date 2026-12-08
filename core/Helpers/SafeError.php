<?php
namespace SagaraBaja\Core\Helpers;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * SafeError — pemisahan pesan error untuk user vs detail teknis
 * (kelompok SEDANG audit logika 8 Des 2026, batch error mentah).
 *
 * Aturan: pesan yang bisa sampai ke user (exception yang ditampilkan
 * handler admin/AJAX, redirect ?error=, wp_die) TIDAK BOLEH memuat
 * $wpdb->last_error mentah — pesan SQL membocorkan nama tabel/kolom
 * dan tidak bisa ditindaklanjuti user. Detail teknisnya tetap
 * dicatat lewat error_log() agar bisa didiagnosis dari log server.
 *
 * Pola pakai:
 * - Kegagalan tulis DB: throw SafeError::dbException( $wpdb, 'Gagal ….' );
 * - Handler menangkap \Throwable: catat SafeError::logThrowable(),
 *   tampilkan SafeError::publicMessage() dengan pesan cadangan umum.
 *   InvalidArgumentException/RuntimeException adalah pesan domain
 *   yang memang ditulis untuk user (validasi, penolakan bisnis,
 *   kegagalan DB yang sudah dibersihkan di sumbernya), jadi diteruskan;
 *   Throwable lain (TypeError, Error, …) diganti pesan umum.
 */
class SafeError {

	/**
	 * Buat RuntimeException berpesan bersih untuk kegagalan database;
	 * $wpdb->last_error (bila ada) hanya masuk error_log.
	 */
	public static function dbException( \wpdb $wpdb, string $public_message ): \RuntimeException {
		self::logDbError( $wpdb, $public_message );
		return new \RuntimeException( self::sentence( $public_message ) );
	}

	/**
	 * Catat error SQL terakhir ke error_log (bukan ke user).
	 * Diam saja bila tidak ada error SQL — mis. update yang
	 * mengembalikan 0 baris karena race, bukan karena query gagal.
	 */
	public static function logDbError( \wpdb $wpdb, string $context ): void {
		$error = trim( (string) ( $wpdb->last_error ?? '' ) );
		if ( $error === '' ) {
			return;
		}
		error_log( '[SagaraBaja] ' . self::sentence( $context ) . ' Detail SQL: ' . $error );
	}

	/**
	 * Catat detail Throwable (kelas, pesan, lokasi, rantai previous)
	 * ke error_log. Dipakai handler sebelum menjawab user dengan
	 * pesan bersih.
	 */
	public static function logThrowable( \Throwable $e, string $context ): void {
		$detail = get_class( $e ) . ': ' . $e->getMessage()
			. ' @ ' . $e->getFile() . ':' . $e->getLine();
		$previous = $e->getPrevious();
		while ( $previous !== null ) {
			$detail .= ' | disebabkan ' . get_class( $previous ) . ': ' . $previous->getMessage()
				. ' @ ' . $previous->getFile() . ':' . $previous->getLine();
			$previous = $previous->getPrevious();
		}
		error_log( '[SagaraBaja] ' . self::sentence( $context ) . ' Detail: ' . $detail );
	}

	/**
	 * Pesan aman untuk ditampilkan ke user dari sebuah Throwable.
	 * Pesan domain (InvalidArgument/Runtime) diteruskan apa adanya —
	 * sumbernya sudah dibersihkan dari last_error mentah; Throwable
	 * lain diganti $fallback umum agar detail internal tidak bocor.
	 */
	public static function publicMessage( \Throwable $e, string $fallback ): string {
		if ( $e instanceof \InvalidArgumentException || $e instanceof \RuntimeException ) {
			$message = trim( $e->getMessage() );
			if ( $message !== '' ) {
				return $message;
			}
		}
		return $fallback;
	}

	/** Pastikan pesan berakhir sebagai kalimat (titik), tanpa ':' menggantung. */
	private static function sentence( string $message ): string {
		$message = rtrim( trim( $message ), " \t:" );
		if ( $message === '' ) {
			return 'Terjadi kesalahan.';
		}
		$last = substr( $message, -1 );
		if ( $last !== '.' && $last !== '!' && $last !== '?' ) {
			$message .= '.';
		}
		return $message;
	}
}
