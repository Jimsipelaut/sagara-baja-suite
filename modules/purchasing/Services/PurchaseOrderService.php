<?php
namespace SagaraBaja\Modules\Purchasing\Services;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\DateValidator;
use SagaraBaja\Core\Helpers\Decimal;

use SagaraBaja\Core\Database\IdempotencyRegistry;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Inventory\Services\UnitConversionService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Core\Helpers\SafeError;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * PurchaseOrderService
 *
 * Mengelola siklus hidup Purchase Order (PO):
 *   buat draft → setujui → (penerimaan barang via GoodsReceiptService) → batal
 *
 * Invariant yang dijaga:
 * 1. grand_total = subtotal − discount_amount + tax_amount (tax_amount=0 saat non-PKP).
 *    Total dihitung ulang di server dari baris barang — tidak percaya angka dari klien.
 * 2. Stok TIDAK berubah saat PO dibuat atau disetujui. Stok hanya bertambah
 *    saat penerimaan barang, lewat StockService.
 * 3. Pembatalan hanya dari status 'draft' atau 'disetujui', tidak pernah setelah
 *    ada penerimaan barang. Alasan batal wajib diisi.
 * 4. Nomor PO memakai sequence 'purchase_order' (PO-SB/), tidak berbagi dengan
 *    dokumen lain.
 * 5. Semua operasi multi-langkah dibungkus database transaction.
 * 6. Hutang usaha = grand_total − paid_amount. paid_amount tetap 0 di Sprint 3;
 *    pembayaran hutang adalah Sprint 4 (Accounting) — tidak ada metode bayar di sini.
 * 7. (0.17.16, T8 audit logika 8 Des 2026) Diskon header PO tidak
 *    boleh negatif dan tidak boleh melebihi subtotal — DITOLAK,
 *    bukan di-clamp (PO adalah dokumen komitmen ke supplier;
 *    clamp senyap menyembunyikan kesalahan input, beda dengan
 *    diskon kasir POS C-14). Diskon negatif dulu menggelembungkan
 *    grand_total menjadi hutang fiktif yang tidak pernah bisa
 *    dilunasi karena jurnal GR/batas bayar memakai nilai bersih.
 * 8. (0.17.16, T9 audit logika 8 Des 2026) Satuan baris PO harus
 *    sama dengan satuan dasar produk atau punya konversi terdaftar
 *    ke satuan dasar — divalidasi sejak draft dibuat/diubah, bukan
 *    baru gagal saat penerimaan barang (PO disetujui yang tidak
 *    bisa diterima dan tidak bisa diubah = terjebak permanen).
 */
class PurchaseOrderService {

	private \wpdb $wpdb;
	private NumberingService $numbering;
	private SupplierRepository $suppliers;

	private string $t_pos;
	private string $t_items;
	private string $t_receipt_items;

	public function __construct(
		\wpdb $wpdb,
		NumberingService $numbering,
		SupplierRepository $suppliers
	) {
		$this->wpdb      = $wpdb;
		$this->numbering = $numbering;
		$this->suppliers = $suppliers;
		$this->t_pos     = $wpdb->prefix . 'sb_purchase_orders';
		$this->t_items   = $wpdb->prefix . 'sb_purchase_items';
		$this->t_receipt_items = $wpdb->prefix . 'sb_goods_receipt_items';
	}

	// ── Buat Dokumen ─────────────────────────────────────────────────────────

