<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * AuditSedangTema4Test — SEDANG Tema 4 audit menyeluruh Naufal
 * (0.17.32): transfer/QRIS "otomatis lunas" dulu hanya di JS POS;
 * server menerima nominal sebagian/nol. Kini SaleService::checkout()
 * menegakkan lunas penuh untuk pembayaran awal transfer/QRIS.
 * Piutang sah tidak pecah: tunai sebagian + kasbon tetap boleh di
 * checkout, dan pelunasan piutang sebagian via addPayment() tetap
 * boleh (termasuk transfer/QRIS).
 */
class AuditSedangTema4Test {
	private SaleService $svc;
	private ShiftService $shifts;
	private StockService $stock;
	private int $shift_id = 0;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG-1', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
			'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm',
			'base_unit_id' => 1, 'status' => 'active',
		] );

		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$numbering    = new NumberingService( $wpdb );
		$this->stock  = new StockService( $wpdb );
		$journal      = new JournalService( $wpdb, $numbering );
		$this->shifts = new ShiftService( $wpdb );
		$this->svc    = new SaleService( $wpdb, $numbering, $this->stock, $journal, $this->shifts );

		$this->stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/001', 1, 45000, 'Stok Awal Testing' );
		$this->shift_id = $this->shifts->open( 1, 1, 0 );

		$this->test_transfer_sebagian_ditolak_rollback();
		$this->test_qris_nol_ditolak();
		$this->test_transfer_lunas_penuh_berhasil();
		$this->test_tunai_sebagian_dan_kasbon_tetap_boleh();
		$this->test_pelunasan_piutang_sebagian_via_addpayment_tetap_boleh();
	}

	private function checkout_data(): array {
		return [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'shift_id'        => $this->shift_id,
			'pos_checkout'    => true,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		];
	}

	private function sales_count(): int {
		global $wpdb;
		return count( $wpdb->tables[ $wpdb->prefix . 'sb_sales' ] );
	}

	private function expectReject( callable $fn, string $needle, string $message ): void {
		try {
			$fn();
			assert( false, $message );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			assert( str_contains( $e->getMessage(), $needle ), $message . ' Pesan: ' . $e->getMessage() );
		}
	}

	public function test_transfer_sebagian_ditolak_rollback(): void {
		$before_sales = $this->sales_count();
		$before_stock = $this->stock->get_balance( 1, 1 );
		$this->expectReject(
			fn() => $this->svc->checkout( $this->checkout_data(), [ 'method' => 'transfer', 'amount' => 40000, 'created_by' => 1 ] ),
			'wajib lunas penuh',
			'Checkout transfer sebagian (40rb dari 100rb) harus ditolak server.'
		);
		assert( $this->sales_count() === $before_sales, 'Penolakan transfer sebagian harus rollback: tidak ada dokumen penjualan baru.' );
		assert( $this->stock->get_balance( 1, 1 ) === $before_stock, 'Penolakan transfer sebagian harus rollback: stok tidak terpotong.' );
		echo "  [PASS] test_transfer_sebagian_ditolak_rollback\n";
	}

	public function test_qris_nol_ditolak(): void {
		$before_sales = $this->sales_count();
		$this->expectReject(
			fn() => $this->svc->checkout( $this->checkout_data(), [ 'method' => 'qris', 'amount' => 0, 'created_by' => 1 ] ),
			'wajib lunas penuh',
			'Checkout QRIS nominal 0 harus ditolak server (bukan piutang tersamar).'
		);
		assert( $this->sales_count() === $before_sales, 'Penolakan QRIS nol harus rollback total.' );
		echo "  [PASS] test_qris_nol_ditolak\n";
	}

	public function test_transfer_lunas_penuh_berhasil(): void {
		$id   = $this->svc->checkout( $this->checkout_data(), [ 'method' => 'transfer', 'amount' => 100000, 'created_by' => 1 ] );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'lunas', 'Transfer lunas penuh harus berstatus lunas. Dapat: ' . $sale['status'] );
		assert( (int) $sale['paid_amount'] === 100000, 'paid_amount transfer penuh harus 100000.' );
		echo "  [PASS] test_transfer_lunas_penuh_berhasil\n";
	}

	public function test_tunai_sebagian_dan_kasbon_tetap_boleh(): void {
		// Audit sisa T1: tunai sebagian/kasbon langsung hanya Owner.
		$GLOBALS['_mock_caps'] = [ 'sb_manage_cost_price' => true ];
		$id   = $this->svc->checkout( $this->checkout_data(), [ 'method' => 'tunai', 'amount' => 40000, 'created_by' => 1 ] );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'terbit' && (int) $sale['paid_amount'] === 40000, 'Tunai sebagian (piutang berkonfirmasi) tetap boleh.' );

		$id2   = $this->svc->checkout( $this->checkout_data(), [ 'method' => 'kasbon', 'amount' => 0, 'created_by' => 1 ] );
		$sale2 = $this->svc->find( $id2 );
		assert( $sale2['status'] === 'terbit' && (int) $sale2['paid_amount'] === 0, 'Kasbon penuh tetap boleh (piutang eksplisit).' );
		$GLOBALS['_mock_caps'] = [];
		echo "  [PASS] test_tunai_sebagian_dan_kasbon_tetap_boleh\n";
	}

	public function test_pelunasan_piutang_sebagian_via_addpayment_tetap_boleh(): void {
		// Audit sisa T1: tunai sebagian/kasbon langsung hanya Owner.
		$GLOBALS['_mock_caps'] = [ 'sb_manage_cost_price' => true ];
		// Piutang dari kasbon dilunasi bertahap transfer + QRIS:
		// addPayment() bukan checkout awal, sebagian tetap sah.
		$id = $this->svc->checkout( $this->checkout_data(), [ 'method' => 'kasbon', 'amount' => 0, 'created_by' => 1 ] );
		$this->svc->addPayment( $id, [ 'method' => 'transfer', 'amount' => 30000, 'created_by' => 1 ] );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'terbit' && (int) $sale['paid_amount'] === 30000, 'Pelunasan piutang transfer sebagian via addPayment harus tetap boleh.' );
		$this->svc->addPayment( $id, [ 'method' => 'qris', 'amount' => 70000, 'created_by' => 1 ] );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'lunas' && (int) $sale['paid_amount'] === 100000, 'Pelunasan sisa via QRIS harus melunasi dokumen.' );
		$GLOBALS['_mock_caps'] = [];
		echo "  [PASS] test_pelunasan_piutang_sebagian_via_addpayment_tetap_boleh\n";
	}
}
