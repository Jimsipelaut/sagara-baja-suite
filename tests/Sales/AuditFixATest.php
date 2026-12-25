<?php
namespace SagaraBaja\Tests\Sales;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_029_StockAdjustmentAccount;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PeriodService;
use SagaraBaja\Modules\Accounting\Services\ReportService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Inventory\Services\UnitConversionService;
use SagaraBaja\Modules\Purchasing\Services\PoPrintService;
use SagaraBaja\Modules\Sales\Frontend\CashierWorkspaceFrontend;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Services\SaleReturnService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * Audit sisa kelompok A (penjualan/uang) di atas 0.17.96:
 * T1 Admin checkout POS samakan gerbang non-Owner, T5 approve
 * kasbon atomik/idempoten + batas kredit + SJ sesudah lunas,
 * retur tukar celah Rp0/nonaktif/satuan, HPP per barang bersih,
 * lantai modal Rp1, idempotensi retry, cap cetak.
 */
class AuditFixATest {
	private SaleService $svc;
	private StockService $stock;
	private SaleReturnService $returns;

	public function run(): void {
		$this->setupData();
		$this->test_t1_admin_checkout_gerbang_non_owner();
		$this->test_t5_approve_kasbon_idempoten_sj_sesudah_lunas();
		$this->test_t5_batas_kredit_checkout();
		$this->test_retur_tukar_rp0_nonaktif_satuan();
		$this->test_hpp_per_barang_bersih_lunas_retur();
		$this->test_lantai_modal_rp1_alokasi_diskon();
		$this->test_idempotensi_retry_bayar_dan_replay_void();
		$this->test_cap_cetak_batal_draf();
		$this->test_void_retur_orang_lain_ditolak();
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_logged_in'] = false;
		echo "  [PASS] AuditFixATest\n";
	}

