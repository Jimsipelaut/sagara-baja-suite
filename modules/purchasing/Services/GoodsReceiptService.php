<?php
namespace SagaraBaja\Modules\Purchasing\Services;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Helpers\Decimal;
use SagaraBaja\Core\Frontend\DataVersion;

use SagaraBaja\Core\Database\IdempotencyRegistry;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * GoodsReceiptService
 *
 * Mencatat penerimaan barang atas PO yang sudah disetujui:
 *   PO disetujui/diterima_sebagian → tanda terima → stok bertambah → status PO diperbarui
 *
 * Invariant yang dijaga:
 * 1. Penerimaan hanya untuk PO berstatus 'disetujui' atau 'diterima_sebagian'.
 *    PO draft atau batal tidak bisa diterima.
 * 2. Total kumulatif qty_received per baris PO tidak boleh melebihi qty_ordered
 *    (over-receipt ditolak). Semua baris divalidasi dulu sebelum ada mutasi apa pun.
 * 3. Stok bertambah TEPAT SATU KALI per tanda terima, hanya lewat
 *    StockService->add_stock (kartu stok + saldo), dengan ref_type 'goods_receipt'.
 * 4. Status PO menjadi 'diterima' hanya jika SEMUA baris sudah diterima penuh;
 *    jika tidak, 'diterima_sebagian'.
 * 5. Nomor tanda terima memakai sequence 'goods_receipt' (GR-SB/), tidak berbagi
 *    dengan dokumen lain.
 * 6. Hutang usaha atas PO = grand_total − paid_amount. Di Sprint 3 paid_amount
 *    selalu 0 — penerimaan mencatat hutang, bukan membayarnya. Pembayaran
 *    hutang adalah Sprint 4 (Accounting); tidak ada metode bayar di sini.
 * 7. Semua langkah dibungkus database transaction.
 * 8. (0.17.11 Gel.2, S3) Jurnal penerimaan memakai nilai BERSIH: diskon
 *    baris + diskon header PO dialokasikan ke tiap baris penerimaan
 *    (lihat calcReceiptNetAmounts), jadi Σ jurnal penerimaan satu PO
 *    sama dengan grand_total PO bila sudah diterima penuh. Nilai bersih
 *    tiap baris tersimpan di kolom net_amount baris tanda terima.
 * 9. (0.17.11 Gel.2, S5) Baris item PO dikunci FOR UPDATE sebelum
 *    dibaca-diubah (lockPoItems), jadi dua penerimaan bersamaan tidak
 *    bisa menggandakan qty_received, stok, dan hutang.
 * 10. (0.17.11 Gel.2, S4/C-07) Tiap baris penerimaan memperbarui harga
 *     pokok rata-rata bergerak produk (ProductRepository::
 *     applyReceiptCost) dari nilai bersih baris itu.
 *
 * Catatan transaksi (C-01, diperbaiki 27 Nov 2026): semua batas transaksi
 * di sini, di NumberingService, dan di StockService memakai
 * Core\Database\Transaction (penghitung kedalaman). COMMIT di dalam
 * layanan yang dipanggil TIDAK LAGI meng-commit transaksi luar: bila
 * penerimaan gagal di langkah akhir, ROLLBACK membatalkan mutasi stok
 * dan nomor tanda terima sekaligus. Validasi seluruh baris sebelum
 * mutasi pertama tetap dipertahankan sebagai pertahanan kedua.
 */
class GoodsReceiptService {

	private \wpdb $wpdb;
	private NumberingService $numbering;
	private StockService $stock;
	private PurchaseOrderService $po_service;
	private ?JournalService $journal;
	private ProductRepository $products;

	private string $t_receipts;
	private string $t_receipt_items;
	private string $t_po_items;

	public function __construct(
		\wpdb $wpdb,
		NumberingService $numbering,
		StockService $stock,
		PurchaseOrderService $po_service,
		?JournalService $journal = null,
		?ProductRepository $products = null
	) {
		$this->wpdb        = $wpdb;
		$this->numbering   = $numbering;
		$this->stock       = $stock;
		$this->po_service  = $po_service;
		$this->journal     = $journal;
		$this->products    = $products ?? new ProductRepository( $wpdb );
		$this->t_receipts      = $wpdb->prefix . 'sb_goods_receipts';
		$this->t_receipt_items = $wpdb->prefix . 'sb_goods_receipt_items';
		$this->t_po_items      = $wpdb->prefix . 'sb_purchase_items';
	}

