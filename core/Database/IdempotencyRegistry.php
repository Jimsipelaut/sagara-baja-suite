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
 * 1. claim() membaca baris (scope, key) FOR UPDATE. Sudah ada dan
 *    result_id terisi → pengiriman ulang; kembalikan result_id asal,
 *    pemanggil TIDAK menjalankan operasi lagi.
 * 2. Belum ada → baris klaim disisipkan (result_id NULL) dalam
 *    transaksi yang sama dengan operasi. UNIQUE KEY (scope, key)
 *    membuat pengiriman bersamaan kedua menunggu transaksi pertama:
 *    bila pertama commit, insert kedua kena duplicate dan claim()
 *    membaca ulang baris pemenang; bila pertama rollback, klaimnya
 *    ikut hilang dan pengiriman kedua berjalan normal.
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
		$existing = $this->findForUpdate( $scope, $key );
		if ( $existing !== null ) {
			return $this->resultOf( $existing );
		}

		$now = current_time( 'mysql', true );
		$ok  = $this->wpdb->insert( $this->table, [
			'scope'         => $scope,
			'idem_key'      => $key,
			'result_id'     => null,
			'actor_user_id' => $actor_user_id > 0 ? $actor_user_id : null,
			'created_at'    => $now,
			'updated_at'    => $now,
		] );
		if ( $ok === false ) {
			// Pengiriman bersamaan dengan kunci yang sama: yang kalah
			// kena UNIQUE KEY sesudah pemenang commit. Baris pemenang
			// adalah hasil transaksi ini — kembalikan, jangan buat
			// operasi kedua.
			if ( stripos( (string) $this->wpdb->last_error, 'Duplicate' ) !== false ) {
				$winner = $this->findForUpdate( $scope, $key );
				if ( $winner !== null ) {
					return $this->resultOf( $winner );
				}
			}
			throw SafeError::dbException( $this->wpdb, 'Gagal mencatat kunci idempotensi.' );
		}
		return null;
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
		return (int) $row['result_id'];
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
	 *                           (operasi asal belum selesai tercatat —
	 *                           pengiriman ulang tidak boleh jalan).
	 */
	private function resultOf( array $row ): int {
		if ( ! isset( $row['result_id'] ) || $row['result_id'] === null || $row['result_id'] === '' ) {
			throw new \RuntimeException( 'Pengiriman yang sama sedang diproses — tunggu sebentar lalu periksa hasilnya sebelum mengirim ulang.' );
		}
		return (int) $row['result_id'];
	}
}