	private function setupData(): void {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_029_StockAdjustmentAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$GLOBALS['_mock_options'] = [];
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_current_user_id'] = 1;
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 2, 'code' => 'IKT', 'name' => 'Ikat' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GD-UTAMA', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [ 'id' => 1, 'code' => 'PLG-1', 'name' => 'Pelanggan Uji', 'phone' => '08', 'address' => 'Jl Uji', 'is_active' => 1, 'credit_limit' => 0 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'HLO-1', 'name' => 'Hollow Uji', 'base_unit_id' => 1, 'category_id' => 0, 'is_active' => 1,
			'cost_price' => 40000, 'sell_price_retail' => 50000, 'sell_price_wholesale' => 50000, 'sell_price_project' => 50000,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 2, 'sku' => 'NOL-1', 'name' => 'Barang Harga Nol', 'base_unit_id' => 1, 'category_id' => 0, 'is_active' => 1,
			'cost_price' => 0, 'sell_price_retail' => 0, 'sell_price_wholesale' => 0, 'sell_price_project' => 0,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 3, 'sku' => 'OFF-1', 'name' => 'Barang Nonaktif', 'base_unit_id' => 1, 'category_id' => 0, 'is_active' => 0,
			'cost_price' => 40000, 'sell_price_retail' => 50000, 'sell_price_wholesale' => 50000, 'sell_price_project' => 50000,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 4, 'sku' => 'KCL-1', 'name' => 'Barang Kecil', 'base_unit_id' => 1, 'category_id' => 0, 'is_active' => 1,
			'cost_price' => 67, 'sell_price_retail' => 100, 'sell_price_wholesale' => 100, 'sell_price_project' => 100,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 5, 'sku' => 'GNB-1', 'name' => 'Barang Pengganti 45rb', 'base_unit_id' => 1, 'category_id' => 0, 'is_active' => 1,
			'cost_price' => 36000, 'sell_price_retail' => 45000, 'sell_price_wholesale' => 45000, 'sell_price_project' => 45000,
		] );
		$numbering = new NumberingService( $wpdb );
		$this->stock = new StockService( $wpdb );
		$journal = new JournalService( $wpdb, $numbering );
		$this->svc = new SaleService( $wpdb, $numbering, $this->stock, $journal );
		$this->returns = new SaleReturnService( $wpdb, $numbering, $this->stock, $this->svc, $journal );
		$this->stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/A', 1, 40000, 'Stok awal' );
		$this->stock->add_stock( 2, 1, 100.0, 'initial_stock', 'SEED/A2', 1, 0, 'Stok awal' );
		$this->stock->add_stock( 4, 1, 100.0, 'initial_stock', 'SEED/A4', 1, 67, 'Stok awal' );
		$this->stock->add_stock( 5, 1, 100.0, 'initial_stock', 'SEED/A5', 1, 36000, 'Stok awal' );
		( new UnitConversionService( $wpdb ) )->register_conversion( 2, 1, 25.0, 1 );
	}

	private function caps( array $caps, int $user_id = 1 ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps'] = array_fill_keys( $caps, true );
		$GLOBALS['_mock_current_user_id'] = $user_id;
	}

	private function adminCaps(): void {
		// Administrator WP: semua cap kecuali modal Owner.
		$this->caps( [ Capabilities::PROCESS_SALE, Capabilities::CREATE_SALES, Capabilities::ACCESS_POS, Capabilities::EDIT_POS_PRICE, 'manage_options' ], 9 );
	}

	private function ownerCaps(): void {
		$this->caps( [ Capabilities::PROCESS_SALE, Capabilities::CREATE_SALES, Capabilities::ACCESS_POS, Capabilities::EDIT_POS_PRICE, Capabilities::MANAGE_COST_PRICE, Capabilities::APPROVE_KASBON, Capabilities::MANAGE_SETTINGS ], 1 );
	}

	private function data( array $over = [] ): array {
		return array_merge( [
			'invoice_type' => 'non_resmi', 'sale_date' => date( 'Y-m-d' ), 'warehouse_id' => 1,
			'customer_id' => 1, 'cashier_user_id' => 1, 'created_by' => 1, 'discount_amount' => 0,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
		], $over );
	}

	private function expectThrow( callable $fn, string $needle, string $message ): void {
		$thrown = null;
		try {
			$fn();
		} catch ( \Throwable $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null && str_contains( $thrown->getMessage(), $needle ), $message . ' Pesan: ' . ( $thrown ? $thrown->getMessage() : '(tidak ada error)' ) );
	}

	private function test_t1_admin_checkout_gerbang_non_owner(): void {
		SettingsRepository::update( [ 'sb_kasbon_enabled' => 0 ] );
		$this->adminCaps();
		$this->expectThrow(
			fn() => $this->svc->checkout( $this->data( [ 'cashier_user_id' => 9, 'created_by' => 9 ] ), [ 'method' => 'kasbon', 'amount' => 0, 'created_by' => 9 ] ),
			'Kasbon/tempo tidak diaktifkan',
			'T1: Admin kasbon saat kasbon mati harus ditolak.'
		);
		$this->expectThrow(
			fn() => $this->svc->checkout( $this->data( [ 'cashier_user_id' => 9, 'created_by' => 9 ] ), [ 'method' => 'tunai', 'amount' => 40000, 'created_by' => 9 ] ),
			'wajib lunas penuh',
			'T1: Admin bayar sebagian checkout harus ditolak.'
		);
		$this->expectThrow(
			fn() => $this->svc->checkout( $this->data( [ 'cashier_user_id' => 9, 'created_by' => 9, 'discount_amount' => 30000 ] ), [ 'method' => 'tunai', 'amount' => 70000, 'created_by' => 9 ] ),
			'di bawah',
			'T1: Admin jual di bawah modal harus ditolak.'
		);
		// Kasbon hidup: Admin berhenti di draf menunggu Ramdan.
		SettingsRepository::update( [ 'sb_kasbon_enabled' => 1 ] );
		$id = $this->svc->checkout( $this->data( [ 'cashier_user_id' => 9, 'created_by' => 9 ] ), [ 'method' => 'kasbon', 'amount' => 0, 'created_by' => 9 ] );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'draft' && ( $sale['kasbon_approval_status'] ?? '' ) === 'menunggu_ramdan', 'T1: kasbon Admin menunggu approve Ramdan, tidak terbit sendiri.' );
		// Owner tetap haknya: kasbon walau mati + bayar sebagian.
		SettingsRepository::update( [ 'sb_kasbon_enabled' => 0 ] );
		$this->ownerCaps();
		$id2 = $this->svc->checkout( $this->data(), [ 'method' => 'kasbon', 'amount' => 0, 'created_by' => 1 ] );
		assert( $this->svc->find( $id2 )['status'] === 'terbit', 'T1: Owner kasbon langsung tetap boleh walau kasbon mati.' );
		$id3 = $this->svc->checkout( $this->data(), [ 'method' => 'tunai', 'amount' => 40000, 'created_by' => 1 ] );
		assert( (int) $this->svc->find( $id3 )['paid_amount'] === 40000, 'T1: Owner bayar sebagian tetap boleh.' );
		echo "  [PASS] test_t1_admin_checkout_gerbang_non_owner\n";
	}

	private function test_t5_approve_kasbon_idempoten_sj_sesudah_lunas(): void {
		global $wpdb;
		SettingsRepository::update( [ 'sb_kasbon_enabled' => 1 ] );
		$this->caps( [ Capabilities::CREATE_SALES, Capabilities::VIEW_SALES ], 2 );
		$id = $this->svc->checkout(
			$this->data( [ 'cashier_user_id' => 2, 'created_by' => 2, 'marketing_checkout' => true ] ),
			[ 'method' => 'kasbon', 'amount' => 0, 'created_by' => 2 ]
		);
		assert( $this->svc->find( $id )['status'] === 'draft', 'T5: kasbon marketing draf menunggu.' );
		$this->ownerCaps();
		SalesFrontend::processKasbonApprove( [ 'sale_id' => $id ] );
		// Retry approve sesudah commit = sukses idempoten.
		$res = SalesFrontend::processKasbonApprove( [ 'sale_id' => $id ] );
		assert( str_contains( $res['message'], 'sudah disetujui' ), 'T5: retry approve sukses idempoten.' );
		$kasbon_rows = array_filter( $this->svc->getPayments( $id ), static fn( $p ) => ( $p['method'] ?? '' ) === 'kasbon' );
		assert( count( $kasbon_rows ) === 1, 'T5: janji kasbon tercatat tepat sekali.' );
		// Kasir terima lunas -> surat jalan terbit.
		$this->caps( [ Capabilities::PROCESS_SALE, Capabilities::VIEW_SALES ], 3 );
		SalesFrontend::processSalePayment( [ 'sale_id' => $id, 'amount' => 100000, 'method' => 'tunai', 'idempotency_key' => 't5-bayar-1' ] );
		assert( $this->svc->find( $id )['status'] === 'lunas', 'T5: kasbon dilunasi kasir.' );
		$notes = new DeliveryNoteService( $wpdb, new NumberingService( $wpdb ) );
		assert( $notes->findActiveBySale( $id ) !== null, 'T5: surat jalan terbit sesudah kasbon lunas.' );
		echo "  [PASS] test_t5_approve_kasbon_idempoten_sj_sesudah_lunas\n";
	}

	private function test_t5_batas_kredit_checkout(): void {
		global $wpdb;
		SettingsRepository::update( [ 'sb_kasbon_enabled' => 1 ] );
		$wpdb->update( $wpdb->prefix . 'sb_customers', [ 'credit_limit' => 150000 ], [ 'id' => 1 ] );
		// Piutang berjalan dari tes sebelumnya (kasbon Owner +
		// sebagian) sudah > 0; kasbon baru 100rb harus tertahan
		// bila total melewati 150rb. Buat pelanggan bersih:
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [ 'id' => 2, 'code' => 'PLG-2', 'name' => 'Pelanggan Kredit', 'phone' => '08', 'address' => 'Jl Kredit', 'is_active' => 1, 'credit_limit' => 150000 ] );
		$this->caps( [ Capabilities::CREATE_SALES, Capabilities::VIEW_SALES ], 2 );
		$id = $this->svc->checkout(
			$this->data( [ 'customer_id' => 2, 'cashier_user_id' => 2, 'created_by' => 2, 'marketing_checkout' => true ] ),
			[ 'method' => 'kasbon', 'amount' => 0, 'created_by' => 2 ]
		);
		$this->ownerCaps();
		SalesFrontend::processKasbonApprove( [ 'sale_id' => $id ] );
		assert( $this->svc->find( $id )['status'] === 'terbit', 'T5: kasbon pertama dalam batas kredit terbit.' );
		$this->caps( [ Capabilities::CREATE_SALES, Capabilities::VIEW_SALES ], 2 );
		$this->expectThrow(
			fn() => $this->svc->checkout(
				$this->data( [ 'customer_id' => 2, 'cashier_user_id' => 2, 'created_by' => 2, 'marketing_checkout' => true ] ),
				[ 'method' => 'kasbon', 'amount' => 0, 'created_by' => 2 ]
			),
			'batas kredit',
			'T5: kasbon kedua melewati batas kredit harus ditolak di checkout.'
		);
		$wpdb->update( $wpdb->prefix . 'sb_customers', [ 'credit_limit' => 0 ], [ 'id' => 1 ] );
		echo "  [PASS] test_t5_batas_kredit_checkout\n";
	}

	private function test_retur_tukar_rp0_nonaktif_satuan(): void {
		$this->ownerCaps();
		// Penjualan Rp0 (diskon penuh oleh Owner).
		$id0 = $this->svc->checkout(
			$this->data( [ 'discount_amount' => 100000 ] ),
			[ 'method' => 'tunai', 'amount' => 0, 'created_by' => 1 ]
		);
		assert( $this->svc->find( $id0 )['status'] === 'lunas', 'Retur Rp0: penjualan Rp0 lunas.' );
		$item0 = (int) $this->svc->getItems( $id0 )[0]['id'];
		$this->expectThrow(
			fn() => $this->returns->createExchange( [
				'sale_id' => $id0, 'return_date' => date( 'Y-m-d' ), 'created_by' => 1, 'reason' => 'uji',
				'items' => [ [ 'sale_item_id' => $item0, 'qty' => 2, 'condition' => 'baik' ] ],
				'replacements' => [ [ 'product_id' => 2, 'qty' => 999 ] ],
			] ),
			'Rp0',
			'Retur tukar celah Rp0 harus ditolak berapa pun qty pengganti.'
		);
		// Penjualan normal lunas.
		$id = $this->svc->checkout( $this->data(), [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		$item = (int) $this->svc->getItems( $id )[0]['id'];
		$this->expectThrow(
			fn() => $this->returns->createExchange( [
				'sale_id' => $id, 'return_date' => date( 'Y-m-d' ), 'created_by' => 1, 'reason' => 'uji',
				'items' => [ [ 'sale_item_id' => $item, 'qty' => 2, 'condition' => 'baik' ] ],
				'replacements' => [ [ 'product_id' => 3, 'qty' => 2 ] ],
			] ),
			'tidak aktif',
			'Pengganti nonaktif harus ditolak.'
		);
		$this->expectThrow(
			fn() => $this->returns->createExchange( [
				'sale_id' => $id, 'return_date' => date( 'Y-m-d' ), 'created_by' => 1, 'reason' => 'uji',
				'items' => [ [ 'sale_item_id' => $item, 'qty' => 2, 'condition' => 'baik' ] ],
				'replacements' => [ [ 'product_id' => 2, 'qty' => 5 ] ],
			] ),
			'Rp0',
			'Pengganti berharga Rp0 harus ditolak.'
		);
		// Satuan ikat dinilai per isi: 1 ikat = 25 batang =
		// Rp1.250.000, bukan Rp50.000 — tidak sama nilai.
		$this->expectThrow(
			fn() => $this->returns->createExchange( [
				'sale_id' => $id, 'return_date' => date( 'Y-m-d' ), 'created_by' => 1, 'reason' => 'uji',
				'items' => [ [ 'sale_item_id' => $item, 'qty' => 2, 'condition' => 'baik' ] ],
				'replacements' => [ [ 'product_id' => 1, 'qty' => 1, 'unit_id' => 2 ] ],
			] ),
			'harus sama',
			'Pengganti 1 ikat harus dinilai 25 batang.'
		);
		echo "  [PASS] test_retur_tukar_rp0_nonaktif_satuan\n";
	}

	private function test_hpp_per_barang_bersih_lunas_retur(): void {
		global $wpdb;
		$numbering0 = new NumberingService( $wpdb );
		$journal0 = new JournalService( $wpdb, $numbering0 );
		$reports0 = new ReportService( $wpdb, $journal0, new PeriodService( $wpdb, $journal0 ) );
		$before = null;
		foreach ( $reports0->productProfit( date( 'Y-m-d' ), date( 'Y-m-d' ) ) as $r ) {
			if ( $r['product_id'] === 1 ) {
				$before = $r;
			}
		}
		$this->caps( [ Capabilities::CREATE_SALES, Capabilities::VIEW_SALES ], 2 );
		$id = $this->svc->checkout(
			$this->data( [ 'cashier_user_id' => 2, 'created_by' => 2, 'marketing_checkout' => true, 'discount_amount' => 10000 ] ),
			[ 'method' => 'tunai', 'amount' => 0, 'created_by' => 2 ]
		);
		// Penjualan terbit lain (belum lunas) tidak boleh dihitung.
		$this->svc->checkout(
			$this->data( [ 'cashier_user_id' => 2, 'created_by' => 2, 'marketing_checkout' => true ] ),
			[ 'method' => 'tunai', 'amount' => 0, 'created_by' => 2 ]
		);
		$this->caps( [ Capabilities::PROCESS_SALE, Capabilities::VIEW_SALES ], 3 );
		SalesFrontend::processSalePayment( [ 'sale_id' => $id, 'amount' => 90000, 'method' => 'tunai' ] );
		$item = (int) $this->svc->getItems( $id )[0]['id'];
		// T1: lunas hanya tukar; pengganti produk 5 senilai bersih
		// retur Rp45.000 agar delta barang 1 tetap bersih seperti
		// refund lama, dan delta pengganti dibuktikan terpisah.
		$today = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )->format( 'Y-m-d' );
		$this->returns->createExchange( [
			'sale_id' => $id, 'return_date' => $today, 'created_by' => 2, 'reason' => 'uji',
			'items' => [ [ 'sale_item_id' => $item, 'qty' => 1, 'condition' => 'baik' ] ],
			'replacements' => [ [ 'product_id' => 5, 'qty' => 1 ] ],
		] );
		$numbering = new NumberingService( $wpdb );
		$journal = new JournalService( $wpdb, $numbering );
		$reports = new ReportService( $wpdb, $journal, new PeriodService( $wpdb, $journal ) );
		$rows = $reports->productProfit( date( 'Y-m-d' ), date( 'Y-m-d' ) );
		$row = null;
		foreach ( $rows as $r ) {
			if ( $r['product_id'] === 1 ) {
				$row = $r;
			}
		}
		assert( $row !== null, 'HPP: baris barang 1 ada.' );
		// Delta persis: lunas bersih 90rb - retur 45rb = 45rb,
		// qty +1, HPP +40rb; penjualan terbit 100rb tidak ikut.
		$b_qty = $before['qty'] ?? 0.0;
		$b_rev = $before['revenue'] ?? 0;
		$b_cogs = $before['cogs'] ?? 0;
		assert( abs( ( $row['qty'] - $b_qty ) - 1.0 ) < 0.0001, 'HPP: qty delta harus 1. Dapat ' . ( $row['qty'] - $b_qty ) );
		assert( $row['revenue'] - $b_rev === 45000, 'HPP: revenue delta harus 45000. Dapat ' . ( $row['revenue'] - $b_rev ) );
		assert( $row['cogs'] - $b_cogs === 40000, 'HPP: cogs delta harus 40000. Dapat ' . ( $row['cogs'] - $b_cogs ) );
		$repl = null;
		foreach ( $rows as $r ) {
			if ( $r['product_id'] === 5 ) {
				$repl = $r;
			}
		}
		assert( $repl !== null && $repl['qty'] === 1.0 && $repl['revenue'] === 45000 && $repl['cogs'] === 36000, 'HPP: pengganti diakui qty1/revenue45000/cogs36000.' );
		echo "  [PASS] test_hpp_per_barang_bersih_lunas_retur\n";
	}

	private function test_lantai_modal_rp1_alokasi_diskon(): void {
		$this->caps( [ Capabilities::CREATE_SALES, Capabilities::VIEW_SALES ], 2 );
		$items = [
			[ 'product_id' => 4, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 100, 'discount_amount' => 0 ],
			[ 'product_id' => 4, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 100, 'discount_amount' => 0 ],
			[ 'product_id' => 4, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 100, 'discount_amount' => 0 ],
		];
		// Total bersih 200, modal total 201 — dulu lolos Rp1
		// lewat pembulatan alokasi + toleransi 0,5.
		$this->expectThrow(
			fn() => $this->svc->assertNotBelowCost( $items, 100, 0 ),
			'di bawah',
			'Lantai modal: bersih Rp200 vs modal Rp201 harus ditolak.'
		);
		echo "  [PASS] test_lantai_modal_rp1_alokasi_diskon\n";
	}

	private function test_idempotensi_retry_bayar_dan_replay_void(): void {
		$this->caps( [ Capabilities::CREATE_SALES, Capabilities::VIEW_SALES ], 2 );
		$id = $this->svc->checkout(
			$this->data( [ 'cashier_user_id' => 2, 'created_by' => 2, 'marketing_checkout' => true, 'checkout_idempotency_key' => 'fixa-void-1' ] ),
			[ 'method' => 'tunai', 'amount' => 0, 'created_by' => 2 ]
		);
		$this->caps( [ Capabilities::PROCESS_SALE, Capabilities::VIEW_SALES ], 3 );
		SalesFrontend::processSalePayment( [ 'sale_id' => $id, 'amount' => 100000, 'method' => 'tunai', 'idempotency_key' => 'fixa-bayar-1' ] );
		// Retry sesudah commit: sisa 0 karena pembayaran sama.
		$res = SalesFrontend::processSalePayment( [ 'sale_id' => $id, 'amount' => 100000, 'method' => 'tunai', 'idempotency_key' => 'fixa-bayar-1' ] );
		assert( str_contains( $res['message'], 'sudah tercatat' ), 'Retry pembayaran sukses idempoten, bukan error sisa Rp0.' );
		assert( count( $this->svc->getPayments( $id ) ) === 1, 'Retry pembayaran tidak dobel.' );
		// Replay checkout dokumen void tidak tampil sukses.
		$this->caps( [ Capabilities::CREATE_SALES, Capabilities::VIEW_SALES ], 2 );
		$id2 = $this->svc->checkout(
			$this->data( [ 'cashier_user_id' => 2, 'created_by' => 2, 'marketing_checkout' => true, 'checkout_idempotency_key' => 'fixa-void-2' ] ),
			[ 'method' => 'tunai', 'amount' => 0, 'created_by' => 2 ]
		);
		$this->svc->void( $id2, 'Salah input', 2, false );
		$this->expectThrow(
			fn() => $this->svc->checkout(
				$this->data( [ 'cashier_user_id' => 2, 'created_by' => 2, 'marketing_checkout' => true, 'checkout_idempotency_key' => 'fixa-void-2' ] ),
				[ 'method' => 'tunai', 'amount' => 0, 'created_by' => 2 ]
			),
			'sudah dibatalkan',
			'Replay checkout dokumen void harus error, bukan sukses.'
		);
		echo "  [PASS] test_idempotensi_retry_bayar_dan_replay_void\n";
	}

	private function test_cap_cetak_batal_draf(): void {
		$pdf = new PdfInvoiceService();
		$nota = $pdf->render(
			[ 'invoice_type' => 'non_resmi', 'doc_number' => 'NTA-UJI', 'sale_date' => date( 'Y-m-d' ), 'subtotal' => 100000, 'discount_amount' => 0, 'grand_total' => 100000, 'paid_amount' => 100000, 'status' => 'batal', 'void_reason' => 'Salah harga' ],
			[ [ 'product_id' => 1, 'product_name' => 'Hollow Uji', 'unit_id' => 1, 'unit_name' => 'Batang', 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0, 'line_total' => 100000 ] ],
			[ [ 'method' => 'tunai', 'amount' => 100000, 'payment_date' => date( 'Y-m-d H:i:s' ) ] ],
			[ 'store_name' => 'Sagara Baja' ],
			null,
			'Kasir'
		);
		assert( str_contains( $nota, 'BATAL' ) && str_contains( $nota, 'Salah harga' ), 'Nota batal bercap BATAL + alasan.' );
		$po = ( new PoPrintService() )->render(
			[ 'doc_number' => 'PO-UJI', 'po_date' => date( 'Y-m-d' ), 'status' => 'draft', 'subtotal' => 100000, 'discount_amount' => 0, 'grand_total' => 100000, 'paid_amount' => 0 ],
			[],
			null,
			[ 'store_name' => 'Sagara Baja' ]
		);
		assert( str_contains( $po, 'DRAF' ) && str_contains( $po, 'belum disetujui' ), 'PO draf bercap DRAF.' );
		$po_batal = ( new PoPrintService() )->render(
			[ 'doc_number' => 'PO-UJI2', 'po_date' => date( 'Y-m-d' ), 'status' => 'batal', 'cancel_reason' => 'Supplier kosong', 'subtotal' => 100000, 'discount_amount' => 0, 'grand_total' => 100000, 'paid_amount' => 0 ],
			[],
			null,
			[ 'store_name' => 'Sagara Baja' ]
		);
		assert( str_contains( $po_batal, 'BATAL' ) && str_contains( $po_batal, 'Supplier kosong' ), 'PO batal bercap BATAL + alasan.' );
		$receipt = CashierWorkspaceFrontend::render_receipt_html(
			[ 'receipt_number' => 'BB-UJI', 'amount' => 100000, 'method' => 'tunai', 'payment_date' => date( 'Y-m-d H:i:s' ), 'created_by' => 3 ],
			[ 'doc_number' => 'NTA-UJI', 'sale_date' => date( 'Y-m-d' ), 'status' => 'batal', 'void_reason' => 'Salah harga', 'created_by' => 2, 'cashier_user_id' => 2 ],
			null,
			[ 'store_name' => 'Sagara Baja' ]
		);
		assert( str_contains( $receipt, 'BATAL' ) && ! str_contains( $receipt, '(lunas)' ), 'Bukti bayar void tidak tampil lunas bersih.' );
		echo "  [PASS] test_cap_cetak_batal_draf\n";
	}

	private function test_void_retur_orang_lain_ditolak(): void {
		$this->ownerCaps();
		$id = $this->svc->checkout( $this->data(), [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		$item = (int) $this->svc->getItems( $id )[0]['id'];
		$today = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )->format( 'Y-m-d' );
		$rid = $this->returns->createExchange( [
			'sale_id' => $id, 'return_date' => $today, 'created_by' => 2, 'reason' => 'uji',
			'items' => [ [ 'sale_item_id' => $item, 'qty' => 1, 'condition' => 'baik' ] ],
			'replacements' => [ [ 'product_id' => 1, 'qty' => 1 ] ],
		] );
		$this->expectThrow(
			fn() => $this->returns->void( $rid, 'Salah', 3, false ),
			'orang lain',
			'Void retur oleh kasir lain harus ditolak.'
		);
		$this->returns->void( $rid, 'Salah', 2, false );
		assert( $this->returns->find( $rid )['status'] === 'batal', 'Pembuat retur boleh void retur sendiri.' );
		echo "  [PASS] test_void_retur_orang_lain_ditolak\n";
	}
}
