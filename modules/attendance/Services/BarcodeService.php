<?php
namespace SagaraBaja\Modules\Attendance\Services;
use SagaraBaja\Core\Helpers\SafeError;

use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * BarcodeService
 *
 * CRUD titik absen (sb_barcodes). Lokasi toko (lat/lng + radius)
 * diisi admin saat membuat barcode — tidak di-hardcode.
 *
 * Hapus barcode DITOLAK bila masih dipakai absensi mana pun:
 * referensi memakai cascade (absensi ikut terhapus), tapi riwayat
 * absensi adalah data aset (SOUL 1.4) — menghapusnya diam-diam
 * saat barcode dihapus tidak boleh terjadi.
 */
class BarcodeService {

	private \wpdb $wpdb;
	private string $table;
	private string $attendances;

	public function __construct( ?\wpdb $wpdb = null ) {
		global $wpdb;
		$this->wpdb        = $wpdb ?? $GLOBALS['wpdb'];
		$this->table       = $this->wpdb->prefix . 'sb_barcodes';
		$this->attendances = $this->wpdb->prefix . 'sb_attendances';
	}

	/**
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function create( string $name, string $value, ?float $latitude, ?float $longitude, int $radius ): int {
		$data = $this->validate( $name, $value, $latitude, $longitude, $radius );
		if ( $this->findByValue( $data['value'] ) ) {
			throw new \InvalidArgumentException( "Nilai barcode '{$data['value']}' sudah digunakan." );
		}
		$now    = $this->now();
		$result = $this->wpdb->insert( $this->table, [
			'name'       => $data['name'],
			'value'      => $data['value'],
			'latitude'   => $data['latitude'],
			'longitude'  => $data['longitude'],
			'radius'     => $data['radius'],
			'created_at' => $now,
			'updated_at' => $now,
		] );
		if ( $result === false ) {
			throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan barcode.' );
		}
		$id = (int) $this->wpdb->insert_id;
		ChangeLog::note( 'hr', "Titik absen barcode '{$data['name']}' ditambahkan." );
		DataVersion::bump( 'hr' );
		return $id;
	}

	/**
	 * @param array{name?:string, value?:string, latitude?:float|null, longitude?:float|null, radius?:int} $data
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function update( int $id, array $data ): void {
		$existing = $this->find( $id );
		if ( ! $existing ) {
			throw new \InvalidArgumentException( 'Barcode tidak ditemukan.' );
		}
		$clean = $this->validate(
			(string) ( $data['name'] ?? $existing['name'] ),
			(string) ( $data['value'] ?? $existing['value'] ),
			array_key_exists( 'latitude', $data ) ? $data['latitude'] : ( $existing['latitude'] !== null ? (float) $existing['latitude'] : null ),
			array_key_exists( 'longitude', $data ) ? $data['longitude'] : ( $existing['longitude'] !== null ? (float) $existing['longitude'] : null ),
			isset( $data['radius'] ) ? (int) $data['radius'] : (int) $existing['radius']
		);
		$other = $this->findByValue( $clean['value'] );
		if ( $other && (int) $other['id'] !== $id ) {
			throw new \InvalidArgumentException( "Nilai barcode '{$clean['value']}' sudah digunakan." );
		}
		$clean['updated_at'] = $this->now();
		$result = WriteGuard::mustSucceed(
			$this->wpdb->update( $this->table, $clean, [ 'id' => $id ] ),
			$this->wpdb,
			'Gagal mengubah barcode'
		);
		if ( $result > 0 ) {
			ChangeLog::note( 'hr', "Titik absen barcode '{$clean['name']}' diubah." );
			DataVersion::bump( 'hr' );
		}
	}

	/**
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function delete( int $id ): void {
		$existing = $this->find( $id );
		if ( ! $existing ) {
			throw new \InvalidArgumentException( 'Barcode tidak ditemukan.' );
		}
		$used = (int) $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT COUNT(*) FROM {$this->attendances} WHERE barcode_id = %d", $id )
		);
		if ( $used > 0 ) {
			throw new \RuntimeException( "Barcode masih dipakai {$used} baris absensi dan tidak dapat dihapus." );
		}
		WriteGuard::mustAffect(
			$this->wpdb->delete( $this->table, [ 'id' => $id ] ),
			$this->wpdb,
			'Gagal menghapus barcode'
		);
		ChangeLog::note( 'hr', "Titik absen barcode '{$existing['name']}' dihapus." );
		DataVersion::bump( 'hr' );
	}

	public function find( int $id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE id = %d", $id ),
			ARRAY_A
		);
		return $row ?: null;
	}

	public function findByValue( string $value ): ?array {
		$value = trim( $value );
		if ( $value === '' ) {
			return null;
		}
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE value = %s", $value ),
			ARRAY_A
		);
		return $row ?: null;
	}

	public function list(): array {
		return (array) $this->wpdb->get_results(
			"SELECT * FROM {$this->table} ORDER BY name ASC",
			ARRAY_A
		);
	}

	/**
	 * @return array{name:string, value:string, latitude:float|null, longitude:float|null, radius:int}
	 * @throws \InvalidArgumentException
	 */
	private function validate( string $name, string $value, ?float $latitude, ?float $longitude, int $radius ): array {
		$name  = trim( $name );
		$value = trim( $value );
		if ( $name === '' ) {
			throw new \InvalidArgumentException( 'Nama barcode wajib diisi.' );
		}
		if ( $value === '' ) {
			throw new \InvalidArgumentException( 'Nilai barcode wajib diisi.' );
		}
		if ( $latitude !== null && ( $latitude < -90 || $latitude > 90 ) ) {
			throw new \InvalidArgumentException( 'Lintang barcode harus di antara -90 dan 90.' );
		}
		if ( $longitude !== null && ( $longitude < -180 || $longitude > 180 ) ) {
			throw new \InvalidArgumentException( 'Bujur barcode harus di antara -180 dan 180.' );
		}
		if ( $radius <= 0 ) {
			throw new \InvalidArgumentException( 'Radius barcode harus lebih dari 0 meter.' );
		}
		return [
			'name'      => $name,
			'value'     => $value,
			'latitude'  => $latitude,
			'longitude' => $longitude,
			'radius'    => $radius,
		];
	}

	private function now(): string {
		return function_exists( 'current_time' ) ? SbTime::now() : gmdate( 'Y-m-d H:i:s' );
	}
}
