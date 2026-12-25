<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Database\Migrations\Migration_026_DeliveryNoteItems;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Inventory\Frontend\StockFrontend;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * AuditT01T02T03Test — perbaikan T-01/T-02/T-03 audit menyeluruh
 * Naufal (0.17.23).
 *
 * T-01: kolom Nilai Mutasi + Saldo Nilai kartu stok (Harga Pokok)
 * hanya untuk sb_view_stock_value (Owner/Admin/Keuangan); peran
 * lihat-stok lain (Kasir/Marketing/Gudang) hanya melihat jumlah
 * dan data nilai tidak dikirim server.
 * T-02: batas kredit pelanggan hanya diubah Owner/Admin
 * (sb_manage_special_customers) + audit lama→baru; gerbang SJ
 * memvalidasi TOTAL piutang tak tertutup pelanggan terhadap
 * batas kredit, bukan per penjualan.
 * T-03: diskon per baris > 0 memicu audit sale_discount yang sama
 * dengan diskon dokumen kasir, keduanya dicatat terpisah.
 */
class AuditT01T02T03Test {
	private SaleService $svc;
	private DeliveryNoteService $notes;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$this->seed( $wpdb );

		$numbering   = new NumberingService( $wpdb );
		$stock       = new StockService( $wpdb );
		$this->svc   = new SaleService( $wpdb, $numbering, $stock );
		$this->notes = new DeliveryNoteService( $wpdb, $numbering );

		$stock->add_stock( 1, 1, 1000.0, 'initial_stock', 'SEED/T01-001', 1, 40000, 'Stok Awal Testing' );

		$this->test_t01_capability_di_peran();
		$this->test_t01_kartu_stok_tanpa_nilai_untuk_kasir();
		$this->test_t01_kartu_stok_bernilai_untuk_keuangan();
		$this->test_t02_kasir_tidak_bisa_naikkan_batas_kredit();
		$this->test_t02_kasir_bisa_edit_tanpa_ubah_limit();
		$this->test_t02_owner_ubah_limit_tercatat_audit();
		$this->test_t02_limit_total_piutang_bukan_per_penjualan();
		$this->test_t02_kasbon_penuh_tetap_boleh_kirim();
		$this->test_t03_diskon_baris_tercatat_audit();
		$this->test_t03_diskon_baris_100_persen_tercatat_audit();

