<?php
namespace SagaraBaja\Modules\Payroll\Services;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * PayrollComponentService
 *
 * Master komponen gaji (Sprint 6, Fase 5): daftar potongan dan jenis
 * lembur sebagai DATA, bukan hardcode — Super Admin mengelolanya dari
 * halaman Komponen Gaji (CRUD dijaga sb_manage_settings).
 *
 * Cara hitung (calc_type) per jenis (kind):
 *   potongan: 'manual' (nilai diisi per item draft, tanpa nilai master),
 *     'tetap' (Rp tetap per periode), 'persen_gaji' (% dari gaji pokok).
 *   lembur: 'pengali' (pengali atas tarif per jam = gaji pokok / 173).
 *
 * Aturan yang ditegakkan di sini (keputusan user 2026-12-02, lihat
 * PROGRESS.md):
 * - Perubahan master hanya memengaruhi proses gaji periode BERIKUTNYA;
 *   periode terkunci tidak pernah berubah (nilainya tersimpan di
 *   sb_payroll_items + sb_payroll_item_components).
 * - Hapus DILARANG bila komponen sudah dipakai di item gaji mana pun
 *   (draft maupun terkunci). Nonaktifkan (is_active = 0): komponen
 *   tidak lagi dipakai proses periode baru, riwayat tetap tampil
 *   karena nama + jenis di-snapshot di sb_payroll_item_components.
 * - Jenis (kind), cara hitung (calc_type), dan kode TIDAK boleh diubah
 *   bila komponen sudah dipakai — mengubahnya akan mengubah arti nilai
 *   riwayat yang tersimpan. Nama, nilai, dan status aktif boleh diubah.
 * - Kode 'bpjs' dan 'pph21' adalah kode TERLARANG diubah/dihapus
 *   (0.17.19): klasifikasi jurnal potongan di PayrollService
 *   (Hutang BPJS 2103 / Hutang PPh 21 2104 vs Beban Gaji 5102)
 *   bergantung persis pada kedua kode itu. Mengganti kode 'bpjs'
 *   menjadi mis. 'bpjs_kesehatan' sebelum komponen dipakai akan
 *   memindahkan potongannya diam-diam dari hutang titipan ke
 *   beban gaji; sebaliknya komponen lain tidak boleh mengambil
 *   kode itu. Komponen berkode terlarang juga tidak boleh diubah
 *   jenisnya menjadi lembur atau dihapus — nonaktifkan saja bila
 *   tidak dipakai. Nama, cara hitung, nilai, dan status aktif
 *   tetap boleh diubah. Membuat ulang kode terlarang sebagai
 *   potongan tetap boleh (memulihkan seed yang hilang), membuat
 *   sebagai lembur ditolak.
 * - Kasbon BUKAN komponen: kasbon tetap modul sendiri (tabel +
 *   alur pengajuan/persetujuan/pemotongan) karena itu data transaksional
 *   per karyawan, bukan definisi komponen.
 *
 * Semua uang integer Rupiah; calc_value hanya menyimpan tarif
 * (Rp tetap / persen / pengali), bukan uang hasil hitung.
 */
class PayrollComponentService {

	public const KINDS = [ 'potongan', 'lembur' ];

	/**
	 * Kode komponen yang mengikat klasifikasi jurnal potongan
	 * (PayrollService::classifyDeductionComponent): 'bpjs' ->
	 * Hutang BPJS 2103, 'pph21' -> Hutang PPh 21 2104.
	 */
	public const RESERVED_DEDUCTION_CODES = [ 'bpjs', 'pph21' ];

	public const CALC_TYPES_BY_KIND = [
		'potongan' => [ 'manual', 'tetap', 'persen_gaji' ],
		'lembur'   => [ 'pengali' ],
	];

	private \wpdb $wpdb;
	private string $components;
	private string $item_components;

	public function __construct( ?\wpdb $wpdb = null ) {
		global $wpdb;
		$this->wpdb            = $wpdb ?? $GLOBALS['wpdb'];
		$this->components      = $this->wpdb->prefix . 'sb_payroll_components';
		$this->item_components = $this->wpdb->prefix . 'sb_payroll_item_components';
	}

