<?php
namespace SagaraBaja\Tests\Inventory;

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_029_StockAdjustmentAccount;
use SagaraBaja\Core\Database\Migrations\Migration_042_SingleCostPrice;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;

/**
 * 0.17.90: SATU harga modal per barang (keputusan user 25 Des 2026
 * sesudah UAT: jual Rp15.000 ditolak "di bawah modal Rp42.143"
 * padahal modal master sudah dibetulkan Ramdan jadi Rp10.000 —
 * avg_cost lama yang dipakai, bukan modal master).
 *
 * - Modal Ramdan (cost_price) adalah satu-satunya modal/HPP.
 * - Ramdan ubah modal → avg_cost ikut sama, audit
 *   product_cost_change, jurnal selisih nilai stok 1104 vs 5107.
 * - Penerimaan barang merata-rata modal → modal baru = hasil
 *   rata-rata (cost_price + avg_cost sama).
 * - Migration_042 menyatukan data lama.
 */
class SingleCostPriceTest {
	private ProductRepository $repo;
	private JournalService $journal;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_029_StockAdjustmentAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$this->repo    = new ProductRepository( $wpdb );
		$this->journal = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		$GLOBALS['_mock_current_user_id'] = 1;

		$wpdb->insert( 'wp_sb_units', [ 'id' => 1, 'code' => 'pcs', 'name' => 'Pcs' ] );
		$wpdb->insert( 'wp_sb_warehouses', [ 'id' => 1, 'code' => 'GD-1', 'name' => 'Gudang', 'is_active' => 1 ] );

