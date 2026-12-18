<?php
namespace SagaraBaja\Tests\Frontend;

use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;

/**
 * ChangeLogNotifTest — Notifikasi Perubahan antar-halaman (0.16.0).
 *
 * Yang diuji:
 *  - ChangeLog::record: id monoton, nama pelaku ditempel, client_id
 *    dari parameter request, ring-buffer terpotong di 100.
 *  - note() + DataVersion::bump: pesan spesifik terkonsumsi; bump
 *    tanpa note mencatat pesan generik; bump generik berulang dalam
 *    satu request tidak menggandakan peristiwa.
 *  - Penyaringan capability: user hanya menerima peristiwa modul yang
 *    boleh ia akses.
 *  - Status baca: unread_count mengecualikan perbuatan sendiri dan
 *    menghormati penanda baca; mark_read mengosongkan hitungan.
 *  - Endpoint: SyncEngine::events_payload (sejak id) +
 *    ajax_notif_mark_read.
 *  - Markup lonceng AppShell: badge + panel berisi peristiwa.
 *  - Pesan spesifik service: stok bertambah (StockService) dan PO
 *    dibuat (PurchaseOrderService) menghasilkan teks yang menyebut
 *    barang/dokumen + angka kunci.
 */
class ChangeLogNotifTest {

	public function run(): void {
		$this->test_record_monotonic_and_actor();
		$this->test_ring_buffer_trims_to_100();
		$this->test_note_consumed_by_bump_and_generic_fallback();
		$this->test_capability_filter();
		$this->test_unread_and_mark_read();
		$this->test_events_payload_and_mark_read_endpoint();
		$this->test_bell_markup();
		$this->test_specific_service_messages();
	}

	private function resetState(): void {
		$GLOBALS['_mock_options']   = [];
		$GLOBALS['_mock_user_meta'] = [];
		$GLOBALS['_mock_caps']      = [];
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_filters']   = [];
		$_POST = [];
		$_GET  = [];
		ChangeLog::reset_request_state();
	}

	private function allCaps(): void {
		$GLOBALS['_mock_caps'] = [
			'sb_view_sales'            => true,
			'sb_view_inventory'        => true,
			'sb_view_purchasing'       => true,
			'sb_view_employees'        => true,
			'sb_view_payroll'          => true,
			'sb_view_accounting'       => true,
			'sb_manage_settings'       => true,
		];
	}

	private function test_record_monotonic_and_actor(): void {
		$this->resetState();
		$_POST['sb_client_id'] = 'tab-uji-1';

		$id1 = ChangeLog::record( 'stock', 'Stok bertambah: Besi +5 di Gudang Utama.' );
		$id2 = ChangeLog::record( 'sales', 'Penjualan NOT-NR/2026/00001 diterbitkan.' );
		assert( $id1 === 1 && $id2 === 2, "Id peristiwa harus naik monoton dari 1. Dapat: {$id1}, {$id2}." );

		$events = ChangeLog::since( 0 );
		assert( count( $events ) === 2, 'Dua peristiwa harus tercatat.' );
		assert( $events[0]['actor_id'] === 1, 'Pelaku bawaan adalah user semasa (id 1).' );
		assert( $events[0]['actor_name'] === 'Owner Sagara', 'Nama tampilan pelaku harus tersimpan.' );
		assert( str_contains( $events[0]['message'], '(oleh Owner Sagara)' ), 'Pesan harus menyebut siapa yang mengubah.' );
		assert( $events[0]['client_id'] === 'tab-uji-1', 'Client id harus diambil dari parameter request sb_client_id.' );
		assert( ChangeLog::latest_id() === 2, 'latest_id harus 2.' );
		assert( ChangeLog::record( 'modul_ngawur', 'x' ) === null, 'Modul tidak dikenal harus ditolak.' );
		echo "  [PASS] test_record_monotonic_and_actor\n";
	}