	/**
	 * @return array<int, array> Urut jenis lalu nama.
	 * @throws \InvalidArgumentException
	 */
	public function listComponents( ?string $kind = null, bool $activeOnly = false ): array {
		if ( $kind !== null && ! in_array( $kind, self::KINDS, true ) ) {
			throw new \InvalidArgumentException( 'Jenis komponen tidak dikenal.' );
		}
		$rows = (array) $this->wpdb->get_results(
			"SELECT * FROM {$this->components} ORDER BY kind ASC, name ASC",
			ARRAY_A
		);
		$out = [];
		foreach ( $rows as $row ) {
			if ( $kind !== null && (string) ( $row['kind'] ?? '' ) !== $kind ) {
				continue;
			}
			if ( $activeOnly && (int) ( $row['is_active'] ?? 0 ) !== 1 ) {
				continue;
			}
			$out[] = $row;
		}
		return $out;
	}

	public function getComponent( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->components} WHERE id = %d", $id ),
			ARRAY_A
		);
		return $row ?: null;
	}

	public function getComponentByCode( string $code ): ?array {
		$code = strtolower( trim( $code ) );
		if ( $code === '' ) {
			return null;
		}
		$id = $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT id FROM {$this->components} WHERE code = %s", $code )
		);
		if ( $id === null || (int) $id <= 0 ) {
			return null;
		}
		return $this->getComponent( (int) $id );
	}

	/**
	 * @param array{code:string, name:string, kind:string, calc_type:string, calc_value?:mixed, is_active?:int} $data
	 * @throws \InvalidArgumentException
	 */
	public function createComponent( array $data ): int {
		$code      = $this->normalizeCode( $data['code'] ?? '' );
		$name      = $this->normalizeName( $data['name'] ?? '' );
		$kind      = $this->normalizeKind( $data['kind'] ?? '' );
		$calc_type = $this->normalizeCalcType( $kind, $data['calc_type'] ?? '' );
		$value     = $this->normalizeCalcValue( $calc_type, $data['calc_value'] ?? null );

		if ( $this->getComponentByCode( $code ) !== null ) {
			throw new \InvalidArgumentException( "Kode komponen '{$code}' sudah dipakai." );
		}
		if ( in_array( $code, self::RESERVED_DEDUCTION_CODES, true ) && $kind !== 'potongan' ) {
			throw new \InvalidArgumentException( "Kode komponen '{$code}' adalah kode potongan terlarang diubah (klasifikasi jurnal BPJS/PPh 21) — komponen berkode itu harus berjenis potongan." );
		}

		$now    = $this->now();
		$result = $this->wpdb->insert( $this->components, [
			'code'       => $code,
			'name'       => $name,
			'kind'       => $kind,
			'calc_type'  => $calc_type,
			'calc_value' => $value,
			'is_active'  => 1,
			'created_at' => $now,
			'updated_at' => $now,
		] );
		if ( $result === false ) {
			throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan komponen gaji.' );
		}
		$id = (int) $this->wpdb->insert_id;

		AuditLogger::log(
			'payroll_component_create',
			'payroll_component',
			$code,
			null,
			[ 'id' => $id, 'name' => $name, 'kind' => $kind, 'calc_type' => $calc_type, 'calc_value' => $value ]
		);
		ChangeLog::note( 'payroll', "Komponen gaji '{$name}' ditambahkan." );
		DataVersion::bump( 'payroll' );
		return $id;
	}

	/**
	 * Ubah komponen. Nama, nilai, dan status aktif selalu boleh diubah;
	 * kode, jenis, dan cara hitung hanya bila komponen belum dipakai.
	 *
	 * @return array Baris komponen setelah diubah.
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function updateComponent( int $id, array $data ): array {
		$row = $this->getComponent( $id );
		if ( ! $row ) {
			throw new \InvalidArgumentException( 'Komponen gaji tidak ditemukan.' );
		}
		$used = $this->isComponentUsed( $id );

		$payload = [];
		if ( array_key_exists( 'code', $data ) ) {
			$code = $this->normalizeCode( $data['code'] );
			// 0.17.19: kode terlarang tidak boleh diganti DAN tidak
			// boleh diambil komponen lain, walau komponen belum
			// dipakai — klasifikasi jurnal BPJS/PPh 21 bergantung
			// persis pada kode ini.
			$old_code = strtolower( trim( (string) ( $row['code'] ?? '' ) ) );
			if ( $code !== $old_code && ( in_array( $old_code, self::RESERVED_DEDUCTION_CODES, true ) || in_array( $code, self::RESERVED_DEDUCTION_CODES, true ) ) ) {
				throw new \RuntimeException( "Kode komponen '{$old_code}' tidak dapat diubah menjadi '{$code}': kode 'bpjs' dan 'pph21' terkunci karena menentukan klasifikasi jurnal potongan (Hutang BPJS/PPh 21). Ubah nama atau nonaktifkan komponennya bila tidak dipakai." );
			}
			if ( $used && $code !== $old_code ) {
				throw new \RuntimeException( 'Kode komponen tidak dapat diubah karena komponen sudah dipakai di gaji.' );
			}
			$same = $this->getComponentByCode( $code );
			if ( $same !== null && (int) $same['id'] !== $id ) {
				throw new \InvalidArgumentException( "Kode komponen '{$code}' sudah dipakai." );
			}
			$payload['code'] = $code;
		}
		if ( array_key_exists( 'name', $data ) ) {
			$payload['name'] = $this->normalizeName( $data['name'] );
		}

		$kind      = (string) ( $row['kind'] ?? '' );
		$calc_type = (string) ( $row['calc_type'] ?? '' );
		if ( array_key_exists( 'kind', $data ) ) {
			$kind = $this->normalizeKind( $data['kind'] );
			if ( $kind !== (string) ( $row['kind'] ?? '' ) && in_array( strtolower( trim( (string) ( $row['code'] ?? '' ) ) ), self::RESERVED_DEDUCTION_CODES, true ) ) {
				throw new \RuntimeException( "Jenis komponen '" . (string) ( $row['code'] ?? '' ) . "' tidak dapat diubah: kode itu terkunci sebagai potongan untuk klasifikasi jurnal BPJS/PPh 21." );
			}
			if ( $used && $kind !== (string) ( $row['kind'] ?? '' ) ) {
				throw new \RuntimeException( 'Jenis komponen tidak dapat diubah karena komponen sudah dipakai di gaji.' );
			}
			$payload['kind'] = $kind;
		}
		if ( array_key_exists( 'calc_type', $data ) ) {
			$calc_type = $this->normalizeCalcType( $kind, $data['calc_type'] );
			// Nilai yang sama bukan perubahan (form handler selalu
			// mengirim kind + calc_type penuh) — hanya perubahan
			// sungguhan yang ditolak untuk komponen terpakai.
			if ( $used && $calc_type !== (string) ( $row['calc_type'] ?? '' ) ) {
				throw new \RuntimeException( 'Cara hitung komponen tidak dapat diubah karena komponen sudah dipakai di gaji.' );
			}
			$payload['calc_type'] = $calc_type;
		}
		if ( array_key_exists( 'calc_value', $data ) ) {
			$payload['calc_value'] = $this->normalizeCalcValue( $calc_type, $data['calc_value'] );
		}
		// Pasangan akhir jenis + cara hitung harus berlaku: ubah jenis
		// tanpa cara hitung yang cocok akan menyimpan pasangan yang
		// tidak berlaku (mis. lembur + 'tetap').
		$this->normalizeCalcType( $kind, $calc_type );
		if ( array_key_exists( 'is_active', $data ) ) {
			$payload['is_active'] = (int) ( $data['is_active'] ) === 1 ? 1 : 0;
		}
		if ( $payload === [] ) {
			throw new \InvalidArgumentException( 'Tidak ada yang diubah.' );
		}
		$payload['updated_at'] = $this->now();

		$this->wpdb->update( $this->components, $payload, [ 'id' => $id ] );

		$updated = $this->getComponent( $id );
		if ( ! $updated ) {
			throw new \RuntimeException( 'Komponen gaji tersimpan tetapi tidak dapat dibaca kembali.' );
		}

		AuditLogger::log(
			'payroll_component_update',
			'payroll_component',
			(string) ( $row['code'] ?? $id ),
			$row,
			$updated
		);
		ChangeLog::note( 'payroll', "Komponen gaji '" . (string) ( $updated['name'] ?? $row['name'] ?? '' ) . "' diubah." );
		DataVersion::bump( 'payroll' );
		return $updated;
	}

	/**
	 * @return array Baris komponen setelah diubah statusnya.
	 * @throws \InvalidArgumentException
	 */
	public function setActive( int $id, bool $active ): array {
		$row = $this->getComponent( $id );
		if ( ! $row ) {
			throw new \InvalidArgumentException( 'Komponen gaji tidak ditemukan.' );
		}
		$this->wpdb->update( $this->components, [
			'is_active'  => $active ? 1 : 0,
			'updated_at' => $this->now(),
		], [ 'id' => $id ] );

		$updated = $this->getComponent( $id );
		if ( ! $updated ) {
			throw new \RuntimeException( 'Komponen gaji tersimpan tetapi tidak dapat dibaca kembali.' );
		}
		AuditLogger::log(
			'payroll_component_toggle',
			'payroll_component',
			(string) ( $row['code'] ?? $id ),
			[ 'is_active' => (int) ( $row['is_active'] ?? 0 ) ],
			[ 'is_active' => (int) ( $updated['is_active'] ?? 0 ) ]
		);
		ChangeLog::note( 'payroll', "Komponen gaji '" . (string) ( $row['name'] ?? '' ) . "' " . ( $active ? 'diaktifkan.' : 'dinonaktifkan.' ) );
		DataVersion::bump( 'payroll' );
		return $updated;
	}

	public function deactivateComponent( int $id ): array {
		return $this->setActive( $id, false );
	}

	/**
	 * Hapus komponen yang BELUM PERNAH dipakai di item gaji mana pun.
	 *
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function deleteComponent( int $id ): void {
		$row = $this->getComponent( $id );
		if ( ! $row ) {
			throw new \InvalidArgumentException( 'Komponen gaji tidak ditemukan.' );
		}
		if ( in_array( strtolower( trim( (string) ( $row['code'] ?? '' ) ) ), self::RESERVED_DEDUCTION_CODES, true ) ) {
			throw new \RuntimeException( "Komponen '{$row['name']}' berkode '" . (string) ( $row['code'] ?? '' ) . "' tidak dapat dihapus: kode itu terkunci untuk klasifikasi jurnal BPJS/PPh 21. Nonaktifkan saja bila tidak dipakai lagi." );
		}
		if ( $this->isComponentUsed( $id ) ) {
			throw new \RuntimeException( "Komponen '{$row['name']}' sudah dipakai di gaji sehingga tidak dapat dihapus. Nonaktifkan saja bila tidak dipakai lagi." );
		}

		$this->wpdb->delete( $this->components, [ 'id' => $id ] );

		AuditLogger::log(
			'payroll_component_delete',
			'payroll_component',
			(string) ( $row['code'] ?? $id ),
			$row,
			null
		);
		ChangeLog::note( 'payroll', "Komponen gaji '" . (string) ( $row['name'] ?? '' ) . "' dihapus." );
		DataVersion::bump( 'payroll' );
	}

	/**
	 * Komponen dipakai bila ada satu saja baris di
	 * sb_payroll_item_components yang merujuknya (draft maupun terkunci)
	 * ATAU ada pengajuan lembur (diajukan maupun disetujui) yang memakai
	 * jenisnya — menghapus jenis itu akan mengubah tarif lembur yang
	 * sudah disetujui menjadi pengali default tanpa jejak.
	 */
	public function isComponentUsed( int $id ): bool {
		if ( $id <= 0 ) {
			return false;
		}
		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->item_components} WHERE component_id = %d ORDER BY id ASC", $id ),
			ARRAY_A
		);
		if ( count( $rows ) > 0 ) {
			return true;
		}
		$requests = (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->wpdb->prefix}sb_overtime_requests WHERE component_id = %d ORDER BY id ASC", $id ),
			ARRAY_A
		);
		return count( $requests ) > 0;
	}

	/**
	 * Nilai komponen yang dipakai satu item gaji, urut id.
	 * Dipakai PayrollService (hitung ulang draft, ubah item) dan halaman
	 * admin untuk menampilkan rincian per item.
	 *
	 * @return array<int, array>
	 */
	public function listItemComponents( int $itemId ): array {
		if ( $itemId <= 0 ) {
			return [];
		}
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->item_components} WHERE item_id = %d ORDER BY id ASC", $itemId ),
			ARRAY_A
		);
	}

	private function normalizeCode( mixed $code ): string {
		$code = strtolower( trim( (string) $code ) );
		if ( ! preg_match( '/^[a-z0-9_]{2,50}$/', $code ) ) {
			throw new \InvalidArgumentException( 'Kode komponen harus 2–50 karakter huruf kecil, angka, atau garis bawah.' );
		}
		return $code;
	}

	private function normalizeName( mixed $name ): string {
		$name = trim( (string) $name );
		if ( $name === '' ) {
			throw new \InvalidArgumentException( 'Nama komponen wajib diisi.' );
		}
		// Fallback strlen(): server tanpa ekstensi mbstring tidak boleh
		// fatal — panjang byte cukup untuk batas nama komponen ini.
		$name_length = function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name );
		if ( $name_length > 100 ) {
			throw new \InvalidArgumentException( 'Nama komponen maksimal 100 karakter.' );
		}
		return $name;
	}

	private function normalizeKind( mixed $kind ): string {
		$kind = strtolower( trim( (string) $kind ) );
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			throw new \InvalidArgumentException( 'Jenis komponen harus potongan atau lembur.' );
		}
		return $kind;
	}

	private function normalizeCalcType( string $kind, mixed $calc_type ): string {
		$calc_type = strtolower( trim( (string) $calc_type ) );
		if ( ! in_array( $calc_type, self::CALC_TYPES_BY_KIND[ $kind ] ?? [], true ) ) {
			throw new \InvalidArgumentException( "Cara hitung '{$calc_type}' tidak berlaku untuk jenis '{$kind}'." );
		}
		return $calc_type;
	}

	/**
	 * Normalisasi nilai master per cara hitung:
	 * manual -> NULL; tetap -> integer Rupiah >= 0;
	 * persen_gaji -> angka 0 < v <= 100; pengali -> angka > 0.
	 *
	 * @return int|float|null
	 * @throws \InvalidArgumentException
	 */
	private function normalizeCalcValue( string $calc_type, mixed $value ): int|float|null {
		if ( $calc_type === 'manual' ) {
			return null;
		}
		if ( $calc_type === 'tetap' ) {
			if ( ! is_int( $value ) && ! ( is_string( $value ) && preg_match( '/^-?\d+$/', (string) $value ) ) ) {
				throw new \InvalidArgumentException( 'Nilai potongan tetap harus bilangan bulat Rupiah.' );
			}
			$value = (int) $value;
			if ( $value < 0 ) {
				throw new \InvalidArgumentException( 'Nilai potongan tetap tidak boleh negatif.' );
			}
			return $value;
		}
		if ( ! is_numeric( $value ) ) {
			throw new \InvalidArgumentException( 'Nilai komponen harus angka.' );
		}
		$value = (float) $value;
		if ( $calc_type === 'persen_gaji' ) {
			if ( $value <= 0 || $value > 100 ) {
				throw new \InvalidArgumentException( 'Persen gaji harus lebih dari 0 dan maksimal 100.' );
			}
			return $value;
		}
		if ( $value <= 0 ) {
			throw new \InvalidArgumentException( 'Pengali lembur harus lebih dari 0.' );
		}
		return $value;
	}

	private function now(): string {
		return function_exists( 'current_time' ) ? SbTime::now() : gmdate( 'Y-m-d H:i:s' );
	}
}
