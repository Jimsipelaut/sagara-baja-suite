<?php
namespace SagaraBaja\Modules\Hr\Repositories;
use SagaraBaja\Core\Helpers\SafeError;

use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;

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
 *
 * sb_employees.position adalah teks nama jabatan (bukan FK), jadi
 * rename jabatan WAJIB memperbarui teks itu di semua karyawan
 * pemakai dalam transaksi yang sama (update() di bawah) — kalau
 * tidak, karyawan yatim dari master, bagan organisasi terbelah
 * dua kelompok, dan deteksi Driver (teks persis 'driver') putus.
 * Referensi ID (position_id) sengaja TIDAK dipakai: migrasi data
 * existing + semua pembaca teks jabatan jauh lebih berisiko
 * daripada propagasi rename atomik ini. Hapus jabatan yang masih
 * dipakai karyawan ditolak di sini (bukan hanya di halaman
 * admin) supaya tidak ada jalur yang mengyatimkan karyawan.
 */
class PositionRepository {
	private \wpdb $wpdb;
	private string $table;

	public function __construct( ?\wpdb $wpdb = null ) {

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
			throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan jabatan.' );
		}

		$id = (int) $this->wpdb->insert_id;
		ChangeLog::note( 'hr', "Jabatan '{$name}' ditambahkan." );
		DataVersion::bump( 'hr' );
		return $id;
	}

	/**
	 * Ubah nama tampil + peran tertaut. Slug tidak berubah.
	 * Rename memperbarui position semua karyawan pemakai nama
	 * lama (termasuk varian huruf/spasi dan karyawan nonaktif)
	 * dalam transaksi yang sama: master dan karyawan berubah
	 * bersama atau tidak sama sekali, sehingga bagan tidak
	 * terbelah dan deteksi Driver mengikuti nama baru.
	 *
	 * @throws \InvalidArgumentException Jabatan tidak ada / nama
	 * kosong / nama duplikat milik jabatan lain.
	 * @throws \RuntimeException Gagal menyimpan (transaksi batal).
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

		$now      = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) );
		$old_name = (string) ( $current['name'] ?? '' );

		Transaction::begin( $this->wpdb );
		try {
			$affected = WriteGuard::mustSucceed(
				$this->wpdb->update(
					$this->table,
					[
						'name'       => $name,
						'role_key'   => $role_key !== null && trim( $role_key ) !== '' ? trim( $role_key ) : null,
						'updated_at' => $now->format( 'Y-m-d H:i:s' ),
					],
					[ 'id' => $id ]
				),
				$this->wpdb,
				'Gagal menyimpan jabatan'
			);

			if ( $old_name !== $name ) {
				( new EmployeeRepository( $this->wpdb ) )->renamePosition( $old_name, $name );
			}

			if ( $affected > 0 ) {
				ChangeLog::note( 'hr', "Jabatan '{$name}' diubah." );
				DataVersion::bump( 'hr' );
			}
			Transaction::commit( $this->wpdb );
			return $affected;
		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	/**
	 * Hapus jabatan. Ditolak bila masih dipakai karyawan mana pun
	 * (aktif/nonaktif, varian huruf/spasi dihitung) — menghapusnya
	 * akan mengyatimkan teks position karyawan itu dari master.
	 * Pindahkan dulu jabatan karyawan tersebut, baru hapus.
	 *
	 * @throws \InvalidArgumentException Jabatan tidak ada / masih dipakai.
	 */
	public function delete( int $id ): bool {
		$current = $this->find_by_id( $id );
		if ( ! $current ) {
			throw new \InvalidArgumentException( 'Jabatan tidak ditemukan.' );
		}

		$name = (string) ( $current['name'] ?? '' );
		if ( $this->is_used_by_employee( $name ) ) {
			throw new \InvalidArgumentException( "Jabatan '{$name}' masih dipakai oleh karyawan, jadi tidak dapat dihapus." );
		}

		$deleted = (bool) $this->wpdb->delete( $this->table, [ 'id' => $id ] );
		if ( $deleted ) {
			ChangeLog::note( 'hr', "Jabatan '{$name}' dihapus." );
			DataVersion::bump( 'hr' );
		}
		return $deleted;
	}

	/**
	 * Apakah ada karyawan (aktif maupun nonaktif) yang jabatannya
	 * nama ini — pencocokan mengabaikan huruf besar/kecil dan
	 * spasi tepi, sama seperti propagasi rename dan deteksi
	 * Driver, supaya varian ' mandor ' tidak lolos sebagai
	 * "tidak dipakai".
	 */
	public function is_used_by_employee( string $name ): bool {
		$key = strtolower( trim( $name ) );
		if ( $key === '' ) {
			return false;
		}
		foreach ( ( new EmployeeRepository( $this->wpdb ) )->listAll( 0 ) as $employee ) {
			if ( strtolower( trim( (string) ( $employee['position'] ?? '' ) ) ) === $key ) {
				return true;
			}
		}
		return false;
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
