<?php
namespace SagaraBaja\Modules\Sales\Services;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Helpers\Decimal;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Inventory\Services\UnitConversionService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Modules\Inventory\Services\ThicknessColorService;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * SaleReturnService
 *
 * Retur penjualan / nota kredit (0.17.11 Gelombang 3, temuan audit
 * S10, keputusan user 8 Des 2026 butir 5: "stok kembali setelah cek
 * kondisi, piutang/refund menyesuaikan").
 *
 * State machine dokumen retur (ditegakkan di service, bukan di UI):
 *   selesai → batal
 * Retur dicatat LANGSUNG 'selesai' — tidak ada draft. Alasannya:
 * retur baru dicatat saat barang fisik SUDAH diterima toko dan
 * kondisinya SUDAH dicek di tempat; tidak ada tahap "rencana retur"
 * yang perlu disimpan dulu. Pembatalan retur (void) membalik semua
 * efeknya (stok, jurnal, total penjualan).
 *
 * Invariant yang dijaga:
 * 1. Retur hanya dari penjualan berstatus 'terbit' atau 'lunas'.
 *    Draft, batal, dan 'diretur' (sudah diretur penuh) ditolak.
 * 2. Qty retur kumulatif per baris penjualan tidak boleh melebihi qty
 *    terjual — dicek di dalam transaksi setelah kunci baris penjualan
 *    (FOR UPDATE), jadi dua retur bersamaan tidak sama-sama lolos.
 * 3. Nilai retur per baris proporsional terhadap yang BENAR-BENAR
 *    dibayar untuk baris itu: line_total baris asal (sudah bersih
 *    diskon baris) dikurangi jatah diskon header dokumen (diskon
 *    kasir + diskon Mitra/khusus di discount_amount, dialokasikan
 *    proporsional terhadap subtotal). Jadi retur penuh atas dokumen
 *    lunas mengembalikan persis grand_total, retur sebagian
 *    proporsional terhadap grand_total — bukan terhadap subtotal
 *    sebelum diskon header (perbaikan K1 audit 8 Des 2026: dulu
 *    diskon header diabaikan sehingga refund bisa melebihi uang
 *    yang pernah diterima toko).
 *    Jatah diskon header per baris disimpan menyatu di
 *    discount_amount baris retur (di atas proporsi diskon baris),
 *    sehingga qty × unit_price ≈ line_total + discount_amount.
 * 4. Cek kondisi: hanya item 'baik' yang kembali ke stok jual (lewat
 *    StockService::add_stock → sb_stock_moves). Item 'rusak' tercatat
 *    di baris retur tapi TIDAK menambah stok jual — barang rusak
 *    ditangani di luar stok jual (diperbaiki/dimusnahkan/diklaim ke
 *    supplier lewat jalur tersendiri, bukan lewat retur ini).
 * 5. Jurnal balik (bila JournalService tersedia):
 *      Dr 4101 Penjualan sebesar total retur
 *      Cr 1103 Piutang sebesar bagian yang masih terhutang
 *      Cr 1101 Kas (refund tunai) / 1102 Bank (refund transfer)
 *         sebesar kelebihan di atas sisa piutang.
 *    Jadi retur atas penjualan yang belum lunas mengurangi piutang
 *    (tanpa uang keluar); retur atas penjualan lunas mengembalikan
 *    uang tunai/transfer; retur atas penjualan yang dibayar sebagian
 *    membagi keduanya — piutang dulu sampai habis, sisanya refund.
 * 6. Balik HPP hanya untuk item 'baik' yang kembali ke stok:
 *    Dr 1104 Persediaan / Cr 5101 HPP sebesar Σ qty dasar × harga
 *    pokok rata-rata saat retur (ProductRepository::unitCostForCogs —
 *    sama seperti jurnal HPP Gel.2). Item rusak tidak membalik HPP
 *    karena barangnya tidak kembali ke persediaan jual.
 * 7. Penjualan asal disesuaikan, bukan dihapus: subtotal berkurang
 *    sebesar nilai baris sebelum diskon header, discount_amount
 *    (dan komponen special_discount_amount) berkurang sebesar jatah
 *    diskon header baris yang diretur, grand_total berkurang sebesar
 *    total retur, paid_amount berkurang sebesar refund tunai/
 *    transfer — jadi invarian grand = subtotal − discount_amount
 *    tetap berlaku pada sisa dokumen. Status baru: 'diretur' bila
 *    grand_total jadi 0 (semua barang kembali), 'lunas' bila
 *    paid_amount ≥ grand_total yang baru, selain itu tetap 'terbit'.
 *    Jadi piutang di laporan umur (grand_total − paid_amount)
 *    otomatis benar tanpa perubahan di ReceivablesAgingService.
 * 8. Semua langkah dalam satu database transaction. Gagal di tengah
 *    (stok, jurnal, nomor) membatalkan semuanya.
 * 9. Idempotensi (pola C-13): pemanggil boleh menyertakan
 *    'idempotency_key'. Pengiriman ulang dengan kunci yang sama
 *    mengembalikan ID retur yang sudah tercatat.
 * 10. (0.17.15, K3 audit logika 8 Des 2026) Baris duplikat
 *    sale_item_id dalam satu retur digabung dulu (per kondisi)
 *    dan cek sisa memperhitungkan qty yang sudah diminta baris
 *    lain dalam payload yang sama — dua baris qty penuh tidak
 *    lagi sama-sama lolos dan menggandakan stok kembali.
 * 11. (0.17.15, T5) Retur atas barang yang sudah terkirim tetap
 *    boleh (barang fisik kembali ke toko dan dicek kondisinya);
 *    yang dijaga adalah surat jalan berikutnya tidak boleh
 *    melebihi sisa bersih terjual − terkirim − diretur (lihat
 *    DeliveryNoteService). Void retur menolak penjualan asal
 *    yang sudah batal — penjualan batal tidak hidup lagi.
 * 12. Audit retur kelompok A: uang TIDAK kembali. create() hanya
 *    mengurangi piutang penjualan belum lunas (refund_cash=0);
 *    penjualan lunas wajib createExchange(). Tanggal retur baru
 *    dikunci hari ini Asia/Jakarta. Replay idempoten terikat
 *    tipe/aktor/payload dan retur batal tidak tampil sukses.
 *    Alokasi diskon header largest-remainder + target kumulatif
 *    per baris agar retur berulang tidak menggelembung/melewati
 *    nilai yang dibayar. Barang rusak wajib alasan dan diberi
 *    jejak kartu stok qty_change=0 untuk tinjauan Ramdan.
 */
class SaleReturnService {

	private \wpdb $wpdb;
	private NumberingService $numbering;
	private StockService $stock;
	private ?JournalService $journal;
	private ?ProductRepository $products;
	private SaleService $sales;

	private string $t_returns;
	private string $t_return_items;
	private bool $last_create_was_replay = false;

	public function __construct(
		\wpdb $wpdb,
		NumberingService $numbering,
		StockService $stock,
		SaleService $sales,
		?JournalService $journal = null,
		?ProductRepository $products = null
	) {
		$this->wpdb      = $wpdb;
		$this->numbering = $numbering;
		$this->stock     = $stock;
		$this->sales     = $sales;
		$this->journal   = $journal;
		$this->products  = $products ?? new ProductRepository( $wpdb );
		$this->t_returns      = $wpdb->prefix . 'sb_sale_returns';
		$this->t_return_items = $wpdb->prefix . 'sb_sale_return_items';
	}

	// ── Buat Retur ───────────────────────────────────────────────────────────

	/**
	 * Catat retur atas satu penjualan. Langsung berstatus 'selesai'.
	 *
	 * @param array{
	 *   sale_id:int,
	 *   return_date:string,
	 *   created_by:int,
	 *   refund_method?:'tunai'|'transfer',
	 *   reason?:string,
	 *   notes?:string,
	 *   idempotency_key?:string,
	 *   items:array<array{sale_item_id:int, qty:float, condition:'baik'|'rusak'}>
	 * } $data
	 * @return int ID retur baru (atau ID retur lama bila kunci idempotensi sudah tercatat)
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function create( array $data ): int {
		$this->last_create_was_replay = false;
		$sale_id = (int) ( $data['sale_id'] ?? 0 );
		if ( $sale_id <= 0 ) {
			throw new \InvalidArgumentException( 'Penjualan asal wajib dipilih.' );
		}
		$supplied_date = substr( trim( (string) ( $data['return_date'] ?? '' ) ), 0, 10 );
		// T1 audit retur: refund_method lama diterima sebagai
		// payload historis, tetapi TIDAK pernah dipakai untuk
		// mengeluarkan uang. Penjualan lunas wajib tukar barang.
		$refund_method = $data['refund_method'] ?? null;
		if ( $refund_method !== null && ! in_array( $refund_method, [ 'tunai', 'transfer' ], true ) ) {
			throw new \InvalidArgumentException( "Metode refund '{$refund_method}' tidak dikenali — pilih 'tunai' atau 'transfer'." );
		}
		$idem_key = SaleService::normalizeIdempotencyKey( $data['idempotency_key'] ?? null );
		$items = $this->validateItems( $data['items'] ?? [] );
		$this->assertDamagedReason( $items, (string) ( $data['reason'] ?? '' ) );

		Transaction::begin( $this->wpdb );
		try {
			$sale = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->wpdb->prefix}sb_sales WHERE id = %d FOR UPDATE", $sale_id ),
				ARRAY_A
			);
			if ( ! $sale ) {
				throw new \RuntimeException( "Dokumen penjualan ID {$sale_id} tidak ditemukan." );
			}
			if ( $idem_key !== null ) {
				$existing = $this->replayExisting( $sale_id, $idem_key, 'refund', $data, $items, [] );
				if ( $existing !== null ) {
					$this->last_create_was_replay = true;
					Transaction::commit( $this->wpdb );
					return (int) $existing['id'];
				}
			}
			$return_date = $this->assertReturnDateToday( $supplied_date );
			if ( $this->journal !== null ) {
				$this->journal->assertPeriodOpen( $return_date );
			}
			if ( ! empty( $sale['stock_pending'] ) ) {
				throw new \RuntimeException( 'Barang penjualan ini belum keluar stok (masih antrean kasir, belum lunas) — retur belum bisa dicatat. Void nota/invoice-nya bila batal, atau tunggu pembayaran lunas di kasir.' );
			}
			if ( ! in_array( $sale['status'], [ 'terbit', 'lunas' ], true ) ) {
				if ( $sale['status'] === 'batal' ) {
					throw new \RuntimeException( 'Penjualan yang sudah dibatalkan tidak bisa diretur.' );
				}
				if ( $sale['status'] === 'diretur' ) {
					throw new \RuntimeException( 'Penjualan ini sudah diretur penuh — tidak ada barang yang bisa diretur lagi.' );
				}
				throw new \RuntimeException( "Retur hanya bisa dibuat dari penjualan berstatus 'terbit' atau 'lunas'. Status saat ini: {$sale['status']}." );
			}
			$grand_total = (int) $sale['grand_total'];
			$paid_amount = (int) $sale['paid_amount'];
			if ( $sale['status'] === 'lunas' || $paid_amount >= $grand_total ) {
				throw new \RuntimeException( 'Penjualan sudah lunas — retur hanya bisa tukar barang, uang tidak kembali. Catat lewat retur tukar barang dengan barang pengganti senilai barang yang diretur.' );
			}

			[ $lines, $total, $gross_total, $share_total, $prior ] = $this->calculateReturnLines( $sale, $items );
			$outstanding = max( 0, $grand_total - $paid_amount );
			if ( $total > $outstanding ) {
				throw new \RuntimeException( 'Nilai retur melebihi sisa piutang — uang tidak boleh keluar dari retur. Kurangi qty retur, atau catat tukar barang sesudah penjualan lunas.' );
			}
			if ( $prior['total_value'] + $total > $prior['original_grand'] ) {
				throw new \RuntimeException( 'Nilai retur kumulatif melebihi total penjualan asal — retur ditolak agar tidak menggelembung.' );
			}
			$refund_receivable = $total;
			$refund_cash = 0;
			$doc_no = $this->numbering->generate( 'sale_return' );
			$notes = $this->notesWithDamagedMarker( $data, $items );

			$ok = $this->wpdb->insert( $this->t_returns, [
				'doc_number'               => $doc_no,
				'sale_id'                  => $sale_id,
				'return_date'              => $return_date,
				'status'                   => 'selesai',
				'refund_method'            => $refund_method ?? 'tunai',
				'total_amount'             => $total,
				'refund_receivable_amount' => $refund_receivable,
				'refund_cash_amount'       => $refund_cash,
				'cogs_amount'              => 0,
				'reason'                   => $data['reason'] ?? null,
				'notes'                    => $notes,
				'idempotency_key'          => $idem_key,
				'created_by'               => (int) $data['created_by'],
				'return_type'              => 'refund',
				'replacement_json'         => null,
			] );
			if ( $ok === false ) {
				if ( $idem_key !== null && stripos( (string) $this->wpdb->last_error, 'Duplicate' ) !== false ) {
					$existing = $this->replayExisting( $sale_id, $idem_key, 'refund', $data, $items, [] );
					if ( $existing !== null ) {
						$this->last_create_was_replay = true;
						Transaction::commit( $this->wpdb );
						return (int) $existing['id'];
					}
				}
				throw SafeError::dbException( $this->wpdb, 'Gagal mencatat retur.' );
			}
			$return_id = (int) $this->wpdb->insert_id;
			foreach ( $lines as $line ) {
				$row = $line;
				unset( $row['_gross'], $row['_share'] );
				$ok = $this->wpdb->insert( $this->t_return_items, array_merge( [ 'return_id' => $return_id ], $row ) );
				if ( $ok === false ) {
					throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan baris retur.' );
				}
			}

			// S6: semua saldo terkait (baik + rusak) dikunci
			// kanonis sebelum mutasi/jejak pertama.
			$this->stock->lockBalancesCanonical( array_map(
				static fn( $line ) => [ (int) $line['product_id'], (int) $sale['warehouse_id'] ],
				$lines
			) );
			$cogs_total = 0;
			foreach ( $lines as $line ) {
				if ( $line['condition'] === 'rusak' ) {
					$this->recordDamagedTrace( $line, $sale, $doc_no, (string) ( $data['reason'] ?? '' ), (int) $data['created_by'] );
					continue;
				}
				$added = $this->stock->add_stock(
					$line['product_id'], (int) $sale['warehouse_id'], (float) $line['qty'],
					'sale_return', $doc_no, $line['unit_id'], 0,
					'Retur penjualan ' . $sale['doc_number'], (int) $data['created_by']
				);
				$base_qty = (float) ( $added['qty_added'] ?? $line['qty'] );
				if ( $base_qty > 0 ) {
					$cogs_total += (int) round( $base_qty * $this->products->unitCostForCogs( $line['product_id'], true ) );
				}
			}
			if ( $cogs_total > 0 ) {
				WriteGuard::mustAffect(
					$this->wpdb->update( $this->t_returns, [ 'cogs_amount' => $cogs_total ], [ 'id' => $return_id ] ),
					$this->wpdb, 'Gagal mencatat nilai HPP retur'
				);
			}
			if ( $this->journal !== null && $total > 0 ) {
				$this->journal->post(
					'sale_return', $return_id, $return_date,
					[
						[ 'account_code' => '4101', 'debit' => $total, 'credit' => 0 ],
						[ 'account_code' => '1103', 'debit' => 0, 'credit' => $refund_receivable ],
					],
					'Retur penjualan ' . $sale['doc_number'] . ' (' . $doc_no . ') — mengurangi piutang, uang tidak keluar',
					(int) $data['created_by']
				);
			}
			if ( $this->journal !== null && $cogs_total > 0 ) {
				$this->journal->post(
					'sale_return_cogs', $return_id, $return_date,
					[
						[ 'account_code' => '1104', 'debit' => $cogs_total, 'credit' => 0 ],
						[ 'account_code' => '5101', 'debit' => 0, 'credit' => $cogs_total ],
					],
					'Harga pokok retur penjualan ' . $sale['doc_number'] . ' (' . $doc_no . ')',
					(int) $data['created_by']
				);
			}

			$doc_subtotal = (int) $sale['subtotal'];
			$doc_discount = (int) $sale['discount_amount'];
			$doc_special = (int) ( $sale['special_discount_amount'] ?? 0 );
			$special_share = $share_total >= $doc_discount
				? $doc_special
				: ( $doc_discount > 0 ? Decimal::divRoundHalfUp( $share_total * $doc_special, $doc_discount ) : 0 );
			$special_share = max( 0, min( $special_share, $doc_special, $share_total ) );
			$new_grand = $grand_total - $total;
			$new_status = $new_grand === 0 ? 'diretur' : ( $paid_amount >= $new_grand ? 'lunas' : 'terbit' );
			WriteGuard::mustSucceed( $this->wpdb->update( $this->wpdb->prefix . 'sb_sales', [
				'subtotal'                => max( 0, $doc_subtotal - $gross_total ),
				'discount_amount'         => max( 0, $doc_discount - $share_total ),
				'special_discount_amount' => $doc_special - $special_share,
				'grand_total'             => $new_grand,
				'paid_amount'             => $paid_amount,
				'status'                  => $new_status,
			], [ 'id' => $sale_id ] ), $this->wpdb, 'Gagal menyesuaikan penjualan asal sesudah retur' );

			ChangeLog::note( 'sales', "Retur {$doc_no} atas penjualan {$sale['doc_number']} — nilai " . MoneyFormat::rupiah( $total ) . ' mengurangi piutang, uang tidak keluar.' );
			DataVersion::bump( 'sales' );
			Transaction::commit( $this->wpdb );
			return $return_id;
		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	/**
	 * 0.17.61: retur TUKAR BARANG (keputusan user 22 Des 2026) —
	 * dicatat Marketing, uang TIDAK kembali, ganti barang
	 * barang lain senilai TOTAL harga bersih barang yang diretur
	 * (keputusan user 25 Des 2026: beli 5 retur 3, nilai tukar =
	 * total harga 3 itu; pengganti semua barang boleh, banyak
	 * baris, totalnya sama persis). Stok barang lama (kondisi
	 * baik) masuk lagi ke stok,
	 * barang pengganti keluar, total penjualan & pembayaran TIDAK
	 * berubah, tidak ada refund/piutang berubah. Nilai pengganti
	 * (qty × harga retail master) harus sama dengan nilai bersih
	 * barang yang diretur.
	 *
	 * @param array{sale_id:int,return_date:string,created_by:int,reason?:string,notes?:string,idempotency_key?:string,items:array,replacements:array<array{product_id:int,qty:float,unit_id?:int}>} $data
	 */
	public function createExchange( array $data ): int {
		$this->last_create_was_replay = false;
		$sale_id = (int) ( $data['sale_id'] ?? 0 );
		if ( $sale_id <= 0 ) {
			throw new \InvalidArgumentException( 'Penjualan asal wajib dipilih.' );
		}
		$supplied_date = substr( trim( (string) ( $data['return_date'] ?? '' ) ), 0, 10 );
		$items = $this->validateItems( $data['items'] ?? [] );
		$this->assertDamagedReason( $items, (string) ( $data['reason'] ?? '' ) );
		// T3: pengganti produk+satuan yang sama digabung SEBELUM
		// pembulatan nilai. Penggabungan kedua sesudah satuan
		// dasar ter-resolve menangani campuran unit_id=0 dan
		// unit_id=satuan dasar.
		$replacements = $this->normalizeReplacements( (array) ( $data['replacements'] ?? [] ) );
		$idem_key = SaleService::normalizeIdempotencyKey( $data['idempotency_key'] ?? null );

		Transaction::begin( $this->wpdb );
		try {
			$sale = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->wpdb->prefix}sb_sales WHERE id = %d FOR UPDATE", $sale_id ),
				ARRAY_A
			);
			if ( ! $sale ) {
				throw new \RuntimeException( "Dokumen penjualan ID {$sale_id} tidak ditemukan." );
			}
			if ( $idem_key !== null ) {
				$existing = $this->replayExisting( $sale_id, $idem_key, 'tukar', $data, $items, $replacements );
				if ( $existing !== null ) {
					$this->last_create_was_replay = true;
					Transaction::commit( $this->wpdb );
					return (int) $existing['id'];
				}
			}
			$return_date = $this->assertReturnDateToday( $supplied_date );
			if ( $this->journal !== null ) {
				$this->journal->assertPeriodOpen( $return_date );
			}
			// S1: invariant lunas ditegakkan di service di dalam
			// transaksi yang sama dengan kunci baris penjualan —
			// bukan hanya gerbang frontend/wp-admin.
			if ( ! empty( $sale['stock_pending'] )
				|| ( $sale['status'] ?? '' ) !== 'lunas'
				|| (int) $sale['paid_amount'] < (int) $sale['grand_total'] ) {
				throw new \RuntimeException( 'Retur tukar hanya untuk penjualan yang sudah lunas dan stoknya sudah keluar. Penjualan ini belum lunas — selesaikan pembayaran di kasir dulu, atau void nota/invoice-nya bila batal.' );
			}

			[ $lines, $total, $gross_total, $share_total, $prior ] = $this->calculateReturnLines( $sale, $items );
			if ( $total <= 0 ) {
				throw new \InvalidArgumentException( 'Nilai barang yang diretur Rp0 — retur tukar barang tidak bisa dicatat untuk penjualan tanpa nilai. Void nota/invoice-nya bila batal.' );
			}
			// T2 cap kumulatif: seluruh retur selesai + retur ini
			// tidak boleh melewati uang yang benar-benar dibayar.
			if ( $prior['total_value'] + $total > $prior['original_paid'] ) {
				throw new \RuntimeException( 'Nilai retur kumulatif melebihi jumlah yang sudah dibayar — retur tukar ditolak agar nilai pengganti tidak menggelembung.' );
			}

			$priced = [];
			foreach ( $replacements as $repl ) {
				$product = $this->products->find_by_id( $repl['product_id'] );
				if ( ! $product ) {
					throw new \InvalidArgumentException( 'Barang pengganti tidak ditemukan.' );
				}
				if ( (int) ( $product['is_active'] ?? 1 ) !== 1 ) {
					throw new \InvalidArgumentException( 'Barang pengganti "' . (string) ( $product['name'] ?? '' ) . '" sudah tidak aktif dan tidak bisa dikeluarkan sebagai pengganti.' );
				}
				if ( $repl['unit_id'] <= 0 ) {
					$repl['unit_id'] = (int) $product['base_unit_id'];
				}
				$factor = 1.0;
				$base_id = (int) ( $product['base_unit_id'] ?? 0 );
				if ( $repl['unit_id'] > 0 && $base_id > 0 && $repl['unit_id'] !== $base_id ) {
					try {
						$factor = ( new UnitConversionService( $this->wpdb ) )->convert( 1, $repl['unit_id'], $base_id, $repl['product_id'] );
					} catch ( \InvalidArgumentException $e ) {
						throw new \InvalidArgumentException( 'Satuan barang pengganti "' . (string) ( $product['name'] ?? '' ) . '" tidak punya konversi ke satuan dasarnya — daftarkan konversi satuan dulu atau pakai satuan dasar.' );
					}
				}
				$unit_price = (int) round( (int) $product['sell_price_retail'] * $factor );
				if ( $unit_price <= 0 ) {
					throw new \InvalidArgumentException( 'Harga barang pengganti "' . (string) ( $product['name'] ?? '' ) . '" masih Rp0 di master — minta Ramdan (Owner) mengisi harga jualnya dulu.' );
				}
				$unit = $this->unitSnapshot( $repl['unit_id'], $product );
				$thickness = isset( $product['thickness_mm'] ) && $product['thickness_mm'] !== null && $product['thickness_mm'] !== ''
					? (float) $product['thickness_mm'] : null;
				$color = $thickness !== null ? ThicknessColorService::for_thickness( $thickness ) : null;
				$key = $repl['product_id'] . '|' . $repl['unit_id'];
				if ( isset( $priced[ $key ] ) ) {
					$priced[ $key ]['qty'] = round( $priced[ $key ]['qty'] + $repl['qty'], 4 );
					continue;
				}
				$priced[ $key ] = [
					'product_id' => $repl['product_id'],
					'product_name' => (string) ( $product['name'] ?? '' ),
					'product_sku' => (string) ( $product['sku'] ?? '' ),
					'grade_thickness_mm' => $thickness,
					'grade_label' => $thickness !== null ? 'Grade ' . number_format( $thickness, 1, ',', '.' ) . ' mm' : 'Tanpa grade',
					'grade_color' => $color['name'] ?? ( $product['thickness_color'] ?? null ),
					'qty' => $repl['qty'],
					'unit_id' => $repl['unit_id'],
					'unit_name' => $unit['name'],
					'unit_code' => $unit['code'],
					'unit_price' => $unit_price,
					'line_total' => 0,
					'cogs_amount' => 0,
				];
			}
			$replacements = array_values( $priced );
			$repl_total = 0;
			foreach ( $replacements as &$repl ) {
				$repl['line_total'] = Decimal::qtyTimesMoney( $repl['qty'], $repl['unit_price'] );
				$repl_total += $repl['line_total'];
			}
			unset( $repl );
			if ( $repl_total !== $total ) {
				throw new \InvalidArgumentException( 'Total barang pengganti (Rp ' . number_format( $repl_total, 0, ',', '.' ) . ') harus sama persis dengan total nilai barang yang diretur (Rp ' . number_format( $total, 0, ',', '.' ) . ') — uang tidak kembali, sesuaikan barang penggantinya.' );
			}
			if ( ! SaleService::isOwnerActor() ) {
				$this->sales->assertNotBelowCost( $replacements );
			}

			$doc_no = $this->numbering->generate( 'sale_return' );
			$notes = trim( 'Tukar barang (uang tidak kembali). ' . (string) ( $data['notes'] ?? '' ) );
			if ( $this->hasDamaged( $items ) && ! SaleService::isOwnerActor() ) {
				$notes = trim( $notes . ' [Rusak: menunggu tinjauan Ramdan]' );
			}
			$ok = $this->wpdb->insert( $this->t_returns, [
				'doc_number' => $doc_no,
				'sale_id' => $sale_id,
				'return_date' => $return_date,
				'status' => 'selesai',
				'refund_method' => 'tunai',
				'total_amount' => $total,
				'refund_receivable_amount' => 0,
				'refund_cash_amount' => 0,
				'cogs_amount' => 0,
				'reason' => $data['reason'] ?? null,
				'notes' => $notes,
				'idempotency_key' => $idem_key,
				'created_by' => (int) $data['created_by'],
				'return_type' => 'tukar',
				'replacement_json' => wp_json_encode( $replacements ),
			] );
			if ( $ok === false ) {
				if ( $idem_key !== null && stripos( (string) $this->wpdb->last_error, 'Duplicate' ) !== false ) {
					$existing = $this->replayExisting( $sale_id, $idem_key, 'tukar', $data, $items, $replacements );
					if ( $existing !== null ) {
						$this->last_create_was_replay = true;
						Transaction::commit( $this->wpdb );
						return (int) $existing['id'];
					}
				}
				throw SafeError::dbException( $this->wpdb, 'Gagal mencatat retur tukar barang.' );
			}
			$return_id = (int) $this->wpdb->insert_id;
			foreach ( $lines as $line ) {
				$row = $line;
				unset( $row['_gross'], $row['_share'] );
				$ok = $this->wpdb->insert( $this->t_return_items, array_merge( [ 'return_id' => $return_id ], $row ) );
				if ( $ok === false ) {
					throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan baris retur.' );
				}
			}

			// S6: kunci kanonis SEMUA saldo yang akan disentuh
			// (retur baik/rusak + pengganti) sebelum mutasi pertama.
			$pairs = array_map(
				static fn( $line ) => [ (int) $line['product_id'], (int) $sale['warehouse_id'] ],
				$lines
			);
			foreach ( $replacements as $repl ) {
				$pairs[] = [ (int) $repl['product_id'], (int) $sale['warehouse_id'] ];
			}
			$this->stock->lockBalancesCanonical( $pairs );

			$cogs_return = 0;
			foreach ( $lines as $line ) {
				if ( $line['condition'] === 'rusak' ) {
					$this->recordDamagedTrace( $line, $sale, $doc_no, (string) ( $data['reason'] ?? '' ), (int) $data['created_by'] );
					continue;
				}
				$added = $this->stock->add_stock( $line['product_id'], (int) $sale['warehouse_id'], (float) $line['qty'], 'sale_return', $doc_no, $line['unit_id'], 0, 'Retur tukar barang ' . $sale['doc_number'], (int) $data['created_by'] );
				$base = (float) ( $added['qty_added'] ?? $line['qty'] );
				if ( $base > 0 ) {
					$cogs_return += (int) round( $base * $this->products->unitCostForCogs( $line['product_id'], true ) );
				}
			}
			$cogs_repl = 0;
			foreach ( $replacements as &$repl ) {
				$deducted = $this->stock->deduct_stock( $repl['product_id'], (int) $sale['warehouse_id'], (float) $repl['qty'], 'sale_exchange', $doc_no, $repl['unit_id'], 0, 'Barang pengganti retur ' . $sale['doc_number'], (int) $data['created_by'] );
				$base = (float) ( $deducted['qty_deducted'] ?? $repl['qty'] );
				$unit_cost = $base > 0 ? $this->products->unitCostForCogs( $repl['product_id'], true ) : 0.0;
				$repl['base_qty'] = $base;
				$repl['unit_cost_cogs'] = $unit_cost;
				$repl['cogs_amount'] = (int) round( $base * $unit_cost );
				$cogs_repl += $repl['cogs_amount'];
			}
			unset( $repl );
			// S11: snapshot pengganti final (nama/grade/satuan +
			// COGS per baris) disimpan balik sebelum commit.
			WriteGuard::mustAffect(
				$this->wpdb->update( $this->t_returns, [
					'cogs_amount' => $cogs_return,
					'replacement_json' => wp_json_encode( $replacements ),
				], [ 'id' => $return_id ] ),
				$this->wpdb, 'Gagal menyimpan snapshot barang pengganti retur'
			);
			if ( $this->journal !== null && $cogs_return > 0 ) {
				$this->journal->post( 'sale_return_cogs', $return_id, $return_date, [
					[ 'account_code' => '1104', 'debit' => $cogs_return, 'credit' => 0 ],
					[ 'account_code' => '5101', 'debit' => 0, 'credit' => $cogs_return ],
				], 'Harga pokok retur tukar ' . $sale['doc_number'] . ' (' . $doc_no . ')', (int) $data['created_by'] );
			}
			if ( $this->journal !== null && $cogs_repl > 0 ) {
				$this->journal->post( 'sale_exchange_cogs', $return_id, $return_date, [
					[ 'account_code' => '5101', 'debit' => $cogs_repl, 'credit' => 0 ],
					[ 'account_code' => '1104', 'debit' => 0, 'credit' => $cogs_repl ],
				], 'Harga pokok barang pengganti ' . $sale['doc_number'] . ' (' . $doc_no . ')', (int) $data['created_by'] );
			}
			ChangeLog::note( 'sales', "Retur tukar barang {$doc_no} atas penjualan {$sale['doc_number']} — nilai " . MoneyFormat::rupiah( $total ) . ', uang tidak kembali.' );
			DataVersion::bump( 'sales' );
			Transaction::commit( $this->wpdb );
			return $return_id;
		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	// ── Pembatalan Retur ─────────────────────────────────────────────────────

	/**
	 * Batalkan retur yang sudah 'selesai'. Membalik semua efeknya:
	 * stok baik yang sempat kembali dikurangi lagi, jurnal balik
	 * dibalik, dan total penjualan asal dipulihkan.
	 *
	 * @throws \InvalidArgumentException jika alasan kosong.
	 * @throws \RuntimeException jika status bukan 'selesai'.
	 */
	public function void( int $return_id, string $reason, int $voided_by, bool $can_void_others = false ): void {
		if ( trim( $reason ) === '' ) {
			throw new \InvalidArgumentException( 'Alasan pembatalan retur wajib diisi.' );
		}

		Transaction::begin( $this->wpdb );
		try {
			// T5 (0.17.15): baris retur dikunci FOR UPDATE — dua void
			// bersamaan tidak sama-sama membalik stok/jurnal.
			$retur = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->t_returns} WHERE id = %d FOR UPDATE", $return_id ),
				ARRAY_A
			) ?: null;
			if ( $retur === null ) {
				throw new \RuntimeException( "Dokumen retur ID {$return_id} tidak ditemukan." );
			}
			if ( $retur['status'] !== 'selesai' ) {
				throw new \RuntimeException( "Hanya retur berstatus 'selesai' yang bisa dibatalkan. Status saat ini: {$retur['status']}." );
			}
			// Audit sisa (handler laten): void retur hanya
			// pembuat retur itu sendiri atau Owner/Admin —
			// kasir tidak membatalkan retur orang lain.
			if ( ! $can_void_others && $voided_by > 0
				&& (int) ( $retur['created_by'] ?? 0 ) > 0
				&& (int) $retur['created_by'] !== $voided_by ) {
				throw new \RuntimeException( 'Retur ini dicatat orang lain — hanya pembuatnya atau Ramdan (Owner) yang bisa membatalkannya.' );
			}

			$sale = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->wpdb->prefix}sb_sales WHERE id = %d FOR UPDATE", (int) $retur['sale_id'] ),
				ARRAY_A
			);
			if ( ! $sale ) {
				throw new \RuntimeException( "Dokumen penjualan asal ID {$retur['sale_id']} tidak ditemukan." );
			}

			// T5 (0.17.15): cek status asal di dalam transaksi —
			// penjualan yang sudah batal tidak boleh hidup lagi jadi
			// 'terbit'/'lunas' lewat void retur. Status sah untuk
			// void retur hanya 'terbit', 'lunas', 'diretur'.
			if ( ! in_array( $sale['status'], [ 'terbit', 'lunas', 'diretur' ], true ) ) {
				throw new \RuntimeException(
					"Retur {$retur['doc_number']} tidak bisa dibatalkan — penjualan asal {$sale['doc_number']} berstatus '{$sale['status']}'"
					. ( $sale['status'] === 'batal' ? ' (sudah dibatalkan; penjualan batal tidak bisa dihidupkan lagi lewat void retur).' : '.' )
				);
			}

			// 0.17.61: void retur tukar — stok dibalik dua arah,
			// jurnal HPP dibalik, total penjualan tidak disentuh.
			if ( ( $retur['return_type'] ?? 'refund' ) === 'tukar' ) {
				$return_items_x = $this->getItems( $return_id );
				$replacements_x = (array) json_decode( (string) ( $retur['replacement_json'] ?? '[]' ), true );
				// S6: kunci kanonis retur + pengganti sebelum mutasi.
				$pairs = array_map(
					static fn( $line ) => [ (int) $line['product_id'], (int) $sale['warehouse_id'] ],
					$return_items_x
				);
				foreach ( $replacements_x as $repl ) {
					$pairs[] = [ (int) $repl['product_id'], (int) $sale['warehouse_id'] ];
				}
				$this->stock->lockBalancesCanonical( $pairs );
				foreach ( $return_items_x as $line ) {
					if ( ( $line['condition'] ?? '' ) === 'rusak' ) {
						$this->recordDamagedTrace( $line, $sale, $retur['doc_number'] . '/VOID', $reason, $voided_by, true );
						continue;
					}
					if ( ( $line['condition'] ?? '' ) !== 'baik' ) {
						continue;
					}
					$this->stock->deduct_stock( (int) $line['product_id'], (int) $sale['warehouse_id'], (float) $line['qty'], 'sale_return_void', $retur['doc_number'] . '/VOID', (int) $line['unit_id'], 0, 'Pembatalan retur tukar: ' . $reason, $voided_by );
				}
				foreach ( $replacements_x as $repl ) {
					$this->stock->add_stock( (int) $repl['product_id'], (int) $sale['warehouse_id'], (float) $repl['qty'], 'sale_exchange_void', $retur['doc_number'] . '/VOID', (int) ( $repl['unit_id'] ?? 0 ) ?: null, 0, 'Pembatalan retur tukar: ' . $reason, $voided_by );
				}
				if ( $this->journal !== null ) {
					$reversal_date = substr( SbTime::now(), 0, 10 );
					foreach ( [ 'sale_return_cogs', 'sale_exchange_cogs' ] as $ref ) {
						$j = $this->journal->findByRef( $ref, $return_id );
						if ( $j !== null ) {
							$this->journal->reverse( (int) $j['id'], $reversal_date, 'Pembatalan retur tukar ' . $retur['doc_number'], $voided_by );
						}
					}
				}
				WriteGuard::mustAffect(
					$this->wpdb->update( $this->t_returns, [ 'status' => 'batal', 'void_reason' => $reason ], [ 'id' => $return_id, 'status' => 'selesai' ] ),
					$this->wpdb,
					'Gagal membatalkan retur tukar'
				);
				ChangeLog::note( 'sales', "Retur tukar {$retur['doc_number']} dibatalkan — alasan: {$reason}." );
				DataVersion::bump( 'sales' );
				Transaction::commit( $this->wpdb );
				return;
			}

			// T-13 (0.17.25): kunci saldo item baik urutan kanonis
			// sebelum mutasi pertama.
			$return_items = $this->getItems( $return_id );
			$this->stock->lockBalancesCanonical( array_map(
				static fn( $line ) => [ (int) $line['product_id'], (int) $sale['warehouse_id'] ],
				$return_items
			) );

			// Balik stok: hanya item 'baik' yang dulu kembali ke stok.
			foreach ( $return_items as $line ) {
				if ( ( $line['condition'] ?? '' ) === 'rusak' ) {
					$this->recordDamagedTrace( $line, $sale, $retur['doc_number'] . '/VOID', $reason, $voided_by, true );
					continue;
				}
				if ( ( $line['condition'] ?? '' ) !== 'baik' ) {
					continue;
				}
				$this->stock->deduct_stock(
					(int) $line['product_id'],
					(int) $sale['warehouse_id'],
					(float) $line['qty'],
					'sale_return_void',
					$retur['doc_number'] . '/VOID',
					(int) $line['unit_id'],
					0,
					'Pembatalan retur: ' . $reason,
					$voided_by
				);
			}

			// Balik jurnal retur + jurnal HPP retur.
			if ( $this->journal !== null ) {
				$reversal_date = substr( SbTime::now(), 0, 10 );
				$sale_journal = $this->journal->findByRef( 'sale_return', $return_id );
				if ( $sale_journal !== null ) {
					$this->journal->reverse( (int) $sale_journal['id'], $reversal_date, 'Pembatalan retur ' . $retur['doc_number'], $voided_by );
				}
				$cogs_journal = $this->journal->findByRef( 'sale_return_cogs', $return_id );
				if ( $cogs_journal !== null ) {
					$this->journal->reverse( (int) $cogs_journal['id'], $reversal_date, 'Pembatalan harga pokok retur ' . $retur['doc_number'], $voided_by );
				}
			}

			// Pulihkan penjualan asal: total + refund kembali.
			// Subtotal/diskon header ikut dipulihkan (kebalikan
			// invariant 7 di create): jatah diskon header per baris
			// diturunkan dari discount_amount baris retur dikurangi
			// proporsi diskon baris asal; gross = line_total + jatah.
			// Hanya dilakukan bila invarian grand = subtotal −
			// discount (+ pajak) saat ini berlaku — retur lama
			// (sebelum 0.17.12) tidak pernah mengurangi subtotal/
			// diskon, jadi memulihkannya akan menggelembungkan dokumen;
			// untuk retur lama cukup grand/paid yang dipulihkan.
			$new_grand = (int) $sale['grand_total'] + (int) $retur['total_amount'];
			$new_paid  = (int) $sale['paid_amount'] + (int) $retur['refund_cash_amount'];
			$new_status = $new_paid >= $new_grand ? 'lunas' : 'terbit';
			$sale_update = [
				'grand_total' => $new_grand,
				'paid_amount' => $new_paid,
				'status'      => $new_status,
			];
			$doc_subtotal = (int) $sale['subtotal'];
			$doc_discount = (int) $sale['discount_amount'];
			$doc_tax      = (int) ( $sale['tax_amount'] ?? 0 );
			if ( $doc_subtotal - $doc_discount + $doc_tax === (int) $sale['grand_total'] ) {
				$origin_items = [];
				foreach ( $this->sales->getItems( (int) $retur['sale_id'] ) as $row ) {
					$origin_items[ (int) $row['id'] ] = $row;
				}
				$gross_total = 0;
				$share_total = 0;
				foreach ( $this->getItems( $return_id ) as $line ) {
					$origin = $origin_items[ (int) $line['sale_item_id'] ] ?? null;
					$sold_qty = $origin !== null ? (float) $origin['qty'] : 0.0;
					$line_disc = ( $origin !== null && $sold_qty > 0 )
						? Decimal::divRoundHalfUp( (int) ( $origin['discount_amount'] ?? 0 ) * Decimal::toScaled( $line['qty'] ), Decimal::toScaled( $sold_qty ) )
						: 0;
					$share = max( 0, (int) $line['discount_amount'] - $line_disc );
					$share_total += $share;
					$gross_total += (int) $line['line_total'] + $share;
				}
				$doc_special = (int) ( $sale['special_discount_amount'] ?? 0 );
				// Komponen Mitra dipulihkan proporsional terhadap diskon
				// yang tersisa; pada void retur PENUH diskon tersisa 0
				// sehingga rincian Mitra tidak bisa diturunkan lagi
				// (hanya catatan tampilan di faktur, bukan nilai uang).
				$special_restore = $doc_discount > 0
					? Decimal::divRoundHalfUp( $share_total * $doc_special, $doc_discount )
					: 0;
				$sale_update['subtotal']                = $doc_subtotal + $gross_total;
				$sale_update['discount_amount']         = $doc_discount + $share_total;
				$sale_update['special_discount_amount'] = $doc_special + $special_restore;
			}
			WriteGuard::mustSucceed(
				$this->wpdb->update( $this->wpdb->prefix . 'sb_sales', $sale_update, [ 'id' => (int) $retur['sale_id'] ] ),
				$this->wpdb,
				'Gagal memulihkan penjualan asal sesudah pembatalan retur'
			);

			WriteGuard::mustAffect(
				$this->wpdb->update( $this->t_returns, [
					'status'      => 'batal',
					'void_reason' => $reason,
				], [ 'id' => $return_id, 'status' => 'selesai' ] ),
				$this->wpdb,
				'Gagal membatalkan retur — statusnya tidak berubah'
			);

			ChangeLog::note( 'sales', "Retur {$retur['doc_number']} dibatalkan — alasan: {$reason}. Penjualan asal kembali {$new_status}." );
			DataVersion::bump( 'sales' );
			Transaction::commit( $this->wpdb );

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	// ── Baca ─────────────────────────────────────────────────────────────────

	public function find( int $return_id ): ?array {
		return $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_returns} WHERE id = %d", $return_id ),
			ARRAY_A
		) ?: null;
	}

	/**
	 * Baris retur lengkap dengan nama produk & satuan (pola
	 * SaleService::getItems).
	 */
	public function getItems( int $return_id ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT i.*, p.name AS product_name, p.sku AS product_sku, p.thickness_mm AS product_thickness_mm, u.name AS unit_name
				 FROM {$this->t_return_items} i
				 LEFT JOIN {$this->wpdb->prefix}sb_products p ON p.id = i.product_id
				 LEFT JOIN {$this->wpdb->prefix}sb_units u ON u.id = i.unit_id
				 WHERE i.return_id = %d",
				$return_id
			),
			ARRAY_A
		);
	}

	/** Daftar retur satu penjualan, terbaru dulu. */
	public function listBySale( int $sale_id ): array {
		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_returns} WHERE sale_id = %d ORDER BY id DESC", $sale_id ),
			ARRAY_A
		);
		usort( $rows, fn( $a, $b ) => (int) $b['id'] <=> (int) $a['id'] );
		return $rows;
	}

	/** Daftar semua retur, terbaru dulu (maks. 100). */
	public function listAll( int $limit = 100 ): array {
		$rows = (array) $this->wpdb->get_results(
			"SELECT * FROM {$this->t_returns} ORDER BY id DESC",
			ARRAY_A
		);
		usort( $rows, fn( $a, $b ) => (int) $b['id'] <=> (int) $a['id'] );
		return array_slice( $rows, 0, max( 1, min( 500, $limit ) ) );
	}

	/**
	 * Qty yang sudah diretur per baris penjualan (hanya retur
	 * 'selesai' yang dihitung — retur batal tidak mengurangi sisa).
	 *
	 * @return array<int, float> sale_item_id => qty sudah diretur
	 */
	public function returnedQtyBySaleItem( int $sale_id ): array {
		$out = [];
		foreach ( $this->listBySale( $sale_id ) as $retur ) {
			if ( ( $retur['status'] ?? '' ) !== 'selesai' ) {
				continue;
			}
			foreach ( $this->getItems( (int) $retur['id'] ) as $line ) {
				$key = (int) $line['sale_item_id'];
				$out[ $key ] = round( ( $out[ $key ] ?? 0.0 ) + (float) $line['qty'], 4 );
			}
		}
		return $out;
	}

	/** Sisa qty yang masih bisa diretur per baris penjualan. */
	public function remainingQtyBySaleItem( int $sale_id ): array {
		$returned = $this->returnedQtyBySaleItem( $sale_id );
		$out = [];
		foreach ( $this->sales->getItems( $sale_id ) as $row ) {
			$out[ (int) $row['id'] ] = round( (float) $row['qty'] - ( $returned[ (int) $row['id'] ] ?? 0.0 ), 4 );
		}
		return $out;
	}

	/** Cari retur atas penjualan ini berdasarkan kunci idempotensi. */
	public function findByIdempotencyKey( int $sale_id, string $key ): ?array {
		$key = SaleService::normalizeIdempotencyKey( $key );
		if ( $key === null ) {
			return null;
		}
		foreach ( $this->listBySale( $sale_id ) as $row ) {
			if ( ( $row['idempotency_key'] ?? null ) === $key ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Metode refund yang disarankan dari pembayaran asal (B2):
	 * kantong uang nyata terbesar menang — tunai → Kas, transfer/
	 * QRIS → Bank. Baris kasbon (janji bayar) tidak dihitung.
	 * Seri / belum ada pembayaran nyata → tunai.
	 *
	 * @param array<int,array<string,mixed>> $payments Baris sb_sale_payments.
	 */
	public static function suggestedRefundMethod( array $payments ): string {
		$cash = 0;
		$bank = 0;
		foreach ( $payments as $p ) {
			$amount = (int) ( $p['amount'] ?? 0 );
			if ( ( $p['method'] ?? '' ) === 'tunai' ) {
				$cash += $amount;
			} elseif ( in_array( $p['method'] ?? '', [ 'transfer', 'qris' ], true ) ) {
				$bank += $amount;
			}
		}
		return $bank > $cash ? 'transfer' : 'tunai';
	}

	// ── Helper Privat ─────────────────────────────────────────────────────────

	/** True bila create/createExchange terakhir adalah replay persis. */
	public function wasLastCreateReplay(): bool {
		return $this->last_create_was_replay;
	}

	private static function todayJakarta(): string {
		return ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )->format( 'Y-m-d' );
	}

	/** S3: retur baru hanya tanggal hari ini Asia/Jakarta. */
	private function assertReturnDateToday( string $supplied ): string {
		$today = self::todayJakarta();
		if ( $supplied !== '' && $supplied !== $today ) {
			throw new \InvalidArgumentException( "Tanggal retur dikunci hari ini ({$today} Asia/Jakarta) — tanggal {$supplied} tidak bisa dipakai untuk retur baru." );
		}
		return $today;
	}

	private function hasDamaged( array $items ): bool {
		foreach ( $items as $item ) {
			if ( ( $item['condition'] ?? '' ) === 'rusak' ) {
				return true;
			}
		}
		return false;
	}

	/** S7: barang rusak wajib alasan eksplisit. */
	private function assertDamagedReason( array $items, string $reason ): void {
		if ( $this->hasDamaged( $items ) && trim( $reason ) === '' ) {
			throw new \InvalidArgumentException( 'Alasan retur wajib diisi bila ada barang kondisi rusak — alasan itu menjadi jejak tinjauan Ramdan.' );
		}
	}

	private function notesWithDamagedMarker( array $data, array $items ): ?string {
		$notes = isset( $data['notes'] ) ? trim( (string) $data['notes'] ) : '';
		if ( $this->hasDamaged( $items ) && ! SaleService::isOwnerActor() ) {
			$notes = trim( $notes . ' [Rusak: menunggu tinjauan Ramdan]' );
		}
		return $notes !== '' ? $notes : null;
	}

	/**
	 * S7 jejak rusak: kartu stok qty_change=0 + audit khusus.
	 * Non-Owner ditandai menunggu tinjauan Ramdan; Owner yang
	 * memproses sendiri tercatat sebagai peninjau. Ini bukan
	 * workflow approval terpisah (tidak ada status approval di
	 * skema) — jejaknya yang dibuat tidak bisa hilang senyap.
	 */
	private function recordDamagedTrace( array $line, array $sale, string $doc_no, string $reason, int $actor, bool $void = false ): void {
		$owner = SaleService::isOwnerActor();
		$review = $void
			? 'Jejak rusak dibatalkan lewat void retur.'
			: ( $owner ? 'Ditinjau/diproses Ramdan (Owner).' : 'Menunggu tinjauan Ramdan (Owner).' );
		$this->stock->record_damaged_trace(
			(int) $line['product_id'],
			(int) $sale['warehouse_id'],
			(float) $line['qty'],
			$doc_no,
			(int) $line['unit_id'],
			'Alasan: ' . trim( $reason ) . ' ' . $review,
			$actor,
			$void
		);
		( new AuditLogger( $this->wpdb ) )->record(
			$void ? 'sale_return_damaged_void' : ( $owner ? 'sale_return_damaged_owner' : 'sale_return_damaged_pending_ramdan' ),
			'sb_sale_returns',
			$doc_no,
			null,
			[
				'sale_id' => (int) $sale['id'],
				'product_id' => (int) $line['product_id'],
				'qty' => (float) $line['qty'],
				'unit_id' => (int) $line['unit_id'],
				'reason' => trim( $reason ),
				'actor' => $actor,
				'pending_ramdan_review' => ! $void && ! $owner,
			]
		);
	}

	/** Gabung pengganti produk+satuan sebelum pembulatan (T3). */
	private function normalizeReplacements( array $raw ): array {
		$merged = [];
		foreach ( $raw as $row ) {
			$qty = (float) ( $row['qty'] ?? 0 );
			$product_id = (int) ( $row['product_id'] ?? 0 );
			$unit_id = (int) ( $row['unit_id'] ?? 0 );
			if ( $product_id <= 0 || $qty <= 0 ) {
				throw new \InvalidArgumentException( 'Barang pengganti wajib dipilih dengan qty lebih dari nol.' );
			}
			$key = $product_id . '|' . $unit_id;
			if ( isset( $merged[ $key ] ) ) {
				$merged[ $key ]['qty'] = round( $merged[ $key ]['qty'] + $qty, 4 );
			} else {
				$merged[ $key ] = [ 'product_id' => $product_id, 'qty' => $qty, 'unit_id' => $unit_id ];
			}
		}
		if ( ! $merged ) {
			throw new \InvalidArgumentException( 'Retur tukar barang wajib ada barang penggantinya.' );
		}
		return array_values( $merged );
	}

	private function canonicalItems( array $items ): array {
		$out = [];
		foreach ( $items as $item ) {
			$out[] = [
				'sale_item_id' => (int) $item['sale_item_id'],
				'qty_scaled' => Decimal::toScaled( $item['qty'] ),
				'condition' => (string) $item['condition'],
			];
		}
		usort( $out, static fn( $a, $b ) => [ $a['sale_item_id'], $a['condition'] ] <=> [ $b['sale_item_id'], $b['condition'] ] );
		return $out;
	}

	private function canonicalReplacements( array $replacements, array $stored = [] ): array {
		$stored_unit = [];
		foreach ( $stored as $row ) {
			$stored_unit[ (int) ( $row['product_id'] ?? 0 ) ] ??= (int) ( $row['unit_id'] ?? 0 );
		}
		$merged = [];
		foreach ( $replacements as $row ) {
			$product_id = (int) ( $row['product_id'] ?? 0 );
			$unit_id = (int) ( $row['unit_id'] ?? 0 );
			if ( $unit_id <= 0 && isset( $stored_unit[ $product_id ] ) ) {
				$unit_id = $stored_unit[ $product_id ];
			}
			$key = $product_id . '|' . $unit_id;
			$merged[ $key ] = [
				'product_id' => $product_id,
				'unit_id' => $unit_id,
				'qty_scaled' => ( $merged[ $key ]['qty_scaled'] ?? 0 ) + Decimal::toScaled( $row['qty'] ?? 0 ),
			];
		}
		$out = array_values( $merged );
		usort( $out, static fn( $a, $b ) => [ $a['product_id'], $a['unit_id'] ] <=> [ $b['product_id'], $b['unit_id'] ] );
		return $out;
	}

	private function normalizedStoredNotes( array $existing, string $type ): string {
		$notes = trim( (string) ( $existing['notes'] ?? '' ) );
		if ( $type === 'tukar' ) {
			$notes = preg_replace( '/^Tukar barang \(uang tidak kembali\)\.\s*/', '', $notes ) ?? $notes;
		}
		$notes = str_replace( '[Rusak: menunggu tinjauan Ramdan]', '', $notes );
		return trim( preg_replace( '/\s+/', ' ', $notes ) ?? $notes );
	}

	/**
	 * S2: replay hanya sah bila tipe, aktor, tanggal eksplisit,
	 * alasan/catatan, baris, dan pengganti sama persis. Kunci
	 * yang sama dengan payload lain/retur batal = error, bukan
	 * sukses palsu. Mengembalikan null bila belum ada retur.
	 */
	private function replayExisting( int $sale_id, string $key, string $type, array $data, array $items, array $replacements ): ?array {
		$existing = $this->findByIdempotencyKey( $sale_id, $key );
		if ( $existing === null ) {
			$ids = (array) $this->wpdb->get_col(
				$this->wpdb->prepare( "SELECT id FROM {$this->t_returns} WHERE idempotency_key = %s", $key )
			);
			if ( $ids ) {
				throw new \RuntimeException( 'Kunci idempotensi retur sudah dipakai dokumen lain — kirim ulang dengan kunci baru bila ini retur berbeda.' );
			}
			return null;
		}
		$mismatch = static function (): void {
			throw new \RuntimeException( 'Kunci idempotensi retur sudah tercatat dengan payload/aktor/tipe berbeda — pengiriman ulang ditolak agar tidak tampil sukses palsu. Periksa retur lama atau pakai kunci baru untuk retur berbeda.' );
		};
		if ( ( $existing['status'] ?? '' ) !== 'selesai' ) {
			throw new \RuntimeException( 'Retur dengan kunci idempotensi ini sudah dibatalkan — replay tidak bisa tampil sukses. Pakai kunci baru bila retur memang dibuat ulang.' );
		}
		if ( ( ( $existing['return_type'] ?? 'refund' ) ?: 'refund' ) !== $type ) {
			$mismatch();
		}
		if ( (int) ( $existing['created_by'] ?? 0 ) !== (int) ( $data['created_by'] ?? 0 ) ) {
			$mismatch();
		}
		$supplied_date = substr( trim( (string) ( $data['return_date'] ?? '' ) ), 0, 10 );
		if ( $supplied_date !== '' && $supplied_date !== substr( (string) $existing['return_date'], 0, 10 ) ) {
			$mismatch();
		}
		if ( trim( (string) ( $existing['reason'] ?? '' ) ) !== trim( (string) ( $data['reason'] ?? '' ) ) ) {
			$mismatch();
		}
		$incoming_notes = trim( preg_replace( '/\s+/', ' ', (string) ( $data['notes'] ?? '' ) ) ?? '' );
		if ( $this->normalizedStoredNotes( $existing, $type ) !== $incoming_notes ) {
			$mismatch();
		}
		if ( $type === 'refund' && isset( $data['refund_method'] )
			&& (string) $data['refund_method'] !== (string) ( $existing['refund_method'] ?? '' ) ) {
			$mismatch();
		}
		$stored_items = [];
		foreach ( $this->getItems( (int) $existing['id'] ) as $line ) {
			$stored_items[] = [
				'sale_item_id' => (int) $line['sale_item_id'],
				'qty' => (float) $line['qty'],
				'condition' => (string) $line['condition'],
			];
		}
		// Baris tersimpan bisa terpisah baik/rusak; gabung ulang
		// per sale_item+kondisi sebelum dibandingkan.
		$stored_items = $this->validateItems( $stored_items );
		if ( $this->canonicalItems( $stored_items ) !== $this->canonicalItems( $items ) ) {
			$mismatch();
		}
		$stored_replacements = (array) json_decode( (string) ( $existing['replacement_json'] ?? '[]' ), true );
		if ( $this->canonicalReplacements( $stored_replacements ) !== $this->canonicalReplacements( $replacements, $stored_replacements ) ) {
			$mismatch();
		}
		return $existing;
	}

	/** Alokasi eksak largest-remainder dengan cap per baris. */
	private static function allocateLargestRemainder( int $total, array $weights, array $caps ): array {
		$shares = array_fill( 0, count( $weights ), 0 );
		$weight_sum = array_sum( array_map( static fn( $w ) => max( 0, (int) $w ), $weights ) );
		$total = max( 0, min( $total, array_sum( array_map( static fn( $c ) => max( 0, (int) $c ), $caps ) ) ) );
		if ( $total <= 0 || $weight_sum <= 0 ) {
			return $shares;
		}
		$remainders = [];
		$allocated = 0;
		foreach ( $weights as $i => $weight ) {
			$exact = $total * max( 0, (int) $weight );
			$shares[ $i ] = min( max( 0, (int) ( $caps[ $i ] ?? 0 ) ), intdiv( $exact, $weight_sum ) );
			$remainders[ $i ] = $exact % $weight_sum;
			$allocated += $shares[ $i ];
		}
		$order = array_keys( $remainders );
		usort( $order, static fn( $a, $b ) => [ $remainders[ $b ], $weights[ $b ], -$b ] <=> [ $remainders[ $a ], $weights[ $a ], -$a ] );
		while ( $allocated < $total ) {
			$progress = false;
			foreach ( $order as $i ) {
				if ( $allocated >= $total ) {
					break;
				}
				if ( $shares[ $i ] < max( 0, (int) ( $caps[ $i ] ?? 0 ) ) ) {
					$shares[ $i ]++;
					$allocated++;
					$progress = true;
				}
			}
			if ( ! $progress ) {
				break;
			}
		}
		return $shares;
	}

	private static function proportionalTarget( int $amount, float $cum_qty, float $sold_qty ): int {
		if ( $amount <= 0 || $sold_qty <= 0 || $cum_qty <= 0 ) {
			return 0;
		}
		if ( Decimal::toScaled( $cum_qty ) >= Decimal::toScaled( $sold_qty ) ) {
			return $amount;
		}
		return Decimal::divRoundHalfUp( $amount * Decimal::toScaled( $cum_qty ), Decimal::toScaled( $sold_qty ) );
	}

	/**
	 * T2: nilai baris retur dari target KUMULATIF per baris
	 * penjualan. Diskon header dokumen asal dialokasikan ke
	 * semua baris penjualan dengan largest-remainder; retur
	 * berikutnya mengambil selisih target kumulatif dikurangi
	 * yang sudah tercatat, jadi pembulatan tidak menumpuk.
	 *
	 * @return array{0:array,1:int,2:int,3:int,4:array}
	 */
	private function calculateReturnLines( array $sale, array $items ): array {
		$sale_id = (int) $sale['id'];
		$sale_items = [];
		foreach ( $this->sales->getItems( $sale_id ) as $row ) {
			$sale_items[ (int) $row['id'] ] = $row;
		}
		$prior_by_item = [];
		$prior = [
			'total_value' => 0,
			'refund_gross' => 0,
			'refund_share' => 0,
			'refund_net' => 0,
			'refund_cash' => 0,
		];
		foreach ( $this->listBySale( $sale_id ) as $retur ) {
			if ( ( $retur['status'] ?? '' ) !== 'selesai' ) {
				continue;
			}
			$type = ( $retur['return_type'] ?? 'refund' ) ?: 'refund';
			$prior['total_value'] += (int) $retur['total_amount'];
			if ( $type === 'refund' ) {
				$prior['refund_net'] += (int) $retur['total_amount'];
				$prior['refund_cash'] += (int) ( $retur['refund_cash_amount'] ?? 0 );
			}
			foreach ( $this->getItems( (int) $retur['id'] ) as $line ) {
				$item_id = (int) $line['sale_item_id'];
				$prior_by_item[ $item_id ] ??= [
					'qty' => 0.0, 'net' => 0, 'discount' => 0,
					'refund_qty' => 0.0, 'refund_net' => 0, 'refund_discount' => 0,
				];
				$prior_by_item[ $item_id ]['qty'] = round( $prior_by_item[ $item_id ]['qty'] + (float) $line['qty'], 4 );
				$prior_by_item[ $item_id ]['net'] += (int) $line['line_total'];
				$prior_by_item[ $item_id ]['discount'] += (int) $line['discount_amount'];
				if ( $type === 'refund' ) {
					$prior_by_item[ $item_id ]['refund_qty'] = round( $prior_by_item[ $item_id ]['refund_qty'] + (float) $line['qty'], 4 );
					$prior_by_item[ $item_id ]['refund_net'] += (int) $line['line_total'];
					$prior_by_item[ $item_id ]['refund_discount'] += (int) $line['discount_amount'];
				}
			}
		}
		foreach ( $prior_by_item as $item_id => &$row ) {
			$origin = $sale_items[ $item_id ] ?? null;
			// discount_amount baris retur = proporsi diskon baris
			// + jatah diskon header; pisahkan untuk target kumulatif
			// dan rekonstruksi dokumen asal (refund saja yang
			// mengubah total penjualan; tukar tidak).
			$row['line_disc'] = $origin !== null
				? self::proportionalTarget( (int) ( $origin['discount_amount'] ?? 0 ), $row['qty'], (float) $origin['qty'] )
				: 0;
			$row['share'] = max( 0, $row['discount'] - $row['line_disc'] );
			$row['gross'] = $row['net'] + $row['share'];
			$refund_line_disc = $origin !== null
				? self::proportionalTarget( (int) ( $origin['discount_amount'] ?? 0 ), $row['refund_qty'], (float) $origin['qty'] )
				: 0;
			$refund_share = max( 0, $row['refund_discount'] - $refund_line_disc );
			$prior['refund_share'] += $refund_share;
			$prior['refund_gross'] += $row['refund_net'] + $refund_share;
		}
		unset( $row );
		$prior['original_subtotal'] = (int) $sale['subtotal'] + $prior['refund_gross'];
		$prior['original_discount'] = (int) $sale['discount_amount'] + $prior['refund_share'];
		$prior['original_grand'] = (int) $sale['grand_total'] + $prior['refund_net'];
		$prior['original_paid'] = (int) $sale['paid_amount'] + $prior['refund_cash'];

		$item_ids = array_keys( $sale_items );
		$weights = [];
		foreach ( $item_ids as $item_id ) {
			$weights[] = max( 0, (int) $sale_items[ $item_id ]['line_total'] );
		}
		$alloc = self::allocateLargestRemainder( $prior['original_discount'], $weights, $weights );
		$discount_alloc = [];
		foreach ( $item_ids as $idx => $item_id ) {
			$discount_alloc[ $item_id ] = $alloc[ $idx ] ?? 0;
		}

		$groups = [];
		foreach ( $items as $item ) {
			$groups[ $item['sale_item_id'] ][] = $item;
		}
		$lines = [];
		$total = 0;
		$gross_total = 0;
		$share_total = 0;
		foreach ( $groups as $sale_item_id => $group ) {
			$origin = $sale_items[ $sale_item_id ] ?? null;
			if ( $origin === null ) {
				throw new \InvalidArgumentException( "Baris penjualan ID {$sale_item_id} bukan bagian dari penjualan {$sale['doc_number']}." );
			}
			$sold_qty = (float) $origin['qty'];
			$prior_qty = $prior_by_item[ $sale_item_id ]['qty'] ?? 0.0;
			$current_qty = round( array_sum( array_column( $group, 'qty' ) ), 4 );
			$remaining = round( $sold_qty - $prior_qty, 4 );
			if ( $current_qty > $remaining ) {
				throw new \InvalidArgumentException(
					"Qty retur melebihi sisa yang bisa diretur untuk '{$origin['product_name']}' — terjual " . MoneyFormat::qty( $sold_qty )
					. ', sudah diretur ' . MoneyFormat::qty( $prior_qty )
					. ', sisa ' . MoneyFormat::qty( $remaining ) . '.'
				);
			}
			$cum_qty = round( $prior_qty + $current_qty, 4 );
			$gross = max( 0, self::proportionalTarget( (int) $origin['line_total'], $cum_qty, $sold_qty )
				- ( $prior_by_item[ $sale_item_id ]['gross'] ?? 0 ) );
			$share = max( 0, self::proportionalTarget( $discount_alloc[ $sale_item_id ] ?? 0, $cum_qty, $sold_qty )
				- ( $prior_by_item[ $sale_item_id ]['share'] ?? 0 ) );
			$share = min( $share, $gross );
			$line_disc = max( 0, self::proportionalTarget( (int) ( $origin['discount_amount'] ?? 0 ), $cum_qty, $sold_qty )
				- ( $prior_by_item[ $sale_item_id ]['line_disc'] ?? 0 ) );
			$qty_weights = array_map( static fn( $row ) => Decimal::toScaled( $row['qty'] ), $group );
			$gross_parts = self::allocateLargestRemainder( $gross, $qty_weights, array_fill( 0, count( $group ), $gross ) );
			$share_parts = self::allocateLargestRemainder( $share, $qty_weights, $gross_parts );
			$disc_parts = self::allocateLargestRemainder( $line_disc, $qty_weights, array_fill( 0, count( $group ), $line_disc ) );
			foreach ( $group as $idx => $item ) {
				$net = $gross_parts[ $idx ] - $share_parts[ $idx ];
				$lines[] = [
					'sale_item_id' => $sale_item_id,
					'product_id' => (int) $origin['product_id'],
					'unit_id' => (int) $origin['unit_id'],
					'qty' => $item['qty'],
					'condition' => $item['condition'],
					'unit_price' => (int) $origin['unit_price'],
					'discount_amount' => $disc_parts[ $idx ] + $share_parts[ $idx ],
					'line_total' => $net,
					'_gross' => $gross_parts[ $idx ],
					'_share' => $share_parts[ $idx ],
				];
				$total += $net;
				$gross_total += $gross_parts[ $idx ];
				$share_total += $share_parts[ $idx ];
			}
		}
		return [ $lines, $total, $gross_total, $share_total, $prior ];
	}

	private function unitSnapshot( int $unit_id, array $product ): array {
		if ( $unit_id === (int) ( $product['base_unit_id'] ?? 0 )
			&& ( isset( $product['unit_name'] ) || isset( $product['unit_code'] ) ) ) {
			return [
				'name' => (string) ( $product['unit_name'] ?? '' ),
				'code' => (string) ( $product['unit_code'] ?? '' ),
			];
		}
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT id, code, name FROM {$this->wpdb->prefix}sb_units WHERE id = %d", $unit_id ),
			ARRAY_A
		);
		return [
			'name' => (string) ( $row['name'] ?? '' ),
			'code' => (string) ( $row['code'] ?? '' ),
		];
	}

	private function validateItems( array $raw ): array {
		if ( count( $raw ) === 0 ) {
			throw new \InvalidArgumentException( 'Retur harus memiliki minimal 1 baris barang.' );
		}
		$clean = [];
		foreach ( $raw as $i => $row ) {
			$line = $i + 1;
			if ( empty( $row['sale_item_id'] ) ) {
				throw new \InvalidArgumentException( "Baris {$line}: baris penjualan asal wajib dipilih." );
			}
			$qty = (float) ( $row['qty'] ?? 0 );
			if ( $qty <= 0 ) {
				throw new \InvalidArgumentException( "Baris {$line}: kuantitas retur harus lebih dari nol." );
			}
			$condition = $row['condition'] ?? 'baik';
			if ( ! in_array( $condition, [ 'baik', 'rusak' ], true ) ) {
				throw new \InvalidArgumentException( "Baris {$line}: kondisi harus 'baik' atau 'rusak'." );
			}
			$clean[] = [
				'sale_item_id' => (int) $row['sale_item_id'],
				'qty'          => $qty,
				'condition'    => $condition,
			];
		}

		// K3 (0.17.15): gabung duplikat sale_item_id + kondisi yang
		// sama (qty dijumlah) sebelum validasi sisa — pola yang sama
		// dengan DeliveryNoteService::resolveLines. Tanpa ini dua
		// baris qty penuh atas baris penjualan yang sama sama-sama
		// lolos cek sisa dan stok kembali berlipat. Kondisi berbeda
		// tetap baris terpisah (baik kembali ke stok, rusak tidak),
		// dan cek kumulatif di create() menjaga jumlah keduanya.
		$merged = [];
		foreach ( $clean as $row ) {
			$key = $row['sale_item_id'] . '|' . $row['condition'];
			if ( isset( $merged[ $key ] ) ) {
				$merged[ $key ]['qty'] = round( $merged[ $key ]['qty'] + $row['qty'], 4 );
			} else {
				$merged[ $key ] = $row;
			}
		}
		return array_values( $merged );
	}
}
