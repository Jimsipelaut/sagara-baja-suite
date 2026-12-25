<?php
namespace SagaraBaja\Tests\Sales;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Database\Migrations\Migration_020_SpecialCustomers;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Purchasing\Services\PoPrintService;
use SagaraBaja\Modules\Sales\Admin\SalesAdmin;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\DeliveryNotePrintService;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * FaseBTest — pengujian Fase B (0.17.2): pelanggan khusus berdiskon,
 * dua tabel master pelanggan, modal konfirmasi, tanda tangan mengikuti
 * konteks, redesain invoice 5 blok, cetak PO (blok Marketing).
 */
class FaseBTest {

	private int $special_id = 0;
	private int $regular_id = 0;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		// Tegakkan prakondisi sendiri: tes kasir shift memakai mock
		// get_userdata bawaan ("Kasir #N") — registry _mock_users yang
		// tertinggal dari kelas tes lain (mis. UserRolesAdminTest yang
		// mendaftarkan "User #2") harus dibersihkan dulu, kalau tidak
		// test_cashier_name_from_shift mendapat nama yang salah.
		// Preseden: PositionsTest::reset_state().
		$GLOBALS['_mock_users'] = [];
		$this->setupData();

		$this->test_migration_020();
		$this->test_create_special_customer();
		$this->test_list_type_filter();
		$this->test_quick_add_is_regular_only();
		$this->test_move_customer_type();
		$this->test_customer_save_accepts_special_fields();
		$this->test_special_discount_applied();
		$this->test_special_discount_clamped();
		$this->test_regular_customer_no_special_discount();
		$this->test_cashier_name_from_shift();
		$this->test_invoice_five_blocks_order();
		$this->test_invoice_stamp_unpaid();
		$this->test_nota_shows_shift_cashier();
		$this->test_po_print_has_marketing_block();
		$this->test_delivery_note_driver_from_note();
		$this->test_no_native_confirm();
		$this->test_pos_special_picker_markup();
		$this->test_admin_customers_search_box();
		$this->test_admin_customers_search_filters_list();
		$this->test_frontend_customers_search_box();
		$this->test_frontend_customers_search_filters_list();
	}

	private function setupData(): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm',
			'base_unit_id' => 1, 'status' => 'active',
		] );
		$repo = new CustomerRepository( $wpdb );
		$this->special_id = $repo->create( [
			'code' => 'PLG-K01', 'name' => 'PT Khusus Diskon', 'phone' => '0811', 'address' => 'Jl. Khusus 1',
			'is_special' => 1, 'discount_pct' => 10,
		] );
		$this->regular_id = $repo->create( [
			'code' => 'PLG-0001', 'name' => 'Toko Biasa', 'phone' => '0812', 'address' => 'Jl. Biasa 2',
		] );

		$stock = new StockService( $wpdb );
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/001', 1, 45000, 'Stok Awal Testing' );
	}

	private function saleService(): SaleService {
		global $wpdb;
		return new SaleService( $wpdb, new NumberingService( $wpdb ), new StockService( $wpdb ) );
	}

	private function base_data( int $customer_id, int $cashier_discount = 0, ?int $shift_id = null ): array {
		$data = [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => $customer_id,
			'discount_amount' => $cashier_discount,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 10, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		];
		if ( $shift_id !== null ) {
			$data['shift_id'] = $shift_id;
		}
		return $data;
	}

	// ── Migrasi ────────────────────────────────────────────────────────────

	private function test_migration_020(): void {
		global $wpdb;
		$migration = new Migration_020_SpecialCustomers( $wpdb, $wpdb->prefix . 'sb_' );
		$migration->up();
		$migration->up(); // Idempoten: jalan kedua tidak melempar.
		$queries = implode( "\n", $wpdb->queries );
		assert( str_contains( $queries, 'ADD COLUMN `is_special`' ), 'Migrasi harus menambah kolom is_special.' );
		assert( str_contains( $queries, 'ADD COLUMN `discount_pct`' ), 'Migrasi harus menambah kolom discount_pct.' );
		assert( str_contains( $queries, 'ADD COLUMN `special_discount_amount`' ), 'Migrasi harus menambah kolom special_discount_amount.' );
		echo "  [PASS] test_migration_020\n";
	}

	// ── Pelanggan khusus ───────────────────────────────────────────────────

	private function test_create_special_customer(): void {
		global $wpdb;
		$repo = new CustomerRepository( $wpdb );

		$found = $repo->find( $this->special_id );
		assert( (int) ( $found['is_special'] ?? 0 ) === 1, 'Pelanggan khusus harus tersimpan is_special=1.' );
		assert( (float) ( $found['discount_pct'] ?? 0 ) === 10.0, 'Diskon khusus harus tersimpan 10%.' );

		// Pelanggan biasa yang dikirim discount_pct tetap 0%.
		$id = $repo->create( [ 'code' => 'PLG-0002', 'name' => 'Toko Biasa 2', 'is_special' => 0, 'discount_pct' => 25 ] );
		$row = $repo->find( $id );
		assert( (float) ( $row['discount_pct'] ?? -1 ) === 0.0, 'Pelanggan biasa harus selalu 0%.' );

		// Persentase di luar 0–100 ditolak.
		$thrown = false;
		try {
			$repo->create( [ 'code' => 'PLG-K99', 'name' => 'Nakal', 'is_special' => 1, 'discount_pct' => 150 ] );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Diskon khusus >100% harus ditolak.' );
		echo "  [PASS] test_create_special_customer\n";
	}

	private function test_list_type_filter(): void {
		global $wpdb;
		$repo = new CustomerRepository( $wpdb );

		$special = $repo->list( '', 200, 0, 'special' );
		$special_ids = array_map( static fn( $c ) => (int) $c['id'], $special );
		assert( in_array( $this->special_id, $special_ids, true ), 'Daftar khusus harus memuat pelanggan khusus.' );
		assert( ! in_array( $this->regular_id, $special_ids, true ), 'Daftar khusus TIDAK boleh memuat pelanggan biasa.' );

		$regular = $repo->list( '', 200, 0, 'regular' );
		$regular_ids = array_map( static fn( $c ) => (int) $c['id'], $regular );
		assert( in_array( $this->regular_id, $regular_ids, true ), 'Daftar biasa harus memuat pelanggan biasa.' );
		assert( ! in_array( $this->special_id, $regular_ids, true ), 'Daftar biasa TIDAK boleh memuat pelanggan khusus.' );
		echo "  [PASS] test_list_type_filter\n";
	}

	private function test_quick_add_is_regular_only(): void {
		global $wpdb;
		$repo = new CustomerRepository( $wpdb );
		$id = $repo->createQuick( [ 'name' => 'Walk-in Baru', 'address' => 'Jl. Baru 3', 'phone' => '0813' ] );
		$row = $repo->find( $id );
		assert( (int) ( $row['is_special'] ?? -1 ) === 0, 'Daftar cepat harus membuat pelanggan BIASA.' );

		$special = $repo->list( '', 200, 0, 'special' );
		$special_ids = array_map( static fn( $c ) => (int) $c['id'], $special );
		assert( ! in_array( $id, $special_ids, true ), 'Pelanggan daftar cepat TIDAK BOLEH masuk suggestion khusus.' );
		echo "  [PASS] test_quick_add_is_regular_only\n";
	}

	private function test_move_customer_type(): void {
		// K4 (0.17.13): pindah jenis butuh sb_manage_special_customers.
		$GLOBALS['_mock_caps'] = [ 'sb_process_sale' => true, 'sb_manage_special_customers' => true ];
		// Biasa → Khusus (persentase lama dipertahankan), lalu kembali.
		$res = SalesFrontend::processCustomerMove( [ 'customer_id' => $this->regular_id, 'target' => 'special' ] );
		assert( str_contains( $res['message'], 'Mitra' ), 'Pindah ke Mitra harus mengembalikan pesan yang sesuai.' );
		global $wpdb;
		$row = ( new CustomerRepository( $wpdb ) )->find( $this->regular_id );
		assert( (int) ( $row['is_special'] ?? 0 ) === 1, 'Setelah pindah, pelanggan harus khusus.' );

		SalesFrontend::processCustomerMove( [ 'customer_id' => $this->regular_id, 'target' => 'regular' ] );
		$row = ( new CustomerRepository( $wpdb ) )->find( $this->regular_id );
		assert( (int) ( $row['is_special'] ?? -1 ) === 0, 'Setelah pindah balik, pelanggan harus biasa.' );
		assert( (float) ( $row['discount_pct'] ?? -1 ) === 0.0, 'Pindah ke Biasa harus menghapus diskon.' );
		echo "  [PASS] test_move_customer_type\n";
	}

	private function test_customer_save_accepts_special_fields(): void {
		// K4 (0.17.13): simpan pelanggan khusus butuh sb_manage_special_customers.
		$GLOBALS['_mock_caps'] = [ 'sb_process_sale' => true, 'sb_manage_special_customers' => true ];
		// Simpan pelanggan khusus baru lewat proses form.
		// (processCustomerSave memakai sanitize_* — tersedia di bootstrap tes.)
		$result = SalesFrontend::processCustomerSave( [
			'customer_id'  => 0,
			'code'         => 'PLG-K02',
			'name'         => 'CV Khusus Dua',
			'phone'        => '0814',
			'address'      => 'Jl. Khusus 2',
			'credit_limit' => 'Rp 0',
			'notes'        => '',
			'is_special'   => '1',
			'discount_pct' => '12.5',
		] );
		assert( str_contains( $result['message'], 'ditambahkan' ), 'Simpan pelanggan khusus harus berhasil.' );
		global $wpdb;
		$repo = new CustomerRepository( $wpdb );
		$found = $repo->findByCode( 'PLG-K02' );
		assert( $found !== null && (int) ( $found['is_special'] ?? 0 ) === 1, 'Pelanggan tersimpan harus khusus.' );
		assert( (float) ( $found['discount_pct'] ?? 0 ) === 12.5, 'Diskon tersimpan harus 12.5%.' );
		echo "  [PASS] test_customer_save_accepts_special_fields\n";
	}

	// ── Diskon otomatis ────────────────────────────────────────────────────

	private function test_special_discount_applied(): void {
		$svc = $this->saleService();
		// Subtotal 10 × 50.000 = 500.000; khusus 10% = 50.000; kasir 20.000.
		$id = $svc->createDraft( $this->base_data( $this->special_id, 20000 ) );
		$sale = $svc->find( $id );
		assert( (int) $sale['discount_amount'] === 70000, "Diskon total harus 70.000 (20.000 kasir + 50.000 khusus). Dapat: {$sale['discount_amount']}." );
		assert( (int) ( $sale['special_discount_amount'] ?? -1 ) === 50000, "Komponen khusus harus 50.000. Dapat: " . ( $sale['special_discount_amount'] ?? 'null' ) . '.' );
		assert( (int) $sale['grand_total'] === 430000, "Grand total harus 430.000. Dapat: {$sale['grand_total']}." );
		echo "  [PASS] test_special_discount_applied\n";
	}

	private function test_special_discount_clamped(): void {
		$svc = $this->saleService();
		// Kasir 480.000 + khusus 50.000 = 530.000 > subtotal 500.000 → clamp 500.000.
		$id = $svc->createDraft( $this->base_data( $this->special_id, 480000 ) );
		$sale = $svc->find( $id );
		assert( (int) $sale['discount_amount'] === 500000, "Diskon total harus ter-clamp 500.000. Dapat: {$sale['discount_amount']}." );
		assert( (int) ( $sale['special_discount_amount'] ?? -1 ) === 20000, "Komponen khusus efektif harus 20.000 (sisa setelah diskon kasir). Dapat: " . ( $sale['special_discount_amount'] ?? 'null' ) . '.' );
		assert( (int) $sale['grand_total'] === 0, 'Grand total tidak boleh negatif — mentok 0.' );
		echo "  [PASS] test_special_discount_clamped\n";
	}

	private function test_regular_customer_no_special_discount(): void {
		$svc = $this->saleService();
		$id = $svc->createDraft( $this->base_data( $this->regular_id, 20000 ) );
		$sale = $svc->find( $id );
		assert( (int) $sale['discount_amount'] === 20000, 'Pelanggan biasa: hanya diskon kasir.' );
		assert( (int) ( $sale['special_discount_amount'] ?? -1 ) === 0, 'Pelanggan biasa: komponen khusus harus 0.' );
		echo "  [PASS] test_regular_customer_no_special_discount\n";
	}

	// ── Tanda tangan mengikuti konteks ─────────────────────────────────────

	private function test_cashier_name_from_shift(): void {
		global $wpdb;
		$shifts = new ShiftService( $wpdb );
		$shift_id = $shifts->open( 2, 1, 0, 'Shift uji Fase B' );

		// Penjualan di shift kasir #2 tapi cashier_user_id dokumen = 1
		// → nama yang tercetak harus kasir shift, bukan dokumen.
		// 0.17.8: akun 2 belum tertaut ke karyawan, jadi yang tampil
		// jabatannya saja ("Kasir"), bukan display_name WordPress.
		$name = PdfInvoiceService::cashierNameForSale(
			[ 'shift_id' => $shift_id, 'cashier_user_id' => 1 ],
			$wpdb
		);
		assert( $name === 'Kasir', "Kasir shift belum tertaut harus tampil 'Kasir'. Dapat: {$name}." );

		// Kasir shift yang SUDAH tertaut ke karyawan → nama karyawan.
		( new EmployeeRepository( $wpdb ) )->create( [
			'name' => 'Putri Novy Yani', 'position' => 'Kasir', 'user_id' => 2,
		] );
		$name_linked = PdfInvoiceService::cashierNameForSale(
			[ 'shift_id' => $shift_id, 'cashier_user_id' => 1 ],
			$wpdb
		);
		assert( $name_linked === 'Putri Novy Yani', "Kasir shift tertaut harus tampil nama karyawan. Dapat: {$name_linked}." );

		// Tanpa shift → jatuh ke cashier_user_id dokumen (akun 1
		// belum tertaut → "Kasir").
		$name2 = PdfInvoiceService::cashierNameForSale( [ 'shift_id' => 0, 'cashier_user_id' => 1 ], $wpdb );
		assert( $name2 === 'Kasir', "Tanpa shift, kasir cetakan = kasir dokumen ('Kasir'). Dapat: {$name2}." );

		// Tanpa keduanya → null (garis kosong di cetakan).
		$name3 = PdfInvoiceService::cashierNameForSale( [ 'shift_id' => 0, 'cashier_user_id' => 0 ], $wpdb );
		assert( $name3 === null, 'Tanpa shift & kasir, nama harus null.' );
		echo "  [PASS] test_cashier_name_from_shift\n";
	}

	// ── Redesain invoice ───────────────────────────────────────────────────

	private function invoice_fixtures(): array {
		$sale = [
			'doc_number'      => 'INV-B01',
			'invoice_type'    => 'resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'customer_id'     => $this->special_id,
			'subtotal'        => 500000,
			'discount_amount' => 70000,
			'special_discount_amount' => 50000,
			'tax_amount'      => 0,
			'grand_total'     => 430000,
			'paid_amount'     => 430000,
			'status'          => 'lunas',
		];
		$items = [[
			'product_id' => 1, 'product_name' => 'Besi Beton 8mm', 'unit_id' => 1,
			'unit_name' => 'batang', 'qty' => 10, 'unit_price' => 50000,
			'discount_amount' => 0, 'line_total' => 500000,
		]];
		$store = [ 'store_name' => 'Sagara Baja', 'store_address' => 'Bekasi', 'store_phone' => '021-123' ];
		$customer = [ 'name' => 'PT Khusus Diskon', 'address' => 'Jl. Khusus 1', 'phone' => '0811' ];
		return [ $sale, $items, $store, $customer ];
	}

	private function test_invoice_five_blocks_order(): void {
		[ $sale, $items, $store, $customer ] = $this->invoice_fixtures();
		$html = ( new PdfInvoiceService() )->render( $sale, $items, [], $store, $customer, 'Kasir #2' );

		$pos = [
			'FAKTUR PENJUALAN'   => strpos( $html, 'FAKTUR PENJUALAN' ),
			'Ditagihkan Kepada'  => strpos( $html, 'Ditagihkan Kepada' ),
			'tabel barang'       => strpos( $html, 'Besi Beton 8mm' ),
			'Sudah Dibayar'      => strpos( $html, 'Sudah Dibayar' ),
			'cap LUNAS'          => strpos( $html, "class='stamp'" ),
			'ttd kasir'          => strpos( $html, 'Kasir #2' ),
		];
		foreach ( $pos as $label => $p ) {
			assert( $p !== false, "Blok '{$label}' harus ada di faktur." );
		}
		assert( $pos['FAKTUR PENJUALAN'] < $pos['Ditagihkan Kepada'], 'Blok 1 (kop+nomor) harus sebelum blok 2 (Ditagihkan Kepada).' );
		assert( $pos['Ditagihkan Kepada'] < $pos['tabel barang'], 'Blok 2 harus sebelum blok 3 (tabel barang).' );
		assert( $pos['tabel barang'] < $pos['Sudah Dibayar'], 'Blok 3 harus sebelum blok 4 (ringkasan uang).' );
		assert( $pos['Sudah Dibayar'] < $pos['ttd kasir'], 'Blok 4 harus sebelum blok 5 (tanda tangan).' );
		assert( $pos['cap LUNAS'] < $pos['ttd kasir'], 'Cap status harus sebelum tanda tangan.' );

		assert( ! str_contains( $html, 'Dibuat untuk' ), "Label lama 'Dibuat untuk' harus hilang." );
		assert( ! str_contains( $html, 'Riwayat Pembayaran' ), 'Riwayat pembayaran per baris tidak lagi dicetak di faktur.' );
		assert( str_contains( $html, 'Sisa Tagihan' ), 'Blok 4 harus menampilkan Sisa Tagihan.' );
		assert( str_contains( $html, 'termasuk diskon pelanggan mitra' ), 'Blok 4 harus merinci komponen diskon khusus.' );
		assert( str_contains( $html, 'Rp 50.000' ), 'Komponen diskon khusus Rp 50.000 harus tampil.' );
		echo "  [PASS] test_invoice_five_blocks_order\n";
	}

	private function test_invoice_stamp_unpaid(): void {
		[ $sale, $items, $store, $customer ] = $this->invoice_fixtures();
		$sale['paid_amount'] = 0;
		$html = ( new PdfInvoiceService() )->render( $sale, $items, [], $store, $customer, 'Kasir #2' );
		assert( str_contains( $html, 'BELUM BAYAR' ), 'Faktur belum bayar harus bercap BELUM BAYAR.' );
		assert( str_contains( $html, "class='stamp'" ), 'Cap status besar harus ada.' );
		echo "  [PASS] test_invoice_stamp_unpaid\n";
	}

	private function test_nota_shows_shift_cashier(): void {
		[ $sale, $items, $store, $customer ] = $this->invoice_fixtures();
		$sale['invoice_type'] = 'non_resmi';
		$sale['doc_number'] = 'NTA-B01';
		$html = ( new PdfInvoiceService() )->render( $sale, $items, [], $store, $customer, 'Kasir #2' );
		assert( str_contains( $html, 'Kasir #2' ), 'Nota harus menampilkan nama kasir sesuai shift.' );
		assert( str_contains( $html, 'Hormat Kami' ), 'Nota harus punya blok tanda tangan.' );
		echo "  [PASS] test_nota_shows_shift_cashier\n";
	}

	// ── Cetak PO + surat jalan ─────────────────────────────────────────────

	private function test_po_print_has_marketing_block(): void {
		$po = [
			'doc_number' => 'PO-SB/2026/00001', 'po_date' => date( 'Y-m-d' ),
			'expected_date' => null, 'status' => 'disetujui',
			'subtotal' => 500000, 'discount_amount' => 0,
			'grand_total' => 500000, 'paid_amount' => 0, 'notes' => '',
		];
		$items = [[
			'product_id' => 1, 'product_name' => 'Besi Beton 8mm', 'product_sku' => 'BJA-001',
			'unit_id' => 1, 'unit_name' => 'batang', 'qty_ordered' => 10,
			'unit_cost' => 50000, 'line_total' => 500000,
		]];
		$supplier = [ 'name' => 'PT Krakatau Steel', 'address' => 'Cilegon', 'phone' => '0254-123' ];
		$store = [ 'store_name' => 'Sagara Baja', 'store_address' => 'Bekasi', 'store_phone' => '021-123' ];
		$html = ( new PoPrintService() )->render( $po, $items, $supplier, $store );
		assert( str_contains( $html, 'PURCHASE ORDER' ), 'Cetak PO harus berjudul PURCHASE ORDER.' );
		assert( str_contains( $html, 'PO-SB/2026/00001' ), 'Cetak PO harus memuat nomor PO.' );
		assert( str_contains( $html, 'PT Krakatau Steel' ), 'Cetak PO harus memuat nama supplier.' );
		assert( str_contains( $html, 'Besi Beton 8mm' ), 'Cetak PO harus memuat barang.' );
		assert( str_contains( $html, 'Marketing,' ), 'Cetak PO harus punya blok tanda tangan Marketing.' );
		assert( str_contains( $html, 'Dibuat Oleh,' ), 'Cetak PO harus punya blok Dibuat Oleh.' );
		echo "  [PASS] test_po_print_has_marketing_block\n";
	}

	private function test_delivery_note_driver_from_note(): void {
		$note = [
			'doc_number' => 'SJ-0001', 'issued_at' => date( 'Y-m-d H:i:s' ),
			'vehicle_no' => 'B 1234 XYZ', 'driver_name' => 'Budi Supir',
			'recipient_name' => 'Pak Proyek', 'recipient_address' => 'Jl. Proyek 5',
			'recipient_phone' => '0819', 'notes' => '', 'status' => 'issued',
		];
		$sale = [ 'doc_number' => 'INV-0001' ];
		$items = [[
			'product_id' => 1, 'product_name' => 'Besi Beton 8mm', 'unit_id' => 1,
			'unit_name' => 'batang', 'qty' => 5,
		]];
		$store = [ 'store_name' => 'Sagara Baja', 'store_address' => 'Bekasi', 'store_phone' => '021-123' ];
		$html = ( new DeliveryNotePrintService() )->render( $note, $sale, $items, $store, null, 'Owner Sagara' );
		assert( str_contains( $html, 'Driver: Budi Supir' ), 'Surat jalan harus menampilkan nama driver dari data surat jalan.' );
		assert( str_contains( $html, 'B 1234 XYZ' ), 'Surat jalan harus menampilkan nomor kendaraan dari data surat jalan.' );
		echo "  [PASS] test_delivery_note_driver_from_note\n";
	}

	// ── Modal konfirmasi ───────────────────────────────────────────────────

	private function test_no_native_confirm(): void {
		$root = SB_PLUGIN_DIR;
		$sync = (string) file_get_contents( $root . 'assets/js/sb-sync.js' );
		assert( ! str_contains( $sync, 'window.confirm(' ), 'sb-sync.js tidak boleh lagi memakai window.confirm().' );
		$pos = (string) file_get_contents( $root . 'modules/sales/Frontend/PosFrontend.php' );
		assert( ! preg_match( '/[^a-zA-Z]confirm\(/', $pos ), 'PosFrontend.php tidak boleh lagi memakai confirm() bawaan.' );
		assert( str_contains( $pos, 'SbConfirm.show' ), 'POS harus memakai SbConfirm.show().' );
		assert( str_contains( $pos, 'pos-group-special' ), 'POS harus punya grup Pelanggan Khusus.' );
		assert( str_contains( $pos, 'pos-group-regular' ), 'POS harus punya grup Pelanggan Biasa.' );
		assert( str_contains( $pos, 'onCustomerChange' ), 'POS harus punya handler perubahan pelanggan.' );
		assert( str_contains( $pos, 'row-special-discount' ), 'POS harus punya baris diskon khusus di ringkasan.' );

		$confirm_js = (string) file_get_contents( $root . 'assets/js/sb-confirm.js' );
		assert( str_contains( $confirm_js, 'SbConfirm' ), 'sb-confirm.js harus mendefinisikan SbConfirm.' );
		assert( str_contains( $confirm_js, 'sb-confirm-overlay' ), 'Modal harus memakai overlay tengah layar.' );
		assert( str_contains( $confirm_js, 'data-sb-confirm' ), 'SbConfirm harus menangani atribut data-sb-confirm.' );
		$confirm_css = (string) file_get_contents( $root . 'assets/css/sb-confirm.css' );
		assert( str_contains( $confirm_css, '.sb-confirm-dialog' ), 'CSS modal harus ada.' );

		// Semua confirm() wp-admin sudah diganti data-sb-confirm.
		foreach ( [
			'modules/attendance/Admin/AttendanceAdmin.php',
			'modules/hr/Admin/HrAdmin.php',
			'modules/inventory/Admin/InventoryAdmin.php',
			'modules/payroll/Admin/PayrollAdmin.php',
			'modules/payroll/Admin/PayrollComponentAdmin.php',
		] as $rel ) {
			$content = (string) file_get_contents( $root . $rel );
			assert( ! str_contains( $content, 'return confirm(' ), "{$rel} tidak boleh lagi memakai return confirm()." );
			assert( str_contains( $content, 'data-sb-confirm' ), "{$rel} harus memakai data-sb-confirm." );
		}
		$sync_engine = (string) file_get_contents( $root . 'core/Frontend/SyncEngine.php' );
		assert( str_contains( $sync_engine, 'sb-confirm' ), 'SyncEngine harus memuat aset SbConfirm.' );
		$plugin = (string) file_get_contents( $root . 'core/Plugin.php' );
		assert( str_contains( $plugin, 'sb-confirm' ), 'Plugin harus memuat aset SbConfirm di wp-admin.' );
		echo "  [PASS] test_no_native_confirm\n";
	}

	// ── Pemilih khusus POS ─────────────────────────────────────────────────

	private function test_pos_special_picker_markup(): void {
		$root = SB_PLUGIN_DIR;
		$pos = (string) file_get_contents( $root . 'modules/sales/Frontend/PosFrontend.php' );
		assert( str_contains( $pos, 'data-special="1"' ), 'Opsi khusus harus bertanda data-special="1".' );
		assert( ! str_contains( $pos, 'data-discount-pct' ) && ! str_contains( $pos, 'data-limit' ), 'Opsi tidak boleh dump persen diskon/batas kredit semua pelanggan.' );
		assert( str_contains( $pos, 'sb_pos_customer_terms' ), 'Persen Mitra diambil per pelanggan terpilih.' );
		assert( str_contains( $pos, 'selectedSpecialPct' ), 'JS POS harus membaca persentase pelanggan terpilih.' );
		assert( str_contains( $pos, 'specialDiscountFor' ), 'JS POS harus menghitung diskon khusus.' );
		assert( str_contains( $pos, "getElementById('pos-group-regular')" ), 'Daftar cepat harus menambahkan opsi ke grup Biasa.' );
		assert( str_contains( $pos, 'pos-special-note' ), 'POS harus punya catatan diskon khusus.' );

		$fe = (string) file_get_contents( $root . 'modules/sales/Frontend/SalesFrontend.php' );
		assert( str_contains( $fe, "Pelanggan Mitra" ), 'Master pelanggan front-end harus punya tabel Pelanggan Mitra.' );
		assert( str_contains( $fe, "Pelanggan Biasa" ), 'Master pelanggan front-end harus punya tabel Pelanggan Biasa.' );
		assert( str_contains( $fe, 'sb_fe_customer_move' ), 'Master harus punya aksi Pindah jenis pelanggan.' );
		$admin = (string) file_get_contents( $root . 'modules/sales/Admin/SalesAdmin.php' );
		assert( str_contains( $admin, 'sb_move_customer' ), 'Master wp-admin harus punya aksi Pindah jenis pelanggan.' );
		assert( str_contains( $admin, 'sb_deactivate_customer' ), 'Master wp-admin harus punya aksi Hapus pelanggan.' );
		echo "  [PASS] test_pos_special_picker_markup\n";
	}

	// ── Search daftar pelanggan (0.17.9) ──────────────────────────────────

	private function salesAdmin(): SalesAdmin {
		global $wpdb;
		return new SalesAdmin(
			$this->saleService(),
			new ShiftService( $wpdb ),
			new PdfInvoiceService(),
			new CustomerRepository( $wpdb ),
			new SupplierRepository( $wpdb ),
			new AuditLogger( $wpdb ),
			new SettingsRepository( $wpdb )
		);
	}

	private function resetSearchRequest(): void {
		$_GET = [];
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_logged_in'] = false;
	}

	private function test_admin_customers_search_box(): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = [ 'sb_view_sales' => true, 'sb_process_sale' => true ]; // SEDANG Tema 6: master pelanggan wajib sb_process_sale
		$_GET = [ 's' => '' ];
		ob_start();
		$this->salesAdmin()->pageCustomers();
		$html = (string) ob_get_clean();
		assert( str_contains( $html, 'name="s"' ), 'Master pelanggan wp-admin harus punya kotak search.' );
		assert( str_contains( $html, 'Cari kode atau nama' ), 'Kotak search wp-admin harus berplaceholder Cari kode atau nama.' );
		assert( str_contains( $html, '>Cari</button>' ), 'Kotak search wp-admin harus punya tombol Cari.' );
		assert( str_contains( $html, 'Pelanggan Mitra' ), 'Master pelanggan wp-admin harus memakai label Pelanggan Mitra.' );
		assert( ! str_contains( $html, 'Pelanggan Khusus' ), 'Label lama Pelanggan Khusus tidak boleh lagi tampil di wp-admin.' );
		$this->resetSearchRequest();
		echo "  [PASS] test_admin_customers_search_box\n";
	}

	private function test_admin_customers_search_filters_list(): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = [ 'sb_view_sales' => true, 'sb_process_sale' => true ]; // SEDANG Tema 6: master pelanggan wajib sb_process_sale
		$_GET = [ 's' => 'K01' ];
		ob_start();
		$this->salesAdmin()->pageCustomers();
		$html = (string) ob_get_clean();
		assert( str_contains( $html, 'value="K01"' ), 'Kotak search harus mempertahankan istilah yang diketik.' );
		assert( str_contains( $html, 'PT Khusus Diskon' ), 'Search K01 harus menampilkan pelanggan berkode PLG-K01.' );
		assert( ! str_contains( $html, 'Toko Biasa' ), 'Search K01 TIDAK boleh menampilkan pelanggan Biasa.' );
		$_GET = [ 's' => 'Biasa' ];
		ob_start();
		$this->salesAdmin()->pageCustomers();
		$html = (string) ob_get_clean();
		assert( str_contains( $html, 'Toko Biasa' ), 'Search Biasa harus menampilkan pelanggan Biasa.' );
		assert( ! str_contains( $html, 'PT Khusus Diskon' ), 'Search Biasa TIDAK boleh menampilkan pelanggan Mitra.' );
		$this->resetSearchRequest();
		echo "  [PASS] test_admin_customers_search_filters_list\n";
	}

	private function test_frontend_customers_search_box(): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = [ 'sb_view_sales' => true, 'sb_process_sale' => true ];
		$html = SalesFrontend::render_fragment( [ 'view' => 'customers', 'customer_edit' => 0, 's' => '' ] );
		assert( str_contains( $html, 'name="s"' ), 'Master pelanggan front-end harus punya kotak search.' );
		assert( str_contains( $html, 'Cari kode atau nama' ), 'Kotak search front-end harus berplaceholder Cari kode atau nama.' );
		assert( str_contains( $html, '>Cari</button>' ), 'Kotak search front-end harus punya tombol Cari.' );
		assert( str_contains( $html, 'Pelanggan Mitra' ), 'Master pelanggan front-end harus memakai label Pelanggan Mitra.' );
		assert( str_contains( $html, 'PT Khusus Diskon' ), 'Tanpa search, pelanggan Mitra harus tampil.' );
		assert( str_contains( $html, 'Toko Biasa' ), 'Tanpa search, pelanggan Biasa harus tampil.' );
		$this->resetSearchRequest();
		echo "  [PASS] test_frontend_customers_search_box\n";
	}

	private function test_frontend_customers_search_filters_list(): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = [ 'sb_view_sales' => true, 'sb_process_sale' => true ];
		$html = SalesFrontend::render_fragment( [ 'view' => 'customers', 'customer_edit' => 0, 's' => 'K01' ] );
		assert( str_contains( $html, 'value="K01"' ), 'Kotak search harus mempertahankan istilah yang diketik.' );
		assert( str_contains( $html, 'PT Khusus Diskon' ), 'Search K01 harus menampilkan pelanggan berkode PLG-K01.' );
		assert( ! str_contains( $html, 'Toko Biasa' ), 'Search K01 TIDAK boleh menampilkan pelanggan Biasa.' );
		$html = SalesFrontend::render_fragment( [ 'view' => 'customers', 'customer_edit' => 0, 's' => 'Biasa' ] );
		assert( str_contains( $html, 'Toko Biasa' ), 'Search Biasa harus menampilkan pelanggan Biasa.' );
		assert( ! str_contains( $html, 'PT Khusus Diskon' ), 'Search Biasa TIDAK boleh menampilkan pelanggan Mitra.' );
		$this->resetSearchRequest();
		echo "  [PASS] test_frontend_customers_search_filters_list\n";
	}
}
