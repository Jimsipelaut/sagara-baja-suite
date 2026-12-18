<?php
namespace SagaraBaja\Core\Database;

use SagaraBaja\Core\Helpers\SafeError;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * IdempotencyRegistry — kunci idempotensi generik untuk submit yang
 * tidak punya kolom kunci sendiri di tabel dokumennya (0.17.18,
 * kelompok SEDANG audit logika 8 Des 2026): penerimaan barang,
 * transfer/penyesuaian stok, pembuatan PO, dan biaya operasional.
 *
 * Pola mengikuti kunci yang sudah ada (checkout K5 0.17.15,
 * pembayaran C-13): satu token per tampilan form/transaksi, dibuat
 * klien (wp_generate_uuid4 di form) dan dipakai ulang pada setiap
 * pengiriman ulang untuk transaksi yang sama. Token kosong berarti
 * "tanpa kunci" (pemanggil lama) dan tidak pernah dianggap duplikat.
 *
 * Cara kerja — klaim di DALAM transaksi operasi:
 * 1. claim() menulis klaim dengan satu upsert atomik
 *    INSERT ... ON DUPLICATE KEY UPDATE result_id =
 *    IF(result_id IS NULL, 0, result_id), lalu membaca barisnya
 *    FOR UPDATE. TANPA SELECT pendahuluan: pola lama (SELECT ...
 *    FOR UPDATE untuk baris yang belum ada, lalu INSERT) mengambil
 *    gap/next-key lock pada rentang indeks unik (scope, key);
 *    insert-intention transaksi lain — bahkan dengan kunci
 *    BERBEDA — bertabrakan dengan gap lock itu dan membentuk
 *    deadlock (terbukti di MariaDB REPEATABLE READ: 4 draft PO
 *    bersamaan kunci berbeda, hanya 1 sukses, 3 kena deadlock).
 * 2. Arti result_id sesudah upsert: NULL = baris baru disisipkan
 *    transaksi ini (klaim baru, pemanggil menjalankan operasi);
 *    0 = baris lama ada tetapi belum selesai (sentinel dari klausa
 *    IF di atas — ditolak, operasi tidak boleh jalan); > 0 =
 *    pengiriman ulang, kembalikan result_id asal dan pemanggil
 *    TIDAK menjalankan operasi lagi. UNIQUE KEY (scope, key)
 *    membuat pengiriman bersamaan kunci yang sama menunggu
 *    transaksi pertama di upsert-nya: bila pertama commit,
 *    result_id pemenang terbaca; bila pertama rollback, klaimnya
 *    ikut hilang dan upsert kedua menyisipkan barisnya sendiri.
 * 3. complete() mengisi result_id sebelum commit, jadi klaim dan
 *    hasil operasi selalu commit/rollback bersama — tidak ada klaim
 *    yatim yang mengunci token selamanya.
 *
 * Scope membedakan jenis operasi (dan konteks dokumen bila perlu,
 * mis. "goods_receipt:42" untuk PO 42) supaya token yang sama tidak
 * bertabrakan antar-jenis submit.
 */
class IdempotencyRegistry {

	private \wpdb $wpdb;
	private string $table;

	public function __construct( \wpdb $wpdb ) {
		$this->wpdb  = $wpdb;
		$this->table = $wpdb->prefix . 'sb_idempotency_keys';
	}

	/**
	 * Normalisasi kunci dari klien: kosong → null (tanpa kunci);
	 * selain itu harus maks. 64 karakter [A-Za-z0-9_-] (pola K5/C-13).
	 *
	 * @throws \InvalidArgumentException Bila kunci tidak valid.
	 */
	public static function normalizeKey( $key ): ?string {
		if ( $key === null ) {
			return null;
		}
		$key = trim( (string) $key );
		if ( $key === '' ) {
			return null;
		}
		if ( strlen( $key ) > 64 || ! preg_match( '/^[A-Za-z0-9_-]+$/', $key ) ) {
			throw new \InvalidArgumentException( 'Kunci idempotensi tidak valid.' );
		}
		return $key;
	}

