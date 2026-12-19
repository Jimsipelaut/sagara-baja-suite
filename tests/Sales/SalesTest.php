<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Inventory\Services\StockService;

class CustomerRepositoryTest {
	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$repo = new CustomerRepository( $wpdb );

		$id = $this->test_create_customer( $repo );
		$this->test_duplicate_code_rejected( $repo );
		$this->test_empty_name_rejected( $repo );
		$this->test_find_customer( $repo, $id );
		$this->test_update_customer( $repo, $id );
	}

	private function test_create_customer( CustomerRepository $repo ): int {
		$id = $repo->create( [ 'code' => 'CUST-001', 'name' => 'Budi Santoso', 'phone' => '0812', 'credit_limit' => 5000000 ] );
		assert( $id > 0, "ID harus positif setelah create." );
		echo "  [PASS] test_create_customer\n";
		return $id;
	}

	private function test_duplicate_code_rejected( CustomerRepository $repo ): void {
		$thrown = false;
		try {
			$repo->create( [ 'code' => 'CUST-001', 'name' => 'Duplikat' ] );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, "Duplikat kode pelanggan harus ditolak." );
		echo "  [PASS] test_duplicate_code_rejected\n";
	}

	private function test_empty_name_rejected( CustomerRepository $repo ): void {
		$thrown = false;
		try {
			$repo->create( [ 'code' => 'CUST-002', 'name' => '' ] );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, "Nama kosong harus ditolak." );
		echo "  [PASS] test_empty_name_rejected\n";
	}

	private function test_find_customer( CustomerRepository $repo, int $id ): void {
		$cust = $repo->find( $id );
		assert( $cust !== null, "Pelanggan ID {$id} harus ditemukan." );
		assert( $cust['name'] === 'Budi Santoso', "Nama harus Budi Santoso, dapat: {$cust['name']}." );
		echo "  [PASS] test_find_customer\n";
	}

	private function test_update_customer( CustomerRepository $repo, int $id ): void {
		$repo->update( $id, [ 'name' => 'Budi Santoso Updated', 'phone' => '0813' ] );
		$updated = $repo->find( $id );
		assert( $updated['name'] === 'Budi Santoso Updated', "Nama harus berubah setelah update." );
		echo "  [PASS] test_update_customer\n";
	}
}

class SupplierRepositoryTest {
	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$repo = new SupplierRepository( $wpdb );

		$id = $repo->create( [ 'code' => 'SUP-001', 'name' => 'PT Krakatau Steel', 'phone' => '021-999' ] );
		assert( $id > 0, "ID supplier harus positif." );
		echo "  [PASS] test_create_supplier\n";

		$found = $repo->find( $id );
		assert( $found['name'] === 'PT Krakatau Steel', "Nama supplier harus cocok." );
		echo "  [PASS] test_find_supplier\n";

		$thrown = false;
		try {
			$repo->create( [ 'code' => 'SUP-001', 'name' => 'Duplikat' ] );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, "Duplikat kode supplier harus ditolak." );
		echo "  [PASS] test_duplicate_supplier_code_rejected\n";
	}
}

class ShiftServiceTest {
	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$svc = new ShiftService( $wpdb );

