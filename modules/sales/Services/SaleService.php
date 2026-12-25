<?php
namespace SagaraBaja\Modules\Sales\Services;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\Decimal;
use SagaraBaja\Core\Helpers\MoneyFormat;

use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Settings\SettingsRepository;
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
 * SaleService
 *
 * Mengelola siklus hidup dokumen penjualan (resmi & non-resmi):
 *   buat draft → terbitkan → tambah pembayaran → void
 * Penjualan yang diretur penuh berstatus 'diretur' (lihat
 * SaleReturnService) — bukan 'batal', dan tidak bisa di-void.
 *
 * Invariant yang dijaga:
 * 1. grand_total = subtotal − discount_amount + tax_amount (tax_amount=0 saat non-PKP).
 *    Diskon (dokumen maupun per baris) EFEKTIF tertahan: tidak pernah
 *    melebihi nilai yang didiskon, jadi grand_total tidak pernah negatif
 *    — mentok di 0 (C-14). Yang disimpan adalah diskon efektif.
 * 2. (0.17.89) Nota/invoice terbit = masuk antrean kasir, stok
 *    BELUM keluar (stock_pending=1, qty ter-reservasi agar tidak
 *    dijual dobel). Stok keluar + jurnal HPP + surat jalan otomatis
 *    (bila auto_delivery_note) tepat saat kasir menerima LUNAS.
 *    Kasbon/tempo — walau sudah di-approve Ramdan — bukan uang
 *    masuk dan tidak mengeluarkan stok/surat jalan. Dokumen Rp0
 *    langsung lunas saat terbit, stoknya keluar saat itu juga.
 * 3. Pembatalan (void) membalik mutasi stok lewat StockService —
 *    hanya bila stok sudah keluar; void antrean kasir tidak
 *    mengembalikan stok yang belum pernah keluar.
 * 4. Nomor dokumen resmi dan non-resmi tidak boleh berbagi sequence.
 * 5. Semua operasi multi-langkah dibungkus database transaction.
 * 6. Harga & diskon dihitung ulang di server dari data produk — tidak percaya angka dari klien.
 * 7. (0.17.0) Setiap penjualan BARU wajib terikat pelanggan terdaftar aktif —
 *    tidak ada lagi "pelanggan umum". Pembeli walk-in didaftarkan dulu
 *    lewat daftar cepat (nama + alamat + telepon). Dokumen historis tanpa
 *    pelanggan tetap sah dan tidak diubah.
 * 8. (0.17.2) Pelanggan khusus mendapat diskon OTOMATIS sebesar
 *    discount_pct% dari subtotal, DI ATAS diskon kasir yang diketik.
 *    Komponennya disimpan di special_discount_amount (bagian dari
 *    discount_amount). Clamp C-14 tetap berlaku: total diskon tidak
 *    pernah melebihi subtotal + pajak, jadi grand_total tidak pernah
 *    negatif — bila diskon kasir sudah memenuhi subtotal, komponen
 *    khusus yang tersimpan adalah sisanya (bisa 0).
 * 9. (0.17.15, K5 audit logika 8 Des 2026) Idempotensi level
 *    checkout: pemanggil boleh menyertakan
 *    'checkout_idempotency_key' (satu token per transaksi/keranjang,
 *    dipakai ulang pada setiap percobaan kirim). Kunci disimpan di
 *    sb_sales.checkout_idempotency_key (Migration_028, UNIQUE).
 *    Pengiriman ulang dengan kunci yang sama mengembalikan dokumen
 *    asal — tidak ada penjualan/stok/jurnal/pembayaran kedua. Ini
 *    menutup celah retry sesudah error jaringan yang dulu hanya
 *    dijaga di level pembayaran (C-13).
 * 10. (0.17.16, T6 audit logika 8 Des 2026) Baris penjualan hanya
 *    boleh memuat produk yang ada dan aktif, dan harga satuan
 *    divalidasi terhadap harga master PER SATUAN YANG DIKIRIM
 *    (harga tier × faktor konversi ke satuan dasar) — qty 1 ikat
 *    berharga per batang terbaca override dan ditolak tanpa cap
 *    sb_edit_pos_price.
 */
class SaleService {

	private \wpdb $wpdb;
	private NumberingService $numbering;
	private StockService $stock;
	private ?JournalService $journal;
	private ?ShiftService $shifts;
	private ProductRepository $products;

	private string $t_sales;
	private string $t_items;
	private string $t_payments;
	private string $t_customers;

	public function __construct(
		\wpdb $wpdb,
		NumberingService $numbering,
		StockService $stock,
		?JournalService $journal = null,
		?ShiftService $shifts = null,
		?ProductRepository $products = null
	) {
		$this->wpdb       = $wpdb;
		$this->numbering  = $numbering;
		$this->stock      = $stock;
		$this->journal    = $journal;
		$this->shifts     = $shifts;
		$this->products   = $products ?? new ProductRepository( $wpdb );
		$this->t_sales    = $wpdb->prefix . 'sb_sales';
		$this->t_items    = $wpdb->prefix . 'sb_sale_items';
		$this->t_payments = $wpdb->prefix . 'sb_payments';
		$this->t_customers = $wpdb->prefix . 'sb_customers';
	}

	// ── Buat Dokumen ─────────────────────────────────────────────────────────

	/**
	 * Buat draft penjualan. Belum mengurangi stok.
	 *
	 * @param array{
	 *   invoice_type: 'resmi'|'non_resmi',
	 *   sale_date: string,
	 *   warehouse_id: int,
	 *   cashier_user_id: int,
	 *   customer_id: int,
	 *   shift_id?: int,
	 *   discount_amount?: int,
	 *   notes?: string,
	 *   checkout_idempotency_key?: string,
	 *   items: array<array{product_id:int, unit_id:int, qty:float, unit_price:int, discount_amount?:int}>
	 * } $data
	 * @return int ID sale baru (atau ID dokumen asal bila
	 *         checkout_idempotency_key sudah tercatat — K5)
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function createDraft( array $data ): int {
		$checkout_key = self::normalizeIdempotencyKey( $data['checkout_idempotency_key'] ?? null );

		// K5 (0.17.15): replay dicek sebelum validasi — pengiriman
		// ulang transaksi yang sama mengembalikan dokumen asal apa
		// adanya, walau payload ulangan tidak lagi lolos validasi
		// (mis. pelanggan dinonaktifkan sesudah transaksi pertama).
		if ( $checkout_key !== null ) {
			$existing = $this->findByCheckoutKey( $checkout_key );
			if ( $existing !== null ) {
				return (int) $existing['id'];
			}
		}

		$this->validateHeader( $data );
		$items = $this->validateItems( $data['items'] ?? [] );

		$subtotal        = $this->calcSubtotal( $items );
		$tax_amount      = 0; // Non-PKP — kolom siap, nilai 0
		// C-14: diskon efektif tertahan di subtotal + pajak. Diskon yang
		// diketik kasir melewati subtotal TIDAK ditolak dan TIDAK membuat
		// total negatif — total mentok di 0 dan diskon yang tersimpan
		// adalah diskon efektif (selaras tampilan POS yang sudah clamp).
		// 0.17.2: diskon pelanggan khusus (persen dari subtotal) ditambah
		// di atas diskon kasir, lalu jumlahnya di-clamp yang sama.
		$cashier_discount = max( 0, (int) ( $data['discount_amount'] ?? 0 ) );
		$cashier_discount = min( $cashier_discount, $subtotal + $tax_amount );
		$special_discount = $this->specialDiscountFor( (int) $data['customer_id'], $subtotal );
		$special_discount = min( $special_discount, $subtotal + $tax_amount - $cashier_discount );
		$discount_amount  = $cashier_discount + $special_discount;
		$grand_total      = $subtotal - $discount_amount + $tax_amount;

		Transaction::begin( $this->wpdb );
		try {
			$doc_type = $data['invoice_type'] === 'resmi' ? 'invoice_resmi' : 'nota_non_resmi';
			$doc_no   = $this->numbering->generate( $doc_type );

			$sale_row = [
				'doc_number'      => $doc_no,
				'invoice_type'    => $data['invoice_type'],
				'sale_date'       => $data['sale_date'],
				'customer_id'     => (int) $data['customer_id'],
				'warehouse_id'    => (int) $data['warehouse_id'],
				'shift_id'        => $data['shift_id']        ?? null,
				'cashier_user_id' => (int) $data['cashier_user_id'],
				'subtotal'        => $subtotal,
				'discount_amount' => $discount_amount,
				'special_discount_amount' => $special_discount,
				'tax_amount'      => $tax_amount,
				'grand_total'     => $grand_total,
				'paid_amount'     => 0,
				'status'          => 'draft',
				'notes'           => $data['notes'] ?? null,
			];
			// Kolom kunci hanya ditulis bila ada kunci — jalur tanpa
			// kunci tetap jalan di DB yang belum menjalankan
			// Migration_028 (banner penjaga skema T10 yang menegur).
			if ( $checkout_key !== null ) {
				$sale_row['checkout_idempotency_key'] = $checkout_key;
			}
			// 0.17.61: pembuat (Marketing) terpisah dari kasir
			// penerima uang — hanya ditulis bila pemanggil
			// mengirimnya (kolom Migration_039).
			if ( ! empty( $data['created_by'] ) ) {
				$sale_row['created_by'] = (int) $data['created_by'];
			}
			// 0.17.89: surat jalan otomatis sesudah stok keluar
			// (penjualan Marketing) — kolom Migration_041.
			if ( ! empty( $data['auto_delivery_note'] ) ) {
				$sale_row['auto_delivery_note'] = 1;
			}
			$ok = $this->wpdb->insert( $this->t_sales, $sale_row );

			if ( $ok === false ) {
				// K5: dua pengiriman bersamaan dengan kunci yang sama —
				// yang kalah balapan kena UNIQUE KEY. Dokumen pemenang
				// adalah dokumen transaksi ini; kembalikan itu, jangan
				// buat yang kedua. Rollback membatalkan nomor dokumen
				// yang sempat diambil percobaan ini.
				if ( $checkout_key !== null && stripos( (string) $this->wpdb->last_error, 'Duplicate' ) !== false ) {
					$existing = $this->findByCheckoutKey( $checkout_key );
					if ( $existing !== null ) {
						Transaction::rollback( $this->wpdb );
						return (int) $existing['id'];
					}
				}
				throw SafeError::dbException( $this->wpdb, 'Gagal membuat draft penjualan.' );
			}

			$sale_id = (int) $this->wpdb->insert_id;
			$this->insertItems( $sale_id, $items );

			$note = "Draft penjualan {$doc_no} dibuat — total " . MoneyFormat::rupiah( $grand_total ) . '.';
			if ( $special_discount > 0 ) {
				$note .= ' Termasuk diskon pelanggan mitra ' . MoneyFormat::rupiah( $special_discount ) . '.';
			}
			ChangeLog::note( 'sales', $note );
			DataVersion::bump( 'sales' );
			Transaction::commit( $this->wpdb );
			return $sale_id;

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	/**
	 * Terbitkan draft: status → 'terbit' = nota/invoice masuk
	 * antrean kasir. Stok BELUM keluar (stock_pending=1, qty
	 * ter-reservasi); stok + surat jalan keluar sesudah kasir
	 * menerima lunas (releaseStock). Rp0 langsung lunas + keluar.
	 *
	 * Opsi (0.17.13, T3 audit logika 8 Des 2026) — jalur wp-admin
	 * disamakan dengan POS:
	 *   require_shift: penerbit wajib punya shift terbuka di gudang
	 *     dokumen; shift_id dokumen diisi shift itu dan atribusi
	 *     kasir menjadi penerbit (yang menerbitkan yang bertanggung
	 *     jawab — tanda tangan mengikuti shift penerbit).
	 *   actor_user_id: user yang menerbitkan (wajib bila require_shift).
	 *   shift_exempt: pemegang sb_edit_pos_price (Owner) boleh
	 *     menerbitkan tanpa shift — tingkat kepercayaan yang sama
	 *     dengan override harga.
	 * Tanpa opsi, perilaku lama berlaku (checkout POS sudah digerbang
	 * assertOpenShift di checkout()).
	 *
	 * @param array{require_shift?:bool, actor_user_id?:int, shift_exempt?:bool, enforce_cost_floor?:bool, kasbon_approved?:bool} $options
	 * @throws \RuntimeException jika status bukan 'draft', stok tidak
	 *         cukup, atau gerbang shift menolak.
	 */
	public function publish( int $sale_id, array $options = [] ): void {
		Transaction::begin( $this->wpdb );
		try {
			$sale = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->t_sales} WHERE id = %d FOR UPDATE", $sale_id ),
				ARRAY_A
			);
			if ( ! $sale ) {
				throw new \RuntimeException( "Dokumen penjualan ID {$sale_id} tidak ditemukan." );
			}
			if ( $sale['status'] !== 'draft' ) {
				throw new \RuntimeException( "Hanya draft yang bisa diterbitkan. Status saat ini: {$sale['status']}." );
			}
			// K1 audit 25 Des 2026 (0.17.95): kasbon yang masih
			// menunggu Ramdan tidak boleh diterbitkan lewat jalur
			// publish biasa (frontend non-Marketing/wp-admin dulu
			// melewati approve). Hanya processKasbonApprove yang
			// boleh menerbitkannya, dengan opsi kasbon_approved.
			if ( ( $sale['kasbon_approval_status'] ?? '' ) === 'menunggu_ramdan' && empty( $options['kasbon_approved'] ) ) {
				throw new \RuntimeException( 'Kasbon ini menunggu persetujuan Ramdan (Owner) — belum bisa diterbitkan lewat jalur biasa.' );
			}
			// 0.17.18: penjualan Rp0/HPP 0 tidak berjurnal — kunci
			// periode tetap berlaku untuk tanggal dokumennya.
			if ( $this->journal !== null ) {
				$this->journal->assertPeriodOpen( substr( (string) $sale['sale_date'], 0, 10 ) );
			}