		$this->test_modal_ramdan_menang_atas_avg_lama();
		$this->test_ubah_modal_hpp_ikut_audit_jurnal();
		$this->test_ubah_modal_tanpa_stok_tanpa_jurnal();
		$this->test_buat_barang_modal_jadi_hpp();
		$this->test_penerimaan_merata_rata_modal();
		$this->test_migrasi_042_menyatukan();
	}

	private function seed_legacy(): void {
		global $wpdb;
		// Persis kasus UAT: modal master 10.000, avg lama 42.143, stok 28.
		$wpdb->insert( 'wp_sb_products', [
			'id' => 1, 'sku' => 'UAT-1', 'name' => 'Barang Dummy', 'base_unit_id' => 1,
			'cost_price' => 10000, 'avg_cost' => 42143, 'last_purchase_cost' => 120000,
			'sell_price_retail' => 15000, 'is_active' => 1,
		] );
		$wpdb->insert( 'wp_sb_stock_balances', [
			'id' => 1, 'product_id' => 1, 'warehouse_id' => 1, 'qty' => 28.0,
		] );
	}

	private function balance_of( string $code ): int {
		$account = $this->journal->getAccountByCode( $code );
		assert( $account !== null, "Akun {$code} harus ada." );
		return $this->journal->accountBalance( (int) $account['id'] );
	}

	private function cost_audits(): array {
		global $wpdb;
		return array_values( array_filter(
			(array) ( $wpdb->tables['wp_sb_audit_logs'] ?? [] ),
			static fn( $r ) => ( $r['action'] ?? '' ) === 'product_cost_change'
		) );
	}

	private function test_modal_ramdan_menang_atas_avg_lama(): void {
		$this->seed_legacy();
		assert( $this->repo->unitCostForCogs( 1 ) === 10000.0, 'Modal/HPP harus modal Ramdan 10000, bukan avg lama 42143.' );
		echo "  [PASS] test_modal_ramdan_menang_atas_avg_lama\n";
	}

	private function test_ubah_modal_hpp_ikut_audit_jurnal(): void {
		global $wpdb;
		// Ramdan menyimpan modal yang sama dengan master (10.000):
		// HPP lama 42.143 disamakan, selisih stok 28 × -32.143 dijurnal.
		$this->repo->update( 1, [ 'cost_price' => 10000 ] );
		$product = $this->repo->find_by_id( 1 );
		assert( (int) $product['cost_price'] === 10000 && (float) $product['avg_cost'] === 10000.0, 'avg_cost/HPP harus ikut modal 10000.' );
		assert( count( $this->cost_audits() ) === 1, 'Audit product_cost_change harus tercatat.' );
		assert( $this->balance_of( '5107' ) === 900004, 'Modal turun: Dr 5107 sebesar 28 × 32143 = 900004. Dapat: ' . $this->balance_of( '5107' ) );
		assert( $this->balance_of( '1104' ) === -900004, 'Modal turun: Cr 1104 sebesar 900004.' );

		// Naikkan modal ke 12.000: selisih 28 × 2.000 = 56.000 Dr 1104.
		$this->repo->update( 1, [ 'cost_price' => 12000 ] );
		$product = $this->repo->find_by_id( 1 );
		assert( (float) $product['avg_cost'] === 12000.0 && $this->repo->unitCostForCogs( 1 ) === 12000.0, 'HPP ikut modal baru 12000.' );
		assert( count( $this->cost_audits() ) === 2, 'Audit perubahan modal kedua tercatat.' );
		assert( $this->balance_of( '1104' ) === -900004 + 56000, 'Modal naik: Dr 1104 56000.' );
		assert( $this->balance_of( '5107' ) === 900004 - 56000, 'Modal naik: Cr 5107 56000.' );

		// Simpan modal yang sama lagi: tidak ada jurnal/audit baru.
		$this->repo->update( 1, [ 'cost_price' => 12000, 'name' => 'Barang Dummy 2' ] );
		assert( count( $this->cost_audits() ) === 2, 'Modal sama tidak boleh audit/jurnal lagi.' );
		echo "  [PASS] test_ubah_modal_hpp_ikut_audit_jurnal\n";
	}

	private function test_ubah_modal_tanpa_stok_tanpa_jurnal(): void {
		global $wpdb;
		$wpdb->insert( 'wp_sb_products', [
			'id' => 2, 'sku' => 'UAT-2', 'name' => 'Tanpa Stok', 'base_unit_id' => 1,
			'cost_price' => 5000, 'avg_cost' => 5000, 'is_active' => 1,
		] );
		$before = $this->balance_of( '1104' );
		$this->repo->update( 2, [ 'cost_price' => 7000 ] );
		$product = $this->repo->find_by_id( 2 );
		assert( (float) $product['avg_cost'] === 7000.0, 'HPP ikut modal walau tanpa stok.' );
		assert( $this->balance_of( '1104' ) === $before, 'Tanpa stok tidak ada jurnal selisih.' );
		echo "  [PASS] test_ubah_modal_tanpa_stok_tanpa_jurnal\n";
	}

	private function test_buat_barang_modal_jadi_hpp(): void {
		$id = $this->repo->create( [
			'sku' => 'UAT-3', 'name' => 'Baru', 'base_unit_id' => 1,
			'cost_price' => 70000, 'sell_price_retail' => 80000,
		] );
		$product = $this->repo->find_by_id( $id );
		assert( (float) $product['avg_cost'] === 70000.0, 'Barang baru: HPP = modal sejak dibuat.' );
		echo "  [PASS] test_buat_barang_modal_jadi_hpp\n";
	}

	private function test_penerimaan_merata_rata_modal(): void {
		global $wpdb;
		// Stok 10 modal 10.000, terima 10 @14.000 → modal baru 12.000.
		$wpdb->insert( 'wp_sb_products', [
			'id' => 4, 'sku' => 'UAT-4', 'name' => 'Terima', 'base_unit_id' => 1,
			'cost_price' => 10000, 'avg_cost' => 10000, 'is_active' => 1,
		] );
		$wpdb->insert( 'wp_sb_stock_balances', [
			'id' => 4, 'product_id' => 4, 'warehouse_id' => 1, 'qty' => 20.0,
		] );
		$result = $this->repo->applyReceiptCost( 4, 140000, 10.0 );
		assert( $result['avg_cost'] === 12000.0 && $result['cost_price'] === 12000, 'Rata-rata penerimaan jadi modal baru 12000.' );
		$product = $this->repo->find_by_id( 4 );
		assert( (int) $product['cost_price'] === 12000 && (float) $product['avg_cost'] === 12000.0, 'cost_price + avg_cost sama sesudah penerimaan.' );
		echo "  [PASS] test_penerimaan_merata_rata_modal\n";
	}

	private function test_migrasi_042_menyatukan(): void {
		global $wpdb;
		$wpdb->insert( 'wp_sb_products', [
			'id' => 5, 'sku' => 'UAT-5', 'name' => 'Legacy A', 'base_unit_id' => 1,
			'cost_price' => 10000, 'avg_cost' => 42143, 'is_active' => 1,
		] );
		$wpdb->insert( 'wp_sb_products', [
			'id' => 6, 'sku' => 'UAT-6', 'name' => 'Legacy B', 'base_unit_id' => 1,
			'cost_price' => 0, 'avg_cost' => 42143.6, 'is_active' => 1,
		] );
		$wpdb->insert( 'wp_sb_products', [
			'id' => 7, 'sku' => 'UAT-7', 'name' => 'Legacy C', 'base_unit_id' => 1,
			'cost_price' => 0, 'avg_cost' => null, 'last_purchase_cost' => 50000, 'is_active' => 1,
		] );
		( new Migration_042_SingleCostPrice( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$a = $this->repo->find_by_id( 5 );
		$b = $this->repo->find_by_id( 6 );
		$c = $this->repo->find_by_id( 7 );
		assert( (int) $a['cost_price'] === 10000 && (float) $a['avg_cost'] === 10000.0, 'Migrasi: modal Ramdan menang, HPP disamakan.' );
		assert( (int) $b['cost_price'] === 42144 && (float) $b['avg_cost'] === 42144.0, 'Migrasi: modal kosong mengambil avg lama.' );
		assert( (int) $c['cost_price'] === 50000 && (float) $c['avg_cost'] === 50000.0, 'Migrasi: modal kosong mengambil harga beli terakhir.' );
		// Idempoten.
		( new Migration_042_SingleCostPrice( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$b2 = $this->repo->find_by_id( 6 );
		assert( (int) $b2['cost_price'] === 42144 && (float) $b2['avg_cost'] === 42144.0, 'Migrasi idempoten.' );
		echo "  [PASS] test_migrasi_042_menyatukan\n";
	}
}