		$id = $this->test_open_shift( $svc );
		$this->test_duplicate_shift_rejected( $svc );
		$this->test_close_shift( $svc, $id );
		$this->test_close_already_closed( $svc, $id );
	}

	private function test_open_shift( ShiftService $svc ): int {
		$id = $svc->open( 1, 1, 500000 );
		assert( $id > 0, "ID shift harus positif setelah buka." );
		echo "  [PASS] test_open_shift\n";
		return $id;
	}

	private function test_duplicate_shift_rejected( ShiftService $svc ): void {
		$thrown = false;
		try {
			$svc->open( 1, 1, 100000 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, "Shift ganda pada kasir+gudang yang sama harus ditolak." );
		echo "  [PASS] test_duplicate_shift_rejected\n";
	}

	private function test_close_shift( ShiftService $svc, int $id ): void {
		$svc->close( $id, 450000, 'Tutup normal' );
		$shift = $svc->find( $id );
		assert( $shift['status'] === 'closed', "Status shift harus 'closed' setelah ditutup." );
		assert( (int) $shift['closing_cash'] === 450000, "closing_cash harus 450000." );
		echo "  [PASS] test_close_shift\n";
	}

	private function test_close_already_closed( ShiftService $svc, int $id ): void {
		$thrown = false;
		try {
			$svc->close( $id, 0 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, "Menutup shift yang sudah ditutup harus gagal." );
		echo "  [PASS] test_close_already_closed\n";
	}
}

class SaleServiceTest {
	public function run(): void {
		global $wpdb;
		$wpdb->reset();

		// Seed satuan dan produk awal agar StockService bisa validasi base_unit
		$wpdb->insert( $wpdb->prefix . 'sb_units', [
			'id'   => 1,
			'code' => 'BTM',
			'name' => 'Batang',
		] );
		// 0.17.0: penjualan wajib berpelanggan — seed satu pelanggan aktif.
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id'        => 1,
			'code'      => 'PLG-0001',
			'name'      => 'Pelanggan Uji',
			'phone'     => '081200000001',
			'address'   => 'Jl. Uji No. 1',
			'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id'           => 1,
			'sku'          => 'BJA-001',
			'name'         => 'Besi Beton Polos 8mm',
			'base_unit_id' => 1,
			'status'       => 'active',
		] );

		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		$svc       = new SaleService( $wpdb, $numbering, $stock );

		// Seed stok awal melalui StockService agar saldo dan mutasi selalu balance
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/001', 1, 45000, 'Stok Awal Testing' );

		$this->test_create_draft( $svc );
		$this->test_publish_reduces_stock( $svc, $stock );
		$this->test_add_payment_lunas( $svc );
		$this->test_void_draft_ok( $svc );
		$this->test_void_lunas_rejected( $svc );
		$this->test_empty_items_rejected( $svc );
		$this->test_discount_normal_unchanged( $svc );
		$this->test_discount_equals_subtotal_zero_total( $svc );
		$this->test_discount_over_subtotal_clamped( $svc );
		$this->test_item_discount_clamped( $svc );
		$this->test_zero_total_publish_lunas_no_journal( $svc );
		$this->test_add_payment_idempotent_replay( $svc );
		$this->test_add_payment_different_keys( $svc );
	}

	private function base_data(): array {
		return [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		];
	}

	private function test_create_draft( SaleService $svc ): void {
		$id = $svc->createDraft( $this->base_data() );
		assert( $id > 0, "ID sale draft harus positif." );
		$sale = $svc->find( $id );
		assert( $sale['status'] === 'draft', "Status awal harus 'draft'." );
		assert( (int) $sale['grand_total'] === 100000, "Grand total harus 100000 (2 × 50000). Dapat: {$sale['grand_total']}." );
		echo "  [PASS] test_create_draft\n";
	}

	private function test_publish_reduces_stock( SaleService $svc, StockService $stock ): void {
		$id = $svc->createDraft( $this->base_data() );
		$svc->publish( $id );
		$sale = $svc->find( $id );
		assert( $sale['status'] === 'terbit', "Status harus 'terbit' setelah publish." );
		$rec = $stock->reconcile( 1, 1 );
		assert( $rec['is_balanced'] === true, "Kartu stok harus balance setelah penjualan." );
		echo "  [PASS] test_publish_reduces_stock\n";
	}

	private function test_add_payment_lunas( SaleService $svc ): void {
		$id = $svc->createDraft( $this->base_data() );
		$svc->publish( $id );
		$svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		$sale = $svc->find( $id );
		assert( $sale['status'] === 'lunas', "Status harus 'lunas' setelah bayar penuh." );
		echo "  [PASS] test_add_payment_lunas\n";
	}

	/**
	 * C-13: pengiriman ulang pembayaran penjualan dengan kunci yang sama
	 * mengembalikan ID pembayaran lama — 1 baris, paid_amount tidak
	 * bertambah. Replay tetap berhasil walau dokumen sudah 'lunas'.
	 */
	private function test_add_payment_idempotent_replay( SaleService $svc ): void {
		$id = $svc->createDraft( $this->base_data() );
		$svc->publish( $id );
		$key   = 'pos-klik-ganda-001';
		$first = $svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1, 'idempotency_key' => $key ] );
		$second = $svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1, 'idempotency_key' => $key ] );
		assert( $second === $first, 'Replay harus mengembalikan ID pembayaran yang sama.' );
		assert( count( $svc->getPayments( $id ) ) === 1, 'Hanya boleh ada 1 baris pembayaran untuk dokumen ini.' );
		$sale = $svc->find( $id );
		assert( (int) $sale['paid_amount'] === 100000, 'paid_amount harus tetap 100000 — replay tidak boleh menambah bayar.' );
		assert( $sale['status'] === 'lunas', "Status tetap 'lunas'." );
		$found = $svc->findByIdempotencyKey( $id, $key );
		assert( $found !== null && (int) $found['id'] === $first, 'findByIdempotencyKey harus menemukan pembayaran lama.' );
		echo "  [PASS] test_add_payment_idempotent_replay\n";
	}

	/**
	 * C-13: dua kunci berbeda adalah dua pembayaran berbeda.
	 */
	private function test_add_payment_different_keys( SaleService $svc ): void {
		$id = $svc->createDraft( $this->base_data() );
		$svc->publish( $id );
		$first = $svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 50000, 'created_by' => 1, 'idempotency_key' => 'pos-kunci-a' ] );
		$second = $svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 50000, 'created_by' => 1, 'idempotency_key' => 'pos-kunci-b' ] );
		assert( $second !== $first, 'Kunci berbeda harus menghasilkan pembayaran berbeda.' );
		assert( count( $svc->getPayments( $id ) ) === 2, 'Dokumen harus punya 2 baris pembayaran.' );
		$sale = $svc->find( $id );
		assert( (int) $sale['paid_amount'] === 100000, 'paid_amount harus 100000 setelah dua pembayaran 50000.' );
		echo "  [PASS] test_add_payment_different_keys\n";
	}

	private function test_void_draft_ok( SaleService $svc ): void {
		$id = $svc->createDraft( $this->base_data() );
		$svc->void( $id, 'Salah input', 1 );
		$sale = $svc->find( $id );
		assert( $sale['status'] === 'batal', "Status harus 'batal' setelah void draft." );
		echo "  [PASS] test_void_draft_ok\n";
	}

	private function test_void_lunas_rejected( SaleService $svc ): void {
		$id = $svc->createDraft( $this->base_data() );
		$svc->publish( $id );
		$svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		$thrown = false;
		try {
			$svc->void( $id, 'Coba batal transaksi lunas', 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, "Void dokumen lunas harus ditolak." );
		echo "  [PASS] test_void_lunas_rejected\n";
	}

	private function test_empty_items_rejected( SaleService $svc ): void {
		$thrown = false;
		$data   = $this->base_data();
		$data['items'] = [];
		try {
			$svc->createDraft( $data );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, "Draft tanpa baris barang harus ditolak." );
		echo "  [PASS] test_empty_items_rejected\n";
	}

	private function test_discount_normal_unchanged( SaleService $svc ): void {
		$data = $this->base_data();
		$data['discount_amount'] = 25000;
		$id   = $svc->createDraft( $data );
		$sale = $svc->find( $id );
		assert( (int) $sale['discount_amount'] === 25000, "Diskon normal harus tersimpan apa adanya (25000). Dapat: {$sale['discount_amount']}." );
		assert( (int) $sale['grand_total'] === 75000, "Grand total diskon normal harus 75000. Dapat: {$sale['grand_total']}." );
		echo "  [PASS] test_discount_normal_unchanged\n";
	}

	private function test_discount_equals_subtotal_zero_total( SaleService $svc ): void {
		$data = $this->base_data();
		$data['discount_amount'] = 100000; // persis subtotal (2 × 50000)
		$id   = $svc->createDraft( $data );
		$sale = $svc->find( $id );
		assert( (int) $sale['discount_amount'] === 100000, "Diskon sebesar subtotal tersimpan penuh. Dapat: {$sale['discount_amount']}." );
		assert( (int) $sale['grand_total'] === 0, "Diskon = subtotal harus menghasilkan grand_total 0. Dapat: {$sale['grand_total']}." );
		echo "  [PASS] test_discount_equals_subtotal_zero_total\n";
	}

	/**
	 * C-14 (laporan user 2 Des 2026): diskon kasir melewati subtotal.
	 * Dulu createDraft melempar "Total akhir tidak boleh negatif" sehingga
	 * checkout POS gagal padahal tampilan kasir sudah mentok 0. Kini diskon
	 * efektif TERTAHAN di subtotal: grand_total = 0 dan diskon yang
	 * tersimpan adalah diskon efektif, bukan angka mentah dari klien.
	 */
	private function test_discount_over_subtotal_clamped( SaleService $svc ): void {
		$data = $this->base_data();
		$data['discount_amount'] = 999999;
		$id   = $svc->createDraft( $data );
		$sale = $svc->find( $id );
		assert( (int) $sale['subtotal'] === 100000, "Subtotal harus tetap 100000. Dapat: {$sale['subtotal']}." );
		assert( (int) $sale['discount_amount'] === 100000, "Diskon tersimpan harus tertahan di subtotal (100000), bukan 999999. Dapat: {$sale['discount_amount']}." );
		assert( (int) $sale['grand_total'] === 0, "Grand total harus mentok di 0, tidak boleh negatif. Dapat: {$sale['grand_total']}." );
		echo "  [PASS] test_discount_over_subtotal_clamped\n";
	}

	/**
	 * C-14: diskon per baris juga tertahan di nilai barisnya — total baris
	 * tidak pernah negatif; diskon baris negatif (input minus) dianggap 0.
	 */
	private function test_item_discount_clamped( SaleService $svc ): void {
		$data = $this->base_data();
		$data['items'][0]['discount_amount'] = 999999; // nilai baris hanya 100000
		$id    = $svc->createDraft( $data );
		$sale  = $svc->find( $id );
		$items = $svc->getItems( $id );
		assert( (int) $items[0]['discount_amount'] === 100000, "Diskon baris harus tertahan di nilai baris (100000). Dapat: {$items[0]['discount_amount']}." );
		assert( (int) $items[0]['line_total'] === 0, "Total baris harus mentok di 0. Dapat: {$items[0]['line_total']}." );
		assert( (int) $sale['subtotal'] === 0, "Subtotal harus 0 bila satu-satunya baris tertahan penuh. Dapat: {$sale['subtotal']}." );
		assert( (int) $sale['grand_total'] === 0, "Grand total harus 0. Dapat: {$sale['grand_total']}." );

		$data2 = $this->base_data();
		$data2['items'][0]['discount_amount'] = -5000;
		$id2   = $svc->createDraft( $data2 );
		$sale2 = $svc->find( $id2 );
		assert( (int) $sale2['grand_total'] === 100000, "Diskon baris negatif harus dianggap 0 — grand total tetap 100000. Dapat: {$sale2['grand_total']}." );
		echo "  [PASS] test_item_discount_clamped\n";
	}

	/**
	 * C-14: penjualan yang tertahan sampai Rp0 — saat diterbitkan langsung
	 * 'lunas' (tidak ada yang ditagih, tidak masuk piutang) dan TIDAK
	 * membuat jurnal (JournalService menolak jurnal bernilai 0; pola yang
	 * sama seperti pembayaran kasbon tanpa jurnal). Stok tetap terpotong.
	 */
	private function test_zero_total_publish_lunas_no_journal( SaleService $svc ): void {
		global $wpdb;
		$migration = new \SagaraBaja\Core\Database\Migrations\Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' );
		$migration->up();
		$numbering = new NumberingService( $wpdb );
		$journal   = new \SagaraBaja\Modules\Accounting\Services\JournalService( $wpdb, $numbering );
		$stock     = new StockService( $wpdb );
		$svc2      = new SaleService( $wpdb, $numbering, $stock, $journal );

		$data = $this->base_data();
		$data['discount_amount'] = 150000; // melewati subtotal 100000
		$id = $svc2->createDraft( $data );
		$svc2->publish( $id );
		$sale = $svc2->find( $id );
		assert( (int) $sale['grand_total'] === 0, "Grand total penjualan tertahan harus 0. Dapat: {$sale['grand_total']}." );
		assert( $sale['status'] === 'lunas', "Penjualan total 0 harus langsung 'lunas' saat terbit — tidak ada sisa tagihan. Dapat: {$sale['status']}." );
		assert( $journal->findByRef( 'sale', $id ) === null, "Penjualan Rp0 TIDAK boleh membuat jurnal penjualan." );
		$rec = $stock->reconcile( 1, 1 );
		assert( $rec['is_balanced'] === true, "Kartu stok harus tetap balance setelah penjualan Rp0 terbit." );
		echo "  [PASS] test_zero_total_publish_lunas_no_journal\n";
	}
}

