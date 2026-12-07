<?php
namespace SagaraBaja\Modules\Hr\Repositories;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * PositionRepository
 *
 * CRUD master jabatan (sb_positions, 0.17.7). Satu-satunya penulis
 * ke tabel sb_positions; modul lain memakai repository ini.
 *
 * Nama jabatan unik tanpa memperhatikan huruf besar/kecil; slug
 * jabatan ('sb_' + slug nama) juga unik. Slug tidak pernah berubah
 * setelah jabatan dibuat — yang berubah hanya nama tampil dan
 * peran yang ditautkan (role_key).
 */
class PositionRepository {
	private \wpdb $wpdb;
	private string $table;

	public function __construct( ?\wpdb $wpdb = null ) {
		global $wpdb;

		$this->wpdb  = $wpdb ?? $GLOBALS['wpdb'];
		$this->table = $this->wpdb->prefix . 'sb_positions';
	}

	/**
	 * Slug jabatan dari nama: 'sb_' + slug nama. Dipakai migrasi
	 * dan halaman Jabatan agar rumusnya satu tempat.
	 */
	public static function build_slug( string $name ): string {
		return 'sb_' . sanitize_title( trim( $name ) );
	}

	/**
	 * @return array<int, array> Semua jabatan, urut nama.
	 */
	public function list(): array {
		return (array) $this->wpdb->get_results(
			"SELECT * FROM {$this->table} ORDER BY name ASC",
			ARRAY_A
		);
	}

	public function find_by_id( int $id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE id = %d", $id ),
			ARRAY_A
		);

		return $row ?: null;
	}

	public function find_by_slug( string $slug ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE slug = %s", $slug ),
			ARRAY_A
		);

		return $row ?: null;
	}

	public function find_by_name( string $name ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE name = %s", trim( $name ) ),
			ARRAY_A
		);

		return $row ?: null;
	}

	/**
	 * @throws \InvalidArgumentException Nama kosong / duplikat (tanpa
	 * memperhatikan huruf besar/kecil) / slug sudah dipakai.
	 * @throws \RuntimeException Gagal menyimpan.
	 */
	public function create( string $name, ?string $role_key, bool $is_builtin = false ): int {
		$name = trim( $name );

		if ( $name === '' ) {
			throw new \InvalidArgumentException( 'Nama jabatan wajib diisi.' );
		}

		$this->assert_name_available( $name, 0 );

		$slug = self::build_slug( $name );

		if ( $this->find_by_slug( $slug ) ) {
			throw new \InvalidArgumentException( "Slug jabatan '{$slug}' sudah digunakan." );
		}

		$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) );

		$result = $this->wpdb->insert( $this->table, [
			'name'       => $name,
			'slug'       => $slug,
			'role_key'   => $role_key !== null && trim( $role_key ) !== '' ? trim( $role_key ) : null,
			'is_builtin' => $is_builtin ? 1 : 0,
			'created_at' => $now->format( 'Y-m-d H:i:s' ),
			'updated_at' => $now->format( 'Y-m-d H:i:s' ),
		] );

		if ( $result === false ) {
			throw new \RuntimeException( 'Gagal menyimpan jabatan: ' . $this->wpdb->last_error );
		}

		return (int) $this->wpdb->insert_id;
	}

	/**
	 * Ubah nama tampil + peran tertaut. Slug tidak berubah.
	 *
	 * @throws \InvalidArgumentException Jabatan tidak ada / nama
	 * kosong / nama duplikat milik jabatan lain.
	 */
	public function update( int $id, string $name, ?string $role_key ): int {
		$current = $this->find_by_id( $id );

		if ( ! $current ) {
			throw new \InvalidArgumentException( 'Jabatan tidak ditemukan.' );
		}

		$name = trim( $name );

		if ( $name === '' ) {
			throw new \InvalidArgumentException( 'Nama jabatan wajib diisi.' );
		}

		$this->assert_name_available( $name, $id );

		$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) );

		return (int) $this->wpdb->update(
			$this->table,
			[
				'name'       => $name,
				'role_key'   => $role_key !== null && trim( $role_key ) !== '' ? trim( $role_key ) : null,
				'updated_at' => $now->format( 'Y-m-d H:i:s' ),
			],
			[ 'id' => $id ]
		);
	}

	/**
	 * @throws \InvalidArgumentException Jabatan tidak ada.
	 */
	public function delete( int $id ): bool {
		if ( ! $this->find_by_id( $id ) ) {
			throw new \InvalidArgumentException( 'Jabatan tidak ditemukan.' );
		}

		return (bool) $this->wpdb->delete( $this->table, [ 'id' => $id ] );
	}

	/**
	 * Apakah ada karyawan yang jabatannya persis nama ini.
	 */
	public function is_used_by_employee( string $name ): bool {
		$employees_table = $this->wpdb->prefix . 'sb_employees';

		$count = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM {$employees_table} WHERE position = %s",
				trim( $name )
			)
		);

		return $count > 0;
	}

	/**
	 * Apakah ada akun WordPress yang memegang peran ini.
	 */
	public function is_used_by_account( ?string $role_key ): bool {
		if ( $role_key === null || trim( $role_key ) === '' || ! function_exists( 'get_users' ) ) {
			return false;
		}

		$users = get_users( [ 'role' => trim( $role_key ), 'number' => 1 ] );

		return is_array( $users ) && count( $users ) > 0;
	}

	/**
	 * Tolak bila nama (tanpa memperhatikan huruf besar/kecil) sudah
	 * dipakai jabatan lain selain $ignore_id.
	 */
	private function assert_name_available( string $name, int $ignore_id ): void {
		foreach ( $this->list() as $row ) {
			if ( (int) ( $row['id'] ?? 0 ) === $ignore_id ) {
				continue;
			}

			if ( strtolower( (string) ( $row['name'] ?? '' ) ) === strtolower( $name ) ) {
				throw new \InvalidArgumentException( "Nama jabatan '{$name}' sudah digunakan." );
			}
		}
	}
}
