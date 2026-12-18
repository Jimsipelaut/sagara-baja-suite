<?php
namespace SagaraBaja\Core\Database;

use SagaraBaja\Core\Helpers\SafeError;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * MigrationWpdb — pembungkus $wpdb khusus migrasi (T-11 audit
 * menyeluruh Naufal, 0.17.27).
 *
 * Masalah lama: Migrator hanya memeriksa last_error TERAKHIR
 * sesudah up(). Migrasi multi-statement yang gagal di statement
 * awal lalu sukses sesudahnya tetap dicatat terpasang dan tidak
 * pernah diulang — persis kelas error "Unknown column".
 *
 * Pembungkus ini mendelegasikan semua panggilan ke $wpdb asli
 * (koneksi yang sama) dan memeriksa last_error sesudah TIAP
 * panggilan: error SQL apa pun langsung melempar
 * RuntimeException, up() berhenti, dan Migrator tidak mencatat
 * migrasi itu terpasang. Detail SQL mentah hanya ke error_log
 * (SafeError), pesan exception bersih.
 *
 * Metode wpdb yang dipakai migrasi di-override eksplisit
 * ( __call tidak cukup: wpdb asli sudah mendefinisikan metode
 * itu dan akan menjalankannya di pembungkus tanpa koneksi).
 * prepare() tidak mengeksekusi apa pun, jadi dikecualikan dari
 * pemeriksaan (last_error-nya sisa panggilan sebelumnya).
 */
class MigrationWpdb extends \wpdb {
	private \wpdb $inner;

	public function __construct( \wpdb $inner ) {
		$this->inner  = $inner;
		$this->prefix = $inner->prefix;
	}

	/**
	 * Delegasikan ke $wpdb asli + periksa error tiap statement.
	 *
	 * @throws \RuntimeException Bila statement gagal SQL.
	 */
	private function delegate( string $name, array $args ) {
		$this->inner->last_error = '';
		$result = $this->inner->$name( ...$args );
		$this->insert_id  = $this->inner->insert_id;
		$this->last_error = (string) ( $this->inner->last_error ?? '' );

		if ( $name !== 'prepare' && trim( $this->last_error ) !== '' ) {
			SafeError::logDbError( $this->inner, "Statement migrasi gagal pada {$name}()" );
			throw new \RuntimeException(
				'Statement migrasi gagal dan migrasi TIDAK dicatat terpasang. '
				. 'Perbaiki penyebabnya (detail di log server) lalu nonaktifkan dan aktifkan lagi plugin untuk mencoba ulang.'
			);
		}
		return $result;
	}

	public function query( $query ) {
		return $this->delegate( 'query', [ $query ] );
	}

	public function prepare( $query, ...$args ) {
		return $this->delegate( 'prepare', [ $query, ...$args ] );
	}

	public function insert( $table, $data, $format = null ) {
		return $this->delegate( 'insert', [ $table, $data, $format ] );
	}

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		return $this->delegate( 'update', [ $table, $data, $where, $format, $where_format ] );
	}

	public function delete( $table, $where, $where_format = null ) {
		return $this->delegate( 'delete', [ $table, $where, $where_format ] );
	}

	public function get_var( $query = null, $x = 0, $y = 0 ) {
		return $this->delegate( 'get_var', [ $query, $x, $y ] );
	}

	public function get_row( $query = null, $output = OBJECT, $y = 0 ) {
		return $this->delegate( 'get_row', [ $query, $output, $y ] );
	}

	public function get_results( $query = null, $output = OBJECT ) {
		return $this->delegate( 'get_results', [ $query, $output ] );
	}

	public function get_col( $query = null, $x = 0 ) {
		return $this->delegate( 'get_col', [ $query, $x ] );
	}

	public function get_charset_collate() {
		return $this->delegate( 'get_charset_collate', [] );
	}

	/** Metode lain yang mungkin dipakai migrasi masa depan. */
	public function __call( $name, $args ) {
		return $this->delegate( $name, $args );
	}
}