	/**
	 * Buat draft PO. Belum mengubah stok dan belum menimbulkan hutang jatuh tempo
	 * yang bisa dibayar — hutang tercatat saat barang diterima (lihat GoodsReceiptService).
	 *
	 * @param array{
	 *   supplier_id: int,
	 *   warehouse_id: int,
	 *   po_date: string,
	 *   expected_date?: string,
	 *   discount_amount?: int,
	 *   notes?: string,
	 *   created_by?: int,
	 *   idempotency_key?: string — token per tampilan form (0.17.18);
	 *                        kiriman ulang mengembalikan PO asal.
	 *   items: array<array{product_id:int, unit_id:int, qty_ordered:float, unit_cost:int, discount_amount?:int}>
	 * } $data
	 * @return int ID PO baru
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function createDraft( array $data ): int {
		$idem_key = IdempotencyRegistry::normalizeKey( $data['idempotency_key'] ?? null );
		$registry = new IdempotencyRegistry( $this->wpdb );
		// Replay sebelum validasi (pola K5): kiriman ulang transaksi
		// yang sama mengembalikan PO asal apa adanya.
		if ( $idem_key !== null ) {
			$existing_id = $registry->findResult( 'purchase_order_create', $idem_key );
			if ( $existing_id !== null ) {
				return $existing_id;
			}
		}
		$this->validateHeader( $data );
		$items = $this->validateItems( $data['items'] ?? [] );

		$subtotal        = $this->calcSubtotal( $items );
		$discount_amount = $this->validateHeaderDiscount( $subtotal, $data );
		$tax_amount      = 0; // Non-PKP — kolom siap, nilai 0
		$grand_total     = $subtotal - $discount_amount + $tax_amount;

		if ( $grand_total < 0 ) {
			throw new \InvalidArgumentException( 'Total akhir tidak boleh negatif. Periksa diskon.' );
		}

		Transaction::begin( $this->wpdb );
		try {
			if ( $idem_key !== null ) {
				$existing_id = $registry->claim( 'purchase_order_create', $idem_key, (int) ( $data['created_by'] ?? 0 ) );
				if ( $existing_id !== null ) {
					Transaction::commit( $this->wpdb );
					return $existing_id;
				}
			}
			$doc_no = $this->numbering->generate( 'purchase_order' );

			$ok = $this->wpdb->insert( $this->t_pos, [
				'doc_number'      => $doc_no,
				'supplier_id'     => (int) $data['supplier_id'],
				'warehouse_id'    => (int) $data['warehouse_id'],
				'po_date'         => $data['po_date'],
				'expected_date'   => $data['expected_date'] ?? null,
				'subtotal'        => $subtotal,
				'discount_amount' => $discount_amount,
				'tax_amount'      => $tax_amount,
				'grand_total'     => $grand_total,
				'paid_amount'     => 0,
				'status'          => 'draft',
				'notes'           => $data['notes'] ?? null,
				// 0.17.3: pembuat dicatat (kolom created_by, Migration_021)
				// agar cetakan PO bisa mengisi blok Marketing dari data.
				'created_by'      => (int) ( $data['created_by'] ?? 0 ),
			] );

			if ( $ok === false ) {
				throw SafeError::dbException( $this->wpdb, 'Gagal membuat draft PO.' );
			}

			$po_id = (int) $this->wpdb->insert_id;
			$this->insertItems( $po_id, $items );
			if ( $idem_key !== null ) {
				$registry->complete( 'purchase_order_create', $idem_key, $po_id );
			}

			// 0.17.45: tanpa nominal — peristiwa purchasing juga terlihat Gudang (sb_receive_goods) yang tidak berhak harga beli (sb_view_purchase_price).
			ChangeLog::note( 'purchasing', "PO {$doc_no} dibuat." );
			DataVersion::bump( 'purchasing' );
			Transaction::commit( $this->wpdb );
			return $po_id;

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	/**
	 * Ubah draft PO (Fase 3 — form ubah PO di halaman depan /pembelian/).
	 * Hanya status 'draft' dan belum ada penerimaan; header + seluruh baris
	 * diganti, total dihitung ulang di server persis seperti createDraft.
	 *
	 * @param array $data Sama seperti createDraft().
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException jika PO tidak ditemukan / bukan draft.
	 */
	public function updateDraft( int $po_id, array $data ): void {
		$this->validateHeader( $data );
		$items = $this->validateItems( $data['items'] ?? [] );

		$subtotal        = $this->calcSubtotal( $items );
		$discount_amount = $this->validateHeaderDiscount( $subtotal, $data );
		$tax_amount      = 0;
		$grand_total     = $subtotal - $discount_amount + $tax_amount;

		if ( $grand_total < 0 ) {
			throw new \InvalidArgumentException( 'Total akhir tidak boleh negatif. Periksa diskon.' );
		}

		Transaction::begin( $this->wpdb );
		try {
			$po = $this->lockPo( $po_id );
			if ( $po['status'] !== 'draft' ) {
				throw new \RuntimeException( "Hanya draft yang bisa diubah. Status saat ini: {$po['status']}." );
			}
			if ( $this->hasAnyReceipt( $po_id ) ) {
				throw new \RuntimeException( 'PO yang sudah ada penerimaan barang tidak bisa diubah.' );
			}

			// T-04 (0.17.24): pengedit terakhir dicatat — approve()
			// menolak penyetuju = pembuat ATAU pengedit terakhir,
			// jadi segregasi tidak bisa diakali edit-lalu-setujui.
			$updated_by = (int) ( $data['updated_by'] ?? 0 );
			if ( $updated_by <= 0 && function_exists( 'get_current_user_id' ) ) {
				$updated_by = (int) get_current_user_id();
			}
			$ok = $this->wpdb->update( $this->t_pos, [
				'updated_by'      => $updated_by > 0 ? $updated_by : null,
				'supplier_id'     => (int) $data['supplier_id'],
				'warehouse_id'    => (int) $data['warehouse_id'],
				'po_date'         => $data['po_date'],
				'expected_date'   => $data['expected_date'] ?? null,
				'subtotal'        => $subtotal,
				'discount_amount' => $discount_amount,
				'tax_amount'      => $tax_amount,
				'grand_total'     => $grand_total,
				'notes'           => $data['notes'] ?? null,
			], [ 'id' => $po_id ] );

			if ( $ok === false ) {
				throw SafeError::dbException( $this->wpdb, 'Gagal mengubah draft PO.' );
			}

			WriteGuard::mustSucceed(
				$this->wpdb->delete( $this->t_items, [ 'po_id' => $po_id ] ),
				$this->wpdb,
				'Gagal menghapus baris PO lama saat mengubah draft'
			);
			$this->insertItems( $po_id, $items );

			AuditLogger::log(
				'po_update',
				'purchase_order',
				$po['doc_number'],
				[ 'grand_total' => (int) $po['grand_total'] ],
				[ 'grand_total' => $grand_total ]
			);

			ChangeLog::note( 'purchasing', "Draft PO {$po['doc_number']} diubah." );
			DataVersion::bump( 'purchasing' );
			Transaction::commit( $this->wpdb );

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	// ── Transisi Status ──────────────────────────────────────────────────────

	/**
	 * Setujui draft PO: status draft → 'disetujui'. Stok tetap tidak berubah.
	 *
	 * @param int $approved_by ID user WP penyetuju (0 = ambil user login
	 *                         saat ini; dicatat di kolom approved_by,
	 *                         Migration_021, untuk blok Marketing di
	 *                         cetakan PO).
	 * @throws \RuntimeException jika PO tidak ditemukan atau status bukan 'draft'.
	 */
	public function approve( int $po_id, int $approved_by = 0, bool $temporary_by_kasir = false ): void {
		if ( $approved_by <= 0 && function_exists( 'get_current_user_id' ) ) {
			$approved_by = (int) get_current_user_id();
		}

		Transaction::begin( $this->wpdb );
		try {
			$po = $this->lockPo( $po_id );
			if ( $po['status'] !== 'draft' ) {
				throw new \RuntimeException( "Hanya draft yang bisa disetujui. Status saat ini: {$po['status']}." );
			}

			// 0.17.11 Gel.2 (M7): penyetuju PO harus BERBEDA dari pembuat
			// — pembuat tidak boleh menyetujui PO buatannya sendiri
			// (pemisahan tugas). PO lama tanpa pembuat tercatat
			// (created_by 0) tetap bisa disetujui siapa pun.
			// 0.17.80 (keputusan pengguna 24 Des 2026): pengecualian
			// HANYA Ramdan (peran sb_owner) — Owner boleh membuat PO
			// dan menyetujuinya sendiri. Peran lain (termasuk kasir
			// approve sementara dan administrator) tetap tidak boleh
			// menyetujui PO buatan/editannya sendiri.
			$approver_is_owner = $this->userIsOwner( $approved_by );
			$created_by = (int) ( $po['created_by'] ?? 0 );
			if ( ! $approver_is_owner && $created_by > 0 && $approved_by > 0 && $approved_by === $created_by ) {
				throw new \RuntimeException( 'Penyetuju PO harus berbeda dari pembuat PO — pembuat tidak boleh menyetujui PO buatannya sendiri.' );
			}
			// T-04 (0.17.24): pengedit terakhir juga tidak boleh
			// menyetujui — isi draft yang disetujui adalah hasil
			// editannya, sama seperti pembuat. Pengecualian Owner
			// 0.17.80 berlaku sama di sini.
			$updated_by = (int) ( $po['updated_by'] ?? 0 );
			if ( ! $approver_is_owner && $updated_by > 0 && $approved_by > 0 && $approved_by === $updated_by ) {
				throw new \RuntimeException( 'Penyetuju PO harus berbeda dari pengedit terakhir draft PO — pengedit terakhir tidak boleh menyetujui PO hasil editannya sendiri.' );
			}

			WriteGuard::mustAffect(
				$this->wpdb->update( $this->t_pos, [ 'status' => 'disetujui', 'approved_by' => $approved_by ], [ 'id' => $po_id, 'status' => 'draft' ] ),
				$this->wpdb,
				'Gagal menyetujui PO — statusnya mungkin sudah berubah'
			);

			// C-05: jejak persetujuan PO di audit log (sebelumnya tidak ada
			// entri khusus po_approve; persetujuan hanya terlihat dari
			// perubahan status tanpa jejak siapa/kapan di log).
			$owner_self_approve = $approver_is_owner
				&& $approved_by > 0
				&& ( $approved_by === $created_by || $approved_by === $updated_by );
			AuditLogger::log(
				$temporary_by_kasir ? 'po_approve_sementara_kasir' : ( $owner_self_approve ? 'po_approve_sendiri_owner' : 'po_approve' ),
				'purchase_order',
				$po['doc_number'],
				[ 'status' => 'draft' ],
				[ 'status' => 'disetujui', 'approved_by' => $approved_by, 'owner_self_approve' => $owner_self_approve ]
			);

			ChangeLog::note( 'purchasing', $temporary_by_kasir ? "PO {$po['doc_number']} disetujui sementara oleh kasir (Ramdan tidak di tempat)." : "PO {$po['doc_number']} disetujui." );
			DataVersion::bump( 'purchasing' );
			Transaction::commit( $this->wpdb );

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	/** Penyetuju memegang peran Owner (sb_owner)? Pengecualian segregasi PO 0.17.80 hanya untuk peran ini. */
	private function userIsOwner( int $user_id ): bool {
		if ( $user_id <= 0 || ! function_exists( 'get_userdata' ) ) {
			return false;
		}
		$user  = get_userdata( $user_id );
		$roles = $user ? (array) ( $user->roles ?? [] ) : [];
		return in_array( 'sb_owner', $roles, true );
	}

	/**
	 * Batalkan PO. Hanya dari 'draft' atau 'disetujui', dan tidak pernah setelah
	 * ada penerimaan barang. Alasan wajib diisi.
	 *
	 * @throws \InvalidArgumentException jika alasan kosong.
	 * @throws \RuntimeException jika PO sudah diterima (sebagian/penuh) atau sudah batal.
	 */
	public function cancel( int $po_id, string $reason ): void {
		if ( trim( $reason ) === '' ) {
			throw new \InvalidArgumentException( 'Alasan pembatalan wajib diisi.' );
		}

		Transaction::begin( $this->wpdb );
		try {
			$po = $this->lockPo( $po_id );
			if ( $po['status'] === 'batal' ) {
				throw new \RuntimeException( 'PO sudah dibatalkan sebelumnya.' );
			}
			if ( in_array( $po['status'], [ 'diterima_sebagian', 'diterima' ], true ) ) {
				throw new \RuntimeException( 'PO yang sudah ada penerimaan barang tidak bisa dibatalkan.' );
			}
			if ( $this->hasAnyReceipt( $po_id ) ) {
				throw new \RuntimeException( 'PO yang sudah ada penerimaan barang tidak bisa dibatalkan.' );
			}

			WriteGuard::mustAffect(
				$this->wpdb->update( $this->t_pos, [
					'status'        => 'batal',
					'cancel_reason' => $reason,
				], [ 'id' => $po_id, 'status' => (string) $po['status'] ] ),
				$this->wpdb,
				'Gagal membatalkan PO — statusnya mungkin sudah berubah'
			);
			ChangeLog::note( 'purchasing', "PO {$po['doc_number']} dibatalkan — alasan: {$reason}." );
			DataVersion::bump( 'purchasing' );
			Transaction::commit( $this->wpdb );

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	// ── Baca ─────────────────────────────────────────────────────────────────

	public function find( int $po_id ): ?array {
		return $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_pos} WHERE id = %d", $po_id ),
			ARRAY_A
		) ?: null;
	}

	public function getItems( int $po_id ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT i.*, p.name AS product_name, p.sku AS product_sku, u.name AS unit_name
				 FROM {$this->t_items} i
				 LEFT JOIN {$this->wpdb->prefix}sb_products p ON p.id = i.product_id
				 LEFT JOIN {$this->wpdb->prefix}sb_units u ON u.id = i.unit_id
				 WHERE i.po_id = %d",
				$po_id
			),
			ARRAY_A
		);
	}

	public function getReceipts( int $po_id ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->wpdb->prefix}sb_goods_receipts WHERE po_id = %d ORDER BY receipt_date ASC, id ASC",
				$po_id
			),
			ARRAY_A
		);
	}

	/**
	 * Hutang usaha atas PO ini: grand_total − paid_amount.
	 * Di Sprint 3 paid_amount selalu 0 (pembayaran hutang = Sprint 4).
	 */
	public function getPayableAmount( int $po_id ): int {
		$po = $this->find( $po_id );
		if ( ! $po ) {
			throw new \RuntimeException( "PO ID {$po_id} tidak ditemukan." );
		}
		return (int) $po['grand_total'] - (int) $po['paid_amount'];
	}

	/**
	 * Nilai barang yang SUDAH DITERIMA atas PO ini, bersih setelah
	 * diskon (0.17.11 Gel.2, S3/M7) — batas atas pembayaran hutang.
	 * Dijumlah dari net_amount tiap baris tanda terima. Baris lama
	 * sebelum 0.17.11 tidak punya net_amount (NULL): untuk PO itu
	 * dipakai perkiraan proporsional grand_total × (nilai kotor
	 * diterima / nilai kotor dipesan) — untuk PO yang sudah diterima
	 * penuh hasilnya PERSIS grand_total. Bila tidak ada penerimaan
	 * sama sekali, hasilnya 0.
	 */
	public function getReceivedNetValue( int $po_id ): int {
		$po = $this->find( $po_id );
		if ( ! $po ) {
			throw new \RuntimeException( "PO ID {$po_id} tidak ditemukan." );
		}
		$items = $this->getItems( $po_id );

		$net_sum        = 0;
		$has_legacy     = false;
		$received_gross = 0;
		foreach ( $this->getReceipts( $po_id ) as $receipt ) {
			foreach ( $this->getReceiptItemsForReceipt( (int) $receipt['id'] ) as $row ) {
				$received_gross += (int) round( (float) $row['qty_received'] * (int) $row['unit_cost'] );
				if ( ! isset( $row['net_amount'] ) || $row['net_amount'] === null ) {
					$has_legacy = true;
				} else {
					$net_sum += (int) $row['net_amount'];
				}
			}
		}
		if ( ! $has_legacy ) {
			return $net_sum;
		}
		$ordered_gross = 0;
		foreach ( $items as $item ) {
			$ordered_gross += (int) round( (float) $item['qty_ordered'] * (int) $item['unit_cost'] );
		}
		if ( $ordered_gross <= 0 ) {
			return 0;
		}
		return (int) round( (int) $po['grand_total'] * $received_gross / $ordered_gross );
	}

	/**
	 * Baris satu tanda terima (dipakai getReceivedNetValue).
	 */
	private function getReceiptItemsForReceipt( int $receipt_id ): array {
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

	/**
	 * Ambil PO dengan row lock. Dipakai di dalam transaksi oleh transisi status.
	 */
	private function lockPo( int $po_id ): array {
		$po = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_pos} WHERE id = %d FOR UPDATE", $po_id ),
			ARRAY_A
		);
		if ( ! $po ) {
			throw new \RuntimeException( "PO ID {$po_id} tidak ditemukan." );
		}
		return $po;
	}

	private function hasAnyReceipt( int $po_id ): bool {
		return count( $this->getReceipts( $po_id ) ) > 0;
	}

	private function validateHeader( array &$data ): void {
		if ( empty( $data['supplier_id'] ) ) {
			throw new \InvalidArgumentException( 'Supplier wajib dipilih.' );
		}
		$supplier = $this->suppliers->find( (int) $data['supplier_id'] );
		if ( ! $supplier ) {
			throw new \InvalidArgumentException( "Supplier ID {$data['supplier_id']} tidak ditemukan." );
		}
		if ( (int) ( $supplier['is_active'] ?? 1 ) !== 1 ) {
			throw new \InvalidArgumentException( "Supplier '{$supplier['name']}' sudah tidak aktif." );
		}
		if ( empty( $data['warehouse_id'] ) ) {
			throw new \InvalidArgumentException( 'Gudang wajib dipilih.' );
		}
		// SEDANG Tema 5 (0.17.33): PO hanya ke gudang ada + aktif
		// (sebelumnya gudang nonaktif tetap diterima).
		\SagaraBaja\Core\Helpers\WarehouseGuard::assertWarehouse( $this->wpdb, (int) $data['warehouse_id'] );
		if ( empty( $data['po_date'] ) ) {
			throw new \InvalidArgumentException( 'Tanggal PO wajib diisi.' );
		}
		// 0.17.21 (RENDAH audit 8 Des 2026): tanggal PO harus
		// format Y-m-d yang nyata dan tidak di masa depan;
		// tanggal perkiraan terima (bila diisi) harus valid dan
		// tidak mendahului tanggal PO. Nilai ternormalisasi
		// ditulis balik ke $data agar yang tersimpan bersih.
		$data['po_date'] = DateValidator::normalizeDate( (string) $data['po_date'], 'Tanggal PO' );
		DateValidator::assertNotFuture( $data['po_date'], 'Tanggal PO' );
		$expected = $data['expected_date'] ?? null;
		if ( $expected !== null && trim( (string) $expected ) !== '' ) {
			$data['expected_date'] = DateValidator::normalizeDate( (string) $expected, 'Tanggal perkiraan terima' );
			if ( $data['expected_date'] < $data['po_date'] ) {
				throw new \InvalidArgumentException( "Tanggal perkiraan terima {$data['expected_date']} mendahului tanggal PO {$data['po_date']} — periksa tanggalnya." );
			}
		} else {
			$data['expected_date'] = null;
		}
	}

	/**
	 * Diskon header PO (T8, 0.17.16): tidak boleh negatif dan tidak
	 * boleh melebihi subtotal. Keduanya DITOLAK dengan pesan jelas —
	 * bukan di-clamp, karena PO adalah dokumen komitmen dan clamp
	 * senyap menyembunyikan kesalahan input. Diskon negatif dulu
	 * diterima dan menggelembungkan grand_total menjadi hutang
	 * fiktif: jurnal penerimaan dan batas pembayaran memakai nilai
	 * bersih, jadi sisanya tidak pernah bisa dilunasi dan PO tidak
	 * pernah mencapai Selesai.
	 *
	 * @throws \InvalidArgumentException
	 */
	private function validateHeaderDiscount( int $subtotal, array $data ): int {
		$discount = (int) ( $data['discount_amount'] ?? 0 );
		if ( $discount < 0 ) {
			throw new \InvalidArgumentException( 'Diskon total PO tidak boleh negatif.' );
		}
		if ( $discount > $subtotal ) {
			throw new \InvalidArgumentException(
				'Diskon total PO (Rp ' . number_format( $discount, 0, ',', '.' )
				. ') melebihi subtotal (Rp ' . number_format( $subtotal, 0, ',', '.' ) . '). Periksa diskon.'
			);
		}
		return $discount;
	}

	private function validateItems( array $raw ): array {
		if ( count( $raw ) === 0 ) {
			throw new \InvalidArgumentException( 'PO harus memiliki minimal 1 baris barang.' );
		}
		$clean = [];
		foreach ( $raw as $i => $row ) {
			$line = $i + 1;
			if ( empty( $row['product_id'] ) ) {
				throw new \InvalidArgumentException( "Baris {$line}: produk wajib dipilih." );
			}
			if ( empty( $row['unit_id'] ) ) {
				throw new \InvalidArgumentException( "Baris {$line}: satuan wajib dipilih." );
			}
			$base_unit = $this->wpdb->get_var(
				$this->wpdb->prepare( "SELECT base_unit_id FROM `{$this->wpdb->prefix}sb_products` WHERE id = %d", (int) $row['product_id'] )
			);
			if ( $base_unit === null ) {
				throw new \InvalidArgumentException( "Baris {$line}: produk ID {$row['product_id']} tidak ditemukan." );
			}
			$unit = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->wpdb->prefix}sb_units WHERE id = %d", (int) $row['unit_id'] ),
				ARRAY_A
			);
			if ( ! $unit ) {
				throw new \InvalidArgumentException( "Baris {$line}: satuan ID {$row['unit_id']} tidak ditemukan." );
			}
			// T9 (0.17.16, audit logika 8 Des 2026): satuan baris
			// harus bisa dikonversi ke satuan dasar produk SEJAK
			// draft. Dulu satuan tanpa konversi lolos, PO disetujui,
			// lalu penerimaan barang selalu gagal konversi — dan PO
			// disetujui tidak bisa diubah, jadi terjebak permanen.
			if ( (int) $row['unit_id'] !== (int) $base_unit ) {
				try {
					( new UnitConversionService( $this->wpdb ) )
						->convert( 1, (int) $row['unit_id'], (int) $base_unit, (int) $row['product_id'] );
				} catch ( \InvalidArgumentException $e ) {
					throw new \InvalidArgumentException(
						"Baris {$line}: satuan '" . (string) ( $unit['name'] ?? $row['unit_id'] )
						. "' tidak punya konversi ke satuan dasar produk — daftarkan konversi satuan dulu atau pesan dalam satuan dasar."
					);
				}
			}
			$qty = (float) ( $row['qty_ordered'] ?? 0 );
			if ( $qty <= 0 ) {
				throw new \InvalidArgumentException( "Baris {$line}: kuantitas pesan harus lebih dari nol." );
			}
			$cost = (int) ( $row['unit_cost'] ?? 0 );
			if ( $cost < 0 ) {
				throw new \InvalidArgumentException( "Baris {$line}: harga beli satuan tidak boleh negatif." );
			}
			$disc       = (int) ( $row['discount_amount'] ?? 0 );
			if ( $disc < 0 ) {
				throw new \InvalidArgumentException( "Baris {$line}: diskon baris tidak boleh negatif." );
			}
			$line_total = Decimal::qtyTimesMoney( $row['qty_ordered'] ?? 0, $cost ) - $disc; // Tema 8: berskala, bukan float
			if ( $line_total < 0 ) {
				throw new \InvalidArgumentException( "Baris {$line}: total baris tidak boleh negatif." );
			}
			$clean[] = [
				'product_id'      => (int) $row['product_id'],
				'unit_id'         => (int) $row['unit_id'],
				'qty_ordered'     => $qty,
				'qty_received'    => 0,
				'unit_cost'       => $cost,
				'discount_amount' => $disc,
				'line_total'      => $line_total,
			];
		}
		return $clean;
	}

	private function calcSubtotal( array $items ): int {
		return array_sum( array_column( $items, 'line_total' ) );
	}

	private function insertItems( int $po_id, array $items ): void {
		foreach ( $items as $item ) {
			$ok = $this->wpdb->insert( $this->t_items, array_merge( [ 'po_id' => $po_id ], $item ) );
			if ( $ok === false ) {
				throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan baris PO.' );
			}
		}
	}
}
