<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_019_DeliveryNoteRecipient;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Services\DeliveryNotePrintService;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * DeliveryNoteRecipientQtyTest — perbaikan 0.16.1 atas dua bug laporan
 * user dari pengujian lokal:
 *
 *  Bug 1: surat jalan tidak memuat penerima & alamat pengiriman.
 *    → Migration_019 (kolom recipient_*), DeliveryNoteService::create
 *      menyimpan ketiganya, renderer cetak menampilkan blok menonjol
 *      "DIANTAR KEPADA:" dengan rantai fallback penerima tersimpan →
 *      data pelanggan → "Umum".
 *
 *  Bug 2: kuantitas di dokumen cetak tampil desimal paksa ("5.00" /
 *    "5,00") bukan nilai aktual. → MoneyFormat::qty() dipakai kedua
 *    jalur PdfInvoiceService dan DeliveryNotePrintService.
 */
class DeliveryNoteRecipientQtyTest {

	public function run(): void {
		$this->test_qty_formatter();
		$this->test_migration_019_alters();
		$this->test_create_stores_recipient();
		$this->test_print_recipient_block_and_fallbacks();
		$this->test_invoice_qty_format_both_paths();
	}

	private function test_qty_formatter(): void {
		assert( MoneyFormat::qty( 5.0 ) === '5', 'qty 5 harus "5". Dapat: ' . MoneyFormat::qty( 5.0 ) );
		assert( MoneyFormat::qty( 2.5 ) === '2,5', 'qty 2.5 harus "2,5". Dapat: ' . MoneyFormat::qty( 2.5 ) );
		assert( MoneyFormat::qty( 2.75 ) === '2,75', 'qty 2.75 harus "2,75". Dapat: ' . MoneyFormat::qty( 2.75 ) );
		assert( MoneyFormat::qty( 1000.0 ) === '1.000', 'qty 1000 harus "1.000". Dapat: ' . MoneyFormat::qty( 1000.0 ) );
		assert( MoneyFormat::qty( 1500.5 ) === '1.500,5', 'qty 1500.5 harus "1.500,5". Dapat: ' . MoneyFormat::qty( 1500.5 ) );
		assert( MoneyFormat::qty( 0.0 ) === '0', 'qty 0 harus "0".' );
		assert( MoneyFormat::qty( 7.50 ) === '7,5', 'qty 7.50 harus "7,5" (nol ekor dibuang). Dapat: ' . MoneyFormat::qty( 7.50 ) );
		echo "  [PASS] test_qty_formatter\n";
	}

	private function test_migration_019_alters(): void {
		global $wpdb;
		$wpdb->reset();

		$migration = new Migration_019_DeliveryNoteRecipient( $wpdb, $wpdb->prefix . 'sb_' );
		$migration->up();

		$alters = array_filter( $wpdb->queries, static fn ( string $q ): bool => stripos( $q, 'ALTER TABLE' ) !== false && stripos( $q, 'delivery_notes' ) !== false );
		$joined = implode( ' ', $alters );
		foreach ( [ 'recipient_name', 'recipient_address', 'recipient_phone' ] as $col ) {
			assert( str_contains( $joined, "ADD COLUMN `{$col}`" ), "Migration_019 harus menambah kolom {$col}. Query: {$joined}" );
		}
		echo "  [PASS] test_migration_019_alters\n";
	}

