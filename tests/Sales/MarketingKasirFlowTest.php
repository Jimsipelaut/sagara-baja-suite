<?php
namespace SagaraBaja\Tests\Sales;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_029_StockAdjustmentAccount;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Purchasing\Frontend\PurchasingFrontend;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Inventory\Frontend\StockFrontend;

/**
 * 0.17.61 — alur peran baru (keputusan user 22 Des 2026):
 * konsumen beli ke Marketing (2 user, penjualan+PO punya sendiri),
 * kasir terima uang + riwayat + laba, Ramdan approve PO/kasbon +
 * semua. Diskon marketing fleksibel teraudit, tidak boleh di bawah
 * modal, kasbon tunggu approve Ramdan, void hanya Ramdan+kasir,
 * stok kurang ditolak, surat jalan supir tulis tangan.
 * 0.17.89: nota/invoice Marketing masuk antrean kasir, stok +
 * surat jalan keluar sesudah kasir menerima lunas, kasir cetak.
 */
class MarketingKasirFlowTest {
	private SaleService $svc;
	private StockService $stock;

	public function run(): void {
		$this->setupData();
		$this->test_role_caps();
		$this->test_marketing_checkout_unpaid_sj_own_only();
		$this->test_discount_flexible_audit_and_below_cost_rejected();
		$this->test_master_price_below_cost_message();
		$this->test_stock_insufficient_rejected();
		$this->test_kasbon_waits_ramdan_then_kasir_paid();
		$this->test_void_only_ramdan_kasir();
		$this->test_po_own_only_and_approve_ramdan();
		$this->test_dashboard_tiles_per_role();
		$this->test_kasir_must_lunas();
		$this->test_return_exchange_no_refund();
		$this->test_return_exchange_total_multi_replacement();
		$this->test_retur_kasir_belum_lunas_dan_riwayat_marketing();
		$this->test_marketing_add_customer_and_stock_no_cost();
		$this->test_antrean_reservasi_dan_void_pending();
		$this->test_cost_price_only_ramdan();
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_logged_in'] = false;
	}

	private function loginCaps( array $caps ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps'] = array_fill_keys( $caps, true );
		$GLOBALS['_mock_current_user_id'] = 1;
	}

	private function marketingCaps(): array {
		return array_keys( array_filter( Roles::get_role_definitions()[ Roles::ROLE_MARKETING ]['caps'] ) );
	}

