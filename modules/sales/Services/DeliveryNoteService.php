<?php
namespace SagaraBaja\Modules\Sales\Services;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;

use SagaraBaja\Core\Database\IdempotencyRegistry;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Inventory\Repositories\VehicleRepository;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * DeliveryNoteService
 *
 * Mengelola surat jalan (dokumen pengiriman) atas penjualan:
 *   buat dari penjualan terbit → cetak → void bila batal kirim
 *
 * Invariant yang dijaga:
 * 1. Surat jalan hanya terbit atas penjualan yang SUDAH LUNAS
 *    (status 'lunas' di sb_sales). Draft, 'terbit' yang belum
 *    lunas, dan dokumen batal ditolak — barang tidak keluar
 *    sebelum kasir menerima uang penuh.
 * 2. (0.17.91, gabungan) Pengecualian kirim-sebelum-lunas
 *    DIHAPUS: kasbon tercatat dan batas kredit pelanggan/Mitra
 *    tidak lagi membuka pengiriman. Kasbon adalah janji bayar,
 *    bukan uang masuk. Surat jalan otomatis dibuat
 *    SaleService::releaseStock sesudah lunas; SJ manual kasir
 *    juga hanya atas penjualan lunas.
 * 3. (0.17.11 Gel.4) Pengiriman sebagian: satu penjualan boleh
 *    punya BANYAK surat jalan aktif (status 'issued') — tiap SJ
 *    memuat sebagian item/qty penjualan di sb_delivery_note_items
 *    (Migration_026). Qty terkirim kumulatif per baris penjualan
 *    (hanya SJ 'issued' yang dihitung — SJ void tidak mengurangi
 *    sisa) tidak boleh melebihi qty terjual. Baris penjualan
 *    dikunci FOR UPDATE selama pembuatan agar dua pembuatan
 *    bersamaan tidak sama-sama lolos. Tanpa 'items', SJ memuat
 *    seluruh isi penjualan (perilaku lama, untuk SJ lama dan
 *    pemanggil lama).
 * 4. Nomor memakai sequence sendiri 'delivery_note' (SJ-SB/) lewat
 *    NumberingService di dalam transaksi (SOUL 4.4).
 * 5. Void mengubah status + alasan, baris TIDAK pernah dihapus
 *    (pola void SaleService). Alasan wajib diisi.
 * 6. (0.17.89/0.17.91) Stok keluar saat kasir menerima lunas
 *    (SaleService::releaseStock), dan surat jalan otomatis
 *    penjualan Marketing terbit pada saat yang sama untuk
 *    dicetak kasir.
 * 7. Pembuatan dan pembatalan tercatat di audit log.
 * 8. (0.17.15, T5 audit logika 8 Des 2026) Qty yang boleh dikirim
 *    adalah sisa BERSIH per baris: terjual − sudah terkirim SJ
 *    aktif − sudah diretur (retur 'selesai'). Barang yang sudah
 *    diretur (dan di-refund) tidak bisa dikirim lagi lewat SJ.
 *    Retur atas barang yang sudah terkirim tetap boleh dicatat di
 *    SaleReturnService; yang dijaga di sini adalah SJ berikutnya
 *    tidak melebihi sisa bersih itu.
 * 9. (Kelompok B audit retur, T5) Barang PENGGANTI retur tukar
 *    'selesai' adalah hak kirim tersendiri: SJ pengganti bisa
 *    terbit walau sisa barang asal 0 (mis. SJ asal sudah terbit
 *    penuh sebelum retur). Baris pengganti di SJ memakai
 *    sale_item_id 0 (bukan baris penjualan asal) dengan
 *    product_id/unit_id pengganti; qty pengganti terkirim
 *    kumulatif SJ aktif tidak boleh melebihi qty pengganti
 *    retur tukar selesai. Cetak ulang SJ aktif menampilkan qty
 *    bersih sesudah retur (printItems), SJ void tetap arsip apa
 *    adanya bercap DIBATALKAN.
 */
class DeliveryNoteService {

	private \wpdb $wpdb;
	private NumberingService $numbering;

	private string $t_notes;
	private string $t_note_items;
	private string $t_sales;
	private string $t_sale_items;
	private string $t_payments;
	private string $t_customers;

	public function __construct( \wpdb $wpdb, NumberingService $numbering ) {
		$this->wpdb         = $wpdb;
		$this->numbering    = $numbering;
		$this->t_notes      = $wpdb->prefix . 'sb_delivery_notes';
		$this->t_note_items = $wpdb->prefix . 'sb_delivery_note_items';
		$this->t_sales      = $wpdb->prefix . 'sb_sales';
		$this->t_sale_items = $wpdb->prefix . 'sb_sale_items';
		$this->t_payments   = $wpdb->prefix . 'sb_payments';
		$this->t_customers  = $wpdb->prefix . 'sb_customers';
	}

	// ── Buat Surat Jalan ─────────────────────────────────────────────────────

