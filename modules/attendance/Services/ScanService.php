<?php
namespace SagaraBaja\Modules\Attendance\Services;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * ScanService
 *
 * Dua alur scan absensi tanpa koordinat (0.17.75): admin/kasir
 * men-scan QR karyawan, atau karyawan login men-scan barcode
 * toko untuk dirinya sendiri. Service terpisah dari
 * AttendanceService: validasi barcode, jam buka, dan device
 * hanya berlaku di alur scan — checkIn admin tetap seperti
 * semula supaya admin boleh mencatat susulan di luar jam mesin.
 *
 * Urutan validasi scanCheckIn:
 *   1. barcode dikenal; 2. karyawan aktif;
 *   3. perangkat yang SUDAH terikat harus cocok (tanpa menulis)
 *      DAN token yang sama tidak boleh sudah terikat ke karyawan
 *      LAIN (satu perangkat = satu karyawan pada scan mandiri);
 *   4. jam buka mesin; 5. satu absen masuk per hari.
 * Pengikatan perangkat BARU hanya ditulis sesudah semua validasi
 * di atas lulus — scan yang gagal tidak mengikat HP.
 * Alur kasir/admin memindai QR banyak karyawan (adminScanQr)
 * TIDAK memakai ikatan perangkat sama sekali, jadi aturan satu
 * perangkat tidak mengganggu alur sah itu. Scan manajer atas
 * nama karyawan lain lewat barcode toko juga tidak mengikat
 * perangkat manajer ke karyawan tersebut ($bindDevice=false,
 * hanya untuk pemanggil internal tepercaya yang sudah memeriksa
 * capability — handler AttendanceAdmin).
 * Scan KEDUA di hari yang sama = pulang (check-out) — keputusan
 * koordinator, karena referensi tidak punya alur check-out.
 * Scan pulang lintas tengah malam: check-in hari D, scan lagi
 * D+1 dini hari (sebelum jam buka mesin) menutup baris hari D —
 * jam buka hanya menggerbangi check-IN, bukan pulang. Sesudah
 * jam buka, scan pertama hari baru adalah check-in hari itu
 * (baris kemarin yang lupa pulang dikoreksi admin manual),
 * supaya scan masuk pagi tidak tertelan jadi pulang kemarin.
 *
 * Penyimpanan baris absensi didelegasikan ke AttendanceService
 * (satu sumber kebenaran penulisan sb_attendances); service ini
 * hanya menambahkan barcode_id pada scan mandiri.
 */
class ScanService {

	public const COOKIE_NAME        = 'sb_device_token';
	/** Jeda minimum scan masuk -> scan pulang (menit), anti klik ganda. */
	public const MIN_CHECKOUT_INTERVAL_MINUTES = 5;
	public const DEFAULT_OPEN_TIME  = '07:00';
	public const OPEN_TIME_OPTION   = 'sb_attendance_open_time';

	private \wpdb $wpdb;
	private string $attendances;
	private string $devices;

	public function __construct( ?\wpdb $wpdb = null ) {
		global $wpdb;
		$this->wpdb        = $wpdb ?? $GLOBALS['wpdb'];
		$this->attendances = $this->wpdb->prefix . 'sb_attendances';
		$this->devices     = $this->wpdb->prefix . 'sb_employee_devices';
	}