		$GLOBALS['_mock_caps']      = [];
		$GLOBALS['_mock_logged_in'] = false;
	}

	private function seed( $wpdb ): void {
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [
			'id' => 1, 'code' => 'GDG-UTAMA', 'name' => 'Gudang Utama', 'is_active' => 1,
		] );
		foreach ( [
			[ 'id' => 1, 'code' => 'PLG-0001', 'name' => 'Biasa Limit 700rb', 'is_special' => 0, 'credit_limit' => 700000 ],
			[ 'id' => 2, 'code' => 'PLG-0002', 'name' => 'Biasa Tanpa Limit', 'is_special' => 0, 'credit_limit' => 0 ],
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
		( new Migration_026_DeliveryNoteItems( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
	}

	private function loginWithCaps( array $caps ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = array_fill_keys( $caps, true );
	}

	private function audit_rows( string $action ): array {
		global $wpdb;
		return array_values( array_filter(
			$wpdb->tables[ $wpdb->prefix . 'sb_audit_logs' ] ?? [],
			static fn ( $r ) => ( $r['action'] ?? '' ) === $action
		) );
	}

	/** Penjualan terbit 10 × Rp50.000 = Rp500.000 untuk pelanggan tsb. */
	private function sale_terbit( int $customer_id, int $line_discount = 0 ): int {
		$id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => $customer_id,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 10, 'unit_price' => 50000, 'discount_amount' => $line_discount ],
			],
		] );
		$this->svc->publish( $id );
		return $id;
	}

	// ── T-01 ──────────────────────────────────────────────────────────────

	private function test_t01_capability_di_peran(): void {
		$defs = Roles::get_role_definitions();
		assert( ! empty( $defs[ Roles::ROLE_ADMIN ]['caps'][ Capabilities::VIEW_STOCK_VALUE ] ), 'T-01: Admin memegang sb_view_stock_value' );
		assert( empty( $defs[ Roles::ROLE_FINANCE ]['caps'][ Capabilities::VIEW_STOCK_VALUE ] ), 'Audit B: Keuangan legacy tidak lagi melihat nilai stok/HPP.' );
		assert( empty( $defs[ Roles::ROLE_FINANCE ]['caps'][ Capabilities::VIEW_FINANCIAL_REPORTS ] ), 'Audit B: Keuangan legacy tidak lagi melihat laporan keuangan/laba.' );
		assert( ! empty( $defs[ Roles::ROLE_FINANCE ]['caps'][ Capabilities::VIEW_INVENTORY ] ), 'T-01: Keuangan bisa membuka halaman Stok baca-saja' );
		foreach ( [ Roles::ROLE_CASHIER, Roles::ROLE_MARKETING, Roles::ROLE_WAREHOUSE ] as $role ) {
			assert( empty( $defs[ $role ]['caps'][ Capabilities::VIEW_STOCK_VALUE ] ), "T-01: {$role} TIDAK memegang sb_view_stock_value" );
		}
		assert( in_array( Capabilities::VIEW_STOCK_VALUE, Roles::get_all_capabilities(), true ), 'T-01: Owner/WP-admin menerima cap lewat daftar semua capability' );
		echo "  [PASS] test_t01_capability_di_peran\n";
	}

	private function test_t01_kartu_stok_tanpa_nilai_untuk_kasir(): void {
		// Kasir/Marketing/Gudang: sb_view_inventory tanpa nilai.
		$this->loginWithCaps( [ Capabilities::VIEW_INVENTORY ] );
		$html = StockFrontend::render_fragment( [ 'view' => '', 'tab' => 'mutasi', 'warehouse_id' => 0 ] );
		assert( str_contains( $html, 'Kartu Stok' ), 'T-01: kartu stok tetap tampil untuk kasir' );
		assert( str_contains( $html, 'Saldo Akhir' ), 'T-01: saldo jumlah tetap tampil untuk kasir' );
		assert( ! str_contains( $html, 'Nilai Mutasi' ), 'T-01: kolom Nilai Mutasi TIDAK tampil untuk kasir' );
		assert( ! str_contains( $html, 'Saldo Nilai' ), 'T-01: kolom Saldo Nilai TIDAK tampil untuk kasir' );
		// Nilai stok awal 1000 × 40.000 = Rp 40.000.000 tidak boleh bocor.
		assert( ! str_contains( $html, '40.000.000' ), 'T-01: nominal nilai stok tidak dikirim ke kasir' );
		echo "  [PASS] test_t01_kartu_stok_tanpa_nilai_untuk_kasir\n";
	}

	private function test_t01_kartu_stok_bernilai_untuk_keuangan(): void {
		$this->loginWithCaps( [ Capabilities::VIEW_INVENTORY, Capabilities::VIEW_STOCK_VALUE ] );
		$html = StockFrontend::render_fragment( [ 'view' => '', 'tab' => 'mutasi', 'warehouse_id' => 0 ] );
		assert( str_contains( $html, 'Nilai Mutasi' ), 'T-01: kolom Nilai Mutasi tampil untuk Keuangan' );
		assert( str_contains( $html, 'Saldo Nilai' ), 'T-01: kolom Saldo Nilai tampil untuk Keuangan' );
		assert( str_contains( $html, '40.000.000' ), 'T-01: nominal nilai stok tampil untuk Keuangan' );
		echo "  [PASS] test_t01_kartu_stok_bernilai_untuk_keuangan\n";
	}

	// ── T-02 ──────────────────────────────────────────────────────────────

	private function test_t02_kasir_tidak_bisa_naikkan_batas_kredit(): void {
		global $wpdb;
		$this->loginWithCaps( [ Capabilities::PROCESS_SALE ] );
		$thrown = null;
		try {
			SalesFrontend::processCustomerSave( [
				'customer_id' => 2, 'code' => 'PLG-0002', 'name' => 'Biasa Tanpa Limit',
				'phone' => '081200000002', 'address' => 'Jl. Uji No. 2',
				'credit_limit' => '5000000', 'notes' => '', 'is_special' => '0', 'discount_pct' => 0,
			] );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T-02: kasir menaikkan batas kredit harus ditolak' );
		assert( str_contains( $thrown->getMessage(), 'batas kredit' ), 'T-02: pesan menyebut batas kredit' );
		$found = ( new CustomerRepository( $wpdb ) )->find( 2 );
		assert( (int) $found['credit_limit'] === 0, 'T-02: batas kredit tidak berubah sesudah ditolak' );

		// Pelanggan baru dari kasir dengan limit > 0 juga ditolak.
		$thrown = null;
		try {
			SalesFrontend::processCustomerSave( [
				'customer_id' => 0, 'code' => 'PLG-0099', 'name' => 'Baru Berlimit',
				'phone' => '081200000099', 'address' => 'Jl. Uji No. 99',
				'credit_limit' => '1000000', 'notes' => '', 'is_special' => '0', 'discount_pct' => 0,
			] );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T-02: kasir membuat pelanggan berlimit harus ditolak' );
		echo "  [PASS] test_t02_kasir_tidak_bisa_naikkan_batas_kredit\n";
	}

	private function test_t02_kasir_bisa_edit_tanpa_ubah_limit(): void {
		global $wpdb;
		$this->loginWithCaps( [ Capabilities::PROCESS_SALE ] );
		// Form mengembalikan limit yang sama (700.000) — boleh.
		SalesFrontend::processCustomerSave( [
			'customer_id' => 1, 'code' => 'PLG-0001', 'name' => 'Biasa Limit 700rb',
			'phone' => '081299999999', 'address' => 'Jl. Uji No. 1',
			'credit_limit' => '700000', 'notes' => '', 'is_special' => '0', 'discount_pct' => 0,
		] );
		$found = ( new CustomerRepository( $wpdb ) )->find( 1 );
		assert( $found['phone'] === '081299999999', 'T-02: kasir tetap bisa mengubah data dasar pelanggan' );
		assert( (int) $found['credit_limit'] === 700000, 'T-02: batas kredit tetap 700.000' );
		echo "  [PASS] test_t02_kasir_bisa_edit_tanpa_ubah_limit\n";
	}

	private function test_t02_owner_ubah_limit_tercatat_audit(): void {
		global $wpdb;
		$this->loginWithCaps( [ Capabilities::PROCESS_SALE, Capabilities::MANAGE_SPECIAL_CUSTOMERS ] );
		$before = count( $this->audit_rows( 'customer_credit_limit_changed' ) );
		SalesFrontend::processCustomerSave( [
			'customer_id' => 2, 'code' => 'PLG-0002', 'name' => 'Biasa Tanpa Limit',
			'phone' => '081200000002', 'address' => 'Jl. Uji No. 2',
			'credit_limit' => '300000', 'notes' => '', 'is_special' => '0', 'discount_pct' => 0,
		] );
		$found = ( new CustomerRepository( $wpdb ) )->find( 2 );
		assert( (int) $found['credit_limit'] === 300000, 'T-02: Owner/Admin bisa mengubah batas kredit' );
		$rows = $this->audit_rows( 'customer_credit_limit_changed' );
		assert( count( $rows ) === $before + 1, 'T-02: perubahan batas kredit menghasilkan 1 entri audit' );
		$last = $rows[ count( $rows ) - 1 ];
		$old  = json_decode( (string) $last['old_values'], true );
		$new  = json_decode( (string) $last['new_values'], true );
		assert( (int) $old['credit_limit'] === 0, 'T-02: audit memuat limit lama' );
		assert( (int) $new['credit_limit'] === 300000, 'T-02: audit memuat limit baru' );
		echo "  [PASS] test_t02_owner_ubah_limit_tercatat_audit\n";
	}

	// 0.17.89: gerbang batas-kredit/piutang dihapus — SJ hanya lolos
	// bila penjualan lunas uang nyata, apa pun limit pelanggannya.
	private function test_t02_limit_total_piutang_bukan_per_penjualan(): void {
		$sale1 = $this->sale_terbit( 1 );
		$thrown = null;
		try {
			$this->notes->create( $sale1, [], 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T-02: SJ atas penjualan belum lunas harus ditolak walau sisa dalam limit' );
		assert( str_contains( $thrown->getMessage(), 'ditahan sampai penjualan' ), 'T-02: pesan menyebut surat jalan ditahan sampai lunas' );
		assert( $this->notes->listBySale( $sale1 ) === [], 'T-02: penolakan tidak meninggalkan SJ' );

		// Sesudah lunas penuh, SJ terbit tanpa peduli limit/piutang lama.
		$this->svc->addPayment( $sale1, [ 'method' => 'tunai', 'amount' => 500000, 'created_by' => 1 ] );
		$note = $this->notes->create( $sale1, [], 1 );
		assert( $note['status'] === 'issued', 'T-02: SJ penjualan lunas harus terbit.' );
		echo "  [PASS] test_t02_limit_total_piutang_bukan_per_penjualan\n";
	}

	private function test_t02_kasbon_penuh_tetap_boleh_kirim(): void {
		// 0.17.89: kasbon penuh TIDAK membuka surat jalan.
		$sale3 = $this->sale_terbit( 1 );
		$this->svc->addPayment( $sale3, [ 'method' => 'kasbon', 'amount' => 500000, 'created_by' => 1 ] );
		$thrown = null;
		try {
			$this->notes->create( $sale3, [], 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T-02: SJ atas penjualan kasbon penuh (belum lunas) harus ditolak' );
		assert( str_contains( $thrown->getMessage(), 'ditahan sampai penjualan' ), 'T-02: pesan menyebut surat jalan ditahan sampai lunas' );
		echo "  [PASS] test_t02_kasbon_penuh_tetap_boleh_kirim\n";
	}

	// ── T-03 ──────────────────────────────────────────────────────────────

	private function test_t03_diskon_baris_tercatat_audit(): void {
		$before = count( $this->audit_rows( 'sale_discount' ) );
		// Tanpa diskon dokumen, diskon baris 100.000 dari gross 500.000.
		$id = $this->sale_terbit( 2, 100000 );
		$rows = $this->audit_rows( 'sale_discount' );
		assert( count( $rows ) === $before + 1, 'T-03: penjualan berdiskon baris menghasilkan 1 entri audit' );
		$values = json_decode( (string) $rows[ count( $rows ) - 1 ]['new_values'], true );
		$sale   = $this->svc->find( $id );
		assert( $values['doc_number'] === $sale['doc_number'], 'T-03: audit memuat nomor dokumen' );
		assert( (int) $values['cashier_discount_amount'] === 0, 'T-03: komponen diskon dokumen tercatat 0 terpisah' );
		assert( (int) $values['line_discount_amount'] === 100000, 'T-03: audit memuat nominal diskon baris' );
		assert( (float) $values['line_discount_pct'] === 20.0, 'T-03: audit memuat persen diskon baris dari gross' );
		echo "  [PASS] test_t03_diskon_baris_tercatat_audit\n";
	}

	private function test_t03_diskon_baris_100_persen_tercatat_audit(): void {
		$before = count( $this->audit_rows( 'sale_discount' ) );
		// Diskon baris 100% → grand_total Rp0, tetap wajib berjejak.
		$id   = $this->sale_terbit( 2, 500000 );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['grand_total'] === 0, 'T-03: diskon baris 100% menghasilkan grand total Rp0' );
		$rows = $this->audit_rows( 'sale_discount' );
		assert( count( $rows ) === $before + 1, 'T-03: penjualan Rp0 berdiskon baris tetap menghasilkan entri audit' );
		$values = json_decode( (string) $rows[ count( $rows ) - 1 ]['new_values'], true );
		assert( (float) $values['line_discount_pct'] === 100.0, 'T-03: persen diskon baris 100% tercatat' );
		echo "  [PASS] test_t03_diskon_baris_100_persen_tercatat_audit\n";
	}
}
