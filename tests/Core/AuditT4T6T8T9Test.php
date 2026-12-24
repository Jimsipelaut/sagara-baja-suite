<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_026_DeliveryNoteItems;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * AuditT4T6T8T9Test — perbaikan T4 + T6 + T8 + T9 audit logika
 * 8 Des 2026 (0.17.16).
 *
 * T4: gerbang SJ sebelum lunas memperhitungkan sisa tagihan vs
 * kasbon tercatat + batas kredit pelanggan. Kasbon Rp1 untuk
 * tagihan besar ditolak; sisa dalam batas kredit lolos; Mitra
 * tanpa batas kredit diatur tetap lolos (perilaku lama), Mitra
 * dengan batas diatur terikat batas itu; lunas selalu lolos.
 * Form Catat Pembayaran front-end menawarkan metode kasbon.
 * T6: harga divalidasi per satuan yang dikirim (harga tier ×
 * faktor konversi ke satuan dasar) — 1 ikat berharga per batang
 * ditolak; satuan tanpa konversi ditolak; produk nonaktif dan
 * produk tidak ditemukan ditolak di service.
 * T8: diskon header PO negatif / melebihi subtotal ditolak di
 * buat dan ubah draft (ditolak, bukan di-clamp).
 * T9: satuan PO tanpa konversi ke satuan dasar ditolak sejak
 * draft; tombol Batalkan tampil untuk PO disetujui yang belum
 * ada penerimaan (service sudah mengizinkan batal dari sana).
 */
class AuditT4T6T8T9Test {
	private SaleService $svc;
	private DeliveryNoteService $notes;
	private PurchaseOrderService $pos;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$this->seed( $wpdb );

		$numbering   = new NumberingService( $wpdb );
		$stock       = new StockService( $wpdb );
		$this->svc   = new SaleService( $wpdb, $numbering, $stock );
		$this->notes = new DeliveryNoteService( $wpdb, $numbering );
		$this->pos   = new PurchaseOrderService( $wpdb, $numbering, new SupplierRepository( $wpdb ) );

		$stock->add_stock( 1, 1, 1000.0, 'initial_stock', 'SEED/T4-001', 1, 40000, 'Stok Awal Testing' );

		// T4 — gerbang SJ vs kasbon + batas kredit.
		$this->test_kasbon_rp1_tidak_membuka_gerbang_sj();
		$this->test_sisa_dalam_batas_kredit_lolos();
		$this->test_kasbon_plus_batas_kredit_menutup_sisa();
		$this->test_mitra_tanpa_batas_kredit_tetap_lolos();
		$this->test_mitra_dengan_batas_kredit_terikat_batas();
		$this->test_lunas_selalu_lolos();
		$this->test_form_pembayaran_frontend_menawarkan_kasbon();

		// T6 — harga per satuan + produk nonaktif.
		$this->test_harga_ikat_per_batang_ditolak();
		$this->test_harga_ikat_sesuai_faktor_lolos();
		$this->test_satuan_tanpa_konversi_ditolak_di_harga();
		$this->test_produk_nonaktif_ditolak();
		$this->test_produk_tidak_ditemukan_ditolak();

		// T8 — diskon header PO.
		$this->test_diskon_header_po_negatif_ditolak();
		$this->test_diskon_header_po_melebihi_subtotal_ditolak();
		$this->test_diskon_baris_po_negatif_ditolak();
		$this->test_diskon_po_sah_tetap_lolos();