	// ── Penerimaan Barang ────────────────────────────────────────────────────

	/**
	 * Terima barang atas PO. Menambah stok dan memperbarui status PO.
	 *
	 * @param array<int, array{po_item_id:int, qty_received:float}> $items
	 * @param string|null $idempotency_key Token per tampilan form
	 *        (0.17.18): kiriman ulang mengembalikan tanda terima asal
	 *        tanpa stok/hutang/jurnal kedua.
	 * @return int ID tanda terima baru (atau asal pada kiriman ulang)
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function receive( int $po_id, array $items, int $received_by, ?string $notes = null, ?string $idempotency_key = null ): int {
		$idem_key = IdempotencyRegistry::normalizeKey( $idempotency_key );
		$registry = new IdempotencyRegistry( $this->wpdb );
		// Replay dicek sebelum validasi status: penerimaan pertama bisa
		// sudah membuat PO 'diterima', kiriman ulang tetap harus
		// mengembalikan tanda terima asal (pola K5/C-13).
		if ( $idem_key !== null ) {
			$existing_id = $registry->findResult( 'goods_receipt:' . $po_id, $idem_key );
			if ( $existing_id !== null ) {
				return $existing_id;
			}
		}
		if ( $received_by <= 0 ) {
			throw new \InvalidArgumentException( 'Penerima barang wajib diisi.' );
		}
		if ( count( $items ) === 0 ) {
			throw new \InvalidArgumentException( 'Penerimaan barang harus memiliki minimal 1 baris.' );
		}

		// Cek cepat sebelum transaksi (PO harus ada dan berstatus bisa diterima).
		$po = $this->po_service->find( $po_id );
		if ( ! $po ) {
			throw new \RuntimeException( "PO ID {$po_id} tidak ditemukan." );
		}
		if ( ! in_array( $po['status'], [ 'disetujui', 'diterima_sebagian' ], true ) ) {
			throw new \RuntimeException( "Penerimaan hanya bisa dilakukan untuk PO berstatus 'disetujui' atau 'diterima_sebagian'. Status saat ini: {$po['status']}." );
		}

		Transaction::begin( $this->wpdb );
		try {
			if ( $idem_key !== null ) {
				$existing_id = $registry->claim( 'goods_receipt:' . $po_id, $idem_key, $received_by );
				if ( $existing_id !== null ) {
					Transaction::commit( $this->wpdb );
					return $existing_id;
				}
			}
			// GR Rp0 tidak berjurnal — guard periode eksplisit (0.17.18).
			if ( $this->journal !== null ) {
				$this->journal->assertPeriodOpen( substr( (string) SbTime::now(), 0, 10 ) );
			}
			// Kunci baris PO dan validasi ulang terhadap data terbaru di dalam
			// transaksi — dua penerimaan bersamaan tidak boleh sama-sama lolos
			// cek over-receipt.
			$po = $this->lockPo( $po_id );
			if ( ! in_array( $po['status'], [ 'disetujui', 'diterima_sebagian' ], true ) ) {
				throw new \RuntimeException( "Penerimaan hanya bisa dilakukan untuk PO berstatus 'disetujui' atau 'diterima_sebagian'. Status saat ini: {$po['status']}." );
			}
			// SEDANG Tema 5 (0.17.33): penerimaan ke gudang PO yang
			// kini nonaktif/fiktif ditolak sebelum tanda terima
			// dibuat (sesudah klaim idempotensi: replay penerimaan
			// lama tetap mengembalikan tanda terima asal).
			\SagaraBaja\Core\Helpers\WarehouseGuard::assertWarehouse( $this->wpdb, (int) $po['warehouse_id'] );
			// S5: kunci baris item PO SEBELUM dibaca — baca-ubah-tulis
			// qty_received dua penerimaan bersamaan tidak boleh saling
			// mendahului. Baris yang tidak ditemukan dilewati di sini;
			// validasi di bawah yang menolaknya sebagai baris asing.
			$this->lockPoItems( array_column( $items, 'po_item_id' ) );
			$po_items = $this->indexPoItems( $this->po_service->getItems( $po_id ) );
			$clean    = $this->validateReceiptItems( $items, $po_items );
			// S3: nilai bersih tiap baris (setelah diskon baris + diskon
			// header) dihitung SEKALI dari keadaan sebelum mutasi —
			// dipakai baris tanda terima, jurnal, dan harga pokok.
			$nets = $this->calcReceiptNetAmounts( $po, $po_items, $clean );

			$receipt_no   = $this->numbering->generate( 'goods_receipt' );
			$receipt_date = SbTime::now();

			$ok = $this->wpdb->insert( $this->t_receipts, [
				'po_id'          => $po_id,
				'receipt_number' => $receipt_no,
				'receipt_date'   => $receipt_date,
				'warehouse_id'   => (int) $po['warehouse_id'],
				'received_by'    => $received_by,
				'notes'          => $notes,
			] );
			if ( $ok === false ) {
				throw SafeError::dbException( $this->wpdb, 'Gagal mencatat tanda terima.' );
			}
			$receipt_id = (int) $this->wpdb->insert_id;

			// T-13 (0.17.25): kunci saldo semua baris penerimaan
			// urutan kanonis sebelum mutasi pertama.
			$this->stock->lockBalancesCanonical( array_map(
				fn( $line ) => [ (int) $po_items[ $line['po_item_id'] ]['product_id'], (int) $po['warehouse_id'] ],
				$clean
			) );

			foreach ( $clean as $line ) {
				$po_item = $po_items[ $line['po_item_id'] ];

				$ok = $this->wpdb->insert( $this->t_receipt_items, [
					'receipt_id'   => $receipt_id,
					'po_item_id'  => $line['po_item_id'],
					'product_id'  => (int) $po_item['product_id'],
					'qty_received' => $line['qty_received'],
					'unit_cost'   => (int) $po_item['unit_cost'],
					'net_amount'  => $nets[ $line['po_item_id'] ],
				] );
				if ( $ok === false ) {
					throw SafeError::dbException( $this->wpdb, 'Gagal mencatat baris tanda terima.' );
				}

				// Stok bertambah tepat satu kali per baris, lewat StockService.
				$added = $this->stock->add_stock(
					(int) $po_item['product_id'],
					(int) $po['warehouse_id'],
					(float) $line['qty_received'],
					'goods_receipt',
					$receipt_no,
					(int) $po_item['unit_id'],
					(int) $po_item['unit_cost'],
					'Penerimaan PO ' . $po['doc_number'],
					$received_by,
					// 0.17.21: nilai kartu stok = nilai BERSIH baris
					// (sesudah diskon), sama dengan dasar jurnal GR —
					// bukan qty × harga kotor.
					(int) $nets[ $line['po_item_id'] ]
				);

				// S4/C-07: harga pokok rata-rata bergerak diperbarui dari
				// nilai bersih baris ini (per satuan dasar). Gagal di sini
				// membatalkan seluruh penerimaan (transaksi yang sama).
				$base_qty = (float) ( $added['qty_added'] ?? 0 );
				if ( $base_qty > 0 ) {
					$this->products->applyReceiptCost(
						(int) $po_item['product_id'],
						$nets[ $line['po_item_id'] ],
						$base_qty
					);
				}

				$new_received = (float) $po_item['qty_received'] + (float) $line['qty_received'];
				WriteGuard::mustAffect(
					$this->wpdb->update(
						$this->t_po_items,
						[ 'qty_received' => $new_received ],
						[ 'id' => $line['po_item_id'] ]
					),
					$this->wpdb,
					'Gagal memperbarui qty diterima baris PO'
				);
			}

			$new_status = $this->calcPoStatusAfterReceipt( $po_id );
			// Status bisa tetap 'diterima_sebagian' (0 baris berubah
			// sah di MySQL) — yang wajib adalah tidak false.
			WriteGuard::mustSucceed(
				$this->wpdb->update( $this->t_pos(), [ 'status' => $new_status ], [ 'id' => $po_id ] ),
				$this->wpdb,
				'Gagal memperbarui status PO sesudah penerimaan'
			);

			// C-05: jejak penerimaan barang di audit log (sebelumnya tidak
			// ada entri khusus goods_receipt; penerimaan hanya terlihat
			// lewat mutasi stok dan nomor tanda terima).
			AuditLogger::log(
				'goods_receipt',
				'goods_receipt',
				$receipt_no,
				[ 'po_id' => $po_id, 'po_number' => $po['doc_number'], 'status' => $po['status'] ],
				[ 'receipt_id' => $receipt_id, 'status' => $new_status, 'received_by' => $received_by, 'items' => $clean ]
			);

			// Jurnal otomatis: persediaan bertambah, hutang usaha
			// bertambah sebesar nilai BERSIH penerimaan tanda terima ini
			// (Σ net_amount per baris — sudah dikurangi diskon baris dan
			// diskon header). Bila PO sudah diterima penuh, Σ seluruh
			// jurnal penerimaan PO ini sama dengan grand_total PO.
			// Kegagalan jurnal sengaja dibiarkan meledak — seluruh
			// penerimaan ikut rollback.
			if ( $this->journal !== null ) {
				$total = 0;
				foreach ( $clean as $line ) {
					$total += $nets[ $line['po_item_id'] ];
				}
				if ( $total > 0 ) {
					$this->journal->post(
						'goods_receipt',
						$receipt_id,
						substr( $receipt_date, 0, 10 ),
						[
							[ 'account_code' => '1104', 'debit' => $total, 'credit' => 0 ],
							[ 'account_code' => '2101', 'debit' => 0, 'credit' => $total ],
						],
						'Penerimaan barang ' . $receipt_no,
						$received_by
					);
				}
			}

			if ( $idem_key !== null ) {
				$registry->complete( 'goods_receipt:' . $po_id, $idem_key, $receipt_id );
			}
			ChangeLog::note( 'purchasing', "Penerimaan barang {$receipt_no} untuk PO {$po['doc_number']} — " . count( $clean ) . ' jenis barang, status PO kini ' . str_replace( '_', ' ', $new_status ) . '.' );
			DataVersion::bump( 'purchasing', 'stock' );
			Transaction::commit( $this->wpdb );
			return $receipt_id;

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	// ── Baca ─────────────────────────────────────────────────────────────────

	public function findReceipt( int $receipt_id ): ?array {
		return $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_receipts} WHERE id = %d", $receipt_id ),
			ARRAY_A
		) ?: null;
	}

	public function getReceiptItems( int $receipt_id ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT i.*, p.name AS product_name, p.sku AS product_sku
				 FROM {$this->t_receipt_items} i
				 LEFT JOIN {$this->wpdb->prefix}sb_products p ON p.id = i.product_id
				 WHERE i.receipt_id = %d",
				$receipt_id
			),
			ARRAY_A
		);
	}

	// ── Helper Privat ─────────────────────────────────────────────────────────

	private function t_pos(): string {
		return $this->wpdb->prefix . 'sb_purchase_orders';
	}

	/**
	 * Ambil PO dengan row lock. Dipakai di dalam transaksi penerimaan.
	 */
	private function lockPo( int $po_id ): array {
		$po = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_pos()} WHERE id = %d FOR UPDATE", $po_id ),
			ARRAY_A
		);
		if ( ! $po ) {
			throw new \RuntimeException( "PO ID {$po_id} tidak ditemukan." );
		}
		return $po;
	}

	/**
	 * Kunci baris item PO dengan row lock (S5). Dipanggil SEBELUM baris
	 * dibaca, dalam urutan ID menaik agar dua transaksi yang mengunci
	 * baris yang sama tidak deadlock. Baris yang tidak ada dilewati —
	 * validasi di bawah yang menolaknya sebagai baris asing.
	 *
	 * @param array<int, mixed> $po_item_ids
	 */
	private function lockPoItems( array $po_item_ids ): void {
		$ids = [];
		foreach ( $po_item_ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				$ids[ $id ] = true;
			}
		}
		ksort( $ids, SORT_NUMERIC );
		foreach ( array_keys( $ids ) as $id ) {
			$this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->t_po_items} WHERE id = %d FOR UPDATE", $id ),
				ARRAY_A
			);
		}
	}

	/**
	 * Alokasi diskon header PO ke tiap baris, proporsional terhadap
	 * line_total (S3). Metode murni — bisa dites tanpa database.
	 * Baris terakhir mendapat sisa, jadi Σ alokasi PASTI sama dengan
	 * diskon header (pembulatan per baris memakai floor agar sisa
	 * baris terakhir tidak pernah negatif).
	 *
	 * @param array<int, int> $line_totals line_total per ID baris PO
	 * @return array<int, int> bagian diskon header per ID baris PO
	 */
	public static function allocateHeaderDiscount( array $line_totals, int $header_discount ): array {
		$shares = [];
		foreach ( $line_totals as $id => $total ) {
			$shares[ $id ] = 0;
		}
		if ( $header_discount <= 0 ) {
			return $shares;
		}
		$subtotal = array_sum( $line_totals );
		if ( $subtotal <= 0 ) {
			return $shares;
		}
		$allocated = 0;
		$last_id   = array_key_last( $line_totals );
		foreach ( $line_totals as $id => $total ) {
			if ( $id === $last_id ) {
				$shares[ $id ] = $header_discount - $allocated;
			} else {
				$shares[ $id ] = (int) floor( $header_discount * (int) $total / $subtotal );
				$allocated    += $shares[ $id ];
			}
		}
		return $shares;
	}

	/**
	 * Nilai bersih tiap baris penerimaan ini (S3).
	 *   nilai bersih baris = line_total − bagian diskon header,
	 *   diambil proporsional dari kuantitas yang diterima kali ini.
	 * Bila penerimaan ini melengkapi baris (kumulatif = qty_ordered),
	 * dipakai SISA bersih (nilai bersih baris − yang sudah diterima)
	 * agar Σ seluruh penerimaan baris itu PERSIS sama dengan nilai
	 * bersih barisnya — pembulatan per penerimaan tidak boleh
	 * menggeser total hutang walau 1 Rupiah. Hasil dijepit ke
	 * [0, sisa bersih] supaya tidak pernah melebihi sisa.
	 *
	 * @param array<int, array{po_item_id:int, qty_received:float}> $clean
	 * @return array<int, int> net_amount per ID baris PO
	 */
	private function calcReceiptNetAmounts( array $po, array $po_items, array $clean ): array {
		$line_totals = [];
		foreach ( $po_items as $id => $item ) {
			$line_totals[ $id ] = isset( $item['line_total'] )
				? (int) $item['line_total']
				: Decimal::qtyTimesMoney( $item['qty_ordered'] ?? 0, (int) $item['unit_cost'] ) - (int) ( $item['discount_amount'] ?? 0 );
		}
		$shares = self::allocateHeaderDiscount( $line_totals, (int) $po['discount_amount'] );

		$nets = [];
		foreach ( $clean as $line ) {
			$po_item        = $po_items[ $line['po_item_id'] ];
			$line_net_total = $line_totals[ $line['po_item_id'] ] - $shares[ $line['po_item_id'] ];
			$already_net    = $this->receivedNetForLine(
				(int) $line['po_item_id'],
				$line_net_total,
				(float) $po_item['qty_ordered'],
				(float) $po_item['qty_received']
			);
			$remaining_net = $line_net_total - $already_net;
			$new_cumulative = (float) $po_item['qty_received'] + (float) $line['qty_received'];
			if ( round( $new_cumulative - (float) $po_item['qty_ordered'], 4 ) >= 0 ) {
				$net = $remaining_net;
			} else {
				$net = (int) round( $line_net_total * (float) $line['qty_received'] / (float) $po_item['qty_ordered'] );
			}
			$nets[ $line['po_item_id'] ] = max( 0, min( $net, $remaining_net ) );
		}
		return $nets;
	}

	/**
	 * Nilai bersih yang SUDAH diterima untuk satu baris PO (Σ net_amount
	 * tanda terima sebelumnya). Baris lama sebelum 0.17.11 tidak punya
	 * net_amount (NULL) — untuk baris itu dipakai perkiraan
	 * proporsional dari nilai bersih barisnya, supaya PO lama yang
	 * diterima sebagian tetap dihitung dengan benar.
	 */
	private function receivedNetForLine( int $po_item_id, int $line_net_total, float $qty_ordered, float $qty_received_before ): int {
		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_receipt_items} WHERE po_item_id = %d", $po_item_id ),
			ARRAY_A
		);
		$has_legacy = false;
		$sum        = 0;
		foreach ( $rows as $row ) {
			if ( ! isset( $row['net_amount'] ) || $row['net_amount'] === null ) {
				$has_legacy = true;
			} else {
				$sum += (int) $row['net_amount'];
			}
		}
		if ( $has_legacy ) {
			if ( $qty_ordered <= 0 ) {
				return 0;
			}
			return (int) round( $line_net_total * $qty_received_before / $qty_ordered );
		}
		return $sum;
	}

	/**
	 * @param array<int, array> $po_items baris PO dari PurchaseOrderService::getItems()
	 * @return array<int, array> dipetakan berdasarkan ID baris PO
	 */
	private function indexPoItems( array $po_items ): array {
		$indexed = [];
		foreach ( $po_items as $row ) {
			$indexed[ (int) $row['id'] ] = $row;
		}
		return $indexed;
	}

	/**
	 * Validasi seluruh baris penerimaan terhadap baris PO.
	 * Menolak: baris kosong, duplikat po_item_id, qty ≤ 0, po_item bukan milik
	 * PO ini, dan kumulatif qty_received melebihi qty_ordered.
	 *
	 * @return array<int, array{po_item_id:int, qty_received:float}>
	 */
	private function validateReceiptItems( array $raw, array $po_items ): array {
		$clean = [];
		$seen  = [];
		foreach ( $raw as $i => $row ) {
			$line = $i + 1;
			$po_item_id = (int) ( $row['po_item_id'] ?? 0 );
			if ( $po_item_id <= 0 ) {
				throw new \InvalidArgumentException( "Baris {$line}: baris PO wajib dipilih." );
			}
			if ( isset( $seen[ $po_item_id ] ) ) {
				throw new \InvalidArgumentException( "Baris {$line}: baris PO yang sama tidak boleh muncul dua kali dalam satu tanda terima." );
			}
			$seen[ $po_item_id ] = true;
			if ( ! isset( $po_items[ $po_item_id ] ) ) {
				throw new \InvalidArgumentException( "Baris {$line}: baris PO ID {$po_item_id} bukan bagian dari PO ini." );
			}
			$qty = (float) ( $row['qty_received'] ?? 0 );
			if ( $qty <= 0 ) {
				throw new \InvalidArgumentException( "Baris {$line}: kuantitas diterima harus lebih dari nol." );
			}
			$po_item   = $po_items[ $po_item_id ];
			$cumulative = (float) $po_item['qty_received'] + $qty;
			if ( round( $cumulative - (float) $po_item['qty_ordered'], 4 ) > 0 ) {
				throw new \InvalidArgumentException(
					"Baris {$line}: kuantitas diterima melebihi kuantitas pesan. Dipesan: {$po_item['qty_ordered']}, sudah diterima: {$po_item['qty_received']}, diminta: {$qty}."
				);
			}
			$clean[] = [ 'po_item_id' => $po_item_id, 'qty_received' => $qty ];
		}
		return $clean;
	}

	/**
	 * Status PO setelah penerimaan: 'diterima' jika semua baris sudah penuh,
	 * jika tidak 'diterima_sebagian'.
	 */
	private function calcPoStatusAfterReceipt( int $po_id ): string {
		$items = $this->po_service->getItems( $po_id );
		foreach ( $items as $item ) {
			if ( round( (float) $item['qty_ordered'] - (float) $item['qty_received'], 4 ) > 0 ) {
				return 'diterima_sebagian';
			}
		}
		return 'diterima';
	}
}