class PdfInvoiceServiceTest {
	public function run(): void {
		$svc = new PdfInvoiceService();

		$sale = [
			'doc_number'      => 'NTA-0001',
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'customer_id'     => null,
			'subtotal'        => 100000,
			'discount_amount' => 0,
			'tax_amount'      => 0,
			'grand_total'     => 100000,
			'paid_amount'     => 100000,
			'status'          => 'lunas',
		];
		$items = [[
			'product_id'      => 1,
			'product_name'    => 'Besi Beton 8mm',
			'unit_id'         => 1,
			'unit_name'       => 'batang',
			'qty'             => 2,
			'unit_price'      => 50000,
			'discount_amount' => 0,
			'line_total'      => 100000,
		]];
		$store = [ 'store_name' => 'Sagara Baja', 'store_address' => 'Bekasi', 'store_phone' => '021-123' ];

		$html = $svc->render( $sale, $items, [], $store );
		assert( str_contains( $html, 'NTA-0001' ), "HTML harus memuat nomor dokumen." );
		assert( str_contains( $html, 'NOTA' ),     "Non-resmi harus berjudul NOTA." );
		assert( str_contains( $html, 'Besi Beton 8mm' ), "Nama produk harus muncul di invoice." );
		echo "  [PASS] test_render_nota\n";

		// Invoice resmi: format FKP — judul FAKTUR PENJUALAN + blok tanda tangan
		$sale_resmi = array_merge( $sale, [ 'doc_number' => 'INV-0001', 'invoice_type' => 'resmi' ] );
		$html_resmi = $svc->render( $sale_resmi, $items, [], $store );
		assert( str_contains( $html_resmi, 'FAKTUR PENJUALAN' ),  "Invoice resmi harus berjudul FAKTUR PENJUALAN (format FKP)." );
		assert( str_contains( $html_resmi, 'Penerima' ), "Invoice resmi harus ada blok tanda tangan." );
		assert( str_contains( $html_resmi, 'Hormat Kami' ), "Invoice resmi harus ada blok Hormat Kami." );
		echo "  [PASS] test_render_invoice_resmi\n";

		$this->test_fkp_due_date( $svc, $sale, $items, $store );
		$this->test_fkp_payment_statuses( $svc, $sale, $items, $store );
		$this->test_fkp_discount_row( $svc, $sale, $items, $store );
		$this->test_fkp_no_tax_row( $svc, $sale, $items, $store );
		$this->test_fkp_buyer_and_thickness( $svc, $sale, $store );
		$this->test_fkp_cashier_signature( $svc, $sale, $items, $store );
		$this->test_recipient_signature_name( $svc, $sale, $items, $store );
		$this->test_logo_slot( $svc, $sale, $items, $store );
	}