	private function test_ring_buffer_trims_to_100(): void {
		$this->resetState();
		for ( $i = 1; $i <= 105; $i++ ) {
			ChangeLog::record( 'stock', "Peristiwa ke-{$i}." );
		}
		$store = ChangeLog::store();
		assert( count( $store['events'] ) === ChangeLog::MAX_EVENTS, 'Ring-buffer harus terpotong di ' . ChangeLog::MAX_EVENTS . ' peristiwa.' );
		assert( (int) $store['events'][0]['id'] === 6, 'Peristiwa tertua yang tersisa harus id 6 (105 − 100 + 1).' );
		assert( ChangeLog::latest_id() === 105, 'latest_id tetap mengikuti id terakhir walau buffer terpotong.' );
		echo "  [PASS] test_ring_buffer_trims_to_100\n";
	}

	private function test_note_consumed_by_bump_and_generic_fallback(): void {
		$this->resetState();

		ChangeLog::note( 'purchasing', 'PO PO-SB/2026/00001 dibuat — total Rp 550.000.' );
		DataVersion::bump( 'purchasing' );
		$events = ChangeLog::since( 0 );
		assert( count( $events ) === 1, 'Satu bump harus menghasilkan tepat satu peristiwa.' );
		assert( str_contains( $events[0]['message'], 'PO PO-SB/2026/00001 dibuat' ), 'Pesan spesifik dari note() harus dipakai.' );

		// Bump kedua modul yang sama pada request yang sama, tanpa note
		// baru: tidak boleh ada peristiwa generik ganda.
		DataVersion::bump( 'purchasing' );
		assert( count( ChangeLog::since( 0 ) ) === 1, 'Bump berulang tanpa note tidak boleh menggandakan peristiwa generik.' );

		// Modul lain tanpa note: fallback generik per modul.
		DataVersion::bump( 'stock' );
		$events = ChangeLog::since( 0 );
		assert( count( $events ) === 2, 'Bump modul lain harus mencatat peristiwa generiknya.' );
		assert( $events[1]['message'] === ChangeLog::generic_message( 'stock' ) . ' (oleh Owner Sagara)', 'Pesan generik per modul harus tercatat.' );

		// Bump multi-modul: satu peristiwa per modul yang disebut.
		ChangeLog::reset_request_state();
		$this->resetState();
		DataVersion::bump( 'purchasing', 'stock' );
		assert( count( ChangeLog::since( 0 ) ) === 2, 'Bump multi-modul harus mencatat satu peristiwa per modul.' );
		echo "  [PASS] test_note_consumed_by_bump_and_generic_fallback\n";
	}

	private function test_capability_filter(): void {
		$this->resetState();
		ChangeLog::record( 'stock', 'Stok berubah.' );
		ChangeLog::record( 'payroll', 'Payroll berubah.' );
		ChangeLog::record( 'sales', 'Penjualan berubah.' );

		// User hanya berhak stok.
		$GLOBALS['_mock_caps'] = [ 'sb_view_inventory' => true ];
		$visible = ChangeLog::visible_since( 0 );
		assert( count( $visible ) === 1 && $visible[0]['module'] === 'stock', 'User stok hanya boleh menerima peristiwa stok.' );

		// Kasir (cap POS) berhak peristiwa penjualan.
		$GLOBALS['_mock_caps'] = [ 'sb_access_pos' => true ];
		$visible = ChangeLog::visible_since( 0 );
		assert( count( $visible ) === 1 && $visible[0]['module'] === 'sales', 'Kasir harus menerima peristiwa penjualan lewat cap POS.' );

		// Belum login: tidak menerima apa pun.
		$GLOBALS['_mock_logged_in'] = false;
		assert( ChangeLog::visible_since( 0 ) === [], 'Tamu tidak boleh menerima peristiwa apa pun.' );
		echo "  [PASS] test_capability_filter\n";
	}