	/**
	 * Terbitkan surat jalan untuk satu penjualan.
	 *
	 * @param array{vehicle_no?:string, driver_name?:string, vehicle_id?:int, driver_employee_id?:int, notes?:string, recipient_name?:string, recipient_address?:string, recipient_phone?:string, items?:array<array{sale_item_id:int, qty:float}>} $data
	 *        recipient_* adalah penerima di lokasi antar (0.16.1) —
	 *        diisi awal dari data pelanggan oleh form, dapat diubah;
	 *        kosong berarti renderer cetak memakai fallback pelanggan.
	 *        vehicle_id / driver_employee_id (0.17.3) adalah referensi
	 *        ke master kendaraan / karyawan driver; teks vehicle_no /
	 *        driver_name disimpan sebagai snapshot agar cetakan dan
	 *        riwayat tetap terbaca — isi keduanya lewat
	 *        resolveTransport() sebelum memanggil create().
	 *        items (0.17.11 Gel.4): baris yang dikirim SJ ini; kosong
	 *        (tidak diisi) berarti seluruh isi penjualan.
	 * @return array Baris surat jalan yang baru dibuat.
	 * @throws \RuntimeException jika penjualan tidak ada, belum
	 *                           lunas, atau qty kumulatif melebihi
	 *                           sisa bersih.
	 *
	 * 0.17.89 (keputusan user 25 Des 2026 — meja kasir baru):
	 * surat jalan DITAHAN sampai penjualan lunas penuh. Tidak ada
	 * lagi pengecualian kirim-sebelum-lunas (kasbon tercatat /
	 * batas kredit Mitra): kasbon adalah janji bayar, bukan uang
	 * masuk, dan barang baru keluar sesudah kasir menerima uang.
	 * Surat jalan diterbitkan kasir dari meja kasir (/kasir/),
	 * bukan otomatis bersama invoice.
	 */
	public function create( int $sale_id, array $data, int $created_by ): array {
		// T-10 (0.17.26): token per tampilan form — submit dobel
		// mengembalikan surat jalan asal, bukan menerbitkan SJ
		// kedua untuk pengiriman yang sama.
		$idem_key = IdempotencyRegistry::normalizeKey( $data['idempotency_key'] ?? null );
		Transaction::begin( $this->wpdb );
		try {
			$registry = new IdempotencyRegistry( $this->wpdb );
			if ( $idem_key !== null ) {
				$existing_id = $registry->claim( 'delivery_note:' . $sale_id, $idem_key, $created_by );
				if ( $existing_id !== null ) {
					$existing = $this->find( $existing_id );
					if ( $existing !== null ) {
						Transaction::commit( $this->wpdb );
						return $existing;
					}
				}
			}

			$sale = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->t_sales} WHERE id = %d FOR UPDATE", $sale_id ),
				ARRAY_A
			);
			if ( ! $sale ) {
				throw new \RuntimeException( "Dokumen penjualan ID {$sale_id} tidak ditemukan." );
			}
			if ( ! in_array( $sale['status'], [ 'lunas' ], true ) ) {
				throw new \RuntimeException( "Surat jalan ditahan sampai penjualan {$sale['doc_number']} lunas. Status penjualan saat ini: {$sale['status']}." );
			// 0.17.91 (gabungan): surat jalan hanya sesudah lunas
			// penuh di kasir — pengecualian kirim-sebelum-lunas
			// (kasbon/batas kredit Mitra) dihapus. Surat jalan
			// otomatis dibuat SaleService::releaseStock sesudah
			// lunas; SJ manual kasir juga hanya atas penjualan lunas.
			}
			// 0.17.91: SJ manual hanya atas penjualan lunas —
			// stoknya sudah keluar di addPayment saat lunas, jadi
			// tidak ada pelepasan stok kedua di sini.

			$sale_items = [];
			foreach ( $this->getSaleItems( $sale_id ) as $row ) {
				$sale_items[ (int) $row['id'] ] = $row;
			}
			$lines = $this->resolveLines( $data, $sale_items, $sale );

			// 0.17.5: validasi ulang referensi (port dari implementasi
			// alternatif Fase C) — tolak karyawan bukan Driver /
			// nonaktif dan kendaraan nonaktif / tidak ada, walau
			// pemanggil tidak lewat resolveTransport().
			$transport = self::validateTransportRefs( $data, new VehicleRepository( $this->wpdb ), new EmployeeRepository( $this->wpdb ) );

			$doc_no    = $this->numbering->generate( 'delivery_note' );
			$issued_at = SbTime::now();

			$ok = $this->wpdb->insert( $this->t_notes, [
				'doc_number'         => $doc_no,
				'sale_id'            => $sale_id,
				'issued_at'          => $issued_at,
				'vehicle_no'         => $transport['vehicle_no'],
				'driver_name'        => $transport['driver_name'],
				'vehicle_id'         => ! empty( $data['vehicle_id'] ) ? (int) $data['vehicle_id'] : null,
				'driver_employee_id' => ! empty( $data['driver_employee_id'] ) ? (int) $data['driver_employee_id'] : null,
				'recipient_name'     => self::cleanText( $data['recipient_name'] ?? null ),
				'recipient_address'  => self::cleanText( $data['recipient_address'] ?? null ),
				'recipient_phone'    => self::cleanText( $data['recipient_phone'] ?? null ),
				'notes'              => self::cleanText( $data['notes'] ?? null ),
				'status'             => 'issued',
				'created_by'         => $created_by,
				'created_at'         => $issued_at,
				'updated_at'         => $issued_at,
			] );
			if ( $ok === false ) {
				throw SafeError::dbException( $this->wpdb, 'Gagal menerbitkan surat jalan.' );
			}
			$note_id = (int) $this->wpdb->insert_id;

			foreach ( $lines as $line ) {
				$ok = $this->wpdb->insert( $this->t_note_items, [
					'delivery_note_id' => $note_id,
					'sale_item_id'     => $line['sale_item_id'],
					'product_id'       => $line['product_id'],
					'unit_id'          => $line['unit_id'],
					'qty'              => $line['qty'],
				] );
				if ( $ok === false ) {
					throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan baris surat jalan.' );
				}
			}

			AuditLogger::log(
				'delivery_note_created',
				'delivery_note',
				$note_id,
				null,
				[
					'doc_number'      => $doc_no,
					'sale_id'         => $sale_id,
					'sale_doc'        => $sale['doc_number'],
					'vehicle_no'      => $transport['vehicle_no'],
					'vehicle_id'      => ! empty( $data['vehicle_id'] ) ? (int) $data['vehicle_id'] : null,
					'driver_name'     => $transport['driver_name'],
					'driver_employee_id' => ! empty( $data['driver_employee_id'] ) ? (int) $data['driver_employee_id'] : null,
					'recipient_name'  => self::cleanText( $data['recipient_name'] ?? null ),
					'recipient_phone' => self::cleanText( $data['recipient_phone'] ?? null ),
					'item_count'      => count( $lines ),
					'replacement_item_count' => count( array_filter( $lines, static fn( $l ) => (int) $l['sale_item_id'] <= 0 ) ),
				]
			);

			if ( $idem_key !== null ) {
				$registry->complete( 'delivery_note:' . $sale_id, $idem_key, $note_id );
			}

			ChangeLog::note( 'sales', "Surat jalan {$doc_no} diterbitkan untuk penjualan {$sale['doc_number']}." );
			DataVersion::bump( 'sales' );
			Transaction::commit( $this->wpdb );

