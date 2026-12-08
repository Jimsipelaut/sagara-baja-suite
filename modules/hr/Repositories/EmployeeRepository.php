<?php
namespace SagaraBaja\Modules\Hr\Repositories;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;

use SagaraBaja\Core\Document\NumberingService;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * EmployeeRepository
 *
 * CRUD master karyawan. Pola identik dengan SupplierRepository.
 * Tidak menyentuh tabel lain.
 *
 * Perubahan tercatat otomatis di sb_employee_history: tambah karyawan,
 * jabatan/gaji pokok diubah, dan nonaktifkan (lihat
 * EmployeeHistoryRepository).
 */
class EmployeeRepository {

	private \wpdb $wpdb;
	private string $table;

	public function __construct( ?\wpdb $wpdb = null ) {
		$this->wpdb  = $wpdb ?? $GLOBALS['wpdb'];
		$this->table = $this->wpdb->prefix . 'sb_employees';
	}

	/**
	 * @param array{employee_code?:string, name:string, position:string, birth_place?:string|null, birth_date?:string|null, gender?:string|null, religion?:string|null, address?:string|null, nik?:string|null, phone?:string|null, base_salary?:int, user_id?:int|null} $data
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function create( array $data ): int {
		$name     = trim( $data['name'] ?? '' );
		$position = trim( $data['position'] ?? '' );
		$code     = trim( $data['employee_code'] ?? '' );
		$nik      = $this->normalize_nik( $data['nik'] ?? null );
		$birth    = $this->normalize_birth_date( $data['birth_date'] ?? null );
		$gender   = $this->normalize_gender( $data['gender'] ?? null );
		$base_salary = $this->normalize_base_salary( $data['base_salary'] ?? null );
		$user_id  = $this->normalize_user_id( $data['user_id'] ?? null );

		if ( $name === '' ) {
			throw new \InvalidArgumentException( 'Nama karyawan wajib diisi.' );
		}
		if ( $position === '' ) {
			throw new \InvalidArgumentException( 'Jabatan karyawan wajib diisi.' );
		}
		if ( $code !== '' ) {
			$existing = $this->findByCode( $code );
			if ( $existing ) {
				throw new \InvalidArgumentException( "Kode karyawan '{$code}' sudah digunakan." );
			}
		}
		if ( $nik !== null ) {
			$this->validate_nik( $nik );
			$existing = $this->findByNik( $nik );
			if ( $existing ) {
				throw new \InvalidArgumentException( 'NIK sudah terdaftar untuk karyawan lain.' );
			}
		}

		// Satu akun login hanya untuk satu karyawan (dipakai halaman
		// Scan Absensi front-end untuk mengenali pegawai yang login).
		if ( $user_id !== null ) {
			$existing = $this->findByUserId( $user_id );
			if ( $existing ) {
				throw new \InvalidArgumentException( 'Akun login sudah ditautkan ke karyawan lain.' );
			}
		}

		if ( $code === '' ) {
			$numbering = new NumberingService( $this->wpdb );
			$code      = $numbering->generate( 'employee' );
		}

		$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) );

		$result = $this->wpdb->insert( $this->table, [
			'employee_code' => $code,
			'name'          => $name,
			'position'      => $position,
			'birth_place'   => isset( $data['birth_place'] ) && trim( (string) $data['birth_place'] ) !== '' ? trim( (string) $data['birth_place'] ) : null,
			'birth_date'    => $birth,
			'gender'        => $gender,
			'religion'      => isset( $data['religion'] ) && trim( (string) $data['religion'] ) !== '' ? trim( (string) $data['religion'] ) : null,
			'address'       => isset( $data['address'] ) && trim( (string) $data['address'] ) !== '' ? trim( (string) $data['address'] ) : null,
			'nik'           => $nik,
			'phone'         => isset( $data['phone'] ) && trim( (string) $data['phone'] ) !== '' ? trim( (string) $data['phone'] ) : null,
			'base_salary'   => $base_salary,
			'user_id'       => $user_id,
			'is_active'     => 1,
			'created_at'    => $now->format( 'Y-m-d H:i:s' ),
			'updated_at'    => $now->format( 'Y-m-d H:i:s' ),
		] );

		if ( $result === false ) {
			throw new \RuntimeException( 'Gagal menyimpan karyawan: ' . $this->wpdb->last_error );
		}

		$id = (int) $this->wpdb->insert_id;

		( new EmployeeHistoryRepository( $this->wpdb ) )->record(
			$id,
			EmployeeHistoryRepository::EVENT_CREATED,
			null,
			$code,
			null,
			$this->current_user_id()
		);

		ChangeLog::note( 'hr', "Karyawan baru ditambahkan: {$name}." );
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

	public function findByCode( string $code ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE employee_code = %s", $code ),
			ARRAY_A
		);
		return $row ?: null;
	}

	public function findByNik( string $nik ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE nik = %s", $nik ),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Karyawan yang tertaut ke satu akun login WordPress, atau null
	 * bila akun belum ditautkan. Dipakai halaman Scan Absensi
	 * front-end untuk mengenali pegawai yang sedang login.
	 */
	public function findByUserId( int $user_id ): ?array {
		if ( $user_id <= 0 ) {
			return null;
		}
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE user_id = %d", $user_id ),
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
					 WHERE is_active = 1 AND (name LIKE %s OR employee_code LIKE %s)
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

	/**
	 * Karyawan aktif yang jabatannya Driver — untuk pemilih driver di
	 * form surat jalan (0.17.3, Fase C; 0.17.5: jabatan supir bernama
	 * "Driver" saja — keputusan user 6 Des 2026).
	 *
	 * Jabatan di sb_employees adalah teks bebas (bukan enum), jadi
	 * yang dihitung "Driver" adalah nilai jabatan yang setelah
	 * dirapikan (trim + huruf kecil) persis 'driver' — "Driver",
	 * "DRIVER", " driver " lolos; "Supir", "Sopir", "Supir Truk"
	 * atau "Kenek" tidak.
	 * Penyaringan dilakukan di PHP di atas list() agar tidak
	 * bergantung pada fungsi SQL di semua lapisan.
	 *
	 * @return array Baris karyawan driver aktif, urut nama.
	 */
	public function listDrivers(): array {
		$rows = $this->list( '', 500, 0 );
		$drivers = array_values( array_filter( $rows, static function ( array $row ): bool {
			if ( (int) ( $row['is_active'] ?? 1 ) !== 1 ) {
				return false;
			}
			return strtolower( trim( (string) ( $row['position'] ?? '' ) ) ) === 'driver';
		} ) );
		usort( $drivers, static fn ( array $a, array $b ) => strcmp( (string) ( $a['name'] ?? '' ), (string) ( $b['name'] ?? '' ) ) );
		return $drivers;
	}

	public function update( int $id, array $data ): int {
		$current = $this->find( $id );

		if ( isset( $data['employee_code'] ) && trim( (string) $data['employee_code'] ) !== '' ) {
			if ( $current && trim( (string) $data['employee_code'] ) !== (string) ( $current['employee_code'] ?? '' ) ) {
				throw new \InvalidArgumentException( 'Kode karyawan tidak dapat diubah.' );
			}
		}

		$payload = [];

		if ( isset( $data['name'] ) ) {
			$name = trim( (string) $data['name'] );
			if ( $name === '' ) {
				throw new \InvalidArgumentException( 'Nama karyawan wajib diisi.' );
			}
			$payload['name'] = $name;
		}
		if ( isset( $data['position'] ) ) {
			$position = trim( (string) $data['position'] );
			if ( $position === '' ) {
				throw new \InvalidArgumentException( 'Jabatan karyawan wajib diisi.' );
			}
			$payload['position'] = $position;
		}
		if ( array_key_exists( 'nik', $data ) ) {
			$nik = $this->normalize_nik( $data['nik'] );
			if ( $nik !== null ) {
				$this->validate_nik( $nik );
				$existing = $this->findByNik( $nik );
				if ( $existing && (int) $existing['id'] !== $id ) {
					throw new \InvalidArgumentException( 'NIK sudah terdaftar untuk karyawan lain.' );
				}
			}
			$payload['nik'] = $nik;
		}
		if ( array_key_exists( 'birth_date', $data ) ) {
			$payload['birth_date'] = $this->normalize_birth_date( $data['birth_date'] );
		}
		if ( array_key_exists( 'gender', $data ) ) {
			$payload['gender'] = $this->normalize_gender( $data['gender'] );
		}
		if ( isset( $data['birth_place'] ) ) {
			$payload['birth_place'] = trim( (string) $data['birth_place'] ) !== '' ? trim( (string) $data['birth_place'] ) : null;
		}
		if ( isset( $data['religion'] ) ) {
			$payload['religion'] = trim( (string) $data['religion'] ) !== '' ? trim( (string) $data['religion'] ) : null;
		}
		if ( isset( $data['address'] ) ) {
			$payload['address'] = trim( (string) $data['address'] ) !== '' ? trim( (string) $data['address'] ) : null;
		}
		if ( isset( $data['phone'] ) ) {
			$payload['phone'] = trim( (string) $data['phone'] ) !== '' ? trim( (string) $data['phone'] ) : null;
		}
		if ( array_key_exists( 'base_salary', $data ) ) {
			$payload['base_salary'] = $this->normalize_base_salary( $data['base_salary'] );
		}
		if ( array_key_exists( 'user_id', $data ) ) {
			$user_id = $this->normalize_user_id( $data['user_id'] );
			if ( $user_id !== null ) {
				$existing = $this->findByUserId( $user_id );
				if ( $existing && (int) $existing['id'] !== $id ) {
					throw new \InvalidArgumentException( 'Akun login sudah ditautkan ke karyawan lain.' );
				}
			}
			// null = lepas tautan akun login dari karyawan ini.
			$payload['user_id'] = $user_id;
		}
		if ( isset( $data['is_active'] ) ) {
			$payload['is_active'] = (int) $data['is_active'];
		}

		$now                   = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) );
		$payload['updated_at'] = $now->format( 'Y-m-d H:i:s' );

