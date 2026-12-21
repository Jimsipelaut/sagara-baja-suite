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
 * Alur scan absensi dari HP karyawan, mengikuti aplikasi referensi
 * absensi-karyawan-gps-barcode (konsep diadaptasi, kode tidak disalin).
 * Service terpisah dari AttendanceService: validasi scan (GPS,
 * barcode, jarak, jam buka, device) hanya berlaku di alur ini —
 * checkIn admin tetap seperti semula supaya admin boleh mencatat
 * susulan di luar jam mesin.
 *
 * Urutan validasi scanCheckIn:
 *   1. GPS karyawan ada; 2. barcode dikenal dan punya lat/lng;
 *   3. perangkat yang SUDAH terikat harus cocok (tanpa menulis);
 *   4. jarak haversine ≤ radius barcode; 5. jam buka mesin;
 *   6. satu absen masuk per hari. Pengikatan perangkat BARU
 *   (0.17.21, RENDAH audit 8 Des 2026) hanya ditulis sesudah
 *   SEMUA validasi di atas lulus — scan yang gagal (terlalu
 *   jauh, sebelum jam buka, dsb.) tidak lagi mengikat HP.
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
 * hanya menambahkan barcode_id + koordinat lokasi masuk.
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
	 * Jarak garis lurus dua titik di permukaan bumi, dalam meter
	 * (dibulatkan). Rumus haversine, tanpa library.
	 */
	public static function haversineMeters( float $lat1, float $lng1, float $lat2, float $lng2 ): int {
		$earth_radius = 6371000;
		$lat1_rad     = deg2rad( $lat1 );
		$lat2_rad     = deg2rad( $lat2 );
		$delta_lat    = deg2rad( $lat2 - $lat1 );
		$delta_lng    = deg2rad( $lng2 - $lng1 );
		$a            = sin( $delta_lat / 2 ) * sin( $delta_lat / 2 )
			+ cos( $lat1_rad ) * cos( $lat2_rad ) * sin( $delta_lng / 2 ) * sin( $delta_lng / 2 );
		$a            = min( 1, max( 0, $a ) );
		return (int) round( 2 * $earth_radius * asin( sqrt( $a ) ) );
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
	 * Scan masuk/pulang satu karyawan.
	 *
	 * @return array{action:string, row:array, status:string, distance_m:int, barcode_id:int}
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function scanCheckIn( int $employeeId, string $barcodeValue, ?float $latitude, ?float $longitude, ?string $deviceToken, ?string $dateTime = null ): array {
		if ( $latitude === null || $longitude === null ) {
			throw new \RuntimeException( 'Lokasi GPS wajib ada. Aktifkan GPS di perangkat lalu coba lagi.' );
		}
		if ( $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180 ) {
			throw new \InvalidArgumentException( 'Koordinat GPS tidak valid.' );
		}

		$barcode = ( new BarcodeService( $this->wpdb ) )->findByValue( $barcodeValue );
		if ( ! $barcode ) {
			throw new \RuntimeException( 'Barcode tidak dikenal.' );
		}
		if ( $barcode['latitude'] === null || $barcode['longitude'] === null ) {
			throw new \RuntimeException( 'Barcode belum dilengkapi lokasi (lintang/bujur). Hubungi admin.' );
		}

		$this->requireActiveEmployee( $employeeId );

		$this->assertDeviceAllowed( $employeeId, $deviceToken );

		$distance = self::haversineMeters( $latitude, $longitude, (float) $barcode['latitude'], (float) $barcode['longitude'] );
		$radius   = (int) $barcode['radius'];
		if ( $distance > $radius ) {
			throw new \RuntimeException( "Lokasi terlalu jauh: {$distance}m (Maks: {$radius}m)" );
		}

		$when = $this->normalizeDateTime( $dateTime );
		$result = $this->recordScan( $employeeId, $when, function () use ( $employeeId, $deviceToken ) {
			$this->bindDevice( $employeeId, $deviceToken );
		} );
		if ( $result['action'] === 'check_in' ) {
			$this->wpdb->update( $this->attendances, [
				'barcode_id' => (int) $barcode['id'],
				'latitude'   => $latitude,
				'longitude'  => $longitude,
			], [ 'id' => (int) $result['row']['id'] ] );
			$result['row'] = ( new AttendanceService( $this->wpdb ) )->getDay( $employeeId, $when->format( 'Y-m-d' ) ) ?? $result['row'];
		}
		return $result + [
			'distance_m' => $distance,
			'barcode_id' => (int) $barcode['id'],
		];
	}

	/**
	 * Alur utama 0.17.53: ADMIN men-scan QR karyawan (kartu/HP
	 * karyawan) untuk catat masuk/pulang. Identitas dari kode QR
	 * unik karyawan (EmployeeQrService), bukan pilihan manual.
	 *
	 * GPS/radius: opsi pengaturan sb_attendance_admin_gps_check
	 * (bawaan MATI — admin hadir fisik di titik absen). Bila opsi
	 * menyala DAN GPS admin tersedia DAN ada titik barcode
	 * berkoordinat, jarak divalidasi ke radius titik terdekat;
	 * GPS tidak tersedia tidak pernah memblokir alur admin.
	 *
	 * @return array{action:string, row:array, status:string, employee:array, distance_m:int|null}
	 */
	public function adminScanQr( string $qrCode, ?float $latitude = null, ?float $longitude = null, ?string $dateTime = null ): array {
		$employee = ( new EmployeeQrService( $this->wpdb ) )->findEmployeeByCode( $qrCode );
		if ( ! $employee ) {
			throw new \RuntimeException( 'QR karyawan tidak dikenal. Pastikan kartu/QR terbaru yang di-scan.' );
		}
		$employeeId = (int) $employee['id'];
		$this->requireActiveEmployee( $employeeId );

		$distance = null;
		$gps_check = (int) SettingsRepository::get( 'sb_attendance_admin_gps_check', 0 ) === 1;
		if ( $gps_check && $latitude !== null && $longitude !== null ) {
			if ( $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180 ) {
				throw new \InvalidArgumentException( 'Koordinat GPS tidak valid.' );
			}
			$points = ( new BarcodeService( $this->wpdb ) )->list();
			$best = null;
			foreach ( $points as $point ) {
				if ( $point['latitude'] === null || $point['longitude'] === null ) {
					continue;
				}
				$d = self::haversineMeters( $latitude, $longitude, (float) $point['latitude'], (float) $point['longitude'] );
				if ( $best === null || $d < $best[0] ) {
					$best = [ $d, (int) $point['radius'] ];
				}
			}
			if ( $best !== null ) {
				$distance = $best[0];
				if ( $distance > $best[1] ) {
					throw new \RuntimeException( "Lokasi terlalu jauh dari titik absen: {$distance}m (Maks: {$best[1]}m)" );
				}
			}
		}

		$when = $this->normalizeDateTime( $dateTime );
		$result = $this->recordScan( $employeeId, $when, null );
		if ( $result['action'] === 'check_in' && $latitude !== null && $longitude !== null ) {
			$this->wpdb->update( $this->attendances, [
				'latitude'  => $latitude,
				'longitude' => $longitude,
			], [ 'id' => (int) $result['row']['id'] ] );
		}
		return $result + [
			'employee'   => $employee,
			'distance_m' => $distance,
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
	 * validasi jarak agar titip absen tetap ditolak dini.
	 */
	private function assertDeviceAllowed( int $employeeId, ?string $deviceToken ): void {
		if ( $deviceToken === null || trim( $deviceToken ) === '' ) {
			throw new \InvalidArgumentException( 'Token perangkat wajib diisi.' );
		}
		$current = $this->findDevice( $employeeId );
		if ( $current && ! hash_equals( (string) $current['device_token_hash'], hash( 'sha256', trim( $deviceToken ) ) ) ) {
			throw new \RuntimeException( 'Akun Anda sudah terikat di perangkat lain. Dilarang titip absen!' );
		}
	}

	/**
	 * Ikat perangkat (scan pertama yang lolos semua validasi) atau
	 * perbarui last_seen_at perangkat yang sudah terikat. Hanya
	 * dipanggil tepat sebelum check-in/check-out dicatat.
	 */
	private function bindDevice( int $employeeId, ?string $deviceToken ): void {
		$hash    = hash( 'sha256', trim( (string) $deviceToken ) );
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