	/**
	 * Jam buka mesin absen dari konfigurasi (format H:i), default 07:00.
	 */
	public function openTime(): string {
		$value = SettingsRepository::get( self::OPEN_TIME_OPTION, self::DEFAULT_OPEN_TIME );
		if ( ! is_string( $value ) || ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $value ) ) {
			return self::DEFAULT_OPEN_TIME;
		}
		return $value;
	}

	/**
	 * Token perangkat acak baru (disimpan di cookie oleh handler).
	 */
	public static function newDeviceToken(): string {
		if ( function_exists( 'wp_generate_password' ) ) {
			return wp_generate_password( 32, false );
		}
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * Scan masuk/pulang satu karyawan dengan barcode toko.
	 * Identitas karyawan berasal dari akun login yang tertaut
	 * (ditegakkan handler); di sini barcode valid, karyawan aktif,
	 * device binding, dan jam buka yang menentukan.
	 *
	 * @param bool $bindDevice false hanya untuk manajer yang
	 *        memindai ATAS NAMA karyawan lain: perangkat manajer
	 *        tidak diperiksa/dikat ke karyawan itu. Pemanggil
	 *        wajib sudah menegakkan capability manajer.
	 * @return array{action:string, row:array, status:string, barcode_id:int}
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function scanCheckIn( int $employeeId, string $barcodeValue, ?string $deviceToken, ?string $dateTime = null, bool $bindDevice = true ): array {
		$barcode = ( new BarcodeService( $this->wpdb ) )->findByValue( $barcodeValue );
		if ( ! $barcode ) {
			throw new \RuntimeException( 'Barcode tidak dikenal.' );
		}

		$this->requireActiveEmployee( $employeeId );
		if ( $bindDevice ) {
			$this->assertDeviceAllowed( $employeeId, $deviceToken );
		}

		$when = $this->normalizeDateTime( $dateTime );
		$result = $this->recordScan( $employeeId, $when, $bindDevice ? function () use ( $employeeId, $deviceToken ) {
			$this->bindDevice( $employeeId, $deviceToken );
		} : null );
		if ( $result['action'] === 'check_in' ) {
			$this->wpdb->update( $this->attendances, [
				'barcode_id' => (int) $barcode['id'],
			], [ 'id' => (int) $result['row']['id'] ] );
			$result['row'] = ( new AttendanceService( $this->wpdb ) )->getDay( $employeeId, $when->format( 'Y-m-d' ) ) ?? $result['row'];
		}
		return $result + [
			'barcode_id' => (int) $barcode['id'],
		];
	}

	/**
	 * Alur utama: ADMIN/KASIR men-scan QR karyawan (kartu/HP
	 * karyawan) untuk catat masuk/pulang. Identitas dari kode QR
	 * unik karyawan (EmployeeQrService), bukan pilihan manual.
	 * Kehadiran fisik karyawan di hadapan admin/kasir adalah
	 * buktinya; tidak ada pemeriksaan lokasi.
	 *
	 * @return array{action:string, row:array, status:string, employee:array}
	 */
	public function adminScanQr( string $qrCode, ?string $dateTime = null ): array {
		$employee = ( new EmployeeQrService( $this->wpdb ) )->findEmployeeByCode( $qrCode );
		if ( ! $employee ) {
			throw new \RuntimeException( 'QR karyawan tidak dikenal. Pastikan kartu/QR terbaru yang di-scan.' );
		}
		$employeeId = (int) $employee['id'];
		$this->requireActiveEmployee( $employeeId );

		$when = $this->normalizeDateTime( $dateTime );
		$result = $this->recordScan( $employeeId, $when, null );
		return $result + [
			'employee' => $employee,
		];
	}

	/**
	 * Inti pencatatan scan bersama (mandiri + admin): jam buka
	 * menggerbangi check-in, scan kedua = pulang (jeda minimum),
	 * pulang lintas tengah malam, bentrok izin/cuti.
	 * $beforeWrite dipanggil tepat sebelum baris ditulis
	 * (pengikatan perangkat alur mandiri).
	 *
	 * @return array{action:string, row:array, status:string}
	 */
	private function recordScan( int $employeeId, \DateTimeImmutable $when, ?callable $beforeWrite ): array {
		$open = $this->openTime();
		$service   = new AttendanceService( $this->wpdb );
		$work_date = $when->format( 'Y-m-d' );
		$day       = $service->getDay( $employeeId, $work_date );

		// Pulang lintas tengah malam: belum ada check-in hari ini,
		// tetapi baris kemarin masih terbuka dan scan masih dini
		// hari (sebelum jam buka) -> scan ini pulang kemarin.
		$yesterday_open = null;
		if ( ! $day || empty( $day['check_in'] ) ) {
			$yesterday_open = $service->openCheckInRow(
				$employeeId,
				$when->modify( '-1 day' )->format( 'Y-m-d' )
			);
		}
		$is_checkout = ( $day && ! empty( $day['check_in'] ) && empty( $day['check_out'] ) )
			|| ( $yesterday_open !== null && $when->format( 'H:i' ) < $open );

		// Jam buka menggerbangi check-in saja; pulang (termasuk
		// dini hari sesudah shift malam) tidak ditolak jam buka.
		if ( ! $is_checkout && $when->format( 'H:i' ) < $open ) {
			throw new \RuntimeException( "Mesin absen baru buka pukul {$open}." );
		}

		if ( $day && ! empty( $day['check_in'] ) && ! empty( $day['check_out'] ) ) {
			throw new \RuntimeException( "Karyawan sudah tercatat pulang pada tanggal {$work_date}." );
		}
		if ( $is_checkout ) {
			// SEDANG Tema 1 (0.17.29): klik/scan ganda sesaat sesudah
			// masuk tidak boleh langsung menjadi pulang. Pulang sah
			// yang lebih cepat dari jeda ini dikoreksi manajer
			// beralasan (AttendanceService::correctAttendance()).
			$open_row = ( $day && ! empty( $day['check_in'] ) ) ? $day : $yesterday_open;
			if ( $open_row && ! empty( $open_row['check_in'] ) ) {
				$check_in_at = new \DateTimeImmutable( (string) $open_row['check_in'], new \DateTimeZone( 'Asia/Jakarta' ) );
				if ( $when < $check_in_at->modify( '+' . self::MIN_CHECKOUT_INTERVAL_MINUTES . ' minutes' ) ) {
					throw new \RuntimeException( 'Scan pulang terlalu cepat sesudah scan masuk (jeda minimum ' . self::MIN_CHECKOUT_INTERVAL_MINUTES . ' menit). Bila ini pulang sah, minta manajer mengoreksi jam absensi.' );
				}
			}
			// checkOut() menutup baris hari ini yang terbuka, atau
			// baris kemarin untuk pulang lintas tengah malam.
			if ( $beforeWrite ) {
				$beforeWrite();
			}
			$row = $service->checkOut( $employeeId, $when->format( 'Y-m-d H:i:s' ) );
			return [
				'action' => 'check_out',
				'row'    => $row,
				'status' => (string) ( $row['status'] ?? '' ),
			];
		}
		if ( $day && empty( $day['check_in'] ) ) {
			$status = (string) ( $day['status'] ?? '' );
			if ( str_starts_with( $status, 'pending_' ) ) {
				throw new \RuntimeException( "Tanggal {$work_date} sudah tercatat sebagai pengajuan izin/cuti yang menunggu persetujuan." );
			}
			if ( $status === 'excused' || $status === 'sick' ) {
				throw new \RuntimeException( "Tanggal {$work_date} sudah tercatat izin/cuti yang disetujui." );
			}
		}

		if ( $beforeWrite ) {
			$beforeWrite();
		}
		$row = $service->checkIn( $employeeId, $when->format( 'Y-m-d H:i:s' ), 'qr' );
		return [
			'action' => 'check_in',
			'row'    => $row,
			'status' => (string) ( $row['status'] ?? '' ),
		];
	}

	/**
	 * Perangkat yang terikat ke satu karyawan, null bila belum ada.
	 */
	public function findDevice( int $employeeId ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->devices} WHERE employee_id = %d", $employeeId ),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Ikatan perangkat berdasarkan hash token (satu perangkat
	 * hanya boleh untuk satu karyawan pada scan mandiri).
	 */
	public function findDeviceByHash( string $deviceTokenHash ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->devices} WHERE device_token_hash = %s", $deviceTokenHash ),
			ARRAY_A
		);
		return $row ?: null;
	}

	public function hasDevice( int $employeeId ): bool {
		return $this->findDevice( $employeeId ) !== null;
	}

	/**
	 * Lepas ikatan perangkat (karyawan ganti HP). Dipakai admin.
	 */
	public function resetDevice( int $employeeId ): int {
		$deleted = (int) $this->wpdb->delete( $this->devices, [ 'employee_id' => $employeeId ] );
		if ( $deleted > 0 ) {
			ChangeLog::note( 'hr', 'Ikatan perangkat absensi karyawan dilepas.' );
			DataVersion::bump( 'hr' );
		}
		return $deleted;
	}

	/**
	 * Periksa perangkat TANPA menulis apa pun: token wajib ada dan,
	 * bila karyawan sudah terikat, harus cocok. Dipanggil sebelum
	 * pencatatan agar titip absen tetap ditolak dini.
	 */
	private function assertDeviceAllowed( int $employeeId, ?string $deviceToken ): void {
		if ( $deviceToken === null || trim( $deviceToken ) === '' ) {
			throw new \InvalidArgumentException( 'Token perangkat wajib diisi.' );
		}
		$hash    = hash( 'sha256', trim( $deviceToken ) );
		$current = $this->findDevice( $employeeId );
		if ( $current && ! hash_equals( (string) $current['device_token_hash'], $hash ) ) {
			throw new \RuntimeException( 'Akun Anda sudah terikat di perangkat lain. Dilarang titip absen!' );
		}
		// Satu perangkat satu karyawan: token/browser yang sama
		// tidak boleh dipakai bergantian untuk karyawan lain
		// (titip absen dari HP yang sama). Kasir/admin yang
		// memindai QR banyak karyawan memakai adminScanQr() yang
		// memang tanpa ikatan perangkat, jadi tidak terpengaruh.
		$owner = $this->findDeviceByHash( $hash );
		if ( $owner && (int) $owner['employee_id'] !== $employeeId ) {
			throw new \RuntimeException( 'Perangkat ini sudah terikat untuk karyawan lain. Satu perangkat hanya untuk satu karyawan — dilarang titip absen! Bila ini perangkat bersama toko, minta kasir/admin memindai QR karyawan.' );
		}
	}

	/**
	 * Ikat perangkat (scan pertama yang lolos semua validasi) atau
	 * perbarui last_seen_at perangkat yang sudah terikat. Hanya
	 * dipanggil tepat sebelum check-in/check-out dicatat.
	 */
	private function bindDevice( int $employeeId, ?string $deviceToken ): void {
		$hash    = hash( 'sha256', trim( (string) $deviceToken ) );
		// Periksa ulang tepat sebelum menulis (balapan dua scan
		// bersamaan dari perangkat yang sama untuk karyawan beda).
		$owner = $this->findDeviceByHash( $hash );
		if ( $owner && (int) $owner['employee_id'] !== $employeeId ) {
			throw new \RuntimeException( 'Perangkat ini sudah terikat untuk karyawan lain. Satu perangkat hanya untuk satu karyawan — dilarang titip absen!' );
		}
		$current = $this->findDevice( $employeeId );
		$now     = $this->now();
		if ( ! $current ) {
			$result = $this->wpdb->insert( $this->devices, [
				'employee_id'       => $employeeId,
				'device_token_hash' => $hash,
				'created_at'        => $now,
				'last_seen_at'      => $now,
			] );
			if ( $result === false ) {
				throw SafeError::dbException( $this->wpdb, 'Gagal mengikat perangkat absensi.' );
			}
			ChangeLog::note( 'hr', 'Perangkat absensi karyawan terikat.' );
			DataVersion::bump( 'hr' );
			return;
		}
		$this->wpdb->update( $this->devices, [ 'last_seen_at' => $now ], [ 'id' => (int) $current['id'] ] );
	}

	private function requireActiveEmployee( int $employeeId ): array {
		if ( $employeeId <= 0 ) {
			throw new \InvalidArgumentException( 'Karyawan tidak ditemukan.' );
		}
		$repo     = new EmployeeRepository( $this->wpdb );
		$employee = $repo->find( $employeeId );
		if ( ! $employee ) {
			throw new \InvalidArgumentException( 'Karyawan tidak ditemukan.' );
		}
		if ( (int) ( $employee['is_active'] ?? 0 ) !== 1 ) {
			throw new \InvalidArgumentException( 'Karyawan sudah tidak aktif, absensi tidak dapat dicatat.' );
		}
		return $employee;
	}

	private function normalizeDateTime( ?string $value ): \DateTimeImmutable {
		if ( $value === null || trim( $value ) === '' ) {
			$value = function_exists( 'current_time' ) ? SbTime::now() : gmdate( 'Y-m-d H:i:s' );
		}
		$value = trim( (string) $value );
		$when  = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, new \DateTimeZone( 'Asia/Jakarta' ) );
		if ( $when === false || $when->format( 'Y-m-d H:i:s' ) !== $value ) {
			throw new \InvalidArgumentException( 'Waktu tidak valid. Gunakan format YYYY-MM-DD HH:MM:SS.' );
		}
		return $when;
	}

	private function now(): string {
		return function_exists( 'current_time' ) ? SbTime::now() : gmdate( 'Y-m-d H:i:s' );
	}
}
