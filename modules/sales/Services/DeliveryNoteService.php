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
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Repositories\VehicleRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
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
 * 1. Surat jalan hanya terbit atas penjualan yang SUDAH diterbitkan
 *    (status 'terbit' atau 'lunas' di sb_sales). Draft dan dokumen
 *    batal ditolak — barang belum resmi keluar untuk draft, dan
 *    dokumen batal tidak pernah dikirim.
 * 2. (0.17.11 Gel.4, diperketat 0.17.16 T4 audit logika 8 Des
 *    2026) Gerbang kirim sebelum lunas: penjualan 'terbit' yang
 *    belum dibayar penuh hanya boleh dibuatkan surat jalan bila
 *    SISA tagihan (grand_total − paid_amount; paid_amount hanya
 *    uang nyata) tertutup oleh kasbon tercatat (jumlah baris
 *    pembayaran metode 'kasbon' di sb_payments) ditambah batas
 *    kredit pelanggan (sb_customers.credit_limit). Sejak
 *    0.17.23 (T-02) batas kredit itu berlaku untuk TOTAL
 *    piutang tak tertutup pelanggan (Σ max(0, sisa − kasbon)
 *    seluruh penjualan 'terbit'), bukan per penjualan — limit
 *    yang sama tidak bisa dipakai berulang. Kasbon Rp1
 *    untuk tagihan besar TIDAK lagi membuka gerbang. Pelanggan
 *    Mitra (is_special = 1) yang batas kreditnya belum diatur
 *    (0) tetap boleh kirim sebelum lunas — kepercayaan eksplisit
 *    Owner (penetapan Mitra digerbangi sb_manage_special_customers
 *    sejak 0.17.13); bila batas kredit Mitra DIATUR (> 0), batas
 *    itu berlaku seperti pelanggan lain. Penjualan 'lunas'
 *    selalu boleh. Kasbon dikenali dari baris pembayaran Gel.1:
 *    checkout POS kasbon mencatat baris kasbon sebesar
 *    grand_total (SaleService::checkout), jadi kasbon POS maupun
 *    back-office sama-sama punya jejaknya dan menutup sisa penuh.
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
 * 6. (0.17.89) Stok keluar saat kasir menerima lunas / kasbon
 *    sah menutup sisa (SaleService::releaseStock), dan surat
 *    jalan otomatis penjualan Marketing terbit pada saat yang
 *    sama untuk dicetak kasir. Surat jalan MANUAL yang lolos
 *    gerbang kirim-sebelum-lunas (kasbon/Mitra) berarti barang
 *    benar-benar dikirim, jadi pembuatannya ikut mengeluarkan
 *    stok penjualan itu sekali saja.
 * 7. Pembuatan dan pembatalan tercatat di audit log.
 * 8. (0.17.15, T5 audit logika 8 Des 2026) Qty yang boleh dikirim
 *    adalah sisa BERSIH per baris: terjual − sudah terkirim SJ
 *    aktif − sudah diretur (retur 'selesai'). Barang yang sudah
 *    diretur (dan di-refund) tidak bisa dikirim lagi lewat SJ.
 *    Retur atas barang yang sudah terkirim tetap boleh dicatat di
 *    SaleReturnService; yang dijaga di sini adalah SJ berikutnya
 *    tidak melebihi sisa bersih itu.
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
	 * @throws \RuntimeException jika penjualan tidak ada, belum terbit,
	 *                           belum lunas dan sisa tagihan tidak
	 *                           tertutup kasbon tercatat + batas
	 *                           kredit (T4, 0.17.16), atau qty
	 *                           kumulatif melebihi sisa bersih.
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
			if ( ! in_array( $sale['status'], [ 'terbit', 'lunas' ], true ) ) {
				throw new \RuntimeException( "Surat jalan hanya bisa dibuat dari penjualan yang sudah terbit. Status penjualan saat ini: {$sale['status']}." );
			}

			// 0.17.11 Gel.4 (keputusan user butir 7), diperketat
			// 0.17.16 T4: kirim sebelum lunas hanya bila sisa
			// tagihan tertutup kasbon tercatat + batas kredit
			// (Mitra tanpa batas kredit diatur tetap lolos).
			// 0.17.89: surat jalan otomatis penjualan Marketing
			// (auto_invoice) hanya dibuat SaleService::releaseStock
			// sesudah lunas/kasbon sah — gerbang kirim-sebelum-lunas
			// manual tidak berlaku untuk dokumen pendamping ini;
			// SJ manual tetap digerbangi seperti biasa.
			if ( $sale['status'] === 'terbit' && empty( $data['auto_invoice'] ) ) {
				$this->assertShippableBeforePayment( $sale );
			}
			// SJ manual yang lolos gerbang = barang dikirim:
			// keluarkan stok penjualan ini sekali saja (tanpa SJ
			// otomatis kedua — SJ manual inilah dokumennya).
			if ( empty( $data['auto_invoice'] ) && ! empty( $sale['stock_pending'] ) ) {
				// Jurnal HPP hanya bila akunnya sudah diseed
				// (Migration_008) — instalasi/tes tanpa akuntansi
				// tetap mengeluarkan stok tanpa jurnal, sama
				// seperti SaleService tanpa JournalService.
				$journal = new JournalService( $this->wpdb, $this->numbering );
				if ( $journal->getAccountByCode( '5101' ) === null || $journal->getAccountByCode( '1104' ) === null ) {
					$journal = null;
				}
				( new SaleService( $this->wpdb, $this->numbering, new StockService( $this->wpdb ), $journal ) )
					->releaseStock( $sale_id, $created_by, false );
			}

			$sale_items = [];
			foreach ( $this->getSaleItems( $sale_id ) as $row ) {
				$sale_items[ (int) $row['id'] ] = $row;
			}
			$lines = $this->resolveLines( $data['items'] ?? null, $sale_items, $sale );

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
	 * 0.17.61/0.17.89: surat jalan otomatis penjualan Marketing,
	 * diterbitkan saat stok keluar sesudah kasir menerima lunas
	 * (atau kasbon sah) — kasir mencetaknya bersama nota/invoice.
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
		if ( ! $sale || ! in_array( $sale['status'], [ 'terbit', 'lunas' ], true ) ) {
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
	public function list( int $limit = 100 ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_notes} ORDER BY id DESC LIMIT %d", $limit ),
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

	// ── Helper Privat ─────────────────────────────────────────────────────────

	/**
	 * Gerbang kirim sebelum lunas (Gel.4 keputusan user butir 7,
	 * diperketat T4 audit logika 8 Des 2026 / 0.17.16).
	 *
	 * Aturan: sisa tagihan = grand_total − paid_amount (paid_amount
	 * hanya uang nyata; baris kasbon tidak menambahnya). SJ sebelum
	 * lunas lolos bila sisa ≤ kasbon tercatat + batas kredit
	 * pelanggan (credit_limit; 0 = belum diatur, tidak memberi
	 * kelonggaran). Dulu gerbang hanya memeriksa ADA baris kasbon —
	 * kasbon Rp1 membuka pengiriman tagihan berapa pun dan
	 * credit_limit tidak pernah dibaca.
	 *
	 * Pelanggan Mitra (is_special = 1) dengan batas kredit belum
	 * diatur (0) tetap lolos — perilaku lama dipertahankan karena
	 * status Mitra adalah kepercayaan eksplisit Owner (sejak
	 * 0.17.13 penetapannya digerbangi sb_manage_special_customers).
	 * Bila batas kredit Mitra diatur (> 0), batas itu berlaku.
	 *
	 * @throws \RuntimeException bila sisa tidak tertutup.
	 */
	private function assertShippableBeforePayment( array $sale ): void {
		$sale_id = (int) $sale['id'];
		$sisa    = (int) $sale['grand_total'] - (int) $sale['paid_amount'];
		if ( $sisa <= 0 ) {
			return;
		}

		$kasbon   = $this->kasbonRecordedAmount( $sale_id );
		$customer = $this->customerCreditInfo( (int) ( $sale['customer_id'] ?? 0 ) );
		$limit    = $customer['credit_limit'];

		// T-02 (0.17.23): batas kredit berlaku untuk TOTAL
		// piutang tak tertutup pelanggan, bukan per penjualan.
		// Paparan = Σ max(0, sisa − kasbon tercatat) seluruh
		// penjualan 'terbit' pelanggan ini (penjualan ini
		// dihitung dari barisnya sendiri agar tepat sekali).
		// Dulu tiap penjualan dibandingkan dengan limit penuh,
		// jadi limit yang sama bisa dipakai berulang-ulang.
		$uncovered = max( 0, $sisa - $kasbon );
		if ( $uncovered === 0 ) {
			// Sisa penjualan ini tertutup kasbon penuh — kirim
			// tidak menambah paparan, piutang lama pelanggan
			// tidak menghalangi pengiriman yang sudah dijamin.
			return;
		}
		$exposure = $uncovered
			+ $this->otherOpenExposure( (int) ( $sale['customer_id'] ?? 0 ), $sale_id );

		if ( $exposure <= $limit ) {
			return;
		}
		if ( $customer['is_special'] && $limit <= 0 ) {
			return;
		}

		throw new \RuntimeException(
			"Penjualan {$sale['doc_number']} belum lunas (sisa Rp " . number_format( $sisa, 0, ',', '.' )
			. '). Surat jalan sebelum lunas hanya untuk penjualan Kasbon yang menutup sisa tagihan '
			. 'atau pelanggan Mitra dalam batas kredit — kasbon tercatat Rp ' . number_format( $kasbon, 0, ',', '.' )
			. ', total piutang tak tertutup pelanggan Rp ' . number_format( $exposure, 0, ',', '.' )
			. ', batas kredit pelanggan Rp ' . number_format( $limit, 0, ',', '.' )
			. '. Catat Kasbon sebesar sisa tagihan lewat Catat Pembayaran, minta Owner/Admin menaikkan batas kredit pelanggan, atau lunasi dulu.'
		);
	}

	/**
	 * Piutang tak tertutup pelanggan dari penjualan 'terbit' LAIN
	 * (T-02, 0.17.23): Σ max(0, grand_total − paid_amount −
	 * kasbon tercatat) per penjualan. Draft/batal/lunas tidak
	 * dihitung; kasbon penjualan lain menutup paparannya sendiri
	 * sama seperti penjualan ini.
	 */
	private function otherOpenExposure( int $customer_id, int $exclude_sale_id ): int {
		if ( $customer_id <= 0 ) {
			return 0;
		}
		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT id, grand_total, paid_amount FROM {$this->t_sales} WHERE customer_id = %d AND status = 'terbit'",
				$customer_id
			),
			ARRAY_A
		);
		$total = 0;
		foreach ( $rows as $row ) {
			$other_id = (int) $row['id'];
			if ( $other_id === $exclude_sale_id ) {
				continue;
			}
			$other_sisa = (int) $row['grand_total'] - (int) $row['paid_amount'];
			if ( $other_sisa <= 0 ) {
				continue;
			}
			$total += max( 0, $other_sisa - $this->kasbonRecordedAmount( $other_id ) );
		}
		return $total;
	}

	/**
	 * Jumlah kasbon yang tercatat untuk penjualan ini (baris
	 * pembayaran metode 'kasbon' di sb_payments). Kasbon adalah
	 * janji bayar yang diakui toko — bukan uang masuk, jadi tidak
	 * mengurangi sisa tagihan; ia hanya menutup gerbang kirim
	 * sebesar nominalnya.
	 */
	private function kasbonRecordedAmount( int $sale_id ): int {
		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT method, amount FROM {$this->t_payments} WHERE sale_id = %d", $sale_id ),
			ARRAY_A
		);
		$total = 0;
		foreach ( $rows as $row ) {
			if ( ( $row['method'] ?? '' ) === 'kasbon' ) {
				$total += (int) ( $row['amount'] ?? 0 );
			}
		}
		return $total;
	}

	/**
	 * Status Mitra + batas kredit pelanggan untuk gerbang kirim.
	 * Pelanggan tidak ditemukan / historis tanpa pelanggan →
	 * bukan Mitra, batas 0 (paling ketat).
	 *
	 * @return array{is_special:bool, credit_limit:int}
	 */
	private function customerCreditInfo( int $customer_id ): array {
		if ( $customer_id <= 0 ) {
			return [ 'is_special' => false, 'credit_limit' => 0 ];
		}
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT is_special, credit_limit FROM {$this->t_customers} WHERE id = %d", $customer_id ),
			ARRAY_A
		);
		if ( ! $row ) {
			return [ 'is_special' => false, 'credit_limit' => 0 ];
		}
		return [
			'is_special'   => (int) ( $row['is_special'] ?? 0 ) === 1,
			'credit_limit' => max( 0, (int) ( $row['credit_limit'] ?? 0 ) ),
		];
	}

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
	 * @param array|null $requested items dari $data['items'].
	 * @param array<int, array> $sale_items baris penjualan asal, kunci sale_item_id.
	 * @return array<array{sale_item_id:int, product_id:int, unit_id:int, qty:float}>
	 * @throws \InvalidArgumentException bila items kosong / baris tidak dikenal / qty tidak sah / melebihi sisa.
	 */
	private function resolveLines( ?array $requested, array $sale_items, array $sale ): array {
		// items null (tidak diisi) → seluruh SISA BERSIH penjualan
		// (T5, 0.17.15: terjual − terkirim − diretur per baris).
		// Dulu qty penuh baris asal, yang sesudah pengiriman
		// sebagian / retur sebagian selalu ditolak cek kumulatif;
		// kini SJ tanpa items mengirim tepat sisa yang masih boleh
		// dikirim. Tetap lewat cek kumulatif yang sama di bawah.
		if ( $requested === null ) {
			$remaining_net = $this->remainingQtyBySaleItem( (int) $sale['id'] );
			$requested = [];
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
			if ( count( $requested ) === 0 ) {
				throw new \InvalidArgumentException( 'Tidak ada sisa barang yang bisa dikirim untuk penjualan ini — semua qty sudah terkirim atau diretur.' );
			}
		}

		if ( count( $requested ) === 0 ) {
			throw new \InvalidArgumentException( 'Surat jalan harus memuat minimal 1 baris barang — isi qty yang dikirim.' );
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