	private function test_recipient_signature_name( PdfInvoiceService $svc, array $sale, array $items, array $store ): void {
		$customer = [ 'code' => 'PLG-0001', 'name' => 'Toko Berkah', 'address' => 'Setu, Bekasi', 'phone' => '08123456789' ];

		// Nota + faktur resmi: blok Penerima memuat nama pelanggan pemesan.
		$html_nota = $svc->render( $sale, $items, [], $store, $customer, 'Dita' );
		assert( str_contains( $html_nota, '( Toko Berkah )' ), 'Blok Penerima nota harus memuat nama pelanggan pemesan (0.17.51).' );
		assert( substr_count( $html_nota, '____________________' ) === 0, 'Nota dengan pelanggan + kasir terisi tidak boleh punya garis kosong.' );

		$sale_resmi = array_merge( $sale, [ 'doc_number' => 'INV-0002', 'invoice_type' => 'resmi' ] );
		$html_fkp = $svc->render( $sale_resmi, $items, [], $store, $customer, 'Dita' );
		assert( str_contains( $html_fkp, '( Toko Berkah )' ), 'Blok Penerima faktur resmi harus memuat nama pelanggan pemesan (0.17.51).' );

		// Penjualan lama tanpa pelanggan: blok Penerima tetap garis kosong.
		$html_umum = $svc->render( $sale, $items, [], $store, null, 'Dita' );
		assert( str_contains( $html_umum, '( ____________________ )' ), 'Tanpa pelanggan, blok Penerima nota tetap garis kosong.' );
		echo "  [PASS] test_recipient_signature_name\n";
	}