	private function test_unread_and_mark_read(): void {
		$this->resetState();
		$this->allCaps();

		ChangeLog::record( 'stock', 'Perbuatan sendiri.' );              // pelaku = user 1
		ChangeLog::record( 'stock', 'Perbuatan orang lain.', 2, 'tab-lain' );
		ChangeLog::record( 'sales', 'Perbuatan orang lain lagi.', 2, 'tab-lain' );

		assert( ChangeLog::unread_count( 1 ) === 2, 'Belum dibaca harus 2 (perbuatan sendiri tidak dihitung).' );
		ChangeLog::mark_read( 1 );
		assert( ChangeLog::last_read( 1 ) === 3, 'Penanda baca harus maju ke id terakhir.' );
		assert( ChangeLog::unread_count( 1 ) === 0, 'Sesudah mark_read hitungan harus 0.' );

		ChangeLog::record( 'stock', 'Peristiwa baru dari orang lain.', 2, 'tab-lain' );
		assert( ChangeLog::unread_count( 1 ) === 1, 'Peristiwa baru sesudah mark_read harus terhitung lagi.' );
		echo "  [PASS] test_unread_and_mark_read\n";
	}

	private function test_events_payload_and_mark_read_endpoint(): void {
		$this->resetState();
		$this->allCaps();
		ChangeLog::record( 'stock', 'Satu.' );
		ChangeLog::record( 'stock', 'Dua.', 2, 'tab-lain' );
		ChangeLog::record( 'purchasing', 'Tiga.', 2, 'tab-lain' );

		$_POST['sb_since_event'] = '1';
		$payload = SyncEngine::events_payload();
		assert( count( $payload['events'] ) === 2, 'Payload hanya memuat peristiwa sejak id yang diminta.' );
		assert( $payload['events'][0]['label'] === 'Stok & Gudang', 'Payload harus memuat label modul manusia.' );
		assert( $payload['latest_event_id'] === 3, 'Payload harus memuat latest_event_id.' );
		assert( $payload['unread'] === 2, 'Payload harus memuat jumlah belum dibaca user semasa.' );

		$hooks = array_column( $GLOBALS['_mock_hooks'], 1 );
		SyncEngine::register();
		$hooks = array_column( $GLOBALS['_mock_hooks'], 1 );
		assert( in_array( 'wp_ajax_sb_notif_mark_read', $hooks, true ), 'Endpoint sb_notif_mark_read harus terdaftar.' );

		$_POST['_ajax_nonce'] = wp_create_nonce( SyncEngine::NONCE_ACTION );
		try {
			SyncEngine::ajax_notif_mark_read();
			assert( false, 'ajax_notif_mark_read harus menjawab JSON (pengecualian tes).' );
		} catch ( \SB_Test_Json_Exception $e ) {
			assert( $e->payload['success'] === true, 'Mark read harus sukses.' );
			assert( (int) $e->payload['data']['unread'] === 0, 'Mark read harus menjawab unread 0.' );
		}
		assert( ChangeLog::unread_count( 1 ) === 0, 'Sesudah endpoint mark_read, unread user harus 0.' );
		echo "  [PASS] test_events_payload_and_mark_read_endpoint\n";
	}

	private function test_bell_markup(): void {
		$this->resetState();
		$this->allCaps();
		ChangeLog::record( 'stock', 'Stok berkurang: Besi -5 di Gudang Utama.', 2, 'tab-lain' );

		$html = AppShell::notif_bell();
		assert( str_contains( $html, 'data-sb-notif' ), 'Markup lonceng harus ada.' );
		assert( str_contains( $html, 'data-sb-notif-toggle' ), 'Tombol lonceng harus ada.' );
		assert( str_contains( $html, 'data-sb-notif-badge' ), 'Badge harus ada.' );
		assert( str_contains( $html, '>1</span>' ), 'Badge harus menunjukkan 1 belum dibaca.' );
		assert( str_contains( $html, 'data-sb-notif-panel' ), 'Panel peristiwa harus ada.' );
		assert( str_contains( $html, 'Stok berkurang: Besi -5 di Gudang Utama.' ), 'Panel harus memuat teks peristiwa terakhir.' );
		assert( str_contains( $html, 'Stok &amp; Gudang' ), 'Panel harus memuat label modul.' );

		ChangeLog::mark_read( 1 );
		$html = AppShell::notif_bell();
		assert( str_contains( $html, 'data-sb-notif-badge hidden' ), 'Badge harus tersembunyi bila tidak ada yang belum dibaca.' );
		echo "  [PASS] test_bell_markup\n";
	}

