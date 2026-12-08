<?php
namespace SagaraBaja\Core\Database;

use SagaraBaja\Core\Helpers\SafeError;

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
 *
 * Pesan exception bersih untuk user; $wpdb->last_error mentah hanya
 * masuk error_log lewat SafeError (batch error mentah 0.17.19).
 */
class WriteGuard {

	/**
	 * @param int|false $result Hasil $wpdb->insert/update/delete/query.
	 * @throws \RuntimeException Bila $result === false.
	 */
	public static function mustSucceed( $result, \wpdb $wpdb, string $message ): int {
		if ( $result === false ) {
			throw SafeError::dbException( $wpdb, $message );
		}
		return (int) $result;
	}

	/**
	 * @param int|false $result Hasil $wpdb->update/delete.
	 * @throws \RuntimeException Bila $result === false atau 0.
	 */
	public static function mustAffect( $result, \wpdb $wpdb, string $message ): int {
		if ( $result === false ) {
			throw SafeError::dbException( $wpdb, $message );
		}
		if ( (int) $result === 0 ) {
			// 0 baris = race/sudah berubah, bukan error SQL: pesan
			// bersih tanpa mencatat last_error (yang mungkin basi).
			throw new \RuntimeException( rtrim( trim( $message ), " \t:" ) . '.' );
		}
		return (int) $result;
	}
}
