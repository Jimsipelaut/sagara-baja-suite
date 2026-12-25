<?php
namespace SagaraBaja\Modules\Payroll\Services;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\Decimal;
use SagaraBaja\Core\Helpers\MoneyFormat;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Database\IdempotencyRegistry;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Sales\Services\SalesTargetService;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * PayrollService
 *
 * Penggajian bulanan (Sprint 6): komponen gaji, lembur, kasbon,
 * potongan opsional, proses gaji per periode, kunci + jurnal.
 *
 * Komponen gaji dinamis dikelola PayrollComponentService (master
 * sb_payroll_components, nilai per item di sb_payroll_item_components):
 * potongan 'tetap'/'persen_gaji' dihitung otomatis dari master saat
 * proses, potongan 'manual' diisi per item draft (0 dulu), dan tiap
 * jenis lembur punya pengali sendiri atas tarif per jam (gaji pokok /
 * pembagi 173). Pengajuan lembur tanpa jenis memakai pengali default 1.
 *
 * Invariant:
 * - Satu periode (YYYY-MM) satu proses: UNIQUE pada period di
 *   sb_payroll_periods. process() pada periode yang sama mengembalikan
 *   periode yang sudah ada (draft dihitung ulang, terkunci ditolak).
 * - Periode draft boleh dihitung ulang: rencana potongan kasbon
 *   periode itu dibuang dulu (jejak di sb_payroll_item_advances),
 *   lalu direncanakan ulang dari nol.
 * - T12 (0.17.17): potongan kasbon direncanakan saat process()
 *   (draft) tetapi BARU diterapkan ke kasbon (deducted_amount +
 *   status dipotong/lunas) saat periode dikunci, dalam transaksi
 *   kunci yang sama dengan baris periode + kasbon terkunci
 *   FOR UPDATE. Draft yang tidak jadi dikunci tidak menghanguskan
 *   potongan bulan berikutnya; kunci kedua atas rencana yang
 *   sudah dikonsumsi periode lain ditolak (proses ulang draft). Penyesuaian manual (BPJS/PPh 21/lain-lain + komponen
 *   potongan 'manual') dipertahankan per karyawan saat hitung ulang;
 *   komponen 'tetap'/'persen_gaji' selalu dihitung ulang dari master
 *   saat itu.
 * - Periode terkunci tidak bisa diubah: process(), updateDraftItem(),
 *   dan lock() kedua ditolak. Perubahan master komponen tidak pernah
 *   mengubah periode terkunci — nilainya tersimpan di sb_payroll_items
 *   + sb_payroll_item_components. Koreksi lewat penyesuaian di periode
 *   berikutnya (SOUL 4.5).
 * - Semua uang integer Rupiah. Neto tidak pernah negatif: potongan
 *   dinamis dibatasi sisa (bruto − potongan lain) dan potongan kasbon
 *   per periode dibatasi sisa, sisa kasbon yang belum lunas dibawa ke
 *   periode berikut.
 * - Jurnal gaji diposting saat kunci, dalam transaksi yang sama
 *   (0.17.11 Gel.5, M26): Dr Beban Gaji (5102) sebesar total bruto;
 *   Cr Hutang Gaji (2102) sebesar total NETO yang dibayar ke karyawan;
 *   Cr Hutang BPJS (2103) / Cr Hutang PPh 21 (2104) sebesar potongan
 *   masing-masing (hutang titipan sampai disetor); Cr Piutang
 *   Karyawan (1105) sebesar potongan kasbon; potongan lain
 *   (denda/komponen kustom) dikreditkan kembali ke 5102 karena
 *   ditahan perusahaan sehingga beban gaji bersih berkurang — bukan
 *   hutang titipan, karena tidak ada pihak ketiga yang dibayar.
 *   Akun 2103/2104/1105 dibuat Migration_027. Jurnal periode lama
 *   yang sudah terkunci TIDAK diubah.
 * - Pencairan kasbon yang disetujui dijurnal Dr Piutang Karyawan
 *   (1105) / Cr Kas (1101) saat putusan disetujui, supaya piutang
 *   itu ada dulu sebelum potongan gaji menguranginya.
 * - Persetujuan (0.17.19): pembuat pengajuan (requested_by,
 *   Migration_031) dan pemilik pengajuan (karyawan yang tertaut
 *   akun login lewat sb_employees.user_id) tidak boleh memutuskan
 *   pengajuan kasbon/lembur sendiri — penilai harus orang lain,
 *   tanpa pengecualian Owner (Admin bisa memutuskan lembur Owner,
 *   Keuangan bisa memutuskan kasbon Owner). Kasbon hanya bisa
 *   DISETUJUI untuk karyawan yang masih aktif saat diputuskan
 *   (penolakan tetap boleh). Total lembur satu karyawan dalam
 *   satu hari (diajukan + disetujui) maksimal 1440 menit, sama
 *   dengan batas per pengajuan yang sudah ada. Lembur yang
 *   tanggalnya masuk periode gaji terkunci ditolak saat diajukan
 *   dan saat disetujui — lembur itu tidak akan pernah terbayar.
 *   Periode gaji masa depan (setelah bulan berjalan) tidak bisa
 *   diproses/dikunci.
 * - SEDANG Tema 7 (0.17.35): lembur bertanggal masa depan ditolak
 *   saat diajukan dan saat disetujui; persetujuan lembur mewajibkan
 *   absensi masuk (check_in) karyawan pada tanggal lembur, dan
 *   lembur disetujui lama tanpa absensi tidak ikut dibayar saat
 *   gaji dihitung. Tarif per jam dibekukan (snapshot hourly_rate,
 *   Migration_035) saat persetujuan. Potongan otomatis yang
 *   terpotong sebagian karena sisa bruto tercatat
 *   expected_amount vs amount dan tampil di slip. BPJS/PPh 21
 *   tidak boleh dobel: kolom legacy (bpjs_amount/pph21_amount) dan
 *   komponen berkode bpjs/pph21 tidak boleh sama-sama > 0.
 * - Aturan lembur ada di konfigurasi, bukan di kode (SOUL 4.5):
 *   tarif per jam = gaji pokok / pembagi (default 173) × pengali
 *   (default 1, atau pengali jenis lembur dari master komponen).
 *   BPJS + PPh 21 opsional, default nonaktif — tanpa skema dari Owner
 *   tidak ada tarif otomatis; nilainya diisi manual per item draft
 *   bila diaktifkan.
 *
 * Waktu mengikuti konvensi repo (waktu lokal Asia/Jakarta via
 * current_time('mysql')), sama seperti AttendanceService — berbeda
 * dari SOUL 4.5 yang meminta UTC; lihat PROGRESS.md.
 */
class PayrollService {

	public const DEFAULT_OVERTIME_DIVISOR    = 173;
	public const DEFAULT_OVERTIME_MULTIPLIER = 1.0;
	public const OVERTIME_DIVISOR_OPTION     = 'sb_payroll_overtime_divisor';
	public const OVERTIME_MULTIPLIER_OPTION  = 'sb_payroll_overtime_multiplier';
	public const BPJS_ENABLED_OPTION         = 'sb_payroll_bpjs_enabled';
	public const PPH21_ENABLED_OPTION        = 'sb_payroll_pph21_enabled';
	public const EXPENSE_ACCOUNT             = '5102';
	public const PAYABLE_ACCOUNT             = '2102';
	public const BPJS_PAYABLE_ACCOUNT        = '2103';
	public const PPH21_PAYABLE_ACCOUNT       = '2104';
	public const EMPLOYEE_RECEIVABLE_ACCOUNT = '1105';

	/** Batas total lembur satu karyawan dalam satu hari (menit). */
	public const MAX_OVERTIME_MINUTES_PER_DAY = 1440;

	public const PERIOD_STATUSES   = [ 'draft', 'terkunci' ];
	public const ADVANCE_STATUSES  = [ 'diajukan', 'disetujui', 'ditolak', 'dipotong', 'lunas' ];
	public const OVERTIME_STATUSES = [ 'diajukan', 'disetujui', 'ditolak' ];

	private \wpdb $wpdb;
	private JournalService $journal;
	private PayrollComponentService $components;
	private string $periods;
	private string $items;
	private string $item_advances;
	private string $item_components;
	private string $advances;
	private string $overtimes;

	/** @var callable(): string Penyedia tanggal hari ini (Y-m-d); bisa diinjeksi tes (pola PeriodService). */
	private $today_provider;

	public function __construct( ?\wpdb $wpdb = null, ?JournalService $journal = null, ?PayrollComponentService $components = null, ?callable $today_provider = null ) {
		global $wpdb;
		$this->today_provider  = $today_provider ?? static fn(): string => substr( (string) SbTime::now(), 0, 10 );
		$this->wpdb            = $wpdb ?? $GLOBALS['wpdb'];
		$this->journal         = $journal ?? new JournalService( $this->wpdb, new NumberingService( $this->wpdb ) );
		$this->components      = $components ?? new PayrollComponentService( $this->wpdb );
		$this->periods         = $this->wpdb->prefix . 'sb_payroll_periods';
		$this->items           = $this->wpdb->prefix . 'sb_payroll_items';
		$this->item_advances   = $this->wpdb->prefix . 'sb_payroll_item_advances';
		$this->item_components = $this->wpdb->prefix . 'sb_payroll_item_components';
		$this->advances        = $this->wpdb->prefix . 'sb_cash_advances';
		$this->overtimes       = $this->wpdb->prefix . 'sb_overtime_requests';
	}

	// ── Konfigurasi lembur ─────────────────────────────────────────────────

	/**
	 * @return array{divisor:int, multiplier:float}
	 */
	public function overtimeRateConfig(): array {
		$divisor    = (int) SettingsRepository::get( self::OVERTIME_DIVISOR_OPTION, self::DEFAULT_OVERTIME_DIVISOR );
		$multiplier = (float) SettingsRepository::get( self::OVERTIME_MULTIPLIER_OPTION, self::DEFAULT_OVERTIME_MULTIPLIER );
		if ( $divisor <= 0 ) {
			$divisor = self::DEFAULT_OVERTIME_DIVISOR;
		}
		if ( $multiplier <= 0 ) {
			$multiplier = self::DEFAULT_OVERTIME_MULTIPLIER;
		}
		return [ 'divisor' => $divisor, 'multiplier' => $multiplier ];
	}

	/**
	 * Tarif lembur per jam (integer Rupiah, dibulatkan sekali).
	 */
	public function overtimeHourlyRate( int $baseSalary ): int {
		if ( $baseSalary <= 0 ) {
			return 0;
		}
		$config = $this->overtimeRateConfig();
		// SEDANG Tema 8 (0.17.36): pengali desimal berskala.
		return Decimal::divRoundHalfUp( $baseSalary * Decimal::toScaled( $config['multiplier'] ), $config['divisor'] * Decimal::SCALE );
	}

	/**
	 * Tarif lembur per jam untuk satu jenis lembur: pembagi tetap dari
	 * konfigurasi global (173), pengali dari komponen; komponen kosong
	 * atau pengalinya tidak valid memakai pengali konfigurasi global.
	 */
	public function overtimeHourlyRateForComponent( int $baseSalary, ?array $component ): int {
		if ( $baseSalary <= 0 ) {
			return 0;
		}
		$config     = $this->overtimeRateConfig();
		$multiplier = $component !== null ? (float) ( $component['calc_value'] ?? 0 ) : 0;
		if ( $multiplier <= 0 ) {
			$multiplier = $config['multiplier'];
		}
		return Decimal::divRoundHalfUp( $baseSalary * Decimal::toScaled( $multiplier ), $config['divisor'] * Decimal::SCALE );
	}

	public function bpjsEnabled(): bool { return false; } // 0.18.13: BPJS dihapus atas perintah user.

	public function pph21Enabled(): bool { return false; } // 0.18.13: PPh21 dihapus atas perintah user.

	// ── Gaji pokok ─────────────────────────────────────────────────────────

