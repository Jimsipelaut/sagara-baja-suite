<?php
namespace SagaraBaja\Modules\Hr\Repositories;

use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\SafeError;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * EmployeeDocumentRepository
 *
 * CRUD dokumen karyawan (KTP, KK, NPWP, Kontrak Kerja, Lainnya).
 * Berkasnya sendiri disimpan di uploads/sb-employee-docs oleh halaman
 * admin; repository ini hanya menyimpan catatannya dan memvalidasi
 * jenis, judul, ukuran (maks 5 MB), dan tipe berkas. Penghapusan
 * baris juga menghapus berkas fisiknya (dilakukan pemanggil setelah
 * mengambil barisnya) dan mencatat riwayat otomatis.
 */
class EmployeeDocumentRepository {

	public const DOC_TYPES = [ 'KTP', 'KK', 'NPWP', 'Kontrak Kerja', 'Lainnya' ];

	public const ALLOWED_MIMES = [ 'application/pdf', 'image/jpeg', 'image/png' ];

	public const MAX_SIZE = 5 * 1024 * 1024;

	private \wpdb $wpdb;
	private string $table;

	public function __construct( ?\wpdb $wpdb = null ) {
		global $wpdb;
		$this->wpdb  = $wpdb ?? $GLOBALS['wpdb'];
		$this->table = $this->wpdb->prefix . 'sb_employee_documents';
	}

	/**
	 * @param array{doc_type:string, label:string, file_path:string, file_size:int, mime_type:string, uploaded_by?:int} $data
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function create( int $employee_id, array $data ): int {
		if ( $employee_id <= 0 ) {
			throw new \InvalidArgumentException( 'Karyawan tidak ditemukan.' );
		}
		$employee = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT id FROM {$this->wpdb->prefix}sb_employees WHERE id = %d", $employee_id ),
			ARRAY_A
		);
		if ( ! $employee ) {
			throw new \InvalidArgumentException( 'Karyawan tidak ditemukan.' );
		}

		$doc_type  = trim( (string) ( $data['doc_type'] ?? '' ) );
		$label     = trim( (string) ( $data['label'] ?? '' ) );
		$file_path = trim( (string) ( $data['file_path'] ?? '' ) );
		$file_size = (int) ( $data['file_size'] ?? 0 );
		$mime_type = trim( (string) ( $data['mime_type'] ?? '' ) );

		if ( ! in_array( $doc_type, self::DOC_TYPES, true ) ) {
			throw new \InvalidArgumentException( 'Jenis dokumen tidak dikenal.' );
		}
		if ( $label === '' ) {
			throw new \InvalidArgumentException( 'Judul dokumen wajib diisi.' );
		}
		if ( $file_path === '' ) {
			throw new \InvalidArgumentException( 'Berkas dokumen wajib diunggah.' );
		}
		if ( $file_size <= 0 ) {
			throw new \InvalidArgumentException( 'Ukuran berkas tidak valid.' );
		}
		if ( $file_size > self::MAX_SIZE ) {
			throw new \InvalidArgumentException( 'Dokumen maksimal 5 MB.' );
		}
		if ( ! in_array( $mime_type, self::ALLOWED_MIMES, true ) ) {
			throw new \InvalidArgumentException( 'Dokumen harus berupa file pdf, jpg, jpeg, atau png.' );
		}

		$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) );

		$result = $this->wpdb->insert( $this->table, [
			'employee_id' => $employee_id,
			'doc_type'    => $doc_type,
			'label'       => $label,
			'file_path'   => $file_path,
			'file_size'   => $file_size,
			'mime_type'   => $mime_type,
			'uploaded_by' => isset( $data['uploaded_by'] ) && (int) $data['uploaded_by'] > 0 ? (int) $data['uploaded_by'] : null,
			'created_at'  => $now->format( 'Y-m-d H:i:s' ),
		] );

		if ( $result === false ) {
			throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan dokumen karyawan.' );
		}

		$id = (int) $this->wpdb->insert_id;

		( new EmployeeHistoryRepository( $this->wpdb ) )->record(
			$employee_id,
			EmployeeHistoryRepository::EVENT_DOCUMENT_ADDED,
			null,
			$label . ' (' . $doc_type . ')',
			null,
			isset( $data['uploaded_by'] ) ? (int) $data['uploaded_by'] : 0
		);

		DataVersion::bump( 'hr' );
		return $id;
	}

	public function find( int $id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE id = %d", $id ),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Daftar dokumen satu karyawan, terbaru dulu.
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

	/**
	 * Hapus catatan dokumen + catat riwayat. Berkas fisik dihapus
	 * pemanggil (halaman admin) memakai file_path baris yang dikembalikan.
	 *
	 * @return array|null Baris yang dihapus, null bila tidak ditemukan.
	 */
	public function delete( int $id ): ?array {
		$doc = $this->find( $id );
		if ( ! $doc ) {
			return null;
		}

		WriteGuard::mustAffect(
			$this->wpdb->delete( $this->table, [ 'id' => $id ] ),
			$this->wpdb,
			'Gagal menghapus dokumen karyawan'
		);

		( new EmployeeHistoryRepository( $this->wpdb ) )->record(
			(int) $doc['employee_id'],
			EmployeeHistoryRepository::EVENT_DOCUMENT_REMOVED,
			(string) $doc['label'] . ' (' . (string) $doc['doc_type'] . ')',
			null
		);

		DataVersion::bump( 'hr' );
		return $doc;
	}
}
