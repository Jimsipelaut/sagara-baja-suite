<?php
namespace SagaraBaja\Modules\Sales\Services;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Core\Helpers\WarehouseGuard;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Core\Helpers\SbTime;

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
 */
class ShiftService {

	private \wpdb $wpdb;
	private string $table;

	public function __construct( \wpdb $wpdb ) {
		$this->wpdb  = $wpdb;
		$this->table = $wpdb->prefix . 'sb_cashier_shifts';
	}

	/**
	 * Buka shift baru. Tolak jika kasir sudah punya shift terbuka di gudang yang sama.
	 *
	 * @throws \RuntimeException
	 */
	public function open( int $cashier_user_id, int $warehouse_id, int $opening_cash = 0, string $notes = '' ): int {
		if ( $opening_cash < 0 ) {
			throw new \InvalidArgumentException( 'Modal kas awal tidak boleh negatif.' );
		}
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

			$result = $this->wpdb->insert( $this->table, [
				'cashier_user_id' => $cashier_user_id,
				'warehouse_id'    => $warehouse_id,
				'opened_at'       => SbTime::now(),
				'opening_cash'    => $opening_cash,
				'notes'           => $notes ?: null,
				'status'          => 'open',
			] );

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
	 * Buka shift, atau LANJUTKAN shift yang sudah terbuka (0.17.71,
	 * dipulihkan 0.17.78 sesudah pemecahan plugin 0.17.78 berbasis
	 * 0.17.69 membuangnya): form buka shift bisa tampil basi (cache)
	 * padahal shift masih terbuka; resume memakai shift lama, kas
	 * awal tidak ditimpa, bukan error buntu.
	 *
	 * @return array{shift_id:int,resumed:bool}
	 */
	public function open_or_resume( int $cashier_user_id, int $warehouse_id, int $opening_cash = 0, string $notes = '' ): array {
		$existing = $this->getOpenShift( $cashier_user_id, $warehouse_id );
		if ( $existing ) {
			return [ 'shift_id' => (int) $existing['id'], 'resumed' => true ];
		}
		try {
			return [ 'shift_id' => $this->open( $cashier_user_id, $warehouse_id, $opening_cash, $notes ), 'resumed' => false ];
		} catch ( \RuntimeException $e ) {
			$existing = $this->getOpenShift( $cashier_user_id, $warehouse_id );
			if ( $existing ) {
				return [ 'shift_id' => (int) $existing['id'], 'resumed' => true ];
			}
			throw $e;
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
	public function close( int $shift_id, int $closing_cash, string $notes = '', int $actor_user_id = 0, bool $can_close_others = false ): array {
		if ( $closing_cash < 0 ) {
			throw new \InvalidArgumentException( 'Uang tunai fisik akhir shift tidak boleh negatif.' );
		}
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

			$closed_at = SbTime::now();
			// B5 (uji staging 18 Des 2026): hitung kas yang seharusnya
			// ada di laci SEBELUM status berubah — modal awal +
			// pembayaran tunai penjualan shift ini − refund tunai
			// retur atas penjualan shift ini. Selisih = fisik −
			// seharusnya; ditampilkan ke kasir, masuk audit, dan
			// dijurnal ke Kas vs Beban Operasional (5103) supaya
			// laporan kas-bank mencerminkan uang fisik.
			$summary = $this->summaryFor( $shift, $closing_cash );
			WriteGuard::mustAffect(
				$this->wpdb->update( $this->table, [
					'status'       => 'closed',
					'closed_at'    => $closed_at,
					'closing_cash' => $closing_cash,
					'notes'        => $notes ?: $shift['notes'],
				], [ 'id' => $shift_id, 'status' => 'open' ] ),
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
					'closed_by'     => $actor_user_id,
					'closing_cash'  => $closing_cash,
					'expected_cash' => $summary['expected_cash'],
					'difference'    => $summary['difference'],
					'closed_at'     => $closed_at,
					'status'        => 'closed',
				]
			);
			if ( $audit_id === false ) {
				throw new \RuntimeException( 'Gagal mencatat audit penutupan shift.' );
			}

			$journal = new JournalService( $this->wpdb, new NumberingService( $this->wpdb ) );
			if ( $summary['difference'] !== 0
				&& $journal->getAccountByCode( '1101' ) !== null
				&& $journal->getAccountByCode( '5103' ) !== null ) {
				$diff    = $summary['difference'];
				$journal->post(
					'shift_close',
					$shift_id,
					substr( $closed_at, 0, 10 ),
					$diff < 0
						? [
							[ 'account_code' => '5103', 'debit' => -$diff, 'credit' => 0 ],
							[ 'account_code' => '1101', 'debit' => 0, 'credit' => -$diff ],
						]
						: [
							[ 'account_code' => '1101', 'debit' => $diff, 'credit' => 0 ],
							[ 'account_code' => '5103', 'debit' => 0, 'credit' => $diff ],
						],
					'Selisih kas tutup shift #' . $shift_id . ' (' . ( $diff < 0 ? 'kurang' : 'lebih' ) . ')',
					$actor_user_id
				);
			}

			Transaction::commit( $this->wpdb );
		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
		// Sesudah commit: penutupan yang gagal/rollback tidak bump.
		ChangeLog::note( 'sales', 'Shift kasir ditutup.' );
		DataVersion::bump( 'sales' );
		return $summary;
	}

	/**
	 * Ringkasan kas satu shift (B5): modal awal, tunai masuk dari
	 * penjualan shift ini, refund tunai retur, kas seharusnya,
	 * kas fisik akhir, dan selisihnya. Untuk shift terbuka,
	 * closing/difference memakai $closing_cash bila diberikan.
	 *
	 * @return array{shift_id:int, opening_cash:int, cash_sales:int, cash_refunds:int, expected_cash:int, closing_cash:?int, difference:?int}
	 */
	public function summary( int $shift_id, ?int $closing_cash = null ): array {
		$shift = $this->find( $shift_id );
		if ( ! $shift ) {
			throw new \RuntimeException( "Shift ID {$shift_id} tidak ditemukan." );
		}
		return $this->summaryFor( $shift, $closing_cash ?? ( isset( $shift['closing_cash'] ) && $shift['closing_cash'] !== null ? (int) $shift['closing_cash'] : null ) );
	}

	/** Riwayat shift terakhir (terbaru dulu) untuk halaman Shift Kasir. */
	public function history( int $limit = 50 ): array {
		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} ORDER BY id DESC LIMIT %d", max( 1, $limit ) ),
			ARRAY_A
		);
		foreach ( $rows as &$row ) {
			$row['summary'] = $this->summaryFor( $row, isset( $row['closing_cash'] ) && $row['closing_cash'] !== null ? (int) $row['closing_cash'] : null );
		}
		unset( $row );
		return $rows;
	}

