<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_025_SaleReturns;
use SagaraBaja\Core\Database\Migrations\Migration_026_DeliveryNoteItems;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;
use SagaraBaja\Modules\Sales\Services\DeliveryNotePrintService;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Services\SaleReturnService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * Gelombang 4 (0.17.11) — Pengiriman & dokumen (S8/S9).
 *
 * Aturan yang dibuktikan di sini (keputusan user 8 Des 2026 butir 7:
 * "pengiriman sebagian diizinkan; kirim sebelum bayar hanya untuk
 * Kasbon/Mitra disetujui; surat jalan ikut batal bila penjualan batal"):
 * - SJ sebagian: satu penjualan boleh punya beberapa SJ aktif; tiap
 *   SJ memuat barisnya sendiri (sb_delivery_note_items) dan cetakan
 *   hanya menampilkan item SJ itu; qty kumulatif terkirim per baris
 *   tidak boleh melebihi qty terjual.
 * - Gerbang kirim sebelum lunas: penjualan 'terbit' belum lunas
 *   hanya boleh dibuatkan SJ bila Kasbon (baris pembayaran metode
 *   'kasbon') atau pelanggan Mitra; selain itu ditolak.
 * - Checkout POS kasbon mencatat baris kasbon sebesar grand_total
 *   (tanpa itu kasbon POS tidak bisa dikenali gerbang di atas).
 * - Void penjualan → semua SJ aktif ikut batal dengan alasan sama.
 * - FKP penjualan batal menampilkan cap BATAL (nota sudah begitu).
 * - Handler cetak SJ menolak SJ 'issued' atas penjualan batal.
 * - Retur tukar penuh (T1: lunas tukar saja) TIDAK membatalkan SJ (pengiriman itu benar terjadi;
 *   retur adalah koreksi tersendiri — lihat PROGRESS.md Gel.4).
 */
class Gelombang4Test {
	private SaleService $svc;
	private DeliveryNoteService $notes;
	private SaleReturnService $returns;
	private StockService $stock;
	private NumberingService $numbering;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();

		$wpdb->insert( $wpdb->prefix . 'sb_units', [
			'id'   => 1,
			'code' => 'BTM',
			'name' => 'Batang',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id'        => 1,
			'code'      => 'PLG-0001',
			'name'      => 'Pelanggan Uji',
			'phone'     => '081200000001',
			'address'   => 'Jl. Uji No. 1',
			'is_active' => 1,
			'is_special' => 0,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id'        => 2,
			'code'      => 'PLG-0002',
			'name'      => 'Toko Mitra Uji',
			'phone'     => '081200000002',
			'address'   => 'Jl. Mitra No. 2',
			'is_active' => 1,
			'is_special' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id'           => 1,
			'sku'          => 'BJA-001',
			'name'         => 'Besi Beton Polos 8mm',
			'base_unit_id' => 1,
			'cost_price'   => 40000,
			'sell_price_retail' => 50000,
			'is_active'    => 1,
			'status'       => 'active',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id'           => 2,
			'sku'          => 'BJA-002',
			'name'         => 'Besi Beton Polos 10mm',
			'base_unit_id' => 1,
			'cost_price'   => 60000,
			'status'       => 'active',
		] );

		( new Migration_025_SaleReturns( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_026_DeliveryNoteItems( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$this->numbering = new NumberingService( $wpdb );
		$this->stock     = new StockService( $wpdb );
		$this->svc       = new SaleService( $wpdb, $this->numbering, $this->stock );
		$this->notes     = new DeliveryNoteService( $wpdb, $this->numbering );
		$this->returns   = new SaleReturnService( $wpdb, $this->numbering, $this->stock, $this->svc );

		$this->stock->add_stock( 1, 1, 1000.0, 'initial_stock', 'SEED/G4-001', 1, 40000, 'Stok Awal Testing' );
		$this->stock->add_stock( 2, 1, 1000.0, 'initial_stock', 'SEED/G4-002', 1, 60000, 'Stok Awal Testing' );

		$this->test_migrasi_026_membuat_tabel_baris_sj();
		$this->test_sj_sebagian_lalu_sj_sisa();
		$this->test_qty_kumulatif_melebihi_terjual_ditolak();
		$this->test_sj_tanpa_items_memuat_seluruh_penjualan();
		$this->test_parse_items_input();
		$this->test_gerbang_sj_terbit_belum_bayar_ditolak();
		$this->test_gerbang_sj_kasbon_lolos();
		$this->test_gerbang_sj_mitra_lolos();
		$this->test_gerbang_sj_lunas_lolos();
		$this->test_checkout_kasbon_pos_mencatat_baris_kasbon();
		$this->test_void_penjualan_sj_aktif_ikut_batal();
		$this->test_void_penjualan_dua_sj_sebagian_keduanya_batal();
		$this->test_fkp_penjualan_batal_menampilkan_batal();
		$this->test_cetak_sj_penjualan_batal_ditolak();
		$this->test_retur_penuh_tidak_membatalkan_sj();
	}

	/**
	 * Penjualan 2 baris, terbit: A 10 × Rp50.000 + B 5 × Rp20.000
	 * = Rp600.000.
	 */
	private function sale_2baris( int $customer_id = 1, string $invoice_type = 'non_resmi' ): int {
		$id = $this->svc->createDraft( [
			'invoice_type'    => $invoice_type,
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => $customer_id,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 10, 'unit_price' => 50000, 'discount_amount' => 0 ],
				[ 'product_id' => 2, 'unit_id' => 1, 'qty' => 5, 'unit_price' => 20000, 'discount_amount' => 0 ],
			],
		] );
		$this->svc->publish( $id );
		return $id;
	}

	/** [id baris A, id baris B] dari penjualan. */
	private function item_ids( int $sale_id ): array {
		$items = $this->svc->getItems( $sale_id );
		return [ (int) $items[0]['id'], (int) $items[1]['id'] ];
	}

	// 0.17.89: gerbang SJ hanya lolos bila lunas (uang nyata penuh) —
	// kasbon tidak lagi membuka gerbang, jadi helper ini melunasi tunai.
	private function lunas_penuh( int $sale_id ): void {
		$sale = $this->svc->find( $sale_id );
		$this->svc->addPayment( $sale_id, [ 'method' => 'tunai', 'amount' => (int) $sale['grand_total'], 'created_by' => 1 ] );
	}

	private function note_data( ?array $items = null ): array {
		// 0.17.21: SJ wajib ID master kendaraan + Driver.
		global $wpdb;
		if ( ! $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sb_vehicles WHERE id = %d", 1 ), ARRAY_A ) ) {
			$wpdb->insert( $wpdb->prefix . 'sb_vehicles', [ 'id' => 1, 'name' => 'Truk Engkel', 'type' => 'Truk', 'plate_no' => 'B 9413 FUD', 'is_active' => 1 ] );
		}
		if ( ! $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sb_employees WHERE id = %d", 1 ), ARRAY_A ) ) {
			$wpdb->insert( $wpdb->prefix . 'sb_employees', [ 'id' => 1, 'employee_code' => 'KRY-0001', 'name' => 'Aziz', 'position' => 'Driver', 'is_active' => 1 ] );
		}
		$data = [ 'vehicle_id' => 1, 'driver_employee_id' => 1 ];
		if ( $items !== null ) {
			$data['items'] = $items;
		}
		return $data;
	}

	private function store_fixture(): array {
		return [
			'store_name'    => 'Sagara Baja',
			'store_tagline' => 'Toko Material & Logistik Bangunan',
			'store_address' => 'Jl. Raya Bantar Gebang No 53, Setu, Bekasi',
			'store_phone'   => '082127920930',
			'store_email'   => '',
		];
	}

	/** 1) Migrasi 026 membuat tabel baris SJ. */
	private function test_migrasi_026_membuat_tabel_baris_sj(): void {
		global $wpdb;
		( new Migration_026_DeliveryNoteItems( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$creates = array_filter( $wpdb->queries, static fn ( string $q ): bool => stripos( $q, 'CREATE TABLE IF NOT EXISTS' ) !== false && stripos( $q, 'delivery_note_items' ) !== false );
		assert( count( $creates ) >= 1, 'Migration_026 harus membuat tabel sb_delivery_note_items.' );
		$joined = implode( ' ', $creates );
		foreach ( [ 'delivery_note_id', 'sale_item_id', 'product_id', 'unit_id', '`qty`' ] as $col ) {
			assert( str_contains( $joined, $col ), "Tabel baris SJ harus punya kolom {$col}. Query: {$joined}" );
		}
		echo "  [PASS] test_migrasi_026_membuat_tabel_baris_sj\n";
	}

	/** 2) SJ sebagian (A 4 dari 10), lalu SJ sisa (A 6 + B 5). */
	private function test_sj_sebagian_lalu_sj_sisa(): void {
		$sale_id = $this->sale_2baris();
		$this->lunas_penuh( $sale_id );
		[ $item_a, $item_b ] = $this->item_ids( $sale_id );

		$note1 = $this->notes->create( $sale_id, $this->note_data( [ [ 'sale_item_id' => $item_a, 'qty' => 4 ] ] ), 1 );
		$lines1 = $this->notes->getItems( (int) $note1['id'] );
		assert( count( $lines1 ) === 1, 'SJ sebagian harus punya tepat 1 baris. Dapat: ' . count( $lines1 ) );
		assert( (int) $lines1[0]['sale_item_id'] === $item_a && (float) $lines1[0]['qty'] === 4.0, 'Baris SJ pertama harus A qty 4.' );
		assert( count( $this->notes->listActiveBySale( $sale_id ) ) === 1, 'Setelah SJ pertama harus ada 1 SJ aktif.' );

		// Cetakan SJ pertama hanya memuat item SJ itu (bukan seluruh penjualan).
		$sale = $this->svc->find( $sale_id );
		$html = ( new DeliveryNotePrintService() )->render( $note1, $sale, $lines1, $this->store_fixture(), null, 'Dita' );
		assert( str_contains( $html, '4 Batang' ), 'Cetakan SJ sebagian harus memuat qty SJ itu (4 Batang).' );
		assert( ! str_contains( $html, '10 Batang' ), 'Cetakan SJ sebagian TIDAK boleh memuat qty terjual penuh (10 Batang).' );
		assert( ! str_contains( $html, 'Besi Beton Polos 10mm' ), 'Cetakan SJ sebagian TIDAK boleh memuat barang yang tidak dikirim (produk B).' );
		assert( str_contains( $html, '<strong>4</strong>' ), 'Total Item cetakan harus dihitung dari baris SJ (4).' );

		// SJ sisa: A 6 (melengkapi 10) + B 5 (penuh).
		$note2 = $this->notes->create( $sale_id, $this->note_data( [
			[ 'sale_item_id' => $item_a, 'qty' => 6 ],
			[ 'sale_item_id' => $item_b, 'qty' => 5 ],
		] ), 1 );
		assert( count( $this->notes->getItems( (int) $note2['id'] ) ) === 2, 'SJ sisa harus punya 2 baris.' );
		assert( count( $this->notes->listActiveBySale( $sale_id ) ) === 2, 'Satu penjualan boleh punya 2 SJ aktif (pengiriman sebagian).' );
		$shipped = $this->notes->shippedQtyBySaleItem( $sale_id );
		assert( ( $shipped[ $item_a ] ?? 0.0 ) === 10.0 && ( $shipped[ $item_b ] ?? 0.0 ) === 5.0, 'Qty terkirim kumulatif harus sama dengan qty terjual (A 10, B 5).' );
		assert( $this->notes->remainingQtyBySaleItem( $sale_id ) === [ $item_a => 0.0, $item_b => 0.0 ], 'Sisa kirim harus 0 untuk kedua baris.' );
		echo "  [PASS] test_sj_sebagian_lalu_sj_sisa\n";
	}

	/** 3) Qty kumulatif melebihi terjual ditolak. */
	private function test_qty_kumulatif_melebihi_terjual_ditolak(): void {
		$sale_id = $this->sale_2baris();
		$this->lunas_penuh( $sale_id );
		[ $item_a ] = $this->item_ids( $sale_id );

		$thrown = false;
		try {
			$this->notes->create( $sale_id, $this->note_data( [ [ 'sale_item_id' => $item_a, 'qty' => 11 ] ] ), 1 );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
			assert( str_contains( $e->getMessage(), 'sisa' ), 'Pesan harus menyebut sisa yang bisa dikirim. Dapat: ' . $e->getMessage() );
		}
		assert( $thrown, 'SJ qty 11 atas terjual 10 harus ditolak.' );

		$this->notes->create( $sale_id, $this->note_data( [ [ 'sale_item_id' => $item_a, 'qty' => 10 ] ] ), 1 );
		$thrown = false;
		try {
			$this->notes->create( $sale_id, $this->note_data( [ [ 'sale_item_id' => $item_a, 'qty' => 1 ] ] ), 1 );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'SJ kedua atas baris yang sudah terkirim penuh harus ditolak.' );
		assert( count( $this->notes->listActiveBySale( $sale_id ) ) === 1, 'Penolakan tidak boleh menambah SJ.' );
		echo "  [PASS] test_qty_kumulatif_melebihi_terjual_ditolak\n";
	}

	/** 4) Tanpa 'items', SJ memuat seluruh isi penjualan (perilaku lama). */
	private function test_sj_tanpa_items_memuat_seluruh_penjualan(): void {
		$sale_id = $this->sale_2baris();
		$this->lunas_penuh( $sale_id );
		[ $item_a, $item_b ] = $this->item_ids( $sale_id );

		$note = $this->notes->create( $sale_id, $this->note_data(), 1 );
		$lines = $this->notes->getItems( (int) $note['id'] );
		assert( count( $lines ) === 2, 'SJ tanpa items harus memuat 2 baris penjualan.' );
		$qty = [];
		foreach ( $lines as $line ) {
			$qty[ (int) $line['sale_item_id'] ] = (float) $line['qty'];
		}
		assert( ( $qty[ $item_a ] ?? 0.0 ) === 10.0 && ( $qty[ $item_b ] ?? 0.0 ) === 5.0, 'SJ tanpa items harus memuat qty penuh tiap baris (A 10, B 5).' );
		echo "  [PASS] test_sj_tanpa_items_memuat_seluruh_penjualan\n";
	}

	/** 5) Parse isian item dari form. */
	private function test_parse_items_input(): void {
		assert( DeliveryNoteService::parseItemsInput( null ) === null, 'Tanpa isian items, parse harus null (seluruh penjualan).' );
		assert( DeliveryNoteService::parseItemsInput( 'bukan-array' ) === [], 'Isian items bukan array harus [] (ditolak service sebagai tanpa baris).' );
		$parsed = DeliveryNoteService::parseItemsInput( [ 12 => [ 'qty' => '3' ], 15 => [ 'qty' => '0' ], 17 => [ 'qty' => '2.5' ] ] );
		assert( $parsed === [ [ 'sale_item_id' => 12, 'qty' => 3.0 ], [ 'sale_item_id' => 17, 'qty' => 2.5 ] ], 'Parse harus memakai sale_item_id dari kunci + qty, dan mengabaikan qty 0. Dapat: ' . var_export( $parsed, true ) );
		echo "  [PASS] test_parse_items_input\n";
	}

	/** 6) Gerbang: 'terbit' belum bayar, bukan Kasbon/Mitra → ditolak. */
	private function test_gerbang_sj_terbit_belum_bayar_ditolak(): void {
		$sale_id = $this->sale_2baris(); // Biasa, tanpa pembayaran.
		$thrown = false;
		try {
			$this->notes->create( $sale_id, $this->note_data(), 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
			assert( str_contains( $e->getMessage(), 'ditahan sampai penjualan' ) && str_contains( $e->getMessage(), 'lunas' ), 'Pesan penolakan harus menyebut surat jalan ditahan sampai lunas. Dapat: ' . $e->getMessage() );
		}
		assert( $thrown, 'SJ atas penjualan terbit belum bayar (bukan Kasbon/Mitra) harus ditolak.' );
		assert( $this->notes->listBySale( $sale_id ) === [], 'Penolakan tidak boleh meninggalkan SJ.' );
		echo "  [PASS] test_gerbang_sj_terbit_belum_bayar_ditolak\n";
	}

	/** 7) Gerbang 0.17.89: kasbon penuh TIDAK membuka surat jalan. */
	private function test_gerbang_sj_kasbon_lolos(): void {
		$sale_id = $this->sale_2baris();
		$this->svc->addPayment( $sale_id, [ 'method' => 'kasbon', 'amount' => 600000, 'created_by' => 1 ] );
		$thrown = false;
		try {
			$this->notes->create( $sale_id, $this->note_data(), 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
			assert( str_contains( $e->getMessage(), 'ditahan sampai penjualan' ), 'Pesan harus menyebut surat jalan ditahan sampai lunas. Dapat: ' . $e->getMessage() );
		}
		assert( $thrown, 'SJ atas penjualan kasbon penuh (belum lunas uang nyata) harus ditolak.' );
		assert( $this->notes->listBySale( $sale_id ) === [], 'Penolakan tidak boleh meninggalkan SJ.' );
		echo "  [PASS] test_gerbang_sj_kasbon_lolos\n";
	}

	/** 8) Gerbang 0.17.89: pelanggan Mitra belum bayar TIDAK membuka SJ. */
	private function test_gerbang_sj_mitra_lolos(): void {
		$sale_id = $this->sale_2baris( 2 ); // Pelanggan Mitra, tanpa pembayaran.
		$thrown = false;
		try {
			$this->notes->create( $sale_id, $this->note_data(), 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
			assert( str_contains( $e->getMessage(), 'ditahan sampai penjualan' ), 'Pesan harus menyebut surat jalan ditahan sampai lunas. Dapat: ' . $e->getMessage() );
		}
		assert( $thrown, 'SJ Mitra belum bayar harus ditolak.' );
		assert( $this->notes->listBySale( $sale_id ) === [], 'Penolakan tidak boleh meninggalkan SJ.' );
		echo "  [PASS] test_gerbang_sj_mitra_lolos\n";
	}

	/** 9) Gerbang: penjualan lunas → lolos (pelanggan Biasa). */
	private function test_gerbang_sj_lunas_lolos(): void {
		$sale_id = $this->sale_2baris();
		$this->svc->addPayment( $sale_id, [ 'method' => 'tunai', 'amount' => 600000, 'created_by' => 1 ] );
		assert( $this->svc->find( $sale_id )['status'] === 'lunas', 'Penjualan harus lunas setelah bayar penuh.' );
		$note = $this->notes->create( $sale_id, $this->note_data(), 1 );
		assert( $note['status'] === 'issued', 'SJ penjualan lunas harus terbit.' );
		echo "  [PASS] test_gerbang_sj_lunas_lolos\n";
	}

	/** 10) Checkout POS kasbon mencatat baris kasbon (jejak gerbang). */
	private function test_checkout_kasbon_pos_mencatat_baris_kasbon(): void {
		// Audit sisa T1: kasbon POS langsung hanya Owner.
		$GLOBALS['_mock_caps'] = [ 'sb_manage_cost_price' => true ];
		$data = [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		];
		// Jalur POS: method kasbon, nominal 0 (tanpa pos_checkout —
		// gerbang shift tidak relevan di sini).
		$sale_id = $this->svc->checkout( $data, [ 'method' => 'kasbon', 'amount' => 0, 'created_by' => 1 ] );
		$sale = $this->svc->find( $sale_id );
		assert( $sale['status'] === 'terbit', 'Checkout kasbon harus tetap terbit.' );
		assert( (int) $sale['paid_amount'] === 0, 'Checkout kasbon tidak boleh menambah paid_amount.' );
		$payments = $this->svc->getPayments( $sale_id );
		assert( count( $payments ) === 1 && $payments[0]['method'] === 'kasbon' && (int) $payments[0]['amount'] === 100000, 'Checkout kasbon harus mencatat 1 baris kasbon sebesar grand_total (100.000). Dapat: ' . var_export( $payments, true ) );
		// 0.17.89: baris kasbon saja TIDAK membuka surat jalan — barang
		// hanya boleh jalan sesudah uang nyata lunas.
		$thrown = false;
		try {
			$this->notes->create( $sale_id, $this->note_data(), 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'SJ atas checkout kasbon POS (belum lunas) harus ditolak.' );
		$GLOBALS['_mock_caps'] = [];
		echo "  [PASS] test_checkout_kasbon_pos_mencatat_baris_kasbon\n";
	}

	/** 11) Void penjualan → SJ aktif ikut batal, alasan sama. */
	private function test_void_penjualan_sj_aktif_ikut_batal(): void {
		global $wpdb;
		$sale_id = $this->sale_2baris();
		$this->lunas_penuh( $sale_id );
		$note = $this->notes->create( $sale_id, $this->note_data(), 1 );

		// 0.17.89: SJ hanya terbit sesudah lunas, sementara void
		// penjualan hanya boleh atas 'terbit' — simulasikan data lama
		// (SJ terbit, status dikembalikan) untuk menguji kaskade void SJ.
		$wpdb->update( $wpdb->prefix . 'sb_sales', [ 'status' => 'terbit' ], [ 'id' => $sale_id ] );

		$this->svc->void( $sale_id, 'Pelanggan membatalkan pesanan', 1 );
		assert( $this->svc->find( $sale_id )['status'] === 'batal', 'Penjualan harus batal.' );
		$voided = $this->notes->find( (int) $note['id'] );
		assert( $voided['status'] === 'void', 'SJ aktif harus ikut batal saat penjualan di-void.' );
		assert( $voided['void_reason'] === 'Pelanggan membatalkan pesanan', 'Alasan void SJ harus sama dengan alasan void penjualan.' );
		assert( $this->notes->findActiveBySale( $sale_id ) === null, 'Tidak boleh ada SJ aktif setelah penjualan batal.' );

		// Cetakan SJ void memuat penanda DIBATALKAN.
		$html = ( new DeliveryNotePrintService() )->render( $voided, $this->svc->find( $sale_id ), $this->notes->getItems( (int) $note['id'] ), $this->store_fixture(), null, 'Dita' );
		assert( str_contains( $html, 'DIBATALKAN' ) && str_contains( $html, 'Pelanggan membatalkan pesanan' ), 'Cetakan SJ void harus memuat DIBATALKAN + alasannya.' );
		echo "  [PASS] test_void_penjualan_sj_aktif_ikut_batal\n";
	}

	/** 12) Void penjualan → SEMUA SJ sebagian ikut batal. */
	private function test_void_penjualan_dua_sj_sebagian_keduanya_batal(): void {
		global $wpdb;
		$sale_id = $this->sale_2baris();
		$this->lunas_penuh( $sale_id );
		[ $item_a, $item_b ] = $this->item_ids( $sale_id );
		$note1 = $this->notes->create( $sale_id, $this->note_data( [ [ 'sale_item_id' => $item_a, 'qty' => 4 ] ] ), 1 );
		$note2 = $this->notes->create( $sale_id, $this->note_data( [ [ 'sale_item_id' => $item_b, 'qty' => 5 ] ] ), 1 );
		// 0.17.89: simulasi data lama, lihat test void pertama.
		$wpdb->update( $wpdb->prefix . 'sb_sales', [ 'status' => 'terbit' ], [ 'id' => $sale_id ] );
		assert( count( $this->notes->listActiveBySale( $sale_id ) ) === 2, 'Harus ada 2 SJ aktif sebelum void.' );

		$this->svc->void( $sale_id, 'Pesanan dibatalkan toko', 1 );
		assert( $this->notes->find( (int) $note1['id'] )['status'] === 'void', 'SJ sebagian pertama harus ikut batal.' );
		assert( $this->notes->find( (int) $note2['id'] )['status'] === 'void', 'SJ sebagian kedua harus ikut batal.' );
		assert( $this->notes->find( (int) $note2['id'] )['void_reason'] === 'Pesanan dibatalkan toko', 'Alasan void SJ kedua harus sama.' );
		echo "  [PASS] test_void_penjualan_dua_sj_sebagian_keduanya_batal\n";
	}

	/** 13) FKP penjualan batal menampilkan cap BATAL; nota juga. */
	private function test_fkp_penjualan_batal_menampilkan_batal(): void {
		$sale_id = $this->sale_2baris( 1, 'resmi' );
		// 0.17.89: void hanya atas 'terbit' — penjualan ini belum dibayar.
		$this->svc->void( $sale_id, 'Faktur salah pelanggan', 1 );
		$sale = $this->svc->find( $sale_id );
		$items = $this->svc->getItems( $sale_id );
		$payments = $this->svc->getPayments( $sale_id );

		$html = ( new PdfInvoiceService() )->render( $sale, $items, $payments, $this->store_fixture(), null, 'Dita' );
		assert( str_contains( $html, '>BATAL<' ), 'FKP penjualan batal harus menampilkan cap BATAL.' );
		assert( str_contains( $html, 'Dibatalkan:' ) && str_contains( $html, 'Faktur salah pelanggan' ), 'FKP batal harus menampilkan alasan pembatalan.' );
		assert( str_contains( $html, 'BELUM BAYAR' ), 'Cap status bayar FKP batal tetap dari uang nyata (kasbon diabaikan → BELUM BAYAR).' );

		// Nota (non-resmi) atas penjualan batal tetap menampilkan badge BATAL.
		$sale_id2 = $this->sale_2baris( 1, 'non_resmi' );
		$this->svc->void( $sale_id2, 'Nota salah input', 1 );
		$html_nota = ( new PdfInvoiceService() )->render( $this->svc->find( $sale_id2 ), $this->svc->getItems( $sale_id2 ), [], $this->store_fixture(), null, 'Dita' );
		assert( str_contains( $html_nota, '>BATAL<' ), 'Nota penjualan batal harus menampilkan badge BATAL.' );

		// FKP penjualan terbit (tidak batal) TIDAK boleh menampilkan BATAL.
		$sale_id3 = $this->sale_2baris( 1, 'resmi' );
		$html_ok = ( new PdfInvoiceService() )->render( $this->svc->find( $sale_id3 ), $this->svc->getItems( $sale_id3 ), [], $this->store_fixture(), null, 'Dita' );
		assert( ! str_contains( $html_ok, '>BATAL<' ), 'FKP penjualan terbit tidak boleh menampilkan BATAL.' );
		echo "  [PASS] test_fkp_penjualan_batal_menampilkan_batal\n";
	}

	/** 14) Handler cetak SJ menolak SJ 'issued' atas penjualan batal. */
	private function test_cetak_sj_penjualan_batal_ditolak(): void {
		global $wpdb;
		$sale_id = $this->sale_2baris();
		$this->lunas_penuh( $sale_id );
		$note = $this->notes->create( $sale_id, $this->note_data(), 1 );

		// Simulasikan data lama sebelum Gel.4 (tanpa kaskade void):
		// penjualan batal, SJ-nya masih 'issued'.
		$wpdb->update( $wpdb->prefix . 'sb_sales', [ 'status' => 'batal' ], [ 'id' => $sale_id ] );

		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps'] = [ 'sb_view_sales' => true ];
		$_GET = [ 'id' => (int) $note['id'], '_wpnonce' => wp_create_nonce( 'sb_print_sj_' . $note['id'] ) ];
		$_REQUEST = $_GET;
		$thrown = false;
		try {
			SalesFrontend::handlePrintDeliveryNote();
		} catch ( \SB_Test_Wp_Die_Exception $e ) {
			$thrown = true;
			assert( str_contains( $e->getMessage(), 'tidak sah' ), 'wp_die harus menyebut SJ tidak sah. Dapat: ' . $e->getMessage() );
		}
		assert( $thrown, 'Cetak SJ issued atas penjualan batal harus ditolak (wp_die).' );
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_logged_in'] = false;
		$_GET = [];
		$_REQUEST = [];
		echo "  [PASS] test_cetak_sj_penjualan_batal_ditolak\n";
	}

	/** 15) Retur tukar penuh TIDAK membatalkan SJ (keputusan Gel.4 + T1). */
	private function test_retur_penuh_tidak_membatalkan_sj(): void {
		$sale_id = $this->sale_2baris();
		$this->lunas_penuh( $sale_id );
		[ $item_a, $item_b ] = $this->item_ids( $sale_id );
		$note = $this->notes->create( $sale_id, $this->note_data(), 1 );
		$stock_a = $this->stock->get_balance( 1, 1 );
		$stock_b = $this->stock->get_balance( 2, 1 );

		// Nilai retur penuh Rp600.000 ditukar 12 batang produk 1
		// (harga master Rp50.000) — uang tidak kembali.
		$today = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )->format( 'Y-m-d' );
		$return_id = $this->returns->createExchange( [
			'sale_id'       => $sale_id,
			'return_date'   => $today,
			'created_by'    => 1,
			'reason'        => 'Barang dikembalikan semua, tukar',
			'items'         => [
				[ 'sale_item_id' => $item_a, 'qty' => 10, 'condition' => 'baik' ],
				[ 'sale_item_id' => $item_b, 'qty' => 5, 'condition' => 'baik' ],
			],
			'replacements'  => [ [ 'product_id' => 1, 'qty' => 12 ] ],
		] );
		assert( $return_id > 0, 'Retur tukar penuh harus tercatat.' );
		$retur = $this->returns->find( $return_id );
		assert( (int) $retur['total_amount'] === 600000 && (int) $retur['refund_cash_amount'] === 0, 'Nilai tukar penuh 600000, refund 0.' );
		assert( $this->svc->find( $sale_id )['status'] === 'lunas', "Penjualan tetap 'lunas' sesudah tukar penuh (bukan diretur)." );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_a + 10.0 - 12.0, 'Stok A: kembali 10, pengganti keluar 12.' );
		assert( $this->stock->get_balance( 2, 1 ) === $stock_b + 5.0, 'Stok B kembali 5.' );
		assert( $this->notes->find( (int) $note['id'] )['status'] === 'issued', 'SJ TIDAK ikut batal saat penjualan diretur tukar penuh — pengiriman itu benar terjadi.' );
		echo "  [PASS] test_retur_penuh_tidak_membatalkan_sj\n";
	}
}
