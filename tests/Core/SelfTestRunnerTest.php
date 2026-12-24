<?php
namespace SagaraBaja\Tests\Core;

use SagaraBaja\Core\Admin\SelfTestAdmin;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Frontend\SelfTestFrontend;
use SagaraBaja\Core\SelfTest\SelfTestRunner;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Inventory\Services\StockService;

/**
 * 0.17.63 — tombol Uji Otomatis (Owner/Admin saja): sekali klik
 * menjalankan alur nyata Marketing → Kasir → Ramdan memakai data
 * uji berlabel "UJI OTOMATIS" yang dibersihkan otomatis (rollback
 * per kelompok), hasil hijau/merah per fitur + ringkasan X/Y.
 * Tes ini membuktikan mesinnya lulus penuh, aman dijalankan
 * berulang, tidak menyentuh data asli, dan gerbang perannya benar.
 */
class SelfTestRunnerTest {

	public function run(): void {
		$this->setupData();
		$this->test_gate_owner_admin_only();
		$this->test_full_run_passes_and_cleans_up();
		$this->test_repeatable_and_real_data_untouched();
		$this->test_admin_page_renders_button_and_result();
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_logged_in'] = false;
	}

	private function loginCaps( array $caps, int $userId = 1 ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps'] = array_fill_keys( $caps, true );
		$GLOBALS['_mock_current_user_id'] = $userId;
	}

	private function roleCaps( string $role ): array {
		return array_keys( array_filter( Roles::get_role_definitions()[ $role ]['caps'] ) );
	}

