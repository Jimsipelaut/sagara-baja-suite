<?php
namespace SagaraBaja\Core\Database;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * WriteGuard — hasil tulis database di jalur kritis tidak boleh ditelan
 * (kelompok SEDANG audit logika 8 Des 2026, 0.17.18).
 *
 * $wpdb->insert/update/delete mengembalikan false saat query gagal.
 * Di jalur uang/stok/status, melanjutkan operasi sesudah false berarti
 * status, stok, dan jurnal bisa tidak sinkron secara senyap (mis.
 * publish penjualan yang update statusnya gagal akan memotong stok
 * lagi pada percobaan berikutnya). Helper ini mengubah false menjadi
 * RuntimeException agar transaksi pemanggil rollback penuh.
 *
 * Dua tingkat:
 * - mustSucceed(): false = gagal. Nilai 0 diterima (update tanpa
 *   perubahan nilai / delete tanpa baris yang cocok bisa sah).
 * - mustAffect(): false ATAU 0 = gagal. Dipakai transisi status yang
 *   wajib mengubah tepat baris sasaran (guard status keputusan,
 *   publish, tutup shift, kunci payroll): 0 berarti baris sudah
 *   berubah oleh pihak lain atau tidak ada.
 */
class WriteGuard {

	/**
	 * @param int|false $result Hasil $wpdb->insert/update/delete/query.
	 * @throws \RuntimeException Bila $result === false.
	 */
	public static function mustSucceed( $result, \wpdb $wpdb, string $message ): int {
		if ( $result === false ) {
			throw new \RuntimeException( $message . self::errorSuffix( $wpdb ) );
		}
		return (int) $result;
	}

	/**
	 * @param int|false $result Hasil $wpdb->update/delete.
	 * @throws \RuntimeException Bila $result === false atau 0.
	 */
	public static function mustAffect( $result, \wpdb $wpdb, string $message ): int {
		if ( $result === false || (int) $result === 0 ) {
			throw new \RuntimeException( $message . self::errorSuffix( $wpdb ) );
		}
		return (int) $result;
	}

	private static function errorSuffix( \wpdb $wpdb ): string {
		$error = trim( (string) ( $wpdb->last_error ?? '' ) );
		return $error !== '' ? ': ' . $error : '.';
	}
}