	private function test_logo_slot( PdfInvoiceService $svc, array $sale, array $items, array $store ): void {
		// Tanpa logo: kop nota tidak memuat gambar.
		$html = $svc->render( $sale, $items, [], $store );
		assert( ! str_contains( $html, '<img' ), 'Tanpa store_logo, invoice tidak boleh memuat gambar.' );

		// Dengan logo: kop nota + faktur memuat gambar logo.
		$store_logo = array_merge( $store, [ 'store_logo' => 'https://example.test/logo.png' ] );
		$html_nota  = $svc->render( $sale, $items, [], $store_logo );
		assert( str_contains( $html_nota, '<img' ) && str_contains( $html_nota, 'https://example.test/logo.png' ), 'Nota harus memuat logo bila store_logo terisi.' );

		$resmi       = array_merge( $sale, [ 'doc_number' => 'INV-LOGO', 'invoice_type' => 'resmi' ] );
		$html_faktur = $svc->render( $resmi, $items, [], $store_logo );
		assert( str_contains( $html_faktur, '<img' ) && str_contains( $html_faktur, 'https://example.test/logo.png' ), 'Faktur harus memuat logo bila store_logo terisi.' );
		echo "  [PASS] test_logo_slot\n";
	}

	private function test_fkp_due_date( PdfInvoiceService $svc, array $sale, array $items, array $store ): void {
		// Jatuh tempo = tanggal jual + 14 hari (aturan 0.5.2 / DUE_DAYS).
		assert( PdfInvoiceService::dueDate( '2026-11-20' ) === '2026-12-04', "dueDate harus +14 hari." );
		assert( PdfInvoiceService::dueDate( '2026-12-25' ) === '2027-01-08', "dueDate harus lintas bulan/tahun dengan benar." );

		$resmi = array_merge( $sale, [ 'doc_number' => 'INV-0002', 'invoice_type' => 'resmi', 'sale_date' => '2026-11-20' ] );
		$html  = $svc->render( $resmi, $items, [], $store );
		assert( str_contains( $html, 'Jatuh Tempo: 04/12/2026' ), "Faktur harus menampilkan jatuh tempo +14 hari." );
		assert( str_contains( $html, '20/11/2026' ), "Faktur harus menampilkan tanggal terbit." );
		echo "  [PASS] test_fkp_due_date\n";
	}

