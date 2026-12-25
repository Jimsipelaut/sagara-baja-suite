<?php
namespace SagaraBaja\Tests\Core;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Auth\UserRolesAdmin;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Frontend\AppCanvas;
use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Frontend\RoleExperience;
use SagaraBaja\Core\Plugin;
use SagaraBaja\Core\SurfaceCatalog;
use SagaraBaja\Core\SurfaceRegistry;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Hr\Admin\PositionsAdmin;
use SagaraBaja\Modules\Hr\Services\EmployeeAccountProvisioning;
use SagaraBaja\Modules\Inventory\Services\CsvImportService;
use SagaraBaja\Modules\Sales\Services\SalesTargetService;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * Audit kelompok B (sisa temuan, 25 Des 2026): split plugin,
 * Core sendiri, PageManager, administrator/finance legacy,
 * ringkasan shift meja kasir, impor CSV + jurnal, target bulan
 * lunas, banner skema/versi, SyncEngine scan/POS, no-cache sisipan.
 */
class AuditPlatformBTest {
	public function run(): void {
		$this->test_split_declarations();
		$this->test_core_alone_no_tiles_placeholder();
		$this->test_page_manager_foreign_and_restore();
		$this->test_administrator_and_finance_limits();
		$this->test_shift_summary_meja_kasir_null();
		$this->test_csv_import_journal_and_unknown_warehouse();
		$this->test_target_paid_month_zero_and_dual_role();
		$this->test_schema_banner_and_version_mismatch();
		$this->test_sync_enqueue_and_embedded_no_cache();
		SurfaceRegistry::reset_for_tests();
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_logged_in'] = false;
		unset( $GLOBALS['_mock_current_roles'] );
		echo "  [PASS] AuditPlatformBTest\n";
	}

	private function plugin_source( string $role ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugins/sagara-baja-' . $role . '/sagara-baja-' . $role . '.php' );
	}

	private function test_split_declarations(): void {
		assert( str_contains( $this->plugin_source( 'marketing' ), "'pos_frontend'" ), 'Marketing wajib mendeklarasikan pos_frontend (jualan tidak mati saat Owner+Admin nonaktif).' );
		assert( str_contains( $this->plugin_source( 'kasir' ), "'pos_frontend'" ), 'Kasir wajib mendeklarasikan pos_frontend (shift).' );
		foreach ( [ 'owner', 'admin', 'kasir' ] as $role ) {
			assert( str_contains( $this->plugin_source( $role ), "'cashier_workspace_frontend'" ), "Plugin {$role} wajib mendeklarasikan meja kasir." );
		}
		// Payroll + settings hanya Owner.
		assert( str_contains( $this->plugin_source( 'owner' ), "'payroll_frontend'" ) && str_contains( $this->plugin_source( 'owner' ), "'settings_frontend'" ) );
		foreach ( [ 'admin', 'marketing', 'kasir', 'karyawan' ] as $role ) {
			assert( ! str_contains( $this->plugin_source( $role ), "'payroll_frontend'" ), "Payroll bukan komponen {$role}." );
			assert( ! str_contains( $this->plugin_source( $role ), "'settings_frontend'" ), "Settings bukan komponen {$role}." );
		}
		echo "  [PASS] test_split_declarations_b\n";
	}

	private function test_core_alone_no_tiles_placeholder(): void {
		SurfaceRegistry::reset_for_tests();
		SurfaceRegistry::mark_finalized(); // Core aktif sendiri.
		$caps = array_values( array_filter(
			array_keys( Roles::get_role_definitions()[ Roles::ROLE_MARKETING ]['caps'] ),
			static fn( $c ) => str_starts_with( (string) $c, 'sb_' )
		) );
		$exp = RoleExperience::experience_for( [ Roles::ROLE_MARKETING ], $caps, null );
		assert( $exp['tiles'] === [], 'Core sendiri: tile tidak boleh menjanjikan permukaan belum terdaftar.' );
		$url = RoleExperience::landing_url_for( [ Roles::ROLE_MARKETING ], $caps, null, 'http://example.test/wp-admin/' );
		assert( $url === 'http://example.test/', 'Core sendiri: landing ke beranda, bukan dashboard mentah. Dapat: ' . $url );
		$tags = SurfaceCatalog::register_inactive_shortcodes();
		assert( in_array( 'sb_dashboard', $tags, true ) && in_array( 'sb_pos', $tags, true ), 'Shortcode belum aktif didaftarkan sebagai penjelasan.' );
		assert( str_contains( SurfaceCatalog::inactive_surface_message(), 'belum aktif' ) );
		SurfaceRegistry::reset_for_tests();
		echo "  [PASS] test_core_alone_no_tiles_placeholder\n";
	}

