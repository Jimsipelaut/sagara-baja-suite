<?php
namespace SagaraBaja\Tests\Sales;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_029_StockAdjustmentAccount;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\RoleExperience;
use SagaraBaja\Modules\Sales\Frontend\SaleReturnFrontend;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;
use SagaraBaja\Modules\Sales\Services\SaleReturnListService;

/**
 * Kelompok C: modul tampilan Retur + T8 + S4 + S5 + S8.
 */
class ReturModuleCTest {
	public function run(): void {
		$this->setupData();
		$this->test_list_filter_pagination_own_only();
		$this->test_detail_snapshot_stock_and_access();
		$this->test_renderer_per_role();
		$this->test_replacement_options_reservation_units_all_products();
		$this->test_t8_split_good_damaged_reason_and_unit();
		$this->test_error_preserves_form_input();
		$this->test_s4_notification_audience();
		$this->test_s5_capability_sync_without_reactivation();
		$this->test_dashboard_tiles();
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_logged_in'] = false;
		$_GET = [];
	}

	private function loginRole( string $role, int $user_id ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_current_user_id'] = $user_id;
		$GLOBALS['_mock_caps'] = array_fill_keys(
			array_keys( array_filter( Roles::get_role_definitions()[ $role ]['caps'] ) ),
			true
		);
	}