	private function test_fkp_payment_statuses( PdfInvoiceService $svc, array $sale, array $items, array $store ): void {
		$base = array_merge( $sale, [ 'doc_number' => 'INV-0003', 'invoice_type' => 'resmi' ] );

		// Lunas: label LUNAS + cap besar; blok 4 (0.17.2) selalu menampilkan
		// Sisa Tagihan (Rp 0 bila lunas).
		$lunas = $svc->render( $base, $items, [], $store );
		assert( str_contains( $lunas, 'LUNAS' ), "Lunas penuh harus berlabel LUNAS." );
		assert( str_contains( $lunas, "class='stamp'" ), "Cap status besar harus ada di blok ringkasan." );
		assert( str_contains( $lunas, 'Sisa Tagihan' ), "Blok 4 selalu menampilkan Sisa Tagihan (Rp 0 bila lunas)." );
		assert( PdfInvoiceService::paymentStatus( $base )['label'] === 'LUNAS', "paymentStatus lunas." );

		// Sebagian: label BAYAR SEBAGIAN + sisa tampil.
		$sebagian_sale = array_merge( $base, [ 'paid_amount' => 40000 ] );
		$sebagian      = $svc->render( $sebagian_sale, $items, [], $store );
		assert( str_contains( $sebagian, 'BAYAR SEBAGIAN' ), "Bayar sebagian harus berlabel BAYAR SEBAGIAN." );
		assert( str_contains( $sebagian, 'Sisa Tagihan' ), "Belum lunas harus menampilkan Sisa Tagihan." );
		assert( str_contains( $sebagian, 'Rp 60.000' ), "Sisa tagihan harus grand_total - paid_amount." );
		assert( PdfInvoiceService::paymentStatus( $sebagian_sale )['outstanding'] === 60000, "Outstanding sebagian = 60000." );

		// Belum bayar sama sekali.
		$belum_sale = array_merge( $base, [ 'paid_amount' => 0 ] );
		$belum      = $svc->render( $belum_sale, $items, [], $store );
		assert( str_contains( $belum, 'BELUM BAYAR' ), "Paid 0 harus berlabel BELUM BAYAR." );
		assert( PdfInvoiceService::paymentStatus( $belum_sale )['label'] === 'BELUM BAYAR', "paymentStatus belum bayar." );
		echo "  [PASS] test_fkp_payment_statuses\n";
	}

