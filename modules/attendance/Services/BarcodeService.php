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
 * CRUD barcode toko (sb_barcodes): cukup nama dan nilai barcode.
 * Kolom lokasi lama di database dipertahankan demi kompatibilitas
 * data lama, tetapi tidak lagi diisi, ditampilkan, atau divalidasi.
 *
 * Nilai barcode adalah RAHASIA statis toko: siapa pun yang tahu
 * nilainya + akun/perangkat karyawan terikat bisa scan mandiri
 * dari mana saja (tanpa lokasi). Karena itu nilai BARU wajib
 * acak dan cukup panjang (lihat validateStrongValue()); form
 * menyediakan generateValue(). Barcode lama yang lemah tetap
 * bisa dipakai scan (findByValue tidak diperketat) supaya
 * absensi tidak tiba-tiba rusak, tetapi mengganti nilainya
 * wajib memenuhi syarat baru — disarankan Owner mengganti
 * barcode lama yang mudah ditebak lalu mencetak ulang.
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
	public function create( string $name, string $value ): int {
		$data = $this->validate( $name, $value );
		$this->validateStrongValue( $data['value'] );
		if ( $this->findByValue( $data['value'] ) ) {
			throw new \InvalidArgumentException( 'Nilai barcode sudah digunakan barcode lain.' );
		}
		$now    = $this->now();
		$result = $this->wpdb->insert( $this->table, [
			'name'       => $data['name'],
			'value'      => $data['value'],
			// Kolom lama NOT NULL: 0 berarti tidak dipakai lagi.
			'latitude'   => null,
			'longitude'  => null,
			'radius'     => 0,
			'created_at' => $now,
			'updated_at' => $now,
		] );
		if ( $result === false ) {
			throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan barcode.' );
		}
		$id = (int) $this->wpdb->insert_id;
		ChangeLog::note( 'hr', "Barcode toko '{$data['name']}' ditambahkan." );
		DataVersion::bump( 'hr' );
		return $id;
	}

	/**
	 * @param array{name?:string, value?:string} $data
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
			(string) ( $data['value'] ?? $existing['value'] )
		);
		// Nilai lama yang sama persis boleh dipertahankan (mis.
		// hanya ganti nama) agar barcode lama tidak memblokir
		// suntingan; nilai yang DIGANTI wajib acak aman.
		if ( $clean['value'] !== (string) $existing['value'] ) {
			$this->validateStrongValue( $clean['value'] );
		}
		$other = $this->findByValue( $clean['value'] );
		if ( $other && (int) $other['id'] !== $id ) {
			throw new \InvalidArgumentException( 'Nilai barcode sudah digunakan barcode lain.' );
		}
		$clean['updated_at'] = $this->now();
		$result = WriteGuard::mustSucceed(
			$this->wpdb->update( $this->table, $clean, [ 'id' => $id ] ),
			$this->wpdb,
			'Gagal mengubah barcode'
		);
		if ( $result > 0 ) {
			ChangeLog::note( 'hr', "Barcode toko '{$clean['name']}' diubah." );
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
		ChangeLog::note( 'hr', "Barcode toko '{$existing['name']}' dihapus." );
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
	 * Nilai barcode acak aman untuk barcode baru: 24 hex dari
	 * random_bytes (96 bit) dengan awalan mudah dikenali.
	 */
	public static function generateValue(): string {
		return 'SBTOKO-' . strtoupper( bin2hex( random_bytes( 12 ) ) );
	}

	/**
	 * Syarat nilai barcode baru: minimal 16 karakter aman QR/
	 * ketik manual, campuran huruf+angka, dan cukup beragam
	 * (bukan pengulangan satu pola). Nilai pendek/mudah ditebak
	 * seperti "BC-1" atau kata biasa ditolak.
	 *
	 * @throws \InvalidArgumentException
	 */
	public function validateStrongValue( string $value ): void {
		$value = trim( $value );
		$ok    = strlen( $value ) >= 16
			&& preg_match( '/^[A-Za-z0-9_-]+$/', $value ) === 1
			&& preg_match( '/[A-Za-z]/', $value ) === 1
			&& preg_match( '/[0-9]/', $value ) === 1
			&& count( array_unique( str_split( $value ) ) ) >= 8;
		if ( ! $ok ) {
			throw new \InvalidArgumentException( 'Nilai barcode terlalu lemah/mudah ditebak. Pakai nilai acak yang disediakan sistem (minimal 16 karakter campuran huruf dan angka), jangan kata atau nomor urut biasa.' );
		}
	}

	/**
	 * @return array{name:string, value:string}
	 * @throws \InvalidArgumentException
	 */
	private function validate( string $name, string $value ): array {
		$name  = trim( $name );
		$value = trim( $value );
		if ( $name === '' ) {
			throw new \InvalidArgumentException( 'Nama barcode wajib diisi.' );
		}
		if ( $value === '' ) {
			throw new \InvalidArgumentException( 'Nilai barcode wajib diisi.' );
		}
		return [
			'name'  => $name,
			'value' => $value,
		];
	}

	private function now(): string {
		return function_exists( 'current_time' ) ? SbTime::now() : gmdate( 'Y-m-d H:i:s' );
	}
}
