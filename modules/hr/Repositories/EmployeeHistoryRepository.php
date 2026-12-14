<?php
namespace SagaraBaja\Modules\Hr\Repositories;

use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\SafeError;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * EmployeeHistoryRepository
 *
 * Jejak perubahan per karyawan (append-only: tidak ada update/delete).
 * Dipakai EmployeeRepository dan EmployeeDocumentRepository untuk
 * mencatat otomatis: karyawan ditambah, jabatan/gaji pokok/status
 * diubah, dokumen diunggah/dihapus.
 */
class EmployeeHistoryRepository {

	public const EVENT_CREATED          = 'karyawan_ditambah';
	public const EVENT_POSITION_CHANGED = 'jabatan_diubah';
	public const EVENT_SALARY_CHANGED  = 'gaji_pokok_diubah';
	public const EVENT_STATUS_CHANGED  = 'status_diubah';
	public const EVENT_DOCUMENT_ADDED  = 'dokumen_diupload';
	public const EVENT_DOCUMENT_REMOVED = 'dokumen_dihapus';
	// SEDANG Tema 3 (0.17.31): tautan akun login diubah — jejak
	// ini yang menutup bypass gaji sendiri lewat unlink/relink.
	public const EVENT_ACCOUNT_LINK_CHANGED = 'akun_login_diubah';

	public const EVENTS = [
		self::EVENT_CREATED,
		self::EVENT_POSITION_CHANGED,
		self::EVENT_SALARY_CHANGED,
		self::EVENT_STATUS_CHANGED,
		self::EVENT_DOCUMENT_ADDED,
		self::EVENT_DOCUMENT_REMOVED,
		self::EVENT_ACCOUNT_LINK_CHANGED,
	];

	private \wpdb $wpdb;
	private string $table;

	public function __construct( ?\wpdb $wpdb = null ) {
		global $wpdb;
		$this->wpdb  = $wpdb ?? $GLOBALS['wpdb'];
		$this->table = $this->wpdb->prefix . 'sb_employee_history';
	}

	/**
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function record( int $employee_id, string $event, ?string $old_value = null, ?string $new_value = null, ?string $note = null, int $changed_by = 0 ): int {
		if ( $employee_id <= 0 ) {
			throw new \InvalidArgumentException( 'Karyawan tidak ditemukan.' );
		}
		if ( ! in_array( $event, self::EVENTS, true ) ) {
			throw new \InvalidArgumentException( "Jenis riwayat '{$event}' tidak dikenal." );
		}

		$employee = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT id FROM {$this->wpdb->prefix}sb_employees WHERE id = %d", $employee_id ),
			ARRAY_A
		);
		if ( ! $employee ) {
			throw new \InvalidArgumentException( 'Karyawan tidak ditemukan.' );
		}

		$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) );

		$result = $this->wpdb->insert( $this->table, [
			'employee_id' => $employee_id,
			'event'       => $event,
			'old_value'   => $old_value,
			'new_value'   => $new_value,
			'note'        => $note !== null && trim( $note ) !== '' ? trim( $note ) : null,
			'changed_by'  => $changed_by > 0 ? $changed_by : null,
			'created_at'  => $now->format( 'Y-m-d H:i:s' ),
		] );

		if ( $result === false ) {
			throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan riwayat karyawan.' );
		}

		// 0.17.21 (RENDAH): insert_id ditangkap sebelum bump
		// DataVersion menulis option yang menimpanya.
		$new_id = (int) $this->wpdb->insert_id;
		DataVersion::bump( 'hr' );
		return $new_id;
	}

	public function find( int $id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE id = %d", $id ),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Timeline satu karyawan, terbaru dulu.
	 *
	 * @return array[]
	 */
	public function listByEmployee( int $employee_id, int $limit = 50 ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE employee_id = %d ORDER BY created_at DESC, id DESC LIMIT %d",
				$employee_id, $limit
			),
			ARRAY_A
		);
	}

	public static function eventLabel( string $event ): string {
		return match ( $event ) {
			self::EVENT_CREATED          => 'Karyawan ditambah',
			self::EVENT_POSITION_CHANGED => 'Jabatan diubah',
			self::EVENT_SALARY_CHANGED  => 'Gaji pokok diubah',
			self::EVENT_STATUS_CHANGED  => 'Status diubah',
			self::EVENT_DOCUMENT_ADDED  => 'Dokumen diunggah',
			self::EVENT_DOCUMENT_REMOVED => 'Dokumen dihapus',
			self::EVENT_ACCOUNT_LINK_CHANGED => 'Akun login diubah',
			default                      => $event,
		};
	}
}