	private function setupData(): void {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$GLOBALS['_mock_options'] = [];
		$GLOBALS['_mock_transients'] = [];
		$GLOBALS['_mock_filter_callbacks'] = [];
		// Data "asli" yang tidak boleh disentuh uji.
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GD-UTAMA', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [ 'id' => 1, 'code' => 'PLG-ASLI', 'name' => 'Pelanggan Asli', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'ASLI-1', 'name' => 'Barang Asli', 'base_unit_id' => 1, 'is_active' => 1,
			'cost_price' => 40000, 'sell_price_retail' => 50000, 'sell_price_wholesale' => 50000, 'sell_price_project' => 50000,
		] );
		( new StockService( $wpdb ) )->add_stock( 1, 1, 7.0, 'initial_stock', 'SEED/ASLI', 1, 40000, 'Stok asli' );
	}

	private function test_gate_owner_admin_only(): void {
		$defs = Roles::get_role_definitions();
		assert( ! empty( $defs[ Roles::ROLE_OWNER ]['caps'][ Capabilities::RUN_SELF_TEST ] ), 'Owner wajib memegang sb_run_self_test.' );
		assert( ! empty( $defs[ Roles::ROLE_ADMIN ]['caps'][ Capabilities::RUN_SELF_TEST ] ), 'Admin wajib memegang sb_run_self_test.' );
		foreach ( [ Roles::ROLE_CASHIER, Roles::ROLE_MARKETING, Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE, Roles::ROLE_EMPLOYEE, Roles::ROLE_DRIVER, Roles::ROLE_KENEK ] as $role ) {
			assert( empty( $defs[ $role ]['caps'][ Capabilities::RUN_SELF_TEST ] ), "{$role} tidak boleh menjalankan Uji Otomatis." );
		}
		// Jalan pintas navigasi hanya Owner/Admin; dashboard Admin
		// tetap fokus operasional harian.
		$this->loginCaps( $this->roleCaps( Roles::ROLE_ADMIN ), 5 );
		$keys = array_column( AppShell::nav_items(), 'key' );
		assert( in_array( 'uji-otomatis', $keys, true ), 'Nav Uji Otomatis tampil untuk Admin.' );
		$this->loginCaps( $this->roleCaps( Roles::ROLE_CASHIER ), 4 );
		$keys = array_column( DashboardFrontend::tiles_for_current_user(), 'key' );
		assert( ! in_array( 'uji-otomatis', $keys, true ), 'Nav Uji Otomatis tidak tampil untuk kasir.' );
		// Halaman menolak tanpa cap.
		$this->loginCaps( $this->roleCaps( Roles::ROLE_MARKETING ), 2 );
		$thrown = null;
		try { SelfTestAdmin::render_page(); } catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null, 'Halaman Uji Otomatis menolak Marketing.' );
		echo "  [PASS] test_self_test_gate_owner_admin_only\n";
	}

	private function test_full_run_passes_and_cleans_up(): void {
		global $wpdb;
		// Dijalankan sebagai Admin (bukan Owner): mesin tidak boleh
		// bergantung pada cap khusus Ramdan.
		$this->loginCaps( $this->roleCaps( Roles::ROLE_ADMIN ), 5 );
		$result = ( new SelfTestRunner( $wpdb ) )->run();

		$failed = array_values( array_filter( $result['checks'], static fn( $c ) => ! $c['ok'] ) );
		// 0.17.89: +1 pemeriksaan surat_jalan_terbit (SJ sesudah lunas).
		assert( $result['total'] === 14, 'Uji Otomatis harus 14 pemeriksaan, dapat ' . $result['total'] . '.' );
		assert( $result['passed'] === 14 && $failed === [], 'Semua pemeriksaan Uji Otomatis harus lulus. Gagal: ' . json_encode( $failed ) );
		$keys = array_column( $result['checks'], 'key' );
		foreach ( [ 'marketing_sale', 'surat_jalan', 'partial_rejected', 'kasir_lunas', 'surat_jalan_terbit', 'retur_tukar', 'target_bonus', 'laba_kasir', 'below_cost', 'stock_insufficient', 'po_ramdan', 'po_kasir_sementara', 'scan_qr', 'cleanup' ] as $key ) {
			assert( in_array( $key, $keys, true ), "Pemeriksaan {$key} hilang dari Uji Otomatis." );
		}
		assert( Transaction::depth( $wpdb ) === 0, 'Tidak boleh ada transaksi tertinggal sesudah Uji Otomatis.' );
		// Simulasi cap peran dilepas: hak Admin kembali utuh.
		assert( current_user_can( Capabilities::RUN_SELF_TEST ), 'Cap pengguna harus kembali sesudah simulasi peran Uji Otomatis.' );
		assert( empty( $GLOBALS['_mock_filter_callbacks']['user_has_cap'] ?? [] ), 'Filter user_has_cap simulasi harus dilepas sesudah uji.' );
		// Jejak audit permanen tercatat.
		$audit = array_filter( (array) ( $wpdb->tables[ $wpdb->prefix . 'sb_audit_logs' ] ?? [] ),
			static fn( $r ) => ( $r['action'] ?? '' ) === 'self_test_run' );
		assert( count( $audit ) === 1, 'Audit self_test_run harus tercatat sekali.' );
		echo "  [PASS] test_self_test_full_run_passes_and_cleans_up\n";
	}

	private function test_repeatable_and_real_data_untouched(): void {
		global $wpdb;
		$this->loginCaps( $this->roleCaps( Roles::ROLE_OWNER ), 3 );
		$second = ( new SelfTestRunner( $wpdb ) )->run();
		assert( $second['passed'] === $second['total'], 'Uji Otomatis kedua (berulang) harus tetap lulus penuh. Gagal: ' . json_encode( array_values( array_filter( $second['checks'], static fn( $c ) => ! $c['ok'] ) ) ) );

		// Data asli utuh, data uji tidak tersisa di tabel mana pun.
		assert( (float) ( new StockService( $wpdb ) )->get_balance( 1, 1 ) === 7.0, 'Stok barang asli berubah oleh Uji Otomatis.' );
		foreach ( [ 'sb_products' => 'sku', 'sb_customers' => 'code', 'sb_suppliers' => 'code', 'sb_employees' => 'employee_code' ] as $table => $column ) {
			$leftovers = array_filter( (array) ( $wpdb->tables[ $wpdb->prefix . $table ] ?? [] ),
				static fn( $r ) => str_contains( (string) ( $r[ $column ] ?? '' ), 'UJI-' ) );
			assert( $leftovers === [], "Data uji tersisa di {$table}: " . json_encode( $leftovers ) );
		}
		foreach ( [ 'sb_sales', 'sb_purchase_orders', 'sb_sale_returns', 'sb_delivery_notes', 'sb_payments', 'sb_attendances', 'sb_sales_targets' ] as $table ) {
			assert( count( (array) ( $wpdb->tables[ $wpdb->prefix . $table ] ?? [] ) ) === 0, "Dokumen uji tersisa di {$table} sesudah pembersihan." );
		}
		$real = array_filter( (array) $wpdb->tables[ $wpdb->prefix . 'sb_products' ],
			static fn( $r ) => ( $r['sku'] ?? '' ) === 'ASLI-1' );
		assert( count( $real ) === 1, 'Barang asli hilang.' );
		echo "  [PASS] test_self_test_repeatable_real_data_untouched\n";
	}

	private function test_admin_page_renders_button_and_result(): void {
		$this->loginCaps( $this->roleCaps( Roles::ROLE_ADMIN ), 5 );
		set_transient( 'sb_self_test_result_5', [
			'run_label' => 'uji-label', 'started_at' => '2026-12-22 13:00:00', 'finished_at' => '2026-12-22 13:00:02',
			'duration_ms' => 2000, 'passed' => 12, 'total' => 13,
			'checks' => [
				[ 'key' => 'a', 'label' => 'Fitur lulus', 'ok' => true, 'detail' => 'Berhasil.', 'duration_ms' => 100 ],
				[ 'key' => 'b', 'label' => 'Fitur gagal', 'ok' => false, 'detail' => 'Rusak.', 'duration_ms' => 200 ],
			],
		], 3600 );
		ob_start();
		SelfTestAdmin::render_page();
		$html = (string) ob_get_clean();
		assert( str_contains( $html, 'Jalankan Uji Otomatis' ), 'Tombol Jalankan Uji Otomatis harus tampil.' );
		assert( str_contains( $html, 'Hasil: 12/13 lulus' ), 'Ringkasan X/Y lulus harus tampil.' );
		assert( str_contains( $html, '🟢' ) && str_contains( $html, '🔴' ), 'Hasil hijau/merah per fitur harus tampil.' );
		assert( str_contains( $html, 'sb_run_self_test' ), 'Form harus mengirim action sb_run_self_test.' );
		// Halaman depan /uji-otomatis/ (permukaan utama Admin yang
		// terkunci dari wp-admin) memakai isi yang sama.
		$front = SelfTestFrontend::render_fragment( [] );
		assert( str_contains( $front, 'Jalankan Uji Otomatis' ) && str_contains( $front, 'Hasil: 12/13 lulus' ), 'Halaman depan Uji Otomatis harus menampilkan tombol + hasil untuk Admin.' );
		$this->loginCaps( $this->roleCaps( Roles::ROLE_MARKETING ), 2 );
		$denied = SelfTestFrontend::render_fragment( [] );
		assert( str_contains( $denied, 'Akses Ditolak' ) && ! str_contains( $denied, 'Jalankan Uji Otomatis' ), 'Halaman depan Uji Otomatis menolak Marketing.' );
		echo "  [PASS] test_self_test_admin_page_renders\n";
	}
}
