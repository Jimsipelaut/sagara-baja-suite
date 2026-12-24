<?php
namespace SagaraBaja\Modules\Attendance\Services;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;

use SagaraBaja\Core\Database\IdempotencyRegistry;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * AttendanceService
 *
 * Pencatatan absensi harian (check-in/check-out), pengajuan izin/cuti,
 * dan rekap bulanan. Tidak menulis ke tabel modul lain: karyawan hanya
 * dibaca lewat EmployeeRepository::find().
 *
 * Invariant:
 * - Satu karyawan satu baris absensi per tanggal (UNIQUE
 *   employee_id + work_date di Migration_011).
 * - Check-out hanya bila sudah ada check-in dan check-out masih
 *   kosong; jam pulang harus setelah jam masuk. Check-out lintas
 *   tengah malam bisa: check-in hari D, pulang D+1 dini hari
 *   tercatat pada baris hari D (work_date = tanggal masuk),
 *   selama dalam 24 jam sejak check-in — tidak membuat baris
 *   hari baru. Di luar jendela itu ditolak jelas (admin
 *   mengoreksi manual), bukan menutup baris lama sembarangan.
 * - Rentang satu pengajuan izin/cuti/sakit maks 366 hari
 *   (MAX_LEAVE_DAYS): satu baris absensi dibuat per hari, jadi
 *   rentang tanpa batas bisa meledakkan tabel dari satu submit.
 * - Status baris absensi (Migration_013): check-in mengisi
 *   present/late dari jam mulai konfigurasi; baris tanpa check-in
 *   berstatus absent, kecuali baris izin/cuti (pending_excused /
 *   pending_sick sampai diputuskan, lalu excused / sick).
 * - Izin/cuti memakai state machine diajukan -> disetujui/ditolak;
 *   transisi di luar itu ditolak. Pengajuan membuat satu baris
 *   pending per hari dalam rentang; persetujuan mengubahnya jadi
 *   excused/sick, penolakan menghapusnya. Pengajuan ditolak bila
 *   ada hari dalam rentang yang sudah punya baris absensi apa pun,
 *   dan persetujuan ditolak bila ada hari dalam rentang yang sudah
 *   tercatat check-in; sebaliknya check-in ditolak bila tanggal
 *   itu sudah ada cuti yang disetujui, supaya satu hari tidak
 *   terhitung hadir dan izin/cuti sekaligus.
 * - Validasi alur scan (barcode/QR, jam buka, device)
 *   HANYA berlaku di ScanService — checkIn di sini tetap seperti
 *   semula (karyawan aktif, tidak ganda, tidak bentrok cuti) supaya
 *   admin boleh mencatat susulan di luar jam mesin.
 * - Persetujuan (0.17.19): pembuat pengajuan izin/cuti
 *   (requested_by, Migration_031) dan pemiliknya (karyawan tertaut
 *   akun login lewat sb_employees.user_id) tidak boleh memutuskan
 *   pengajuannya sendiri — penilai harus orang lain, tanpa
 *   pengecualian Owner (Admin memegang sb_approve_leave).
 * - Rekap bulanan menghitung dari catatan yang ada saja; "alpa" tidak
 *   dihitung (butuh kalender hari kerja — belum diputuskan Owner).
 *   Izin/cuti/sakit dihitung dari STATUS baris absensi (excused /
 *   sick; jenis izin vs cuti dibedakan dari sb_leaves), dengan
 *   fallback ke sb_leaves untuk cuti disetujui lama yang belum
 *   punya baris pending.
 *
 * Waktu disimpan mengikuti konvensi repo (waktu lokal Asia/Jakarta
 * via current_time('mysql'), sama seperti ShiftService) — berbeda dari
 * SOUL 4.5 yang meminta UTC; lihat PROGRESS.md.
 */
class AttendanceService {

	public const DEFAULT_START_TIME = '08:00';
	public const START_TIME_OPTION  = 'sb_attendance_start_time';
	public const METHODS            = [ 'hp', 'qr', 'manual' ];
	public const LEAVE_TYPES        = [ 'izin', 'cuti', 'sakit' ];
	public const LEAVE_STATUSES     = [ 'diajukan', 'disetujui', 'ditolak' ];
	public const ATTENDANCE_STATUSES = [ 'present', 'late', 'excused', 'sick', 'absent', 'pending_excused', 'pending_sick' ];
	public const LEAVE_ATTACHMENT_EXTENSIONS = [ 'jpg', 'jpeg', 'png', 'pdf' ];
	/** Maks hari (inklusif) satu pengajuan izin/cuti/sakit. */
	public const MAX_LEAVE_DAYS = 366;
	/** Jendela check-out lintas tengah malam sejak check-in (jam). */
	public const MAX_CHECKOUT_WINDOW_HOURS = 24;

	private \wpdb $wpdb;
	private string $attendances;
	private string $leaves;

	public function __construct( ?\wpdb $wpdb = null ) {
		global $wpdb;
		$this->wpdb        = $wpdb ?? $GLOBALS['wpdb'];
		$this->attendances = $this->wpdb->prefix . 'sb_attendances';
		$this->leaves      = $this->wpdb->prefix . 'sb_leaves';
	}