	private function test_create_stores_recipient(): void {
		global $wpdb;
		$wpdb->reset();

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		// 0.17.0: penjualan wajib berpelanggan — seed satu pelanggan aktif.
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
			'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'HLO-4040', 'name' => 'Hollow Galvanis 40x40',
			'base_unit_id' => 1, 'status' => 'active', 'thickness_mm' => 1.2,
		] );

		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		$sales     = new SaleService( $wpdb, $numbering, $stock );
		$notes     = new DeliveryNoteService( $wpdb, $numbering );
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/SJ-161', 1, 45000, 'Stok Awal Testing' );

		$sale_id = $sales->createDraft( [
			'invoice_type' => 'non_resmi', 'sale_date' => date( 'Y-m-d' ),
			'warehouse_id' => 1, 'cashier_user_id' => 1, 'customer_id' => 1,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 5, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
		] );
		$sales->publish( $sale_id );
		// 0.17.11 Gel.4: gerbang SJ — penjualan 'terbit' belum lunas
		// hanya untuk Kasbon/Mitra; penjualan uji ini Kasbon penuh.
		$sales->addPayment( $sale_id, [ 'method' => 'kasbon', 'amount' => 250000, 'created_by' => 1 ] );

		// 0.17.21: SJ wajib ID master — seed kendaraan + Driver.
		$wpdb->insert( $wpdb->prefix . 'sb_vehicles', [ 'id' => 1, 'name' => 'Pickup', 'type' => 'Pickup', 'plate_no' => 'B 1234 CD', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_employees', [ 'id' => 1, 'employee_code' => 'KRY-0001', 'name' => 'Budi', 'position' => 'Driver', 'is_active' => 1 ] );
		$note = $notes->create( $sale_id, [
			'vehicle_id'         => 1,
			'driver_employee_id' => 1,
			'recipient_name'    => 'Pak Haji Slamet',
			'recipient_address' => 'Proyek Griya Asri Blok C2, Cikarang',
			'recipient_phone'   => '081298765432',
		], 1 );

		assert( ( $note['recipient_name'] ?? null ) === 'Pak Haji Slamet', 'Nama penerima harus tersimpan di baris surat jalan.' );
		assert( ( $note['recipient_address'] ?? null ) === 'Proyek Griya Asri Blok C2, Cikarang', 'Alamat pengiriman harus tersimpan.' );
		assert( ( $note['recipient_phone'] ?? null ) === '081298765432', 'Telepon penerima harus tersimpan.' );

		$found = $notes->find( (int) $note['id'] );
		assert( ( $found['recipient_name'] ?? null ) === 'Pak Haji Slamet', 'find() harus memuat kolom penerima.' );
		echo "  [PASS] test_create_stores_recipient\n";
	}

	/** @return array{0:array,1:array,2:array,3:array} */
	private function print_fixtures( array $note_extra ): array {
		$note = array_merge( [
			'doc_number'  => 'SJ-SB/2026/00009',
			'sale_id'     => 7,
			'issued_at'   => '2026-12-03 10:00:00',
			'vehicle_no'  => 'B 1234 CD',
			'driver_name' => 'Budi',
			'notes'       => '',
			'status'      => 'issued',
			'created_by'  => 1,
		], $note_extra );
		$sale = [
			'doc_number' => 'NOT-NR/2026/00009', 'invoice_type' => 'non_resmi',
			'sale_date' => '2026-12-03', 'customer_id' => 3, 'status' => 'lunas',
		];
		$items = [
			[ 'product_id' => 1, 'product_name' => 'Hollow Galvanis 40x40', 'product_thickness_mm' => 1.2, 'unit_id' => 1, 'unit_name' => 'Batang', 'qty' => 5, 'unit_price' => 50000, 'discount_amount' => 0, 'line_total' => 250000 ],
			[ 'product_id' => 2, 'product_name' => 'Besi Beton 8mm', 'product_thickness_mm' => null, 'unit_id' => 1, 'unit_name' => 'Batang', 'qty' => 2.5, 'unit_price' => 48000, 'discount_amount' => 0, 'line_total' => 120000 ],
		];
		$store = [
			'store_name' => 'Sagara Baja', 'store_tagline' => '', 'store_address' => 'Setu, Bekasi',
			'store_phone' => '082127920930', 'store_email' => '', 'store_logo' => '',
		];
		return [ $note, $sale, $items, $store ];
	}

	private function test_print_recipient_block_and_fallbacks(): void {
		$svc = new DeliveryNotePrintService();
		$customer = [ 'code' => 'CS-001', 'name' => 'Toko Berkah', 'phone' => '08123456789', 'address' => 'Jl. Pembeli No. 1, Bekasi' ];

		// 1) Penerima tersimpan (berbeda dari pembeli) — blok antar memakai penerima.
		[ $note, $sale, $items, $store ] = $this->print_fixtures( [
			'recipient_name' => 'Pak Haji Slamet', 'recipient_address' => 'Proyek Griya Asri Blok C2, Cikarang', 'recipient_phone' => '081298765432',
		] );
		$html = $svc->render( $note, $sale, $items, $store, $customer, 'Dita' );
		assert( str_contains( $html, 'DIANTAR KEPADA:' ), 'Blok "DIANTAR KEPADA:" harus ada di surat jalan.' );
		assert( str_contains( $html, 'Pak Haji Slamet' ), 'Nama penerima tersimpan harus tercetak.' );
		assert( str_contains( $html, 'Proyek Griya Asri Blok C2, Cikarang' ), 'Alamat pengiriman harus tercetak.' );
		assert( str_contains( $html, '081298765432' ), 'Telepon penerima harus tercetak.' );
		assert( str_contains( $html, 'Toko Berkah' ), 'Blok Pelanggan (pembeli) tetap tampil.' );

		// 2) qty nilai aktual: 5 (bukan 5,00), 2,5 (bukan 2,50), total 7,5.
		assert( str_contains( $html, '5 Batang' ), 'Qty 5 harus tercetak "5 Batang".' );
		assert( str_contains( $html, '2,5 Batang' ), 'Qty 2.5 harus tercetak "2,5 Batang".' );
		assert( ! str_contains( $html, '5,00' ) && ! str_contains( $html, '2,50' ), 'Tidak boleh ada desimal paksa ",00"/",50" pada qty.' );
		assert( str_contains( $html, '<strong>7,5</strong>' ), 'Total qty 7.5 harus tercetak "7,5".' );

		// 3) Tanpa isian penerima → fallback data pelanggan.
		[ $note2, $sale2, $items2, $store2 ] = $this->print_fixtures( [] );
		$html2 = $svc->render( $note2, $sale2, $items2, $store2, $customer, 'Dita' );
		assert( str_contains( $html2, 'DIANTAR KEPADA:' ), 'Blok antar harus tetap ada pada fallback pelanggan.' );
		assert( str_contains( $html2, 'Jl. Pembeli No. 1, Bekasi' ), 'Fallback harus memakai alamat pelanggan.' );
		assert( str_contains( $html2, '08123456789' ), 'Fallback harus memakai telepon pelanggan.' );

		// 4) Tanpa penerima + tanpa pelanggan → "Umum".
		$html3 = $svc->render( $note2, $sale2, $items2, $store2, null, 'Dita' );
		assert( str_contains( $html3, 'DIANTAR KEPADA:' ), 'Blok antar harus tetap ada untuk penjualan umum.' );
		assert( str_contains( $html3, '<strong>Umum</strong>' ), 'Fallback terakhir blok antar adalah "Umum".' );
		echo "  [PASS] test_print_recipient_block_and_fallbacks\n";
	}

	private function test_invoice_qty_format_both_paths(): void {
		$svc = new PdfInvoiceService();
		$items = [
			[ 'product_id' => 1, 'product_name' => 'Hollow Galvanis 40x40', 'product_thickness_mm' => 1.2, 'unit_id' => 1, 'unit_name' => 'Batang', 'qty' => 5, 'unit_price' => 50000, 'discount_amount' => 0, 'line_total' => 250000 ],
			[ 'product_id' => 2, 'product_name' => 'Besi Beton 8mm', 'product_thickness_mm' => null, 'unit_id' => 1, 'unit_name' => 'Batang', 'qty' => 2.5, 'unit_price' => 48000, 'discount_amount' => 0, 'line_total' => 120000 ],
		];
		$store = [
			'store_name' => 'Sagara Baja', 'store_tagline' => '', 'store_address' => 'Setu, Bekasi',
			'store_phone' => '082127920930', 'store_email' => '', 'store_logo' => '',
		];
		$base = [
			'doc_number' => 'NOT-NR/2026/00009', 'sale_date' => '2026-12-03', 'customer_id' => null,
			'subtotal' => 370000, 'discount_amount' => 0, 'tax_amount' => 0, 'grand_total' => 370000,
			'paid_amount' => 370000, 'status' => 'lunas',
		];

		foreach ( [ 'non_resmi', 'resmi' ] as $type ) {
			$sale = array_merge( $base, [ 'invoice_type' => $type, 'doc_number' => $type === 'resmi' ? 'FKP/2026/00009' : 'NOT-NR/2026/00009' ] );
			$html = $svc->render( $sale, $items, [], $store, null, 'Dita' );
			assert( str_contains( $html, '5 Batang' ), "Invoice {$type}: qty 5 harus tercetak \"5 Batang\"." );
			assert( str_contains( $html, '2,5 Batang' ), "Invoice {$type}: qty 2.5 harus tercetak \"2,5 Batang\"." );
			assert( ! str_contains( $html, '5.00' ) && ! str_contains( $html, '2.50' ), "Invoice {$type}: tidak boleh ada qty desimal paksa ala AS (\"5.00\"/\"2.50\")." );
			assert( ! str_contains( $html, '5,00' ) && ! str_contains( $html, '2,50' ), "Invoice {$type}: tidak boleh ada qty desimal paksa (\"5,00\"/\"2,50\")." );
		}
		echo "  [PASS] test_invoice_qty_format_both_paths\n";
	}
}