			// T3 (0.17.13): gerbang shift jalur wp-admin — sama seperti
			// POS. Dulu draft+publish dari wp-admin bisa tanpa shift,
			// harga bebas, dan atribusi kasir dari POST.
			if ( ! empty( $options['require_shift'] ) && empty( $options['shift_exempt'] ) ) {
				$actor_id = (int) ( $options['actor_user_id'] ?? 0 );
				if ( $actor_id <= 0 ) {
					throw new \RuntimeException( 'Penerbit penjualan tidak dikenal — masuk ulang lalu coba lagi.' );
				}
				$shifts = $this->shifts ??= new ShiftService( $this->wpdb );
				// SEDANG Tema 5: kunci baris shift (FOR UPDATE) agar
				// tutup shift bersamaan tidak mendahului publish ini.
				$open   = $shifts->lockOpenShift( $actor_id, (int) $sale['warehouse_id'] );
				if ( $open === null ) {
					throw new \RuntimeException( 'Tidak ada shift terbuka untuk Anda di gudang ini. Buka shift dulu sebelum menerbitkan penjualan.' );
				}
				$sale['shift_id']        = (int) $open['id'];
				$sale['cashier_user_id'] = $actor_id;
				WriteGuard::mustSucceed(
					$this->wpdb->update( $this->t_sales, [
						'shift_id'        => (int) $open['id'],
						'cashier_user_id' => $actor_id,
					], [ 'id' => $sale_id ] ),
					$this->wpdb,
					'Gagal mencatat atribusi shift penerbit penjualan'
				);
			}

			$items = $this->getItems( $sale_id );
			// K1 audit 25 Des 2026 (0.17.95): lantai modal ditegakkan
			// di publish untuk SEMUA jalur produksi (checkout,
			// frontend, wp-admin) — dulu hanya checkout/publish
			// Marketing, sehingga kasir/Admin bisa menerbitkan
			// penjualan di bawah modal/Rp0. Pemanggil memasang
			// enforce_cost_floor untuk semua non-Owner; hanya
			// pemegang sb_manage_cost_price (Ramdan) yang boleh
			// jual di bawah modal. Pesan non-Owner tanpa angka
			// modal (assertNotBelowCost, 0.17.94).
			if ( ! empty( $options['enforce_cost_floor'] ) ) {
				$this->assertNotBelowCost(
					$items,
					max( 0, (int) $sale['discount_amount'] - (int) ( $sale['special_discount_amount'] ?? 0 ) ),
					(int) ( $sale['special_discount_amount'] ?? 0 )
				);
			}
			// 0.17.89: stok belum keluar saat nota/invoice terbit —
			// yang dicek ketersediaan bersih sesudah reservasi
			// antrean kasir lain, agar barang yang sama tidak
			// dijanjikan ke dua pelanggan. Stok kurang tetap
			// ditolak di sini (Marketing tahu langsung), bukan
			// baru gagal di kasir sesudah uang diterima.
			$this->assertStockAvailable( $sale, $items );
			// C-14: penjualan yang tertahan sampai Rp0 tidak punya sisa
			// tagihan — langsung 'lunas' saat terbit (paid 0 >= total 0),
			// tidak menggantung sebagai piutang. Dokumen Rp0 tetap tidak
			// bisa di-void langsung, sama seperti dokumen lunas lain.
			$publish_status = (int) $sale['grand_total'] === 0 ? 'lunas' : 'terbit';
			// 0.17.18: update status yang gagal tidak boleh ditelan —
			// dokumen yang tetap 'draft' akan menerbitkan ulang.
			// 0.17.89: stock_pending=1 selama antrean kasir belum
			// lunas; auto_delivery_note menandai surat jalan
			// otomatis saat stok keluar (penjualan Marketing).
			$publish_row = [
				'status'        => $publish_status,
				'stock_pending' => 1,
			];
			if ( ! empty( $options['auto_delivery_note'] ) ) {
				$publish_row['auto_delivery_note'] = 1;
				$sale['auto_delivery_note'] = 1;
			}
			WriteGuard::mustAffect(
				$this->wpdb->update( $this->t_sales, $publish_row, [ 'id' => $sale_id, 'status' => 'draft' ] ),
				$this->wpdb,
				'Gagal menerbitkan penjualan — status dokumen tidak berubah'
			);

			// Jurnal otomatis: piutang usaha timbul, penjualan diakui.
			// Kegagalan jurnal sengaja dibiarkan meledak — penerbitan
			// ikut rollback.
			if ( $this->journal !== null && (int) $sale['grand_total'] > 0 ) {
				$this->journal->post(
					'sale',
					$sale_id,
					substr( (string) $sale['sale_date'], 0, 10 ),
					[
						[ 'account_code' => '1103', 'debit' => (int) $sale['grand_total'], 'credit' => 0 ],
						[ 'account_code' => '4101', 'debit' => 0, 'credit' => (int) $sale['grand_total'] ],
					],
					'Penjualan ' . $sale['doc_number'],
					(int) $sale['cashier_user_id']
				);
			}

			// Jurnal HPP diposting di releaseStock() saat barang
			// benar-benar keluar (lunas), bukan saat
			// nota/invoice masuk antrean kasir.
			// K4 (0.17.13, keputusan user 8 Des 2026): diskon kasir
			// TANPA batas dan tanpa cap khusus, TAPI setiap penjualan
			// terbit berdiskon kasir > 0 wajib tercatat di audit log —
			// di service agar semua jalur (POS/front-end/wp-admin)
			// kena. Komponen diskon Mitra dicatat terpisah; penjualan
			// yang hanya berdiskon Mitra (diskon kasir 0) tidak
			// menghasilkan entri ini.
			// T-03 (0.17.23, audit menyeluruh Naufal): diskon PER
			// BARIS ikut memicu audit yang sama — dulu diskon baris
			// 100% menghasilkan penjualan Rp0 tanpa jejak audit
			// diskon sama sekali. Kedua komponen dicatat terpisah
			// (nominal + persen); penjualan hanya-Mitra tetap
			// tanpa entri karena diskon Mitra bukan keputusan kasir.
			$cashier_discount = (int) $sale['discount_amount'] - (int) ( $sale['special_discount_amount'] ?? 0 );
			$line_discount    = (int) array_sum( array_column( $items, 'discount_amount' ) );
			if ( $cashier_discount > 0 || $line_discount > 0 ) {
				$subtotal   = (int) $sale['subtotal'];
				$line_gross = $subtotal + $line_discount;
				( new AuditLogger( $this->wpdb ) )->record(
					'sale_discount',
					'sale',
					(string) $sale_id,
					null,
					[
						'doc_number'              => (string) $sale['doc_number'],
						'cashier_user_id'         => (int) $sale['cashier_user_id'],
						'subtotal'                => $subtotal,
						'cashier_discount_amount' => $cashier_discount,
						'cashier_discount_pct'    => $subtotal > 0 ? round( $cashier_discount * 100 / $subtotal, 2 ) : 0,
						'special_discount_amount' => (int) ( $sale['special_discount_amount'] ?? 0 ),
						'line_discount_amount'    => $line_discount,
						'line_discount_pct'       => $line_gross > 0 ? round( $line_discount * 100 / $line_gross, 2 ) : 0,
						'grand_total'             => (int) $sale['grand_total'],
					]
				);
			}

			// Rp0 langsung lunas: stok + surat jalan otomatis
			// keluar sekarang juga (tidak ada uang yang ditunggu).
			if ( $publish_status === 'lunas' ) {
				$this->releaseStock( $sale_id, (int) ( $options['actor_user_id'] ?? $sale['created_by'] ?? $sale['cashier_user_id'] ) );
			}