	/**
	 * Jam mulai kerja dari konfigurasi (format H:i), default 08:00.
	 */
	public function startTime(): string {
		$value = SettingsRepository::get( self::START_TIME_OPTION, self::DEFAULT_START_TIME );
		if ( ! is_string( $value ) || ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $value ) ) {
			return self::DEFAULT_START_TIME;
		}
		return $value;
	}

	/**
	 * Catat jam masuk. $dateTime null berarti sekarang.
	 *
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function checkIn( int $employeeId, ?string $dateTime = null, string $method = 'manual' ): array {
		if ( ! in_array( $method, self::METHODS, true ) ) {
			throw new \InvalidArgumentException( 'Metode absensi tidak dikenal.' );
		}
		$this->requireActiveEmployee( $employeeId );
		$when      = $this->normalizeDateTime( $dateTime );
		$work_date = $when->format( 'Y-m-d' );

		$existing = $this->getDay( $employeeId, $work_date );
		if ( $existing && ! empty( $existing['check_in'] ) ) {
			throw new \RuntimeException( "Karyawan sudah tercatat masuk pada tanggal {$work_date}." );
		}
		if ( $existing && empty( $existing['check_in'] ) ) {
			$status = (string) ( $existing['status'] ?? '' );
			if ( str_starts_with( $status, 'pending_' ) ) {
				throw new \RuntimeException( "Tanggal {$work_date} sudah tercatat sebagai pengajuan izin/cuti yang menunggu persetujuan." );
			}
			if ( $status === 'excused' || $status === 'sick' ) {
				throw new \RuntimeException( "Tanggal {$work_date} sudah tercatat izin/cuti yang disetujui." );
			}
		}

		$approved = $this->listApprovedLeavesForMonth( $employeeId, $work_date, $work_date );
		if ( ! empty( $approved ) ) {
			throw new \RuntimeException( "Karyawan sudah tercatat {$approved[0]['type']} yang disetujui pada tanggal {$work_date}." );
		}

		$now    = $this->now();
		$status = $when->format( 'H:i:s' ) > $this->startTime() . ':00' ? 'late' : 'present';

		if ( $existing ) {
			WriteGuard::mustSucceed(
				$this->wpdb->update( $this->attendances, [
					'check_in'   => $when->format( 'Y-m-d H:i:s' ),
					'check_out'  => null,
					'method'     => $method,
					'status'     => $status,
					'updated_at' => $now,
				], [ 'id' => (int) $existing['id'] ] ),
				$this->wpdb,
				'Gagal menyimpan absensi masuk'
			);
		} else {
			$result = $this->wpdb->insert( $this->attendances, [
				'employee_id' => $employeeId,
				'work_date'   => $work_date,
				'check_in'    => $when->format( 'Y-m-d H:i:s' ),
				'check_out'   => null,
				'method'      => $method,
				'notes'       => null,
				'barcode_id'  => null,
				'latitude'    => null,
				'longitude'   => null,
				'status'      => $status,
				'note'        => null,
				'attachment'  => null,
				'created_at'  => $now,
				'updated_at'  => $now,
			] );

			if ( $result === false ) {
				throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan absensi masuk.' );
			}
		}

		$row = $this->getDay( $employeeId, $work_date );
		if ( ! $row ) {
			throw new \RuntimeException( 'Absensi masuk tersimpan tetapi tidak dapat dibaca kembali.' );
		}
		DataVersion::bump( 'hr' );
		return $row;
	}

	/**
	 * Catat jam pulang. $dateTime null berarti sekarang.
	 *
	 * Lintas tengah malam: bila hari ini belum ada check-in
	 * terbuka tetapi kemarin ada check-in yang belum pulang dan
	 * jam pulang dalam MAX_CHECKOUT_WINDOW_HOURS sejak check-in,
	 * pulang dicatat pada baris KEMARIN (work_date = tanggal
	 * masuk) — shift malam tidak membuat baris hari baru yang
	 * salah. Baris hari ini yang terbuka selalu didahulukan.
	 *
	 * Karyawan yang baru dinonaktifkan sesudah check-in tetap
	 * boleh dicatat pulangnya (menutup baris yang sudah ada,
	 * bukan absensi baru); karyawan tidak dikenal tetap ditolak.
	 *
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function checkOut( int $employeeId, ?string $dateTime = null ): array {
		$this->requireEmployee( $employeeId );
		$when      = $this->normalizeDateTime( $dateTime );
		$work_date = $when->format( 'Y-m-d' );

		$row = $this->openCheckInRow( $employeeId, $work_date );
		if ( $row === null ) {
			$yesterday = $when->modify( '-1 day' )->format( 'Y-m-d' );
			$prev      = $this->getDay( $employeeId, $yesterday );
			if ( $prev && ! empty( $prev['check_in'] ) && empty( $prev['check_out'] ) ) {
				$check_in = new \DateTimeImmutable( (string) $prev['check_in'], new \DateTimeZone( 'Asia/Jakarta' ) );
				if ( $when > $check_in
					&& $when <= $check_in->modify( '+' . self::MAX_CHECKOUT_WINDOW_HOURS . ' hours' )
				) {
					$row       = $prev;
					$work_date = $yesterday;
				} elseif ( $when > $check_in ) {
					throw new \RuntimeException( "Jam pulang lebih dari " . self::MAX_CHECKOUT_WINDOW_HOURS . " jam sejak masuk tanggal {$yesterday} — koreksi manual oleh admin." );
				}
			}
		}
		if ( $row === null ) {
			$today = $this->getDay( $employeeId, $work_date );
			if ( $today && ! empty( $today['check_in'] ) && ! empty( $today['check_out'] ) ) {
				throw new \RuntimeException( "Karyawan sudah tercatat pulang pada tanggal {$work_date}." );
			}
			throw new \RuntimeException( "Karyawan belum tercatat masuk pada tanggal {$work_date}." );
		}
		if ( $when->format( 'Y-m-d H:i:s' ) <= (string) $row['check_in'] ) {
			throw new \RuntimeException( 'Jam pulang harus setelah jam masuk.' );
		}

		WriteGuard::mustSucceed(
			$this->wpdb->update( $this->attendances, [
				'check_out'  => $when->format( 'Y-m-d H:i:s' ),
				'updated_at' => $this->now(),
			], [ 'id' => (int) $row['id'] ] ),
			$this->wpdb,
			'Gagal menyimpan absensi pulang'
		);

		$updated = $this->getDay( $employeeId, $work_date );
		if ( ! $updated ) {
			throw new \RuntimeException( 'Absensi pulang tersimpan tetapi tidak dapat dibaca kembali.' );
		}
		DataVersion::bump( 'hr' );
		return $updated;
	}

	/**
	 * Koreksi jam absensi oleh manajer/HR (SEDANG Tema 1, 0.17.29):
	 * jalur resmi memperbaiki jam masuk/pulang yang salah (mis.
	 * lupa scan pulang, scan ganda) tanpa mengedit database.
	 * Alasan WAJIB; pemanggil (handler) mencatat nilai lama/baru +
	 * alasan ke audit log. Baris izin/cuti (pending/excused/sick)
	 * tidak dikoreksi di sini — putuskan pengajuannya dulu.
	 * Manajer tidak boleh mengoreksi absensinya sendiri (Owner/
	 * Administrator dikecualikan; akun Owner memang tidak boleh
	 * ditautkan ke karyawan). Jam koreksi tidak boleh masa depan,
	 * pulang harus sesudah masuk dan dalam 24 jam sejak masuk.
	 * $checkOut null mengosongkan jam pulang (kembali terbuka).
	 *
	 * @return array{row:array, old:array{check_in:?string, check_out:?string, status:string}}
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function correctAttendance( int $employeeId, string $workDate, string $checkIn, ?string $checkOut, string $reason, int $actorId ): array {
		$reason = trim( $reason );
		if ( $reason === '' ) {
			throw new \InvalidArgumentException( 'Alasan koreksi jam absensi wajib diisi.' );
		}
		$this->requireEmployee( $employeeId );
		$work_date = $this->normalizeDate( $workDate );
		$row       = $this->getDay( $employeeId, $work_date );
		if ( ! $row ) {
			throw new \InvalidArgumentException( "Tidak ada baris absensi tanggal {$work_date} untuk dikoreksi — catat manual beralasan bila memang belum ada." );
		}
		$status = (string) ( $row['status'] ?? '' );
		if ( empty( $row['check_in'] ) && ( str_starts_with( $status, 'pending_' ) || $status === 'excused' || $status === 'sick' ) ) {
			throw new \RuntimeException( "Tanggal {$work_date} tercatat izin/cuti — koreksi jam tidak berlaku; putuskan pengajuannya dulu." );
		}
		if ( $actorId > 0 && ! $this->actorIsOwnerOrAdministrator( $actorId ) ) {
			$actor_employee = ( new EmployeeRepository( $this->wpdb ) )->findByUserId( $actorId );
			if ( $actor_employee && (int) $actor_employee['id'] === $employeeId ) {
				throw new \RuntimeException( 'Anda tidak boleh mengoreksi jam absensi sendiri — minta Owner/manajer lain.' );
			}
		}
		$in  = $this->normalizeDateTime( $checkIn );
		$out = $checkOut !== null && trim( $checkOut ) !== '' ? $this->normalizeDateTime( $checkOut ) : null;
		if ( $in->format( 'Y-m-d' ) !== $work_date ) {
			throw new \InvalidArgumentException( 'Jam masuk koreksi harus pada tanggal absensi yang dikoreksi.' );
		}
		if ( $out !== null && $out <= $in ) {
			throw new \InvalidArgumentException( 'Jam pulang koreksi harus setelah jam masuk.' );
		}
		if ( $out !== null && $out > $in->modify( '+' . self::MAX_CHECKOUT_WINDOW_HOURS . ' hours' ) ) {
			throw new \InvalidArgumentException( 'Jam pulang koreksi maks ' . self::MAX_CHECKOUT_WINDOW_HOURS . ' jam sejak jam masuk.' );
		}
		$now = $this->now();
		if ( $in->format( 'Y-m-d H:i:s' ) > $now || ( $out !== null && $out->format( 'Y-m-d H:i:s' ) > $now ) ) {
			throw new \InvalidArgumentException( 'Jam koreksi tidak boleh di masa depan.' );
		}
		$old = [
			'check_in'  => $row['check_in'] ?? null,
			'check_out' => $row['check_out'] ?? null,
			'status'    => $status,
		];
		WriteGuard::mustSucceed(
			$this->wpdb->update( $this->attendances, [
				'check_in'   => $in->format( 'Y-m-d H:i:s' ),
				'check_out'  => $out !== null ? $out->format( 'Y-m-d H:i:s' ) : null,
				'method'     => 'manual',
				'status'     => $in->format( 'H:i:s' ) > $this->startTime() . ':00' ? 'late' : 'present',
				'updated_at' => $now,
			], [ 'id' => (int) $row['id'] ] ),
			$this->wpdb,
			'Gagal mengoreksi jam absensi'
		);
		$updated = $this->getDay( $employeeId, $work_date );
		if ( ! $updated ) {
			throw new \RuntimeException( 'Koreksi tersimpan tetapi tidak dapat dibaca kembali.' );
		}
		ChangeLog::note( 'hr', "Jam absensi tanggal {$work_date} dikoreksi manajer." );
		DataVersion::bump( 'hr' );
		return [ 'row' => $updated, 'old' => $old ];
	}

	private function actorIsOwnerOrAdministrator( int $actorId ): bool {
		if ( ! function_exists( 'get_userdata' ) ) {
			return false;
		}
		$user  = get_userdata( $actorId );
		$roles = $user ? (array) ( $user->roles ?? [] ) : [];
		return in_array( 'sb_owner', $roles, true ) || in_array( 'administrator', $roles, true );
	}

	/**
	 * Baris check-in terbuka (sudah masuk, belum pulang) satu
	 * karyawan pada satu tanggal, null bila tidak ada. Dipakai
	 * checkOut() dan ScanService untuk mengenali scan pulang
	 * lintas tengah malam.
	 */
	public function openCheckInRow( int $employeeId, string $date ): ?array {
		$row = $this->getDay( $employeeId, $date );
		if ( $row && ! empty( $row['check_in'] ) && empty( $row['check_out'] ) ) {
			return $row;
		}
		return null;
	}

	/**
	 * Ajukan izin/cuti/sakit. Status awal selalu 'diajukan'.
	 * Keterangan wajib diisi. Selain baris sb_leaves, dibuat satu
	 * baris sb_attendances per hari dalam rentang dengan status
	 * pending_excused / pending_sick (butuh ACC admin). Lampiran
	 * ($attachmentPath) adalah path relatif yang sudah divalidasi
	 * handler (tipe jpg/jpeg/png/pdf, maks 3 MB) — service hanya
	 * memeriksa ekstensinya, tidak membaca filesystem.
	 *
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function recordLeave( int $employeeId, string $type, string $startDate, string $endDate, ?string $reason = null, ?string $attachmentPath = null, ?int $requestedBy = null, ?string $idempotencyKey = null ): int {
		if ( ! in_array( $type, self::LEAVE_TYPES, true ) ) {
			throw new \InvalidArgumentException( 'Jenis izin/cuti tidak dikenal.' );
		}
		$employee = $this->requireActiveEmployee( $employeeId );
		$start = $this->normalizeDate( $startDate );
		$end   = $this->normalizeDate( $endDate );
		if ( $end < $start ) {
			throw new \InvalidArgumentException( 'Tanggal selesai tidak boleh sebelum tanggal mulai.' );
		}
		// Satu baris absensi dibuat per hari dalam rentang, jadi
		// rentang dibatasi wajar (maks satu tahun kabisat) —
		// pengajuan lebih panjang diajukan bertahap, bukan satu
		// submit yang membuat ribuan baris.
		$tz    = new \DateTimeZone( 'Asia/Jakarta' );
		$days  = (int) ( new \DateTimeImmutable( $start, $tz ) )
			->diff( new \DateTimeImmutable( $end, $tz ) )->days + 1;
		if ( $days > self::MAX_LEAVE_DAYS ) {
			throw new \InvalidArgumentException( 'Rentang izin/cuti maks ' . self::MAX_LEAVE_DAYS . ' hari dalam satu pengajuan.' );
		}
		$reason = $reason !== null ? trim( $reason ) : '';
		if ( $reason === '' ) {
			throw new \InvalidArgumentException( 'Keterangan/alasan izin wajib diisi.' );
		}
		$attachmentPath = $attachmentPath !== null ? trim( $attachmentPath ) : '';
		if ( $attachmentPath !== '' ) {
			$ext = strtolower( pathinfo( $attachmentPath, PATHINFO_EXTENSION ) );
			if ( ! in_array( $ext, self::LEAVE_ATTACHMENT_EXTENSIONS, true ) ) {
				throw new \InvalidArgumentException( 'Lampiran harus berupa file jpg, jpeg, png, atau pdf.' );
			}
		} else {
			$attachmentPath = null;
		}

		$pending_status = self::pendingStatusForType( $type );
		$now            = $this->now();

		Transaction::begin( $this->wpdb );
		try {
			// T-10 (0.17.26): klaim kunci idempotensi SEBELUM cek
			// bentrok tanggal — kiriman ulang mengembalikan
			// pengajuan asal, bukan ditolak bentrok oleh baris
			// absensi pengajuannya sendiri atau tercatat dua kali.
			$idem_key = IdempotencyRegistry::normalizeKey( $idempotencyKey );
			$registry = new IdempotencyRegistry( $this->wpdb );
			if ( $idem_key !== null ) {
				$existing_id = $registry->claim( 'leave_request', $idem_key, (int) $requestedBy );
				if ( $existing_id !== null ) {
					Transaction::commit( $this->wpdb );
					return $existing_id;
				}
			}

			$clash = $this->listMonthAttendances( $employeeId, $start, $end );
			if ( ! empty( $clash ) ) {
				throw new \RuntimeException( "Tidak dapat mengajukan: tanggal {$clash[0]['work_date']} sudah punya catatan absensi." );
			}

			$data = [
				'employee_id' => $employeeId,
				'type'        => $type,
				'start_date'  => $start,
				'end_date'    => $end,
				'reason'      => $reason,
				'status'      => 'diajukan',
				'decided_by'  => null,
				'decided_at'  => null,
				'created_at'  => $now,
				'updated_at'  => $now,
			];
			if ( $requestedBy !== null && $requestedBy > 0 ) {
				$data['requested_by'] = $requestedBy;
			}
			$result = $this->wpdb->insert( $this->leaves, $data );

			if ( $result === false ) {
				throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan pengajuan izin/cuti.' );
			}

			$leave_id = (int) $this->wpdb->insert_id;

			foreach ( self::eachDateInRange( $start, $end ) as $day ) {
				$ok = $this->wpdb->insert( $this->attendances, [
					'employee_id' => $employeeId,
					'work_date'   => $day,
					'check_in'    => null,
					'check_out'   => null,
					'method'      => 'manual',
					'notes'       => null,
					'barcode_id'  => null,
					'latitude'    => null,
					'longitude'   => null,
					'status'      => $pending_status,
					'note'        => $reason,
					'attachment'  => $attachmentPath,
					'created_at'  => $now,
					'updated_at'  => $now,
				] );
				if ( $ok === false ) {
					throw SafeError::dbException( $this->wpdb, "Gagal menyimpan baris pengajuan untuk tanggal {$day}." );
				}
			}

			if ( $idem_key !== null ) {
				$registry->complete( 'leave_request', $idem_key, $leave_id );
			}

			Transaction::commit( $this->wpdb );
			// Sesudah commit: bump 'hr' + peristiwa spesifik.
			// (Sebelumnya bump di bawah try tidak terjangkau karena
			// return di dalam try, jadi versi hr tidak pernah naik
			// untuk pengajuan izin/cuti.)
			ChangeLog::note( 'hr', "Pengajuan {$type} atas nama " . (string) ( $employee['name'] ?? 'karyawan' ) . " ({$start} s.d. {$end}) diajukan." );
			DataVersion::bump( 'hr' );
			return $leave_id;
		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	/**
	 * Putuskan pengajuan izin/cuti. Hanya dari status 'diajukan'.
	 * Setujui: baris pending dalam rentang jadi excused/sick.
	 * Tolak: baris pending dalam rentang dihapus.
	 *
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function decideLeave( int $leaveId, string $decision, int $decidedBy ): void {
		if ( $decision !== 'disetujui' && $decision !== 'ditolak' ) {
			throw new \InvalidArgumentException( 'Keputusan harus disetujui atau ditolak.' );
		}
		$leave = $this->findLeave( $leaveId );
		if ( ! $leave ) {
			throw new \InvalidArgumentException( 'Pengajuan izin/cuti tidak ditemukan.' );
		}
		if ( (string) ( $leave['status'] ?? '' ) !== 'diajukan' ) {
			throw new \RuntimeException( 'Pengajuan sudah diputuskan sebelumnya.' );
		}
		$this->assertNotSelfDecision( $leave, $decidedBy );
		$rows = $this->listMonthAttendances( (int) $leave['employee_id'], (string) $leave['start_date'], (string) $leave['end_date'] );
		if ( $decision === 'disetujui' ) {
			foreach ( $rows as $row ) {
				if ( ! empty( $row['check_in'] ) ) {
					throw new \RuntimeException( "Tidak dapat disetujui: karyawan sudah tercatat hadir pada tanggal {$row['work_date']}." );
				}
			}
		}

		$now = $this->now();
		Transaction::begin( $this->wpdb );
		try {
			// 0.17.18: guard status atomik — keputusan kedua atas
			// pengajuan yang sama (balapan dua penilai) ditolak,
			// bukan menimpa keputusan pertama.
			WriteGuard::mustAffect(
				$this->wpdb->update( $this->leaves, [
					'status'     => $decision,
					'decided_by' => $decidedBy,
					'decided_at' => $now,
					'updated_at' => $now,
				], [ 'id' => $leaveId, 'status' => 'diajukan' ] ),
				$this->wpdb,
				'Pengajuan izin/cuti sudah diputuskan sebelumnya'
			);

			$pending_status = self::pendingStatusForType( (string) $leave['type'] );
			$final_status   = $pending_status === 'pending_sick' ? 'sick' : 'excused';
			foreach ( $rows as $row ) {
				if ( (string) ( $row['status'] ?? '' ) !== $pending_status ) {
					continue;
				}
				if ( $decision === 'disetujui' ) {
					WriteGuard::mustAffect(
						$this->wpdb->update( $this->attendances, [
							'status'     => $final_status,
							'updated_at' => $now,
						], [ 'id' => (int) $row['id'], 'status' => $pending_status ] ),
						$this->wpdb,
						'Gagal memperbarui baris absensi izin/cuti'
					);
				} else {
					WriteGuard::mustAffect(
						$this->wpdb->delete( $this->attendances, [ 'id' => (int) $row['id'], 'status' => $pending_status ] ),
						$this->wpdb,
						'Gagal menghapus baris absensi izin/cuti yang ditolak'
					);
				}
			}

			Transaction::commit( $this->wpdb );
		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
		$decided_employee = ( new EmployeeRepository( $this->wpdb ) )->find( (int) $leave['employee_id'] );
		ChangeLog::note( 'hr', "Pengajuan {$leave['type']} atas nama " . (string) ( $decided_employee['name'] ?? 'karyawan' ) . " ({$leave['start_date']} s.d. {$leave['end_date']}) {$decision}." );
		DataVersion::bump( 'hr' );
	}

	/**
	 * Baris absensi satu karyawan pada satu tanggal, null bila belum ada.
	 */
	public function getDay( int $employeeId, string $date ): ?array {
		$date = $this->normalizeDate( $date );
		$row  = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->attendances} WHERE employee_id = %d AND work_date = %s", $employeeId, $date ),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Daftar absensi semua karyawan pada satu tanggal.
	 */
	public function listDay( string $date ): array {
		$date = $this->normalizeDate( $date );
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->attendances} WHERE work_date = %s ORDER BY employee_id ASC", $date ),
			ARRAY_A
		);
	}

	/**
	 * Ringkasan absensi satu tanggal (B4 UAT 24 Des 2026).
	 *
	 * Basisnya karyawan AKTIF yang sama dengan daftar Absensi
	 * Harian (EmployeeRepository::list) — bukan hanya karyawan
	 * yang sudah punya baris absensi. Dulu ringkasan yang dibaca
	 * dari baris absensi saja menampilkan Hadir 1, Belum Absen 0,
	 * Total 1 padahal karyawan aktif 10.
	 *
	 * - hadir: check-in tercatat (present + late; terlambat adalah
	 *   subset hadir, bukan tambahan).
	 * - izin_cuti_sakit: tanpa check-in, status excused/sick/
	 *   pending_excused/pending_sick.
	 * - belum_absen: total - hadir - izin_cuti_sakit, tidak negatif.
	 * Baris karyawan nonaktif/tidak dikenal dan baris ganda satu
	 * karyawan tidak ikut dihitung (hadir menang atas status lain).
	 *
	 * @return array{date:string,total:int,hadir:int,terlambat:int,izin_cuti_sakit:int,belum_absen:int}
	 */
	public function dailySummary( string $date ): array {
		$date      = $this->normalizeDate( $date );
		$employees = ( new EmployeeRepository( $this->wpdb ) )->list( '', 1000, 0 );
		$active    = [];
		foreach ( $employees as $emp ) {
			$active[ (int) $emp['id'] ] = true;
		}

		$classified = [];
		foreach ( $this->listDay( $date ) as $row ) {
			$eid = (int) ( $row['employee_id'] ?? 0 );
			if ( ! isset( $active[ $eid ] ) ) {
				continue;
			}
			if ( ! empty( $row['check_in'] ) ) {
				$classified[ $eid ] = (string) ( $row['status'] ?? '' ) === 'late' ? 'terlambat' : 'hadir';
			} elseif ( ! isset( $classified[ $eid ] )
				&& in_array( (string) ( $row['status'] ?? '' ), [ 'excused', 'sick', 'pending_excused', 'pending_sick' ], true ) ) {
				$classified[ $eid ] = 'izin_cuti_sakit';
			}
		}

		$hadir     = 0;
		$terlambat = 0;
		$izin      = 0;
		foreach ( $classified as $kind ) {
			if ( $kind === 'hadir' ) {
				$hadir++;
			} elseif ( $kind === 'terlambat' ) {
				$hadir++;
				$terlambat++;
			} else {
				$izin++;
			}
		}

		$total = count( $employees );
		return [
			'date'            => $date,
			'total'           => $total,
			'hadir'           => $hadir,
			'terlambat'       => $terlambat,
			'izin_cuti_sakit' => $izin,
			'belum_absen'     => max( 0, $total - $hadir - $izin ),
		];
	}

	/**
	 * Daftar absensi satu karyawan dalam rentang tanggal (inklusif).
	 */
	public function listMonthAttendances( int $employeeId, string $from, string $to ): array {
		$from = $this->normalizeDate( $from );
		$to   = $this->normalizeDate( $to );
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->attendances} WHERE employee_id = %d AND work_date >= %s AND work_date <= %s ORDER BY work_date ASC", $employeeId, $from, $to ),
			ARRAY_A
		);
	}

	/**
	 * Baris absensi berdasarkan ID (handler unduh lampiran izin,
	 * 0.17.30), null bila tidak ada.
	 */
	public function findAttendance( int $attendanceId ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->attendances} WHERE id = %d", $attendanceId ),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Cari pengajuan izin/cuti berdasarkan ID.
	 */
	public function findLeave( int $leaveId ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->leaves} WHERE id = %d", $leaveId ),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Daftar pengajuan izin/cuti, semua atau per status.
	 */
	public function listLeaves( ?string $status = null ): array {
		if ( $status !== null ) {
			if ( ! in_array( $status, self::LEAVE_STATUSES, true ) ) {
				throw new \InvalidArgumentException( 'Status pengajuan tidak dikenal.' );
			}
			return (array) $this->wpdb->get_results(
				$this->wpdb->prepare( "SELECT * FROM {$this->leaves} WHERE status = %s ORDER BY start_date ASC, id ASC", $status ),
				ARRAY_A
			);
		}
		return (array) $this->wpdb->get_results(
			"SELECT * FROM {$this->leaves} ORDER BY start_date ASC, id ASC",
			ARRAY_A
		);
	}

	/**
	 * Daftar cuti yang disetujui untuk satu karyawan yang bersinggungan
	 * dengan rentang tanggal (inklusif).
	 */
	public function listApprovedLeavesForMonth( int $employeeId, string $from, string $to ): array {
		$from = $this->normalizeDate( $from );
		$to   = $this->normalizeDate( $to );
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->leaves} WHERE employee_id = %d AND status = 'disetujui' AND start_date <= %s AND end_date >= %s ORDER BY start_date ASC", $employeeId, $to, $from ),
			ARRAY_A
		);
	}

	/**
	 * Rekap bulanan per karyawan: hadir, terlambat, izin, cuti,
	 * sakit. Terlambat = check-in setelah jam mulai konfigurasi.
	 * Izin/cuti/sakit dihitung dari STATUS baris absensi (excused /
	 * sick; jenis izin vs cuti dibedakan dari sb_leaves), dengan
	 * fallback ke cuti disetujui yang belum punya baris (data lama).
	 *
	 * Peserta: karyawan aktif + karyawan yang dinonaktifkan
	 * tengah/sesudah bulan ini (hari aktifnya tetap ter-rekap,
	 * hitungan dibatasi sampai tanggal nonaktifnya). Karyawan
	 * yang nonaktif sebelum bulan ini tidak muncul. Karyawan
	 * nonaktif lama tanpa tanggal nonaktif (data sebelum
	 * Migration_032 dan tanpa riwayat) hanya muncul bila ada
	 * bukti absensi/izin disetujui di bulan ini.
	 *
	 * @return array<int, array{employee_id:int, employee_code:string, name:string, is_active:int, deactivated_date:string|null, hadir:int, terlambat:int, izin:int, cuti:int, sakit:int}>
	 * @throws \InvalidArgumentException
	 */
	public function monthlyRecap( int $year, int $month ): array {
		if ( $month < 1 || $month > 12 || $year < 2000 || $year > 2100 ) {
			throw new \InvalidArgumentException( 'Bulan atau tahun rekap tidak valid.' );
		}
		$tz    = new \DateTimeZone( 'Asia/Jakarta' );
		$start = new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), $tz );
		$end   = $start->modify( 'last day of this month' )->setTime( 0, 0, 0 );
		$from  = $start->format( 'Y-m-d' );
		$to    = $end->format( 'Y-m-d' );

		$start_time = $this->startTime();
		$repo       = new EmployeeRepository( $this->wpdb );
		$employees  = $repo->listForPeriod( $from );

		$rows = [];
		foreach ( $employees as $emp ) {
			$eid       = (int) $emp['id'];
			$hadir     = 0;
			$terlambat = 0;
			$counts    = [ 'izin' => 0, 'cuti' => 0, 'sakit' => 0 ];
			$covered   = [];
			$by_date   = [];
			// Hari aktif terakhir di bulan ini: sesudah tanggal
			// nonaktif tidak dihitung (baris sesudahnya, bila ada,
			// bukan hari aktif karyawan itu).
			$deactivated_date = $emp['deactivated_date'] ?? null;
			$effective_to     = $deactivated_date !== null && $deactivated_date < $to
				? $deactivated_date
				: $to;
			$attendances = $this->listMonthAttendances( $eid, $from, $effective_to );
			foreach ( $attendances as $att ) {
				$by_date[ (string) $att['work_date'] ] = $att;
				if ( empty( $att['check_in'] ) ) {
					continue;
				}
				$hadir++;
				if ( (string) $att['check_in'] > (string) $att['work_date'] . ' ' . $start_time . ':00' ) {
					$terlambat++;
				}
			}
			$leaves = $this->listApprovedLeavesForMonth( $eid, $from, $to );
			foreach ( $attendances as $att ) {
				$status = (string) ( $att['status'] ?? '' );
				if ( $status === 'excused' ) {
					$counts[ self::leaveTypeForDay( $leaves, (string) $att['work_date'] ) ?? 'izin' ]++;
					$covered[ (string) $att['work_date'] ] = true;
				} elseif ( $status === 'sick' ) {
					$counts['sakit']++;
					$covered[ (string) $att['work_date'] ] = true;
				}
			}
			foreach ( $leaves as $leave ) {
				$overlap_start = max( (string) $leave['start_date'], $from );
				$overlap_end   = min( (string) $leave['end_date'], $effective_to );
				foreach ( self::eachDateInRange( $overlap_start, $overlap_end ) as $day ) {
					if ( isset( $covered[ $day ] ) ) {
						continue;
					}
					$row = $by_date[ $day ] ?? null;
					if ( $row && ! empty( $row['check_in'] ) ) {
						continue;
					}
					$counts[ (string) $leave['type'] ]++;
				}
			}
			// Karyawan nonaktif lama tanpa tanggal nonaktif yang
			// diketahui hanya masuk rekap bila ada bukti aktivitas
			// bulan ini; tanpa bukti ia dianggap nonaktif sebelum
			// periode dan tidak dimunculkan lagi.
			if ( (int) ( $emp['is_active'] ?? 1 ) !== 1
				&& $deactivated_date === null
				&& $attendances === []
				&& $leaves === []
			) {
				continue;
			}
			$rows[] = [
				'employee_id'      => $eid,
				'employee_code'    => (string) ( $emp['employee_code'] ?? '' ),
				'name'             => (string) ( $emp['name'] ?? '' ),
				'is_active'        => (int) ( $emp['is_active'] ?? 1 ),
				'deactivated_date' => $deactivated_date,
				'hadir'            => $hadir,
				'terlambat'        => $terlambat,
				'izin'             => $counts['izin'],
				'cuti'             => $counts['cuti'],
				'sakit'            => $counts['sakit'],
			];
		}
		return $rows;
	}

	/**
	 * Daftar baris absensi dengan filter laporan: rentang tanggal
	 * dan/atau satu karyawan. Urut tanggal terbaru dulu.
	 *
	 * @param array{from?:string, to?:string, employee_id?:int} $filters
	 */
	public function listReport( array $filters = [] ): array {
		$conditions = [];
		$args       = [];
		if ( ! empty( $filters['from'] ) ) {
			$conditions[] = 'work_date >= %s';
			$args[]       = $this->normalizeDate( (string) $filters['from'] );
		}
		if ( ! empty( $filters['to'] ) ) {
			$conditions[] = 'work_date <= %s';
			$args[]       = $this->normalizeDate( (string) $filters['to'] );
		}
		if ( ! empty( $filters['employee_id'] ) ) {
			$conditions[] = 'employee_id = %d';
			$args[]       = (int) $filters['employee_id'];
		}
		$where = $conditions ? 'WHERE ' . implode( ' AND ', $conditions ) : '';
		$sql   = "SELECT * FROM {$this->attendances} {$where} ORDER BY work_date DESC, employee_id ASC";
		return (array) $this->wpdb->get_results(
			$args ? $this->wpdb->prepare( $sql, $args ) : $sql,
			ARRAY_A
		);
	}

	/**
	 * Status pending untuk satu jenis izin/cuti.
	 */
	public static function pendingStatusForType( string $type ): string {
		return $type === 'sakit' ? 'pending_sick' : 'pending_excused';
	}

	/**
	 * Jenis cuti yang disetujui yang mencakup satu tanggal, null bila
	 * tidak ada. Dipakai rekap untuk membedakan izin vs cuti pada
	 * baris berstatus excused.
	 *
	 * @param array<int, array> $approved_leaves
	 */
	public static function leaveTypeForDay( array $approved_leaves, string $date ): ?string {
		foreach ( $approved_leaves as $leave ) {
			if ( (string) $leave['start_date'] <= $date && $date <= (string) $leave['end_date'] ) {
				return (string) $leave['type'];
			}
		}
		return null;
	}

	/**
	 * Daftar tanggal Y-m-d dalam rentang inklusif. Rentang di
	 * atas MAX_LEAVE_DAYS ditolak supaya tidak ada jalur yang
	 * membuat baris/loop per hari tanpa batas (pemanggil rekap
	 * hanya memakai rentang sebulan, pengajuan izin sudah
	 * dibatasi di recordLeave()).
	 *
	 * @return string[]
	 * @throws \InvalidArgumentException Rentang terlalu panjang.
	 */
	public static function eachDateInRange( string $from, string $to ): array {
		$tz    = new \DateTimeZone( 'Asia/Jakarta' );
		$start = ( new \DateTimeImmutable( $from, $tz ) )->setTime( 0, 0, 0 );
		$end   = ( new \DateTimeImmutable( $to, $tz ) )->setTime( 0, 0, 0 );
		if ( $end >= $start && (int) $start->diff( $end )->days + 1 > self::MAX_LEAVE_DAYS ) {
			throw new \InvalidArgumentException( 'Rentang tanggal maks ' . self::MAX_LEAVE_DAYS . ' hari.' );
		}
		$days  = [];
		for ( $day = $start; $day <= $end; $day = $day->modify( '+1 day' ) ) {
			$days[] = $day->format( 'Y-m-d' );
		}
		return $days;
	}

	/**
	 * 0.17.19: pembuat pengajuan (requested_by, Migration_031) dan
	 * pemilik pengajuan (karyawan tertaut akun login lewat
	 * sb_employees.user_id — penanda pemilik untuk pengajuan lama
	 * tanpa requested_by) tidak boleh memutuskan pengajuan
	 * izin/cuti sendiri, disetujui maupun ditolak. Tanpa
	 * pengecualian Owner (Admin memegang sb_approve_leave).
	 * Penilai 0 tidak bisa dibuktikan sebagai pembuat/pemilik
	 * (pola PO M7) — handler selalu mengirim
	 * get_current_user_id() sesudah cek capability.
	 *
	 * @throws \RuntimeException
	 */
	private function assertNotSelfDecision( array $leave, int $decidedBy ): void {
		if ( $decidedBy <= 0 ) {
			return;
		}
		$requested_by = (int) ( $leave['requested_by'] ?? 0 );
		if ( $requested_by > 0 && $decidedBy === $requested_by ) {
			throw new \RuntimeException( 'Pengajuan izin/cuti harus diputuskan orang lain — pembuat pengajuan tidak boleh memutuskan pengajuannya sendiri.' );
		}
		$employee = ( new EmployeeRepository( $this->wpdb ) )->find( (int) ( $leave['employee_id'] ?? 0 ) );
		if ( $employee && (int) ( $employee['user_id'] ?? 0 ) === $decidedBy ) {
			throw new \RuntimeException( 'Pengajuan izin/cuti harus diputuskan orang lain — karyawan pemilik pengajuan tidak boleh memutuskan pengajuannya sendiri.' );
		}
	}

	private function requireEmployee( int $employeeId ): array {
		if ( $employeeId <= 0 ) {
			throw new \InvalidArgumentException( 'Karyawan tidak ditemukan.' );
		}
		$repo     = new EmployeeRepository( $this->wpdb );
		$employee = $repo->find( $employeeId );
		if ( ! $employee ) {
			throw new \InvalidArgumentException( 'Karyawan tidak ditemukan.' );
		}
		return $employee;
	}

	private function requireActiveEmployee( int $employeeId ): array {
		$employee = $this->requireEmployee( $employeeId );
		if ( (int) ( $employee['is_active'] ?? 0 ) !== 1 ) {
			throw new \InvalidArgumentException( 'Karyawan sudah tidak aktif, absensi tidak dapat dicatat.' );
		}
		return $employee;
	}

	private function normalizeDate( string $value ): string {
		$value = trim( $value );
		$date  = \DateTimeImmutable::createFromFormat( 'Y-m-d', $value, new \DateTimeZone( 'Asia/Jakarta' ) );
		if ( $date === false ) {
			throw new \InvalidArgumentException( 'Tanggal tidak valid. Gunakan format YYYY-MM-DD.' );
		}
		$date = $date->setTime( 0, 0, 0 );
		if ( $date->format( 'Y-m-d' ) !== $value ) {
			throw new \InvalidArgumentException( 'Tanggal tidak valid. Gunakan format YYYY-MM-DD.' );
		}
		return $date->format( 'Y-m-d' );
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
