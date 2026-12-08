<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * 0.17.13 — Perbaikan T3 + K4 audit logika backend 8 Des 2026.
 *
 * T3: jalur wp-admin disamakan dengan POS — menerbitkan penjualan
 * wajib shift terbuka milik penerbit (gerbang di SaleService::publish),
 * harga divalidasi ke harga master (override hanya sb_edit_pos_price).
 * Atribusi kasir + tanggal dipaksa di handler admin (user login +
 * hari ini; koreksi hanya Owner).
 *
 * K4: (a) menetapkan pelanggan Mitra / mengubah persen diskonnya
 * butuh capability sb_manage_special_customers (Owner/Admin);
 * (b) kasir hanya void penjualannya sendiri; (c) keputusan user:
 * diskon kasir TANPA batas, tapi setiap penjualan terbit berdiskon
 * kasir > 0 tercatat di audit log (sale_discount).
 */
class OtorisasiT3K4Test {
	private SaleService $svc;
	private ShiftService $shifts;
	private StockService $stock;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
			'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 2, 'code' => 'PLG-0002', 'name' => 'Mitra Uji',
			'phone' => '081200000002', 'address' => 'Jl. Mitra No. 2', 'is_active' => 1,
			'is_special' => 1, 'discount_pct' => 10,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm',
			'base_unit_id' => 1, 'cost_price' => 40000, 'status' => 'active',
			'sell_price_retail' => 50000, 'sell_price_wholesale' => 45000, 'sell_price_project' => 40000,
		] );

		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$numbering    = new NumberingService( $wpdb );
		$this->stock  = new StockService( $wpdb );
		$journal      = new JournalService( $wpdb, $numbering );
		$this->shifts = new ShiftService( $wpdb );
		$this->svc    = new SaleService( $wpdb, $numbering, $this->stock, $journal, $this->shifts );

		$this->stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/001', 1, 40000, 'Stok Awal Testing' );

		$this->test_t3_publish_tanpa_shift_ditolak();
		$this->test_t3_publish_dengan_shift_terbuka();
		$this->test_t3_publish_shift_exempt_owner();
		$this->test_t3_harga_override_tanpa_cap_ditolak();
		$this->test_k4_pelanggan_mitra_butuh_cap();
		$this->test_k4_void_milik_kasir_lain_ditolak();
		$this->test_k4_diskon_kasir_tercatat_audit();
		$this->test_k4_tanpa_diskon_kasir_tidak_ada_entri_audit();
		$this->test_k4_capability_di_peran();
	}

	private function draft( int $cashier = 7, int $discount = 0, int $customer_id = 1, int $unit_price = 50000 ): int {
		return $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => $cashier,
			'customer_id'     => $customer_id,
			'discount_amount' => $discount,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => $unit_price, 'discount_amount' => 0 ],
			],
		] );
	}

	private function audit_rows( string $action ): array {
		global $wpdb;
		return array_values( array_filter(
			$wpdb->tables[ $wpdb->prefix . 'sb_audit_logs' ] ?? [],
			static fn ( $r ) => ( $r['action'] ?? '' ) === $action
		) );
	}

	// ── T3 ────────────────────────────────────────────────────────────────

	private function test_t3_publish_tanpa_shift_ditolak(): void {
		$id = $this->draft( 7 );
		$thrown = null;
		try {
			$this->svc->publish( $id, [ 'require_shift' => true, 'actor_user_id' => 7 ] );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T3: publish tanpa shift terbuka harus ditolak' );
		assert( str_contains( $thrown->getMessage(), 'shift' ), 'T3: pesan menyebut shift' );
		assert( $this->svc->find( $id )['status'] === 'draft', 'T3: dokumen tetap draft sesudah ditolak' );
	}

	private function test_t3_publish_dengan_shift_terbuka(): void {
		$shift_id = $this->shifts->open( 7, 1, 0 );
		$id = $this->draft( 7 );
		$this->svc->publish( $id, [ 'require_shift' => true, 'actor_user_id' => 7 ] );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'terbit', 'T3: publish dengan shift terbuka berhasil' );
		assert( (int) $sale['shift_id'] === $shift_id, 'T3: shift_id dokumen = shift penerbit' );
		assert( (int) $sale['cashier_user_id'] === 7, 'T3: atribusi kasir = penerbit' );
		$this->shifts->close( $shift_id, 0, '', 7 ); // 0.17.18: hanya pemilik shift yang menutup
	}

	private function test_t3_publish_shift_exempt_owner(): void {
		$id = $this->draft( 9 );
		$this->svc->publish( $id, [ 'require_shift' => true, 'actor_user_id' => 9, 'shift_exempt' => true ] );
		assert( $this->svc->find( $id )['status'] === 'terbit', 'T3: Owner (shift_exempt) boleh menerbitkan tanpa shift' );
	}

	private function test_t3_harga_override_tanpa_cap_ditolak(): void {
		$items = [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 30000 ] ];
		$thrown = null;
		try {
			$this->svc->validateItemPrices( $items, false );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T3: harga di bawah master tanpa cap ditolak' );

		$overrides = $this->svc->validateItemPrices( $items, true );
		assert( count( $overrides ) === 1 && $overrides[0]['master_price'] === 50000, 'T3: dengan cap, override dikembalikan untuk audit' );

		$ok = $this->svc->validateItemPrices( [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 50000 ] ], false );
		assert( $ok === [], 'T3: harga master bukan override' );
	}

	// ── K4 ────────────────────────────────────────────────────────────────

	private function test_k4_pelanggan_mitra_butuh_cap(): void {
		// Buat baru langsung Mitra 100% tanpa cap → ditolak.
		$thrown = null;
		try {
			CustomerRepository::assertSpecialChangeAllowed( null, 1, 100.0, false );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'K4: buat pelanggan Mitra tanpa cap ditolak' );

		// Ubah persen Mitra yang ada tanpa cap → ditolak.
		$current = [ 'is_special' => 1, 'discount_pct' => 10 ];
		$thrown = null;
		try {
			CustomerRepository::assertSpecialChangeAllowed( $current, 1, 100.0, false );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'K4: ubah persen Mitra tanpa cap ditolak' );

		// Pindah Biasa → Mitra tanpa cap → ditolak.
		$thrown = null;
		try {
			CustomerRepository::assertSpecialChangeAllowed( [ 'is_special' => 0, 'discount_pct' => 0 ], 1, 0.0, false );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'K4: pindah ke Mitra tanpa cap ditolak' );

		// Edit data dasar Mitra dengan nilai sama → boleh (kasir).
		CustomerRepository::assertSpecialChangeAllowed( $current, 1, 10.0, false );
		// Pelanggan biasa baru → boleh (kasir).
		CustomerRepository::assertSpecialChangeAllowed( null, 0, 0.0, false );
		// Dengan cap → semua boleh.
		CustomerRepository::assertSpecialChangeAllowed( null, 1, 100.0, true );
		assert( true, 'K4: jalur yang diizinkan tidak melempar' );
	}

	private function test_k4_void_milik_kasir_lain_ditolak(): void {
		$id = $this->draft( 7 );
		$this->svc->publish( $id );

		$thrown = null;
		try {
			$this->svc->void( $id, 'Salah input', 8 );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'K4: void penjualan kasir lain ditolak' );
		assert( $this->svc->find( $id )['status'] === 'terbit', 'K4: dokumen tidak berubah sesudah void ditolak' );

		// Pemiliknya sendiri bisa.
		$this->svc->void( $id, 'Salah input', 7 );
		assert( $this->svc->find( $id )['status'] === 'batal', 'K4: void penjualan sendiri berhasil' );

		// Pemegang sb_void_transaction (can_void_others) bisa void milik orang lain.
		$id2 = $this->draft( 7 );
		$this->svc->publish( $id2 );
		$this->svc->void( $id2, 'Koreksi admin', 8, true );
		assert( $this->svc->find( $id2 )['status'] === 'batal', 'K4: Owner/Admin void milik kasir lain berhasil' );
	}

	private function test_k4_diskon_kasir_tercatat_audit(): void {
		$before = count( $this->audit_rows( 'sale_discount' ) );
		// Subtotal 100.000, diskon kasir 50.000, pelanggan Mitra 10%
		// (komponen Mitra = 10.000 dari subtotal, di atas diskon kasir).
		$id = $this->draft( 7, 50000, 2 );
		$this->svc->publish( $id );

		$rows = $this->audit_rows( 'sale_discount' );
		assert( count( $rows ) === $before + 1, 'K4: penjualan berdiskon kasir menghasilkan 1 entri audit' );
		$values = json_decode( (string) $rows[ count( $rows ) - 1 ]['new_values'], true );
		$sale   = $this->svc->find( $id );
		assert( $values['doc_number'] === $sale['doc_number'], 'K4: audit memuat nomor dokumen' );
		assert( (int) $values['cashier_user_id'] === 7, 'K4: audit memuat kasir' );
		assert( (int) $values['subtotal'] === 100000, 'K4: audit memuat subtotal' );
		assert( (int) $values['cashier_discount_amount'] === 50000, 'K4: audit memuat nominal diskon kasir' );
		assert( (float) $values['cashier_discount_pct'] === 50.0, 'K4: audit memuat persen diskon kasir' );
		assert( (int) $values['special_discount_amount'] === 10000, 'K4: komponen Mitra terpisah di audit' );
		assert( (int) $values['grand_total'] === 40000, 'K4: audit memuat grand total' );
	}

	private function test_k4_tanpa_diskon_kasir_tidak_ada_entri_audit(): void {
		$before = count( $this->audit_rows( 'sale_discount' ) );

		// Tanpa diskon sama sekali.
		$id = $this->draft( 7, 0, 1 );
		$this->svc->publish( $id );
		// Hanya diskon Mitra (diskon kasir 0).
		$id2 = $this->draft( 7, 0, 2 );
		$this->svc->publish( $id2 );

		assert( count( $this->audit_rows( 'sale_discount' ) ) === $before, 'K4: tanpa diskon kasir tidak ada entri audit diskon' );
	}

	private function test_k4_capability_di_peran(): void {
		$defs = Roles::get_role_definitions();
		assert( ! empty( $defs[ Roles::ROLE_ADMIN ]['caps'][ Capabilities::MANAGE_SPECIAL_CUSTOMERS ] ), 'K4: Admin memegang sb_manage_special_customers' );
		assert( empty( $defs[ Roles::ROLE_CASHIER ]['caps'][ Capabilities::MANAGE_SPECIAL_CUSTOMERS ] ), 'K4: Kasir TIDAK memegang sb_manage_special_customers' );
		assert( in_array( Capabilities::MANAGE_SPECIAL_CUSTOMERS, Roles::get_all_capabilities(), true ), 'K4: Owner/WP-admin menerima cap lewat daftar semua capability' );
	}
}