	/**
	 * Klaim (scope, key) di dalam transaksi pemanggil.
	 *
	 * @return int|null result_id operasi asal bila ini pengiriman
	 *                  ulang; null bila klaim baru berhasil dan
	 *                  pemanggil harus menjalankan operasinya lalu
	 *                  memanggil complete().
	 * @throws \RuntimeException Bila klaim gagal ditulis atau baris
	 *                           klaim ada tetapi belum selesai.
	 */
	public function claim( string $scope, string $key, int $actor_user_id = 0 ): ?int {
		// Upsert atomik DULU, baca sesudahnya — jangan dibalik.
		// SELECT ... FOR UPDATE pendahuluan untuk baris yang belum
		// ada mengambil gap lock yang mendeadlock insert kunci lain
		// (lihat docblock kelas). Actor 0 disimpan NULL sebagai
		// literal SQL, bukan placeholder %d (yang akan menjadi 0).
		$now       = current_time( 'mysql', true );
		$actor_sql = $actor_user_id > 0 ? '%d' : 'NULL';
		$args      = [ $scope, $key ];
		if ( $actor_user_id > 0 ) {
			$args[] = $actor_user_id;
		}
		$args[] = $now;
		$args[] = $now;

		$ok = $this->wpdb->query( $this->wpdb->prepare(
			"INSERT INTO `{$this->table}` (scope, idem_key, result_id, actor_user_id, created_at, updated_at) VALUES (%s, %s, NULL, {$actor_sql}, %s, %s) ON DUPLICATE KEY UPDATE result_id = IF(result_id IS NULL, 0, result_id)",
			...$args
		) );
		if ( $ok === false ) {
			throw SafeError::dbException( $this->wpdb, 'Gagal mencatat kunci idempotensi.' );
		}

		$row = $this->findForUpdate( $scope, $key );
		if ( $row === null ) {
			// Upsert sukses tetapi baris tidak terbaca: inkonsistensi
			// database, perlakukan sebagai kegagalan mencatat klaim.
			throw SafeError::dbException( $this->wpdb, 'Gagal mencatat kunci idempotensi.' );
		}
		if ( ( $row['result_id'] ?? null ) === null ) {
			// Baris baru milik transaksi ini — klaim baru.
			return null;
		}
		// result_id 0 (baris lama belum selesai) ditolak resultOf();
		// result_id > 0 adalah replay hasil asal.
		return $this->resultOf( $row );
	}

	/**
	 * Tandai klaim selesai dengan ID hasil operasi (dokumen/jurnal/
	 * mutasi asal), masih di dalam transaksi pemanggil.
	 *
	 * @throws \RuntimeException Bila tulisan gagal.
	 */
	public function complete( string $scope, string $key, int $result_id ): void {
		WriteGuard::mustAffect(
			$this->wpdb->update(
				$this->table,
				[
					'result_id'  => $result_id,
					'updated_at' => current_time( 'mysql', true ),
				],
				[ 'scope' => $scope, 'idem_key' => $key ]
			),
			$this->wpdb,
			'Gagal menyelesaikan kunci idempotensi'
		);
	}

	/**
	 * Baca baris klaim tanpa lock (untuk cek replay cepat sebelum
	 * transaksi, pola K5). Kembalikan result_id atau null.
	 */
	public function findResult( string $scope, string $key ): ?int {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE scope = %s AND idem_key = %s",
				$scope,
				$key
			),
			ARRAY_A
		);
		if ( ! $row || ! isset( $row['result_id'] ) || $row['result_id'] === null || $row['result_id'] === '' ) {
			return null;
		}
		// Sentinel 0 (baris lama belum selesai, lihat claim()) bukan
		// hasil operasi — jangan sampai terbaca sebagai result_id 0
		// oleh cek replay pemanggil.
		return (int) $row['result_id'] > 0 ? (int) $row['result_id'] : null;
	}

	/**
	 * Retensi kunci idempotensi (RENDAH Batch C, 0.17.40): hapus
	 * klaim SELESAI (result_id > 0) yang lebih tua dari $days hari.
	 * Token form berumur pendek — pengiriman ulang sesudah 90 hari
	 * bukan retry yang sah, jadi kunci selesai lama hanya menumpuk.
	 * Klaim belum selesai (NULL/0) TIDAK pernah dihapus di sini:
	 * itu penanda operasi yang mungkin masih berjalan/tergantung dan
	 * menghapusnya membuka jalan submit dobel.
	 *
	 * @return int jumlah baris terhapus
	 */
	public function pruneCompletedOlderThan( int $days = 90 ): int {
		$days   = max( 1, $days );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * 86400 );
		$ok     = $this->wpdb->query( $this->wpdb->prepare(
			"DELETE FROM `{$this->table}` WHERE result_id IS NOT NULL AND result_id > 0 AND created_at < %s",
			$cutoff
		) );
		if ( $ok === false ) {
			throw SafeError::dbException( $this->wpdb, 'Gagal membersihkan kunci idempotensi lama.' );
		}
		return (int) $ok;
	}

	private function findForUpdate( string $scope, string $key ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE scope = %s AND idem_key = %s FOR UPDATE",
				$scope,
				$key
			),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * @throws \RuntimeException Bila klaim ada tetapi result_id kosong
	 *                           atau sentinel 0 (operasi asal belum
	 *                           selesai tercatat — pengiriman ulang
	 *                           tidak boleh jalan).
	 */
	private function resultOf( array $row ): int {
		if ( ! isset( $row['result_id'] ) || $row['result_id'] === null || $row['result_id'] === '' || (int) $row['result_id'] <= 0 ) {
			throw new \RuntimeException( 'Pengiriman yang sama sedang diproses — tunggu sebentar lalu periksa hasilnya sebelum mengirim ulang.' );
		}
		return (int) $row['result_id'];
	}
}