	private function test_fkp_discount_row( PdfInvoiceService $svc, array $sale, array $items, array $store ): void {
		$base = array_merge( $sale, [ 'doc_number' => 'INV-0004', 'invoice_type' => 'resmi' ] );

		$tanpa = $svc->render( $base, $items, [], $store );
		assert( ! str_contains( $tanpa, 'Diskon' ), "Diskon 0 tidak boleh memunculkan kata Diskon di faktur." );

		$dengan_sale = array_merge( $base, [ 'discount_amount' => 5000, 'grand_total' => 95000, 'paid_amount' => 95000 ] );
		$dengan      = $svc->render( $dengan_sale, $items, [], $store );
		assert( str_contains( $dengan, 'Diskon' ), "Diskon > 0 harus menampilkan baris Diskon." );
		assert( str_contains( $dengan, 'Rp 5.000' ), "Nominal diskon harus tampil." );
		echo "  [PASS] test_fkp_discount_row\n";
	}

	private function test_fkp_no_tax_row( PdfInvoiceService $svc, array $sale, array $items, array $store ): void {
		// Non-PKP: tidak ada baris PPN/pajak walau tax_amount terisi di data.
		$base = array_merge( $sale, [ 'doc_number' => 'INV-0005', 'invoice_type' => 'resmi', 'tax_amount' => 11000 ] );
		$html = $svc->render( $base, $items, [], $store );
		assert( ! str_contains( $html, 'PPN' ), "Faktur non-PKP tidak boleh memuat baris PPN." );
		assert( ! str_contains( $html, 'Pajak' ), "Faktur non-PKP tidak boleh memuat baris Pajak." );
		echo "  [PASS] test_fkp_no_tax_row\n";
	}