	private function test_page_manager_foreign_and_restore(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_posts'] = [
			701 => [ 'ID' => 701, 'post_title' => 'Dashboard Tema', 'post_name' => 'dashboard', 'post_content' => 'Halo dunia', 'post_status' => 'publish', 'post_type' => 'page' ],
		];
		$GLOBALS['_mock_options'] = [ 'sb_dashboard_page_id' => 701 ];
		$id = PageManager::ensure_page( 'dashboard', 'Dashboard', '[sb_dashboard]', 'sb_dashboard_page_id' );
		assert( $id !== 701, 'Halaman asing berslug sama tidak boleh diadopsi.' );
		assert( $GLOBALS['_mock_posts'][701]['post_title'] === 'Dashboard Tema', 'Judul halaman asing tidak boleh ditimpa.' );
		assert( $GLOBALS['_mock_posts'][ $id ]['post_content'] === '[sb_dashboard]' );

		// Draft aplikasi dipulihkan, trash aplikasi dipulihkan.
		$GLOBALS['_mock_posts'] = [
			702 => [ 'ID' => 702, 'post_title' => 'Dashboard', 'post_name' => 'dashboard', 'post_content' => '[sb_dashboard]', 'post_status' => 'draft', 'post_type' => 'page' ],
		];
		$GLOBALS['_mock_options'] = [];
		assert( PageManager::ensure_page( 'dashboard', 'Dashboard', '[sb_dashboard]', 'sb_dashboard_page_id' ) === 702 );
		assert( $GLOBALS['_mock_posts'][702]['post_status'] === 'publish', 'Draft aplikasi dipulihkan ke publish.' );
		$GLOBALS['_mock_posts'][702]['post_status'] = 'trash';
		assert( PageManager::ensure_page( 'dashboard', 'Dashboard', '[sb_dashboard]', 'sb_dashboard_page_id' ) === 702 );
		assert( $GLOBALS['_mock_posts'][702]['post_status'] === 'publish', 'Trash aplikasi dipulihkan, bukan diduplikasi.' );
		echo "  [PASS] test_page_manager_foreign_and_restore\n";
	}

	private function test_administrator_and_finance_limits(): void {
		$defs = Roles::get_role_definitions();
		foreach ( Roles::owner_only_capabilities() as $cap ) {
			assert( ! empty( $defs[ Roles::ROLE_OWNER ]['caps'][ $cap ] ), "Owner memegang {$cap}." );
		}
		assert( empty( $defs[ Roles::ROLE_FINANCE ]['caps'][ Capabilities::VIEW_STOCK_VALUE ] ), 'Finance legacy tanpa nilai stok/HPP.' );
		assert( empty( $defs[ Roles::ROLE_FINANCE ]['caps'][ Capabilities::VIEW_FINANCIAL_REPORTS ] ), 'Finance legacy tanpa laporan laba.' );
		assert( empty( $defs[ Roles::ROLE_FINANCE ]['caps'][ Capabilities::VIEW_PROFIT ] ), 'Finance legacy tanpa laba.' );

		// Administrator tidak bisa angkat diri / cabut Owner.
		$GLOBALS['_mock_current_roles'] = [ 'administrator' ];
		$GLOBALS['_mock_caps'] = [ Capabilities::MANAGE_SETTINGS => true ]; // cap lama tersimpan
		assert( UserRolesAdmin::actor_is_owner() === false, 'Administrator bukan Owner walau cap lama masih ada.' );
		$editable = UserRolesAdmin::editable_roles( [] );
		assert( ! isset( $editable['sb_owner'] ), 'sb_owner tidak ditawarkan ke administrator.' );
		assert( UserRolesAdmin::meta_cap_guard( [ 'edit_users' ], 'edit_user', [ 'administrator' ], [ 'sb_owner' ] ) === [ 'do_not_allow' ], 'Administrator tidak mengedit akun Owner.' );
		assert( UserRolesAdmin::meta_cap_guard( [ 'edit_users' ], 'delete_user', [ 'administrator' ], [ 'sb_owner', 'administrator' ] ) === [ 'do_not_allow' ], 'Administrator tidak menghapus akun Owner.' );
		assert( EmployeeAccountProvisioning::allowed_roles_for( [ 'administrator' ], Roles::assignable_role_keys() ) === [ 'sb_admin', 'sb_cashier', 'sb_marketing', 'sb_employee' ], 'Provisioning administrator tanpa sb_owner.' );
		unset( $GLOBALS['_mock_current_roles'] );

		// Jabatan kustom tanpa cap modal/target/payroll/settings/retur.
		$choices = PositionsAdmin::custom_cap_choices();
		foreach ( Roles::owner_only_capabilities() as $cap ) {
			assert( ! in_array( $cap, $choices, true ), "Jabatan kustom tidak boleh memilih {$cap}." );
		}
		echo "  [PASS] test_administrator_and_finance_limits\n";
	}

	private function test_shift_summary_meja_kasir_null(): void {
		global $wpdb;
		$wpdb->reset();
		$wpdb->insert( $wpdb->prefix . 'sb_cashier_shifts', [
			'id' => 5, 'cashier_user_id' => 9, 'warehouse_id' => 1, 'status' => 'closed',
			'opened_at' => '2026-12-25 08:00:00', 'closed_at' => '2026-12-25 16:00:00',
			'opening_cash' => 100000, 'closing_cash' => 0,
		] );
		// Penjualan ber-shift ini: tunai 50rb (terhitung jalur lama).
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [ 'id' => 1, 'status' => 'lunas', 'shift_id' => 5, 'grand_total' => 50000 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_payments', [ 'id' => 1, 'sale_id' => 1, 'method' => 'tunai', 'amount' => 50000, 'created_by' => 9, 'payment_date' => '2026-12-25 09:00:00' ] );
		// Meja kasir shift_id null diterima kasir 9 di jendela: +70rb.
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [ 'id' => 2, 'status' => 'lunas', 'shift_id' => null, 'grand_total' => 70000 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_payments', [ 'id' => 2, 'sale_id' => 2, 'method' => 'tunai', 'amount' => 70000, 'created_by' => 9, 'payment_date' => '2026-12-25 10:00:00' ] );
		// Di luar jendela / kasir lain / transfer: tidak terhitung.
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [ 'id' => 3, 'status' => 'lunas', 'shift_id' => null, 'grand_total' => 999000 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_payments', [ 'id' => 3, 'sale_id' => 3, 'method' => 'tunai', 'amount' => 111000, 'created_by' => 9, 'payment_date' => '2026-12-25 17:00:00' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_payments', [ 'id' => 4, 'sale_id' => 3, 'method' => 'tunai', 'amount' => 222000, 'created_by' => 8, 'payment_date' => '2026-12-25 10:00:00' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_payments', [ 'id' => 5, 'sale_id' => 3, 'method' => 'transfer', 'amount' => 333000, 'created_by' => 9, 'payment_date' => '2026-12-25 10:00:00' ] );
		// Refund tunai retur meja kasir oleh kasir 9 di jendela: -10rb.
		$wpdb->insert( $wpdb->prefix . 'sb_sale_returns', [
			'id' => 1, 'sale_id' => 2, 'status' => 'selesai', 'refund_method' => 'tunai',
			'refund_cash_amount' => 10000, 'created_by' => 9, 'created_at' => '2026-12-25 11:00:00',
		] );
		$summary = ( new ShiftService( $wpdb ) )->summary( 5, 210000 );
		assert( $summary['cash_sales'] === 120000, 'Tunai shift + meja kasir null = 120rb, tanpa dobel. Dapat: ' . $summary['cash_sales'] );
		assert( $summary['cash_refunds'] === 10000, 'Refund meja kasir terhitung.' );
		assert( $summary['expected_cash'] === 210000 && $summary['difference'] === 0, 'Kas seharusnya 100+120-10=210rb.' );
		echo "  [PASS] test_shift_summary_meja_kasir_null\n";
	}

	private function test_csv_import_journal_and_unknown_warehouse(): void {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'btg', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GD-UTAMA', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$result = ( new CsvImportService() )->import_rows( [
			[ 'sku' => 'IMP-B1', 'name' => 'Barang B', 'unit' => 'btg', 'cost_price' => 10000, 'sell_price_retail' => 15000, 'initial_stock' => 4, 'warehouse_code' => 'GD-UTAMA' ],
			[ 'sku' => 'IMP-B2', 'name' => 'Barang Typo Gudang', 'unit' => 'btg', 'cost_price' => 10000, 'sell_price_retail' => 15000, 'initial_stock' => 4, 'warehouse_code' => 'GD-TYPO' ],
		] );
		assert( $result['imported'] === 1 && count( $result['errors'] ) === 1, 'Baris gudang tak dikenal dilewati.' );
		assert( str_contains( $result['errors'][0], 'GD-TYPO' ) && str_contains( $result['errors'][0], 'tidak dikenal' ) );
		$warehouses = array_column( $wpdb->tables[ $wpdb->prefix . 'sb_warehouses' ], 'code' );
		assert( ! in_array( 'GD-TYPO', $warehouses, true ), 'Gudang typo tidak dibuat diam-diam.' );
		// Jurnal seimbang 1104 debit 40rb / 3101 kredit 40rb.
		$accounts = [];
		foreach ( $wpdb->tables[ $wpdb->prefix . 'sb_accounts' ] as $acc ) {
			$accounts[ (int) $acc['id'] ] = (string) $acc['code'];
		}
		$debit = $credit = 0;
		$codes = [];
		foreach ( $wpdb->tables[ $wpdb->prefix . 'sb_journal_lines' ] as $line ) {
			$debit += (int) $line['debit'];
			$credit += (int) $line['credit'];
			$codes[ $accounts[ (int) $line['account_id'] ] ?? '?' ] = [ (int) $line['debit'], (int) $line['credit'] ];
		}
		assert( $debit === 40000 && $credit === 40000, "Jurnal stok awal seimbang 40rb. D={$debit} C={$credit}" );
		assert( ( $codes['1104'] ?? null ) === [ 40000, 0 ] && ( $codes['3101'] ?? null ) === [ 0, 40000 ], 'Dr 1104 / Cr 3101.' );
		echo "  [PASS] test_csv_import_journal_and_unknown_warehouse\n";
	}

	private function test_target_paid_month_zero_and_dual_role(): void {
		global $wpdb;
		$wpdb->reset();
		// Nota Nov, lunas Des: capaian Desember, bukan November.
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [
			'id' => 1, 'status' => 'lunas', 'created_by' => 4, 'cashier_user_id' => 4,
			'sale_date' => '2026-11-30', 'grand_total' => 200000,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_payments', [
			'id' => 1, 'sale_id' => 1, 'method' => 'tunai', 'amount' => 200000,
			'created_by' => 9, 'payment_date' => '2026-12-02 10:00:00',
		] );
		$svc = new SalesTargetService( $wpdb );
		assert( $svc->achieved( 4, '2026-11' ) === 0, 'Bulan nota bukan capaian.' );
		assert( $svc->achieved( 4, '2026-12' ) === 200000, 'Bulan lunas adalah capaian.' );
		// Target Rp0: belum diatur, tanpa bonus/percent aneh.
		$progress = $svc->setTarget( 4, '2026-12', 0, 50.0, 1 );
		assert( $progress['target'] === 0 && $progress['percent'] === 0.0 && $progress['bonus_due'] === 0 && $progress['exceeded'] === false, 'Target Rp0 wajar: tanpa bonus.' );
		// Marketing merangkap kasir tetap lihat Target Saya.
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_current_user_id'] = 4;
		$GLOBALS['_mock_current_roles'] = [ 'sb_marketing', 'sb_cashier' ];
		$GLOBALS['_mock_caps'] = [ Capabilities::CREATE_SALES => true, Capabilities::PROCESS_SALE => true ];
		$html = DashboardFrontend::render_sales_target_section( '2026-12' );
		assert( str_contains( $html, 'Target Saya' ), 'Marketing merangkap kasir melihat Target Saya.' );
		unset( $GLOBALS['_mock_current_roles'] );
		echo "  [PASS] test_target_paid_month_zero_and_dual_role\n";
	}

	private function test_schema_banner_and_version_mismatch(): void {
		$instruction = Plugin::schema_fix_instruction();
		$pos_role = strpos( $instruction, 'nonaktifkan semua plugin peran' );
		$pos_core_off = strpos( $instruction, 'nonaktifkan Sagara Baja Core' );
		$pos_core_on = strpos( $instruction, 'aktifkan Sagara Baja Core' );
		$pos_role_on = strpos( $instruction, 'aktifkan lagi plugin peran' );
		assert( $pos_role !== false && $pos_role < $pos_core_off && $pos_core_off < $pos_core_on && $pos_core_on < $pos_role_on, 'Urutan banner: peran off -> Core off -> Core on -> peran on.' );
		assert( Plugin::mismatched_role_versions( [ 'sagara-baja-owner' => SB_VERSION, 'sagara-baja-kasir' => '0.17.90' ] ) === [ 'sagara-baja-kasir' => '0.17.90' ], 'Beda versi antar-plugin terdeteksi.' );
		// Banner frontend hanya Owner.
		global $wpdb;
		$wpdb->reset(); // pelacak migrasi kosong = ada yang tertunda
		$GLOBALS['_mock_caps'] = [ Capabilities::MANAGE_SALES_TARGET => true ];
		ob_start();
		Plugin::schema_guard_frontend_notice();
		$html = (string) ob_get_clean();
		assert( str_contains( $html, 'skema database tertinggal' ), 'Owner melihat banner skema di frontend.' );
		$GLOBALS['_mock_caps'] = [ Capabilities::PROCESS_SALE => true ];
		ob_start();
		Plugin::schema_guard_frontend_notice();
		assert( (string) ob_get_clean() === '', 'Kasir tidak melihat banner skema frontend.' );
		echo "  [PASS] test_schema_banner_and_version_mismatch\n";
	}

	private function test_sync_enqueue_and_embedded_no_cache(): void {
		$root = dirname( __DIR__, 2 );
		assert( str_contains( (string) file_get_contents( $root . '/modules/attendance/Frontend/ScanFrontend.php' ), 'SyncEngine::enqueue()' ), 'Scan enqueue SyncEngine.' );
		assert( str_contains( (string) file_get_contents( $root . '/modules/sales/Frontend/PosFrontend.php' ), 'SyncEngine::enqueue()' ), 'POS enqueue SyncEngine.' );
		$embedded = (object) [ 'post_name' => 'promo', 'post_type' => 'post', 'post_content' => 'Promo [sb_dashboard] hari ini' ];
		assert( AppCanvas::should_no_cache( $embedded ) === true, 'Sisipan shortcode di pos publik wajib no-cache.' );
		$public = (object) [ 'post_name' => 'promo', 'post_type' => 'post', 'post_content' => 'Promo biasa' ];
		assert( AppCanvas::should_no_cache( $public ) === false, 'Halaman publik biasa tetap boleh cache.' );
		echo "  [PASS] test_sync_enqueue_and_embedded_no_cache\n";
	}
}