			ChangeLog::note( 'sales', "Penjualan {$sale['doc_number']} diterbitkan — total " . MoneyFormat::rupiah( (int) $sale['grand_total'] ) . ( $publish_status === 'lunas' ? ' dan langsung lunas, stok keluar.' : ', masuk antrean kasir. Stok dan surat jalan keluar sesudah kasir menerima lunas.' ) );
			DataVersion::bump( 'sales' );
			Transaction::commit( $this->wpdb );

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	/**
	 * 0.17.89: ketersediaan stok untuk nota/invoice yang masuk
	 * antrean kasir = saldo gudang − qty ter-reservasi antrean
	 * lain (terbit, stock_pending=1, gudang sama). Tanpa reservasi
	 * dua Marketing bisa menjanjikan barang yang sama dan kasir
	 * baru gagal sesudah menerima uang pelanggan kedua.
	 * Pemanggil wajib di dalam transaksi; saldo dikunci kanonis.
	 *
	 * @param array<string,mixed> $sale
	 * @param array<int,array<string,mixed>> $items
	 */
	private function assertStockAvailable( array $sale, array $items ): void {
		$warehouse_id = (int) $sale['warehouse_id'];
		$this->stock->lockBalancesCanonical( array_map(
			static fn( $item ) => [ (int) $item['product_id'], $warehouse_id ],
			$items
		) );
		$requested = [];
		foreach ( $items as $item ) {
			$pid = (int) $item['product_id'];
			$requested[ $pid ] = ( $requested[ $pid ] ?? 0.0 )
				+ $this->baseQty( $pid, (int) $item['unit_id'], (float) $item['qty'] );
		}
		$reserved = [];
		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT baris.product_id, baris.unit_id, baris.qty FROM {$this->t_sales} antrean"
				. " INNER JOIN {$this->t_items} baris ON baris.sale_id = antrean.id"
				. " WHERE antrean.status = 'terbit' AND antrean.stock_pending = 1 AND antrean.id <> %d AND antrean.warehouse_id = %d",
				(int) $sale['id'],
				$warehouse_id
			),
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			$pid = (int) $row['product_id'];
			if ( ! isset( $requested[ $pid ] ) ) {
				continue;
			}
			$reserved[ $pid ] = ( $reserved[ $pid ] ?? 0.0 )
				+ $this->baseQty( $pid, (int) $row['unit_id'], (float) $row['qty'] );
		}
		foreach ( $requested as $pid => $qty ) {
			$physical  = $this->stock->get_balance( $pid, $warehouse_id );
			$res       = $reserved[ $pid ] ?? 0.0;
			$available = $physical - $res;
			if ( $available + 0.00005 < $qty ) {
				$prod = $this->wpdb->get_row(
					$this->wpdb->prepare( "SELECT sku, name FROM {$this->wpdb->prefix}sb_products WHERE id = %d", $pid ),
					ARRAY_A
				);
				$label = (string) ( $prod['sku'] ?? $prod['name'] ?? ( '#' . $pid ) );
				// 0.17.94 (UAT 25 Des): angka yang divalidasi adalah stok
				// TERSEDIA (fisik − reservasi antrean kasir), sedangkan
				// kartu POS menampilkan stok fisik — pesan lama menyebut
				// tersedia sebagai "Sisa stok" sehingga terlihat beda
				// angka (24 vs 28). Sebutkan rinciannya agar konsisten.
				if ( $res > 0.00005 ) {
					throw new \UnderflowException( sprintf(
						"Stok tidak mencukupi untuk barang '%s' di gudang ini. Stok tersedia: %s (stok gudang %s, ter-reservasi antrean kasir %s), diminta: %s.",
						$label,
						MoneyFormat::qty( max( 0.0, (float) $available ) ),
						MoneyFormat::qty( (float) $physical ),
						MoneyFormat::qty( (float) $res ),
						MoneyFormat::qty( (float) $qty )
					) );
				}
				throw new \UnderflowException( sprintf(
					"Stok tidak mencukupi untuk barang '%s' di gudang ini. Stok tersedia: %s, diminta: %s.",
					$label,
					MoneyFormat::qty( max( 0.0, (float) $available ) ),
					MoneyFormat::qty( (float) $qty )
				) );
			}
		}
	}

	/** Qty baris → satuan dasar produk. */
	private function baseQty( int $product_id, int $unit_id, float $qty ): float {
		$base_id = (int) $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT base_unit_id FROM {$this->wpdb->prefix}sb_products WHERE id = %d", $product_id )
		);
		if ( $unit_id <= 0 || $base_id <= 0 || $unit_id === $base_id ) {
			return $qty;
		}
		return ( new UnitConversionService( $this->wpdb ) )->convert( $qty, $unit_id, $base_id, $product_id );
	}

	/**
	 * 0.17.89: keluarkan stok penjualan antrean kasir — dipanggil
	 * tepat saat kasir menerima LUNAS (addPayment) atau saat
	 * dokumen Rp0 terbit. Kasbon tidak memicu pelepasan stok.
	 * Sekali saja: stock_pending 1 → 0 di dalam transaksi yang
	 * sama dengan pemotongannya; panggilan ulang tidak memotong
	 * dua kali. Jurnal HPP + surat jalan otomatis (penjualan
	 * Marketing, supir kosong tulis tangan) ikut di sini.
	 *
	 * @return bool true bila stok baru saja keluar.
	 */
	public function releaseStock( int $sale_id, int $actor_user_id, bool $create_auto_sj = true ): bool {
		Transaction::begin( $this->wpdb );
		try {
			$sale = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->t_sales} WHERE id = %d FOR UPDATE", $sale_id ),
				ARRAY_A
			);
			if ( ! $sale ) {
				throw new \RuntimeException( "Dokumen penjualan ID {$sale_id} tidak ditemukan." );
			}
			if ( empty( $sale['stock_pending'] ) ) {
				Transaction::commit( $this->wpdb );
				return false;
			}
			if ( ! in_array( $sale['status'], [ 'terbit', 'lunas' ], true ) ) {
				throw new \RuntimeException( "Stok hanya bisa keluar dari penjualan terbit/lunas. Status: {$sale['status']}." );
			}
			if ( $this->journal !== null ) {
				$this->journal->assertPeriodOpen( substr( (string) SbTime::now(), 0, 10 ) );
			}
			$items = $this->getItems( $sale_id );
			// T-13: kunci saldo kanonis sebelum mutasi pertama.
			$this->stock->lockBalancesCanonical( array_map(
				static fn( $item ) => [ (int) $item['product_id'], (int) $sale['warehouse_id'] ],
				$items
			) );
			$cogs_lines = [];
			foreach ( $items as $item ) {
				$deducted = $this->stock->deduct_stock(
					(int) $item['product_id'],
					(int) $sale['warehouse_id'],
					(float) $item['qty'],
					'pos_sale',
					$sale['doc_number'],
					(int) $item['unit_id'],
					0,
					'Penjualan ' . $sale['invoice_type'] . ' — stok keluar sesudah lunas/kasbon sah',
					$actor_user_id > 0 ? $actor_user_id : (int) $sale['cashier_user_id']
				);
				$base_qty = (float) ( $deducted['qty_deducted'] ?? $item['qty'] );
				if ( $base_qty > 0 ) {
					$cogs_lines[] = [
						'product_id' => (int) $item['product_id'],
						'base_qty'   => $base_qty,
					];
				}
			}
			WriteGuard::mustAffect(
				$this->wpdb->update( $this->t_sales, [ 'stock_pending' => 0 ], [ 'id' => $sale_id, 'stock_pending' => 1 ] ),
				$this->wpdb,
				'Gagal menandai stok penjualan sudah keluar'
			);
			// Jurnal HPP (0.17.11 Gel.2): Dr 5101 / Cr 1104 sebesar
			// Σ qty satuan dasar × harga pokok rata-rata bergerak,
			// bertanggal hari barang keluar. Dilewati bila HPP 0.
			if ( $this->journal !== null ) {
				$cogs_total = 0;
				usort( $cogs_lines, static fn( $a, $b ) => $a['product_id'] <=> $b['product_id'] );
				foreach ( $cogs_lines as $cogs_line ) {
					$unit_cost   = $this->products->unitCostForCogs( $cogs_line['product_id'], true );
					$cogs_total += (int) round( $cogs_line['base_qty'] * $unit_cost );
				}
				if ( $cogs_total > 0 ) {
					$this->journal->post(
						'sale_cogs',
						$sale_id,
						substr( (string) SbTime::now(), 0, 10 ),
						[
							[ 'account_code' => '5101', 'debit' => $cogs_total, 'credit' => 0 ],
							[ 'account_code' => '1104', 'debit' => 0, 'credit' => $cogs_total ],
						],
						'Harga pokok penjualan ' . $sale['doc_number'],
						$actor_user_id > 0 ? $actor_user_id : (int) $sale['cashier_user_id']
					);
				}
			}
			// Surat jalan otomatis penjualan Marketing terbit
			// bersama stok keluar (supir kosong, tulis tangan) —
			// kasir mencetaknya bersama nota/invoice sesudah lunas.
			// T5: kasbon yang sudah disetujui ikut menerbitkan
			// surat jalan sesudah lunas, termasuk dokumen lama
			// yang flag auto_delivery_note-nya hilang karena
			// publish lewat approve kasbon.
			if ( $create_auto_sj && ( ! empty( $sale['auto_delivery_note'] )
				|| ( $sale['kasbon_approval_status'] ?? '' ) === 'disetujui' ) ) {
				( new DeliveryNoteService( $this->wpdb, $this->numbering ) )
					->createAutoForInvoice( $sale_id, $actor_user_id > 0 ? $actor_user_id : (int) ( $sale['created_by'] ?? $sale['cashier_user_id'] ) );
			}
			ChangeLog::note( 'sales', "Stok penjualan {$sale['doc_number']} keluar dari gudang." );
			DataVersion::bump( 'sales' );
			DataVersion::bump( 'stock' );
			Transaction::commit( $this->wpdb );
			return true;
		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	/**
	 * 0.17.61: Marketing boleh diskon fleksibel (audit tetap di
	 * publish), tetapi harga bersih per baris sesudah diskon baris +
	 * alokasi diskon dokumen/Mitra tidak boleh di bawah modal/HPP
	 * barang itu. Owner override lewat jalur non-marketing.
	 * Modal 0 (belum ada dasar biaya) = lantai 0.
	 *
	 * @param array<int,array<string,mixed>> $items
	 */
	public function assertNotBelowCost( array $items, int $doc_discount = 0, int $special_discount = 0 ): void {
		$lines = [];
		$subtotal = 0;
		foreach ( $items as $item ) {
			$qty   = (float) ( $item['qty'] ?? 0 );
			$price = (int) ( $item['unit_price'] ?? 0 );
			$gross = (int) round( $qty * $price );
			$disc  = max( 0, min( (int) ( $item['discount_amount'] ?? 0 ), $gross ) );
			$net   = isset( $item['line_total'] ) ? (int) $item['line_total'] : $gross - $disc;
			$lines[] = [ 'item' => $item, 'qty' => $qty, 'net' => $net, 'gross' => $gross, 'disc' => $disc ];
			$subtotal += $net;
		}
		$total_disc = max( 0, $doc_discount ) + max( 0, $special_discount );
		// Audit sisa (kelompok A): alokasi diskon dokumen harus
		// EKSAK (largest remainder, jumlah jatah = total diskon).
		// Pembulatan per baris yang lama bisa menyisakan Rp1
		// diskon tak teralokasi dan bersama toleransi 0,5 membuat
		// harga bersih Rp1 di bawah modal tetap lolos.
		$shares = self::allocateDiscountShares( $lines, $subtotal, $total_disc );
		foreach ( $lines as $idx => $line ) {
			$item = $line['item'];
			$product_id = (int) ( $item['product_id'] ?? 0 );
			if ( $product_id <= 0 || $line['qty'] <= 0 ) {
				continue;
			}
			$share = $shares[ $idx ] ?? 0;
			$net_after = $line['net'] - $share;
			// Faktor satuan baris ke satuan dasar.
			$factor = 1.0;
			$prod = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT name, base_unit_id FROM {$this->wpdb->prefix}sb_products WHERE id = %d", $product_id ),
				ARRAY_A
			);
			$unit_id = (int) ( $item['unit_id'] ?? 0 );
			$base_id = (int) ( $prod['base_unit_id'] ?? 0 );
			if ( $unit_id > 0 && $base_id > 0 && $unit_id !== $base_id ) {
				$factor = ( new UnitConversionService( $this->wpdb ) )->convert( 1, $unit_id, $base_id, $product_id );
			}
			$modal = $this->products->unitCostForCogs( $product_id ) * $factor * $line['qty'];
			// Toleransi hanya epsilon float — bukan 0,5 rupiah.
			if ( $modal > 0 && $net_after + 0.000001 < $modal ) {
				// 0.17.79 (UAT 24 Des): bedakan penyebabnya. Harga jual
				// master sendiri di bawah modal tanpa diskon bukan salah
				// Marketing — pesan harus menyebut harga master salah dan
				// minta Ramdan membetulkan, bukan menyuruh kurangi diskon
				// yang tidak ada. Tetap ditolak (aman): marketing tidak
				// boleh jual di bawah modal.
				$name       = (string) ( $prod['name'] ?? ( '#' . $product_id ) );
				$unit_net   = (int) round( $net_after / $line['qty'] );
				$unit_modal = (int) round( $modal / $line['qty'] );
				$has_disc   = $line['disc'] > 0 || $share > 0 || $line['net'] < $line['gross'];
				// 0.17.94 (UAT 25 Des): angka modal TIDAK boleh bocor ke
				// Marketing lewat pesan error — modal hanya Ramdan
				// (sb_manage_cost_price). Non-Owner cukup tahu harga
				// bersihnya di bawah batas minimum, tanpa angkanya.
				$show_modal = function_exists( 'current_user_can' )
					&& current_user_can( Capabilities::MANAGE_COST_PRICE );
				$modal_part = $show_modal
					? 'modal (Rp ' . number_format( $unit_modal, 0, ',', '.' ) . ')'
					: 'batas minimum';
				if ( ! $has_disc && $line['gross'] + 0.000001 < $modal ) {
					throw new \InvalidArgumentException(
						'Harga jual barang ' . $name
						. ' (Rp ' . number_format( $unit_net, 0, ',', '.' )
						. ') di bawah ' . $modal_part
						. ' — harga di master barang salah. Minta Ramdan (Owner) membetulkan harga jual atau modalnya dulu; Marketing tidak boleh jual di bawah modal.'
					);
				}
				throw new \InvalidArgumentException(
					'Harga barang ' . $name
					. ' sesudah diskon (Rp ' . number_format( $unit_net, 0, ',', '.' )
					. ') di bawah ' . $modal_part
					. '. Kurangi diskonnya — jual di bawah modal hanya boleh Owner.'
				);
			}
		}
	}

	/**
	 * Alokasi diskon dokumen ke baris secara eksak (largest
	 * remainder): jumlah jatah selalu = min(total diskon,
	 * subtotal), tidak ada rupiah yang hilang karena pembulatan.
	 *
	 * @param array<int,array{net:int}> $lines
	 * @return array<int,int> jatah per indeks baris
	 */
	private static function allocateDiscountShares( array $lines, int $subtotal, int $total_disc ): array {
		$shares = array_fill( 0, count( $lines ), 0 );
		$disc = min( max( 0, $total_disc ), max( 0, $subtotal ) );
		if ( $disc <= 0 || $subtotal <= 0 ) {
			return $shares;
		}
		$remainders = [];
		$allocated = 0;
		foreach ( $lines as $idx => $line ) {
			$exact_num = $disc * max( 0, (int) $line['net'] );
			$shares[ $idx ] = intdiv( $exact_num, $subtotal );
			$remainders[ $idx ] = $exact_num % $subtotal;
			$allocated += $shares[ $idx ];
		}
		$order = array_keys( $remainders );
		usort( $order, static fn( $a, $b ) => $remainders[ $b ] <=> $remainders[ $a ] );
		foreach ( $order as $idx ) {
			if ( $allocated >= $disc ) {
				break;
			}
			// Jatah tidak boleh melebihi nilai bersih barisnya.
			if ( $shares[ $idx ] < max( 0, (int) $lines[ $idx ]['net'] ) ) {
				$shares[ $idx ]++;
				$allocated++;
			}
		}
		return $shares;
	}

	/** Owner = pemegang sb_manage_cost_price (Ramdan). Admin bukan Owner. */
	public static function isOwnerActor(): bool {
		return function_exists( 'current_user_can' )
			&& current_user_can( Capabilities::MANAGE_COST_PRICE );
	}

	/**
	 * Batas kredit pelanggan (audit sisa T5): piutang terbit yang
	 * belum lunas + kasbon baru tidak boleh melewati credit_limit
	 * pelanggan. credit_limit 0 = belum diatur Ramdan (tidak
	 * dibatasi angka) — kasbon tetap digerbangi kasbonEnabled +
	 * approve Ramdan; begitu limit diisi > 0, limit itu mengikat
	 * di checkout maupun approve.
	 *
	 * @throws \InvalidArgumentException bila melewati batas.
	 */
	public function assertCreditLimit( int $customer_id, int $additional, int $exclude_sale_id = 0 ): void {
		if ( $customer_id <= 0 || $additional <= 0 ) {
			return;
		}
		$customer = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT name, credit_limit FROM {$this->t_customers} WHERE id = %d", $customer_id ),
			ARRAY_A
		);
		$limit = max( 0, (int) ( $customer['credit_limit'] ?? 0 ) );
		if ( $limit <= 0 ) {
			return;
		}
		$outstanding = 0;
		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT id, grand_total, paid_amount FROM {$this->t_sales} WHERE customer_id = %d AND status = 'terbit'",
				$customer_id
			),
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			if ( (int) $row['id'] === $exclude_sale_id ) {
				continue;
			}
			$outstanding += max( 0, (int) $row['grand_total'] - (int) $row['paid_amount'] );
		}
		if ( $outstanding + $additional > $limit ) {
			throw new \InvalidArgumentException(
				'Kasbon melewati batas kredit pelanggan ' . (string) ( $customer['name'] ?? '' )
				. ': batas Rp ' . number_format( $limit, 0, ',', '.' )
				. ', piutang berjalan Rp ' . number_format( $outstanding, 0, ',', '.' )
				. ', kasbon baru Rp ' . number_format( $additional, 0, ',', '.' )
				. '. Minta Ramdan (Owner) menaikkan batas kredit atau pelanggan melunasi piutang dulu.'
			);
		}
	}

	/**
	 * Checkout POS atomik (0.17.11, M2): draft → terbit → bayar dalam
	 * SATU transaksi database. Gagal di langkah mana pun (termasuk
	 * pembayaran) membatalkan semuanya — tidak ada draft yatim, stok
	 * tidak terpotong, tidak ada jurnal. Transaksi bersarang aman:
	 * createDraft/publish/addPayment memakai Transaction yang
	 * menghitung kedalaman, jadi begin/commit di dalam hanya no-op
	 * sampai transaksi terluar ini commit (pola GoodsReceiptService).
	 *
	 * Gerbang shift (S2) hanya berlaku bila $data['pos_checkout']
	 * true — jalur back-office wp-admin (handleSalePublish) tidak
	 * memakai shift dan tidak boleh ikut terjegal.
	 *
	 * K5 (0.17.15): kunci idempotensi level checkout diambil dari
	 * $data['checkout_idempotency_key'] (atau kunci pembayaran C-13
	 * bila hanya itu yang dikirim — POS mengirim token yang sama
	 * untuk keduanya). Bila kunci sudah tercatat dan dokumennya
	 * bukan draft, dokumen asal dikembalikan apa adanya TANPA
	 * penjualan/stok/jurnal/pembayaran kedua — inilah yang membuat
	 * retry sesudah error jaringan aman. Replay dicek sebelum
	 * gerbang shift: transaksi yang sudah commit tetap sah
	 * dikembalikan walau shift kasir sudah ditutup sesudahnya.
	 * Dokumen asal yang masih draft (mis. dibuat lewat wp-admin
	 * dengan kunci yang sama) dilanjutkan diterbitkan + dibayar.
	 *
	 * @param array $data Data dokumen seperti createDraft(), ditambah
	 *                    'pos_checkout'?: bool untuk gerbang shift POS.
	 * @param array $payment Pembayaran seperti addPayment(); amount 0
	 *                    berarti tanpa pembayaran (mis. kasbon penuh).
	 * @return int ID sale baru (atau ID dokumen asal pada replay K5)
	 */
	public function checkout( array $data, array $payment ): int {
		$checkout_key = self::normalizeIdempotencyKey(
			$data['checkout_idempotency_key'] ?? ( $payment['idempotency_key'] ?? null )
		);
		if ( $checkout_key !== null ) {
			$data['checkout_idempotency_key'] = $checkout_key;
			$existing = $this->findByCheckoutKey( $checkout_key );
			if ( $existing !== null && ( $existing['status'] ?? '' ) === 'batal' ) {
				// Audit sisa: replay dokumen yang sudah di-void
				// tidak boleh tampil sukses — transaksi ini batal.
				throw new \RuntimeException( 'Penjualan ' . (string) ( $existing['doc_number'] ?? '' ) . ' sudah dibatalkan — buat transaksi baru, jangan kirim ulang transaksi ini.' );
			}
			if ( $existing !== null && ( $existing['status'] ?? '' ) !== 'draft' ) {
				return (int) $existing['id'];
			}
		}

		Transaction::begin( $this->wpdb );
		try {
			// 0.17.61/0.17.89: checkout Marketing — tanpa shift,
			// tanpa terima uang. Nota/invoice terbit belum bayar
			// masuk antrean kasir, stok ter-reservasi belum keluar,
			// surat jalan belum terbit; pembayaran apa pun yang
			// ikut terkirim diabaikan server. Kasir menerima lunas
			// → stok keluar + surat jalan terbit → kasir cetak.
			$marketing_checkout = ! empty( $data['marketing_checkout'] );
			// T1 audit sisa: Admin (sb_admin / Administrator WP)
			// BUKAN Owner. Checkout kasbon non-Owner — Marketing
			// maupun Admin POS — memakai gerbang yang sama:
			// kasbon mati = ditolak, kasbon hidup = berhenti di
			// draf menunggu approve Ramdan, tidak pernah terbit
			// sendiri. Hanya Owner (sb_manage_cost_price) yang
			// boleh kasbon langsung (termasuk saat kasbon mati).
			$is_owner = self::isOwnerActor();
			$kasbon_checkout = ( $payment['method'] ?? '' ) === 'kasbon';
			$kasbon_menunggu = $kasbon_checkout && ! $is_owner;
			if ( $kasbon_menunggu && ! SettingsRepository::kasbonEnabled() ) {
				throw new \InvalidArgumentException( 'Kasbon/tempo tidak diaktifkan. Penjualan harus dibayar lunas di kasir — minta Ramdan mengaktifkan kasbon di Pengaturan bila memang perlu.' );
			}
			if ( $kasbon_menunggu && ! $marketing_checkout && (int) ( $payment['amount'] ?? 0 ) > 0 ) {
				throw new \InvalidArgumentException( 'Kasbon ber-uang-muka hanya boleh diproses Owner. Buat kasbon tanpa uang muka (menunggu persetujuan Ramdan) atau minta Ramdan memprosesnya.' );
			}
			if ( $marketing_checkout ) {
				// Lantai modal dicek sebelum dokumen dibuat.
				$special = $this->specialDiscountFor( (int) ( $data['customer_id'] ?? 0 ), (int) array_sum( array_map(
					static fn( $i ) => max( 0, (int) round( (float) ( $i['qty'] ?? 0 ) * (int) ( $i['unit_price'] ?? 0 ) ) - max( 0, (int) ( $i['discount_amount'] ?? 0 ) ) ),
					(array) ( $data['items'] ?? [] )
				) ) );
				$this->assertNotBelowCost( (array) ( $data['items'] ?? [] ), max( 0, (int) ( $data['discount_amount'] ?? 0 ) ), $special );
				$payment = array_merge( $payment, [ 'method' => 'tunai', 'amount' => 0 ] );
				$data['shift_id'] = null;
			}
			if ( ! empty( $data['pos_checkout'] ) && ! $marketing_checkout ) {
				$this->assertOpenShift(
					(int) $data['cashier_user_id'],
					(int) $data['warehouse_id'],
					(int) ( $data['shift_id'] ?? 0 )
				);
			}
			$sale_id = $this->createDraft( $data );
			if ( $kasbon_menunggu && ( $this->find( $sale_id )['status'] ?? '' ) === 'draft' ) {
				// Kasbon non-Owner: berhenti di draf menunggu
				// approve Ramdan — belum terbit, stok belum
				// berkurang, kasir belum bisa menerima uang.
				// T5: batas kredit dicek sejak checkout (dicek
				// ulang saat approve); flag surat jalan otomatis
				// dipasang sekarang agar SJ terbit sesudah kasbon
				// dilunasi di kasir (dulu flag hilang di jalur
				// kasbon karena publish-nya lewat approve).
				$draft = $this->find( $sale_id );
				$this->assertCreditLimit( (int) ( $draft['customer_id'] ?? 0 ), (int) ( $draft['grand_total'] ?? 0 ), $sale_id );
				$this->wpdb->update( $this->t_sales, [
					'kasbon_approval_status' => 'menunggu_ramdan',
					'auto_delivery_note'     => 1,
				], [ 'id' => $sale_id ] );
				ChangeLog::note( 'sales', 'Penjualan kasbon menunggu persetujuan Ramdan (Owner).' );
				DataVersion::bump( 'sales' );
				Transaction::commit( $this->wpdb );
				return $sale_id;
			}
			// Balapan dua pengiriman kunci sama: createDraft bisa
			// mengembalikan dokumen pemenang yang sudah terbit —
			// jangan terbitkan/bayar lagi.
			$raced_status = (string) ( $this->find( $sale_id )['status'] ?? '' );
			if ( $raced_status === 'batal' ) {
				throw new \RuntimeException( 'Penjualan ini sudah dibatalkan — buat transaksi baru, jangan kirim ulang transaksi ini.' );
			}
			if ( $raced_status !== 'draft' ) {
				Transaction::commit( $this->wpdb );
				return $sale_id;
			}
			// K1 (0.17.95): checkout non-Marketing (kasir/Admin/POS)
			// ikut lantai modal; hanya Owner (sb_manage_cost_price)
			// yang boleh di bawah modal. Checkout Marketing sudah
			// dicek sebelum draft dibuat, dicek ulang di publish
			// agar tidak ada celah antar-jalur.
			$enforce_cost_floor = ! ( function_exists( 'current_user_can' )
				&& current_user_can( Capabilities::MANAGE_COST_PRICE ) );
			$this->publish( $sale_id, $marketing_checkout ? [
				// 0.17.91 (gabungan): surat jalan otomatis HANYA
				// terbit di releaseStock sesudah kasir lunas — flag
				// ini menandainya, bukan menerbitkannya saat terbit.
				'auto_delivery_note' => true,
				'actor_user_id'      => (int) ( $data['created_by'] ?? $data['cashier_user_id'] ?? 0 ),
				'enforce_cost_floor' => $enforce_cost_floor,
			] : [ 'enforce_cost_floor' => $enforce_cost_floor ] );
			$amount = (int) ( $payment['amount'] ?? 0 );
			$method = $payment['method'] ?? 'tunai';
			$grand_total = (int) ( $this->find( $sale_id )['grand_total'] ?? 0 );
			// T1: bayar sebagian checkout non-Owner ditolak —
			// kasir/Admin menerima lunas tepat; tempo hanya
			// kasbon yang sudah di-approve Ramdan. Owner tetap
			// boleh sebagian. Marketing tidak menerima uang
			// (pembayarannya sudah dinolkan di atas).
			if ( ! $is_owner && ! $marketing_checkout && $grand_total > 0
				&& $method !== 'kasbon' && $amount < $grand_total ) {
				throw new \InvalidArgumentException(
					'Pembayaran checkout wajib lunas penuh sebesar Rp ' . number_format( $grand_total, 0, ',', '.' )
					. ' (diterima Rp ' . number_format( $amount, 0, ',', '.' ) . '). Bayar sebagian hanya boleh Owner; tempo hanya kasbon yang disetujui Ramdan.'
				);
			}
			// SEDANG Tema 4 (0.17.32): "transfer/QRIS otomatis lunas"
			// dulu hanya aturan JS POS — server menerima nominal
			// sebagian/nol sehingga piutang tersamar sebagai
			// pembayaran transfer/QRIS. Invariant di service:
			// pembayaran AWAL checkout dengan transfer/QRIS wajib
			// persis grand_total (lunas penuh). Piutang yang sah
			// tetap lewat jalur eksplisitnya: tunai sebagian
			// (konfirmasi kasir) atau kasbon; pelunasan piutang
			// sebagian sesudahnya tetap boleh via addPayment()
			// (form pembayaran penjualan), tidak disentuh di sini.
			// Penolakan di dalam transaksi = rollback total.
			if ( ! in_array( $method, [ 'tunai', 'transfer', 'qris', 'kasbon' ], true ) ) {
				throw new \InvalidArgumentException( "Metode bayar '{$method}' tidak dikenali." );
			}
			if ( $grand_total > 0 && in_array( $method, [ 'transfer', 'qris' ], true ) && $amount !== $grand_total ) {
				throw new \InvalidArgumentException(
					'Pembayaran ' . ( $method === 'qris' ? 'QRIS' : 'transfer' )
					. ' di kasir wajib lunas penuh sebesar Rp ' . number_format( $grand_total, 0, ',', '.' )
					. ' (diterima Rp ' . number_format( $amount, 0, ',', '.' ) . ').'
					. ' Untuk piutang/tempo gunakan metode Kasbon, atau tunai sebagian dengan konfirmasi.'
				);
			}
			// 0.17.11 Gel.4: kasbon POS (nominal 0) tetap DICATAT sebagai
			// baris pembayaran sebesar grand_total — janji bayar, bukan
			// uang masuk (aturan S1: paid_amount/status/jurnal tidak
			// berubah). Tanpa baris ini penjualan kasbon POS tidak bisa
			// dibedakan dari penjualan tempo biasa, dan gerbang surat
			// jalan (DeliveryNoteService: kirim sebelum lunas hanya
			// Kasbon/Mitra) tidak bisa mengenalinya. Batas S6 tetap
			// berlaku di addPayment (nominal kasbon ≤ sisa tagihan).
			if ( $method === 'kasbon' && $grand_total > 0 && $amount >= $grand_total ) {
				// Uang muka menutup total = bukan kasbon (UI POS
				// menolaknya juga) — arahkan ke Tunai agar uang
				// tercatat masuk kas, bukan janji bayar.
				throw new \InvalidArgumentException( 'Uang muka sudah menutup total belanja. Pakai cara bayar Tunai saja supaya uangnya tercatat masuk kas.' );
			}
			if ( $method === 'kasbon' && $grand_total > 0 ) {
				// T5: kasbon langsung Owner pun tunduk batas
				// kredit pelanggan (sisa sesudah uang muka).
				$sale_row = $this->find( $sale_id );
				$this->assertCreditLimit(
					(int) ( $sale_row['customer_id'] ?? 0 ),
					max( 0, $grand_total - max( 0, $amount ) ),
					$sale_id
				);
			}
			if ( $method === 'kasbon' && $amount <= 0 && $grand_total > 0 ) {
				$this->addPayment( $sale_id, array_merge( $payment, [ 'amount' => $grand_total ] ) );
			} elseif ( $method === 'kasbon' && $amount > 0 && $grand_total > 0 ) {
				// B1 (uji staging 18 Des 2026): kasbon ber-uang-muka.
				// Dulu nominal uang muka dikirim sebagai pembayaran
				// 'kasbon' sehingga tercatat janji bayar: paid_amount
				// tetap 0, piutang tetap penuh, uang muka tidak masuk
				// kas. Uang muka adalah uang nyata tunai — catat
				// sebagai pembayaran tunai (paid_amount naik, jurnal
				// Kas masuk, piutang sisa), lalu janji kasbon hanya
				// untuk sisanya (gerbang surat jalan tetap mengenal
				// penjualan ini sebagai kasbon).
				$base_key = self::normalizeIdempotencyKey( $payment['idempotency_key'] ?? null );
				$um_key   = $base_key !== null ? substr( $base_key, 0, 60 ) . '-um' : null;
				$kb_key   = $base_key !== null ? substr( $base_key, 0, 57 ) . '-kasbon' : null;
				$this->addPayment( $sale_id, array_merge( $payment, [
					'method'          => 'tunai',
					'amount'          => $amount,
					'notes'           => trim( (string) ( $payment['notes'] ?? '' ) . ' (Uang muka kasbon)' ),
					'idempotency_key' => $um_key,
				] ) );
				$this->addPayment( $sale_id, array_merge( $payment, [
					'amount'          => $grand_total - $amount,
					'idempotency_key' => $kb_key,
				] ) );
			} elseif ( $amount > 0 && $grand_total > 0 ) {
				// C-14: dokumen Rp0 sudah 'lunas' dari publish() — tidak
				// ada yang dibayar; addPayment dilewati (bila dipanggil
				// akan menolak karena status sudah 'lunas').
				$this->addPayment( $sale_id, $payment );
			}
			Transaction::commit( $this->wpdb );
			return $sale_id;
		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	/**
	 * Gerbang shift POS di server (0.17.11, S2): penjualan POS hanya
	 * sah bila kasir yang login punya shift terbuka di gudang itu dan
	 * shift_id yang dikirim adalah shift terbuka tersebut. Menolak bila:
	 * tidak ada shift terbuka / shift_id tidak cocok (milik kasir lain,
	 * sudah ditutup, atau gudang lain) / shift sudah 'closed' / gudang
	 * shift berbeda. Pesan dalam Bahasa Indonesia.
	 *
	 * @throws \RuntimeException bila shift tidak sah.
	 */
	public function assertOpenShift( int $cashier_user_id, int $warehouse_id, int $shift_id ): void {
		$shifts = $this->shifts ??= new ShiftService( $this->wpdb );
		// SEDANG Tema 5 (0.17.33): baris shift dikunci FOR UPDATE
		// di dalam transaksi checkout (pemanggil checkout() sudah
		// Transaction::begin) — tutup shift bersamaan menunggu
		// sampai checkout commit, atau checkout membaca status
		// 'closed' sesudah tutup commit. Tanpa lock ini penjualan
		// bisa tercatat di shift yang sudah ditutup.
		$open = $shift_id > 0 ? $shifts->lockShiftById( $shift_id ) : null;
		if ( $open === null ) {
			throw new \RuntimeException( 'Tidak ada shift terbuka untuk kasir dan gudang ini. Buka shift dulu sebelum checkout.' );
		}
		if ( (int) ( $open['cashier_user_id'] ?? 0 ) !== $cashier_user_id ) {
			throw new \RuntimeException( 'Shift tidak cocok dengan shift terbuka kasir ini. Buka shift dulu sebelum checkout.' );
		}
		if ( (string) ( $open['status'] ?? '' ) !== 'open' ) {
			throw new \RuntimeException( 'Shift sudah ditutup. Buka shift baru sebelum checkout.' );
		}
		if ( (int) ( $open['warehouse_id'] ?? 0 ) !== $warehouse_id ) {
			throw new \RuntimeException( 'Gudang shift tidak cocok dengan gudang penjualan.' );
		}
	}

	/**
	 * Validasi harga satuan kiriman terhadap harga master produk
	 * (dipindah dari PosFrontend 0.17.13 agar jalur wp-admin memakai
	 * aturan yang sama — T3: dulu harga dari wp-admin bebas).
	 *
	 * Harga master sebuah baris adalah harga tier yang dipilih kasir
	 * (retail/wholesale/project dari master produk). Harga kiriman yang
	 * sama dengan harga tier-nya — atau, untuk payload lama tanpa tier,
	 * sama dengan salah satu dari tiga harga tier — BUKAN override.
	 * Selisih apa pun adalah override harga:
	 *  - tanpa cap EDIT_POS_PRICE → ditolak (InvalidArgumentException);
	 *  - dengan cap → diterima dan dikembalikan sebagai daftar override
	 *    untuk dicatat di audit log oleh pemanggil.
	 *
	 * T6 (0.17.16, audit logika 8 Des 2026): harga master adalah harga
	 * per SATUAN DASAR produk. Bila baris memakai satuan lain (mis.
	 * ikat = 25 batang), harga yang sah adalah harga tier × faktor
	 * konversi satuan itu ke satuan dasar — payload qty 1 ikat dengan
	 * harga per batang (bayar 1, stok berkurang 25) kini terbaca
	 * sebagai override dan ditolak tanpa cap. Satuan tanpa konversi
	 * terdaftar ke satuan dasar ditolak untuk siapa pun (stok tidak
	 * akan bisa dikurangi saat terbit). Produk nonaktif juga ditolak
	 * di sini (dan di validateItems untuk jalur service langsung).
	 *
	 * @param array<int,array<string,mixed>> $items Item mentah dari klien.
	 * @return array<int,array{product_id:int,sku:string,name:string,price_tier:?string,master_price:int,edited_price:int}>
	 * @throws \InvalidArgumentException bila ada override tanpa capability,
	 *         produk nonaktif, atau satuan tanpa konversi.
	 */
	public function validateItemPrices( array $items, bool $can_edit_price ): array {
		$overrides  = [];
		$conversion = null; // dibuat malas, hanya bila ada satuan non-dasar

		foreach ( $items as $item ) {
			$product_id = (int) ( $item['product_id'] ?? 0 );
			$submitted  = (int) ( $item['unit_price'] ?? 0 );
			if ( $product_id <= 0 || $submitted <= 0 ) {
				// Baris cacat dibiarkan ke validasi SaleService.
				continue;
			}

			$product = $this->wpdb->get_row(
				$this->wpdb->prepare(
					"SELECT id, sku, name, base_unit_id, is_active, sell_price_retail, sell_price_wholesale, sell_price_project FROM {$this->wpdb->prefix}sb_products WHERE id = %d",
					$product_id
				),
				ARRAY_A
			);
			if ( ! $product ) {
				continue;
			}
			if ( (int) ( $product['is_active'] ?? 1 ) !== 1 ) {
				throw new \InvalidArgumentException(
					'Produk "' . (string) ( $product['name'] ?? '' ) . '" sudah tidak aktif dan tidak bisa dijual.'
				);
			}

			// Faktor satuan baris ke satuan dasar (1 satuan baris =
			// faktor × satuan dasar). POS normal selalu mengirim
			// satuan dasar → faktor 1, perilaku tidak berubah.
			$unit_id      = (int) ( $item['unit_id'] ?? 0 );
			$base_unit_id = (int) ( $product['base_unit_id'] ?? 0 );
			$factor       = 1.0;
			if ( $unit_id > 0 && $base_unit_id > 0 && $unit_id !== $base_unit_id ) {
				$conversion ??= new UnitConversionService( $this->wpdb );
				try {
					$factor = $conversion->convert( 1, $unit_id, $base_unit_id, $product_id );
				} catch ( \InvalidArgumentException $e ) {
					throw new \InvalidArgumentException(
						'Satuan untuk produk "' . (string) ( $product['name'] ?? '' )
						. '" tidak punya konversi ke satuan dasarnya — daftarkan konversi satuan dulu atau jual dalam satuan dasar.'
					);
				}
			}

			$tiers = [
				'retail'    => (int) round( (int) ( $product['sell_price_retail'] ?? 0 ) * $factor ),
				'wholesale' => (int) round( (int) ( $product['sell_price_wholesale'] ?? 0 ) * $factor ),
				'project'   => (int) round( (int) ( $product['sell_price_project'] ?? 0 ) * $factor ),
			];

			$tier = isset( $item['price_tier'] ) && is_string( $item['price_tier'] ) ? $item['price_tier'] : null;
			if ( $tier !== null && isset( $tiers[ $tier ] ) && $tiers[ $tier ] > 0 ) {
				$master = $tiers[ $tier ];
			} elseif ( in_array( $submitted, array_filter( $tiers ), true ) ) {
				// Payload tanpa tier yang sah: harga cocok dengan salah
				// satu harga master → bukan override.
				continue;
			} else {
				// Rujukan audit/penolakan: harga eceran master.
				$master = $tiers['retail'];
				$tier   = $tier !== null && isset( $tiers[ $tier ] ) ? $tier : null;
			}

			if ( $submitted === $master ) {
				continue;
			}

			if ( ! $can_edit_price ) {
				throw new \InvalidArgumentException(
					'Harga satuan "' . (string) ( $product['name'] ?? '' ) . '" diubah dari harga master Rp '
					. number_format( $master, 0, ',', '.' ) . ' menjadi Rp ' . number_format( $submitted, 0, ',', '.' )
					. '. Hanya Super Admin yang boleh mengedit harga di kasir — transaksi ditolak. '
					. 'Kembalikan harga ke harga master atau minta Super Admin memproses transaksi ini.'
				);
			}

			$overrides[] = [
				'product_id'   => $product_id,
				'sku'          => (string) ( $product['sku'] ?? '' ),
				'name'         => (string) ( $product['name'] ?? '' ),
				'price_tier'   => $tier,
				'master_price' => $master,
				'edited_price' => $submitted,
			];
		}

		return $overrides;
	}

	/**
	 * Catat override harga ke audit log (satu baris per item yang diubah).
	 * Dipanggil setelah penjualan dibuat agar log terikat ke dokumennya.
	 *
	 * @param array<int,array{product_id:int,sku:string,name:string,price_tier:?string,master_price:int,edited_price:int}> $overrides
	 */
	public function recordPriceOverrides( int $sale_id, string $doc_number, array $overrides ): void {
		$audit = new AuditLogger( $this->wpdb );
		foreach ( $overrides as $ov ) {
			$audit->record(
				'price_override',
				'sale',
				(string) $sale_id,
				[
					'product_id' => $ov['product_id'],
					'sku'        => $ov['sku'],
					'name'       => $ov['name'],
					'price_tier' => $ov['price_tier'],
					'unit_price' => $ov['master_price'],
				],
				[
					'product_id' => $ov['product_id'],
					'sku'        => $ov['sku'],
					'name'       => $ov['name'],
					'price_tier' => $ov['price_tier'],
					'unit_price' => $ov['edited_price'],
					'doc_number' => $doc_number,
				]
			);
		}
	}

	// ── Pembayaran ────────────────────────────────────────────────────────────

	/**
	 * Tambah pembayaran ke dokumen. Otomatis tandai 'lunas' jika paid_amount ≥ grand_total.
	 *
	 * Aturan uang nyata vs kasbon (0.17.11, S1/S6): `paid_amount` hanya
	 * berisi uang yang benar-benar diterima. Metode 'kasbon' DICATAT
	 * sebagai baris pembayaran (jejak audit) tapi TIDAK menambah
	 * paid_amount, TIDAK mengubah status, dan TIDAK membuat jurnal —
	 * kasbon adalah janji bayar, bukan uang masuk. Dokumen kasbon penuh
	 * tetap 'terbit' dengan sisa penuh sampai dilunasi uang nyata.
	 * Batas sisa tagihan (sisa = grand_total − paid_amount): transfer/
	 * QRIS/kasbon yang melebihi sisa DITOLAK; tunai dipotong ke sisa
	 * (kelebihan = kembalian, dicatat di catatan pembayaran).
	 *
	 * Idempotensi (C-13): pemanggil boleh menyertakan 'idempotency_key'
	 * (satu token per pengiriman formulir / per percobaan checkout).
	 * Pengiriman ulang dengan kunci yang sama mengembalikan ID pembayaran
	 * yang sudah tercatat, bukan mencatat yang baru — klik ganda tidak
	 * menggandakan pembayaran. Kunci disimpan di kolom idempotency_key
	 * dengan UNIQUE KEY sebagai pengaman terakhir di database; tanpa
	 * kunci, perilaku lama berlaku.
	 *
	 * @param array{method:string, amount:int, reference?:string, notes?:string, idempotency_key?:string, created_by:int} $payment
	 * @throws \InvalidArgumentException jika amount ≤ 0.
	 * @throws \RuntimeException jika status bukan 'terbit'.
	 */
	public function addPayment( int $sale_id, array $payment ): int {
		$amount = (int) ( $payment['amount'] ?? 0 );
		if ( $amount <= 0 ) {
			throw new \InvalidArgumentException( 'Jumlah bayar harus lebih dari nol.' );
		}

		$idem_key = self::normalizeIdempotencyKey( $payment['idempotency_key'] ?? null );

		$allowed_methods = [ 'tunai', 'transfer', 'qris', 'kasbon' ];
		$method = $payment['method'] ?? 'tunai';
		if ( ! in_array( $method, $allowed_methods, true ) ) {
			throw new \InvalidArgumentException( "Metode bayar '{$method}' tidak dikenali." );
		}

		Transaction::begin( $this->wpdb );
		try {
			$sale = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->t_sales} WHERE id = %d FOR UPDATE", $sale_id ),
				ARRAY_A
			);
			if ( ! $sale ) {
				throw new \RuntimeException( "Dokumen ID {$sale_id} tidak ditemukan." );
			}

			// C-13: replay dicek SEBELUM cek status — pembayaran pertama
			// bisa saja sudah membuat dokumen 'lunas', dan pengiriman ulang
			// dengan kunci yang sama tetap harus mengembalikan pembayaran
			// lama, bukan ditolak karena status sudah berubah.
			if ( $idem_key !== null ) {
				$existing = $this->findByIdempotencyKey( $sale_id, $idem_key );
				if ( $existing !== null ) {
					// Replay: tidak ada tulisan baru, tidak ada bump.
					Transaction::commit( $this->wpdb );
					return (int) $existing['id'];
				}
			}

			if ( $sale['status'] !== 'terbit' ) {
				throw new \RuntimeException( "Pembayaran hanya bisa ditambahkan ke dokumen berstatus 'terbit'. Status: {$sale['status']}." );
			}
			// Pembayaran kasbon tidak berjurnal — guard periode
			// eksplisit untuk tanggal pembayaran hari ini (0.17.18).
			if ( $this->journal !== null ) {
				$this->journal->assertPeriodOpen( substr( (string) SbTime::now(), 0, 10 ) );
			}

			// 0.17.11 (S1, S6): sisa tagihan = grand_total − paid_amount.
			// Transfer/QRIS/kasbon yang melebihi sisa DITOLAK; tunai
			// dipotong ke sisa (kelebihan = kembalian). Cek di dalam
			// transaksi setelah kunci baris (FOR UPDATE) agar dua
			// pembayaran bersamaan tidak sama-sama lolos.
			$sisa = (int) $sale['grand_total'] - (int) $sale['paid_amount'];
			$applied = $amount;
			if ( $method === 'tunai' ) {
				$applied = min( $amount, $sisa );
				if ( $applied <= 0 ) {
					throw new \InvalidArgumentException( 'Dokumen ini sudah tidak punya sisa tagihan.' );
				}
			} elseif ( $amount > $sisa ) {
				throw new \InvalidArgumentException( 'Jumlah bayar (Rp ' . number_format( $amount, 0, ',', '.' ) . ') melebihi sisa tagihan (Rp ' . number_format( $sisa, 0, ',', '.' ) . ').' );
			}

			// Tunai berlebih: kelebihan dicatat sebagai kembalian di
			// catatan baris pembayaran (dulu hanya dihitung di POS).
			$notes = $payment['notes'] ?? null;
			if ( $method === 'tunai' && $amount > $applied ) {
				$kembali = $amount - $applied;
				$notes = trim( (string) $notes . ' (Diterima: Rp ' . number_format( $amount, 0, ',', '.' ) . ', Kembali: Rp ' . number_format( $kembali, 0, ',', '.' ) . ')' );
			}

			$payment_date = SbTime::now();
			$ok = $this->wpdb->insert( $this->t_payments, [
				'sale_id'      => $sale_id,
				'payment_date' => $payment_date,
				'method'       => $method,
				'amount'       => $applied,
				'reference'    => $payment['reference'] ?? null,
				'idempotency_key' => $idem_key,
				'notes'        => $notes,
				'created_by'   => (int) $payment['created_by'],
			] );
			if ( $ok === false ) {
				// C-13: pengaman terakhir — bila dua pengiriman bersamaan
				// sama-sama lolos cek di atas, UNIQUE KEY menolak yang kedua.
				// Kembalikan pembayaran pertama, bukan error.
				if ( $idem_key !== null && stripos( (string) $this->wpdb->last_error, 'Duplicate' ) !== false ) {
					$existing = $this->findByIdempotencyKey( $sale_id, $idem_key );
					if ( $existing !== null ) {
						Transaction::commit( $this->wpdb );
						return (int) $existing['id'];
					}
				}
				throw SafeError::dbException( $this->wpdb, 'Gagal mencatat pembayaran.' );
			}
			$payment_id = (int) $this->wpdb->insert_id;

			// 0.17.11 (S1): kasbon hanya jejak audit — paid_amount dan
			// status TIDAK berubah, tanpa jurnal. Dokumen tetap 'terbit'
			// dengan sisa penuh sampai ada uang nyata yang masuk.
			if ( $method === 'kasbon' ) {
				// 0.17.91 (gabungan): kasbon hanya jejak janji bayar
				// — TIDAK mengeluarkan stok/surat jalan, walau
				// menutup seluruh sisa. Barang keluar hanya sesudah
				// uang nyata masuk dan melunasi penjualan di kasir.
				ChangeLog::note( 'sales', 'Kasbon ' . MoneyFormat::rupiah( $applied ) . " dicatat untuk penjualan {$sale['doc_number']} — piutang tetap ditagih." );
				DataVersion::bump( 'sales' );
				Transaction::commit( $this->wpdb );
				return $payment_id;
			}

			$new_paid = (int) $sale['paid_amount'] + $applied;
			$new_status = $new_paid >= (int) $sale['grand_total'] ? 'lunas' : 'terbit';
			WriteGuard::mustAffect(
				$this->wpdb->update( $this->t_sales, [
					'paid_amount' => $new_paid,
					'status'      => $new_status,
				], [ 'id' => $sale_id ] ),
				$this->wpdb,
				'Gagal memperbarui jumlah terbayar penjualan'
			);

			// 0.17.89: bukti terima uang resmi bernomor (BB-SB/...)
			// diterbitkan tepat saat pembayaran ini melunasi
			// penjualan. Kasbon bukan uang masuk dan tidak pernah
			// mendapat nomor bukti; pembayaran sebagian juga tidak
			// (pelunasan hanya satu nomor, di pembayaran terakhir).
			if ( $new_status === 'lunas' && $method !== 'kasbon' ) {
				$receipt_number = $this->numbering->generate( 'bukti_bayar' );
				WriteGuard::mustAffect(
					$this->wpdb->update( $this->t_payments, [
						'receipt_number' => $receipt_number,
					], [ 'id' => $payment_id ] ),
					$this->wpdb,
					'Gagal mencatat nomor bukti bayar'
				);
			}

			// Jurnal otomatis: kas/bank masuk, piutang berkurang.
			// Pemetaan metode → akun: 'tunai' → 1101 Kas; 'transfer' dan
			// 'qris' → 1102 Bank (penyelesaian QRIS masuk rekening).
			// Metode 'kasbon' TIDAK membuat jurnal — tidak ada kas masuk;
			// piutang tetap tercatat dari jurnal publish. Kegagalan jurnal
			// sengaja dibiarkan meledak — pembayaran ikut rollback. Jalur
			// replay C-13 di atas sudah return lebih awal, jadi tidak
			// sampai ke sini dan tidak membuat jurnal ganda.
			if ( $this->journal !== null && $method !== 'kasbon' ) {
				$this->journal->post(
					'sale_payment',
					$payment_id,
					substr( $payment_date, 0, 10 ),
					[
						[ 'account_code' => $method === 'tunai' ? '1101' : '1102', 'debit' => $applied, 'credit' => 0 ],
						[ 'account_code' => '1103', 'debit' => 0, 'credit' => $applied ],
					],
					'Pembayaran penjualan ' . $sale['doc_number'],
					(int) $payment['created_by']
				);
			}

			// 0.17.89: lunas = stok keluar + surat jalan otomatis
			// terbit, dalam transaksi yang sama. Gagal keluar
			// stok (mis. saldo berubah manual) membatalkan
			// pembayaran ini juga — uang tidak tercatat untuk
			// barang yang tidak bisa keluar.
			if ( $new_status === 'lunas' ) {
				$this->releaseStock( $sale_id, (int) $payment['created_by'] );
			}

			ChangeLog::note( 'sales', 'Pembayaran ' . MoneyFormat::rupiah( $applied ) . " diterima untuk penjualan {$sale['doc_number']}" . ( $new_status === 'lunas' ? ' — penjualan LUNAS, stok keluar, kasir cetak nota/invoice + surat jalan.' : '.' ) );
			DataVersion::bump( 'sales' );
			Transaction::commit( $this->wpdb );
			return $payment_id;

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	// ── Pembatalan ────────────────────────────────────────────────────────────

	/**
	 * Batalkan dokumen. Membalik mutasi stok. Alasan wajib diisi.
	 * Surat jalan aktif penjualan ini ikut batal dengan alasan yang
	 * sama (0.17.11 Gel.4, S8).
	 *
	 * Otorisasi (0.17.13, K4): kasir hanya boleh void penjualannya
	 * sendiri. Void penjualan kasir lain butuh $can_void_others —
	 * pemanggil mengisinya dari capability sb_void_transaction
	 * (Owner/Admin).
	 *
	 * @throws \InvalidArgumentException jika alasan kosong.
	 * @throws \RuntimeException jika status sudah 'batal', 'lunas', atau
	 *         'diretur', penjualan sudah punya nota retur selesai
	 *         (retur sebagian — K2 audit 8 Des 2026), atau void milik
	 *         kasir lain tanpa hak.
	 */
	public function void( int $sale_id, string $reason, int $voided_by, bool $can_void_others = false ): void {
		if ( trim( $reason ) === '' ) {
			throw new \InvalidArgumentException( 'Alasan pembatalan wajib diisi.' );
		}

		Transaction::begin( $this->wpdb );
		try {
			$sale = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->t_sales} WHERE id = %d FOR UPDATE", $sale_id ),
				ARRAY_A
			);
			if ( ! $sale ) {
				throw new \RuntimeException( "Dokumen ID {$sale_id} tidak ditemukan." );
			}
			// T2 audit 25 Des 2026 (0.17.95): milik sendiri = pembuat
			// ATAU kasir tercatat dokumen. Handler hanya boleh
			// mengisi $can_void_others untuk Owner/Ramdan
			// (sb_manage_cost_price) / Administrator — kasir yang
			// memegang sb_void_transaction TIDAK otomatis boleh
			// void penjualan orang lain.
			$is_own_sale = $voided_by > 0 && (
				$voided_by === (int) $sale['cashier_user_id']
				|| $voided_by === (int) ( $sale['created_by'] ?? 0 )
			);
			if ( ! $can_void_others && ! $is_own_sale ) {
				throw new \RuntimeException( 'Penjualan ini milik orang lain — hanya pembuatnya atau Ramdan (Owner) yang bisa membatalkannya.' );
			}
			if ( $sale['status'] === 'batal' ) {
				throw new \RuntimeException( 'Dokumen sudah dibatalkan sebelumnya.' );
			}
			if ( $sale['status'] === 'lunas' ) {
				throw new \RuntimeException( 'Dokumen lunas tidak bisa dibatalkan langsung. Buat nota retur.' );
			}
			// 0.17.11 Gel.3 (S10): penjualan yang sudah diretur penuh
			// tidak bisa di-void — koreksinya adalah membatalkan retur
			// itu sendiri (SaleReturnService::void), bukan void penjualan.
			if ( $sale['status'] === 'diretur' ) {
				throw new \RuntimeException( 'Dokumen sudah diretur penuh. Batalkan nota retur-nya bila retur ini salah.' );
			}
			// K2 (audit 8 Des 2026): penjualan 'terbit' yang sudah punya
			// retur SEBAGIAN juga tidak bisa di-void. Void membalik stok
			// SELURUH qty dan jurnal penjualan+HPP PENUH, padahal retur
			// sudah mengembalikan sebagian stok dan jurnal retur tetap
			// berdiri — stok jadi berlebih dan pendapatan negatif.
			// Koreksinya: retur sisa barangnya, atau batalkan nota
			// retur dulu (SaleReturnService::void) baru void penjualan.
			$completed_returns = (int) $this->wpdb->get_var(
				$this->wpdb->prepare(
					"SELECT COUNT(*) FROM {$this->wpdb->prefix}sb_sale_returns WHERE sale_id = %d AND status = 'selesai'",
					$sale_id
				)
			);
			if ( $completed_returns > 0 ) {
				throw new \RuntimeException( 'Dokumen sudah punya nota retur selesai (retur sebagian) sehingga tidak bisa dibatalkan langsung. Retur sisa barangnya, atau batalkan nota retur-nya dulu bila retur itu salah.' );
			}

			$was_terbit = $sale['status'] === 'terbit';
			// Void dokumen terbit membalik stok/jurnal bertanggal hari
			// ini — ditolak bila hari ini sudah masuk periode tertutup,
			// termasuk dokumen Rp0 tanpa jurnal (0.17.18). Void draft
			// tidak menyentuh stok/jurnal dan tetap boleh.
			if ( $was_terbit && $this->journal !== null ) {
				$this->journal->assertPeriodOpen( substr( (string) SbTime::now(), 0, 10 ) );
			}

			// Balik stok hanya bila stok sudah benar-benar keluar.
			// Void antrean kasir (stock_pending=1, belum lunas)
			// tidak mengembalikan stok yang belum pernah keluar —
			// reservasi antreannya cukup hilang bersama dokumen.
			if ( $was_terbit && empty( $sale['stock_pending'] ) ) {
				$items = $this->getItems( $sale_id );
				// T-13 (0.17.25): kunci kanonis sebelum balik stok.
				$this->stock->lockBalancesCanonical( array_map(
					static fn( $item ) => [ (int) $item['product_id'], (int) $sale['warehouse_id'] ],
					$items
				) );
				foreach ( $items as $item ) {
					$this->stock->add_stock(
						(int) $item['product_id'],
						(int) $sale['warehouse_id'],
						(float) $item['qty'],
						'void_reversal',
						$sale['doc_number'] . '/VOID',
						(int) $item['unit_id'],
						0,
						'Pembatalan: ' . $reason,
						$voided_by
					);
				}
			}

			WriteGuard::mustAffect(
				$this->wpdb->update( $this->t_sales, [
					'status'      => 'batal',
					'void_reason' => $reason,
				], [ 'id' => $sale_id, 'status' => (string) $sale['status'] ] ),
				$this->wpdb,
				'Gagal membatalkan penjualan — status dokumen tidak berubah'
			);

			// 0.17.11 Gel.4 (S8, keputusan user butir 7): surat jalan
			// AKTIF penjualan ini ikut batal dengan alasan yang sama —
			// SJ adalah dokumen pengiriman atas penjualan ini, dan
			// penjualan yang batal tidak boleh punya SJ aktif yang
			// masih bisa dicetak sebagai dokumen sah. Transaksi
			// bersarang aman (Transaction menghitung kedalaman, pola
			// checkout): gagal di sini membatalkan void penjualan.
			// SJ yang sudah void sebelumnya tidak disentuh; retur
			// penuh ('diretur') TIDAK ikut membatalkan SJ — pengiriman
			// itu benar terjadi, retur adalah koreksi tersendiri
			// (lihat PROGRESS.md Gel.4).
			$notes = new DeliveryNoteService( $this->wpdb, $this->numbering );
			foreach ( $notes->listActiveBySale( $sale_id ) as $active_note ) {
				$notes->void( (int) $active_note['id'], $reason, $voided_by );
			}

			// Jurnal pembalik: hanya dokumen yang sempat 'terbit' yang
			// punya jurnal (draft tidak pernah diposting). Balik jurnal
			// penjualan dan jurnal setiap pembayaran dokumen ini.
			// Kegagalan reversal sengaja dibiarkan meledak — pembatalan
			// ikut rollback.
			if ( $this->journal !== null && $was_terbit ) {
				$reversal_date = substr( SbTime::now(), 0, 10 );
				$sale_journal = $this->journal->findByRef( 'sale', $sale_id );
				if ( $sale_journal !== null ) {
					$this->journal->reverse( (int) $sale_journal['id'], $reversal_date, 'Pembatalan penjualan ' . $sale['doc_number'], $voided_by );
				}
				// 0.17.11 Gel.2 (S4): jurnal HPP ikut dibalik — bila tidak,
				// beban pokok dan persediaan tetap salah setelah void.
				$cogs_journal = $this->journal->findByRef( 'sale_cogs', $sale_id );
				if ( $cogs_journal !== null ) {
					$this->journal->reverse( (int) $cogs_journal['id'], $reversal_date, 'Pembatalan harga pokok penjualan ' . $sale['doc_number'], $voided_by );
				}
				foreach ( $this->getPayments( $sale_id ) as $payment_row ) {
					$pay_journal = $this->journal->findByRef( 'sale_payment', (int) $payment_row['id'] );
					if ( $pay_journal !== null ) {
						$this->journal->reverse( (int) $pay_journal['id'], $reversal_date, 'Pembatalan pembayaran penjualan ' . $sale['doc_number'], $voided_by );
					}
				}
			}

			// T2 (0.17.95): void wajib jejak audit permanen di
			// service (semua jalur), bukan hanya ChangeLog 100
			// peristiwa terakhir / audit handler wp-admin.
			( new AuditLogger( $this->wpdb ) )->record(
				'sale_void',
				'sale',
				(string) $sale_id,
				[ 'status' => (string) $sale['status'] ],
				[
					'voided_by'       => $voided_by,
					'can_void_others' => $can_void_others,
					'doc_number'      => (string) $sale['doc_number'],
					'grand_total'     => (int) $sale['grand_total'],
					'reason'          => $reason,
				]
			);
			ChangeLog::note( 'sales', "Penjualan {$sale['doc_number']} dibatalkan — alasan: {$reason}." );
			DataVersion::bump( 'sales' );
			Transaction::commit( $this->wpdb );

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	// ── Baca ─────────────────────────────────────────────────────────────────

	public function find( int $sale_id ): ?array {
		return $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_sales} WHERE id = %d", $sale_id ),
			ARRAY_A
		) ?: null;
	}

	public function getItems( int $sale_id ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT i.*, p.name AS product_name, p.sku AS product_sku, p.thickness_mm AS product_thickness_mm, u.name AS unit_name
				 FROM {$this->t_items} i
				 LEFT JOIN {$this->wpdb->prefix}sb_products p ON p.id = i.product_id
				 LEFT JOIN {$this->wpdb->prefix}sb_units u ON u.id = i.unit_id
				 WHERE i.sale_id = %d",
				$sale_id
			),
			ARRAY_A
		);
	}

	public function getPayments( int $sale_id ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_payments} WHERE sale_id = %d ORDER BY payment_date ASC", $sale_id ),
			ARRAY_A
		);
	}

	/** Satu baris pembayaran (dipakai cetak bukti bayar). */
	public function findPayment( int $payment_id ): ?array {
		return $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_payments} WHERE id = %d", $payment_id ),
			ARRAY_A
		) ?: null;
	}

	/**
	 * 0.17.89: bukti bayar resmi satu penjualan — baris pembayaran
	 * yang melunasi (punya receipt_number). Null bila belum lunas.
	 */
	public function receiptForSale( int $sale_id ): ?array {
		foreach ( $this->getPayments( $sale_id ) as $payment ) {
			if ( ! empty( $payment['receipt_number'] ) ) {
				return $payment;
			}
		}
		return null;
	}

	/**
	 * Cari dokumen penjualan berdasarkan kunci idempotensi checkout
	 * (K5, 0.17.15). Mengembalikan null bila kunci kosong/tidak
	 * pernah tercatat.
	 */
	public function findByCheckoutKey( ?string $key ): ?array {
		$key = self::normalizeIdempotencyKey( $key );
		if ( $key === null ) {
			return null;
		}
		return $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_sales} WHERE checkout_idempotency_key = %s", $key ),
			ARRAY_A
		) ?: null;
	}

	/**
	 * Cari pembayaran atas dokumen ini berdasarkan kunci idempotensi.
	 * Dipakai C-13 (pengiriman ulang) dan handler admin (hindari audit
	 * ganda). Mengembalikan null bila kunci tidak pernah tercatat.
	 */
	public function findByIdempotencyKey( int $sale_id, string $key ): ?array {
		$key = self::normalizeIdempotencyKey( $key );
		if ( $key === null ) {
			return null;
		}
		foreach ( $this->getPayments( $sale_id ) as $row ) {
			if ( ( $row['idempotency_key'] ?? null ) === $key ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Normalisasi kunci idempotensi: kosong → null (tanpa kunci, perilaku
	 * lama); maks. 64 karakter [A-Za-z0-9_-]; selain itu ditolak.
	 */
	public static function normalizeIdempotencyKey( $key ): ?string {
		if ( $key === null ) {
			return null;
		}
		$key = trim( (string) $key );
		if ( $key === '' ) {
			return null;
		}
		if ( strlen( $key ) > 64 || ! preg_match( '/^[A-Za-z0-9_-]+$/', $key ) ) {
			throw new \InvalidArgumentException( 'Kunci idempotensi tidak valid (maks. 64 karakter, huruf/angka/-/_).' );
		}
		return $key;
	}

	// ── Helper Privat ─────────────────────────────────────────────────────────

	private function validateHeader( array $data ): void {
		if ( ! in_array( $data['invoice_type'] ?? '', [ 'resmi', 'non_resmi' ], true ) ) {
			throw new \InvalidArgumentException( "Jenis invoice harus 'resmi' atau 'non_resmi'." );
		}
		if ( empty( $data['sale_date'] ) ) {
			throw new \InvalidArgumentException( 'Tanggal penjualan wajib diisi.' );
		}
		if ( empty( $data['warehouse_id'] ) ) {
			throw new \InvalidArgumentException( 'Gudang wajib dipilih.' );
		}
		// SEDANG Tema 5 (0.17.33): penjualan baru hanya di gudang
		// yang ada + aktif (draft lama di gudang yang kini nonaktif
		// juga tertahan di deduct_stock saat publish).
		\SagaraBaja\Core\Helpers\WarehouseGuard::assertWarehouse( $this->wpdb, (int) $data['warehouse_id'] );
		if ( empty( $data['cashier_user_id'] ) ) {
			throw new \InvalidArgumentException( 'Kasir wajib diisi.' );
		}
		// 0.17.0 (instruksi user): TIDAK ADA penjualan umum. Setiap
		// penjualan baru wajib terikat ke pelanggan terdaftar yang aktif
		// (nama + alamat + telepon lengkap lewat master/daftar cepat).
		// Penjualan historis tanpa pelanggan tidak disentuh — validasi
		// ini hanya berlaku di jalur pembuatan dokumen baru.
		$customer_id = (int) ( $data['customer_id'] ?? 0 );
		if ( $customer_id <= 0 ) {
			throw new \InvalidArgumentException( 'Pilih atau daftarkan pelanggan dulu — penjualan umum tidak tersedia.' );
		}
		$customer = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT id, is_active FROM {$this->t_customers} WHERE id = %d", $customer_id ),
			ARRAY_A
		);
		if ( ! $customer || (int) ( $customer['is_active'] ?? 1 ) !== 1 ) {
			throw new \InvalidArgumentException( 'Pelanggan tidak ditemukan atau sudah nonaktif — pilih atau daftarkan pelanggan dulu.' );
		}
	}

	private function validateItems( array $raw ): array {
		if ( count( $raw ) === 0 ) {
			throw new \InvalidArgumentException( 'Dokumen penjualan harus memiliki minimal 1 baris barang.' );
		}
		$clean = [];
		$products = []; // cache lookup produk per panggilan
		foreach ( $raw as $i => $row ) {
			$line = $i + 1;
			if ( empty( $row['product_id'] ) ) {
				throw new \InvalidArgumentException( "Baris {$line}: produk wajib dipilih." );
			}
			// T6 (0.17.16, audit logika 8 Des 2026): produk harus
			// ada dan AKTIF. Daftar POS memang hanya menampilkan
			// produk aktif, tapi payload rakitan / jalur wp-admin /
			// pemanggil service langsung dulu bisa menjual produk
			// nonaktif (atau ID karangan) tanpa penolakan.
			$product_id = (int) $row['product_id'];
			if ( ! array_key_exists( $product_id, $products ) ) {
				$products[ $product_id ] = $this->wpdb->get_row(
					$this->wpdb->prepare(
						"SELECT id, name, is_active, base_unit_id FROM {$this->wpdb->prefix}sb_products WHERE id = %d",
						$product_id
					),
					ARRAY_A
				);
			}
			$product = $products[ $product_id ];
			if ( ! $product ) {
				throw new \InvalidArgumentException( "Baris {$line}: produk ID {$product_id} tidak ditemukan." );
			}
			if ( (int) ( $product['is_active'] ?? 1 ) !== 1 ) {
				throw new \InvalidArgumentException(
					"Baris {$line}: produk \"" . (string) ( $product['name'] ?? '' ) . '" sudah tidak aktif dan tidak bisa dijual.'
				);
			}
			if ( empty( $row['unit_id'] ) ) {
				throw new \InvalidArgumentException( "Baris {$line}: satuan wajib dipilih." );
			}
			$qty = (float) ( $row['qty'] ?? 0 );
			if ( $qty <= 0 ) {
				throw new \InvalidArgumentException( "Baris {$line}: kuantitas harus lebih dari nol." );
			}
			$price = (int) ( $row['unit_price'] ?? 0 );
			if ( $price <= 0 ) {
				throw new \InvalidArgumentException( "Baris {$line}: harga satuan harus lebih dari nol." );
			}
			// C-14: diskon baris tertahan di nilai baris (qty × harga) dan
			// tidak boleh negatif — total baris mentok di 0, tidak pernah
			// negatif dan tidak pernah menggelembungkan total.
			// SEDANG Tema 8 (0.17.36): qty DECIMAL × harga dihitung
			// integer berskala, bukan float biner.
			$gross      = Decimal::qtyTimesMoney( $row['qty'] ?? 0, $price );
			$disc       = max( 0, min( (int) ( $row['discount_amount'] ?? 0 ), $gross ) );
			$line_total = $gross - $disc;
			$clean[] = [
				'product_id'      => (int) $row['product_id'],
				'unit_id'         => (int) $row['unit_id'],
				'qty'             => $qty,
				'unit_price'      => $price,
				'discount_amount' => $disc,
				'line_total'      => $line_total,
			];
		}
		return $clean;
	}

	private function calcSubtotal( array $items ): int {
		return array_sum( array_column( $items, 'line_total' ) );
	}

	/**
	 * Diskon pelanggan khusus (0.17.2): persentase dari subtotal bila
	 * pelanggan aktif berjenis khusus dengan discount_pct > 0; selain
	 * itu 0. Pelanggan nonaktif/tidak ditemukan → 0 (validasi header
	 * sudah menolak pelanggan nonaktif untuk penjualan baru; ini hanya
	 * pengaman agar tidak ada diskon dari data yang tidak sah).
	 */
	private function specialDiscountFor( int $customer_id, int $subtotal ): int {
		if ( $customer_id <= 0 || $subtotal <= 0 ) {
			return 0;
		}
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT is_special, discount_pct FROM {$this->t_customers} WHERE id = %d",
				$customer_id
			),
			ARRAY_A
		);
		if ( ! $row || (int) ( $row['is_special'] ?? 0 ) !== 1 ) {
			return 0;
		}
		if ( Decimal::toScaled( $row['discount_pct'] ?? 0 ) <= 0 ) {
			return 0;
		}
		// SEDANG Tema 8 (0.17.36): persen DECIMAL dihitung berskala.
		return Decimal::percentOf( $subtotal, $row['discount_pct'] ?? 0 );
	}

	private function insertItems( int $sale_id, array $items ): void {
		foreach ( $items as $item ) {
			$ok = $this->wpdb->insert( $this->t_items, array_merge( [ 'sale_id' => $sale_id ], $item ) );
			if ( $ok === false ) {
				throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan baris barang.' );
			}
		}
	}
}