		// T9 — konversi satuan PO + tombol batal disetujui.
		$this->test_po_satuan_tanpa_konversi_ditolak_sejak_draft();
		$this->test_po_satuan_berkonversi_lolos();
		$this->test_po_disetujui_bisa_dibatalkan_dan_tombolnya_tampil();
	}

	private function seed( $wpdb ): void {
		foreach ( [
			[ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ],
			[ 'id' => 2, 'code' => 'IKT', 'name' => 'Ikat' ],
			[ 'id' => 3, 'code' => 'SAK', 'name' => 'Sak' ],
		] as $unit ) {
			$wpdb->insert( $wpdb->prefix . 'sb_units', $unit );
		}
		// 1 ikat = 25 batang (global). Sak sengaja tanpa konversi.
		$wpdb->insert( $wpdb->prefix . 'sb_unit_conversions', [
			'id'           => 1,
			'product_id'   => null,
			'from_unit_id' => 2,
			'to_unit_id'   => 1,
			'multiplier'   => 25.0,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [
			'id' => 1, 'code' => 'GDG-UTAMA', 'name' => 'Gudang Utama', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [
			'id' => 1, 'code' => 'SUP-001', 'name' => 'PT Krakatau Steel', 'phone' => '021-999', 'is_active' => 1,
		] );
		foreach ( [
			[ 'id' => 1, 'code' => 'PLG-0001', 'name' => 'Biasa Tanpa Limit',    'is_special' => 0, 'credit_limit' => 0 ],
			[ 'id' => 2, 'code' => 'PLG-0002', 'name' => 'Biasa Limit 700rb',    'is_special' => 0, 'credit_limit' => 700000 ],
			[ 'id' => 3, 'code' => 'PLG-0003', 'name' => 'Mitra Tanpa Limit',    'is_special' => 1, 'credit_limit' => 0 ],
			[ 'id' => 4, 'code' => 'PLG-0004', 'name' => 'Mitra Limit 100rb',    'is_special' => 1, 'credit_limit' => 100000 ],
			[ 'id' => 5, 'code' => 'PLG-0005', 'name' => 'Biasa Limit 300rb',    'is_special' => 0, 'credit_limit' => 300000 ],
		] as $customer ) {
			$wpdb->insert( $wpdb->prefix . 'sb_customers', $customer + [
				'phone' => '08120000000' . $customer['id'], 'address' => 'Jl. Uji No. ' . $customer['id'], 'is_active' => 1,
			] );
		}
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm', 'base_unit_id' => 1,
			'cost_price' => 40000, 'sell_price_retail' => 50000, 'sell_price_wholesale' => 48000,
			'sell_price_project' => 46000, 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 2, 'sku' => 'BJA-002', 'name' => 'Produk Sudah Nonaktif', 'base_unit_id' => 1,
			'cost_price' => 10000, 'sell_price_retail' => 20000, 'sell_price_wholesale' => 19000,
			'sell_price_project' => 18000, 'is_active' => 0,
		] );

		( new Migration_026_DeliveryNoteItems( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
	}

	/** Penjualan terbit 10 × Rp50.000 = Rp500.000 untuk pelanggan tsb. */
	private function sale_terbit( int $customer_id ): int {
		$id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => $customer_id,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 10, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$this->svc->publish( $id );
		return $id;
	}

	private function assert_sj_ditolak( int $sale_id, string $label ): \RuntimeException {
		$thrown = null;
		try {
			$this->notes->create( $sale_id, [], 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, "{$label}: SJ harus ditolak gerbang kirim." );
		assert( $this->notes->listBySale( $sale_id ) === [], "{$label}: penolakan tidak boleh meninggalkan SJ." );
		return $thrown;
	}

	// ── T4 ────────────────────────────────────────────────────────────────

	private function test_kasbon_rp1_tidak_membuka_gerbang_sj(): void {
		$sale_id = $this->sale_terbit( 1 ); // Biasa, limit 0, sisa 500.000.
		$this->svc->addPayment( $sale_id, [ 'method' => 'kasbon', 'amount' => 1, 'created_by' => 1 ] );
		$e = $this->assert_sj_ditolak( $sale_id, 'Kasbon Rp1' );
		assert( str_contains( $e->getMessage(), '500.000' ), 'Pesan harus menyebut sisa Rp 500.000. Dapat: ' . $e->getMessage() );
		assert( str_contains( $e->getMessage(), 'kasbon tercatat Rp 1' ), 'Pesan harus menyebut kasbon tercatat Rp 1. Dapat: ' . $e->getMessage() );
		echo "  [PASS] test_kasbon_rp1_tidak_membuka_gerbang_sj\n";
	}

	private function test_sisa_dalam_batas_kredit_lolos(): void {
		$sale_id = $this->sale_terbit( 2 ); // Limit 700.000 ≥ sisa 500.000, tanpa kasbon.
		$note = $this->notes->create( $sale_id, [], 1 );
		assert( $note['status'] === 'issued', 'SJ sisa dalam batas kredit harus terbit.' );
		echo "  [PASS] test_sisa_dalam_batas_kredit_lolos\n";
	}

	private function test_kasbon_plus_batas_kredit_menutup_sisa(): void {
		// Limit 300.000, sisa 500.000: kasbon 100.000 belum menutup
		// (100+300 < 500) → ditolak; tambah kasbon 150.000 lagi
		// (250+300 ≥ 500) → lolos.
		$sale_id = $this->sale_terbit( 5 );
		$this->svc->addPayment( $sale_id, [ 'method' => 'kasbon', 'amount' => 100000, 'created_by' => 1 ] );
		$this->assert_sj_ditolak( $sale_id, 'Kasbon+limit belum menutup sisa' );
		$this->svc->addPayment( $sale_id, [ 'method' => 'kasbon', 'amount' => 150000, 'created_by' => 1 ] );
		$note = $this->notes->create( $sale_id, [], 1 );
		assert( $note['status'] === 'issued', 'SJ kasbon+batas kredit menutup sisa harus terbit.' );
		echo "  [PASS] test_kasbon_plus_batas_kredit_menutup_sisa\n";
	}

	private function test_mitra_tanpa_batas_kredit_tetap_lolos(): void {
		$sale_id = $this->sale_terbit( 3 ); // Mitra, limit belum diatur (0).
		$note = $this->notes->create( $sale_id, [], 1 );
		assert( $note['status'] === 'issued', 'SJ Mitra tanpa batas kredit diatur harus tetap terbit (perilaku lama).' );
		echo "  [PASS] test_mitra_tanpa_batas_kredit_tetap_lolos\n";
	}

	private function test_mitra_dengan_batas_kredit_terikat_batas(): void {
		$sale_id = $this->sale_terbit( 4 ); // Mitra, limit 100.000 < sisa 500.000.
		$this->assert_sj_ditolak( $sale_id, 'Mitra melebihi batas kreditnya' );
		$this->svc->addPayment( $sale_id, [ 'method' => 'kasbon', 'amount' => 400000, 'created_by' => 1 ] );
		$note = $this->notes->create( $sale_id, [], 1 );
		assert( $note['status'] === 'issued', 'SJ Mitra kasbon 400rb + limit 100rb menutup sisa 500rb harus terbit.' );
		echo "  [PASS] test_mitra_dengan_batas_kredit_terikat_batas\n";
	}

	private function test_lunas_selalu_lolos(): void {
		$sale_id = $this->sale_terbit( 1 );
		$this->svc->addPayment( $sale_id, [ 'method' => 'tunai', 'amount' => 500000, 'created_by' => 1 ] );
		assert( $this->svc->find( $sale_id )['status'] === 'lunas', 'Penjualan harus lunas setelah bayar penuh.' );
		$note = $this->notes->create( $sale_id, [], 1 );
		assert( $note['status'] === 'issued', 'SJ penjualan lunas harus selalu terbit.' );
		echo "  [PASS] test_lunas_selalu_lolos\n";
	}

	private function test_form_pembayaran_frontend_menawarkan_kasbon(): void {
		$src = (string) file_get_contents( __DIR__ . '/../../modules/sales/Frontend/SalesFrontend.php' );
		assert(
			str_contains( $src, 'name="method" value="kasbon"' ),
			'Form Catat Pembayaran front-end harus menawarkan metode kasbon (pesan gerbang SJ menyuruh mencatat kasbon lewat form itu).'
		);
		echo "  [PASS] test_form_pembayaran_frontend_menawarkan_kasbon\n";
	}

	// ── T6 ────────────────────────────────────────────────────────────────

	private function test_harga_ikat_per_batang_ditolak(): void {
		// Payload audit: qty 1 ikat (=25 batang) harga per batang.
		$thrown = false;
		try {
			$this->svc->validateItemPrices( [
				[ 'product_id' => 1, 'unit_id' => 2, 'qty' => 1, 'unit_price' => 50000, 'price_tier' => 'retail' ],
			], false );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
			assert( str_contains( $e->getMessage(), '1.250.000' ), 'Pesan harus menyebut harga master per ikat Rp 1.250.000. Dapat: ' . $e->getMessage() );
		}
		assert( $thrown, 'Harga 1 ikat sebesar harga per batang harus ditolak tanpa cap edit harga.' );
		echo "  [PASS] test_harga_ikat_per_batang_ditolak\n";
	}

	private function test_harga_ikat_sesuai_faktor_lolos(): void {
		// Retail per ikat: 25 × 50.000; grosir: 25 × 48.000;
		// tanpa tier cocok proyek: 25 × 46.000. Semua bukan override.
		foreach ( [
			[ 'unit_price' => 1250000, 'price_tier' => 'retail' ],
			[ 'unit_price' => 1200000, 'price_tier' => 'wholesale' ],
			[ 'unit_price' => 1150000 ],
		] as $row ) {
			$overrides = $this->svc->validateItemPrices( [
				[ 'product_id' => 1, 'unit_id' => 2, 'qty' => 1 ] + $row,
			], false );
			assert( $overrides === [], 'Harga per ikat sesuai faktor harus lolos tanpa override. Dapat: ' . var_export( $overrides, true ) );
		}
		// Kontrol satuan dasar tidak berubah.
		$overrides = $this->svc->validateItemPrices( [
			[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 50000, 'price_tier' => 'retail' ],
		], false );
		assert( $overrides === [], 'Harga satuan dasar persis master harus tetap lolos.' );
		// Override sah dengan cap: tercatat terhadap harga per ikat.
		$overrides = $this->svc->validateItemPrices( [
			[ 'product_id' => 1, 'unit_id' => 2, 'qty' => 1, 'unit_price' => 1000000, 'price_tier' => 'retail' ],
		], true );
		assert( count( $overrides ) === 1 && $overrides[0]['master_price'] === 1250000 && $overrides[0]['edited_price'] === 1000000,
			'Override per ikat dengan cap harus tercatat master 1.250.000 → 1.000.000. Dapat: ' . var_export( $overrides, true ) );
		echo "  [PASS] test_harga_ikat_sesuai_faktor_lolos\n";
	}

	private function test_satuan_tanpa_konversi_ditolak_di_harga(): void {
		foreach ( [ false, true ] as $can_edit ) {
			$thrown = false;
			try {
				$this->svc->validateItemPrices( [
					[ 'product_id' => 1, 'unit_id' => 3, 'qty' => 1, 'unit_price' => 50000, 'price_tier' => 'retail' ],
				], $can_edit );
			} catch ( \InvalidArgumentException $e ) {
				$thrown = true;
				assert( str_contains( $e->getMessage(), 'konversi' ), 'Pesan harus menyebut konversi satuan. Dapat: ' . $e->getMessage() );
			}
			assert( $thrown, 'Satuan tanpa konversi ke satuan dasar harus ditolak (can_edit=' . var_export( $can_edit, true ) . ').' );
		}
		echo "  [PASS] test_satuan_tanpa_konversi_ditolak_di_harga\n";
	}

	private function test_produk_nonaktif_ditolak(): void {
		$thrown = false;
		try {
			$this->svc->validateItemPrices( [
				[ 'product_id' => 2, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 20000, 'price_tier' => 'retail' ],
			], true );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
			assert( str_contains( $e->getMessage(), 'tidak aktif' ), 'Pesan harus menyebut produk tidak aktif. Dapat: ' . $e->getMessage() );
		}
		assert( $thrown, 'Validasi harga produk nonaktif harus ditolak.' );

		$thrown = false;
		try {
			$this->svc->createDraft( [
				'invoice_type' => 'non_resmi', 'sale_date' => date( 'Y-m-d' ), 'warehouse_id' => 1,
				'cashier_user_id' => 1, 'customer_id' => 1,
				'items' => [ [ 'product_id' => 2, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 20000, 'discount_amount' => 0 ] ],
			] );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Draft penjualan produk nonaktif harus ditolak di service.' );
		echo "  [PASS] test_produk_nonaktif_ditolak\n";
	}

	private function test_produk_tidak_ditemukan_ditolak(): void {
		$thrown = false;
		try {
			$this->svc->createDraft( [
				'invoice_type' => 'non_resmi', 'sale_date' => date( 'Y-m-d' ), 'warehouse_id' => 1,
				'cashier_user_id' => 1, 'customer_id' => 1,
				'items' => [ [ 'product_id' => 999, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 20000, 'discount_amount' => 0 ] ],
			] );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
			assert( str_contains( $e->getMessage(), 'tidak ditemukan' ), 'Pesan harus menyebut produk tidak ditemukan. Dapat: ' . $e->getMessage() );
		}
		assert( $thrown, 'Draft penjualan produk karangan harus ditolak.' );
		echo "  [PASS] test_produk_tidak_ditemukan_ditolak\n";
	}

	// ── T8 ────────────────────────────────────────────────────────────────

	private function po_data( array $override = [] ): array {
		return array_merge( [
			'supplier_id'     => 1,
			'warehouse_id'    => 1,
			'po_date'         => date( 'Y-m-d' ),
			'expected_date'   => date( 'Y-m-d', strtotime( '+7 days' ) ),
			'discount_amount' => 0,
			'created_by'      => 7,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000, 'discount_amount' => 0 ],
			],
		], $override );
	}

	private function test_diskon_header_po_negatif_ditolak(): void {
		$thrown = false;
		try {
			$this->pos->createDraft( $this->po_data( [ 'discount_amount' => -2000000 ] ) );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
			assert( str_contains( $e->getMessage(), 'negatif' ), 'Pesan harus menyebut diskon negatif. Dapat: ' . $e->getMessage() );
		}
		assert( $thrown, 'PO diskon header -2.000.000 harus ditolak saat buat draft.' );

		$po_id  = $this->pos->createDraft( $this->po_data() );
		$thrown = false;
		try {
			$this->pos->updateDraft( $po_id, $this->po_data( [ 'discount_amount' => -1 ] ) );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Ubah draft PO ke diskon header negatif harus ditolak.' );
		assert( (int) $this->pos->find( $po_id )['discount_amount'] === 0, 'Penolakan tidak boleh mengubah diskon tersimpan.' );
		echo "  [PASS] test_diskon_header_po_negatif_ditolak\n";
	}

	private function test_diskon_header_po_melebihi_subtotal_ditolak(): void {
		$thrown = false;
		try {
			$this->pos->createDraft( $this->po_data( [ 'discount_amount' => 500001 ] ) ); // subtotal 500.000
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
			assert( str_contains( $e->getMessage(), 'melebihi subtotal' ), 'Pesan harus menyebut diskon melebihi subtotal. Dapat: ' . $e->getMessage() );
		}
		assert( $thrown, 'PO diskon header melebihi subtotal harus ditolak (bukan di-clamp).' );
		echo "  [PASS] test_diskon_header_po_melebihi_subtotal_ditolak\n";
	}

	private function test_diskon_baris_po_negatif_ditolak(): void {
		$thrown = false;
		try {
			$this->pos->createDraft( $this->po_data( [
				'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000, 'discount_amount' => -5000 ] ],
			] ) );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'PO diskon baris negatif harus ditolak.' );
		echo "  [PASS] test_diskon_baris_po_negatif_ditolak\n";
	}

	private function test_diskon_po_sah_tetap_lolos(): void {
		$po_id = $this->pos->createDraft( $this->po_data( [ 'discount_amount' => 40000 ] ) );
		$po    = $this->pos->find( $po_id );
		assert( (int) $po['subtotal'] === 500000 && (int) $po['grand_total'] === 460000,
			'PO diskon sah: subtotal 500.000 grand 460.000. Dapat: ' . var_export( $po, true ) );
		echo "  [PASS] test_diskon_po_sah_tetap_lolos\n";
	}

	// ── T9 ────────────────────────────────────────────────────────────────

	private function test_po_satuan_tanpa_konversi_ditolak_sejak_draft(): void {
		$thrown = false;
		try {
			$this->pos->createDraft( $this->po_data( [
				'items' => [ [ 'product_id' => 1, 'unit_id' => 3, 'qty_ordered' => 10, 'unit_cost' => 50000, 'discount_amount' => 0 ] ],
			] ) );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
			assert( str_contains( $e->getMessage(), 'konversi' ), 'Pesan harus menyebut konversi satuan. Dapat: ' . $e->getMessage() );
		}
		assert( $thrown, 'PO satuan tanpa konversi harus ditolak sejak draft dibuat.' );

		$po_id  = $this->pos->createDraft( $this->po_data() );
		$thrown = false;
		try {
			$this->pos->updateDraft( $po_id, $this->po_data( [
				'items' => [ [ 'product_id' => 1, 'unit_id' => 3, 'qty_ordered' => 10, 'unit_cost' => 50000, 'discount_amount' => 0 ] ],
			] ) );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Ubah draft PO ke satuan tanpa konversi harus ditolak.' );
		echo "  [PASS] test_po_satuan_tanpa_konversi_ditolak_sejak_draft\n";
	}

	private function test_po_satuan_berkonversi_lolos(): void {
		$po_id = $this->pos->createDraft( $this->po_data( [
			'items' => [ [ 'product_id' => 1, 'unit_id' => 2, 'qty_ordered' => 4, 'unit_cost' => 1100000, 'discount_amount' => 0 ] ],
		] ) );
		assert( $po_id > 0, 'PO satuan ikat (ada konversi 25×) harus lolos draft.' );
		echo "  [PASS] test_po_satuan_berkonversi_lolos\n";
	}

	private function test_po_disetujui_bisa_dibatalkan_dan_tombolnya_tampil(): void {
		$po_id = $this->pos->createDraft( $this->po_data() );
		$this->pos->approve( $po_id, 8 ); // penyetuju ≠ pembuat (7)
		assert( $this->pos->find( $po_id )['status'] === 'disetujui', 'PO harus berstatus disetujui.' );
		$this->pos->cancel( $po_id, 'Supplier tidak bisa kirim' );
		$po = $this->pos->find( $po_id );
		assert( $po['status'] === 'batal' && $po['cancel_reason'] === 'Supplier tidak bisa kirim',
			'PO disetujui belum penerimaan harus bisa dibatalkan. Dapat: ' . var_export( $po, true ) );

		$src = (string) file_get_contents( __DIR__ . '/../../modules/purchasing/Frontend/PurchasingFrontend.php' );
		assert(
			str_contains( $src, "\$po['status'] === 'disetujui' && count( \$receipts ) === 0" ),
			'Detail PO front-end harus menampilkan tombol Batalkan untuk PO disetujui yang belum ada penerimaan.'
		);
		echo "  [PASS] test_po_disetujui_bisa_dibatalkan_dan_tombolnya_tampil\n";
	}
}
