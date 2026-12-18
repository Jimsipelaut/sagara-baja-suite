<?php
namespace SagaraBaja\Core\Database;

use SagaraBaja\Core\Frontend\DataVersion;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Transaction — penghitung kedalaman transaksi database (C-01).
 *
 * Masalah yang diperbaiki: NumberingService dan StockService masing-masing
 * membuka transaksi sendiri (START TRANSACTION … COMMIT). Bila keduanya
 * dipanggil dari dalam transaksi service lain (mis. GoodsReceiptService::
 * receive() atau SaleService::publish()), COMMIT di dalam itu bersifat
 * progresif di MySQL nyata: mutasi stok/nomor yang sudah terjadi TIDAK
 * ikut batal bila transaksi luar akhirnya ROLLBACK. Akibatnya penerimaan
 * barang yang gagal di langkah akhir bisa meninggalkan stok yang sudah
 * bertambah tanpa tanda terima.
 *
 * Cara kerja: kedalaman dihitung per koneksi $wpdb. begin() hanya
 * mengirim START TRANSACTION bila belum ada transaksi aktif; commit()
 * hanya mengirim COMMIT bila ini transaksi terluar; rollback() selalu
 * mengirim ROLLBACK dan mengembalikan kedalaman ke 0 — sesuai semantik
 * MySQL tanpa savepoint (ROLLBACK membatalkan SELURUH transaksi).
 * Semua service yang membuka transaksi WAJIB memakai helper ini, bukan
 * query mentah, supaya kedalamannya konsisten. Pemanggilan begin() /
 * commit() / rollback() di luar transaksi aktif adalah no-op yang aman.
 *
 * Bump DataVersion di dalam transaksi diantrekan (lihat DataVersion):
 * commit terluar menerbitkannya SETELAH COMMIT database, rollback
 * membuangnya — notifikasi tidak pernah mendahului tulisan yang
 * berhasil dan tidak terbit untuk tulisan yang batal.
 *
 * Catatan: kedalaman disimpan statis per proses PHP. Semua jalur service
 * memanggil rollback() di blok catch, jadi kedalaman kembali ke 0 setiap
 * kali operasi selesai (sukses maupun gagal). Bila sebuah request mati
 * fatal di tengah transaksi, kedalaman bisa bocor ke request berikutnya
 * pada server PHP yang sama prosesnya — dampak terburuknya sama dengan
 * perilaku lama (tiap statement auto-commit), bukan data rusak.
 */
class Transaction {

	/** @var array<int, int> kedalaman transaksi per koneksi (spl_object_id). */
	private static array $depths = [];

	public static function begin( \wpdb $wpdb ): void {
		$id = spl_object_id( $wpdb );
		$depth = self::$depths[ $id ] ?? 0;
		if ( $depth === 0 ) {
			// T-12 (0.17.27): START yang gagal tidak boleh senyap —
			// tulisan sesudahnya akan auto-commit tanpa atomisitas.
			$wpdb->last_error = '';
			$result = $wpdb->query( 'START TRANSACTION' );
			if ( $result === false || trim( (string) ( $wpdb->last_error ?? '' ) ) !== '' ) {
				error_log( '[SagaraBaja] START TRANSACTION gagal: ' . (string) ( $wpdb->last_error ?? '' ) );
				throw new \RuntimeException( 'Gagal memulai transaksi database. Coba lagi; bila berulang, periksa log server.' );
			}
		}
		self::$depths[ $id ] = $depth + 1;
	}

	public static function commit( \wpdb $wpdb ): void {
		$id = spl_object_id( $wpdb );
		$depth = self::$depths[ $id ] ?? 0;
		if ( $depth <= 0 ) {
			return;
		}
		$depth--;
		self::$depths[ $id ] = $depth;
		if ( $depth === 0 ) {
			// T-12 (0.17.27): COMMIT gagal (mis. deadlock saat
			// commit) bukan sukses — penanda versi data TIDAK
			// di-flush, antrean dibuang, dan pemanggil menerima
			// exception agar tidak mengira tulisan tersimpan.
			$wpdb->last_error = '';
			$result = $wpdb->query( 'COMMIT' );
			if ( $result === false || trim( (string) ( $wpdb->last_error ?? '' ) ) !== '' ) {
				error_log( '[SagaraBaja] COMMIT gagal: ' . (string) ( $wpdb->last_error ?? '' ) );
				DataVersion::discard_pending();
				// Transaksi mungkin masih aktif di server — coba
				// rollback agar koneksi bersih untuk request ini.
				$wpdb->query( 'ROLLBACK' );
				throw new \RuntimeException( 'Gagal menyimpan transaksi database (commit ditolak server). Periksa data lalu coba lagi.' );
			}
			DataVersion::flush_pending();
		}
	}

	public static function rollback( \wpdb $wpdb ): void {
		$id = spl_object_id( $wpdb );
		$depth = self::$depths[ $id ] ?? 0;
		if ( $depth <= 0 ) {
			return;
		}
		self::$depths[ $id ] = 0;
		$wpdb->last_error = '';
		$result = $wpdb->query( 'ROLLBACK' );
		DataVersion::discard_pending();
		if ( $result === false || trim( (string) ( $wpdb->last_error ?? '' ) ) !== '' ) {
			// T-12 (0.17.27): rollback gagal dicatat keras; exception
			// dilempar agar keadaan koneksi yang tidak pasti tidak
			// dianggap bersih. (Dipanggil dari catch pemanggil —
			// pesan ini menggantikan error asal karena keadaan
			// database kini lebih penting diketahui.)
			error_log( '[SagaraBaja] ROLLBACK gagal: ' . (string) ( $wpdb->last_error ?? '' ) );
			throw new \RuntimeException( 'Gagal membatalkan transaksi database. Periksa log server dan data terakhir.' );
		}
	}

	/**
	 * Kedalaman saat ini (0 = tidak ada transaksi aktif). Dipakai tes.
	 */
	public static function depth( \wpdb $wpdb ): int {
		return self::$depths[ spl_object_id( $wpdb ) ] ?? 0;
	}

	/**
	 * Setel ulang semua kedalaman. Dipakai MockWPDB::reset() di tes agar
	 * satu suite tidak mewarisi kedalaman dari suite sebelumnya.
	 */
	public static function resetAll(): void {
		self::$depths = [];
	}
}