			$note = $this->find( $note_id );
			if ( $note === null ) {
				throw new \RuntimeException( 'Surat jalan tersimpan tetapi tidak dapat dibaca kembali.' );
			}
			return $note;

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	/**
	 * 0.17.61/0.17.89/0.17.91: surat jalan otomatis penjualan
 * Marketing,
	 * diterbitkan saat stok keluar sesudah kasir menerima lunas
	 * kasir mencetaknya bersama nota/invoice.
	 * Supir/kendaraan KOSONG — nama supir ditulis tangan di kertas
	 * (keputusan user 22 Des 2026). Penerima diisi dari pelanggan.
	 * Idempoten: SJ aktif yang sudah ada dikembalikan, tidak dobel.
	 */
	public function createAutoForInvoice( int $sale_id, int $created_by ): ?array {
		$active = $this->findActiveBySale( $sale_id );
		if ( $active !== null ) {
			return $active;
		}
		$sale = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_sales} WHERE id = %d", $sale_id ),
			ARRAY_A
		);
		if ( ! $sale || ( $sale['status'] ?? '' ) !== 'lunas' ) {
			return null;
		}
		$customer = null;
		if ( ! empty( $sale['customer_id'] ) ) {
			$customer = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->t_customers} WHERE id = %d", (int) $sale['customer_id'] ),
				ARRAY_A
			);
		}
		return $this->create( $sale_id, [
			'auto_invoice'      => true,
			'vehicle_no'        => '',
			'driver_name'       => '',
			'recipient_name'    => (string) ( $customer['name'] ?? '' ),
			'recipient_address' => (string) ( $customer['address'] ?? '' ),
			'recipient_phone'   => (string) ( $customer['phone'] ?? '' ),
			'notes'             => 'Surat jalan terbit sesudah pembayaran lunas di kasir. Nama supir ditulis tangan.',
		], $created_by );
	}

	// ── Pembatalan ────────────────────────────────────────────────────────────

	/**
	 * Batalkan surat jalan. Status → 'void', baris tidak dihapus.
	 *
	 * @throws \InvalidArgumentException jika alasan kosong.
	 * @throws \RuntimeException jika surat jalan tidak ada / sudah void.
	 */
	public function void( int $note_id, string $reason, int $voided_by ): void {
		if ( trim( $reason ) === '' ) {
			throw new \InvalidArgumentException( 'Alasan pembatalan wajib diisi.' );
		}

		Transaction::begin( $this->wpdb );
		try {
			$note = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->t_notes} WHERE id = %d FOR UPDATE", $note_id ),
				ARRAY_A
			);
			if ( ! $note ) {
				throw new \RuntimeException( "Surat jalan ID {$note_id} tidak ditemukan." );
			}
			if ( $note['status'] === 'void' ) {
				throw new \RuntimeException( 'Surat jalan sudah dibatalkan sebelumnya.' );
			}

			$now = SbTime::now();
			WriteGuard::mustAffect(
				$this->wpdb->update( $this->t_notes, [
					'status'      => 'void',
					'void_reason' => trim( $reason ),
					'voided_by'   => $voided_by,
					'voided_at'   => $now,
					'updated_at'  => $now,
				], [ 'id' => $note_id, 'status' => (string) $note['status'] ] ),
				$this->wpdb,
				'Gagal membatalkan surat jalan — statusnya tidak berubah'
			);

			AuditLogger::log(
				'delivery_note_voided',
				'delivery_note',
				$note_id,
				[ 'status' => 'issued' ],
				[ 'status' => 'void', 'reason' => trim( $reason ), 'doc_number' => $note['doc_number'] ]
			);

			ChangeLog::note( 'sales', "Surat jalan {$note['doc_number']} dibatalkan — alasan: " . trim( $reason ) . '.' );
			DataVersion::bump( 'sales' );
			Transaction::commit( $this->wpdb );

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	// ── Baca ─────────────────────────────────────────────────────────────────

	public function find( int $note_id ): ?array {
		return $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_notes} WHERE id = %d", $note_id ),
			ARRAY_A
		) ?: null;
	}

	/**
	 * Surat jalan aktif (status 'issued') untuk satu penjualan, bila ada.
	 * Bila ada beberapa (pengiriman sebagian, Gel.4), yang pertama.
	 */
	public function findActiveBySale( int $sale_id ): ?array {
		$actives = $this->listActiveBySale( $sale_id );
		return $actives[0] ?? null;
	}

	/**
	 * Semua surat jalan aktif (status 'issued') untuk satu penjualan,
	 * tertua dulu. Pengiriman sebagian (Gel.4) bisa punya lebih dari satu.
	 */
	public function listActiveBySale( int $sale_id ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_notes} WHERE sale_id = %d AND status = 'issued' ORDER BY id ASC", $sale_id ),
			ARRAY_A
		);
	}

	/**
	 * Semua surat jalan satu penjualan (termasuk yang void), terbaru dulu.
	 */
	public function listBySale( int $sale_id ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_notes} WHERE sale_id = %d ORDER BY id DESC", $sale_id ),
			ARRAY_A
		);
	}

	/**
	 * Daftar surat jalan terbaru dulu (untuk halaman daftar admin).
	 */
	public function list( int $limit = 100, int $offset = 0 ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_notes} ORDER BY id DESC LIMIT %d OFFSET %d", max( 1, $limit ), max( 0, $offset ) ),
			ARRAY_A
		);
	}

	/**
	 * Baris barang satu surat jalan (dengan nama produk, ketebalan,
	 * dan satuan — bentuk yang sama dengan SaleService::getItems,
	 * supaya DeliveryNotePrintService bisa memakainya langsung).
	 * SJ lama tanpa baris (sebelum Gel.4) mengembalikan [] — pemanggil
	 * memakai seluruh baris penjualan sebagai fallback.
	 */
	public function getItems( int $note_id ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT i.*, p.name AS product_name, p.sku AS product_sku, p.thickness_mm AS product_thickness_mm, u.name AS unit_name
				 FROM {$this->t_note_items} i
				 LEFT JOIN {$this->wpdb->prefix}sb_products p ON p.id = i.product_id
				 LEFT JOIN {$this->wpdb->prefix}sb_units u ON u.id = i.unit_id
				 WHERE i.delivery_note_id = %d ORDER BY i.id ASC",
				$note_id
			),
			ARRAY_A
		);
	}

	/**
	 * Qty yang sudah terkirim per baris penjualan (hanya SJ 'issued'
	 * yang dihitung — SJ void tidak mengurangi sisa, jadi qty-nya
	 * bisa dikirim ulang lewat SJ pengganti).
	 *
	 * @return array<int, float> sale_item_id => qty sudah terkirim
	 */
	public function shippedQtyBySaleItem( int $sale_id ): array {
		$out = [];
		foreach ( $this->listBySale( $sale_id ) as $note ) {
			if ( ( $note['status'] ?? '' ) !== 'issued' ) {
				continue;
			}
			foreach ( $this->getItems( (int) $note['id'] ) as $line ) {
				$key = (int) $line['sale_item_id'];
				if ( $key <= 0 ) {
					continue; // Baris pengganti retur tukar (T5).
				}
				$out[ $key ] = round( ( $out[ $key ] ?? 0.0 ) + (float) $line['qty'], 4 );
			}
		}
		return $out;
	}

	/**
	 * Qty yang sudah diretur per baris penjualan (hanya retur
	 * 'selesai' yang dihitung — retur batal tidak mengurangi sisa
	 * kirim). T5 (0.17.15): surat jalan memperhitungkan retur.
	 *
	 * @return array<int, float> sale_item_id => qty sudah diretur
	 */
	public function returnedQtyBySaleItem( int $sale_id ): array {
		$out = [];
		$returns = (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->wpdb->prefix}sb_sale_returns WHERE sale_id = %d ORDER BY id DESC", $sale_id ),
			ARRAY_A
		);
		foreach ( $returns as $retur ) {
			if ( ( $retur['status'] ?? '' ) !== 'selesai' ) {
				continue;
			}
			$lines = (array) $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT i.*, p.name AS product_name, p.sku AS product_sku, p.thickness_mm AS product_thickness_mm, u.name AS unit_name
					 FROM {$this->wpdb->prefix}sb_sale_return_items i
					 LEFT JOIN {$this->wpdb->prefix}sb_products p ON p.id = i.product_id
					 LEFT JOIN {$this->wpdb->prefix}sb_units u ON u.id = i.unit_id
					 WHERE i.return_id = %d",
					(int) $retur['id']
				),
				ARRAY_A
			);
			foreach ( $lines as $line ) {
				$key = (int) $line['sale_item_id'];
				$out[ $key ] = round( ( $out[ $key ] ?? 0.0 ) + (float) $line['qty'], 4 );
			}
		}
		return $out;
	}

	/**
	 * Sisa qty yang masih bisa dikirim per baris penjualan — sisa
	 * BERSIH (T5, 0.17.15): terjual − sudah terkirim SJ aktif −
	 * sudah diretur. Tidak pernah negatif (retur sesudah kirim
	 * penuh membuat sisa 0, bukan minus).
	 *
	 * @return array<int, float> sale_item_id => sisa qty
	 */
	public function remainingQtyBySaleItem( int $sale_id ): array {
		$shipped  = $this->shippedQtyBySaleItem( $sale_id );
		$returned = $this->returnedQtyBySaleItem( $sale_id );
		$out = [];
		foreach ( $this->getSaleItems( $sale_id ) as $row ) {
			$out[ (int) $row['id'] ] = max( 0.0, round(
				(float) $row['qty']
				- ( $shipped[ (int) $row['id'] ] ?? 0.0 )
				- ( $returned[ (int) $row['id'] ] ?? 0.0 ),
				4
			) );
		}
		return $out;
	}

	/**
	 * Sisa barang PENGGANTI retur tukar yang belum terkirim SJ
	 * aktif (T5), diagregasi per produk+satuan. Hak kirim =
	 * pengganti retur tukar 'selesai'; terkirim = baris SJ aktif
	 * sale_item_id 0 produk+satuan sama.
	 *
	 * @return array<string,array{product_id:int,unit_id:int,qty:float,product_name:?string,unit_name:?string,return_docs:string[]}>
	 *         kunci "product_id|unit_id"
	 */
	public function replacementRemaining( int $sale_id ): array {
		$entitled = [];
		foreach ( ReturnDocumentItems::returnsForSale( $this->wpdb, $sale_id ) as $retur ) {
			if ( ! ReturnDocumentItems::isExchange( $retur ) ) {
				continue;
			}
			foreach ( (array) ( $retur['replacements'] ?? [] ) as $repl ) {
				$key = (int) $repl['product_id'] . '|' . (int) $repl['unit_id'];
				if ( ! isset( $entitled[ $key ] ) ) {
					$entitled[ $key ] = [
						'product_id'   => (int) $repl['product_id'],
						'unit_id'      => (int) $repl['unit_id'],
						'qty'          => 0.0,
						'product_name' => $repl['product_name'] ?? null,
						'unit_name'    => $repl['unit_name'] ?? null,
						'return_docs'  => [],
					];
				}
				$entitled[ $key ]['qty'] = round( $entitled[ $key ]['qty'] + (float) $repl['qty'], 4 );
				$doc = (string) ( $retur['doc_number'] ?? '' );
				if ( $doc !== '' && ! in_array( $doc, $entitled[ $key ]['return_docs'], true ) ) {
					$entitled[ $key ]['return_docs'][] = $doc;
				}
			}
		}
		foreach ( $this->listBySale( $sale_id ) as $note ) {
			if ( ( $note['status'] ?? '' ) !== 'issued' ) {
				continue;
			}
			foreach ( $this->getItems( (int) $note['id'] ) as $line ) {
				if ( (int) ( $line['sale_item_id'] ?? 0 ) > 0 ) {
					continue;
				}
				$key = (int) $line['product_id'] . '|' . (int) $line['unit_id'];
				if ( isset( $entitled[ $key ] ) ) {
					$entitled[ $key ]['qty'] = round( $entitled[ $key ]['qty'] - (float) $line['qty'], 4 );
				}
			}
		}
		return array_filter( $entitled, static fn( $r ) => $r['qty'] > 0 );
	}

	/**
	 * Ringkasan sisa kirim untuk UI (T5): sisa 0 TIDAK otomatis
	 * berarti semua terkirim — bila qty yang belum terkirim sudah
	 * diretur, labelnya harus menyebut retur, bukan terkirim.
	 *
	 * @return array{remaining:array<int,float>,replacements:array,shipped:array<int,float>,returned:array<int,float>,remaining_total:float,replacement_remaining_total:float,all_shipped:bool,zero_due_to_return:bool}
	 */
	public function deliveryStatusSummary( int $sale_id ): array {
		$shipped   = $this->shippedQtyBySaleItem( $sale_id );
		$returned  = $this->returnedQtyBySaleItem( $sale_id );
		$remaining = $this->remainingQtyBySaleItem( $sale_id );
		$replacements = $this->replacementRemaining( $sale_id );
		$repl_total = 0.0;
		foreach ( $replacements as $r ) {
			$repl_total += (float) $r['qty'];
		}
		$all_shipped = $repl_total <= 0;
		foreach ( $this->getSaleItems( $sale_id ) as $row ) {
			if ( ( $shipped[ (int) $row['id'] ] ?? 0.0 ) + 0.0001 < (float) $row['qty'] ) {
				$all_shipped = false;
				break;
			}
		}
		$remaining_total = round( array_sum( $remaining ) + $repl_total, 4 );
		return [
			'remaining'                   => $remaining,
			'replacements'                => $replacements,
			'shipped'                     => $shipped,
			'returned'                    => $returned,
			'remaining_total'             => $remaining_total,
			'replacement_remaining_total' => round( $repl_total, 4 ),
			'all_shipped'                 => $all_shipped && $remaining_total <= 0,
			'zero_due_to_return'          => $remaining_total <= 0 && ! $all_shipped && array_sum( $returned ) > 0,
		];
	}

	/**
	 * Baris SJ untuk CETAK ULANG dengan qty bersih (T5): qty baris
	 * asal dikurangi retur 'selesai' atas baris itu. Retur
	 * dialokasikan ke SJ aktif terbaru dulu (pembalikan pengiriman
	 * terakhir) supaya jumlah qty bersih semua SJ aktif =
	 * terkirim − diretur, tidak dobel kurang di tiap SJ. Baris
	 * pengganti (sale_item_id 0) tampil apa adanya berpenanda
	 * pengganti. SJ void = arsip: baris apa adanya (cetakan
	 * bercap DIBATALKAN), tidak di-net-kan.
	 */
	public function printItems( array $note ): array {
		$sale_id = (int) ( $note['sale_id'] ?? 0 );
		$lines_for = function ( array $n ) use ( $sale_id ): array {
			$items = $this->getItems( (int) $n['id'] );
			if ( $items === [] ) {
				// SJ lama tanpa baris: seluruh baris penjualan.
				$items = $this->getSaleItems( $sale_id );
				foreach ( $items as &$item ) {
					$item['sale_item_id'] = (int) $item['id'];
				}
				unset( $item );
			}
			return $items;
		};
		$own = $lines_for( $note );
		if ( ( $note['status'] ?? '' ) !== 'issued' ) {
			return $own;
		}
		$returned = [];
		$return_docs = [];
		foreach ( ReturnDocumentItems::returnsForSale( $this->wpdb, $sale_id ) as $retur ) {
			foreach ( (array) ( $retur['items'] ?? [] ) as $line ) {
				$key = (int) $line['sale_item_id'];
				$returned[ $key ] = round( ( $returned[ $key ] ?? 0.0 ) + (float) $line['qty'], 4 );
				$doc = (string) ( $retur['doc_number'] ?? '' );
				if ( $doc !== '' && ! in_array( $doc, $return_docs[ $key ] ?? [], true ) ) {
					$return_docs[ $key ][] = $doc;
				}
			}
		}
		if ( $returned === [] ) {
			foreach ( $own as &$line ) {
				if ( (int) ( $line['sale_item_id'] ?? 0 ) <= 0 ) {
					$line['return_marker'] = 'barang pengganti retur tukar';
				}
			}
			unset( $line );
			return $own;
		}
		// Alokasi retur ke SJ aktif terbaru dulu.
		$issued = array_values( array_filter(
			$this->listBySale( $sale_id ),
			static fn( $n ) => ( $n['status'] ?? '' ) === 'issued'
		) );
		usort( $issued, static fn( $a, $b ) => (int) $b['id'] <=> (int) $a['id'] );
		$left = $returned;
		$deduction = []; // note_id => line index => qty dikurangkan
		foreach ( $issued as $n ) {
			$lines = $lines_for( $n );
			for ( $i = count( $lines ) - 1; $i >= 0; $i-- ) {
				$key = (int) ( $lines[ $i ]['sale_item_id'] ?? 0 );
				if ( $key <= 0 || ( $left[ $key ] ?? 0.0 ) <= 0 ) {
					continue;
				}
				$cut = min( (float) $lines[ $i ]['qty'], $left[ $key ] );
				if ( $cut > 0 ) {
					$deduction[ (int) $n['id'] ][ $i ] = $cut;
					$left[ $key ] = round( $left[ $key ] - $cut, 4 );
				}
			}
		}
		foreach ( $own as $i => &$line ) {
			$key = (int) ( $line['sale_item_id'] ?? 0 );
			if ( $key <= 0 ) {
				$line['return_marker'] = 'barang pengganti retur tukar';
				continue;
			}
			$cut = $deduction[ (int) $note['id'] ][ $i ] ?? 0.0;
			if ( $cut > 0 ) {
				$line['qty'] = round( max( 0.0, (float) $line['qty'] - $cut ), 4 );
				$unit = trim( (string) ( $line['unit_name'] ?? '' ) );
				$line['return_marker'] = 'qty bersih sesudah retur '
					. \SagaraBaja\Core\Helpers\MoneyFormat::qty( $cut )
					. ( $unit !== '' ? ' ' . $unit : '' )
					. ( ! empty( $return_docs[ $key ] ) ? ' — ' . implode( ', ', $return_docs[ $key ] ) : '' );
			}
		}
		unset( $line );
		return $own;
	}

	/**
	 * Parse isian item dari form (POST) menjadi daftar baris SJ.
	 * Form mengirim items[<sale_item_id>][qty]; baris dengan qty 0
	 * / kosong diabaikan (tidak dikirim SJ ini). Bila form tidak
	 * mengirim 'items' sama sekali, kembalikan null — service
	 * memakai seluruh isi penjualan (perilaku lama).
	 *
	 * @param mixed $raw $_POST['items'] atau sejenisnya.
	 * @return array<array{sale_item_id:int, qty:float}>|null
	 */
	public static function parseItemsInput( $raw ): ?array {
		if ( $raw === null ) {
			return null;
		}
		if ( ! is_array( $raw ) ) {
			return [];
		}
		$out = [];
		foreach ( $raw as $key => $row ) {
			if ( is_array( $row ) ) {
				$sale_item_id = (int) ( $row['sale_item_id'] ?? $key );
				$qty = (float) ( $row['qty'] ?? 0 );
			} else {
				$sale_item_id = (int) $key;
				$qty = (float) $row;
			}
			if ( $sale_item_id <= 0 || $qty <= 0 ) {
				continue;
			}
			$out[] = [ 'sale_item_id' => $sale_item_id, 'qty' => $qty ];
		}
		return $out;
	}

	/**
	 * Parse isian barang pengganti dari form SJ (POST):
	 * replacement_items[][product_id|unit_id|qty]. Null bila form
	 * tidak mengirimnya sama sekali; baris qty 0 diabaikan.
	 *
	 * @param mixed $raw $_POST['replacement_items'] atau sejenisnya.
	 * @return array<array{product_id:int,unit_id:int,qty:float}>|null
	 */
	public static function parseReplacementItemsInput( $raw ): ?array {
		if ( $raw === null ) {
			return null;
		}
		if ( ! is_array( $raw ) ) {
			return [];
		}
		$out = [];
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$product_id = (int) ( $row['product_id'] ?? 0 );
			$qty = (float) ( $row['qty'] ?? 0 );
			if ( $product_id <= 0 || $qty <= 0 ) {
				continue;
			}
			$out[] = [ 'product_id' => $product_id, 'unit_id' => (int) ( $row['unit_id'] ?? 0 ), 'qty' => $qty ];
		}
		return $out;
	}

	// ── Helper Privat ─────────────────────────────────────────────────────────

	/**
	 * Baris penjualan asal (bentuk yang sama dengan
	 * SaleService::getItems — nama produk, ketebalan, satuan).
	 */
	private function getSaleItems( int $sale_id ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT i.*, p.name AS product_name, p.sku AS product_sku, p.thickness_mm AS product_thickness_mm, u.name AS unit_name
				 FROM {$this->t_sale_items} i
				 LEFT JOIN {$this->wpdb->prefix}sb_products p ON p.id = i.product_id
				 LEFT JOIN {$this->wpdb->prefix}sb_units u ON u.id = i.unit_id
				 WHERE i.sale_id = %d",
				$sale_id
			),
			ARRAY_A
		);
	}

	/**
	 * Selesaikan baris SJ yang diminta menjadi baris siap simpan.
	 *
	 * - items null (tidak diisi) → seluruh baris penjualan, qty penuh
	 *   (perilaku lama).
	 * - items diisi → tiap baris harus milik penjualan ini, qty > 0,
	 *   dan qty kumulatif (sudah terkirim SJ aktif + yang diminta)
	 *   tidak boleh melebihi qty terjual. Duplikat sale_item_id
	 *   digabung dulu supaya cek kumulatif tidak bisa diakali dengan
	 *   dua baris yang sama.
	 *
	 * @param array $data items/replacement_items dari pemanggil.
	 * @param array<int, array> $sale_items baris penjualan asal, kunci sale_item_id.
	 * @return array<array{sale_item_id:int, product_id:int, unit_id:int, qty:float}>
	 * @throws \InvalidArgumentException bila items kosong / baris tidak dikenal / qty tidak sah / melebihi sisa.
	 */
	private function resolveLines( array $data, array $sale_items, array $sale ): array {
		// Tanpa items DAN tanpa replacement_items → seluruh SISA
		// BERSIH penjualan (terjual − terkirim − diretur per baris)
		// PLUS sisa barang pengganti retur tukar (T5). Bila salah
		// satu diisi form, yang lain dianggap tidak ikut SJ ini
		// (pengiriman sebagian pilihan kasir).
		$has_items = isset( $data['items'] ) && is_array( $data['items'] );
		$has_repl  = isset( $data['replacement_items'] ) && is_array( $data['replacement_items'] );
		$requested = $has_items ? $data['items'] : [];
		$repl_requested = $has_repl ? $data['replacement_items'] : [];
		if ( ! $has_items && ! $has_repl ) {
			$remaining_net = $this->remainingQtyBySaleItem( (int) $sale['id'] );
			foreach ( $sale_items as $origin ) {
				$qty = $remaining_net[ (int) $origin['id'] ] ?? 0.0;
				if ( $qty <= 0 ) {
					continue;
				}
				$requested[] = [
					'sale_item_id' => (int) $origin['id'],
					'qty'          => $qty,
				];
			}
			foreach ( $this->replacementRemaining( (int) $sale['id'] ) as $repl ) {
				$repl_requested[] = [
					'product_id' => $repl['product_id'],
					'unit_id'    => $repl['unit_id'],
					'qty'        => $repl['qty'],
				];
			}
			if ( count( $requested ) === 0 && count( $repl_requested ) === 0 ) {
				throw new \InvalidArgumentException( 'Tidak ada sisa barang yang bisa dikirim untuk penjualan ini — semua qty sudah terkirim atau diretur, dan tidak ada barang pengganti retur tukar yang belum terkirim.' );
			}
		}

		// Gabung duplikat sale_item_id (jumlahkan qty-nya).
		$merged = [];
		foreach ( $requested as $i => $row ) {
			$line = $i + 1;
			$sale_item_id = (int) ( $row['sale_item_id'] ?? 0 );
			if ( $sale_item_id <= 0 ) {
				throw new \InvalidArgumentException( "Baris {$line}: baris penjualan asal wajib dipilih." );
			}
			$qty = (float) ( $row['qty'] ?? 0 );
			if ( $qty <= 0 ) {
				throw new \InvalidArgumentException( "Baris {$line}: kuantitas kirim harus lebih dari nol." );
			}
			$merged[ $sale_item_id ] = round( ( $merged[ $sale_item_id ] ?? 0.0 ) + $qty, 4 );
		}

		$shipped  = $this->shippedQtyBySaleItem( (int) $sale['id'] );
		$returned = $this->returnedQtyBySaleItem( (int) $sale['id'] );
		$lines = [];
		foreach ( $merged as $sale_item_id => $qty ) {
			$origin = $sale_items[ $sale_item_id ] ?? null;
			if ( $origin === null ) {
				throw new \InvalidArgumentException( "Baris penjualan ID {$sale_item_id} bukan bagian dari penjualan {$sale['doc_number']}." );
			}
			$sold_qty  = (float) $origin['qty'];
			$already   = $shipped[ $sale_item_id ] ?? 0.0;
			// T5 (0.17.15): sisa bersih mengurangi qty yang sudah
			// diretur — barang yang sudah di-refund tidak dikirim lagi.
			$ret_qty   = $returned[ $sale_item_id ] ?? 0.0;
			$remaining = max( 0.0, round( $sold_qty - $already - $ret_qty, 4 ) );
			if ( $qty > $remaining ) {
				throw new \InvalidArgumentException(
					"Qty kirim melebihi sisa yang bisa dikirim untuk '" . ( $origin['product_name'] ?? "Produk #{$origin['product_id']}" ) . "' — terjual " . \SagaraBaja\Core\Helpers\MoneyFormat::qty( $sold_qty )
					. ', sudah terkirim ' . \SagaraBaja\Core\Helpers\MoneyFormat::qty( $already )
					. ', sudah diretur ' . \SagaraBaja\Core\Helpers\MoneyFormat::qty( $ret_qty )
					. ', sisa ' . \SagaraBaja\Core\Helpers\MoneyFormat::qty( $remaining ) . '.'
				);
			}
			$lines[] = [
				'sale_item_id' => $sale_item_id,
				'product_id'   => (int) $origin['product_id'],
				'unit_id'      => (int) $origin['unit_id'],
				'qty'          => $qty,
			];
		}
		// Barang pengganti retur tukar (T5): hanya produk+satuan
		// yang memang hak kirimnya, qty kumulatif tidak melebihi
		// sisa pengganti belum terkirim.
		if ( $repl_requested !== [] ) {
			$repl_remaining = $this->replacementRemaining( (int) $sale['id'] );
			$repl_merged = [];
			foreach ( $repl_requested as $i => $row ) {
				$line = $i + 1;
				$product_id = (int) ( $row['product_id'] ?? 0 );
				$unit_id    = (int) ( $row['unit_id'] ?? 0 );
				$qty        = (float) ( $row['qty'] ?? 0 );
				if ( $product_id <= 0 || $qty <= 0 ) {
					throw new \InvalidArgumentException( "Baris pengganti {$line}: barang pengganti dan qty lebih dari nol wajib diisi." );
				}
				$key = $product_id . '|' . $unit_id;
				$repl_merged[ $key ] = round( ( $repl_merged[ $key ] ?? 0.0 ) + $qty, 4 );
			}
			foreach ( $repl_merged as $key => $qty ) {
				$entitled = $repl_remaining[ $key ] ?? null;
				if ( $entitled === null ) {
					throw new \InvalidArgumentException( 'Barang pengganti itu bukan hak kirim penjualan ini — tidak ada retur tukar selesai dengan pengganti tersebut yang belum terkirim.' );
				}
				if ( $qty > (float) $entitled['qty'] ) {
					throw new \InvalidArgumentException(
						"Qty kirim pengganti melebihi sisa untuk '" . ( $entitled['product_name'] ?? "Produk #{$entitled['product_id']}" ) . "' — sisa pengganti belum terkirim "
						. \SagaraBaja\Core\Helpers\MoneyFormat::qty( (float) $entitled['qty'] ) . '.'
					);
				}
				$lines[] = [
					'sale_item_id' => 0,
					'product_id'   => (int) $entitled['product_id'],
					'unit_id'      => (int) $entitled['unit_id'],
					'qty'          => $qty,
				];
			}
		}
		if ( $lines === [] ) {
			throw new \InvalidArgumentException( 'Surat jalan harus memuat minimal 1 baris barang — isi qty yang dikirim.' );
		}
		return $lines;
	}

	/**
	 * Selesaikan pilihan driver + kendaraan dari form menjadi data siap
	 * simpan (0.17.3, Fase C; 0.17.5: jabatan supir bernama "Driver").
	 *
	 * Form mengirim ID master (vehicle_id / driver_employee_id) bila
	 * pemilih tersedia; bila ID diisi, nama/plat diambil dari master
	 * dan disimpan sebagai snapshot teks vehicle_no / driver_name.
	 * 0.17.21 (RENDAH audit 8 Des 2026): teks bebas vehicle_no /
	 * driver_name TANPA ID master yang valid DITOLAK — surat jalan
	 * baru tidak lagi bisa menyebut driver/kendaraan yang tidak
	 * terdaftar. Keduanya boleh kosong sama sekali (SJ tanpa info
	 * angkutan); SJ lama berteks bebas tetap terbaca seperti biasa.
	 *
	 * @param array $data Data mentah form (vehicle_id, driver_employee_id, vehicle_no, driver_name, ...).
	 * @return array Data yang sama dengan vehicle_id / driver_employee_id
	 *               ternormalisasi (int atau null) dan snapshot teks terisi.
	 * @throws \InvalidArgumentException bila ID kendaraan/driver tidak
	 *         ditemukan, karyawan yang dipilih bukan Driver atau sudah
	 *         nonaktif, atau kendaraan yang dipilih sudah nonaktif.
	 */
	public static function resolveTransport( array $data, VehicleRepository $vehicles, EmployeeRepository $employees ): array {
		$vehicle_id = (int) ( $data['vehicle_id'] ?? 0 );
		if ( $vehicle_id > 0 ) {
			$vehicle = $vehicles->find( $vehicle_id );
			if ( ! $vehicle ) {
				throw new \InvalidArgumentException( "Kendaraan ID {$vehicle_id} tidak ditemukan." );
			}
			if ( (int) ( $vehicle['is_active'] ?? 1 ) !== 1 ) {
				throw new \InvalidArgumentException( "Kendaraan '{$vehicle['name']}' ({$vehicle['plate_no']}) sudah nonaktif — tidak bisa dipilih." );
			}
			$data['vehicle_id'] = $vehicle_id;
			$data['vehicle_no'] = (string) ( $vehicle['plate_no'] ?? '' );
		} else {
			if ( trim( (string) ( $data['vehicle_no'] ?? '' ) ) !== '' ) {
				throw new \InvalidArgumentException( 'Nomor kendaraan teks bebas tidak diterima — pilih kendaraan dari master kendaraan.' );
			}
			$data['vehicle_id'] = null;
			$data['vehicle_no'] = '';
		}

		$driver_id = (int) ( $data['driver_employee_id'] ?? 0 );
		if ( $driver_id > 0 ) {
			$driver = $employees->find( $driver_id );
			if ( ! $driver ) {
				throw new \InvalidArgumentException( "Driver ID {$driver_id} tidak ditemukan." );
			}
			if ( (int) ( $driver['is_active'] ?? 1 ) !== 1 ) {
				throw new \InvalidArgumentException( "Karyawan '{$driver['name']}' sudah nonaktif — tidak bisa dipilih sebagai driver." );
			}
			if ( strtolower( trim( (string) ( $driver['position'] ?? '' ) ) ) !== 'driver' ) {
				throw new \InvalidArgumentException( "Karyawan '{$driver['name']}' bukan driver (jabatan: {$driver['position']}) — pemilih driver hanya untuk jabatan Driver." );
			}
			$data['driver_employee_id'] = $driver_id;
			$data['driver_name']        = (string) ( $driver['name'] ?? '' );
		} else {
			if ( trim( (string) ( $data['driver_name'] ?? '' ) ) !== '' ) {
				throw new \InvalidArgumentException( 'Nama driver teks bebas tidak diterima — pilih driver dari master karyawan (jabatan Driver).' );
			}
			$data['driver_employee_id'] = null;
			$data['driver_name']        = '';
		}

		return $data;
	}

	/**
	 * Validasi ulang referensi kendaraan/driver di create() (0.17.5,
	 * port validasi service dari implementasi alternatif Fase C).
	 *
	 * resolveTransport() sudah memvalidasi jalur form, tetapi create()
	 * adalah titik simpan — pemanggil langsung yang melewatkan ID tanpa
	 * lewat resolveTransport() tetap harus ditolak bila ID menunjuk ke
	 * karyawan bukan Driver / nonaktif atau kendaraan nonaktif / tidak
	 * ada. Hanya menolak; snapshot teks tetap urusan pemanggil
	 * (resolveTransport) — tanda tangan surat jalan tetap nama
	 * penerbit, bukan ikut driver.
	 *
	 * @throws \InvalidArgumentException bila referensi tidak valid.
	 */
	/**
	 * @return array{vehicle_no:?string, driver_name:?string} Snapshot
	 *         teks DARI MASTER (bukan teks kiriman pemanggil).
	 */
	private static function validateTransportRefs( array $data, VehicleRepository $vehicles, EmployeeRepository $employees ): array {
		$vehicle_no  = null;
		$driver_name = null;

		$vehicle_id = (int) ( $data['vehicle_id'] ?? 0 );
		if ( $vehicle_id > 0 ) {
			$vehicle = $vehicles->find( $vehicle_id );
			if ( ! $vehicle ) {
				throw new \InvalidArgumentException( "Kendaraan ID {$vehicle_id} tidak ditemukan." );
			}
			if ( (int) ( $vehicle['is_active'] ?? 1 ) !== 1 ) {
				throw new \InvalidArgumentException( "Kendaraan '{$vehicle['name']}' ({$vehicle['plate_no']}) sudah nonaktif — tidak bisa dipilih." );
			}
			$vehicle_no = self::cleanText( $vehicle['plate_no'] ?? null );
		} elseif ( trim( (string) ( $data['vehicle_no'] ?? '' ) ) !== '' ) {
			// 0.17.21 (RENDAH): teks bebas tanpa ID master ditolak
			// di titik simpan, walau pemanggil melewati form.
			throw new \InvalidArgumentException( 'Nomor kendaraan teks bebas tidak diterima — pilih kendaraan dari master kendaraan.' );
		}

		$driver_id = (int) ( $data['driver_employee_id'] ?? 0 );
		if ( $driver_id > 0 ) {
			$driver = $employees->find( $driver_id );
			if ( ! $driver ) {
				throw new \InvalidArgumentException( "Driver ID {$driver_id} tidak ditemukan." );
			}
			if ( (int) ( $driver['is_active'] ?? 1 ) !== 1 ) {
				throw new \InvalidArgumentException( "Karyawan '{$driver['name']}' sudah nonaktif — tidak bisa dipilih sebagai driver." );
			}
			if ( strtolower( trim( (string) ( $driver['position'] ?? '' ) ) ) !== 'driver' ) {
				throw new \InvalidArgumentException( "Karyawan '{$driver['name']}' bukan driver (jabatan: {$driver['position']}) — pemilih driver hanya untuk jabatan Driver." );
			}
			$driver_name = self::cleanText( $driver['name'] ?? null );
		} elseif ( trim( (string) ( $data['driver_name'] ?? '' ) ) !== '' ) {
			throw new \InvalidArgumentException( 'Nama driver teks bebas tidak diterima — pilih driver dari master karyawan (jabatan Driver).' );
		}

		return [ 'vehicle_no' => $vehicle_no, 'driver_name' => $driver_name ];
	}

	private static function cleanText( $value ): ?string {
		if ( $value === null ) {
			return null;
		}
		$value = trim( (string) $value );
		return $value === '' ? null : $value;
	}
}
