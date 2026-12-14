<?php
namespace SagaraBaja\Modules\Sales\Services;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Core\Helpers\WarehouseGuard;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * ShiftService
 *
 * Mengelola shift kasir: buka, tutup, cari shift aktif.
 *
 * Invariant:
 * - Seorang kasir hanya boleh punya satu shift 'open' per gudang di satu waktu.
 *   Ditegakkan advisory lock MySQL per kasir+gudang di sekitar
 *   cek+insert (0.17.18) — pola check-then-insert lama balapan dan
 *   bisa menghasilkan dua shift terbuka.
 * - Shift yang sudah ditutup tidak dapat dibuka ulang.
 * - closing_cash dicatat saat tutup shift; bisa nol (kasir menyerahkan semua ke brankas).
 * - SEDANG Tema 9 (0.17.37): kas buka/tutup negatif ditolak di
 *   server (uang fisik laci tidak bisa negatif).
 * - Hanya pemilik shift (atau Owner/Admin lewat $can_close_others)
 *   yang bisa menutup shift; closing_cash tercatat di audit log
 *   dalam transaksi yang sama (0.17.18).
 * - 0.17.43: hitung pecahan — rincian lembar/keping per pecahan
 *   saat buka/tutup shift disimpan JSON (opening_denominations /
 *   closing_denominations, Migration_037). Rincian opsional (alur
 *   lama tanpa rincian tetap jalan), tapi bila dikirim harus
 *   menjumlah persis ke total kasnya; pecahan asing, jumlah
 *   negatif, atau bukan bilangan bulat ditolak server.
 */
class ShiftService {

	/** Pecahan rupiah yang dihitung di laci, terbesar ke terkecil. */
	public const DENOMINATIONS = [ 100000, 50000, 20000, 10000, 5000, 2000, 1000, 500, 200, 100 ];

	private \wpdb $wpdb;
	private string $table;

	public function __construct( \wpdb $wpdb ) {
		$this->wpdb  = $wpdb;
		$this->table = $wpdb->prefix . 'sb_cashier_shifts';
	}

	/**
	 * Normalisasi + validasi rincian pecahan dari form.
	 *
	 * @param mixed $raw Array {pecahan: jumlah} (kunci/nilai boleh
	 *        string angka dari POST), atau null/kosong = tanpa rincian.
	 * @param int $expected_total Total kas yang harus sama persis
	 *        dengan jumlah rincian.
	 * @return array<int,int>|null Rincian bersih {pecahan: jumlah>0}
	 *         terurut terbesar ke terkecil, atau null bila tidak ada
	 *         rincian (semua nol / tidak dikirim).
	 * @throws \InvalidArgumentException Pecahan tidak dikenal,
	 *         jumlah negatif/bukan bilangan bulat, atau jumlah
	 *         rincian tidak sama dengan total.
	 */
	public static function normalizeDenominations( mixed $raw, int $expected_total ): ?array {
		if ( $raw === null || $raw === '' || $raw === [] ) {
			return null;
		}
		if ( ! is_array( $raw ) ) {
			throw new \InvalidArgumentException( 'Rincian pecahan tidak valid.' );
		}
		$clean = [];
		foreach ( $raw as $denomination => $count ) {
			if ( ! is_numeric( $denomination ) || (int) $denomination != $denomination
				|| ! in_array( (int) $denomination, self::DENOMINATIONS, true ) ) {
				throw new \InvalidArgumentException( 'Pecahan uang tidak dikenal: ' . $denomination . '.' );
			}
			if ( is_string( $count ) ) {
				$count = trim( $count );
				if ( $count === '' ) {
					$count = 0;
				}
			}
			if ( ! is_numeric( $count ) || (int) $count != $count ) {
				throw new \InvalidArgumentException( 'Jumlah lembar pecahan Rp ' . number_format( (int) $denomination, 0, ',', '.' ) . ' harus bilangan bulat.' );
			}
			$count = (int) $count;
			if ( $count < 0 ) {
				throw new \InvalidArgumentException( 'Jumlah lembar pecahan tidak boleh negatif.' );
			}
			if ( $count > 0 ) {
				$clean[ (int) $denomination ] = $count;
			}
		}
		if ( $clean === [] ) {
			// Semua nol = kasir tidak mengisi rincian (cara cepat:
			// total manual saja, mis. mengikuti modal kas tetap).
			// Bukan kesalahan — rincian memang opsional.
			return null;
		}
		$total = self::denominationsTotal( $clean );
		if ( $total !== $expected_total ) {
			throw new \InvalidArgumentException( 'Jumlah rincian pecahan (Rp ' . number_format( $total, 0, ',', '.' ) . ') tidak sama dengan total kas (Rp ' . number_format( $expected_total, 0, ',', '.' ) . '). Hitung ulang isi laci.' );
		}
		// Urut terbesar ke terkecil mengikuti DENOMINATIONS.
		$ordered = [];
		foreach ( self::DENOMINATIONS as $denomination ) {
			if ( isset( $clean[ $denomination ] ) ) {
				$ordered[ $denomination ] = $clean[ $denomination ];
			}
		}
		return $ordered;
	}