	private function summaryFor( array $shift, ?int $closing_cash ): array {
		$shift_id = (int) $shift['id'];
		$sales    = (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->wpdb->prefix}sb_sales WHERE shift_id = %d",
				$shift_id
			),
			ARRAY_A
		);
		$cash_sales   = 0;
		$cash_refunds = 0;
		foreach ( $sales as $sale ) {
			if ( ( $sale['status'] ?? '' ) === 'batal' ) {
				continue;
			}
			$payments = (array) $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT * FROM {$this->wpdb->prefix}sb_payments WHERE sale_id = %d",
					(int) $sale['id']
				),
				ARRAY_A
			);
			foreach ( $payments as $payment ) {
				if ( ( $payment['method'] ?? '' ) === 'tunai' ) {
					$cash_sales += (int) $payment['amount'];
				}
			}
			$returns = (array) $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT * FROM {$this->wpdb->prefix}sb_sale_returns WHERE sale_id = %d ORDER BY id DESC",
					(int) $sale['id']
				),
				ARRAY_A
			);
			foreach ( $returns as $return ) {
				if ( ( $return['status'] ?? '' ) === 'selesai' && ( $return['refund_method'] ?? '' ) === 'tunai' ) {
					$cash_refunds += (int) $return['refund_cash_amount'];
				}
			}
		}
		// Audit B: penerimaan meja kasir (/kasir/) atas penjualan
		// Marketing ber-shift_id NULL — uang tunainya masuk laci
		// kasir penerima tetapi dulu tidak terhitung ringkasan
		// shift mana pun. Hitung pembayaran tunai yang diterima
		// kasir pemilik shift ini di dalam jendela shift
		// [opened_at, closed_at] khusus penjualan shift_id NULL,
		// supaya tidak dobel dengan penjualan ber-shift_id yang
		// sudah terhitung di atas (dan tidak mencuri penerimaan
		// shift lain). Refund tunai retur atas penjualan
		// shift_id NULL yang dicatat kasir ini di jendela yang
		// sama dikurangkan dengan aturan yang sama.
		$cashier_id = (int) ( $shift['cashier_user_id'] ?? 0 );
		$opened_at  = (string) ( $shift['opened_at'] ?? '' );
		$closed_at  = (string) ( $shift['closed_at'] ?? '' );
		if ( $cashier_id > 0 && $opened_at !== '' ) {
			$until = $closed_at !== '' ? $closed_at : SbTime::now();
			$null_sales = (array) $this->wpdb->get_results(
				"SELECT * FROM {$this->wpdb->prefix}sb_sales WHERE shift_id IS NULL",
				ARRAY_A
			);
			foreach ( $null_sales as $sale ) {
				if ( ( $sale['status'] ?? '' ) === 'batal' ) {
					continue;
				}
				$payments = (array) $this->wpdb->get_results(
					$this->wpdb->prepare(
						"SELECT * FROM {$this->wpdb->prefix}sb_payments WHERE sale_id = %d",
						(int) $sale['id']
					),
					ARRAY_A
				);
				foreach ( $payments as $payment ) {
					$paid_at = (string) ( $payment['payment_date'] ?? '' );
					if ( ( $payment['method'] ?? '' ) === 'tunai'
						&& (int) ( $payment['created_by'] ?? 0 ) === $cashier_id
						&& $paid_at >= $opened_at && $paid_at <= $until ) {
						$cash_sales += (int) $payment['amount'];
					}
				}
				$returns = (array) $this->wpdb->get_results(
					$this->wpdb->prepare(
						"SELECT * FROM {$this->wpdb->prefix}sb_sale_returns WHERE sale_id = %d ORDER BY id DESC",
						(int) $sale['id']
					),
					ARRAY_A
				);
				foreach ( $returns as $return ) {
					$returned_at = (string) ( $return['created_at'] ?? '' );
					if ( ( $return['status'] ?? '' ) === 'selesai'
						&& ( $return['refund_method'] ?? '' ) === 'tunai'
						&& (int) ( $return['created_by'] ?? 0 ) === $cashier_id
						&& $returned_at >= $opened_at && $returned_at <= $until ) {
						$cash_refunds += (int) $return['refund_cash_amount'];
					}
				}
			}
		}
		$opening  = (int) ( $shift['opening_cash'] ?? 0 );
		$expected = $opening + $cash_sales - $cash_refunds;
		return [
			'shift_id'      => $shift_id,
			'opening_cash'  => $opening,
			'cash_sales'    => $cash_sales,
			'cash_refunds'  => $cash_refunds,
			'expected_cash' => $expected,
			'closing_cash'  => $closing_cash,
			'difference'    => $closing_cash !== null ? $closing_cash - $expected : null,
		];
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
	 * Shift terbuka milik satu user di gudang mana pun (gerbang POS).
	 * Shift user lain tidak ikut terbaca; beberapa shift sendiri
	 * (gudang berbeda) dipilih yang paling baru dibuka.
	 */
	public function getOpenShiftForUser( int $cashier_user_id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT s.*, w.name AS warehouse_name FROM {$this->table} s LEFT JOIN {$this->wpdb->prefix}sb_warehouses w ON w.id = s.warehouse_id WHERE s.cashier_user_id = %d AND s.status = 'open' ORDER BY s.opened_at DESC, s.id DESC LIMIT 1",
				$cashier_user_id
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
