<?php
namespace SagaraBaja\Modules\Sales\Repositories;

use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\SafeError;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * SupplierRepository
 *
 * CRUD master supplier. Pola identik dengan CustomerRepository.
 * Tidak menyentuh tabel lain.
 */
class SupplierRepository {

	private \wpdb $wpdb;
	private string $table;

	public function __construct( \wpdb $wpdb ) {
		$this->wpdb  = $wpdb;
		$this->table = $wpdb->prefix . 'sb_suppliers';
	}

	/**
	 * @param array{code:string, name:string, phone?:string, address?:string, notes?:string} $data
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function create( array $data ): int {
		$code = trim( $data['code'] ?? '' );
		$name = trim( $data['name'] ?? '' );

		if ( $code === '' ) {
			throw new \InvalidArgumentException( 'Kode supplier wajib diisi.' );
		}
		if ( $name === '' ) {
			throw new \InvalidArgumentException( 'Nama supplier wajib diisi.' );
		}

		$existing = $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT id FROM {$this->table} WHERE code = %s LIMIT 1", $code )
		);
		if ( $existing ) {
			throw new \InvalidArgumentException( "Kode supplier '{$code}' sudah digunakan." );
		}

		$result = $this->wpdb->insert( $this->table, [
			'code'    => $code,
			'name'    => $name,
			'phone'   => $data['phone']   ?? null,
			'address' => $data['address'] ?? null,
			'notes'   => $data['notes']   ?? null,
		] );

		if ( $result === false ) {
			throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan supplier.' );
		}

		// 0.17.21 (RENDAH audit 8 Des): tangkap insert_id SEBELUM
		// ChangeLog/DataVersion menulis — penulisan itu menimpa
		// insert_id sehingga ID yang dikembalikan bisa salah.
		$new_id = (int) $this->wpdb->insert_id;
		ChangeLog::note( 'purchasing', "Supplier baru ditambahkan: {$name}." );
		DataVersion::bump( 'purchasing' );
		return $new_id;
	}

	public function find( int $id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE id = %d", $id ),
			ARRAY_A
		);
		return $row ?: null;
	}

	public function findByCode( string $code ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE code = %s", $code ),
			ARRAY_A
		);
		return $row ?: null;
	}

	public function list( string $search = '', int $limit = 50, int $offset = 0 ): array {
		if ( $search !== '' ) {
			$like = '%' . $this->wpdb->esc_like( $search ) . '%';
			return (array) $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT * FROM {$this->table}
					 WHERE is_active = 1 AND (name LIKE %s OR code LIKE %s)
					 ORDER BY name ASC LIMIT %d OFFSET %d",
					$like, $like, $limit, $offset
				),
				ARRAY_A
			);
		}
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE is_active = 1 ORDER BY name ASC LIMIT %d OFFSET %d",
				$limit, $offset
			),
			ARRAY_A
		);
	}

	public function update( int $id, array $data ): int {
		$name = trim( $data['name'] ?? '' );
		if ( $name === '' ) {
			throw new \InvalidArgumentException( 'Nama supplier wajib diisi.' );
		}

		$payload = [ 'name' => $name ];
		if ( isset( $data['phone'] ) )     $payload['phone']     = $data['phone'];
		if ( isset( $data['address'] ) )   $payload['address']   = $data['address'];
		if ( isset( $data['notes'] ) )     $payload['notes']     = $data['notes'];
		if ( isset( $data['is_active'] ) ) $payload['is_active'] = (int) $data['is_active'];

		// Tulis dulu, bump sesudahnya berhasil (sebelumnya bump
		// mendahului update).
		$result = WriteGuard::mustSucceed(
			$this->wpdb->update( $this->table, $payload, [ 'id' => $id ] ),
			$this->wpdb,
			'Gagal mengubah supplier'
		);
		if ( $result > 0 ) {
			ChangeLog::note( 'purchasing', "Data supplier {$name} diubah." );
			DataVersion::bump( 'purchasing' );
		}
		return $result;
	}

	public function deactivate( int $id ): void {
		$current = $this->find( $id );
		$result = WriteGuard::mustSucceed(
			$this->wpdb->update( $this->table, [ 'is_active' => 0 ], [ 'id' => $id ] ),
			$this->wpdb,
			'Gagal menonaktifkan supplier'
		);
		if ( $result > 0 ) {
			ChangeLog::note( 'purchasing', 'Supplier ' . (string) ( $current['name'] ?? "#{$id}" ) . ' dinonaktifkan.' );
			DataVersion::bump( 'purchasing' );
		}
	}
}