	/**
	 * @throws \InvalidArgumentException
	 */
	public function setBaseSalary( int $employeeId, int $amount ): void {
		if ( $amount < 0 ) {
			throw new \InvalidArgumentException( 'Gaji pokok tidak boleh negatif.' );
		}
		$employee = $this->requireActiveEmployee( $employeeId );
		$repo     = new EmployeeRepository( $this->wpdb );
		$repo->update( $employeeId, [ 'base_salary' => $amount ] );
		AuditLogger::log(
			'payroll_set_base_salary',
			'employee',
			(string) ( $employee['employee_code'] ?? $employeeId ),
			[ 'base_salary' => (int) ( $employee['base_salary'] ?? 0 ) ],
			[ 'base_salary' => $amount, 'changed_by' => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0 ]
		);
		ChangeLog::note( 'payroll', 'Gaji pokok ' . (string) ( $employee['name'] ?? 'karyawan' ) . ' diatur ke ' . MoneyFormat::rupiah( $amount ) . '.' );
		DataVersion::bump( 'payroll' );
	}

	// ── Lembur ─────────────────────────────────────────────────────────────

	/**
	 * Ajukan lembur. $componentId = jenis lembur dari master komponen
	 * (null = lembur biasa, pengali default 1 seperti perilaku lama).
	 * Jenis yang tidak ada, bukan jenis lembur, atau sudah nonaktif
	 * ditolak — pengajuan baru hanya boleh memakai jenis yang aktif.
	 *
	 * @throws \InvalidArgumentException
	 */
	public function requestOvertime( int $employeeId, string $workDate, int $minutes, ?string $reason = null, ?int $componentId = null, ?int $requestedBy = null, ?string $idempotencyKey = null ): int {
		$employee = $this->requireActiveEmployee( $employeeId );
		$date = $this->normalizeDate( $workDate );
		if ( $minutes <= 0 ) {
			throw new \InvalidArgumentException( 'Durasi lembur harus lebih dari 0 menit.' );
		}
		if ( $minutes > self::MAX_OVERTIME_MINUTES_PER_DAY ) {
			throw new \InvalidArgumentException( 'Durasi lembur tidak boleh lebih dari 24 jam dalam sehari.' );
		}
		// 0.17.19: lembur pada periode gaji terkunci tidak akan
		// pernah terbayar — tolak di muka dengan pesan jelas,
		// bukan diterima lalu hilang diam-diam.
		$this->assertOvertimePeriodNotLocked( $date );
		// SEDANG Tema 7 (0.17.35): lembur masa depan ditolak —
		// pekerjaan yang belum terjadi tidak bisa diajukan apalagi
		// dibayar; ajukan sesudah tanggalnya tiba dan absensi
		// masuk tercatat.
		$this->assertOvertimeNotFuture( $date );
		// T-10 (0.17.26): klaim kunci idempotensi SEBELUM cek
		// kumulatif — kiriman ulang mengembalikan pengajuan asal,
		// bukan ditolak batas 24 jam oleh pengajuannya sendiri
		// atau tercatat dua kali.
		$idem_key = IdempotencyRegistry::normalizeKey( $idempotencyKey );
		Transaction::begin( $this->wpdb );
		try {
		$registry = new IdempotencyRegistry( $this->wpdb );
		if ( $idem_key !== null ) {
			$existing_id = $registry->claim( 'overtime_request', $idem_key, (int) $requestedBy );
			if ( $existing_id !== null ) {
				Transaction::commit( $this->wpdb );
				return $existing_id;
			}
		}
		// 0.17.19: batas 24 jam berlaku kumulatif per hari, bukan
		// per pengajuan — dua pengajuan 20 jam di hari yang sama
		// tidak boleh lolos berdua.
		$existing_minutes = $this->overtimeMinutesForDay( $employeeId, $date, [ 'diajukan', 'disetujui' ] );
		if ( $existing_minutes + $minutes > self::MAX_OVERTIME_MINUTES_PER_DAY ) {
			throw new \InvalidArgumentException( "Total lembur karyawan pada {$date} akan menjadi " . ( $existing_minutes + $minutes ) . ' menit (sudah ada ' . $existing_minutes . ' menit diajukan/disetujui) — melebihi batas ' . self::MAX_OVERTIME_MINUTES_PER_DAY . ' menit (24 jam) dalam sehari.' );
		}
		if ( $componentId !== null ) {
			$component = $this->components->getComponent( $componentId );
			if ( $component === null ) {
				throw new \InvalidArgumentException( 'Jenis lembur tidak ditemukan.' );
			}
			if ( (string) ( $component['kind'] ?? '' ) !== 'lembur' ) {
				throw new \InvalidArgumentException( 'Komponen yang dipilih bukan jenis lembur.' );
			}
			if ( (int) ( $component['is_active'] ?? 0 ) !== 1 ) {
				throw new \InvalidArgumentException( 'Jenis lembur sudah tidak aktif.' );
			}
		}

		$now    = $this->now();
		$data   = [
			'employee_id'  => $employeeId,
			'work_date'    => $date,
			'minutes'      => $minutes,
			'component_id' => $componentId,
			'reason'       => $reason !== null && trim( $reason ) !== '' ? trim( $reason ) : null,
			'status'       => 'diajukan',
			'decided_by'   => null,
			'decided_at'   => null,
			'created_at'   => $now,
			'updated_at'   => $now,
		];
		if ( $requestedBy !== null && $requestedBy > 0 ) {
			$data['requested_by'] = $requestedBy;
		}
		$result = $this->wpdb->insert( $this->overtimes, $data );

		if ( $result === false ) {
			throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan pengajuan lembur.' );
		}
		// 0.17.21 (RENDAH): insert_id sebelum ChangeLog/DataVersion.
		$new_id = (int) $this->wpdb->insert_id;
		if ( $idem_key !== null ) {
			$registry->complete( 'overtime_request', $idem_key, $new_id );
		}
		Transaction::commit( $this->wpdb );
		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
		ChangeLog::note( 'payroll', 'Pengajuan lembur atas nama ' . (string) ( $employee['name'] ?? 'karyawan' ) . " ({$date}, {$minutes} menit) diajukan." );
		DataVersion::bump( 'payroll' );
		return $new_id;
	}

	/**
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function decideOvertime( int $overtimeId, string $decision, int $decidedBy ): void {
		if ( $decision !== 'disetujui' && $decision !== 'ditolak' ) {
			throw new \InvalidArgumentException( 'Keputusan harus disetujui atau ditolak.' );
		}
		$row = $this->findOvertimeRequest( $overtimeId );
		if ( ! $row ) {
			throw new \InvalidArgumentException( 'Pengajuan lembur tidak ditemukan.' );
		}
		if ( (string) ( $row['status'] ?? '' ) !== 'diajukan' ) {
			throw new \RuntimeException( 'Pengajuan lembur sudah diputuskan sebelumnya.' );
		}
		$this->assertNotSelfDecision( $row, $decidedBy, 'lembur' );
		$snapshot_rate = null;
		if ( $decision === 'disetujui' ) {
			// SEDANG Tema 7 (0.17.35): baris lama bertanggal masa
			// depan tidak boleh disetujui, dan persetujuan
			// mewajibkan absensi masuk pada tanggal lembur —
			// lembur tanpa kehadiran tercatat tidak dibayar.
			// Penolakan tetap boleh untuk keduanya.
			$this->assertOvertimeNotFuture( (string) ( $row['work_date'] ?? '' ) );
			$this->assertAttendanceForOvertime( (int) ( $row['employee_id'] ?? 0 ), (string) ( $row['work_date'] ?? '' ) );
			// Periode gaji tanggal lembur bisa terkunci SESUDAH
			// pengajuan dibuat — persetujuan sesudah itu tidak
			// akan terbayar, jadi ditolak (penolakan tetap boleh).
			$this->assertOvertimePeriodNotLocked( (string) ( $row['work_date'] ?? '' ) );
			// Batas kumulatif harian juga dijaga saat menyetujui,
			// untuk baris lama yang masuk sebelum batas kumulatif
			// ada: yang dihitung total yang DISETUJUI hari itu
			// (yang akan dibayar) termasuk pengajuan ini.
			$approved_minutes = $this->overtimeMinutesForDay( (int) ( $row['employee_id'] ?? 0 ), (string) ( $row['work_date'] ?? '' ), [ 'disetujui' ] );
			if ( $approved_minutes + (int) ( $row['minutes'] ?? 0 ) > self::MAX_OVERTIME_MINUTES_PER_DAY ) {
				throw new \RuntimeException( "Total lembur yang disetujui pada {$row['work_date']} akan menjadi " . ( $approved_minutes + (int) ( $row['minutes'] ?? 0 ) ) . ' menit — melebihi batas ' . self::MAX_OVERTIME_MINUTES_PER_DAY . ' menit (24 jam) dalam sehari.' );
			}
		}

		if ( $decision === 'disetujui' ) {
			// SEDANG Tema 7 (0.17.35): bekukan tarif per jam saat
			// persetujuan — titik hak lembur lahir. Gaji pokok,
			// pembagi/pengali konfigurasi, dan pengali jenis
			// lembur sesudah ini tidak mengubah nilai lembur yang
			// sudah disetujui (termasuk bila jenisnya dinonaktifkan).
			$ot_emp    = ( new EmployeeRepository( $this->wpdb ) )->find( (int) ( $row['employee_id'] ?? 0 ) );
			$base      = max( 0, (int) ( $ot_emp['base_salary'] ?? 0 ) );
			$component = ! empty( $row['component_id'] ) ? $this->components->getComponent( (int) $row['component_id'] ) : null;
			if ( $component !== null && (string) ( $component['kind'] ?? '' ) === 'lembur' ) {
				$snapshot_rate = $this->overtimeHourlyRateForComponent( $base, $component );
			} else {
				$snapshot_rate = $this->overtimeHourlyRate( $base );
			}
		}
		$update = [
			'status'     => $decision,
			'decided_by' => $decidedBy,
			'decided_at' => $this->now(),
			'updated_at' => $this->now(),
		];
		if ( $snapshot_rate !== null ) {
			$update['hourly_rate'] = $snapshot_rate;
		}
		// 0.17.18: guard status atomik — keputusan kedua ditolak.
		WriteGuard::mustAffect(
			$this->wpdb->update( $this->overtimes, $update, [ 'id' => $overtimeId, 'status' => 'diajukan' ] ),
			$this->wpdb,
			'Pengajuan lembur sudah diputuskan sebelumnya'
		);
		$ot_employee = ( new EmployeeRepository( $this->wpdb ) )->find( (int) ( $row['employee_id'] ?? 0 ) );
		ChangeLog::note( 'payroll', 'Pengajuan lembur atas nama ' . (string) ( $ot_employee['name'] ?? 'karyawan' ) . " ({$row['work_date']}) {$decision}." );
		DataVersion::bump( 'payroll' );
	}

	public function findOvertimeRequest( int $id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->overtimes} WHERE id = %d", $id ),
			ARRAY_A
		);
		return $row ?: null;
	}

	public function listOvertimeRequests( ?string $status = null ): array {
		if ( $status !== null ) {
			if ( ! in_array( $status, self::OVERTIME_STATUSES, true ) ) {
				throw new \InvalidArgumentException( 'Status pengajuan lembur tidak dikenal.' );
			}
			return (array) $this->wpdb->get_results(
				$this->wpdb->prepare( "SELECT * FROM {$this->overtimes} WHERE status = %s ORDER BY work_date ASC, id ASC", $status ),
				ARRAY_A
			);
		}
		return (array) $this->wpdb->get_results(
			"SELECT * FROM {$this->overtimes} ORDER BY work_date ASC, id ASC",
			ARRAY_A
		);
	}

	/**
	 * Total menit lembur yang disetujui untuk satu karyawan dalam rentang.
	 */
	public function approvedOvertimeMinutes( int $employeeId, string $from, string $to ): int {
		$from = $this->normalizeDate( $from );
		$to   = $this->normalizeDate( $to );
		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->overtimes} WHERE employee_id = %d AND status = 'disetujui' AND work_date >= %s AND work_date <= %s ORDER BY work_date ASC",
				$employeeId, $from, $to
			),
			ARRAY_A
		);
		$total = 0;
		foreach ( $rows as $row ) {
			// SEDANG Tema 7 (0.17.35): lembur disetujui lama tanpa
			// absensi masuk pada tanggalnya tidak ikut dibayar.
			if ( ! $this->hasAttendanceCheckIn( $employeeId, (string) ( $row['work_date'] ?? '' ) ) ) {
				continue;
			}
			$total += (int) ( $row['minutes'] ?? 0 );
		}
		return $total;
	}

	/**
	 * Menit lembur yang disetujui, dikelompokkan per jenis lembur.
	 * component_id null = lembur biasa (pengali default).
	 *
	 * @return array<int, array{component_id:int|null, minutes:int, hourly_rate:int|null}>
	 */
	public function approvedOvertimeByComponent( int $employeeId, string $from, string $to ): array {
		$from = $this->normalizeDate( $from );
		$to   = $this->normalizeDate( $to );
		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->overtimes} WHERE employee_id = %d AND status = 'disetujui' AND work_date >= %s AND work_date <= %s ORDER BY work_date ASC",
				$employeeId, $from, $to
			),
			ARRAY_A
		);
		$grouped = [];
		foreach ( $rows as $row ) {
			// SEDANG Tema 7 (0.17.35): tanpa absensi masuk pada
			// tanggal lembur, lembur disetujui lama tidak dibayar.
			if ( ! $this->hasAttendanceCheckIn( $employeeId, (string) ( $row['work_date'] ?? '' ) ) ) {
				continue;
			}
			$cid  = isset( $row['component_id'] ) && $row['component_id'] !== null && $row['component_id'] !== '' ? (int) $row['component_id'] : null;
			// Kelompok dipisah juga per snapshot tarif: dua
			// persetujuan sejenis dengan tarif beku berbeda tidak
			// boleh tercampur jadi satu tarif.
			$rate = isset( $row['hourly_rate'] ) && $row['hourly_rate'] !== null && $row['hourly_rate'] !== '' ? (int) $row['hourly_rate'] : null;
			$found = false;
			foreach ( $grouped as &$group ) {
				if ( $group['component_id'] === $cid && $group['hourly_rate'] === $rate ) {
					$group['minutes'] += (int) ( $row['minutes'] ?? 0 );
					$found = true;
					break;
				}
			}
			unset( $group );
			if ( ! $found ) {
				$grouped[] = [ 'component_id' => $cid, 'minutes' => (int) ( $row['minutes'] ?? 0 ), 'hourly_rate' => $rate ];
			}
		}
		return $grouped;
	}

	// ── Kasbon ─────────────────────────────────────────────────────────────

	/**
	 * @throws \InvalidArgumentException
	 */
	public function requestCashAdvance( int $employeeId, int $amount, string $requestDate, ?string $reason = null, ?int $requestedBy = null, ?string $idempotencyKey = null ): int {
		$employee = $this->requireActiveEmployee( $employeeId );
		$date = $this->normalizeDate( $requestDate );
		if ( $amount <= 0 ) {
			throw new \InvalidArgumentException( 'Jumlah kasbon harus lebih dari 0.' );
		}

		// T-10 (0.17.26): submit dobel mengembalikan pengajuan
		// kasbon asal, bukan dua pengajuan.
		$idem_key = IdempotencyRegistry::normalizeKey( $idempotencyKey );
		Transaction::begin( $this->wpdb );
		try {
		$registry = new IdempotencyRegistry( $this->wpdb );
		if ( $idem_key !== null ) {
			$existing_id = $registry->claim( 'cash_advance_request', $idem_key, (int) $requestedBy );
			if ( $existing_id !== null ) {
				Transaction::commit( $this->wpdb );
				return $existing_id;
			}
		}

		$now    = $this->now();
		$data   = [
			'employee_id'     => $employeeId,
			'amount'          => $amount,
			'deducted_amount' => 0,
			'request_date'    => $date,
			'reason'          => $reason !== null && trim( $reason ) !== '' ? trim( $reason ) : null,
			'status'          => 'diajukan',
			'decided_by'      => null,
			'decided_at'      => null,
			'deducted_period' => null,
			'created_at'      => $now,
			'updated_at'      => $now,
		];
		if ( $requestedBy !== null && $requestedBy > 0 ) {
			$data['requested_by'] = $requestedBy;
		}
		$result = $this->wpdb->insert( $this->advances, $data );

		if ( $result === false ) {
			throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan pengajuan kasbon.' );
		}
		// 0.17.21 (RENDAH): insert_id sebelum ChangeLog/DataVersion.
		$new_id = (int) $this->wpdb->insert_id;
		if ( $idem_key !== null ) {
			$registry->complete( 'cash_advance_request', $idem_key, $new_id );
		}
		Transaction::commit( $this->wpdb );
		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
		ChangeLog::note( 'payroll', 'Pengajuan kasbon atas nama ' . (string) ( $employee['name'] ?? 'karyawan' ) . ' sebesar ' . MoneyFormat::rupiah( $amount ) . ' diajukan.' );
		DataVersion::bump( 'payroll' );
		return $new_id;
	}

	/**
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function decideCashAdvance( int $advanceId, string $decision, int $decidedBy, string $sourceAccount = 'kas' ): void {
		if ( $decision !== 'disetujui' && $decision !== 'ditolak' ) {
			throw new \InvalidArgumentException( 'Keputusan harus disetujui atau ditolak.' );
		}
		// 0.17.21 (RENDAH audit 8 Des 2026): sumber pencairan
		// kasbon bisa dipilih Kas (1101, default seperti dulu)
		// atau Bank (1102) — sebelumnya selalu Kas walau uangnya
		// ditransfer dari bank.
		$source_code = match ( strtolower( trim( $sourceAccount ) ) ) {
			'kas'  => '1101',
			'bank' => '1102',
			default => throw new \InvalidArgumentException( 'Sumber pencairan kasbon harus kas atau bank.' ),
		};
		// 0.17.21 (RENDAH audit 8 Des 2026): sumber pencairan
		// kasbon bisa dipilih Kas (1101, default seperti dulu)
		// atau Bank (1102) — sebelumnya selalu Kas walau uangnya
		// ditransfer dari bank.
		$source_code = match ( strtolower( trim( $sourceAccount ) ) ) {
			'kas'  => '1101',
			'bank' => '1102',
			default => throw new \InvalidArgumentException( 'Sumber pencairan kasbon harus kas atau bank.' ),
		};
		$row = $this->findCashAdvance( $advanceId );
		if ( ! $row ) {
			throw new \InvalidArgumentException( 'Pengajuan kasbon tidak ditemukan.' );
		}
		if ( (string) ( $row['status'] ?? '' ) !== 'diajukan' ) {
			throw new \RuntimeException( 'Pengajuan kasbon sudah diputuskan sebelumnya.' );
		}
		$this->assertNotSelfDecision( $row, $decidedBy, 'kasbon' );
		if ( $decision === 'disetujui' ) {
			// 0.17.19: karyawan bisa nonaktif SESUDAH mengajukan —
			// kasbonnya tidak boleh dicairkan (tidak ada gaji
			// berikutnya untuk memotongnya). Penolakan tetap boleh
			// agar pengajuan lama bisa dibersihkan.
			$employee = ( new EmployeeRepository( $this->wpdb ) )->find( (int) ( $row['employee_id'] ?? 0 ) );
			if ( ! $employee ) {
				throw new \InvalidArgumentException( 'Karyawan pengaju kasbon tidak ditemukan.' );
			}
			if ( (int) ( $employee['is_active'] ?? 0 ) !== 1 ) {
				throw new \RuntimeException( 'Kasbon tidak dapat disetujui: karyawan sudah tidak aktif.' );
			}
		}
		$amount      = max( 0, (int) ( $row['amount'] ?? 0 ) );
		$ca_employee = ( new EmployeeRepository( $this->wpdb ) )->find( (int) ( $row['employee_id'] ?? 0 ) );
		$emp_name    = (string) ( $ca_employee['name'] ?? 'karyawan' );

		// 0.17.11 Gel.5 (M26): kasbon yang disetujui berarti uang keluar
		// ke karyawan — dicatat sebagai piutang karyawan (Dr 1105)
		// lawan Kas (Cr 1101), dalam transaksi yang sama dengan
		// perubahan status, supaya potongan gaji nanti benar-benar
		// mengurangi piutang yang sudah ada. Gagal menjurnal =
		// putusan batal. Penolakan tidak menjurnal apa pun.
		Transaction::begin( $this->wpdb );
		try {
			// Kasbon disetujui berjurnal hari ini — periode tertutup
			// menolak sebelum status berubah (0.17.18).
			if ( $decision === 'disetujui' ) {
				$this->journal->assertPeriodOpen( substr( $this->now(), 0, 10 ) );
			}
			// 0.17.18: guard status atomik — jurnal kasbon hanya
			// terposting bila keputusan INI yang menang; keputusan
			// kedua ditolak dan tidak menjurnal.
			WriteGuard::mustAffect(
				$this->wpdb->update( $this->advances, [
					'status'     => $decision,
					'decided_by' => $decidedBy,
					'decided_at' => $this->now(),
					'updated_at' => $this->now(),
				], [ 'id' => $advanceId, 'status' => 'diajukan' ] ),
				$this->wpdb,
				'Pengajuan kasbon sudah diputuskan sebelumnya'
			);

			if ( $decision === 'disetujui' && $amount > 0 ) {
				$this->journal->post(
					'cash_advance',
					$advanceId,
					substr( $this->now(), 0, 10 ),
					[
						[ 'account_code' => self::EMPLOYEE_RECEIVABLE_ACCOUNT, 'debit' => $amount, 'credit' => 0 ],
						[ 'account_code' => $source_code, 'debit' => 0, 'credit' => $amount ],
					],
					"Pencairan kasbon {$emp_name}",
					$decidedBy
				);
			}
			Transaction::commit( $this->wpdb );
		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}

		ChangeLog::note( 'payroll', 'Pengajuan kasbon atas nama ' . $emp_name . ' sebesar ' . MoneyFormat::rupiah( $amount ) . " {$decision}" . ( $decision === 'disetujui' ? ' (dicairkan dari ' . ( $source_code === '1102' ? 'Bank' : 'Kas' ) . ')' : '' ) . '.' );
		DataVersion::bump( 'payroll' );
	}

	public function findCashAdvance( int $id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->advances} WHERE id = %d", $id ),
			ARRAY_A
		);
		return $row ?: null;
	}

	public function listCashAdvances( ?string $status = null ): array {
		if ( $status !== null ) {
			if ( ! in_array( $status, self::ADVANCE_STATUSES, true ) ) {
				throw new \InvalidArgumentException( 'Status kasbon tidak dikenal.' );
			}
			return (array) $this->wpdb->get_results(
				$this->wpdb->prepare( "SELECT * FROM {$this->advances} WHERE status = %s ORDER BY request_date ASC, id ASC", $status ),
				ARRAY_A
			);
		}
		return (array) $this->wpdb->get_results(
			"SELECT * FROM {$this->advances} ORDER BY request_date ASC, id ASC",
			ARRAY_A
		);
	}

	// ── Periode & pratinjau ────────────────────────────────────────────────

	public function findPeriod( string $period ): ?array {
		$period = $this->normalizePeriod( $period );
		$row    = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->periods} WHERE period = %s", $period ),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Baris periode terkunci FOR UPDATE (T12) — dipakai process()
	 * dan lock() agar dua proses/kunci bersamaan atas periode yang
	 * sama tidak saling menimpa rencana/penerapan kasbon.
	 */
	private function findPeriodForUpdate( string $period ): ?array {
		$period = $this->normalizePeriod( $period );
		$row    = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->periods} WHERE period = %s FOR UPDATE", $period ),
			ARRAY_A
		);
		return $row ?: null;
	}

	public function getPeriod( int $id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->periods} WHERE id = %d", $id ),
			ARRAY_A
		);
		return $row ?: null;
	}

	public function listPeriods(): array {
		return (array) $this->wpdb->get_results(
			"SELECT * FROM {$this->periods} ORDER BY period DESC",
			ARRAY_A
		);
	}

	public function listItems( int $periodId ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->items} WHERE period_id = %d ORDER BY name ASC", $periodId ),
			ARRAY_A
		);
	}

	public function findItem( int $id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->items} WHERE id = %d", $id ),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Pratinjau gaji satu periode — murni hitung, tanpa menulis apa pun.
	 * Boleh dihitung ulang kapan pun, termasuk untuk periode terkunci
	 * (hasilnya hanya tampilan; yang tersimpan tidak berubah).
	 *
	 * @return array{period:string, items:array, total_gross:int, total_deductions:int, total_net:int}
	 * @throws \InvalidArgumentException
	 */
	public function preview( string $period ): array {
		$period      = $this->normalizePeriod( $period );
		[ $from, $to ] = $this->monthRange( $period );

		$items = [];
		foreach ( $this->employeesForPeriod( $from, $to ) as $employee ) {
			$computed = $this->computeEmployeePay( $employee, $from, $to, [] );
			$sim      = $this->simulateCashAdvanceDeduction(
				(int) $employee['id'],
				(int) $computed['gross'] - (int) $computed['total_deductions']
			);
			$computed['cash_advance_deduction'] = $sim['total'];
			$computed['total_deductions']      += $sim['total'];
			$computed['net']                   -= $sim['total'];
			$computed['advances']               = $sim['advances'];
			$items[] = $computed;
		}

		return [
			'period'           => $period,
			'items'            => $items,
			'total_gross'      => array_sum( array_column( $items, 'gross' ) ),
			'total_deductions' => array_sum( array_column( $items, 'total_deductions' ) ),
			'total_net'        => array_sum( array_column( $items, 'net' ) ),
		];
	}

	// ── Proses & kunci ─────────────────────────────────────────────────────

	/**
	 * Proses gaji satu periode menjadi draft. Idempoten: periode draft
	 * yang sudah ada dihitung ulang (rencana kasbon dibuang dulu);
	 * periode terkunci ditolak. T12: process() hanya MERENCANAKAN
	 * potongan kasbon (sb_payroll_item_advances) — status kasbon
	 * baru berubah saat lock().
	 *
	 * @return array Baris periode ditambah kunci 'items'.
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function process( string $period, int $createdBy = 0 ): array {
		$period       = $this->normalizePeriod( $period );
		$this->assertPeriodNotFuture( $period );
		[ $from, $to ] = $this->monthRange( $period );

		Transaction::begin( $this->wpdb );
		try {
			$existing = $this->findPeriodForUpdate( $period );
			if ( $existing !== null && (string) ( $existing['status'] ?? '' ) === 'terkunci' ) {
				throw new \RuntimeException( "Periode {$period} sudah terkunci — tidak dapat diproses ulang." );
			}

			$manual = [];
			if ( $existing !== null ) {
				foreach ( $this->listItems( (int) $existing['id'] ) as $old ) {
					$manual[ (int) $old['employee_id'] ] = [
						'bpjs_amount'     => (int) ( $old['bpjs_amount'] ?? 0 ),
						'pph21_amount'    => (int) ( $old['pph21_amount'] ?? 0 ),
						'other_deduction' => (int) ( $old['other_deduction'] ?? 0 ),
						'components'      => $this->preservedManualComponents( (int) $old['id'] ),
					];
					$this->reverseItemAdvances( (int) $old['id'], $period );
					$this->deleteItemComponents( (int) $old['id'] );
				}
				WriteGuard::mustSucceed(
					$this->wpdb->delete( $this->items, [ 'period_id' => (int) $existing['id'] ] ),
					$this->wpdb,
					'Gagal menghapus item gaji lama saat proses ulang'
				);
				$period_id = (int) $existing['id'];
			} else {
				$now    = $this->now();
				$result = $this->wpdb->insert( $this->periods, [
					'period'           => $period,
					'status'           => 'draft',
					'total_gross'      => 0,
					'total_deductions' => 0,
					'total_net'        => 0,
					'journal_id'       => null,
					'locked_by'        => null,
					'locked_at'        => null,
					'created_at'       => $now,
					'updated_at'       => $now,
				] );
				if ( $result === false ) {
					throw SafeError::dbException( $this->wpdb, 'Gagal membuat periode gaji.' );
				}
				$period_id = (int) $this->wpdb->insert_id;
			}

			foreach ( $this->employeesForPeriod( $from, $to ) as $employee ) {
				$computed = $this->computeEmployeePay(
					$employee,
					$from,
					$to,
					$manual[ (int) $employee['id'] ] ?? []
				);
				$item_id  = $this->insertItem( $period_id, $computed );
				$this->planCashAdvances(
					(int) $employee['id'],
					(int) $computed['gross'] - (int) $computed['total_deductions'],
					$period,
					$item_id
				);
				$this->finalizeItemTotals( $item_id );
			}

			$this->refreshPeriodTotals( $period_id );

			$created = $this->getPeriod( $period_id );
			if ( $created === null ) {
				throw new \RuntimeException( 'Periode gaji tersimpan tetapi tidak dapat dibaca kembali.' );
			}
			$created['items'] = $this->listItems( $period_id );

			AuditLogger::log(
				'payroll_process',
				'payroll_period',
				$period,
				$existing !== null ? [ 'status' => 'draft' ] : null,
				[ 'total_gross' => (int) $created['total_gross'], 'total_net' => (int) $created['total_net'], 'items' => count( $created['items'] ) ]
			);

			ChangeLog::note( 'payroll', "Payroll periode {$period} diproses — " . count( $created['items'] ) . ' karyawan, total bersih ' . MoneyFormat::rupiah( (int) $created['total_net'] ) . '.' );
			DataVersion::bump( 'payroll' );
			Transaction::commit( $this->wpdb );
			return $created;

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	/**
	 * Kunci periode: item menjadi final dan jurnal gaji diposting.
	 * Kunci kedua ditolak. Jurnal gagal (mis. periode akuntansi sudah
	 * ditutup) membatalkan seluruh penguncian.
	 *
	 * @return array Baris periode ditambah kunci 'items'.
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function lock( string $period, int $lockedBy = 0 ): array {
		$period = $this->normalizePeriod( $period );
		$this->assertPeriodNotFuture( $period );
		[ , $to ] = $this->monthRange( $period );

		Transaction::begin( $this->wpdb );
		try {
			// T12: kunci baris periode — dua kunci bersamaan tidak
			// bisa sama-sama menerapkan rencana kasbon yang sama.
			$row = $this->findPeriodForUpdate( $period );
			if ( $row === null ) {
				throw new \InvalidArgumentException( "Periode gaji {$period} belum diproses." );
			}
			if ( (string) ( $row['status'] ?? '' ) === 'terkunci' ) {
				throw new \RuntimeException( "Periode gaji {$period} sudah terkunci." );
			}
			$period_id  = (int) $row['id'];
			// Kunci bruto Rp0 tidak berjurnal — kunci periode
			// akuntansi tetap berlaku untuk akhir periode gaji
			// (0.17.18).
			$this->journal->assertPeriodOpen( $to );
			$items      = $this->listItems( $period_id );
			// T12: terapkan rencana potongan kasbon SEKARANG (bukan
			// saat draft) — dalam transaksi kunci yang sama; gagal
			// di sini membatalkan seluruh penguncian.
			$this->applyPlannedAdvances( $period_id, $period );
			$total_gross = array_sum( array_column( $items, 'gross' ) );
			$totals      = $this->deductionTotals( $items );

			$journal_id = null;
			if ( $total_gross > 0 ) {
				$lines = [
					[ 'account_code' => self::EXPENSE_ACCOUNT, 'debit' => $total_gross, 'credit' => 0 ],
				];
				// 0.17.11 Gel.5 (M26): potongan tidak lagi mengendap di
				// Hutang Gaji — tiap jenis punya akun tujuan sendiri;
				// baris yang 0 tidak dibuat (JournalService menolak
				// baris 0/0). Neto + BPJS + PPh 21 + kasbon + lain-lain
				// sama persis dengan bruto, jadi jurnal tetap balance.
				if ( $totals['net'] > 0 ) {
					$lines[] = [ 'account_code' => self::PAYABLE_ACCOUNT, 'debit' => 0, 'credit' => $totals['net'] ];
				}
				if ( $totals['bpjs'] > 0 ) {
					$lines[] = [ 'account_code' => self::BPJS_PAYABLE_ACCOUNT, 'debit' => 0, 'credit' => $totals['bpjs'] ];
				}
				if ( $totals['pph21'] > 0 ) {
					$lines[] = [ 'account_code' => self::PPH21_PAYABLE_ACCOUNT, 'debit' => 0, 'credit' => $totals['pph21'] ];
				}
				if ( $totals['kasbon'] > 0 ) {
					$lines[] = [ 'account_code' => self::EMPLOYEE_RECEIVABLE_ACCOUNT, 'debit' => 0, 'credit' => $totals['kasbon'] ];
				}
				if ( $totals['other'] > 0 ) {
					$lines[] = [ 'account_code' => self::EXPENSE_ACCOUNT, 'debit' => 0, 'credit' => $totals['other'] ];
				}
				$journal = $this->journal->post(
					'payroll',
					$period_id,
					$to,
					$lines,
					"Gaji periode {$period}",
					$lockedBy
				);
				$journal_id = (int) $journal['id'];
			}

			$now = $this->now();
			WriteGuard::mustAffect(
				$this->wpdb->update( $this->periods, [
					'status'     => 'terkunci',
					'journal_id' => $journal_id,
					'locked_by'  => $lockedBy > 0 ? $lockedBy : null,
					'locked_at'  => $now,
					'updated_at' => $now,
				], [ 'id' => $period_id, 'status' => (string) ( $row['status'] ?? 'draft' ) ] ),
				$this->wpdb,
				'Gagal mengunci periode gaji — statusnya tidak berubah'
			);
			WriteGuard::mustSucceed(
				$this->wpdb->update( $this->items, [
					'status'     => 'terkunci',
					'updated_at' => $now,
				], [ 'period_id' => $period_id ] ),
				$this->wpdb,
				'Gagal mengunci item gaji'
			);

			$locked = $this->getPeriod( $period_id );
			if ( $locked === null ) {
				throw new \RuntimeException( 'Periode gaji terkunci tetapi tidak dapat dibaca kembali.' );
			}
			$locked['items'] = $this->listItems( $period_id );

			AuditLogger::log(
				'payroll_lock',
				'payroll_period',
				$period,
				[ 'status' => 'draft' ],
				[ 'status' => 'terkunci', 'journal_id' => $journal_id, 'total_gross' => $total_gross, 'total_net' => $totals['net'], 'bpjs' => $totals['bpjs'], 'pph21' => $totals['pph21'], 'kasbon' => $totals['kasbon'], 'other_deductions' => $totals['other'] ]
			);

			ChangeLog::note( 'payroll', "Payroll periode {$period} dikunci — total bruto " . MoneyFormat::rupiah( (int) $total_gross ) . '.' );
			DataVersion::bump( 'payroll' );
			Transaction::commit( $this->wpdb );
			return $locked;

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	/**
	 * Rincian potongan satu periode, dikelompokkan per akun tujuan
	 * jurnal (0.17.11 Gel.5, M26).
	 *
	 * Sumber angka mengikuti definisi total potongan yang sama dengan
	 * finalizeItemTotals(): kolom kasbon/BPJS/PPh 21/lain-lain di
	 * sb_payroll_items + komponen potongan dinamis di
	 * sb_payroll_item_components. Neto + BPJS + PPh 21 + kasbon +
	 * lain-lain harus sama persis dengan bruto — bila tidak, jurnal
	 * di lock() tidak balance dan penguncian gagal (bukan dikoreksi
	 * diam-diam).
	 *
	 * @param array<int, array> $items Baris sb_payroll_items periode itu.
	 * @return array{bpjs:int, pph21:int, kasbon:int, other:int, net:int}
	 */
	private function deductionTotals( array $items ): array {
		$bpjs   = 0;
		$pph21  = 0;
		$kasbon = 0;
		$other  = 0;
		$net    = 0;
		foreach ( $items as $item ) {
			$other += max( 0, (int) ( $item['bpjs_amount'] ?? 0 ) ) + max( 0, (int) ( $item['pph21_amount'] ?? 0 ) ); // 0.18.13: sisa lama ke lain-lain agar jurnal balance.
			$kasbon += max( 0, (int) ( $item['cash_advance_deduction'] ?? 0 ) );
			$other  += max( 0, (int) ( $item['other_deduction'] ?? 0 ) );
			$net    += max( 0, (int) ( $item['net'] ?? 0 ) );
			foreach ( $this->components->listItemComponents( (int) ( $item['id'] ?? 0 ) ) as $row ) {
				if ( (string) ( $row['component_kind'] ?? '' ) !== 'potongan' ) {
					continue;
				}
				$amount = max( 0, (int) ( $row['amount'] ?? 0 ) );
				if ( $amount <= 0 ) {
					continue;
				}
				$bucket = $this->classifyDeductionComponent( $row );
				if ( $bucket === 'bpjs' || $bucket === 'pph21' ) {
					$other += $amount; // 0.18.13: sisa lama ke lain-lain.
				} else {
					$other += $amount;
				}
			}
		}
		return [ 'bpjs' => $bpjs, 'pph21' => $pph21, 'kasbon' => $kasbon, 'other' => $other, 'net' => $net ];
	}

	/**
	 * Kelompok akun tujuan satu komponen potongan dinamis.
	 *
	 * Kode diambil dari master komponen; bila master sudah dihapus,
	 * pakai nama snapshot yang tersimpan di baris item ('BPJS',
	 * 'PPh 21'). Komponen lain (denda, koperasi, kustom) masuk 'other'
	 * — dikreditkan kembali ke Beban Gaji, bukan hutang titipan.
	 */
	private function classifyDeductionComponent( array $row ): string {
		$component = $this->components->getComponent( (int) ( $row['component_id'] ?? 0 ) );
		$code      = $component !== null ? strtolower( trim( (string) ( $component['code'] ?? '' ) ) ) : '';
		if ( $code === '' ) {
			$name = strtolower( trim( (string) ( $row['component_name'] ?? '' ) ) );
			if ( $name === 'bpjs' ) {
				$code = 'bpjs';
			} elseif ( $name === 'pph 21' || $name === 'pph21' ) {
				$code = 'pph21';
			}
		}
		if ( $code === 'bpjs' ) {
			return 'bpjs';
		}
		if ( $code === 'pph21' ) {
			return 'pph21';
		}
		return 'other';
	}

	/**
	 * Ubah potongan manual (BPJS / PPh 21 / lain-lain) dan nilai komponen
	 * potongan 'manual' pada satu item draft. Item periode terkunci
	 * tidak bisa diubah. Komponen 'tetap'/'persen_gaji' dihitung otomatis
	 * dari master sehingga tidak bisa diubah per item; komponen lembur
	 * berasal dari pengajuan lembur yang disetujui, bukan diubah manual.
	 * Total potongan prospektif dihitung dulu — bila melebihi bruto,
	 * tidak ada yang ditulis.
	 *
	 * @param array $data Kunci bpjs_amount/pph21_amount/other_deduction
	 *                    dan/atau 'components' => [component_id => amount].
	 * @return array Baris item setelah diubah.
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function updateDraftItem( int $itemId, array $data ): array {
		if ( $data !== [] ) { $data['bpjs_amount'] = 0; $data['pph21_amount'] = 0; } // 0.18.13 dihapus.
		$item = $this->findItem( $itemId );
		if ( ! $item ) {
			throw new \InvalidArgumentException( 'Item gaji tidak ditemukan.' );
		}
		if ( (string) ( $item['status'] ?? '' ) === 'terkunci' ) {
			throw new \RuntimeException( 'Item gaji periode terkunci tidak dapat diubah.' );
		}

		$payload = [];
		foreach ( [ 'bpjs_amount', 'pph21_amount', 'other_deduction' ] as $field ) {
			if ( ! array_key_exists( $field, $data ) ) {
				continue;
			}
			$value = $data[ $field ];
			if ( ! is_int( $value ) && ! ( is_string( $value ) && preg_match( '/^-?\d+$/', (string) $value ) ) ) {
				throw new \InvalidArgumentException( "Nilai {$field} harus bilangan bulat." );
			}
			$value = (int) $value;
			if ( $value < 0 ) {
				throw new \InvalidArgumentException( "Nilai {$field} tidak boleh negatif." );
			}
			$payload[ $field ] = $value;
		}

		$component_updates = [];
		if ( array_key_exists( 'components', $data ) ) {
			if ( ! is_array( $data['components'] ) ) {
				throw new \InvalidArgumentException( 'Nilai komponen harus berupa daftar.' );
			}
			foreach ( $data['components'] as $component_id => $amount ) {
				$component = $this->components->getComponent( (int) $component_id );
				if ( $component === null ) {
					throw new \InvalidArgumentException( 'Komponen gaji tidak ditemukan.' );
				}
				if ( (string) ( $component['kind'] ?? '' ) !== 'potongan' ) {
					throw new \InvalidArgumentException( "Komponen '" . (string) ( $component['name'] ?? '' ) . "' adalah jenis lembur — nilainya berasal dari pengajuan lembur yang disetujui, bukan diubah manual." );
				}
				if ( (string) ( $component['calc_type'] ?? '' ) !== 'manual' ) {
					throw new \InvalidArgumentException( "Komponen '" . (string) ( $component['name'] ?? '' ) . "' dihitung otomatis dari master — ubah nilainya di halaman Komponen Gaji." );
				}
				if ( ! is_int( $amount ) && ! ( is_string( $amount ) && preg_match( '/^-?\d+$/', (string) $amount ) ) ) {
					throw new \InvalidArgumentException( 'Nilai komponen harus bilangan bulat.' );
				}
				$amount = (int) $amount;
				if ( $amount < 0 ) {
					throw new \InvalidArgumentException( 'Nilai komponen tidak boleh negatif.' );
				}
				$component_updates[ (int) $component_id ] = in_array( strtolower( trim( (string) ( $component['code'] ?? '' ) ) ), [ 'bpjs', 'pph21' ], true ) ? 0 : $amount; // 0.18.13
			}
		}
		if ( $payload === [] && $component_updates === [] ) {
			throw new \InvalidArgumentException( 'Tidak ada potongan yang diubah.' );
		}

		$stored     = $this->components->listItemComponents( $itemId );
		$stored_map = [];
		foreach ( $stored as $row ) {
			if ( (string) ( $row['component_kind'] ?? '' ) === 'potongan' ) {
				$stored_map[ (int) $row['component_id'] ] = (int) ( $row['amount'] ?? 0 );
			}
		}
		foreach ( $component_updates as $cid => $amount ) {
			$stored_map[ $cid ] = $amount;
		}
		$dynamic = array_sum( $stored_map );

		$gross        = (int) ( $item['gross'] ?? 0 );
		$cash_advance = (int) ( $item['cash_advance_deduction'] ?? 0 );
		$total        = $cash_advance
			+ ( $payload['bpjs_amount'] ?? (int) ( $item['bpjs_amount'] ?? 0 ) )
			+ ( $payload['pph21_amount'] ?? (int) ( $item['pph21_amount'] ?? 0 ) )
			+ ( $payload['other_deduction'] ?? (int) ( $item['other_deduction'] ?? 0 ) )
			+ $dynamic;
		if ( $total > $gross ) {
			throw new \InvalidArgumentException( 'Total potongan tidak boleh melebihi bruto.' );
		}
		// SEDANG Tema 7 (0.17.35): BPJS/PPh 21 tidak boleh dobel
		// antara kolom legacy dan komponen berkode sama.
		$this->assertNoDoubleBpjsPph21(
			$payload['bpjs_amount'] ?? (int) ( $item['bpjs_amount'] ?? 0 ),
			$payload['pph21_amount'] ?? (int) ( $item['pph21_amount'] ?? 0 ),
			$stored_map,
			$stored
		);

		Transaction::begin( $this->wpdb );
		try {
			// T-07 (0.17.25): kunci baris periode yang sama dengan
			// lock()/process() lalu baca ulang item + komponen di
			// dalam transaksi. Edit yang balapan dengan penguncian
			// menunggu lock() selesai lalu melihat status terkunci
			// dan ditolak sebelum menulis apa pun; edit yang
			// mengunci duluan membuat lock() menunggu dan jurnal
			// gaji dihitung dari nilai sesudah edit. Total juga
			// dihitung ulang dari bacaan segar ini.
			$period_row = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->periods} WHERE id = %d FOR UPDATE", (int) $item['period_id'] ),
				ARRAY_A
			);
			$fresh = $this->findItem( $itemId );
			if ( ! $fresh
				|| (string) ( $fresh['status'] ?? '' ) === 'terkunci'
				|| (string) ( $period_row['status'] ?? '' ) === 'terkunci' ) {
				throw new \RuntimeException( 'Item gaji periode terkunci tidak dapat diubah.' );
			}
			$item   = $fresh;
			$stored = $this->components->listItemComponents( $itemId );
			$stored_map = [];
			foreach ( $stored as $row ) {
				if ( (string) ( $row['component_kind'] ?? '' ) === 'potongan' ) {
					$stored_map[ (int) $row['component_id'] ] = (int) ( $row['amount'] ?? 0 );
				}
			}
			foreach ( $component_updates as $cid => $amount ) {
				$stored_map[ $cid ] = $amount;
			}
			$gross = (int) ( $item['gross'] ?? 0 );
			$total = (int) ( $item['cash_advance_deduction'] ?? 0 )
				+ ( $payload['bpjs_amount'] ?? (int) ( $item['bpjs_amount'] ?? 0 ) )
				+ ( $payload['pph21_amount'] ?? (int) ( $item['pph21_amount'] ?? 0 ) )
				+ ( $payload['other_deduction'] ?? (int) ( $item['other_deduction'] ?? 0 ) )
				+ array_sum( $stored_map );
			if ( $total > $gross ) {
				throw new \InvalidArgumentException( 'Total potongan tidak boleh melebihi bruto.' );
			}
			$this->assertNoDoubleBpjsPph21(
				$payload['bpjs_amount'] ?? (int) ( $item['bpjs_amount'] ?? 0 ),
				$payload['pph21_amount'] ?? (int) ( $item['pph21_amount'] ?? 0 ),
				$stored_map,
				$stored
			);

			foreach ( $component_updates as $cid => $amount ) {
				$component    = $this->components->getComponent( $cid );
				$existing_row = null;
				foreach ( $stored as $row ) {
					if ( (int) $row['component_id'] === $cid ) {
						$existing_row = $row;
						break;
					}
				}
				if ( $amount === 0 ) {
					if ( $existing_row !== null ) {
						WriteGuard::mustSucceed(
							$this->wpdb->delete( $this->item_components, [ 'item_id' => $itemId, 'component_id' => $cid ] ),
							$this->wpdb,
							'Gagal menghapus nilai komponen gaji'
						);
					}
				} elseif ( $existing_row !== null ) {
					WriteGuard::mustSucceed(
						$this->wpdb->update( $this->item_components, [ 'amount' => $amount, 'expected_amount' => $amount ], [ 'item_id' => $itemId, 'component_id' => $cid ] ),
						$this->wpdb,
						'Gagal menyimpan nilai komponen gaji'
					);
				} else {
					WriteGuard::mustSucceed( $this->wpdb->insert( $this->item_components, [
						'item_id'         => $itemId,
						'component_id'    => $cid,
						'component_name'  => (string) ( $component['name'] ?? '' ),
						'component_kind'  => 'potongan',
						'amount'          => $amount,
						'expected_amount' => $amount,
					] ), $this->wpdb, 'Gagal menyimpan nilai komponen gaji' );
				}
			}

			$payload['total_deductions'] = $total;
			$payload['net']              = $gross - $total;
			$payload['updated_at']       = $this->now();

			WriteGuard::mustSucceed(
				$this->wpdb->update( $this->items, $payload, [ 'id' => $itemId ] ),
				$this->wpdb,
				'Gagal menyimpan perubahan item gaji'
			);
			$this->refreshPeriodTotals( (int) $item['period_id'] );

			DataVersion::bump( 'payroll' );
			Transaction::commit( $this->wpdb );
		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}

		$updated = $this->findItem( $itemId );
		if ( ! $updated ) {
			throw new \RuntimeException( 'Item gaji tersimpan tetapi tidak dapat dibaca kembali.' );
		}

		$audit_new = $payload;
		if ( $component_updates !== [] ) {
			$audit_new['components'] = $component_updates;
		}
		AuditLogger::log(
			'payroll_item_update',
			'payroll_item',
			(string) $itemId,
			[ 'bpjs_amount' => (int) ( $item['bpjs_amount'] ?? 0 ), 'pph21_amount' => (int) ( $item['pph21_amount'] ?? 0 ), 'other_deduction' => (int) ( $item['other_deduction'] ?? 0 ) ],
			$audit_new
		);

		return $updated;
	}

	/**
	 * Data slip gaji satu item: periode + item + karyawan.
	 *
	 * @return array{period:array, item:array, employee:array|null, components:array}
	 * @throws \InvalidArgumentException
	 */
	public function getPayslip( int $itemId ): array {
		$item = $this->findItem( $itemId );
		if ( ! $item ) {
			throw new \InvalidArgumentException( 'Item gaji tidak ditemukan.' );
		}
		$period = $this->getPeriod( (int) $item['period_id'] );
		if ( ! $period ) {
			throw new \RuntimeException( 'Periode gaji item tidak ditemukan.' );
		}
		$repo     = new EmployeeRepository( $this->wpdb );
		$employee = $repo->find( (int) $item['employee_id'] );
		return [
			'period'     => $period,
			'item'       => $item,
			'employee'   => $employee,
			// SEDANG Tema 7 (0.17.35): rincian komponen dinamis
			// untuk slip — tanpa ini total potongan di slip tidak
			// bisa direkonsiliasi dari baris-barisnya.
			'components' => $this->components->listItemComponents( $itemId ),
		];
	}

	// ── Helper privat ──────────────────────────────────────────────────────

	/**
	 * Hitung gaji satu karyawan untuk satu bulan, tanpa menulis.
	 * $manual berisi potongan manual yang dipertahankan saat hitung ulang
	 * (bpjs_amount/pph21_amount/other_deduction + 'components' =>
	 * [component_id => amount] untuk potongan 'manual').
	 * Lembur dihitung per jenis: tiap kelompok menit memakai pengalinya
	 * sendiri; pengajuan tanpa jenis memakai pengali default. Potongan
	 * dinamis ('tetap'/'persen_gaji') dihitung dari master aktif dan
	 * dibatasi sisa (bruto − potongan lain) supaya neto tidak negatif;
	 * komponen yang dinonaktifkan tidak dipakai.
	 *
	 * @param array $employee Baris sb_employees.
	 * @return array{employee_id:int, employee_code:string, name:string, position:string, base_salary:int, overtime_minutes:int, overtime_amount:int, gross:int, cash_advance_deduction:int, bpjs_amount:int, pph21_amount:int, other_deduction:int, dynamic_deduction:int, total_deductions:int, net:int, components:array}
	 */
	private function computeEmployeePay( array $employee, string $from, string $to, array $manual ): array {
		$base_salary = max( 0, (int) ( $employee['base_salary'] ?? 0 ) );

		$minutes    = 0;
		$overtime   = 0;
		$components = [];
		foreach ( $this->approvedOvertimeByComponent( (int) $employee['id'], $from, $to ) as $group ) {
			$group_minutes = (int) $group['minutes'];
			$minutes      += $group_minutes;
			$component     = $group['component_id'] !== null ? $this->components->getComponent( (int) $group['component_id'] ) : null;
			if ( isset( $group['hourly_rate'] ) && $group['hourly_rate'] !== null ) {
				// SEDANG Tema 7 (0.17.35): snapshot tarif saat
				// persetujuan menang atas gaji pokok/konfigurasi/
				// status aktif jenis lembur saat ini.
				$rate = max( 0, (int) $group['hourly_rate'] );
			} elseif ( $component === null
				|| (string) ( $component['kind'] ?? '' ) !== 'lembur'
				|| (int) ( $component['is_active'] ?? 0 ) !== 1
			) {
				// Baris lama sebelum Migration_035 (hourly_rate
				// NULL): tarif tidak bisa direkonstruksi, pakai
				// tarif berjalan seperti perilaku lama.
				$rate = $this->overtimeHourlyRate( $base_salary );
			} else {
				$rate = $this->overtimeHourlyRateForComponent( $base_salary, $component );
			}
			$amount    = Decimal::divRoundHalfUp( $rate * $group_minutes, 60 );
			$overtime += $amount;
			if ( $component !== null && $amount > 0 ) {
				$components[] = [
					'component_id'   => (int) $component['id'],
					'component_name' => (string) ( $component['name'] ?? '' ),
					'component_kind' => 'lembur',
					'amount'         => $amount,
				];
			}
		}
		// 0.17.62: bonus target penjualan Marketing (tanpa komisi)
		// masuk bruto bila capaian bulan ini melebihi target yang
		// diatur Ramdan. Karyawan tertaut akun Marketing lewat
		// sb_employees.user_id; tanpa tautan bonus tidak terhitung.
		$bonus = 0;
		$linked_user = (int) ( $employee['user_id'] ?? 0 );
		if ( $linked_user > 0 ) {
			try {
				$bonus = ( new SalesTargetService( $this->wpdb ) )->bonusDue( $linked_user, substr( $from, 0, 7 ) );
			} catch ( \Throwable $e ) {
				$bonus = 0; // tabel target belum termigrasi: gaji tetap jalan
			}
		}
		$gross = $base_salary + $overtime + $bonus;

		$bpjs = 0; $pph21 = 0; // 0.18.13 dihapus.
		$other  = max( 0, (int) ( $manual['other_deduction'] ?? 0 ) );
		$others = $bpjs + $pph21 + $other;
		// 0.17.21 (RENDAH audit 8 Des 2026): potongan manual yang
		// sudah diinput TIDAK lagi dinolkan diam-diam saat hitung
		// ulang. Bila bruto kini lebih kecil dari potongan manual
		// tersimpan, hitung ulang ditolak dengan pesan jelas —
		// manusia yang memutuskan penyesuaiannya, bukan sistem
		// yang menghapusnya senyap.
		if ( $others > $gross ) {
			throw new \InvalidArgumentException(
				'Potongan manual tersimpan untuk ' . (string) ( $employee['name'] ?? 'karyawan' )
				. ' (BPJS ' . MoneyFormat::rupiah( $bpjs ) . ' + PPh 21 ' . MoneyFormat::rupiah( $pph21 )
				. ' + potongan lain ' . MoneyFormat::rupiah( $other ) . ' = ' . MoneyFormat::rupiah( $others )
				. ') melebihi bruto hasil hitung ulang ' . MoneyFormat::rupiah( $gross )
				. '. Kecilkan potongan manualnya dulu di item draft, lalu proses ulang.'
			);
		}

		$dynamic        = 0;
		$remaining      = $gross - $others;
		$manual_kept    = is_array( $manual['components'] ?? null ) ? $manual['components'] : [];
		$seen_component = [];
		// SEDANG Tema 7 (0.17.35): nilai komponen berkode bpjs/pph21
		// yang benar-benar terpotong, untuk cek dobel vs kolom
		// legacy sesudah loop (keduanya > 0 = ditolak, manusia
		// memilih satu jalur).
		$component_bpjs  = 0;
		$component_pph21 = 0;
		foreach ( $this->components->listComponents( 'potongan', true ) as $component ) {
			if ( in_array( strtolower( trim( (string) ( $component['code'] ?? '' ) ) ), [ 'bpjs', 'pph21' ], true ) ) { continue; } // 0.18.13 dihapus
			$calc_type = (string) ( $component['calc_type'] ?? '' );
			$amount    = 0;
			if ( $calc_type === 'manual' ) {
				$kept   = $manual_kept[ (int) $component['id'] ] ?? null;
				$amount = max( 0, (int) ( is_array( $kept ) ? ( $kept['amount'] ?? 0 ) : ( $kept ?? 0 ) ) );
				$seen_component[ (int) $component['id'] ] = true;
				// Nilai manual tidak dipotong diam-diam ke sisa bruto.
				if ( $amount > $remaining ) {
					throw new \InvalidArgumentException(
						"Potongan manual '" . (string) ( $component['name'] ?? '' ) . "' untuk "
						. (string) ( $employee['name'] ?? 'karyawan' ) . ' sebesar ' . MoneyFormat::rupiah( $amount )
						. ' melebihi sisa bruto hasil hitung ulang ' . MoneyFormat::rupiah( max( 0, $remaining ) )
						. '. Kecilkan potongan manualnya dulu di item draft, lalu proses ulang.'
					);
				}
			} elseif ( $calc_type === 'tetap' ) {
				$amount = max( 0, (int) ( $component['calc_value'] ?? 0 ) );
			} elseif ( $calc_type === 'persen_gaji' ) {
				$amount = Decimal::percentOf( $base_salary, $component['calc_value'] ?? 0 );
			}
			if ( $amount <= 0 ) {
				continue;
			}
			// SEDANG Tema 7 (0.17.35): potongan otomatis yang
			// melebihi sisa bruto tidak lagi dipotong diam-diam —
			// nilai penuhnya tercatat expected_amount dan barisnya
			// tetap disimpan (termasuk bila terpotong jadi 0)
			// supaya slip/form item menampilkan selisihnya.
			// Komponen manual tidak pernah sampai sini dalam
			// keadaan melebihi sisa (ditolak di atas), jadi
			// expected_amount-nya sama dengan amount.
			$expected   = $amount;
			$amount     = min( $amount, max( 0, $remaining ) );
			$remaining -= $amount;
			$dynamic   += $amount;
			$code       = strtolower( trim( (string) ( $component['code'] ?? '' ) ) );
			if ( $code === 'bpjs' ) {
				$component_bpjs += $amount;
			} elseif ( $code === 'pph21' ) {
				$component_pph21 += $amount;
			}
			$components[] = [
				'component_id'    => (int) $component['id'],
				'component_name'  => (string) ( $component['name'] ?? '' ),
				'component_kind'  => 'potongan',
				'amount'          => $amount,
				'expected_amount' => $expected,
			];
		}
		// Komponen manual tersimpan yang masternya kini nonaktif /
		// terhapus tetap dipertahankan dengan nama snapshotnya —
		// uang yang sudah diinput tidak lenyap karena master berubah.
		foreach ( $manual_kept as $cid => $kept ) {
			if ( isset( $seen_component[ (int) $cid ] ) ) {
				continue;
			}
			$amount = max( 0, (int) ( is_array( $kept ) ? ( $kept['amount'] ?? 0 ) : $kept ) );
			if ( $amount <= 0 ) {
				continue;
			}
			$name = is_array( $kept ) ? (string) ( $kept['name'] ?? '' ) : '';
			if ( $amount > $remaining ) {
				throw new \InvalidArgumentException(
					"Potongan manual '" . ( $name !== '' ? $name : 'komponen #' . (int) $cid ) . "' untuk "
					. (string) ( $employee['name'] ?? 'karyawan' ) . ' sebesar ' . MoneyFormat::rupiah( $amount )
					. ' melebihi sisa bruto hasil hitung ulang ' . MoneyFormat::rupiah( max( 0, $remaining ) )
					. '. Kecilkan potongan manualnya dulu di item draft, lalu proses ulang.'
				);
			}
			$remaining   -= $amount;
			$dynamic     += $amount;
			$kept_name   = strtolower( trim( $name ) );
			if ( $kept_name === 'bpjs' ) {
				$component_bpjs += $amount;
			} elseif ( $kept_name === 'pph21' || $kept_name === 'pph 21' ) {
				$component_pph21 += $amount;
			}
			$components[] = [
				'component_id'    => (int) $cid,
				'component_name'  => $name !== '' ? $name : 'Komponen #' . (int) $cid,
				'component_kind'  => 'potongan',
				'amount'          => $amount,
				'expected_amount' => $amount,
			];
		}
		// SEDANG Tema 7 (0.17.35): BPJS/PPh 21 tidak boleh dobel —
		// kolom legacy dan komponen berkode sama tidak boleh
		// sama-sama terpotong untuk karyawan yang sama.
		if ( $bpjs > 0 && $component_bpjs > 0 ) {
			throw new \InvalidArgumentException(
				'BPJS untuk ' . (string) ( $employee['name'] ?? 'karyawan' )
				. ' terisi di dua jalur sekaligus (kolom BPJS ' . MoneyFormat::rupiah( $bpjs )
				. ' dan komponen BPJS ' . MoneyFormat::rupiah( $component_bpjs )
				. '). Nolkan salah satu agar tidak terpotong dobel, lalu proses ulang.'
			);
		}
		if ( $pph21 > 0 && $component_pph21 > 0 ) {
			throw new \InvalidArgumentException(
				'PPh 21 untuk ' . (string) ( $employee['name'] ?? 'karyawan' )
				. ' terisi di dua jalur sekaligus (kolom PPh 21 ' . MoneyFormat::rupiah( $pph21 )
				. ' dan komponen PPh 21 ' . MoneyFormat::rupiah( $component_pph21 )
				. '). Nolkan salah satu agar tidak terpotong dobel, lalu proses ulang.'
			);
		}
		$total = $others + $dynamic;

		return [
			'employee_id'            => (int) $employee['id'],
			'employee_code'          => (string) ( $employee['employee_code'] ?? '' ),
			'name'                   => (string) ( $employee['name'] ?? '' ),
			'position'               => (string) ( $employee['position'] ?? '' ),
			'base_salary'            => $base_salary,
			'overtime_minutes'       => $minutes,
			'overtime_amount'        => $overtime,
			'bonus_amount'           => $bonus,
			'gross'                  => $gross,
			'cash_advance_deduction' => 0,
			'bpjs_amount'            => $bpjs,
			'pph21_amount'           => $pph21,
			'other_deduction'        => $other,
			'dynamic_deduction'      => $dynamic,
			'total_deductions'       => $total,
			'net'                    => $gross - $total,
			'components'             => $components,
		];
	}

	private function insertItem( int $periodId, array $computed ): int {
		$now    = $this->now();
		$result = $this->wpdb->insert( $this->items, [
			'period_id'              => $periodId,
			'employee_id'            => $computed['employee_id'],
			'employee_code'          => $computed['employee_code'],
			'name'                   => $computed['name'],
			'position'               => $computed['position'],
			'base_salary'            => $computed['base_salary'],
			'overtime_minutes'       => $computed['overtime_minutes'],
			'overtime_amount'        => $computed['overtime_amount'],
			'bonus_amount'           => (int) ( $computed['bonus_amount'] ?? 0 ),
			'gross'                  => $computed['gross'],
			'cash_advance_deduction' => 0,
			'bpjs_amount'            => $computed['bpjs_amount'],
			'pph21_amount'           => $computed['pph21_amount'],
			'other_deduction'        => $computed['other_deduction'],
			'total_deductions'       => $computed['total_deductions'],
			'net'                    => $computed['net'],
			'status'                 => 'draft',
			'created_at'             => $now,
			'updated_at'             => $now,
		] );
		if ( $result === false ) {
			throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan item gaji.' );
		}
		$item_id = (int) $this->wpdb->insert_id;
		$this->insertItemComponents( $item_id, $computed['components'] ?? [] );
		return $item_id;
	}

	private function insertItemComponents( int $itemId, array $components ): void {
		foreach ( $components as $row ) {
			$result = $this->wpdb->insert( $this->item_components, [
				'item_id'         => $itemId,
				'component_id'    => (int) $row['component_id'],
				'component_name'  => (string) $row['component_name'],
				'component_kind'  => (string) $row['component_kind'],
				'amount'          => (int) $row['amount'],
				'expected_amount' => isset( $row['expected_amount'] ) && $row['expected_amount'] !== null ? (int) $row['expected_amount'] : null,
			] );
			if ( $result === false ) {
				throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan rincian komponen gaji.' );
			}
		}
	}

	private function deleteItemComponents( int $itemId ): void {
		WriteGuard::mustSucceed(
			$this->wpdb->delete( $this->item_components, [ 'item_id' => $itemId ] ),
			$this->wpdb,
			'Gagal menghapus rincian komponen gaji lama'
		);
	}

	/**
	 * Nilai komponen potongan 'manual' dari item lama yang dipertahankan
	 * saat hitung ulang draft. Komponen 'tetap'/'persen_gaji' tidak
	 * dipertahankan — selalu dihitung ulang dari master saat itu.
	 * 0.17.21 (RENDAH): komponen manual yang masternya kini
	 * dinonaktifkan/terhapus TETAP dipertahankan (nama snapshot
	 * ikut) — sebelumnya nilainya lenyap diam-diam saat hitung
	 * ulang. Baris lama tanpa master yang bisa dibaca calc_type-nya
	 * diperlakukan manual karena hanya komponen manual yang nilainya
	 * diinput per item; komponen otomatis selalu punya master aktif
	 * saat nilainya dihitung.
	 *
	 * @return array<int, array{amount:int, name:string}>
	 */
	private function preservedManualComponents( int $itemId ): array {
		$kept = [];
		foreach ( $this->components->listItemComponents( $itemId ) as $row ) {
			if ( (string) ( $row['component_kind'] ?? '' ) !== 'potongan' ) {
				continue;
			}
			$component = $this->components->getComponent( (int) $row['component_id'] );
			if ( $component !== null && (string) ( $component['calc_type'] ?? '' ) !== 'manual' ) {
				continue;
			}
			$kept[ (int) $row['component_id'] ] = [
				'amount' => (int) ( $row['amount'] ?? 0 ),
				'name'   => (string) ( $row['component_name'] ?? ( $component['name'] ?? '' ) ),
			];
		}
		return $kept;
	}

	/**
	 * Simulasi potongan kasbon tanpa menulis — dipakai pratinjau.
	 *
	 * @return array{total:int, advances:array<int, array{advance_id:int, amount:int}>}
	 */
	private function simulateCashAdvanceDeduction( int $employeeId, int $capacity ): array {
		if ( $capacity <= 0 ) {
			return [ 'total' => 0, 'advances' => [] ];
		}
		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->advances} WHERE employee_id = %d AND status IN ('disetujui','dipotong') ORDER BY request_date ASC, id ASC",
				$employeeId
			),
			ARRAY_A
		);

		$total    = 0;
		$advances = [];
		foreach ( $rows as $row ) {
			if ( $capacity <= 0 ) {
				break;
			}
			$remaining = (int) ( $row['amount'] ?? 0 ) - (int) ( $row['deducted_amount'] ?? 0 );
			if ( $remaining <= 0 ) {
				continue;
			}
			$take      = min( $remaining, $capacity );
			$capacity -= $take;
			$total    += $take;
			$advances[] = [ 'advance_id' => (int) $row['id'], 'amount' => $take ];
		}
		return [ 'total' => $total, 'advances' => $advances ];
	}

	/**
	 * Rencanakan potongan kasbon satu item draft (T12, 0.17.17).
	 * Urut pengajuan tertua dulu, dibatasi kapasitas gaji dan sisa
	 * kasbon yang BELUM diterapkan (amount − deducted_amount).
	 * Hanya menulis rencana di sb_payroll_item_advances — status
	 * dan deducted_amount kasbon TIDAK berubah sampai periode
	 * dikunci (applyPlannedAdvances). Rencana draft periode lain
	 * tidak mengurangi sisa di sini: hanya periode terkunci yang
	 * mengonsumsi kasbon, dan kunci menolak rencana yang sudah
	 * dikonsumsi periode lain (proses ulang draft-nya).
	 *
	 * @return int Total yang direncanakan pada item ini.
	 */
	private function planCashAdvances( int $employeeId, int $capacity, string $period, int $itemId ): int {
		if ( $capacity <= 0 ) {
			return 0;
		}
		// Kunci baris kasbon karyawan ini agar rencana dua periode
		// yang diproses bersamaan membaca sisa yang sama secara
		// serial (penerapan tetap dijaga ulang saat kunci).
		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->advances} WHERE employee_id = %d AND status IN ('disetujui','dipotong') ORDER BY request_date ASC, id ASC FOR UPDATE",
				$employeeId
			),
			ARRAY_A
		);

		$total = 0;
		foreach ( $rows as $row ) {
			if ( $capacity <= 0 ) {
				break;
			}
			$remaining = (int) ( $row['amount'] ?? 0 ) - (int) ( $row['deducted_amount'] ?? 0 );
			if ( $remaining <= 0 ) {
				continue;
			}
			$take      = min( $remaining, $capacity );
			$capacity -= $take;
			$total    += $take;

			WriteGuard::mustSucceed(
				$this->wpdb->insert( $this->item_advances, [
					'item_id'    => $itemId,
					'advance_id' => (int) $row['id'],
					'amount'     => $take,
				] ),
				$this->wpdb,
				'Gagal menyimpan rencana potongan kasbon'
			);
		}
		return $total;
	}

	/**
	 * Terapkan rencana potongan kasbon satu periode saat dikunci
	 * (T12, 0.17.17): deducted_amount + status dipotong/lunas +
	 * deducted_period baru berubah di sini, di transaksi kunci
	 * yang sama, baris kasbon terkunci FOR UPDATE.
	 *
	 * Rencana yang melebihi sisa kasbon saat kunci (sudah
	 * dikonsumsi periode lain yang dikunci lebih dulu) ditolak —
	 * kunci batal seluruhnya dan draft harus diproses ulang.
	 * Pengecualian transisi: rencana draft pra-0.17.17 sudah
	 * diterapkan saat draft (deducted_period = periode ini);
	 * baris seperti itu dilewati agar tidak terpotong dua kali.
	 */
	private function applyPlannedAdvances( int $periodId, string $period ): void {
		$rows = [];
		foreach ( $this->listItems( $periodId ) as $item ) {
			foreach ( (array) $this->wpdb->get_results(
				$this->wpdb->prepare( "SELECT * FROM {$this->item_advances} WHERE item_id = %d ORDER BY id ASC", (int) $item['id'] ),
				ARRAY_A
			) as $plan ) {
				$rows[] = $plan;
			}
		}
		foreach ( $rows as $row ) {
			$advance = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->advances} WHERE id = %d FOR UPDATE", (int) $row['advance_id'] ),
				ARRAY_A
			);
			if ( ! $advance ) {
				throw new \RuntimeException( 'Kasbon pada rencana potongan tidak ditemukan — proses ulang periode ini sebelum dikunci.' );
			}
			if ( (string) ( $advance['deducted_period'] ?? '' ) === $period ) {
				// Sudah diterapkan draft pra-0.17.17 — jangan dobel.
				continue;
			}
			$amount    = (int) ( $row['amount'] ?? 0 );
			$remaining = (int) ( $advance['amount'] ?? 0 ) - (int) ( $advance['deducted_amount'] ?? 0 );
			if ( ! in_array( (string) ( $advance['status'] ?? '' ), [ 'disetujui', 'dipotong' ], true ) || $amount > $remaining ) {
				throw new \RuntimeException(
					"Rencana potongan kasbon periode {$period} sudah tidak berlaku (kasbon sudah dipotong periode lain) — proses ulang periode ini sebelum dikunci."
				);
			}
			$deducted = (int) ( $advance['deducted_amount'] ?? 0 ) + $amount;
			WriteGuard::mustAffect(
				$this->wpdb->update( $this->advances, [
					'deducted_amount' => $deducted,
					'status'          => $deducted >= (int) ( $advance['amount'] ?? 0 ) ? 'lunas' : 'dipotong',
					'deducted_period' => $period,
					'updated_at'      => $this->now(),
				], [ 'id' => (int) $advance['id'] ] ),
				$this->wpdb,
				'Gagal menerapkan potongan kasbon saat kunci gaji'
			);
		}
	}

	/**
	 * Buang rencana potongan kasbon satu item (hitung ulang draft).
	 * Rencana pra-0.17.17 sudah diterapkan saat draft
	 * (deducted_period = periode ini) — yang itu dibalik seperti
	 * dulu; rencana baru belum menyentuh kasbon, cukup dihapus.
	 */
	private function reverseItemAdvances( int $itemId, string $period ): void {
		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->item_advances} WHERE item_id = %d ORDER BY id ASC", $itemId ),
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			$advance = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->advances} WHERE id = %d FOR UPDATE", (int) $row['advance_id'] ),
				ARRAY_A
			);
			if ( ! $advance ) {
				continue;
			}
			if ( (string) ( $advance['deducted_period'] ?? '' ) !== $period ) {
				continue;
			}
			$deducted = max( 0, (int) ( $advance['deducted_amount'] ?? 0 ) - (int) ( $row['amount'] ?? 0 ) );
			WriteGuard::mustSucceed( $this->wpdb->update( $this->advances, [
				'deducted_amount' => $deducted,
				'status'          => $deducted === 0 ? 'disetujui' : 'dipotong',
				// Kosongkan penanda periode: rencana baru periode ini
				// belum diterapkan, kunci harus menerapkannya (bukan
				// dilewati sebagai legacy).
				'deducted_period' => null,
				'updated_at'      => $this->now(),
			], [ 'id' => (int) $advance['id'] ] ), $this->wpdb, 'Gagal membalik potongan kasbon lama' );
		}
		WriteGuard::mustSucceed(
			$this->wpdb->delete( $this->item_advances, [ 'item_id' => $itemId ] ),
			$this->wpdb,
			'Gagal menghapus rencana potongan kasbon lama'
		);
	}

	/**
	 * Setelah potong kasbon, tulis ulang total potongan + neto item.
	 * Total = kasbon + BPJS + PPh 21 + lain-lain + komponen potongan
	 * dinamis yang tersimpan di sb_payroll_item_components.
	 */
	private function finalizeItemTotals( int $itemId ): void {
		$item = $this->findItem( $itemId );
		if ( ! $item ) {
			throw new \RuntimeException( 'Item gaji tidak ditemukan setelah potong kasbon.' );
		}
		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->item_advances} WHERE item_id = %d ORDER BY id ASC", $itemId ),
			ARRAY_A
		);
		$cash = 0;
		foreach ( $rows as $row ) {
			$cash += (int) ( $row['amount'] ?? 0 );
		}
		$dynamic = 0;
		foreach ( $this->components->listItemComponents( $itemId ) as $row ) {
			if ( (string) ( $row['component_kind'] ?? '' ) === 'potongan' ) {
				$dynamic += (int) ( $row['amount'] ?? 0 );
			}
		}
		$gross = (int) ( $item['gross'] ?? 0 );
		$total = $cash
			+ (int) ( $item['bpjs_amount'] ?? 0 )
			+ (int) ( $item['pph21_amount'] ?? 0 )
			+ (int) ( $item['other_deduction'] ?? 0 )
			+ $dynamic;
		WriteGuard::mustSucceed(
			$this->wpdb->update( $this->items, [
				'cash_advance_deduction' => $cash,
				'total_deductions'       => $total,
				'net'                    => $gross - $total,
				'updated_at'             => $this->now(),
			], [ 'id' => $itemId ] ),
			$this->wpdb,
			'Gagal menyimpan total item gaji'
		);
	}

	private function refreshPeriodTotals( int $periodId ): void {
		$items = $this->listItems( $periodId );
		WriteGuard::mustSucceed( $this->wpdb->update( $this->periods, [
			'total_gross'      => array_sum( array_column( $items, 'gross' ) ),
			'total_deductions' => array_sum( array_column( $items, 'total_deductions' ) ),
			'total_net'        => array_sum( array_column( $items, 'net' ) ),
			'updated_at'       => $this->now(),
		], [ 'id' => $periodId ] ), $this->wpdb, 'Gagal menyimpan total periode gaji' );
	}

	/**
	 * Peserta gaji satu periode, urut nama: karyawan aktif +
	 * karyawan yang dinonaktifkan tengah/sesudah periode ini
	 * (gaji hari aktifnya bulan itu tetap terproses — sebelumnya
	 * mereka hilang dari payroll begitu dinonaktifkan).
	 * Karyawan yang nonaktif sebelum periode tidak masuk.
	 * Karyawan nonaktif lama tanpa tanggal nonaktif yang
	 * diketahui (data sebelum Migration_032, tanpa riwayat)
	 * hanya masuk bila ada bukti aktivitas di periode ini
	 * (absensi tercatat atau lembur disetujui); tanpa bukti ia
	 * dianggap sudah lama nonaktif.
	 *
	 * CATATAN: gaji pokok tetap penuh seperti model existing
	 * (tidak ada prorata per hari aktif di sistem ini — karyawan
	 * baru tengah bulan pun penuh). Prorata adalah keputusan
	 * kebijakan Owner, bukan perbaikan diam-diam di sini.
	 *
	 * @return array<int, array>
	 */
	private function employeesForPeriod( string $from, string $to ): array {
		// B8 (uji staging 18 Des 2026, keputusan user): karyawan
		// NONAKTIF dikeluarkan dari draf penggajian — dulu karyawan
		// yang dinonaktifkan selama/sesudah periode tetap masuk
		// dengan gaji penuh. Periode lama yang sudah terkunci tidak
		// berubah (barisnya sudah tersimpan; fungsi ini hanya untuk
		// membangun/menghitung ulang draf). Rekap absensi historis
		// tetap memakai listForPeriod di AttendanceService.
		$repo = new EmployeeRepository( $this->wpdb );
		$rows = [];
		foreach ( $repo->listForPeriod( $from ) as $employee ) {
			if ( (int) ( $employee['is_active'] ?? 1 ) !== 1 ) {
				continue;
			}
			$rows[] = $employee;
		}
		return $rows;
	}

	/**
	 * 0.17.19: pembuat pengajuan (requested_by, Migration_031) dan
	 * pemilik pengajuan (karyawan tertaut akun login lewat
	 * sb_employees.user_id — satu-satunya penanda pemilik untuk
	 * pengajuan lama tanpa requested_by) tidak boleh memutuskan
	 * pengajuannya sendiri, disetujui maupun ditolak. Tanpa
	 * pengecualian Owner: lembur/izin Owner diputuskan Admin
	 * (sb_approve_overtime/sb_approve_leave), kasbon Owner
	 * diputuskan Keuangan (sb_process_payroll). Penilai 0 (tidak
	 * dikenal, pola PO M7) tidak bisa dibuktikan sebagai pembuat/
	 * pemilik sehingga tidak ditolak di sini — handler selalu
	 * mengirim get_current_user_id() sesudah cek capability.
	 *
	 * @throws \RuntimeException
	 */
	private function assertNotSelfDecision( array $row, int $decidedBy, string $label ): void {
		if ( $decidedBy <= 0 ) {
			return;
		}
		$requested_by = (int) ( $row['requested_by'] ?? 0 );
		if ( $requested_by > 0 && $decidedBy === $requested_by ) {
			throw new \RuntimeException( "Pengajuan {$label} harus diputuskan orang lain — pembuat pengajuan tidak boleh memutuskan pengajuannya sendiri." );
		}
		$employee = ( new EmployeeRepository( $this->wpdb ) )->find( (int) ( $row['employee_id'] ?? 0 ) );
		if ( $employee && (int) ( $employee['user_id'] ?? 0 ) === $decidedBy ) {
			throw new \RuntimeException( "Pengajuan {$label} harus diputuskan orang lain — karyawan pemilik pengajuan tidak boleh memutuskan pengajuannya sendiri." );
		}
	}

	/**
	 * 0.17.19: lembur yang tanggalnya masuk periode gaji yang
	 * sudah terkunci tidak akan pernah masuk gaji mana pun.
	 *
	 * @throws \InvalidArgumentException
	 */
	/**
	 * SEDANG Tema 7 (0.17.35): tanggal lembur tidak boleh masa depan.
	 *
	 * @throws \InvalidArgumentException
	 */
	private function assertOvertimeNotFuture( string $workDate ): void {
		$date  = $this->normalizeDate( $workDate );
		$today = (string) call_user_func( $this->today_provider );
		if ( $date > $today ) {
			throw new \InvalidArgumentException( "Tanggal lembur {$date} masih masa depan (hari ini {$today}) — lembur hanya bisa diajukan/disetujui sesudah tanggalnya tiba." );
		}
	}

	/**
	 * Absensi masuk tercatat untuk karyawan pada tanggal itu?
	 * Baris absensi tanpa check_in (mis. hanya check_out/izin)
	 * tidak dihitung hadir.
	 */
	private function hasAttendanceCheckIn( int $employeeId, string $workDate ): bool {
		$table = $this->wpdb->prefix . 'sb_attendances';
		$row   = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$table} WHERE employee_id = %d AND work_date = %s", $employeeId, $workDate ),
			ARRAY_A
		);
		return $row !== null && ! empty( $row['check_in'] );
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	private function assertAttendanceForOvertime( int $employeeId, string $workDate ): void {
		if ( ! $this->hasAttendanceCheckIn( $employeeId, $workDate ) ) {
			throw new \InvalidArgumentException( "Lembur pada {$workDate} tidak bisa disetujui: tidak ada absensi masuk karyawan pada tanggal itu. Catat absensinya dulu bila memang hadir, atau tolak pengajuan ini." );
		}
	}

	/**
	 * SEDANG Tema 7 (0.17.35): tolak BPJS/PPh 21 yang terisi di
	 * kolom legacy DAN komponen berkode bpjs/pph21 sekaligus.
	 *
	 * @param array<int,int> $componentAmounts component_id => amount prospektif.
	 * @param array<int,array> $storedRows Baris item_components tersimpan (nama snapshot).
	 * @throws \InvalidArgumentException
	 */
	private function assertNoDoubleBpjsPph21( int $bpjsLegacy, int $pph21Legacy, array $componentAmounts, array $storedRows ): void {
		if ( $bpjsLegacy <= 0 && $pph21Legacy <= 0 ) {
			return;
		}
		$names = [];
		foreach ( $storedRows as $row ) {
			$names[ (int) ( $row['component_id'] ?? 0 ) ] = (string) ( $row['component_name'] ?? '' );
		}
		foreach ( $componentAmounts as $cid => $amount ) {
			if ( (int) $amount <= 0 ) {
				continue;
			}
			$bucket = $this->classifyDeductionComponent( [
				'component_id'   => (int) $cid,
				'component_name' => $names[ (int) $cid ] ?? '',
			] );
			if ( $bucket === 'bpjs' && $bpjsLegacy > 0 ) {
				throw new \InvalidArgumentException( 'BPJS terisi di kolom BPJS dan komponen BPJS sekaligus — nolkan salah satu agar tidak terpotong dobel.' );
			}
			if ( $bucket === 'pph21' && $pph21Legacy > 0 ) {
				throw new \InvalidArgumentException( 'PPh 21 terisi di kolom PPh 21 dan komponen PPh 21 sekaligus — nolkan salah satu agar tidak terpotong dobel.' );
			}
		}
	}

	private function assertOvertimePeriodNotLocked( string $workDate ): void {
		$period = substr( $this->normalizeDate( $workDate ), 0, 7 );
		$row    = $this->findPeriod( $period );
		if ( $row !== null && (string) ( $row['status'] ?? '' ) === 'terkunci' ) {
			throw new \InvalidArgumentException( "Lembur tanggal {$workDate} masuk periode gaji {$period} yang sudah terkunci — lembur itu tidak akan terbayar, jadi tidak dapat diajukan/disetujui. Catat koreksinya di periode gaji berikutnya yang belum terkunci." );
		}
	}

	/**
	 * Total menit lembur satu karyawan pada satu tanggal untuk
	 * status tertentu.
	 *
	 * @param array<int,string> $statuses
	 */
	private function overtimeMinutesForDay( int $employeeId, string $workDate, array $statuses ): int {
		$rows  = (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->overtimes} WHERE employee_id = %d AND work_date = %s ORDER BY id ASC",
				$employeeId, $workDate
			),
			ARRAY_A
		);
		$total = 0;
		foreach ( $rows as $row ) {
			if ( in_array( (string) ( $row['status'] ?? '' ), $statuses, true ) ) {
				$total += (int) ( $row['minutes'] ?? 0 );
			}
		}
		return $total;
	}

	/**
	 * 0.17.19: periode gaji setelah bulan berjalan (waktu lokal
	 * Asia/Jakarta lewat current_time('mysql'), sama dengan
	 * konvensi repo) tidak bisa diproses/dikunci — gaji bulan yang
	 * belum berjalan tidak boleh jadi draft apalagi terkunci
	 * berjurnal. Pratinjau tetap boleh (murni hitung).
	 *
	 * @throws \InvalidArgumentException
	 */
	private function assertPeriodNotFuture( string $period ): void {
		$today         = (string) ( $this->today_provider )();
		$current_month = substr( $today, 0, 7 );
		if ( $period > $current_month ) {
			throw new \InvalidArgumentException( "Periode gaji {$period} masih di masa depan (bulan berjalan {$current_month}) — periode yang belum berjalan tidak dapat diproses atau dikunci." );
		}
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
			throw new \InvalidArgumentException( 'Karyawan sudah tidak aktif.' );
		}
		return $employee;
	}

	private function normalizePeriod( string $period ): string {
		$period = trim( $period );
		if ( ! preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/', $period, $m ) ) {
			throw new \InvalidArgumentException( 'Periode tidak valid. Gunakan format YYYY-MM.' );
		}
		if ( (int) $m[1] < 2000 || (int) $m[1] > 2100 ) {
			throw new \InvalidArgumentException( 'Tahun periode tidak valid.' );
		}
		return $period;
	}

	/**
	 * @return array{0:string, 1:string} Tanggal pertama dan terakhir bulan.
	 */
	private function monthRange( string $period ): array {
		$tz    = new \DateTimeZone( 'Asia/Jakarta' );
		$start = new \DateTimeImmutable( $period . '-01', $tz );
		$start = $start->setTime( 0, 0, 0 );
		$end   = $start->modify( 'last day of this month' )->setTime( 0, 0, 0 );
		return [ $start->format( 'Y-m-d' ), $end->format( 'Y-m-d' ) ];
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

	private function now(): string {
		return function_exists( 'current_time' ) ? SbTime::now() : gmdate( 'Y-m-d H:i:s' );
	}
}