		// Perubahan yang dilacak riwayat: jabatan dan gaji pokok saja.
		$changes = [];
		if ( $current && isset( $payload['position'] ) && (string) $payload['position'] !== (string) ( $current['position'] ?? '' ) ) {
			$changes['position'] = [ (string) ( $current['position'] ?? '' ), (string) $payload['position'] ];
		}
		if ( $current && isset( $payload['base_salary'] ) && (int) $payload['base_salary'] !== (int) ( $current['base_salary'] ?? 0 ) ) {
			$changes['base_salary'] = [ (string) (int) ( $current['base_salary'] ?? 0 ), (string) (int) $payload['base_salary'] ];
		}

		// 0.17.14 (T10): kegagalan tulis tidak boleh senyap — tanpa
		// ini update yang gagal SQL tetap mengirim notifikasi
		// "berhasil" (skema tertinggal adalah pemicu khasnya).
		// false = error SQL; 0 = tidak ada baris berubah (bukan error).
		$result = $this->wpdb->update( $this->table, $payload, [ 'id' => $id ] );
		if ( $result === false ) {
			throw new \RuntimeException( 'Gagal mengubah data karyawan: ' . ( $this->wpdb->last_error ?? '' ) );
		}
		$affected = (int) $result;

		if ( $affected > 0 && $changes !== [] ) {
			$history = new EmployeeHistoryRepository( $this->wpdb );
			$by      = $this->current_user_id();
			if ( isset( $changes['position'] ) ) {
				$history->record( $id, EmployeeHistoryRepository::EVENT_POSITION_CHANGED, $changes['position'][0], $changes['position'][1], null, $by );
			}
			if ( isset( $changes['base_salary'] ) ) {
				$history->record( $id, EmployeeHistoryRepository::EVENT_SALARY_CHANGED, $changes['base_salary'][0], $changes['base_salary'][1], null, $by );
			}
		}

