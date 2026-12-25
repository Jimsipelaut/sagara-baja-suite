<?php
namespace SagaraBaja\Modules\Hr\Repositories;

use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;

use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Modules\Attendance\Services\EmployeeQrService;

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
		$this->validate_linked_user( $user_id, null );
		// SEDANG Tema 3 (0.17.31): Admin tidak menautkan akunnya
		// sendiri ke data karyawan baru (jalur gaji sendiri).
		if ( $user_id !== null && $user_id === $this->current_user_id() && $this->actor_is_privileged_non_owner() ) {
			throw new \InvalidArgumentException( 'Anda tidak boleh menautkan akun login Anda sendiri ke data karyawan — minta Owner.' );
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
			throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan karyawan.' );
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
		if ( $user_id !== null ) {
			$this->record_account_link_change( $id, $code, null, $user_id );
		}
		if ( $base_salary > 0 ) {
			AuditLogger::log(
				'employee_base_salary_changed',
				'employee',
				$code,
				[ 'base_salary' => 0 ],
				[ 'base_salary' => $base_salary, 'changed_by' => $this->current_user_id() ]
			);
		}

		// 0.17.53: QR absensi unik dibuat OTOMATIS untuk karyawan
		// baru — admin tidak membuat barcode manual lagi. Gagal
		// membuat QR (mis. Migration_038 belum jalan) tidak
		// menggagalkan tambah karyawan; QR dibuatkan saat pertama
		// dibutuhkan (EmployeeQrService::ensureForEmployee).
		try {
			( new EmployeeQrService( $this->wpdb ) )->ensureForEmployee( $id );
		} catch ( \Throwable $e ) {
			// Diam: backfill aman di pemakaian pertama.
		}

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

	public function findByQrCode( string $qr_code ): ?array {
		return ( new EmployeeQrService( $this->wpdb ) )->findEmployeeByCode( $qr_code );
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

	/**
	 * Semua user_id akun login yang sudah tertaut ke karyawan mana
	 * pun (0.17.51). Dipakai form karyawan agar dropdown Akun Login
	 * tidak menawarkan akun yang sudah dipakai karyawan lain.
	 *
	 * @return int[]
	 */
	public function linkedUserIds(): array {
		$ids = $this->wpdb->get_col( "SELECT user_id FROM {$this->table}" );
		$ids = array_map( 'intval', is_array( $ids ) ? $ids : [] );
		return array_values( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) );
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
	 * Semua karyawan (aktif + nonaktif), urut nama. Dipakai jalur
	 * yang memang harus melihat karyawan nonaktif: propagasi rename
	 * jabatan, pemeriksaan jabatan terpakai, dan penentuan peserta
	 * rekap/payroll satu periode (listForPeriod). Daftar tampil
	 * sehari-hari tetap list() yang hanya aktif.
	 *
	 * @return array<int, array>
	 */
	public function listAll( int $limit = 1000 ): array {
		$rows = (array) $this->wpdb->get_results(
			"SELECT * FROM {$this->table} ORDER BY name ASC",
			ARRAY_A
		);
		return $limit > 0 ? array_slice( $rows, 0, $limit ) : $rows;
	}

	/**
	 * Tanggal nonaktif (Y-m-d) dari kolom deactivated_at
	 * (Migration_032), null bila karyawan aktif / kolom belum
	 * terisi (data lama sebelum migrasi) / nilainya tidak valid.
	 * Tanggal ini adalah hari TERAKHIR karyawan dianggap aktif
	 * (dinonaktifkan pada hari itu), jadi rekap/payroll periode
	 * yang memuat tanggal ini tetap memuat karyawan tersebut.
	 */
	public static function deactivatedDate( array $employee ): ?string {
		$value = trim( (string) ( $employee['deactivated_at'] ?? '' ) );
		if ( $value === '' ) {
			return null;
		}
		$date = substr( $value, 0, 10 );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : null;
	}

	/**
	 * Kandidat peserta rekap absensi / payroll untuk periode yang
	 * dimulai $from (Y-m-d):
	 * - karyawan aktif: selalu masuk;
	 * - karyawan nonaktif dengan tanggal nonaktif >= $from: masuk
	 *   (dinonaktifkan tengah/sesudah periode — hari aktifnya di
	 *   periode ini tidak boleh hilang dari rekap/gaji);
	 * - karyawan nonaktif yang tanggal nonaktifnya SEBELUM $from:
	 *   TIDAK masuk (karyawan lama tidak muncul lagi);
	 * - karyawan nonaktif tanpa tanggal nonaktif (data lama
	 *   sebelum Migration_032): tanggal dicari dulu di riwayat
	 *   status (sb_employee_history); bila tetap tidak ketemu,
	 *   barisnya dikembalikan dengan 'deactivated_date' => null
	 *   dan PEMANGGIL yang memutuskan dari bukti aktivitas di
	 *   periode itu (absensi/lembur) — tanpa bukti, jangan
	 *   dimasukkan.
	 *
	 * Tiap baris hasil ditambah kunci 'deactivated_date'
	 * (Y-m-d|null) hasil resolusi kolom/riwayat.
	 *
	 * @return array<int, array>
	 */
	public function listForPeriod( string $from ): array {
		$history = new EmployeeHistoryRepository( $this->wpdb );
		$rows    = [];
		foreach ( $this->listAll( 1000 ) as $employee ) {
			if ( (int) ( $employee['is_active'] ?? 1 ) === 1 ) {
				$employee['deactivated_date'] = null;
				$rows[] = $employee;
				continue;
			}
			$date = self::deactivatedDate( $employee );
			if ( $date === null ) {
				$date = $this->deactivatedDateFromHistory( $history, (int) $employee['id'] );
			}
			if ( $date !== null && $date < $from ) {
				continue;
			}
			$employee['deactivated_date'] = $date;
			$rows[] = $employee;
		}
		return $rows;
	}

	/**
	 * Tanggal nonaktif terakhir menurut riwayat status, null bila
	 * tidak ada catatan 'status_diubah' ke Nonaktif. Hanya
	 * fallback data lama; sumber utama adalah kolom
	 * deactivated_at (di-backfill dari riwayat ini oleh
	 * Migration_032).
	 */
	private function deactivatedDateFromHistory( EmployeeHistoryRepository $history, int $employee_id ): ?string {
		foreach ( $history->listByEmployee( $employee_id, 100 ) as $row ) {
			if ( (string) ( $row['event'] ?? '' ) !== EmployeeHistoryRepository::EVENT_STATUS_CHANGED ) {
				continue;
			}
			// Catatan status terbaru yang menentukan: bila yang
			// terbaru adalah pengaktifan kembali, tanggal
			// nonaktif lama tidak berlaku untuk status sekarang.
			if ( (string) ( $row['new_value'] ?? '' ) !== 'Nonaktif' ) {
				return null;
			}
			$date = substr( (string) ( $row['created_at'] ?? '' ), 0, 10 );
			return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : null;
		}
		return null;
	}

	/**
	 * Ganti teks jabatan SEMUA karyawan pemakai jabatan lama
	 * (aktif maupun nonaktif — riwayat/bagan tidak boleh
	 * terbelah) ke nama baru. Pencocokan mengabaikan huruf
	 * besar/kecil dan spasi tepi, sama seperti deteksi Driver,
	 * supaya varian ' mandor '/'MANDOR' ikut berpindah dan tidak
	 * yatim. Dipanggil PositionRepository::update() di dalam
	 * transaksi yang sama dengan perubahan master jabatan.
	 *
	 * @return int Jumlah karyawan yang jabatannya diperbarui.
	 * @throws \RuntimeException Bila satu update gagal SQL.
	 */
	public function renamePosition( string $old_name, string $new_name ): int {
		$old_key = strtolower( trim( $old_name ) );
		$new_name = trim( $new_name );
		if ( $old_key === '' || $new_name === '' ) {
			return 0;
		}
		$now     = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) );
		$history = new EmployeeHistoryRepository( $this->wpdb );
		$by      = $this->current_user_id();
		$count   = 0;
		foreach ( $this->listAll( 0 ) as $employee ) {
			if ( strtolower( trim( (string) ( $employee['position'] ?? '' ) ) ) !== $old_key ) {
				continue;
			}
			if ( (string) ( $employee['position'] ?? '' ) === $new_name ) {
				continue;
			}
			WriteGuard::mustSucceed(
				$this->wpdb->update( $this->table, [
					'position'   => $new_name,
					'updated_at' => $now->format( 'Y-m-d H:i:s' ),
				], [ 'id' => (int) $employee['id'] ] ),
				$this->wpdb,
				'Gagal memperbarui jabatan karyawan saat rename jabatan'
			);
			$history->record(
				(int) $employee['id'],
				EmployeeHistoryRepository::EVENT_POSITION_CHANGED,
				(string) ( $employee['position'] ?? '' ),
				$new_name,
				'Rename master jabatan',
				$by
			);
			$count++;
		}
		if ( $count > 0 ) {
			DataVersion::bump( 'hr' );
		}
		return $count;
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
			$this->validate_linked_user( $user_id, $id );
			// null = lepas tautan akun login dari karyawan ini.
			$payload['user_id'] = $user_id;
		}
		$actor_id       = $this->current_user_id();
		$current_link   = $current && (int) ( $current['user_id'] ?? 0 ) > 0 ? (int) $current['user_id'] : null;
		$link_change    = $current && array_key_exists( 'user_id', $payload )
			&& ( $payload['user_id'] === null ? null : (int) $payload['user_id'] ) !== $current_link;
		// SEDANG Tema 3 (0.17.31): Admin tidak melepas/menautkan
		// akun loginnya SENDIRI. Urutan bypass lama — lepas
		// tautan, ubah gaji pokok, tautkan lagi — berhenti di
		// langkah pertama; penautan ulang oleh Owner tercatat
		// riwayat + audit (record_account_link_change).
		if ( $link_change && $this->actor_is_privileged_non_owner()
			&& ( $current_link === $actor_id || ( $payload['user_id'] !== null && (int) $payload['user_id'] === $actor_id ) )
		) {
			throw new \InvalidArgumentException( 'Anda tidak boleh melepas/menautkan akun login Anda sendiri — minta Owner.' );
		}
		// 0.17.21 (RENDAH) + SEDANG Tema 3 (0.17.31): Admin tidak
		// bisa mengubah gaji pokoknya SENDIRI — termasuk bila
		// tautannya baru dilepas Owner (riwayat tautan membuktikan
		// data ini pernah miliknya) atau tautan diubah dalam
		// kiriman yang sama. Berlaku form karyawan maupun jalur
		// payroll yang mendelegasikan ke sini.
		if ( $current && isset( $payload['base_salary'] )
			&& (int) $payload['base_salary'] !== (int) ( $current['base_salary'] ?? 0 )
			&& $actor_id > 0
			&& ! $this->actor_is_owner_or_admin()
			&& ( $current_link === $actor_id
				|| ( array_key_exists( 'user_id', $payload ) && $payload['user_id'] !== null && (int) $payload['user_id'] === $actor_id )
				|| $this->was_previously_linked_to( $id, $actor_id ) )
		) {
			throw new \InvalidArgumentException( 'Anda tidak bisa mengubah gaji pokok sendiri — minta Owner mengubahnya.' );
		}
		$status_change = null;
		if ( isset( $data['is_active'] ) ) {
			$payload['is_active'] = (int) $data['is_active'] === 1 ? 1 : 0;
			$was_active = $current ? (int) ( $current['is_active'] ?? 1 ) === 1 : true;
			if ( $was_active && $payload['is_active'] === 0 ) {
				// Tanggal nonaktif dicatat supaya rekap/payroll
				// periode berjalan tetap memuat karyawan ini
				// (Migration_032). Tanpa kolom itu update gagal
				// keras (WriteGuard di bawah), bukan senyap.
				$payload['deactivated_at'] = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )->format( 'Y-m-d H:i:s' );
				$status_change = [ 'Aktif', 'Nonaktif' ];
			} elseif ( ! $was_active && $payload['is_active'] === 1 ) {
				$payload['deactivated_at'] = null;
				$status_change = [ 'Nonaktif', 'Aktif' ];
			}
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
			throw SafeError::dbException( $this->wpdb, 'Gagal mengubah data karyawan.' );
		}
		$affected = (int) $result;

		if ( $affected > 0 && $status_change !== null ) {
			( new EmployeeHistoryRepository( $this->wpdb ) )->record(
				$id,
				EmployeeHistoryRepository::EVENT_STATUS_CHANGED,
				$status_change[0],
				$status_change[1],
				null,
				$this->current_user_id()
			);
			// T-18 (0.17.28): dinonaktifkan lewat form edit juga
			// mencabut hak akun tertaut.
			if ( $status_change[1] === 'Nonaktif' && $current ) {
				$this->revokeLinkedAccountAccess( $current );
			}
		}

		if ( $affected > 0 && $changes !== [] ) {
			$history = new EmployeeHistoryRepository( $this->wpdb );
			$by      = $this->current_user_id();
			if ( isset( $changes['position'] ) ) {
				$history->record( $id, EmployeeHistoryRepository::EVENT_POSITION_CHANGED, $changes['position'][0], $changes['position'][1], null, $by );
			}
			if ( isset( $changes['base_salary'] ) ) {
				$history->record( $id, EmployeeHistoryRepository::EVENT_SALARY_CHANGED, $changes['base_salary'][0], $changes['base_salary'][1], null, $by );
				// 0.17.21 (RENDAH): perubahan gaji pokok juga tercatat
				// di audit log (siapa, lama, baru).
				AuditLogger::log(
					'employee_base_salary_changed',
					'employee',
					(string) ( $current['employee_code'] ?? $id ),
					[ 'base_salary' => (int) $changes['base_salary'][0] ],
					[ 'base_salary' => (int) $changes['base_salary'][1], 'changed_by' => $by ]
				);
			}
		}

		if ( $affected > 0 && $link_change ) {
			$this->record_account_link_change(
				$id,
				(string) ( $current['employee_code'] ?? $id ),
				$current_link,
				$payload['user_id'] === null ? null : (int) $payload['user_id']
			);
		}

		ChangeLog::note( 'hr', 'Data karyawan ' . (string) ( $payload['name'] ?? $current['name'] ?? "#{$id}" ) . ' diubah.' );
		DataVersion::bump( 'hr' );
		return $affected;
	}

	public function deactivate( int $id ): void {
		$current = $this->find( $id );
		if ( $current && (int) ( $current['is_active'] ?? 1 ) === 1 ) {
			$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) );
			// deactivated_at (Migration_032) = hari terakhir aktif;
			// rekap absensi & payroll periode berjalan memakainya
			// agar karyawan yang dinonaktifkan tengah bulan tidak
			// hilang. Deaktivasi ulang TIDAK menimpa tanggal asal.
			// Gagal SQL (mis. migrasi belum jalan) = gagal keras,
			// bukan tampak berhasil padahal status tidak berubah.
			WriteGuard::mustSucceed(
				$this->wpdb->update( $this->table, [
					'is_active'      => 0,
					'deactivated_at' => $now->format( 'Y-m-d H:i:s' ),
					'updated_at'     => $now->format( 'Y-m-d H:i:s' ),
				], [ 'id' => $id ] ),
				$this->wpdb,
				'Gagal menonaktifkan karyawan'
			);
		} elseif ( ! $current ) {
			// Perilaku lama dipertahankan untuk ID tidak dikenal:
			// tidak ada baris yang berubah, tidak melempar.
			$this->wpdb->update( $this->table, [ 'is_active' => 0 ], [ 'id' => $id ] );
		}
		if ( $current && (int) ( $current['is_active'] ?? 1 ) === 1 ) {
			( new EmployeeHistoryRepository( $this->wpdb ) )->record(
				$id,
				EmployeeHistoryRepository::EVENT_STATUS_CHANGED,
				'Aktif',
				'Nonaktif',
				null,
				$this->current_user_id()
			);
			// T-18 (0.17.28): hak akun login tertaut dicabut.
			$this->revokeLinkedAccountAccess( $current );
		}
		ChangeLog::note( 'hr', 'Karyawan ' . (string) ( $current['name'] ?? "#{$id}" ) . ' dinonaktifkan.' );
		DataVersion::bump( 'hr' );
	}

	/**
	 * Cabut hak akun login tertaut saat karyawan dinonaktifkan
	 * (T-18 audit menyeluruh Naufal, 0.17.28): semua peran
	 * Sagara Baja (termasuk jabatan kustom) dilepas dan sesi
	 * login dihancurkan, tercatat di audit log. Akunnya sendiri
	 * tidak dihapus; pengaktifan kembali TIDAK memulihkan peran
	 * otomatis — Owner memberi peran lagi secara sadar.
	 */
	private function revokeLinkedAccountAccess( array $employee ): void {
		$user_id = (int) ( $employee['user_id'] ?? 0 );
		if ( $user_id <= 0 || ! class_exists( '\WP_User' ) ) {
			return;
		}
		$user = new \WP_User( $user_id );
		if ( empty( $user->ID ) ) {
			return;
		}
		$held    = is_array( $user->roles ) ? $user->roles : [];
		$revoked = array_values( array_intersect( $held, array_merge( \SagaraBaja\Core\Auth\Roles::assignable_role_keys(), \SagaraBaja\Core\Auth\Roles::legacy_role_keys() ) ) );
		// Audit B: menonaktifkan karyawan tidak boleh mencabut
		// sb_owner kecuali aktornya Owner sendiri.
		$actor = $this->current_user_id() > 0 && function_exists( 'get_userdata' ) ? get_userdata( $this->current_user_id() ) : null;
		$actor_roles = $actor ? (array) ( $actor->roles ?? [] ) : [];
		if ( ! in_array( 'sb_owner', $actor_roles, true ) ) {
			$revoked = array_values( array_diff( $revoked, [ 'sb_owner' ] ) );
		}
		foreach ( $revoked as $role ) {
			$user->remove_role( $role );
		}
		if ( class_exists( '\WP_Session_Tokens' ) ) {
			\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		}
		if ( $revoked !== [] ) {
			AuditLogger::log(
				'employee_account_roles_revoked',
				'employee',
				(string) ( $employee['employee_code'] ?? $employee['id'] ?? '' ),
				[ 'user_id' => $user_id, 'roles' => $revoked ],
				[ 'roles' => [], 'reason' => 'karyawan dinonaktifkan' ]
			);
			ChangeLog::note( 'hr', 'Peran login karyawan ' . (string) ( $employee['name'] ?? '' ) . ' dicabut karena dinonaktifkan (' . implode( ', ', $revoked ) . ').' );
		}
	}

	/**
	 * Validasi penautan akun login (0.17.21, RENDAH audit 8 Des
	 * 2026): akun harus benar-benar ada, belum tertaut ke karyawan
	 * lain, dan bukan akun Owner/Administrator WordPress — akun
	 * berkuasa penuh tidak boleh menyamar sebagai karyawan biasa
	 * (absensi/payroll atas nama karyawan itu).
	 */
	private function validate_linked_user( ?int $user_id, ?int $except_employee_id ): void {
		if ( $user_id === null || $user_id <= 0 ) {
			return;
		}
		$user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : false;
		if ( ! $user ) {
			throw new \InvalidArgumentException( "Akun login ID {$user_id} tidak ditemukan — pilih akun yang ada." );
		}
		$roles = (array) ( $user->roles ?? [] );
		if ( in_array( 'sb_owner', $roles, true ) || in_array( 'administrator', $roles, true ) ) {
			throw new \InvalidArgumentException( 'Akun Owner/Administrator tidak boleh ditautkan ke data karyawan.' );
		}
		$linked = $this->findByUserId( $user_id );
		if ( $linked !== null && (int) $linked['id'] !== (int) $except_employee_id ) {
			throw new \InvalidArgumentException( "Akun login sudah ditautkan ke karyawan {$linked['name']}." );
		}
	}

	/**
	 * Catat perubahan tautan akun login ke riwayat karyawan +
	 * audit log (SEDANG Tema 3, 0.17.31). Riwayat inilah bukti
	 * identitas untuk guard gaji sendiri sesudah unlink.
	 */
	private function record_account_link_change( int $employee_id, string $employee_code, ?int $old_user_id, ?int $new_user_id ): void {
		( new EmployeeHistoryRepository( $this->wpdb ) )->record(
			$employee_id,
			EmployeeHistoryRepository::EVENT_ACCOUNT_LINK_CHANGED,
			$old_user_id !== null ? (string) $old_user_id : null,
			$new_user_id !== null ? (string) $new_user_id : null,
			null,
			$this->current_user_id()
		);
		AuditLogger::log(
			'employee_account_link_changed',
			'employee',
			$employee_code,
			[ 'user_id' => $old_user_id ],
			[ 'user_id' => $new_user_id, 'changed_by' => $this->current_user_id() ]
		);
	}

	/** Data karyawan ini pernah tertaut ke akun $user_id? */
	private function was_previously_linked_to( int $employee_id, int $user_id ): bool {
		foreach ( ( new EmployeeHistoryRepository( $this->wpdb ) )->listByEmployee( $employee_id, 200 ) as $row ) {
			if ( (string) ( $row['event'] ?? '' ) !== EmployeeHistoryRepository::EVENT_ACCOUNT_LINK_CHANGED ) {
				continue;
			}
			if ( (string) ( $row['old_value'] ?? '' ) === (string) $user_id
				|| (string) ( $row['new_value'] ?? '' ) === (string) $user_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Aktor berwenang kelola karyawan tetapi bukan Owner
	 * (Admin): pemegang sb_manage_employees tanpa
	 * sb_manage_settings dan tanpa peran Owner/Administrator.
	 * Konteks handler nyata selalu ber-capability; pemanggilan
	 * internal/seed tanpa cap tidak digerbangi di sini.
	 */
	private function actor_is_privileged_non_owner(): bool {
		if ( $this->current_user_id() <= 0 || ! function_exists( 'current_user_can' ) ) {
			return false;
		}
		return current_user_can( Capabilities::MANAGE_EMPLOYEES )
			&& ! current_user_can( Capabilities::MANAGE_SETTINGS )
			&& ! $this->actor_is_owner_or_admin();
	}

	/** Aktor saat ini Owner (sb_owner) atau Administrator WordPress? */
	private function actor_is_owner_or_admin(): bool {
		$actor = $this->current_user_id();
		if ( $actor <= 0 || ! function_exists( 'get_userdata' ) ) {
			return false;
		}
		$user  = get_userdata( $actor );
		$roles = $user ? (array) ( $user->roles ?? [] ) : [];
		return in_array( 'sb_owner', $roles, true ) || in_array( 'administrator', $roles, true );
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
