<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Frontend\PosFrontend;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * Edit harga POS khusus Super Admin (0.11.0).
 *
 * Harga master produk uji: retail 50.000, grosir 45.000, proyek 40.000.
 * Override = harga kiriman checkout yang menyimpang dari harga tier
 * yang dipilih. Tanpa cap sb_edit_pos_price server menolak; dengan cap
 * diterima, total memakai harga edit, dan override tercatat di audit.
 */
class PosPriceOverrideTest {
	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$this->seed( $wpdb );

		$this->test_cap_only_owner();
		$this->test_master_price_accepted_for_cashier( $wpdb );
		$this->test_tier_price_accepted_for_cashier( $wpdb );
		$this->test_legacy_payload_any_tier_accepted( $wpdb );
		$this->test_cashier_override_rejected( $wpdb );
		$this->test_owner_override_accepted( $wpdb );
		$this->test_owner_checkout_total_and_audit( $wpdb );
		$this->test_override_with_discount_clamp_c14( $wpdb );
	}

	private function seed( $wpdb ): void {
		$wpdb->insert( $wpdb->prefix . 'sb_units', [
			'id'   => 1,
			'code' => 'BTG',
			'name' => 'Batang',
		] );
		// 0.17.0: penjualan wajib berpelanggan — seed satu pelanggan aktif.
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
			'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id'                  => 1,
			'sku'                 => 'BJA-001',
			'name'                => 'Besi Beton Polos 8mm',
			'base_unit_id'        => 1,
			'status'              => 'active',
			'sell_price_retail'   => 50000,
			'sell_price_wholesale' => 45000,
			'sell_price_project'  => 40000,
		] );

		$stock = new StockService( $wpdb );
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/001', 1, 45000, 'Stok Awal Testing' );
	}

	private function item( int $price, ?string $tier = 'retail' ): array {
		$item = [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => $price, 'discount_amount' => 0 ];
		if ( $tier !== null ) {
			$item['price_tier'] = $tier;
		}
		return $item;
	}

	private function test_cap_only_owner(): void {
		$roles = Roles::get_role_definitions();

		assert( ! empty( $roles[ Roles::ROLE_OWNER ]['caps'][ Capabilities::EDIT_POS_PRICE ] ), 'Gagal: Super Admin (sb_owner) wajib memegang sb_edit_pos_price.' );
		foreach ( [ Roles::ROLE_ADMIN, Roles::ROLE_CASHIER, Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE, Roles::ROLE_EMPLOYEE ] as $role ) {
			assert( empty( $roles[ $role ]['caps'][ Capabilities::EDIT_POS_PRICE ] ), "Pelanggaran: peran {$role} tidak boleh memegang sb_edit_pos_price." );
		}
		echo "  [PASS] test_cap_only_owner\n";
	}

	private function test_master_price_accepted_for_cashier( $wpdb ): void {
		$overrides = PosFrontend::validateCheckoutPrices( $wpdb, [ $this->item( 50000 ) ], false );
		assert( $overrides === [], 'Gagal: harga master persis bukan override.' );
		echo "  [PASS] test_master_price_accepted_for_cashier\n";
	}

	private function test_tier_price_accepted_for_cashier( $wpdb ): void {
		// Kasir memilih tier grosir lewat pemilih tier — jalur sah, bukan override.
		$overrides = PosFrontend::validateCheckoutPrices( $wpdb, [ $this->item( 45000, 'wholesale' ) ], false );
		assert( $overrides === [], 'Gagal: harga sesuai tier terpilih bukan override.' );
		echo "  [PASS] test_tier_price_accepted_for_cashier\n";
	}

	private function test_legacy_payload_any_tier_accepted( $wpdb ): void {
		// Payload lama tanpa price_tier: harga yang cocok dengan salah
		// satu harga master tetap diterima untuk kasir.
		$overrides = PosFrontend::validateCheckoutPrices( $wpdb, [ $this->item( 40000, null ) ], false );
		assert( $overrides === [], 'Gagal: payload lama dengan harga salah satu tier bukan override.' );
		echo "  [PASS] test_legacy_payload_any_tier_accepted\n";
	}

	private function test_cashier_override_rejected( $wpdb ): void {
		$thrown = null;
		try {
			PosFrontend::validateCheckoutPrices( $wpdb, [ $this->item( 30000 ) ], false );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'Gagal: override harga oleh kasir harus ditolak server-side.' );
		assert( str_contains( $thrown->getMessage(), 'Super Admin' ), 'Gagal: pesan penolakan harus menyebut Super Admin.' );
		echo "  [PASS] test_cashier_override_rejected\n";
	}

	private function test_owner_override_accepted( $wpdb ): void {
		$overrides = PosFrontend::validateCheckoutPrices( $wpdb, [ $this->item( 30000 ) ], true );
		assert( count( $overrides ) === 1, 'Gagal: override Super Admin harus diterima dan dilaporkan.' );
		assert( $overrides[0]['master_price'] === 50000, 'Gagal: harga master rujukan harus 50000.' );
		assert( $overrides[0]['edited_price'] === 30000, 'Gagal: harga edit harus 30000.' );
		assert( $overrides[0]['product_id'] === 1, 'Gagal: product_id override salah.' );
		echo "  [PASS] test_owner_override_accepted\n";
	}

	private function test_owner_checkout_total_and_audit( $wpdb ): void {
		$items = [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 30000, 'price_tier' => 'retail', 'discount_amount' => 0 ] ];

		$overrides = PosFrontend::validateCheckoutPrices( $wpdb, $items, true );
		assert( count( $overrides ) === 1, 'Gagal: harus ada 1 override.' );

		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		$svc       = new SaleService( $wpdb, $numbering, $stock );

		$sale_id = $svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'discount_amount' => 5000,
			'items'           => $items,
		] );
		$svc->publish( $sale_id );
		$sale = $svc->find( $sale_id );

		// Total memakai harga edit: 2 × 30.000 − diskon dokumen 5.000.
		assert( (int) $sale['grand_total'] === 55000, 'Gagal: grand_total harus dihitung dari harga edit (55000), dapat ' . $sale['grand_total'] . '.' );
		$sale_items = $svc->getItems( $sale_id );
		assert( (int) $sale_items[0]['unit_price'] === 30000, 'Gagal: harga snapshot item harus harga edit 30000.' );

		PosFrontend::recordPriceOverrides( $wpdb, $sale_id, (string) $sale['doc_number'], $overrides );

		$found = null;
		foreach ( $wpdb->tables['wp_sb_audit_logs'] as $row ) {
			if ( ( $row['action'] ?? '' ) === 'price_override' && (string) ( $row['object_id'] ?? '' ) === (string) $sale_id ) {
				$found = $row;
			}
		}
		assert( $found !== null, 'Gagal: override harga harus tercatat di audit log.' );
		$old = json_decode( (string) $found['old_values'], true );
		$new = json_decode( (string) $found['new_values'], true );
		assert( (int) $old['unit_price'] === 50000, 'Gagal: audit old_values harus memuat harga master 50000.' );
		assert( (int) $new['unit_price'] === 30000, 'Gagal: audit new_values harus memuat harga edit 30000.' );
		assert( ( $new['doc_number'] ?? '' ) === $sale['doc_number'], 'Gagal: audit harus memuat nomor dokumen.' );
		echo "  [PASS] test_owner_checkout_total_and_audit\n";
	}

	private function test_override_with_discount_clamp_c14( $wpdb ): void {
		// Interaksi C-14: harga edit 30.000 × 1, diskon dokumen 50.000
		// harus tertahan di subtotal → total 0 dan status lunas.
		$items = [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 30000, 'price_tier' => 'retail', 'discount_amount' => 0 ] ];
		PosFrontend::validateCheckoutPrices( $wpdb, $items, true );

		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		$svc       = new SaleService( $wpdb, $numbering, $stock );

		$sale_id = $svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'discount_amount' => 50000,
			'items'           => $items,
		] );
		$svc->publish( $sale_id );
		$sale = $svc->find( $sale_id );

		assert( (int) $sale['grand_total'] === 0, 'Gagal: clamp C-14 harus menahan total di 0.' );
		assert( (int) $sale['discount_amount'] === 30000, 'Gagal: diskon tersimpan harus diskon efektif 30000.' );
		assert( $sale['status'] === 'lunas', 'Gagal: penjualan Rp0 hasil override + clamp harus langsung lunas.' );
		echo "  [PASS] test_override_with_discount_clamp_c14\n";
	}
}