		ChangeLog::note( 'hr', 'Data karyawan ' . (string) ( $payload['name'] ?? $current['name'] ?? "#{$id}" ) . ' diubah.' );
		DataVersion::bump( 'hr' );
		return $affected;
	}

	public function deactivate( int $id ): void {
		$current = $this->find( $id );
		$this->wpdb->update( $this->table, [ 'is_active' => 0 ], [ 'id' => $id ] );
		if ( $current && (int) ( $current['is_active'] ?? 1 ) === 1 ) {
			( new EmployeeHistoryRepository( $this->wpdb ) )->record(
				$id,
				EmployeeHistoryRepository::EVENT_STATUS_CHANGED,
				'Aktif',
				'Nonaktif',
				null,
				$this->current_user_id()
			);
		}
		ChangeLog::note( 'hr', 'Karyawan ' . (string) ( $current['name'] ?? "#{$id}" ) . ' dinonaktifkan.' );
		DataVersion::bump( 'hr' );
	}

	private function current_user_id(): int {
		return function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	}

	private function normalize_base_salary( mixed $value ): int {
		if ( $value === null ) {
			return 0;
		}
		if ( ! is_int( $value ) && ! ( is_string( $value ) && preg_match( '/^-?\d+$/', trim( (string) $value ) ) ) ) {
			throw new \InvalidArgumentException( 'Gaji pokok harus bilangan bulat.' );
		}
		$salary = (int) $value;
		if ( $salary < 0 ) {
			throw new \InvalidArgumentException( 'Gaji pokok tidak boleh negatif.' );
		}
		return $salary;
	}

	private function normalize_nik( mixed $nik ): ?string {
		if ( $nik === null ) {
			return null;
		}
		$nik = trim( (string) $nik );
		return $nik === '' ? null : $nik;
	}

	/**
	 * ID akun WordPress yang ditautkan: null bila tidak ditautkan
	 * (0 / string kosong dari formulir berarti lepas tautan).
	 */
	private function normalize_user_id( mixed $value ): ?int {
		if ( $value === null || $value === '' ) {
			return null;
		}
		if ( ! is_int( $value ) && ! ( is_string( $value ) && preg_match( '/^\d+$/', trim( (string) $value ) ) ) ) {
			throw new \InvalidArgumentException( 'Akun login tidak valid.' );
		}
		$id = (int) $value;
		return $id > 0 ? $id : null;
	}

	private function validate_nik( string $nik ): void {
		if ( ! preg_match( '/^[0-9]{16}$/', $nik ) ) {
			throw new \InvalidArgumentException( 'NIK harus 16 digit angka.' );
		}
	}

	private function normalize_birth_date( mixed $value ): ?string {
		if ( $value === null ) {
			return null;
		}
		$value = trim( (string) $value );
		if ( $value === '' ) {
			throw new \InvalidArgumentException( 'Tanggal lahir tidak valid. Gunakan format YYYY-MM-DD.' );
		}
		$date = \DateTimeImmutable::createFromFormat( 'Y-m-d', $value, new \DateTimeZone( 'Asia/Jakarta' ) );
		if ( $date === false ) {
			throw new \InvalidArgumentException( 'Tanggal lahir tidak valid. Gunakan format YYYY-MM-DD.' );
		}
		$date = $date->setTime( 0, 0, 0 );
		if ( $date->format( 'Y-m-d' ) !== $value ) {
			throw new \InvalidArgumentException( 'Tanggal lahir tidak valid. Gunakan format YYYY-MM-DD.' );
		}
		return $date->format( 'Y-m-d' );
	}

	private function normalize_gender( mixed $gender ): ?string {
		if ( $gender === null ) {
			return null;
		}
		$gender = trim( (string) $gender );
		if ( $gender === '' ) {
			return null;
		}
		if ( $gender !== 'L' && $gender !== 'P' ) {
			throw new \InvalidArgumentException( "Jenis kelamin harus 'L' atau 'P'." );
		}
		return $gender;
	}
}
