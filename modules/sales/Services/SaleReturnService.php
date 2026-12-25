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
		$sale_id = (int) ( $data['sale_id'] ?? 0 );
		if ( $sale_id <= 0 ) {
			throw new \InvalidArgumentException( 'Penjualan asal wajib dipilih.' );
		}
		$return_date = substr( (string) ( $data['return_date'] ?? '' ), 0, 10 );
		if ( $return_date === '' ) {
			throw new \InvalidArgumentException( 'Tanggal retur wajib diisi.' );
		}
		// B2 (uji staging 18 Des 2026): refund_method tidak diisi =
		// ikuti kantong pembayaran asal (ditentukan sesudah penjualan
		// dimuat di bawah). Dulu bawaannya selalu 'tunai', jadi retur
		// penjualan transfer mengembalikan uang dari Kas padahal
		// uangnya masuk Bank.
		$refund_method = $data['refund_method'] ?? null;
		if ( $refund_method !== null && ! in_array( $refund_method, [ 'tunai', 'transfer' ], true ) ) {
			throw new \InvalidArgumentException( "Metode refund '{$refund_method}' tidak dikenali — pilih 'tunai' atau 'transfer'." );
		}
		$idem_key = SaleService::normalizeIdempotencyKey( $data['idempotency_key'] ?? null );
		$items = $this->validateItems( $data['items'] ?? [] );

		Transaction::begin( $this->wpdb );
		try {
			$sale = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->wpdb->prefix}sb_sales WHERE id = %d FOR UPDATE", $sale_id ),
				ARRAY_A
			);
			if ( ! $sale ) {
				throw new \RuntimeException( "Dokumen penjualan ID {$sale_id} tidak ditemukan." );
			}
			if ( $refund_method === null ) {
				$refund_method = self::suggestedRefundMethod( $this->sales->getPayments( $sale_id ) );
			}

			// C-13: replay dicek sebelum cek status — retur pertama bisa
			// saja sudah membuat penjualan 'diretur', dan pengiriman ulang
			// dengan kunci yang sama tetap harus mengembalikan retur lama.
			if ( $idem_key !== null ) {
				$existing = $this->findByIdempotencyKey( $sale_id, $idem_key );
				if ( $existing !== null ) {
					// Replay: tidak ada tulisan baru, tidak ada bump.
					Transaction::commit( $this->wpdb );
					return (int) $existing['id'];
				}
			}

			// Retur Rp0/HPP 0 tidak berjurnal — kunci periode tetap
			// berlaku untuk tanggal retur (0.17.18).
			if ( $this->journal !== null ) {
				$this->journal->assertPeriodOpen( $return_date );
			}
			// 0.17.89: barang antrean kasir belum keluar stok —
			// belum ada yang bisa diretur. Batalkan (void) nota/
			// invoice-nya, atau tunggu kasir menerima lunas.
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

			$sale_items = [];
			foreach ( $this->sales->getItems( $sale_id ) as $row ) {
				$sale_items[ (int) $row['id'] ] = $row;
			}
			$returned_qty = $this->returnedQtyBySaleItem( $sale_id );

			// Nilai retur proporsional per baris + penjaga kumulatif.
			// K1 (audit 8 Des 2026): nilai baris harus bersih dari jatah
			// diskon header (kasir + Mitra), dialokasikan proporsional
			// terhadap subtotal dokumen saat ini — subtotal/discount
			// ikut dikurangi setiap retur (invariant 7) sehingga rasio
			// diskon tetap sama pada retur berikutnya.
			$doc_subtotal = (int) $sale['subtotal'];
			$doc_discount = (int) $sale['discount_amount'];
			$lines = [];
			$total = 0;
			$gross_total = 0;
			$share_total = 0;
			// K3 (0.17.15): qty yang sudah diminta baris lain dalam
			// payload yang sama ikut mengurangi sisa — baris
			// sale_item_id yang sama dengan kondisi berbeda (baik +
			// rusak) tidak bisa masing-masing mengambil qty penuh.
			$requested_qty = [];
			foreach ( $items as $item ) {
				$sale_item_id = $item['sale_item_id'];
				$origin = $sale_items[ $sale_item_id ] ?? null;
				if ( $origin === null ) {
					throw new \InvalidArgumentException( "Baris penjualan ID {$sale_item_id} bukan bagian dari penjualan {$sale['doc_number']}." );
				}
				$sold_qty = (float) $origin['qty'];
				$already  = round( ( $returned_qty[ $sale_item_id ] ?? 0.0 ) + ( $requested_qty[ $sale_item_id ] ?? 0.0 ), 4 );
				$remaining = round( $sold_qty - $already, 4 );
				if ( $item['qty'] > $remaining ) {
					throw new \InvalidArgumentException(
						"Qty retur melebihi sisa yang bisa diretur untuk '{$origin['product_name']}' — terjual " . MoneyFormat::qty( $sold_qty )
						. ', sudah diretur ' . MoneyFormat::qty( $already )
						. ', sisa ' . MoneyFormat::qty( $remaining ) . '.'
					);
				}
				$requested_qty[ $sale_item_id ] = round( ( $requested_qty[ $sale_item_id ] ?? 0.0 ) + $item['qty'], 4 );
				// Nilai baris sebelum diskon header: line_total × qty
				// retur / qty terjual (line_total sudah bersih diskon baris).
				$gross = $sold_qty > 0
					? Decimal::divRoundHalfUp( (int) $origin['line_total'] * Decimal::toScaled( $item['qty'] ), Decimal::toScaled( $sold_qty ) )
					: 0;
				// Diskon baris ikut proporsional supaya line_total retur
				// konsisten dengan nilai yang dikembalikan.
				$line_disc = $sold_qty > 0
					? Decimal::divRoundHalfUp( (int) ( $origin['discount_amount'] ?? 0 ) * Decimal::toScaled( $item['qty'] ), Decimal::toScaled( $sold_qty ) )
					: 0;
				// Jatah diskon header baris ini — bagian diskon kasir/Mitra
				// yang dulu membuat pelanggan membayar lebih murah untuk
				// baris ini, jadi tidak boleh ikut ter-refund.
				$share = $doc_subtotal > 0
					? Decimal::divRoundHalfUp( $gross * $doc_discount, $doc_subtotal )
					: 0;
				$share = max( 0, min( $share, $gross ) );
				$net = $gross - $share;
				$lines[] = [
					'sale_item_id'    => $sale_item_id,
					'product_id'      => (int) $origin['product_id'],
					'unit_id'         => (int) $origin['unit_id'],
					'qty'             => $item['qty'],
					'condition'       => $item['condition'],
					'unit_price'      => (int) $origin['unit_price'],
					'discount_amount' => $line_disc + $share,
					'line_total'      => $net,
					'_gross'          => $gross,
					'_share'          => $share,
				];
				$total       += $net;
				$gross_total += $gross;
				$share_total += $share;
			}

			// Pembulatan proporsional bisa membuat total retur melebihi
			// sisa grand_total sebesar Rp1–2 — potong kelebihan dari
			// baris terbesar supaya total tidak pernah melebihi sisa.
			// Gross baris yang sama ikut dipotong agar pengurangan
			// subtotal tetap konsisten (invariant 7).
			$grand_total = (int) $sale['grand_total'];
			if ( $total > $grand_total ) {
				$excess = $total - $grand_total;
				$largest = 0;
				foreach ( $lines as $i => $line ) {
					if ( $line['line_total'] > $lines[ $largest ]['line_total'] ) {
						$largest = $i;
					}
				}
				if ( $lines[ $largest ]['line_total'] < $excess ) {
					throw new \RuntimeException( 'Nilai retur melebihi sisa total penjualan — tidak bisa dihitung.' );
				}
				$lines[ $largest ]['line_total'] -= $excess;
				$lines[ $largest ]['_gross']     -= $excess;
				$gross_total -= $excess;
				$total = $grand_total;
			}

			// Pembagian refund: piutang dulu sampai habis, sisanya uang keluar.
			$outstanding      = $grand_total - (int) $sale['paid_amount'];
			$refund_receivable = min( $total, max( 0, $outstanding ) );
			$refund_cash       = $total - $refund_receivable;

			$doc_no = $this->numbering->generate( 'sale_return' );

			$ok = $this->wpdb->insert( $this->t_returns, [
				'doc_number'               => $doc_no,
				'sale_id'                  => $sale_id,
				'return_date'              => $return_date,
				'status'                   => 'selesai',
				'refund_method'            => $refund_method,
				'total_amount'             => $total,
				'refund_receivable_amount' => $refund_receivable,
				'refund_cash_amount'       => $refund_cash,
				'cogs_amount'              => 0,
				'reason'                   => $data['reason'] ?? null,
				'notes'                    => $data['notes'] ?? null,
				'idempotency_key'          => $idem_key,
				'created_by'               => (int) $data['created_by'],
			] );
			if ( $ok === false ) {
				if ( $idem_key !== null && stripos( (string) $this->wpdb->last_error, 'Duplicate' ) !== false ) {
					$existing = $this->findByIdempotencyKey( $sale_id, $idem_key );
					if ( $existing !== null ) {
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

			// T-13 (0.17.25): kunci saldo item baik urutan kanonis
			// sebelum mutasi pertama.
			$this->stock->lockBalancesCanonical( array_map(
				static fn( $line ) => [ (int) $line['product_id'], (int) $sale['warehouse_id'] ],
				array_filter( $lines, static fn( $line ) => $line['condition'] === 'baik' )
			) );

			// Stok kembali hanya untuk kondisi BAIK; HPP dibalik untuk
			// item baik yang sama (qty satuan dasar dari add_stock).
			$cogs_total = 0;
			foreach ( $lines as $line ) {
				if ( $line['condition'] !== 'baik' ) {
					continue;
				}
				$added = $this->stock->add_stock(
					$line['product_id'],
					(int) $sale['warehouse_id'],
					(float) $line['qty'],
					'sale_return',
					$doc_no,
					$line['unit_id'],
					0,
					'Retur penjualan ' . $sale['doc_number'],
					(int) $data['created_by']
				);
				$base_qty = (float) ( $added['qty_added'] ?? $line['qty'] );
				if ( $base_qty > 0 ) {
					// Keputusan terdokumentasi tetap: HPP retur = harga
					// pokok rata-rata SAAT RETUR. Yang berubah hanya
					// cara bacanya — FOR UPDATE di dalam transaksi
					// retur (sesudah kunci saldo dari add_stock) agar
					// avg_cost tidak berubah di tengah retur oleh GR
					// bersamaan.
					$cogs_total += (int) round( $base_qty * $this->products->unitCostForCogs( $line['product_id'], true ) );
				}
			}
			if ( $cogs_total > 0 ) {
				WriteGuard::mustAffect(
					$this->wpdb->update( $this->t_returns, [ 'cogs_amount' => $cogs_total ], [ 'id' => $return_id ] ),
					$this->wpdb,
					'Gagal mencatat nilai HPP retur'
				);
			}

			// Jurnal balik penjualan (bila ada nilai) + balik HPP.
			if ( $this->journal !== null && $total > 0 ) {
				$journal_lines = [
					[ 'account_code' => '4101', 'debit' => $total, 'credit' => 0 ],
				];
				if ( $refund_receivable > 0 ) {
					$journal_lines[] = [ 'account_code' => '1103', 'debit' => 0, 'credit' => $refund_receivable ];
				}
				if ( $refund_cash > 0 ) {
					$journal_lines[] = [ 'account_code' => $refund_method === 'tunai' ? '1101' : '1102', 'debit' => 0, 'credit' => $refund_cash ];
				}
				$this->journal->post(
					'sale_return',
					$return_id,
					$return_date,
					$journal_lines,
					'Retur penjualan ' . $sale['doc_number'] . ' (' . $doc_no . ')',
					(int) $data['created_by']
				);
			}
			if ( $this->journal !== null && $cogs_total > 0 ) {
				$this->journal->post(
					'sale_return_cogs',
					$return_id,
					$return_date,
					[
						[ 'account_code' => '1104', 'debit' => $cogs_total, 'credit' => 0 ],
						[ 'account_code' => '5101', 'debit' => 0, 'credit' => $cogs_total ],
					],
					'Harga pokok retur penjualan ' . $sale['doc_number'] . ' (' . $doc_no . ')',
					(int) $data['created_by']
				);
			}

			// Sesuaikan penjualan asal (invariant 7): subtotal dan
			// diskon header ikut berkurang proporsional supaya
			// grand = subtotal − discount_amount tetap berlaku dan
			// rasio diskon tidak berubah untuk retur berikutnya.
			$doc_special   = (int) ( $sale['special_discount_amount'] ?? 0 );
			$special_share = $doc_discount > 0
				? Decimal::divRoundHalfUp( $share_total * $doc_special, $doc_discount )
				: 0;
			$special_share = max( 0, min( $special_share, $doc_special ) );
			$new_grand = $grand_total - $total;
			$new_paid  = (int) $sale['paid_amount'] - $refund_cash;
			$new_status = $new_grand === 0
				? 'diretur'
				: ( $new_paid >= $new_grand ? 'lunas' : 'terbit' );
			WriteGuard::mustSucceed( $this->wpdb->update( $this->wpdb->prefix . 'sb_sales', [
				'subtotal'                => max( 0, $doc_subtotal - $gross_total ),
				'discount_amount'         => max( 0, $doc_discount - $share_total ),
				'special_discount_amount' => $doc_special - $special_share,
				'grand_total'             => $new_grand,
				'paid_amount'             => $new_paid,
				'status'                  => $new_status,
			], [ 'id' => $sale_id ] ), $this->wpdb, 'Gagal menyesuaikan penjualan asal sesudah retur' );

			ChangeLog::note( 'sales', "Retur {$doc_no} atas penjualan {$sale['doc_number']} — nilai " . MoneyFormat::rupiah( $total ) . ( $refund_cash > 0 ? ' (refund ' . ( $refund_method === 'tunai' ? 'tunai' : 'transfer' ) . ' ' . MoneyFormat::rupiah( $refund_cash ) . ')' : ' (mengurangi piutang)' ) . ( $new_status === 'diretur' ? ' — penjualan DIREtur penuh.' : '.' ) );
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
		$sale_id = (int) ( $data['sale_id'] ?? 0 );
		if ( $sale_id <= 0 ) {
			throw new \InvalidArgumentException( 'Penjualan asal wajib dipilih.' );
		}
		$return_date = substr( (string) ( $data['return_date'] ?? '' ), 0, 10 );
		if ( $return_date === '' ) {
			throw new \InvalidArgumentException( 'Tanggal retur wajib diisi.' );
		}
		$items = $this->validateItems( $data['items'] ?? [] );
		$replacements = [];
		foreach ( (array) ( $data['replacements'] ?? [] ) as $row ) {
			$qty = (float) ( $row['qty'] ?? 0 );
			if ( (int) ( $row['product_id'] ?? 0 ) <= 0 || $qty <= 0 ) {
				throw new \InvalidArgumentException( 'Barang pengganti wajib dipilih dengan qty lebih dari nol.' );
			}
			$replacements[] = [ 'product_id' => (int) $row['product_id'], 'qty' => $qty, 'unit_id' => (int) ( $row['unit_id'] ?? 0 ) ];
		}
		if ( ! $replacements ) {
			throw new \InvalidArgumentException( 'Retur tukar barang wajib ada barang penggantinya.' );
		}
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
				$existing = $this->findByIdempotencyKey( $sale_id, $idem_key );
				if ( $existing !== null ) {
					Transaction::commit( $this->wpdb );
					return (int) $existing['id'];
				}
			}
			if ( $this->journal !== null ) {
				$this->journal->assertPeriodOpen( $return_date );
			}
			if ( ! empty( $sale['stock_pending'] ) ) {
				throw new \RuntimeException( 'Barang penjualan ini belum keluar stok (masih antrean kasir, belum lunas) — retur tukar belum bisa dicatat. Void nota/invoice-nya bila batal, atau tunggu pembayaran lunas di kasir.' );
			}
			if ( ! in_array( $sale['status'], [ 'terbit', 'lunas' ], true ) ) {
				throw new \RuntimeException( "Retur tukar hanya dari penjualan terbit/lunas. Status saat ini: {$sale['status']}." );
			}
			$sale_items = [];
			foreach ( $this->sales->getItems( $sale_id ) as $row ) {
				$sale_items[ (int) $row['id'] ] = $row;
			}
			$returned_qty = $this->returnedQtyBySaleItem( $sale_id );
			$doc_subtotal = (int) $sale['subtotal'];
			$doc_discount = (int) $sale['discount_amount'];
			$lines = [];
			$total = 0;
			$requested = [];
			foreach ( $items as $item ) {
				$origin = $sale_items[ $item['sale_item_id'] ] ?? null;
				if ( $origin === null ) {
					throw new \InvalidArgumentException( "Baris penjualan ID {$item['sale_item_id']} bukan bagian dari penjualan {$sale['doc_number']}." );
				}
				$sold = (float) $origin['qty'];
				$already = round( ( $returned_qty[ $item['sale_item_id'] ] ?? 0.0 ) + ( $requested[ $item['sale_item_id'] ] ?? 0.0 ), 4 );
				if ( $item['qty'] > round( $sold - $already, 4 ) ) {
					throw new \InvalidArgumentException( "Qty retur melebihi sisa yang bisa diretur untuk '{$origin['product_name']}'." );
				}
				$requested[ $item['sale_item_id'] ] = round( ( $requested[ $item['sale_item_id'] ] ?? 0.0 ) + $item['qty'], 4 );
				$gross = $sold > 0 ? Decimal::divRoundHalfUp( (int) $origin['line_total'] * Decimal::toScaled( $item['qty'] ), Decimal::toScaled( $sold ) ) : 0;
				$line_disc = $sold > 0 ? Decimal::divRoundHalfUp( (int) ( $origin['discount_amount'] ?? 0 ) * Decimal::toScaled( $item['qty'] ), Decimal::toScaled( $sold ) ) : 0;
				$share = $doc_subtotal > 0 ? Decimal::divRoundHalfUp( $gross * $doc_discount, $doc_subtotal ) : 0;
				$share = max( 0, min( $share, $gross ) );
				$net = $gross - $share;
				$lines[] = [
					'sale_item_id' => $item['sale_item_id'],
					'product_id' => (int) $origin['product_id'],
					'unit_id' => (int) $origin['unit_id'],
					'qty' => $item['qty'],
					'condition' => $item['condition'],
					'unit_price' => (int) $origin['unit_price'],
					'discount_amount' => $line_disc + $share,
					'line_total' => $net,
				];
				$total += $net;
			}
			// Audit sisa: celah Rp0 ditutup — retur bernilai 0
			// (mis. diskon 100%) tidak boleh ditukar barang apa
			// pun, dan barang pengganti berharga 0 tidak boleh
			// keluar berapa pun qty-nya.
			if ( $total <= 0 ) {
				throw new \InvalidArgumentException( 'Nilai barang yang diretur Rp0 — retur tukar barang tidak bisa dicatat untuk penjualan tanpa nilai. Void nota/invoice-nya bila batal.' );
			}
			// Nilai pengganti = qty × harga retail master PER
			// SATUAN PENGGANTI (harga master per satuan dasar ×
			// faktor isi satuan itu), produk wajib aktif.
			$repl_total = 0;
			foreach ( $replacements as &$repl ) {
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
				$repl['unit_price'] = (int) round( (int) $product['sell_price_retail'] * $factor );
				if ( $repl['unit_price'] <= 0 ) {
					throw new \InvalidArgumentException( 'Harga barang pengganti "' . (string) ( $product['name'] ?? '' ) . '" masih Rp0 di master — minta Ramdan (Owner) mengisi harga jualnya dulu.' );
				}
				$repl['line_total'] = (int) round( $repl['qty'] * $repl['unit_price'] );
				$repl_total += $repl['line_total'];
			}
			unset( $repl );
			if ( $repl_total !== $total ) {
				throw new \InvalidArgumentException( 'Total barang pengganti (Rp ' . number_format( $repl_total, 0, ',', '.' ) . ') harus sama persis dengan total nilai barang yang diretur (Rp ' . number_format( $total, 0, ',', '.' ) . ') — uang tidak kembali, sesuaikan barang penggantinya.' );
			}
			// 0.17.97: lantai modal pengganti — barang pengganti
			// yang harga retail master-nya di bawah modal tidak
			// boleh keluar oleh non-Owner (sama seperti penjualan
			// biasa). Owner (sb_manage_cost_price) tetap boleh.
			// Pesan non-Owner tanpa angka modal (assertNotBelowCost).
			if ( ! SaleService::isOwnerActor() ) {
				$this->sales->assertNotBelowCost( $replacements );
			}

			$doc_no = $this->numbering->generate( 'sale_return' );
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
				'notes' => trim( 'Tukar barang (uang tidak kembali). ' . (string) ( $data['notes'] ?? '' ) ),
				'idempotency_key' => $idem_key,
				'created_by' => (int) $data['created_by'],
				'return_type' => 'tukar',
				'replacement_json' => wp_json_encode( $replacements ),
			] );
			if ( $ok === false ) {
				throw SafeError::dbException( $this->wpdb, 'Gagal mencatat retur tukar barang.' );
			}
			$return_id = (int) $this->wpdb->insert_id;
			foreach ( $lines as $line ) {
				$ok = $this->wpdb->insert( $this->t_return_items, array_merge( [ 'return_id' => $return_id ], $line ) );
				if ( $ok === false ) {
					throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan baris retur.' );
				}
			}
			// Stok lama kembali (baik saja), pengganti keluar.
			$cogs_return = 0;
			foreach ( $lines as $line ) {
				if ( $line['condition'] !== 'baik' ) {
					continue;
				}
				$added = $this->stock->add_stock( $line['product_id'], (int) $sale['warehouse_id'], (float) $line['qty'], 'sale_return', $doc_no, $line['unit_id'], 0, 'Retur tukar barang ' . $sale['doc_number'], (int) $data['created_by'] );
				$base = (float) ( $added['qty_added'] ?? $line['qty'] );
				if ( $base > 0 ) {
					$cogs_return += (int) round( $base * $this->products->unitCostForCogs( $line['product_id'], true ) );
				}
			}
			$cogs_repl = 0;
			foreach ( $replacements as $repl ) {
				$deducted = $this->stock->deduct_stock( $repl['product_id'], (int) $sale['warehouse_id'], (float) $repl['qty'], 'sale_exchange', $doc_no, $repl['unit_id'], 0, 'Barang pengganti retur ' . $sale['doc_number'], (int) $data['created_by'] );
				$base = (float) ( $deducted['qty_deducted'] ?? $repl['qty'] );
				if ( $base > 0 ) {
					$cogs_repl += (int) round( $base * $this->products->unitCostForCogs( $repl['product_id'], true ) );
				}
			}
			if ( $cogs_return > 0 || $cogs_repl > 0 ) {
				$this->wpdb->update( $this->t_returns, [ 'cogs_amount' => $cogs_return ], [ 'id' => $return_id ] );
			}
			// Jurnal hanya HPP/persediaan — penjualan & uang tetap.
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
				foreach ( $return_items_x as $line ) {
					if ( ( $line['condition'] ?? '' ) !== 'baik' ) {
						continue;
					}
					$this->stock->deduct_stock( (int) $line['product_id'], (int) $sale['warehouse_id'], (float) $line['qty'], 'sale_return_void', $retur['doc_number'] . '/VOID', (int) $line['unit_id'], 0, 'Pembatalan retur tukar: ' . $reason, $voided_by );
				}
				foreach ( (array) json_decode( (string) ( $retur['replacement_json'] ?? '[]' ), true ) as $repl ) {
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
				array_filter( $return_items, static fn( $line ) => ( $line['condition'] ?? '' ) === 'baik' )
			) );

			// Balik stok: hanya item 'baik' yang dulu kembali ke stok.
			foreach ( $return_items as $line ) {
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