	private function setupData(): void {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_029_StockAdjustmentAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$GLOBALS['_mock_options'] = [];
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GD-UTAMA', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [ 'id' => 1, 'code' => 'PLG-1', 'name' => 'Pelanggan Uji', 'phone' => '08', 'address' => 'Jl Uji', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'HLO-1', 'name' => 'Hollow Uji', 'base_unit_id' => 1, 'is_active' => 1,
			'cost_price' => 40000, 'sell_price_retail' => 50000, 'sell_price_wholesale' => 50000, 'sell_price_project' => 50000,
		] );
		$numbering = new NumberingService( $wpdb );
		$this->stock = new StockService( $wpdb );
		$this->svc = new SaleService( $wpdb, $numbering, $this->stock, new JournalService( $wpdb, $numbering ) );
		$this->stock->add_stock( 1, 1, 20.0, 'initial_stock', 'SEED/MK', 1, 40000, 'Stok awal' );
	}

	private function checkoutMarketing( array $over = [] ): int {
		return $this->svc->checkout( array_merge( [
			'invoice_type' => 'non_resmi', 'sale_date' => date( 'Y-m-d' ), 'warehouse_id' => 1,
			'customer_id' => 1, 'cashier_user_id' => 1, 'created_by' => 1,
			'marketing_checkout' => true, 'discount_amount' => 0,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
		], $over['data'] ?? [] ), array_merge( [
			'method' => 'tunai', 'amount' => 999999, 'created_by' => 1,
		], $over['payment'] ?? [] ) );
	}

	private function test_role_caps(): void {
		$defs = Roles::get_role_definitions();
		$m = $defs[ Roles::ROLE_MARKETING ]['caps'];
		$k = $defs[ Roles::ROLE_CASHIER ]['caps'];
		assert( ! empty( $m[ Capabilities::CREATE_SALES ] ) && empty( $m[ Capabilities::PROCESS_SALE ] ), 'Marketing buat penjualan tanpa terima uang.' );
		assert( empty( $m[ Capabilities::VIEW_PROFIT ] ) && empty( $m[ Capabilities::APPROVE_PO ] ) && empty( $m[ Capabilities::APPROVE_KASBON ] ) && empty( $m[ Capabilities::VOID_TRANSACTION ] ), 'Marketing tanpa laba/approve/void.' );
		assert( empty( $m[ Capabilities::CREATE_SALE_RETURN ] ) && ! empty( $k[ Capabilities::CREATE_SALE_RETURN ] ) && ! empty( $defs[ Roles::ROLE_ADMIN ]['caps'][ Capabilities::CREATE_SALE_RETURN ] ), '0.17.98: retur diproses kasir/Admin, bukan marketing.' );
		assert( empty( $m[ Capabilities::MANAGE_COST_PRICE ] ) && empty( $defs[ Roles::ROLE_ADMIN ]['caps'][ Capabilities::MANAGE_COST_PRICE ] ) && ! empty( $defs[ Roles::ROLE_OWNER ]['caps'][ Capabilities::MANAGE_COST_PRICE ] ), 'Modal hanya Ramdan.' );
		assert( ! empty( $m[ Capabilities::VIEW_INVENTORY ] ) && empty( $m[ Capabilities::VIEW_STOCK_VALUE ] ), 'Marketing lihat jumlah stok tanpa nilai modal.' );
		assert( ! empty( $k[ Capabilities::VIEW_PROFIT ] ) && ! empty( $k[ Capabilities::VOID_TRANSACTION ] ) && ! empty( $k[ Capabilities::PROCESS_SALE ] ), 'Kasir laba+void+terima uang.' );
		foreach ( [ Capabilities::VIEW_PROFIT, Capabilities::APPROVE_PO, Capabilities::APPROVE_KASBON, Capabilities::VOID_TRANSACTION, Capabilities::RECEIVE_GOODS, Capabilities::PAY_SUPPLIER ] as $cap ) {
			assert( ! empty( $defs[ Roles::ROLE_OWNER ]['caps'][ $cap ] ), "Owner wajib {$cap}." );
		}
		echo "  [PASS] test_role_caps_marketing_kasir_ramdan\n";
	}

	private function test_marketing_checkout_unpaid_sj_own_only(): void {
		global $wpdb;
		$id = $this->checkoutMarketing();
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'terbit' && (int) $sale['paid_amount'] === 0, 'Penjualan marketing terbit belum bayar (uang kasir).' );
		assert( (int) $sale['created_by'] === 1, 'Pembuat marketing tercatat.' );
		// 0.17.89/0.17.91: sebelum kasir lunas stok belum keluar dan
		// surat jalan belum terbit — dokumen di antrean kasir.
		assert( ! empty( $sale['stock_pending'] ), 'Penjualan marketing antrean kasir: stok belum keluar.' );
		assert( $this->stock->get_balance( 1, 1 ) === 20.0, 'Stok belum berkurang sebelum kasir menerima lunas.' );
		$notes = new DeliveryNoteService( $wpdb, new NumberingService( $wpdb ) );
		assert( $notes->findActiveBySale( $id ) === null, 'Surat jalan belum terbit sebelum lunas.' );
		$thrown = false;
		try {
			$notes->create( $id, [], 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Surat jalan atas penjualan belum lunas harus ditolak.' );

		// Penjualan marketing lain (created_by 2) tidak terlihat.
		$other = $this->svc->createDraft( [
			'invoice_type' => 'non_resmi', 'sale_date' => date( 'Y-m-d' ), 'warehouse_id' => 1,
			'customer_id' => 1, 'cashier_user_id' => 2, 'created_by' => 2,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 50000 ] ],
		] );
		$this->loginCaps( $this->marketingCaps() );
		$ids = array_map( static fn( $r ) => (int) $r['id'], SalesFrontend::list_sales() );
		assert( in_array( $id, $ids, true ) && ! in_array( $other, $ids, true ), 'Marketing hanya lihat penjualan sendiri.' );
		assert( ! SalesFrontend::can_view_sale( $this->svc->find( $other ) ), 'Detail penjualan marketing lain ditolak.' );
		$queue = array_map( static fn( $r ) => (int) $r['id'], SalesFrontend::list_sales( 100, true ) );
		assert( in_array( $id, $queue, true ), 'Antrean kasir memuat penjualan belum bayar.' );

		// Sesudah kasir menerima uang lunas, surat jalan otomatis
		// terbit (kasir mencetak) — manual create kedua ditolak
		// karena semua qty sudah terkirim.
		$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		assert( $this->svc->find( $id )['status'] === 'lunas', 'Penjualan harus lunas sesudah bayar penuh.' );
		$sj = $notes->findActiveBySale( $id );
		assert( $sj !== null && trim( (string) $sj['driver_name'] ) === '', 'Surat jalan otomatis terbit sesudah lunas, supir kosong tulis tangan.' );
		echo "  [PASS] test_marketing_checkout_unpaid_sj_own_only\n";
	}

	private function test_discount_flexible_audit_and_below_cost_rejected(): void {
		global $wpdb;
		// Diskon dokumen 10rb: bersih 90rb >= modal 80rb — boleh.
		$id = $this->checkoutMarketing( [ 'data' => [ 'discount_amount' => 10000 ] ] );
		assert( (int) $this->svc->find( $id )['grand_total'] === 90000, 'Diskon marketing fleksibel diterima.' );
		$audit = array_filter( (array) ( $wpdb->tables[ $wpdb->prefix . 'sb_audit_logs' ] ?? [] ),
			static fn( $r ) => ( $r['action'] ?? '' ) === 'sale_discount' );
		assert( count( $audit ) >= 1, 'Diskon marketing tercatat audit.' );
		// Diskon 30rb: bersih 70rb < modal 80rb — ditolak, tanpa dokumen baru.
		$before = count( (array) $wpdb->tables[ $wpdb->prefix . 'sb_sales' ] );
		$thrown = null;
		try { $this->checkoutMarketing( [ 'data' => [ 'discount_amount' => 30000 ] ] ); }
		catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'di bawah modal' ), 'Jual di bawah modal ditolak server.' );
		assert( count( (array) $wpdb->tables[ $wpdb->prefix . 'sb_sales' ] ) === $before, 'Penolakan modal tanpa dokumen yatim.' );
		echo "  [PASS] test_discount_flexible_audit_and_below_cost_rejected\n";
	}

	private function test_master_price_below_cost_message(): void {
		// 0.17.79 UAT 24 Des: harga jual master (15rb) di bawah modal
		// (40rb) tanpa diskon — pesan menyebut harga master salah +
		// Ramdan, TANPA menyuruh kurangi diskon yang tidak ada.
		$thrown = null;
		try { $this->checkoutMarketing( [ 'data' => [ 'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 15000, 'discount_amount' => 0 ] ] ] ] ); }
		catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null, 'Harga master di bawah modal tetap ditolak.' );
		$msg = $thrown->getMessage();
		assert( str_contains( $msg, 'master barang salah' ) && str_contains( $msg, 'Ramdan' ), 'Pesan menyebut master salah + Ramdan: ' . $msg );
		assert( ! str_contains( $msg, 'Kurangi diskonnya' ), 'Pesan tanpa diskon tidak menyuruh kurangi diskon.' );
		// 0.17.94 UAT 25 Des: angka modal tidak boleh bocor ke Marketing.
		assert( str_contains( $msg, '15.000' ) && ! str_contains( $msg, '40.000' ), 'Pesan menyebut harga jual tanpa angka modal: ' . $msg );
		assert( str_contains( $msg, 'batas minimum' ), 'Pesan non-Owner memakai batas minimum tanpa angka.' );
		// POS bisa di-scroll: panel kanan overflow-y auto + min-height 0.
		$pos = (string) file_get_contents( __DIR__ . '/../../modules/sales/Frontend/PosFrontend.php' );
		assert( str_contains( $pos, 'id="pos-right-panel"' ) && str_contains( $pos, 'overflow-y:auto;overflow-x:hidden' ), 'Panel kanan POS bisa di-scroll.' );
		echo "  [PASS] test_master_price_below_cost_message\n";
	}

	private function test_stock_insufficient_rejected(): void {
		$thrown = null;
		try {
			$this->checkoutMarketing( [ 'data' => [ 'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 999, 'unit_price' => 50000 ] ] ] ] );
		} catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'Stok tidak mencukupi' ), 'Stok kurang penjualan marketing ditolak.' );
		echo "  [PASS] test_stock_insufficient_rejected\n";
	}

	private function test_kasbon_waits_ramdan_then_kasir_paid(): void {
		// 0.17.62: kasbon bawaan mati — Ramdan mengaktifkan dulu.
		SettingsRepository::update( [ 'sb_kasbon_enabled' => 1 ] );
		global $wpdb;
		$id = $this->checkoutMarketing( [ 'payment' => [ 'method' => 'kasbon', 'amount' => 0 ] ] );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'draft' && ( $sale['kasbon_approval_status'] ?? '' ) === 'menunggu_ramdan', 'Kasbon marketing menunggu Ramdan, belum terbit.' );
		// Kasir belum bisa terima uang (masih draft).
		$thrown = null;
		try { $this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 3 ] ); }
		catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null, 'Uang kasir ditolak sebelum kasbon disetujui.' );
		// Marketing tidak bisa terbitkan/approve sendiri.
		$this->loginCaps( $this->marketingCaps() );
		$thrown = null;
		try { SalesFrontend::processSalePublish( [ 'sale_id' => $id ] ); } catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'menunggu persetujuan Ramdan' ), 'Marketing tidak bisa terbitkan kasbon sendiri.' );
		$thrown = null;
		try { SalesFrontend::processKasbonApprove( [ 'sale_id' => $id ] ); } catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null, 'Approve kasbon tanpa cap Owner ditolak.' );
		// Ramdan approve.
		$this->loginCaps( [ Capabilities::APPROVE_KASBON, Capabilities::VIEW_SALES, Capabilities::MANAGE_SETTINGS, Capabilities::MANAGE_COST_PRICE ] ); // Ramdan (Owner)
		SalesFrontend::processKasbonApprove( [ 'sale_id' => $id ] );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'terbit' && ( $sale['kasbon_approval_status'] ?? '' ) === 'disetujui', 'Kasbon disetujui Ramdan lalu terbit.' );
		// 0.17.62: kasir langsung terima tunai tanpa shift.
		$this->loginCaps( [ Capabilities::PROCESS_SALE, Capabilities::VIEW_SALES ] );
		SalesFrontend::processSalePayment( [ 'sale_id' => $id, 'amount' => 100000, 'method' => 'tunai' ] );
		assert( $this->svc->find( $id )['status'] === 'lunas', 'Kasir menerima pelunasan kasbon.' );
		echo "  [PASS] test_kasbon_waits_ramdan_then_kasir_paid\n";
	}

	private function test_void_only_ramdan_kasir(): void {
		$id = $this->checkoutMarketing();
		$this->loginCaps( $this->marketingCaps() );
		$thrown = null;
		try { SalesFrontend::handleSaleVoid(); } catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'hanya Ramdan dan kasir' ), 'Marketing tidak bisa void.' );
		$this->loginCaps( [ Capabilities::VOID_TRANSACTION, Capabilities::PROCESS_SALE ] );
		SalesFrontend::processSaleVoid( [ 'sale_id' => $id, 'reason' => 'Salah input' ] );
		assert( $this->svc->find( $id )['status'] === 'batal', 'Kasir bisa void penjualan marketing.' );
		echo "  [PASS] test_void_only_ramdan_kasir\n";
	}

	private function test_po_own_only_and_approve_ramdan(): void {
		global $wpdb;
		foreach ( [ [ 'id' => 1, 'doc_number' => 'PO-SB/1', 'created_by' => 1 ], [ 'id' => 2, 'doc_number' => 'PO-SB/2', 'created_by' => 2 ] ] as $po ) {
			$wpdb->insert( $wpdb->prefix . 'sb_purchase_orders', array_merge( $po, [
				'supplier_id' => 1, 'warehouse_id' => 1, 'po_date' => date( 'Y-m-d' ),
				'grand_total' => 100000, 'paid_amount' => 0, 'status' => 'draft',
			] ) );
		}
		$this->loginCaps( $this->marketingCaps() );
		$ids = array_map( static fn( $r ) => (int) $r['id'], PurchasingFrontend::list_pos() );
		assert( $ids === [ 1 ], 'Marketing hanya lihat PO sendiri.' );
		$thrown = null;
		try { PurchasingFrontend::processPoApprove( [ 'po_id' => 1 ] ); } catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'Hanya Ramdan' ), 'Approve PO hanya Ramdan.' );
		echo "  [PASS] test_po_own_only_and_approve_ramdan\n";
	}

	private function test_dashboard_tiles_per_role(): void {
		$this->loginCaps( $this->marketingCaps() );
		$labels = array_column( DashboardFrontend::tiles_for_current_user(), 'label' );
		assert( in_array( 'Buat Penjualan', $labels, true ) && in_array( 'Penjualan Saya', $labels, true ) && in_array( 'PO Saya', $labels, true ), 'Tile marketing sederhana.' );
		assert( ! in_array( 'Laba Kotor & Bersih', $labels, true ), 'Marketing tanpa tile laba.' );
		$kasir_caps = array_keys( array_filter( Roles::get_role_definitions()[ Roles::ROLE_CASHIER ]['caps'] ) );
		$this->loginCaps( $kasir_caps );
		$labels = array_column( DashboardFrontend::tiles_for_current_user(), 'label' );
		assert( in_array( 'Terima Uang', $labels, true ) && in_array( 'Dokumen & Riwayat', $labels, true ) && in_array( 'Laba Kotor & Bersih', $labels, true ), 'Tile kasir terima uang/dokumen/laba.' );
		echo "  [PASS] test_dashboard_tiles_per_role\n";
	}
	private function test_kasir_must_lunas(): void {
		global $wpdb;
		$id = $this->checkoutMarketing(); // total 100rb belum bayar
		$this->loginCaps( [ Capabilities::PROCESS_SALE, Capabilities::VIEW_SALES ] );
		$thrown = null;
		try { SalesFrontend::processSalePayment( [ 'sale_id' => $id, 'amount' => 50000, 'method' => 'transfer' ] ); }
		catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'harus lunas' ), 'Bayar sebagian di kasir ditolak.' );
		$thrown = null;
		try { SalesFrontend::processSalePayment( [ 'sale_id' => $id, 'amount' => 100000, 'method' => 'kasbon' ] ); }
		catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'tidak mencatat kasbon' ), 'Kasbon di kasir ditolak.' );
		assert( (int) $this->svc->find( $id )['paid_amount'] === 0, 'Penolakan tanpa pembayaran tercatat.' );
		$stock_before = $this->stock->get_balance( 1, 1 );
		SalesFrontend::processSalePayment( [ 'sale_id' => $id, 'amount' => 100000, 'method' => 'transfer' ] );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'lunas' && empty( $sale['stock_pending'] ), 'Kasir terima lunas penuh, stok keluar.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_before - 2.0, 'Stok berkurang tepat sesudah lunas.' );
		global $wpdb;
		$sj = ( new DeliveryNoteService( $wpdb, new NumberingService( $wpdb ) ) )->findActiveBySale( $id );
		assert( $sj !== null && trim( (string) $sj['driver_name'] ) === '', 'Surat jalan terbit sesudah lunas, supir kosong tulis tangan, kasir cetak.' );
		echo "  [PASS] test_kasir_must_lunas_no_partial\n";
	}

	private function test_return_exchange_no_refund(): void {
		global $wpdb;
		$id = $this->checkoutMarketing(); // 2 x 50rb
		$this->loginCaps( [ Capabilities::PROCESS_SALE, Capabilities::VIEW_SALES ] );
		SalesFrontend::processSalePayment( [ 'sale_id' => $id, 'amount' => 100000, 'method' => 'transfer' ] );
		$item_id = (int) $this->svc->getItems( $id )[0]['id'];
		$stock_before = $this->stock->get_balance( 1, 1 );
		// 0.17.98: Marketing TIDAK memproses retur (server-side),
		// walau penjualan miliknya sendiri.
		$this->loginCaps( $this->marketingCaps() );
		$thrown = null;
		try { SalesFrontend::processSaleReturnExchange( [ 'sale_id' => $id, 'items' => [ [ 'sale_item_id' => $item_id, 'qty' => 1 ] ], 'replacement_product_id' => 1, 'replacement_qty' => 1 ] ); }
		catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'Retur diproses kasir' ), 'Marketing ditolak memproses retur.' );
		// Kasir: nilai pengganti tidak sama ditolak.
		$this->loginCaps( [ Capabilities::PROCESS_SALE, Capabilities::VIEW_SALES, Capabilities::CREATE_SALE_RETURN ] );
		$thrown = null;
		try { SalesFrontend::processSaleReturnExchange( [ 'sale_id' => $id, 'items' => [ [ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ] ], 'replacement_product_id' => 1, 'replacement_qty' => 2 ] ); }
		catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'harus sama' ), 'Pengganti nilai beda ditolak.' );
		// Tukar sejenis 1-1: stok net tetap, uang/total tetap.
		SalesFrontend::processSaleReturnExchange( [ 'sale_id' => $id, 'items' => [ [ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ] ], 'replacement_product_id' => 1, 'replacement_qty' => 1, 'reason' => 'Salah ukuran' ] );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['grand_total'] === 100000 && (int) $sale['paid_amount'] === 100000 && $sale['status'] === 'lunas', 'Tukar barang: uang tidak kembali, total tetap.' );
		assert( (float) $this->stock->get_balance( 1, 1 ) === (float) $stock_before, 'Stok lama kembali + pengganti keluar (net sama).' );
		$rets = array_values( (array) $wpdb->tables[ $wpdb->prefix . 'sb_sale_returns' ] );
		$last = end( $rets );
		assert( ( $last['return_type'] ?? '' ) === 'tukar' && (int) $last['refund_cash_amount'] === 0, 'Retur tercatat tukar tanpa refund.' );
		echo "  [PASS] test_return_exchange_no_refund\n";
	}

	// 0.17.97 (keputusan user 25 Des 2026): nilai retur = TOTAL
	// harga barang yang diretur. Beli 5, retur 3 (3 x Rp50rb =
	// Rp150rb), tukar 2 barang beda jenis total Rp150rb. Barang
	// retur masuk lagi ke stok, stok pengganti berkurang, total
	// kurang/lebih ditolak, pengganti di bawah modal hanya Owner.
	private function test_return_exchange_total_multi_replacement(): void {
		global $wpdb;
		foreach ( [
			[ 'id' => 12, 'sku' => 'HLO-12', 'name' => 'Besi Pengganti A', 'cost_price' => 60000, 'sell_price_retail' => 100000 ],
			[ 'id' => 13, 'sku' => 'HLO-13', 'name' => 'Pipa Pengganti B', 'cost_price' => 30000, 'sell_price_retail' => 50000 ],
			[ 'id' => 14, 'sku' => 'HLO-14', 'name' => 'Barang Harga Master Salah', 'cost_price' => 40000, 'sell_price_retail' => 25000 ],
		] as $prod ) {
			$wpdb->insert( $wpdb->prefix . 'sb_products', array_merge( [ 'base_unit_id' => 1, 'is_active' => 1, 'sell_price_wholesale' => $prod['sell_price_retail'], 'sell_price_project' => $prod['sell_price_retail'] ], $prod ) );
			$this->stock->add_stock( $prod['id'], 1, 10.0, 'initial_stock', 'SEED/RT' . $prod['id'], 1, $prod['cost_price'], 'Stok awal' );
		}
		$id = $this->checkoutMarketing( [ 'data' => [ 'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 5, 'unit_price' => 50000, 'discount_amount' => 0 ] ] ] ] );
		$this->loginCaps( [ Capabilities::PROCESS_SALE, Capabilities::VIEW_SALES ] );
		SalesFrontend::processSalePayment( [ 'sale_id' => $id, 'amount' => 250000, 'method' => 'tunai' ] );
		$item_id = (int) $this->svc->getItems( $id )[0]['id'];
		$stok1 = $this->stock->get_balance( 1, 1 );
		$stok2 = $this->stock->get_balance( 12, 1 );
		$stok3 = $this->stock->get_balance( 13, 1 );
		// 0.17.98: kasir memproses retur penjualan marketing.
		$this->loginCaps( [ Capabilities::PROCESS_SALE, Capabilities::VIEW_SALES, Capabilities::CREATE_SALE_RETURN ] );
		$items3 = [ [ 'sale_item_id' => $item_id, 'qty' => 3, 'condition' => 'baik' ] ];
		// Total pengganti kurang (Rp100rb < Rp150rb) ditolak.
		$thrown = null;
		try { SalesFrontend::processSaleReturnExchange( [ 'sale_id' => $id, 'items' => $items3, 'replacements' => [ [ 'product_id' => 12, 'qty' => 1 ] ] ] ); }
		catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'sama persis' ), 'Total pengganti kurang dari nilai retur ditolak.' );
		// Total pengganti lebih (Rp200rb > Rp150rb) ditolak.
		$thrown = null;
		try { SalesFrontend::processSaleReturnExchange( [ 'sale_id' => $id, 'items' => $items3, 'replacements' => [ [ 'product_id' => 12, 'qty' => 1 ], [ 'product_id' => 13, 'qty' => 2 ] ] ] ); }
		catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'sama persis' ), 'Total pengganti lebih dari nilai retur ditolak.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stok1, 'Penolakan tidak mengubah stok.' );
		// Pas: 2 barang beda jenis, total Rp150rb = nilai retur.
		SalesFrontend::processSaleReturnExchange( [ 'sale_id' => $id, 'items' => $items3, 'replacements' => [ [ 'product_id' => 12, 'qty' => 1 ], [ 'product_id' => 13, 'qty' => 1 ] ], 'reason' => 'Tukar total' ] );
		assert( $this->stock->get_balance( 1, 1 ) === $stok1 + 3.0, 'Barang retur masuk lagi ke stok (+3).' );
		assert( $this->stock->get_balance( 12, 1 ) === $stok2 - 1.0 && $this->stock->get_balance( 13, 1 ) === $stok3 - 1.0, 'Stok kedua barang pengganti berkurang.' );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['grand_total'] === 250000 && (int) $sale['paid_amount'] === 250000, 'Uang tidak kembali, total penjualan tetap.' );
		// Pengganti di bawah modal: non-Owner ditolak tanpa angka modal.
		$items1 = [ [ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ] ];
		$thrown = null;
		try { SalesFrontend::processSaleReturnExchange( [ 'sale_id' => $id, 'items' => $items1, 'replacements' => [ [ 'product_id' => 14, 'qty' => 2 ] ] ] ); }
		catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'batas minimum' ) && ! str_contains( $thrown->getMessage(), '40.000' ), 'Pengganti di bawah modal ditolak non-Owner tanpa angka modal.' );
		// Owner boleh.
		$this->loginCaps( [ Capabilities::CREATE_SALE_RETURN, Capabilities::MANAGE_COST_PRICE, Capabilities::VIEW_SALES ] );
		SalesFrontend::processSaleReturnExchange( [ 'sale_id' => $id, 'items' => $items1, 'replacements' => [ [ 'product_id' => 14, 'qty' => 2 ] ], 'reason' => 'Owner tukar' ] );
		assert( $this->stock->get_balance( 14, 1 ) === 8.0, 'Owner boleh tukar pengganti di bawah modal.' );
		echo "  [PASS] test_return_exchange_total_multi_replacement\n";
	}

	// 0.17.98: kasir retur penjualan BELUM lunas ditolak;
	// marketing hanya melihat riwayat retur penjualan miliknya.
	private function test_retur_kasir_belum_lunas_dan_riwayat_marketing(): void {
		global $wpdb;
		$id = $this->checkoutMarketing(); // terbit, belum bayar
		$item_id = (int) $this->svc->getItems( $id )[0]['id'];
		$this->loginCaps( [ Capabilities::PROCESS_SALE, Capabilities::VIEW_SALES, Capabilities::CREATE_SALE_RETURN ] );
		$thrown = null;
		try { SalesFrontend::processSaleReturnExchange( [ 'sale_id' => $id, 'items' => [ [ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ] ], 'replacement_product_id' => 1, 'replacement_qty' => 1 ] ); }
		catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'sudah lunas' ), 'Kasir retur penjualan belum lunas ditolak.' );
		// Marketing pemilik melihat penjualannya (riwayat retur di
		// detailnya); marketing lain tidak melihat penjualan itu.
		$this->loginCaps( $this->marketingCaps() );
		$GLOBALS['_mock_current_user_id'] = 1;
		$ids = array_map( static fn( $r ) => (int) $r['id'], SalesFrontend::list_sales() );
		assert( in_array( $id, $ids, true ), 'Marketing pemilik melihat penjualan + riwayat returnya.' );
		$GLOBALS['_mock_current_user_id'] = 2;
		$ids2 = array_map( static fn( $r ) => (int) $r['id'], SalesFrontend::list_sales() );
		assert( ! in_array( $id, $ids2, true ), 'Marketing lain tidak melihat penjualan/riwayat retur bukan miliknya.' );
		$GLOBALS['_mock_current_user_id'] = 1;
		echo "  [PASS] test_retur_kasir_belum_lunas_dan_riwayat_marketing\n";
	}

	private function test_marketing_add_customer_and_stock_no_cost(): void {
		global $wpdb;
		$this->loginCaps( $this->marketingCaps() );
		SalesFrontend::processCustomerSave( [ 'code' => 'PLG-BARU', 'name' => 'Pelanggan Baru Marketing', 'phone' => '0812', 'address' => 'Jl Baru' ] );
		$found = array_filter( (array) $wpdb->tables[ $wpdb->prefix . 'sb_customers' ], static fn( $c ) => ( $c['code'] ?? '' ) === 'PLG-BARU' );
		assert( count( $found ) === 1, 'Marketing bisa tambah pelanggan baru.' );
		$thrown = null;
		try { SalesFrontend::processCustomerSave( [ 'customer_id' => 1, 'code' => 'PLG-1', 'name' => 'Diubah Marketing' ] ); }
		catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null, 'Marketing tidak mengubah pelanggan lama.' );
		$labels = array_column( DashboardFrontend::tiles_for_current_user(), 'label' );
		assert( in_array( 'Lihat Stok', $labels, true ), 'Marketing tile Lihat Stok.' );
		$balances = StockFrontend::stock_balances();
		assert( $balances !== [] && ! array_key_exists( 'cost_price', $balances[0] ), 'Data stok marketing tanpa harga modal.' );
		echo "  [PASS] test_marketing_add_customer_stock_no_cost\n";
	}

	private function test_antrean_reservasi_dan_void_pending(): void {
		// 0.17.89: qty antrean kasir ter-reservasi — nota kedua
		// yang melebihi sisa bersih ditolak saat dibuat, bukan
		// baru gagal di kasir sesudah uang diterima. Produk uji
		// khusus agar reservasi antrean tes sebelumnya tidak ikut.
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 2, 'sku' => 'HLO-2', 'name' => 'Hollow Reservasi', 'base_unit_id' => 1, 'is_active' => 1,
			'cost_price' => 40000, 'sell_price_retail' => 50000, 'sell_price_wholesale' => 50000, 'sell_price_project' => 50000,
		] );
		$this->stock->add_stock( 2, 1, 5.0, 'initial_stock', 'SEED/MK2', 1, 40000, 'Stok awal reservasi' );
		$item = static fn( float $qty ) => [ 'data' => [ 'items' => [ [ 'product_id' => 2, 'unit_id' => 1, 'qty' => $qty, 'unit_price' => 50000, 'discount_amount' => 0 ] ] ] ];
		$id = $this->checkoutMarketing( $item( 5.0 ) );
		assert( $this->stock->get_balance( 2, 1 ) === 5.0, 'Reservasi antrean tidak memotong saldo stok.' );
		$thrown = null;
		try { $this->checkoutMarketing( $item( 1.0 ) ); }
		catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'Stok tidak mencukupi' ), 'Nota melebihi sisa bersih sesudah reservasi ditolak.' );
		// Void antrean: stok tidak kembali (belum pernah keluar),
		// reservasi hilang sehingga nota baru bisa dibuat.
		$this->loginCaps( [ Capabilities::VOID_TRANSACTION, Capabilities::PROCESS_SALE ] );
		SalesFrontend::processSaleVoid( [ 'sale_id' => $id, 'reason' => 'Pelanggan batal sebelum bayar' ] );
		assert( $this->svc->find( $id )['status'] === 'batal', 'Void antrean kasir berhasil.' );
		assert( $this->stock->get_balance( 2, 1 ) === 5.0, 'Void antrean tidak mengembalikan stok yang belum keluar.' );
		$id2 = $this->checkoutMarketing( $item( 1.0 ) );
		assert( $this->svc->find( $id2 )['status'] === 'terbit', 'Sesudah void, reservasi bebas untuk nota baru.' );
		echo "  [PASS] test_antrean_reservasi_dan_void_pending\n";
	}

	private function test_cost_price_only_ramdan(): void {
		global $wpdb;
		// Admin (kelola barang, tanpa cap modal) tidak bisa ubah modal.
		$this->loginCaps( [ Capabilities::MANAGE_INVENTORY, Capabilities::MANAGE_PRODUCTS ] );
		StockFrontend::processProductSave( [
			'product_id' => 1, 'sku' => 'HLO-1', 'name' => 'Hollow Uji', 'base_unit_id' => 1,
			'cost_price' => 1, 'sell_price_retail' => 51000, 'sell_price_wholesale' => 51000, 'sell_price_project' => 51000,
		] );
		$product = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sb_products WHERE id = %d", 1 ), ARRAY_A );
		assert( (int) $product['cost_price'] === 40000, 'Modal tidak berubah oleh Admin. Dapat: ' . $product['cost_price'] );
		assert( (int) $product['sell_price_retail'] === 51000, 'Harga jual tetap bisa diubah Admin.' );
		// Ramdan bisa.
		$this->loginCaps( [ Capabilities::MANAGE_INVENTORY, Capabilities::MANAGE_COST_PRICE ] );
		StockFrontend::processProductSave( [
			'product_id' => 1, 'sku' => 'HLO-1', 'name' => 'Hollow Uji', 'base_unit_id' => 1,
			'cost_price' => 41000, 'sell_price_retail' => 51000, 'sell_price_wholesale' => 51000, 'sell_price_project' => 51000,
		] );
		$product = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sb_products WHERE id = %d", 1 ), ARRAY_A );
		assert( (int) $product['cost_price'] === 41000, 'Ramdan bisa ubah modal.' );
		assert( (float) $product['avg_cost'] === 41000.0, '0.17.90: HPP ikut modal Ramdan (satu modal).' );
		echo "  [PASS] test_cost_price_only_ramdan\n";
	}
}