	/** Total rupiah dari rincian pecahan bersih. */
	public static function denominationsTotal( array $denominations ): int {
		$total = 0;
		foreach ( $denominations as $denomination => $count ) {
			$total += (int) $denomination * (int) $count;
		}
		return $total;
	}

	/**
	 * Baca rincian pecahan tersimpan (JSON) kembali jadi array.
	 * NULL/kosong/rusak (data lama) = null, tidak pernah error.
	 *
	 * @return array<int,int>|null
	 */
	public static function decodeDenominations( mixed $json ): ?array {
		if ( is_array( $json ) ) {
			$decoded = $json;
		} elseif ( is_string( $json ) && trim( $json ) !== '' ) {
			$decoded = json_decode( $json, true );
		} else {
			return null;
		}
		if ( ! is_array( $decoded ) || $decoded === [] ) {
			return null;
		}
		try {
			return self::normalizeDenominations( $decoded, self::denominationsTotal( $decoded ) );
		} catch ( \InvalidArgumentException ) {
			return null;
		}
	}

	/**
	 * Buka shift baru. Tolak jika kasir sudah punya shift terbuka di gudang yang sama.
	 *
	 * @throws \RuntimeException
	 */
	public function open( int $cashier_user_id, int $warehouse_id, int $opening_cash = 0, string $notes = '', ?array $opening_denominations = null ): int {
		if ( $opening_cash < 0 ) {
			throw new \InvalidArgumentException( 'Modal kas awal tidak boleh negatif.' );
		}
		$opening_denominations = self::normalizeDenominations( $opening_denominations, $opening_cash );
		// SEDANG Tema 5 (0.17.33): shift tidak bisa dibuka di
		// gudang fiktif/nonaktif.
		WarehouseGuard::assertWarehouse( $this->wpdb, $warehouse_id );
		// Advisory lock per kasir+gudang: cek shift terbuka + insert
		// berjalan serial terhadap pembukaan bersamaan untuk pasangan
		// yang sama, tanpa mengubah skema (MySQL tidak punya partial
		// unique index untuk status='open'). Lock lepas otomatis bila
		// koneksi mati; RELEASE_LOCK eksplisit di finally.
		$lock_name = 'sb_shift_' . $cashier_user_id . '_' . $warehouse_id;
		$locked = $this->wpdb->get_var(
			$this->wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 10 )
		);
		if ( (int) $locked !== 1 ) {
			throw new \RuntimeException( 'Shift sedang dibuka oleh proses lain — coba lagi sebentar.' );
		}
		try {
			$existing = $this->wpdb->get_var(
				$this->wpdb->prepare(
					"SELECT id FROM {$this->table}
					 WHERE cashier_user_id = %d AND warehouse_id = %d AND status = 'open'
					 LIMIT 1",
					$cashier_user_id, $warehouse_id
				)
			);
			if ( $existing ) {
				throw new \RuntimeException( "Kasir masih memiliki shift terbuka (ID: {$existing}). Tutup shift sebelumnya terlebih dahulu." );
			}

			$row = [
				'cashier_user_id' => $cashier_user_id,
				'warehouse_id'    => $warehouse_id,
				'opened_at'       => current_time( 'mysql' ),
				'opening_cash'    => $opening_cash,
				'notes'           => $notes ?: null,
				'status'          => 'open',
			];
			if ( $opening_denominations !== null ) {
				$row['opening_denominations'] = wp_json_encode( $opening_denominations );
			}
			$result = $this->wpdb->insert( $this->table, $row );

			if ( $result === false ) {
				throw SafeError::dbException( $this->wpdb, 'Gagal membuka shift.' );
			}

			$shift_id = (int) $this->wpdb->insert_id;
			ChangeLog::note( 'sales', 'Shift kasir dibuka.' );
			DataVersion::bump( 'sales' );
			return $shift_id;
		} finally {
			$this->wpdb->get_var(
				$this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name )
			);
		}
	}

	/**
	 * Tutup shift. Catat uang fisik akhir (closing_cash).
	 *
	 * @param int $actor_user_id User yang menutup (0 = user login saat ini).
	 * @param bool $can_close_others True hanya untuk Owner/Admin.
	 * @throws \RuntimeException jika shift tidak ditemukan, sudah
	 *         ditutup, atau penutup bukan pemilik shift.
	 */
	public function close( int $shift_id, int $closing_cash, string $notes = '', int $actor_user_id = 0, bool $can_close_others = false, ?array $closing_denominations = null ): void {
		if ( $closing_cash < 0 ) {
			throw new \InvalidArgumentException( 'Uang tunai fisik akhir shift tidak boleh negatif.' );
		}
		$closing_denominations = self::normalizeDenominations( $closing_denominations, $closing_cash );
		if ( $actor_user_id <= 0 && function_exists( 'get_current_user_id' ) ) {
			$actor_user_id = (int) get_current_user_id();
		}
		Transaction::begin( $this->wpdb );
		try {
			$shift = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE id = %d FOR UPDATE", $shift_id ),
				ARRAY_A
			);

			if ( ! $shift ) {
				throw new \RuntimeException( "Shift ID {$shift_id} tidak ditemukan." );
			}
			if ( $shift['status'] === 'closed' ) {
				throw new \RuntimeException( 'Shift sudah ditutup sebelumnya.' );
			}
			// 0.17.18: kasir lain tidak bisa menutup shift ini dengan
			// closing_cash karangan — hanya pemiliknya, atau
			// Owner/Admin ($can_close_others dari capability pemanggil).
			if ( ! $can_close_others && $actor_user_id !== (int) $shift['cashier_user_id'] ) {
				throw new \RuntimeException( 'Shift ini milik kasir lain — hanya kasir pemiliknya (atau Owner/Admin) yang bisa menutupnya.' );
			}

			$closed_at = current_time( 'mysql' );
			$update = [
				'status'       => 'closed',
				'closed_at'    => $closed_at,
				'closing_cash' => $closing_cash,
				'notes'        => $notes ?: $shift['notes'],
			];
			if ( $closing_denominations !== null ) {
				$update['closing_denominations'] = wp_json_encode( $closing_denominations );
			}
			WriteGuard::mustAffect(
				$this->wpdb->update( $this->table, $update, [ 'id' => $shift_id, 'status' => 'open' ] ),
				$this->wpdb,
				'Gagal menutup shift — statusnya tidak berubah'
			);

			// closing_cash wajib tercatat audit (siapa menutup, berapa
			// uang fisik akhir, selisih terhadap kas awal) — gagal
			// audit membatalkan penutupan.
			$audit_id = ( new AuditLogger( $this->wpdb ) )->record(
				'shift_closed',
				'cashier_shift',
				(string) $shift_id,
				[
					'cashier_user_id' => (int) $shift['cashier_user_id'],
					'warehouse_id'    => (int) $shift['warehouse_id'],
					'opening_cash'    => (int) ( $shift['opening_cash'] ?? 0 ),
					'status'          => 'open',
				],
				[
					'closed_by'    => $actor_user_id,
					'closing_cash' => $closing_cash,
					'closed_at'    => $closed_at,
					'status'       => 'closed',
				]
			);
			if ( $audit_id === false ) {
				throw new \RuntimeException( 'Gagal mencatat audit penutupan shift.' );
			}

			Transaction::commit( $this->wpdb );
		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
		// Sesudah commit: penutupan yang gagal/rollback tidak bump.
		ChangeLog::note( 'sales', 'Shift kasir ditutup.' );
		DataVersion::bump( 'sales' );
	}

	/**
	 * Ambil shift yang sedang terbuka untuk kasir dan gudang tertentu.
	 * Kembalikan null jika tidak ada shift terbuka.
	 */
	public function getOpenShift( int $cashier_user_id, int $warehouse_id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table}
				 WHERE cashier_user_id = %d AND warehouse_id = %d AND status = 'open'
				 LIMIT 1",
				$cashier_user_id, $warehouse_id
			),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Kunci baris shift terbuka milik kasir+gudang (FOR UPDATE) dan
	 * kembalikan barisnya; null bila tidak ada shift terbuka.
	 *
	 * SEDANG Tema 5 (0.17.33) — race tutup shift vs checkout:
	 * gerbang shift dulu membaca tanpa lock, jadi checkout bisa
	 * lolos gerbang lalu commit SESUDAH shift ditutup (penjualan
	 * tercatat di shift tertutup, closing_cash tidak mencakupnya).
	 * Pemanggil WAJIB berada di dalam transaksi: lock baris ini
	 * menahan close() (yang mengunci baris yang sama) sampai
	 * transaksi pemanggil commit/rollback; sebaliknya bila close()
	 * lebih dulu, SELECT ... FOR UPDATE menunggu lalu membaca
	 * status 'closed' terbaru dan gerbang menolak. Urutan lock:
	 * checkout mengunci shift sebelum dokumen barunya; publish
	 * dokumen lama mengunci dokumen lalu shift; close() hanya
	 * shift — tidak ada pasangan urutan terbalik pada baris sama.
	 */
	public function lockOpenShift( int $cashier_user_id, int $warehouse_id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table}
				 WHERE cashier_user_id = %d AND warehouse_id = %d AND status = 'open'
				 LIMIT 1 FOR UPDATE",
				$cashier_user_id, $warehouse_id
			),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Kunci baris shift berdasarkan ID (FOR UPDATE) di dalam
	 * transaksi pemanggil — pasangan close() untuk gerbang
	 * checkout POS yang menyebut shift_id eksplisit. Null bila
	 * shift tidak ditemukan; status/pemilik/gudang divalidasi
	 * pemanggil dari baris terkunci ini.
	 */
	public function lockShiftById( int $shift_id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE id = %d FOR UPDATE", $shift_id ),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Ambil data shift berdasarkan ID.
	 */
	public function find( int $shift_id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE id = %d", $shift_id ),
			ARRAY_A
		);
		return $row ?: null;
	}
}