	private function test_specific_service_messages(): void {
		$this->resetState();
		global $wpdb;
		$wpdb->reset();

		// Master minimum: satuan + gudang + barang.
		$wpdb->insert( 'wp_sb_units', [ 'id' => 1, 'code' => 'btg', 'name' => 'Batang' ] );
		$wpdb->insert( 'wp_sb_warehouses', [ 'id' => 1, 'code' => 'GDG-UTAMA', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$products = new ProductRepository();
		$product_id = $products->create( [
			'sku'                  => 'TEST-NOTIF-08',
			'name'                 => 'Besi Notif 8mm',
			'base_unit_id'         => 1,
			'cost_price'           => 40000,
			'sell_price_retail'    => 45000,
			'sell_price_wholesale' => 43000,
			'sell_price_project'   => 42000,
			'min_stock'            => 10,
		] );

		$messages = array_column( ChangeLog::since( 0 ), 'message' );
		$joined   = implode( ' | ', $messages );
		assert( str_contains( $joined, 'Barang baru ditambahkan: Besi Notif 8mm (TEST-NOTIF-08)' ), 'Buat barang harus menghasilkan pesan spesifik. Dapat: ' . $joined );

		// Stok masuk lewat StockService: pesan menyebut barang + qty + gudang.
		ChangeLog::reset_request_state();
		$stock = new StockService( $wpdb );
		$stock->add_stock( $product_id, 1, 50.0, 'initial', 'INIT-NOTIF', 1, 40000, 'Stok awal', 1 );
		$messages = array_column( ChangeLog::since( 0 ), 'message' );
		$joined   = implode( ' | ', $messages );
		assert( str_contains( $joined, 'Stok bertambah: Besi Notif 8mm +50 di Gudang Utama — INIT-NOTIF (sisa 50)' ), 'Stok masuk harus menghasilkan pesan spesifik. Dapat: ' . $joined );

		// PO dibuat: pesan menyebut nomor dokumen TANPA total (0.17.45 — peristiwa purchasing terlihat Gudang yang tidak berhak harga beli).
		ChangeLog::reset_request_state();
		$wpdb->insert( 'wp_sb_suppliers', [ 'id' => 1, 'code' => 'SUP-001', 'name' => 'PT Krakatau Steel', 'is_active' => 1 ] );
		$po_svc = new PurchaseOrderService( $wpdb, new NumberingService( $wpdb ), new SupplierRepository( $wpdb ) );
		$po_svc->createDraft( [
			'supplier_id'     => 1,
			'warehouse_id'    => 1,
			'po_date'         => date( 'Y-m-d' ),
			'expected_date'   => date( 'Y-m-d', strtotime( '+7 days' ) ),
			'discount_amount' => 0,
			'items'           => [
				[ 'product_id' => $product_id, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$messages = array_column( ChangeLog::since( 0 ), 'message' );
		$joined   = implode( ' | ', $messages );
		assert( str_contains( $joined, 'PO PO-SB/' ) && str_contains( $joined, 'dibuat.' ) && ! str_contains( $joined, 'Rp 500.000' ), 'Buat PO harus menghasilkan pesan bernomor tanpa nominal harga beli. Dapat: ' . $joined );
		echo "  [PASS] test_specific_service_messages\n";
	}
}