	private function setupData(): void {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_029_StockAdjustmentAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$GLOBALS['_mock_options'] = [];
		$GLOBALS['_mock_transients'] = [];
		$GLOBALS['_mock_users'] = [
			11 => [ 'display_name' => 'Marketing Satu', 'user_login' => 'marketing1', 'roles' => [ Roles::ROLE_MARKETING ] ],
			12 => [ 'display_name' => 'Marketing Dua', 'user_login' => 'marketing2', 'roles' => [ Roles::ROLE_MARKETING ] ],
			21 => [ 'display_name' => 'Kasir Uji', 'user_login' => 'kasir', 'roles' => [ Roles::ROLE_CASHIER ] ],
			31 => [ 'display_name' => 'Admin Uji', 'user_login' => 'admin-uji', 'roles' => [ Roles::ROLE_ADMIN ] ],
			41 => [ 'display_name' => 'Ramdan', 'user_login' => 'ramdan', 'roles' => [ Roles::ROLE_OWNER ] ],
			51 => [ 'display_name' => 'Karyawan Uji', 'user_login' => 'karyawan', 'roles' => [ Roles::ROLE_EMPLOYEE ] ],
		];
		foreach ( [ [ 1, 'BTG', 'Batang' ], [ 2, 'IKT', 'Ikat' ] ] as [ $id, $code, $name ] ) {
			$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => $id, 'code' => $code, 'name' => $name ] );
		}
		$wpdb->insert( $wpdb->prefix . 'sb_unit_conversions', [
			'id' => 1, 'product_id' => 2, 'from_unit_id' => 2, 'to_unit_id' => 1, 'multiplier' => 5.0,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GD-UTAMA', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [ 'id' => 1, 'code' => 'PLG-A', 'name' => 'Pelanggan Alpha', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [ 'id' => 2, 'code' => 'PLG-B', 'name' => 'Pelanggan Beta', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'HLO-RET', 'name' => 'Hollow Diretur', 'base_unit_id' => 1, 'is_active' => 1,
			'cost_price' => 40000, 'sell_price_retail' => 50000, 'category_id' => 0,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 2, 'sku' => 'BSI-GANTI', 'name' => 'Besi Pengganti', 'base_unit_id' => 1, 'is_active' => 1,
			'cost_price' => 8000, 'sell_price_retail' => 10000, 'category_id' => 0,
		] );
		for ( $id = 3; $id <= 505; $id++ ) {
			$wpdb->insert( $wpdb->prefix . 'sb_products', [
				'id' => $id, 'sku' => 'FILL-' . $id, 'name' => 'Produk Pengisi ' . $id,
				'base_unit_id' => 1, 'is_active' => 1, 'cost_price' => 1000, 'sell_price_retail' => 2000, 'category_id' => 0,
			] );
		}
		$wpdb->insert( $wpdb->prefix . 'sb_stock_balances', [ 'id' => 1, 'product_id' => 1, 'warehouse_id' => 1, 'qty' => 5, 'balance_value_after' => 200000 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_stock_balances', [ 'id' => 2, 'product_id' => 2, 'warehouse_id' => 1, 'qty' => 20, 'balance_value_after' => 160000 ] );

		$wpdb->insert( $wpdb->prefix . 'sb_stock_moves', [
			'id' => 400, 'move_date' => '2026-12-19', 'ref_type' => 'initial_stock', 'ref_id' => 'SEED-C',
			'product_id' => 2, 'warehouse_id' => 1, 'qty_change' => 20, 'unit_id' => 1,
			'balance_after' => 20, 'balance_value_after' => 160000, 'user_id' => 41,
		] );
		$this->insertSale( 101, 'INV/101', 11, 1, 'lunas', 0, '2026-12-20' );
		$this->insertSaleItem( 1001, 101, 1, 10, 50000 );
		$this->insertSale( 102, 'INV/102', 12, 2, 'lunas', 0, '2026-12-20' );
		$this->insertSaleItem( 1002, 102, 1, 10, 50000 );
		// Antrean kasir: reservasi 3 batang produk pengganti.
		$this->insertSale( 103, 'INV/103', 11, 1, 'terbit', 1, '2026-12-24' );
		$this->insertSaleItem( 1003, 103, 2, 3, 10000 );
		$this->insertSale( 104, 'INV/104', 11, 1, 'lunas', 0, '2026-12-24' );
		$this->insertSaleItem( 1004, 104, 1, 4, 50000 );

		$wpdb->insert( $wpdb->prefix . 'sb_sale_returns', [
			'id' => 201, 'doc_number' => 'RT/201', 'sale_id' => 101, 'return_date' => '2026-12-21',
			'status' => 'selesai', 'total_amount' => 100000, 'created_by' => 21,
			'reason' => 'Alasan retur: salah ukuran | Alasan rusak: Hollow Diretur: retak',
			'replacement_json' => json_encode( [ [
				'product_id' => 2, 'qty' => 2, 'unit_id' => 1, 'unit_price' => 50000, 'line_total' => 100000,
				'product_name_snapshot' => 'Besi Pengganti Snapshot', 'unit_name_snapshot' => 'Batang Snapshot',
			] ] ),
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_sale_return_items', [
			'id' => 301, 'return_id' => 201, 'sale_item_id' => 1001, 'product_id' => 1, 'unit_id' => 1,
			'qty' => 1, 'condition' => 'baik', 'unit_price' => 50000, 'line_total' => 50000,
			'product_name_snapshot' => 'Hollow Snapshot Lama', 'unit_name_snapshot' => 'Batang Lama',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_sale_return_items', [
			'id' => 302, 'return_id' => 201, 'sale_item_id' => 1001, 'product_id' => 1, 'unit_id' => 1,
			'qty' => 1, 'condition' => 'rusak', 'unit_price' => 50000, 'line_total' => 50000,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_stock_moves', [
			'id' => 401, 'move_date' => '2026-12-21', 'ref_type' => 'sale_return', 'ref_id' => 'RT/201',
			'product_id' => 1, 'warehouse_id' => 1, 'qty_change' => 1, 'unit_id' => 1, 'user_id' => 21, 'balance_after' => 6, 'balance_value_after' => 240000,
			'created_at' => '2026-12-21 10:00:00',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_stock_moves', [
			'id' => 402, 'move_date' => '2026-12-21', 'ref_type' => 'sale_exchange', 'ref_id' => 'RT/201',
			'product_id' => 2, 'warehouse_id' => 1, 'qty_change' => -10, 'unit_id' => 1, 'user_id' => 21, 'balance_after' => 10, 'balance_value_after' => 80000,
			'created_at' => '2026-12-21 10:00:00',
		] );

		$wpdb->insert( $wpdb->prefix . 'sb_sale_returns', [
			'id' => 202, 'doc_number' => 'RT/202', 'sale_id' => 102, 'return_date' => '2026-12-22',
			'status' => 'batal', 'total_amount' => 50000, 'created_by' => 31, 'void_reason' => 'Salah catat',
			'replacement_json' => '[]',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_sale_return_items', [
			'id' => 303, 'return_id' => 202, 'sale_item_id' => 1002, 'product_id' => 1, 'unit_id' => 1,
			'qty' => 1, 'condition' => 'baik', 'unit_price' => 50000, 'line_total' => 50000,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_sale_returns', [
			'id' => 203, 'doc_number' => 'RT/203', 'sale_id' => 101, 'return_date' => '2026-11-01',
			'status' => 'selesai', 'total_amount' => 50000, 'created_by' => 21, 'replacement_json' => '[]',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_sale_return_items', [
			'id' => 304, 'return_id' => 203, 'sale_item_id' => 1001, 'product_id' => 1, 'unit_id' => 1,
			'qty' => 1, 'condition' => 'baik', 'unit_price' => 50000, 'line_total' => 50000,
		] );
	}

	private function insertSale( int $id, string $doc, int $owner, int $customer, string $status, int $pending, string $date ): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [
			'id' => $id, 'doc_number' => $doc, 'sale_date' => $date, 'customer_id' => $customer,
			'warehouse_id' => 1, 'status' => $status, 'stock_pending' => $pending,
			'subtotal' => 500000, 'discount_amount' => 0, 'total_amount' => 500000, 'grand_total' => 500000, 'paid_amount' => 500000, 'invoice_type' => 'nota',
			'created_by' => $owner, 'cashier_user_id' => 21,
		] );
	}

	private function insertSaleItem( int $id, int $sale_id, int $product_id, float $qty, int $price ): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'sb_sale_items', [
			'id' => $id, 'sale_id' => $sale_id, 'product_id' => $product_id, 'unit_id' => 1,
			'qty' => $qty, 'unit_price' => $price, 'discount_amount' => 0,
			'line_total' => (int) ( $qty * $price ),
		] );
	}

	private function test_list_filter_pagination_own_only(): void {
		$service = new SaleReturnListService();
		assert( $service->listReturns( [], null )['total'] === 3, 'Kasir/Admin/Ramdan melihat semua retur.' );
		assert( $service->listReturns( [], 11 )['total'] === 2, 'Marketing 1 hanya retur penjualannya.' );
		assert( $service->listReturns( [], 12 )['total'] === 1, 'Marketing 2 hanya retur penjualannya.' );
		assert( $service->listReturns( [ 'from' => '2026-12-01', 'to' => '2026-12-31' ], null )['total'] === 2, 'Filter tanggal retur.' );
		assert( $service->listReturns( [ 'status' => 'batal' ], null )['total'] === 1, 'Filter status batal.' );
		assert( $service->listReturns( [ 'search' => 'Pelanggan Alpha' ], null )['total'] === 2, 'Cari pelanggan.' );
		assert( $service->listReturns( [ 'search' => 'Hollow Snapshot' ], null )['total'] === 1, 'Cari barang diretur dari snapshot.' );
		assert( $service->listReturns( [ 'search' => 'Besi Pengganti Snapshot' ], null )['total'] === 1, 'Cari barang pengganti dari snapshot.' );
		$page2 = $service->listReturns( [ 'per_page' => 2, 'page' => 2 ], null );
		assert( $page2['pages'] === 2 && count( $page2['rows'] ) === 1, 'Pagination daftar retur.' );
		$row = $service->listReturns( [ 'search' => 'RT/201' ], null )['rows'][0];
		assert( $row['sale_doc_number'] === 'INV/101' && $row['customer_name'] === 'Pelanggan Alpha'
			&& (int) $row['sale_owner_id'] === 11 && (int) $row['processed_by'] === 21,
			'Daftar memuat penjualan asal, pelanggan, marketing pemilik, kasir pemroses.' );
		echo "  [PASS] retur_list_filter_pagination_own_only\n";
	}

	private function test_detail_snapshot_stock_and_access(): void {
		$service = new SaleReturnListService();
		$detail = $service->detail( 201, 11 );
		assert( $detail !== null, 'Marketing pemilik membuka detail retur.' );
		assert( $service->detail( 201, 12 ) === null, 'Marketing lain tidak membuka detail retur bukan miliknya.' );
		assert( $service->detail( 201, null ) !== null, 'Kasir/Admin/Ramdan membuka semua detail.' );
		assert( $detail['items'][0]['product_name'] === 'Hollow Snapshot Lama'
			&& $detail['items'][0]['unit_name'] === 'Batang Lama', 'Snapshot nama/satuan menang atas master.' );
		assert( $detail['items'][1]['product_name'] === 'Hollow Diretur'
			&& $detail['items'][1]['unit_name'] === 'Batang', 'Snapshot kosong fallback master.' );
		assert( $detail['replacements'][0]['product_name'] === 'Besi Pengganti Snapshot'
			&& $detail['replacements'][0]['unit_name'] === 'Batang Snapshot', 'Snapshot pengganti tampil.' );
		assert( $detail['return_total'] === 100000 && $detail['replacement_total'] === 100000
			&& $detail['total_difference'] === 0, 'Total retur sama total pengganti.' );
		$directions = array_column( $detail['stock_moves'], 'direction' );
		assert( $directions === [ 'masuk', 'keluar' ], 'Stok masuk/keluar tampil.' );
		$remaining = $service->remainingQtyBySaleItem( 101, [ [ 'id' => 1001, 'qty' => 10 ] ] );
		assert( $remaining[1001] === 7.0, 'Sisa qty bisa diretur hanya dikurangi retur selesai. Dapat: ' . $remaining[1001] );
		echo "  [PASS] retur_detail_snapshot_stock_access\n";
	}

	private function test_renderer_per_role(): void {
		$context = [ 'base_url' => 'https://example.test/penjualan/', 'fixed_params' => [ 'view' => 'retur' ], 'role' => 'kasir' ];
		$this->loginRole( Roles::ROLE_CASHIER, 21 );
		$html = SaleReturnFrontend::render( [], $context );
		foreach ( [ 'No. Retur', 'Penjualan Asal', 'Pelanggan Alpha', 'Marketing Satu', 'Kasir Uji', 'RT/202', 'Cetak Ulang' ] as $text ) {
			assert( str_contains( $html, $text ), 'Daftar kasir memuat: ' . $text );
		}
		$detail = SaleReturnFrontend::render( [ 'return_id' => 201 ], $context );
		foreach ( [ 'Barang yang Diretur', 'Hollow Snapshot Lama', 'Batang Lama', 'Rusak', 'Barang Pengganti',
			'Besi Pengganti Snapshot', 'Total pengganti sama persis', 'Stok Masuk / Keluar', 'Masuk', 'Keluar',
			'Cetak Ulang Nota Retur' ] as $text ) {
			assert( str_contains( $detail, $text ), 'Detail kasir memuat: ' . $text );
		}

		$this->loginRole( Roles::ROLE_MARKETING, 11 );
		$context['role'] = 'marketing';
		$html = SaleReturnFrontend::render( [], $context );
		assert( str_contains( $html, 'Retur Penjualan Saya' ) && str_contains( $html, 'RT/201' )
			&& ! str_contains( $html, 'RT/202' ), 'Marketing hanya daftar retur miliknya.' );
		$this->loginRole( Roles::ROLE_MARKETING, 12 );
		$denied = SaleReturnFrontend::render( [ 'return_id' => 201 ], $context );
		assert( str_contains( $denied, 'bukan retur atas penjualan Anda' ), 'Marketing lain ditolak detail.' );

		foreach ( [ [ Roles::ROLE_ADMIN, 31, 'admin' ], [ Roles::ROLE_OWNER, 41, 'owner' ] ] as [ $role, $uid, $label ] ) {
			$this->loginRole( $role, $uid );
			$context['role'] = $label;
			$html = SaleReturnFrontend::render( [], $context );
			assert( str_contains( $html, 'RT/201' ) && str_contains( $html, 'RT/202' ), $label . ' melihat semua retur.' );
		}
		$this->loginRole( Roles::ROLE_EMPLOYEE, 51 );
		assert( str_contains( SaleReturnFrontend::render( [], $context ), 'Akses Ditolak' ), 'Karyawan tidak membuka modul Retur.' );
		echo "  [PASS] retur_renderer_per_role\n";
	}

	private function test_replacement_options_reservation_units_all_products(): void {
		$options = ( new SaleReturnListService() )->replacementOptions( 1 );
		assert( count( $options ) === 505, 'Semua produk aktif tampil tanpa LIMIT 500. Dapat: ' . count( $options ) );
		$product = null;
		foreach ( $options as $option ) {
			if ( (int) $option['id'] === 2 ) {
				$product = $option;
				break;
			}
		}
		assert( $product !== null && $product['physical_qty'] === 20.0
			&& $product['reserved_qty'] === 3.0 && $product['available_qty'] === 17.0,
			'Stok tersedia dikurangi reservasi antrean kasir.' );
		$ikat = null;
		foreach ( $product['units'] as $unit ) {
			if ( (int) $unit['unit_id'] === 2 ) {
				$ikat = $unit;
			}
		}
		assert( $ikat !== null && $ikat['unit_name'] === 'Ikat' && $ikat['price'] === 50000
			&& abs( $ikat['available_qty'] - 3.4 ) < 0.0001,
			'Satuan pengganti: harga dan stok tersedia mengikuti faktor ikat.' );
		echo "  [PASS] retur_replacement_options_s8\n";
	}

	private function test_t8_split_good_damaged_reason_and_unit(): void {
		global $wpdb;
		$this->loginRole( Roles::ROLE_CASHIER, 21 );
		$thrown = null;
		try {
			SalesFrontend::processSaleReturnExchange( [
				'sale_id' => 104,
				'items' => [ [ 'sale_item_id' => 1004, 'qty_good' => 1, 'qty_damaged' => 1, 'damaged_reason' => '' ] ],
				'replacements' => [ [ 'product_id' => 2, 'unit_id' => 2, 'qty' => 2 ] ],
			] );
		} catch ( \Throwable $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'Alasan rusak wajib' ),
			'T8: qty rusak tanpa alasan ditolak server.' );

		SalesFrontend::processSaleReturnExchange( [
			'sale_id' => 104, 'reason' => 'Salah ukuran',
			'items' => [ [ 'sale_item_id' => 1004, 'qty_good' => 1, 'qty_damaged' => 1, 'damaged_reason' => 'retak di ujung' ] ],
			'replacements' => [ [ 'product_id' => 2, 'unit_id' => 2, 'qty' => 2 ] ],
		] );
		$returns = array_values( array_filter(
			(array) $wpdb->tables[ $wpdb->prefix . 'sb_sale_returns' ],
			static fn( $row ) => (int) ( $row['sale_id'] ?? 0 ) === 104
		) );
		assert( count( $returns ) === 1, 'T8: retur split tercatat satu dokumen.' );
		$retur = $returns[0];
		assert( str_contains( (string) $retur['reason'], 'Alasan rusak: Hollow Diretur: retak di ujung' ),
			'T8: alasan rusak tersimpan.' );
		$items = array_values( array_filter(
			(array) $wpdb->tables[ $wpdb->prefix . 'sb_sale_return_items' ],
			static fn( $row ) => (int) ( $row['return_id'] ?? 0 ) === (int) $retur['id']
		) );
		$conditions = array_column( $items, 'condition' );
		sort( $conditions );
		assert( $conditions === [ 'baik', 'rusak' ], 'T8: qty baik dan rusak terpisah sebagai dua kondisi.' );
		$replacements = json_decode( (string) $retur['replacement_json'], true );
		assert( (int) $replacements[0]['unit_id'] === 2, 'S8: satuan pengganti ikat diteruskan ke service.' );
		$balances = [];
		foreach ( (array) $wpdb->tables[ $wpdb->prefix . 'sb_stock_balances' ] as $balance ) {
			$balances[ (int) $balance['product_id'] ] = (float) $balance['qty'];
		}
		assert( $balances[1] === 6.0, 'Barang baik masuk stok, rusak tidak. Dapat: ' . $balances[1] );
		assert( $balances[2] === 10.0, 'Pengganti 2 ikat keluar 10 batang. Dapat: ' . $balances[2] );
		echo "  [PASS] retur_t8_split_damaged_reason_unit\n";
	}

	private function test_error_preserves_form_input(): void {
		$this->loginRole( Roles::ROLE_CASHIER, 21 );
		set_transient( 'sb_retur_form_21_101', [
			'error' => 'Total pengganti belum sama.',
			'post' => [
				'items' => [ [
					'sale_item_id' => 1001, 'qty_good' => '2', 'qty_damaged' => '1',
					'damaged_reason' => 'penyok berat',
				] ],
				'replacements' => [ [ 'product_id' => 2, 'unit_id' => 2, 'qty' => '3' ] ],
				'reason' => 'salah kirim', 'idempotency_key' => 'uji-preserve',
			],
		], 600 );
		$_GET = [ 'retur_error' => '1' ];
		$html = SalesFrontend::render_fragment( [ 'sale_id' => 101 ] );
		$_GET = [];
		foreach ( [ 'Total pengganti belum sama', 'Isian Anda tetap dipertahankan', 'value="2"', 'value="1"',
			'penyok berat', 'salah kirim', 'Qty baik (masuk stok lagi)', 'Qty rusak (tidak masuk stok)',
			'sisa bisa diretur 7 Batang', 'Satuan pengganti', 'Ikat', 'stok tersedia 7 Batang',
			'ter-reservasi antrean kasir 3' ] as $text ) {
			assert( str_contains( $html, $text ), 'Form retur sesudah error memuat: ' . $text );
		}
		echo "  [PASS] retur_error_preserves_input\n";
	}

	private function test_s4_notification_audience(): void {
		$GLOBALS['_mock_options'] = [];
		$this->loginRole( Roles::ROLE_CASHIER, 21 );
		ChangeLog::record( 'sales', 'Retur tukar barang RT/201 atas penjualan INV/101 — nilai Rp 100.000, uang tidak kembali.', 21 );
		$visible = static function (): bool {
			foreach ( ChangeLog::visible_since( 0 ) as $event ) {
				if ( str_contains( (string) $event['message'], 'RT/201' ) ) {
					return true;
				}
			}
			return false;
		};
		assert( $visible(), 'S4: kasir pemroses melihat notifikasi retur.' );
		$this->loginRole( Roles::ROLE_MARKETING, 11 );
		assert( $visible(), 'S4: Marketing pemilik melihat notifikasi retur.' );
		$this->loginRole( Roles::ROLE_MARKETING, 12 );
		assert( ! $visible(), 'S4: Marketing lain tidak melihat notifikasi retur.' );
		$this->loginRole( Roles::ROLE_OWNER, 41 );
		assert( $visible(), 'S4: Ramdan melihat notifikasi retur.' );
		$this->loginRole( Roles::ROLE_ADMIN, 31 );
		assert( $visible(), 'S4: Admin operasional melihat notifikasi retur.' );
		$this->loginRole( Roles::ROLE_EMPLOYEE, 51 );
		assert( ! $visible(), 'S4: Karyawan tidak melihat notifikasi retur.' );
		echo "  [PASS] retur_s4_notification_audience\n";
	}

	private function test_s5_capability_sync_without_reactivation(): void {
		$GLOBALS['wp_roles']->roles = [];
		foreach ( Roles::get_role_definitions() as $role_key => $data ) {
			$caps = $data['caps'];
			unset( $caps[ Capabilities::CREATE_SALE_RETURN ] ); // peran lama sebelum cap retur ada
			add_role( $role_key, $data['label'], $caps );
		}
		add_role( 'administrator', 'Administrator', [ 'read' => true, 'manage_options' => true ] );
		$GLOBALS['_mock_options'][ Roles::CAPS_HASH_OPTION ] = 'hash-lama';
		assert( empty( get_role( Roles::ROLE_CASHIER )->capabilities[ Capabilities::CREATE_SALE_RETURN ] ),
			'S5 fixture: kasir lama belum punya cap retur.' );
		assert( Roles::maybe_sync_roles() === true, 'S5: sinkronisasi tanpa reaktivasi berhasil.' );
		assert( ! empty( get_role( Roles::ROLE_CASHIER )->capabilities[ Capabilities::CREATE_SALE_RETURN ] ),
			'S5: kasir mendapat cap retur otomatis.' );
		assert( ! empty( get_role( Roles::ROLE_ADMIN )->capabilities[ Capabilities::CREATE_SALE_RETURN ] ),
			'S5: Admin mendapat cap retur otomatis.' );
		assert( empty( get_role( Roles::ROLE_MARKETING )->capabilities[ Capabilities::CREATE_SALE_RETURN ] ),
			'S5: Marketing tetap tidak bisa memproses retur.' );
		assert( (string) get_option( Roles::CAPS_HASH_OPTION ) === Roles::definitions_hash(),
			'S5: hash definisi tersimpan.' );
		assert( Roles::maybe_sync_roles() === true && Roles::roles_caps_synced(),
			'S5: panggilan berikutnya tetap tersinkron tanpa reaktivasi.' );
		// Banner hanya bila belum tersinkron: saat tersinkron kosong.
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps'] = [ 'manage_options' => true ];
		ob_start();
		\SagaraBaja\Core\Plugin::roles_caps_notice();
		$banner = (string) ob_get_clean();
		assert( $banner === '', 'S5: banner tidak tampil bila capability sudah tersinkron.' );
		echo "  [PASS] retur_s5_capability_sync\n";
	}

	private function test_dashboard_tiles(): void {
		$all_plugins = [ 'sagara-baja-owner', 'sagara-baja-admin', 'sagara-baja-marketing', 'sagara-baja-kasir', 'sagara-baja-karyawan' ];
		$cases = [
			[ Roles::ROLE_OWNER, 'Retur Tukar Barang' ],
			[ Roles::ROLE_ADMIN, 'Retur Tukar Barang' ],
			[ Roles::ROLE_MARKETING, 'Retur Penjualan Saya' ],
			[ Roles::ROLE_CASHIER, 'Retur Tukar Barang' ],
		];
		foreach ( $cases as [ $role, $label ] ) {
			$caps = array_keys( array_filter( Roles::get_role_definitions()[ $role ]['caps'] ) );
			$experience = RoleExperience::experience_for( [ $role ], $caps, $all_plugins );
			$tiles = array_column( $experience['tiles'], 'label', 'key' );
			assert( ( $tiles['retur'] ?? '' ) === $label, 'Tile retur ' . $role . ' berlabel ' . $label );
		}
		$caps = array_keys( array_filter( Roles::get_role_definitions()[ Roles::ROLE_EMPLOYEE ]['caps'] ) );
		$experience = RoleExperience::experience_for( [ Roles::ROLE_EMPLOYEE ], $caps, $all_plugins );
		assert( ! in_array( 'retur', array_column( $experience['tiles'], 'key' ), true ),
			'Karyawan tidak punya tile Retur.' );
		echo "  [PASS] retur_dashboard_tiles\n";
	}
}