	private function test_fkp_buyer_and_thickness( PdfInvoiceService $svc, array $sale, array $store ): void {
		$customer = [ 'name' => 'CV Maju Bersama', 'address' => 'Jl. Industri No. 9', 'phone' => '0812-3456' ];
		$items    = [[
			'product_id'           => 2,
			'product_name'         => 'Holo Galvanis 40x40',
			'product_thickness_mm' => '1.2',
			'unit_id'              => 1,
			'unit_name'            => 'batang',
			'qty'                  => 4,
			'unit_price'           => 85000,
			'discount_amount'      => 0,
			'line_total'           => 340000,
		]];
		$resmi = array_merge( $sale, [
			'doc_number' => 'INV-0006', 'invoice_type' => 'resmi', 'customer_id' => 7,
			'subtotal' => 340000, 'grand_total' => 340000, 'paid_amount' => 340000,
		] );
		$html = $svc->render( $resmi, $items, [], $store, $customer );
		assert( str_contains( $html, 'Ditagihkan Kepada' ), "Blok pembeli harus berlabel 'Ditagihkan Kepada' (redesain 0.17.2)." );
		assert( ! str_contains( $html, 'Dibuat untuk' ), "Label lama 'Dibuat untuk' tidak boleh muncul lagi." );
		assert( str_contains( $html, 'CV Maju Bersama' ), "Nama pembeli harus tampil." );
		assert( str_contains( $html, 'Jl. Industri No. 9' ), "Alamat pembeli harus tampil." );
		assert( str_contains( $html, '0812-3456' ), "Telepon pembeli harus tampil." );
		assert( str_contains( $html, 'Tebal 1,2 mm' ), "Ketebalan produk harus tampil di deskripsi." );
		assert( str_contains( $html, '(Biru)' ), "Warna kategori ketebalan 1,2 mm adalah Biru." );

		// Produk tanpa ketebalan: deskripsi bersih tanpa embel-embel Tebal.
		$items[0]['product_thickness_mm'] = null;
		$html2 = $svc->render( $resmi, $items, [], $store, $customer );
		assert( ! str_contains( $html2, 'Tebal' ), "Produk tanpa ketebalan tidak menampilkan label Tebal." );
		echo "  [PASS] test_fkp_buyer_and_thickness\n";
	}

	private function test_fkp_cashier_signature( PdfInvoiceService $svc, array $sale, array $items, array $store ): void {
		$resmi = array_merge( $sale, [ 'doc_number' => 'INV-0007', 'invoice_type' => 'resmi' ] );

		$named = $svc->render( $resmi, $items, [], $store, null, 'Ramdan' );
		assert( str_contains( $named, 'Hormat Kami' ), "Blok Hormat Kami harus ada." );
		assert( str_contains( $named, '( Ramdan )' ), "Nama terang kasir harus tercetak di blok Hormat Kami." );

		$anon = $svc->render( $resmi, $items, [], $store );
		assert( str_contains( $anon, 'Hormat Kami' ), "Tanpa nama kasir blok Hormat Kami tetap ada." );
		echo "  [PASS] test_fkp_cashier_signature\n";
	}
}
