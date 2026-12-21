<?php
namespace SagaraBaja\Modules\Attendance\Services;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\SafeError;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * EmployeeQrService (0.17.53)
 *
 * QR unik per karyawan (sb_employees.qr_code, Migration_038).
 * Dibuat OTOMATIS saat karyawan ditambahkan
 * (EmployeeRepository::create) dan untuk karyawan lama saat
 * pertama dibutuhkan (ensureForEmployee — backfill aman).
 * Admin men-scan QR ini untuk catat masuk/pulang
 * (ScanService::adminScanQr); admin tidak membuat barcode
 * manual lagi. Barcode titik lokasi lama tetap ada untuk
 * alur scan mandiri karyawan.
 *
 * Regenerasi (Owner/Admin) mengganti kode — kode lama langsung
 * mati karena pencarian selalu ke kolom qr_code terkini.
 */
class EmployeeQrService {

	private \wpdb $wpdb;
	private string $table;

	public function __construct( ?\wpdb $wpdb = null ) {
		$this->wpdb  = $wpdb ?? $GLOBALS['wpdb'];
		$this->table = $this->wpdb->prefix . 'sb_employees';
	}

	public static function newCode(): string {
		return 'SBQR-' . strtoupper( bin2hex( random_bytes( 10 ) ) );
	}

	/**
	 * Kode QR karyawan; dibuatkan bila belum punya.
	 */
	public function ensureForEmployee( int $employeeId ): string {
		$employee = $this->findEmployee( $employeeId );
		if ( ! $employee ) {
			throw new \InvalidArgumentException( 'Karyawan tidak ditemukan.' );
		}
		$existing = trim( (string) ( $employee['qr_code'] ?? '' ) );
		if ( $existing !== '' ) {
			return $existing;
		}
		return $this->assignNewCode( $employeeId );
	}

	/**
	 * Ganti kode QR (bila kartu bocor/hilang). Kode lama mati.
	 */
	public function regenerate( int $employeeId ): string {
		if ( ! $this->findEmployee( $employeeId ) ) {
			throw new \InvalidArgumentException( 'Karyawan tidak ditemukan.' );
		}
		$code = $this->assignNewCode( $employeeId );
		ChangeLog::note( 'hr', 'Kode QR absensi karyawan dibuat ulang.' );
		DataVersion::bump( 'hr' );
		return $code;
	}

	public function findEmployeeByCode( string $code ): ?array {
		$code = trim( $code );
		if ( $code === '' ) {
			return null;
		}
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE qr_code = %s", $code ),
			ARRAY_A
		);
		return $row ?: null;
	}

	private function assignNewCode( int $employeeId ): string {
		for ( $try = 0; $try < 5; $try++ ) {
			$code = self::newCode();
			if ( $this->findEmployeeByCode( $code ) ) {
				continue;
			}
			$result = $this->wpdb->update( $this->table, [ 'qr_code' => $code ], [ 'id' => $employeeId ] );
			if ( $result === false ) {
				throw SafeError::dbException( $this->wpdb, 'Gagal membuat kode QR karyawan.' );
			}
			return $code;
		}
		throw new \RuntimeException( 'Gagal membuat kode QR unik, coba lagi.' );
	}

	private function findEmployee( int $employeeId ): ?array {
		if ( $employeeId <= 0 ) {
			return null;
		}
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE id = %d", $employeeId ),
			ARRAY_A
		);
		return $row ?: null;
	}
}
