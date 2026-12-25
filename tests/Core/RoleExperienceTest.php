<?php
namespace SagaraBaja\Tests\Core;

use SagaraBaja\Core\Admin\AdminMenu;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Frontend\RoleExperience;
use SagaraBaja\Core\SurfaceRegistry;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Inventory\Admin\InventoryAdmin;

/**
 * Matriks tampilan sederhana per role (0.17.73): dashboard, nav,
 * menu wp-admin, landing, multi-role, dan plugin role nonaktif.
 */
class RoleExperienceTest {

	private const ALL_PLUGINS = [
		'sagara-baja-owner',
		'sagara-baja-admin',
		'sagara-baja-marketing',
		'sagara-baja-kasir',
		'sagara-baja-karyawan',
	];

	public function run(): void {
		$this->test_each_role_has_distinct_simple_dashboard();
		$this->test_nav_follows_role_tiles();
		$this->test_multi_role_merges_without_duplicates();
		$this->test_inactive_role_plugin_hides_tiles_and_menus();
		$this->test_landing_per_role();
		$this->test_admin_menu_matrix_and_prune();
		$this->test_uat_b2_menus_visible_per_capability();
		$this->test_dashboard_render_and_homepage_unchanged();
		SurfaceRegistry::reset_for_tests();
		$GLOBALS['_mock_current_roles'] = [];
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_logged_in'] = false;
	}

	/** @return string[] */
	private function caps_for( string $wp_role ): array {
		return array_keys( array_filter( Roles::get_role_definitions()[ $wp_role ]['caps'] ) );
	}

	/** @return array<string,mixed> */
	private function experience( string $wp_role, ?array $plugins = null ): array {
		return RoleExperience::experience_for(
			[ $wp_role ],
			$this->caps_for( $wp_role ),
			$plugins ?? self::ALL_PLUGINS
		);
	}

	/** @return string[] */
	private function tile_keys( array $experience ): array {
		return array_column( $experience['tiles'], 'key' );
	}

	private function test_each_role_has_distinct_simple_dashboard(): void {
		$owner = $this->experience( Roles::ROLE_OWNER );
		assert( $owner['title'] === 'Ringkasan Owner' );
		assert( $this->tile_keys( $owner ) === [ 'persetujuan-po', 'persetujuan-kasbon', 'retur', 'laporan', 'target-marketing', 'penggajian', 'kendaraan', 'opname', 'peta-alur', 'pengaturan', 'audit-log' ], 'Tile Owner harus fokus persetujuan/laporan/target/penggajian/pengaturan/audit. Dapat: ' . implode( ',', $this->tile_keys( $owner ) ) );

		$admin = $this->experience( Roles::ROLE_ADMIN );
		assert( $admin['title'] === 'Operasional Admin' );
		assert( $this->tile_keys( $admin ) === [ 'karyawan', 'absensi-admin', 'stok', 'opname', 'kendaraan', 'pembelian', 'bayar-supplier', 'kas-jurnal', 'penjualan', 'retur', 'peta-alur' ], 'Tile Admin harus operasional harian. Dapat: ' . implode( ',', $this->tile_keys( $admin ) ) );
		assert( ! in_array( 'pengaturan', $this->tile_keys( $admin ), true ) );
		assert( ! in_array( 'penggajian', $this->tile_keys( $admin ), true ) );

		$marketing = $this->experience( Roles::ROLE_MARKETING );
		assert( $marketing['title'] === 'Ruang Marketing' );
		assert( $this->tile_keys( $marketing ) === [ 'buat-po', 'pembelian', 'pos', 'penjualan', 'retur', 'stok', 'pelanggan', 'target-saya', 'scan' ], 'Tile Marketing harus PO/penjualan/stok/pelanggan/target/absensi. Dapat: ' . implode( ',', $this->tile_keys( $marketing ) ) );
		$marketing_labels = array_column( $marketing['tiles'], 'label' );
		assert( in_array( 'PO Saya', $marketing_labels, true ) && in_array( 'Buat Penjualan', $marketing_labels, true ) && in_array( 'Target Saya', $marketing_labels, true ) );

		$kasir = $this->experience( Roles::ROLE_CASHIER );
		assert( $kasir['title'] === 'Meja Kasir' );
		// 0.17.89: kasir tidak lagi memakai POS/shift — meja kasir dulu.
		assert( $this->tile_keys( $kasir ) === [ 'meja-kasir', 'terima-uang', 'retur', 'penjualan', 'laba', 'persetujuan-sementara', 'scan-qr', 'scan' ], 'Tile Kasir harus Meja Kasir dulu. Dapat: ' . implode( ',', $this->tile_keys( $kasir ) ) );
		assert( $kasir['tiles'][0]['primary'] === true, 'POS wajib aksi utama Kasir.' );

		$karyawan = RoleExperience::experience_for(
			[ Roles::ROLE_EMPLOYEE ],
			$this->caps_for( Roles::ROLE_EMPLOYEE ),
			self::ALL_PLUGINS,
			'Driver'
		);
		assert( $karyawan['title'] === 'Ruang Karyawan' );
		assert( $this->tile_keys( $karyawan ) === [ 'scan', 'riwayat-izin', 'profil-saya' ], 'Karyawan biasa hanya absensi/riwayat/profil; kasbon-lembur dan pengiriman tanpa capability tidak boleh tampil. Dapat: ' . implode( ',', $this->tile_keys( $karyawan ) ) );
		assert( $karyawan['tiles'][0]['primary'] === true, 'Absensi wajib aksi utama Karyawan.' );
		assert( in_array( 'Driver', $karyawan['role_labels'], true ), 'Jabatan Driver tampil sebagai identitas Karyawan.' );

		$titles = [ $owner['title'], $admin['title'], $marketing['title'], $kasir['title'], $karyawan['title'] ];
		$accents = [ $owner['accent'], $admin['accent'], $marketing['accent'], $kasir['accent'], $karyawan['accent'] ];
		assert( count( array_unique( $titles ) ) === 5, 'Judul dashboard tiap role harus berbeda.' );
		assert( count( array_unique( $accents ) ) === 5, 'Warna aksen tiap role harus berbeda.' );
		echo "  [PASS] test_each_role_has_distinct_simple_dashboard\n";
	}

	private function test_nav_follows_role_tiles(): void {
		$marketing_nav = array_column( RoleExperience::nav_items_for( $this->experience( Roles::ROLE_MARKETING ) ), 'key' );
		assert( $marketing_nav === [ 'dashboard', 'buat-po', 'pembelian', 'pos', 'penjualan', 'retur', 'stok', 'pelanggan', 'target-saya', 'scan', 'katalog' ], 'Nav Marketing tidak boleh memuat modul Admin/Owner. Dapat: ' . implode( ',', $marketing_nav ) );

		$karyawan_nav = array_column( RoleExperience::nav_items_for( $this->experience( Roles::ROLE_EMPLOYEE ) ), 'key' );
		assert( $karyawan_nav === [ 'dashboard', 'scan', 'riwayat-izin', 'profil-saya' ], 'Nav Karyawan harus sederhana. Dapat: ' . implode( ',', $karyawan_nav ) );

		$owner_nav = array_column( RoleExperience::nav_items_for( $this->experience( Roles::ROLE_OWNER ) ), 'key' );
		foreach ( [ 'katalog', 'pembukuan', 'uji-otomatis', 'peta-alur' ] as $secondary ) {
			assert( in_array( $secondary, $owner_nav, true ), "Nav Owner tetap punya jalan pintas {$secondary}." );
		}
		echo "  [PASS] test_nav_follows_role_tiles\n";
	}

	private function test_multi_role_merges_without_duplicates(): void {
		$caps = array_values( array_unique( array_merge(
			$this->caps_for( Roles::ROLE_MARKETING ),
			$this->caps_for( Roles::ROLE_ADMIN )
		) ) );
		$experience = RoleExperience::experience_for(
			[ Roles::ROLE_MARKETING, Roles::ROLE_ADMIN ],
			$caps,
			self::ALL_PLUGINS
		);
		$keys = $this->tile_keys( $experience );
		assert( $experience['primary_role'] === RoleExperience::ADMIN, 'Marketing + Admin memakai kerangka Admin.' );
		assert( count( $keys ) === count( array_unique( $keys ) ), 'Tile multi-role tidak boleh dobel.' );
		foreach ( [ 'karyawan', 'buat-po', 'target-saya', 'scan' ] as $key ) {
			assert( in_array( $key, $keys, true ), "Multi-role Marketing+Admin harus punya {$key}." );
		}
		assert( $experience['role_labels'] === [ 'Admin', 'Marketing' ] );

		$owner_admin = RoleExperience::experience_for(
			[ Roles::ROLE_ADMIN, Roles::ROLE_OWNER ],
			$this->caps_for( Roles::ROLE_OWNER ),
			self::ALL_PLUGINS
		);
		assert( $owner_admin['primary_role'] === RoleExperience::OWNER );
		assert( count( $this->tile_keys( $owner_admin ) ) === count( array_unique( $this->tile_keys( $owner_admin ) ) ) );
		echo "  [PASS] test_multi_role_merges_without_duplicates\n";
	}

	private function test_inactive_role_plugin_hides_tiles_and_menus(): void {
		$without_marketing = array_values( array_diff( self::ALL_PLUGINS, [ 'sagara-baja-marketing' ] ) );
		$marketing = $this->experience( Roles::ROLE_MARKETING, $without_marketing );
		assert( $marketing['tiles'] === [], 'Plugin Marketing nonaktif: tile Marketing tidak boleh tampil walau dashboard plugin lain aktif.' );
		assert( RoleExperience::admin_menu_slugs_for(
			[ Roles::ROLE_MARKETING ],
			$this->caps_for( Roles::ROLE_MARKETING ),
			$without_marketing
		) === [ 'sagara-baja' ], 'Plugin Marketing nonaktif: submenu Marketing disembunyikan.' );

		$without_kasir = array_values( array_diff( self::ALL_PLUGINS, [ 'sagara-baja-kasir' ] ) );
		$kasir = $this->experience( Roles::ROLE_CASHIER, $without_kasir );
		assert( $kasir['tiles'] === [], 'Plugin Kasir nonaktif: Meja Kasir dan tile Kasir tidak boleh tampil.' );
		echo "  [PASS] test_inactive_role_plugin_hides_tiles_and_menus\n";
	}

	private function test_landing_per_role(): void {
		$default = 'http://example.test/wp-admin/';
		$kasir = RoleExperience::landing_url_for(
			[ Roles::ROLE_CASHIER ],
			$this->caps_for( Roles::ROLE_CASHIER ),
			self::ALL_PLUGINS,
			$default
		);
		assert( str_contains( $kasir, '/kasir/' ), "Kasir murni sesudah login langsung Meja Kasir. Dapat: {$kasir}" );

		foreach ( [ Roles::ROLE_OWNER, Roles::ROLE_ADMIN, Roles::ROLE_MARKETING, Roles::ROLE_EMPLOYEE ] as $role ) {
			$url = RoleExperience::landing_url_for( [ $role ], $this->caps_for( $role ), self::ALL_PLUGINS, $default );
			assert( str_contains( $url, '/dashboard/' ), "{$role} sesudah login ke dashboard role. Dapat: {$url}" );
		}

		$administrator = RoleExperience::landing_url_for( [ 'administrator' ], [], self::ALL_PLUGINS, $default );
		assert( $administrator === $default, 'Administrator WordPress tetap ke tujuan bawaan untuk instalasi.' );

		$owner_kasir = RoleExperience::landing_url_for(
			[ Roles::ROLE_CASHIER, Roles::ROLE_OWNER ],
			$this->caps_for( Roles::ROLE_OWNER ),
			self::ALL_PLUGINS,
			$default
		);
		assert( str_contains( $owner_kasir, '/dashboard/' ), 'Owner + Kasir mulai dari ringkasan Owner, bukan Meja Kasir.' );
		echo "  [PASS] test_landing_per_role\n";
	}

	private function test_admin_menu_matrix_and_prune(): void {
		$owner_menus = RoleExperience::admin_menu_slugs_for(
			[ Roles::ROLE_OWNER ],
			$this->caps_for( Roles::ROLE_OWNER ),
			self::ALL_PLUGINS
		);
		assert( $owner_menus === RoleExperience::all_admin_menu_slugs(), 'Owner melihat seluruh submenu Sagara.' );

		$admin_menus = RoleExperience::admin_menu_slugs_for(
			[ Roles::ROLE_ADMIN ],
			$this->caps_for( Roles::ROLE_ADMIN ),
			self::ALL_PLUGINS
		);
		foreach ( [ 'sb-employees', 'sb-attendance', 'sb-products', 'sb-purchasing', 'sb-journals' ] as $slug ) {
			assert( in_array( $slug, $admin_menus, true ), "Menu Admin harus memuat {$slug}." );
		}
		foreach ( [ 'sb-settings', 'sb-positions', 'sb-payroll', 'sb-payroll-components', 'sb-reports' ] as $slug ) {
			assert( ! in_array( $slug, $admin_menus, true ), "Menu Admin tidak perlu memuat {$slug}." );
		}

		$marketing_menus = RoleExperience::admin_menu_slugs_for(
			[ Roles::ROLE_MARKETING ],
			$this->caps_for( Roles::ROLE_MARKETING ),
			self::ALL_PLUGINS
		);
		assert( $marketing_menus === [ 'sagara-baja', 'sb-sales', 'sb-suppliers', 'sb-delivery-notes', 'sb-sale-returns', 'sb-purchasing', 'sb-attendance', 'sb-scan-absensi' ] );

		$GLOBALS['_mock_current_roles'] = [ Roles::ROLE_MARKETING ];
		$GLOBALS['_mock_caps'] = array_fill_keys( $this->caps_for( Roles::ROLE_MARKETING ), true );
		$GLOBALS['_mock_removed_submenus'] = [];
		SurfaceRegistry::reset_for_tests();
		foreach ( self::ALL_PLUGINS as $plugin ) {
			SurfaceRegistry::declare_role_plugin( $plugin );
		}
		RoleExperience::prune_admin_menus();
		$removed = array_column( $GLOBALS['_mock_removed_submenus'], 1 );
		assert( in_array( 'sb-settings', $removed, true ) && in_array( 'sb-payroll', $removed, true ) );
		assert( ! in_array( 'sb-purchasing', $removed, true ), 'Menu PO Marketing tidak boleh disembunyikan.' );
		echo "  [PASS] test_admin_menu_matrix_and_prune\n";
	}

	private function test_uat_b2_menus_visible_per_capability(): void {
		// Administrator WordPress: semua cap Sagara kecuali yang sengaja
		// dicabut 0.17.62 (payroll/target/harga modal/retur hanya Owner).
		$admin_caps = array_values( array_diff( Roles::get_all_capabilities(), [
			Capabilities::MANAGE_COST_PRICE, Capabilities::CREATE_SALE_RETURN,
			Capabilities::MANAGE_SALES_TARGET, Capabilities::VIEW_PAYROLL,
			Capabilities::PROCESS_PAYROLL, Capabilities::LOCK_PAYROLL,
		] ) );
		$administrator = RoleExperience::experience_for( [ 'administrator' ], $admin_caps, self::ALL_PLUGINS );
		foreach ( [ 'kendaraan', 'opname', 'peta-alur' ] as $key ) {
			assert( in_array( $key, $this->tile_keys( $administrator ), true ), "Administrator harus melihat tile {$key}." );
		}
		foreach ( [ 'penggajian', 'target-marketing' ] as $key ) {
			assert( ! in_array( $key, $this->tile_keys( $administrator ), true ), "Administrator tidak boleh melihat {$key} (hanya Owner)." );
		}
		$administrator_menus = RoleExperience::admin_menu_slugs_for( [ 'administrator' ], $admin_caps, self::ALL_PLUGINS );
		foreach ( [ 'sb-vehicles', 'sb-stock-opname', 'sb-flow-map' ] as $slug ) {
			assert( in_array( $slug, $administrator_menus, true ), "Submenu Administrator harus memuat {$slug}." );
		}

		$owner = $this->experience( Roles::ROLE_OWNER );
		foreach ( [ 'kendaraan', 'opname', 'peta-alur', 'penggajian', 'target-marketing' ] as $key ) {
			assert( in_array( $key, $this->tile_keys( $owner ), true ), "Owner harus melihat tile {$key}." );
		}
		$admin = $this->experience( Roles::ROLE_ADMIN );
		foreach ( [ 'kendaraan', 'opname', 'peta-alur' ] as $key ) {
			assert( in_array( $key, $this->tile_keys( $admin ), true ), "Admin harus melihat tile {$key}." );
		}
		$admin_menus = RoleExperience::admin_menu_slugs_for( [ Roles::ROLE_ADMIN ], $this->caps_for( Roles::ROLE_ADMIN ), self::ALL_PLUGINS );
		foreach ( [ 'sb-vehicles', 'sb-stock-opname', 'sb-flow-map' ] as $slug ) {
			assert( in_array( $slug, $admin_menus, true ), "Submenu Admin harus memuat {$slug}." );
		}
		assert( ! in_array( 'sb-sales-targets', $admin_menus, true ), 'Target Marketing wp-admin hanya Owner.' );

		foreach ( [ Roles::ROLE_MARKETING, Roles::ROLE_CASHIER, Roles::ROLE_EMPLOYEE ] as $role ) {
			$keys = $this->tile_keys( $this->experience( $role ) );
			foreach ( [ 'kendaraan', 'opname', 'peta-alur', 'penggajian', 'target-marketing' ] as $key ) {
				assert( ! in_array( $key, $keys, true ), "{$role} tidak boleh melihat {$key}." );
			}
		}
		assert( in_array( 'target-saya', $this->tile_keys( $this->experience( Roles::ROLE_MARKETING ) ), true ), 'Marketing tetap punya Target Saya.' );

		// Submenu jalan pintas benar-benar terdaftar dengan cap halamannya.
		$GLOBALS['_mock_submenu_pages'] = [];
		InventoryAdmin::add_menus();
		AdminMenu::add_shortcut_menus();
		$registered = [];
		foreach ( $GLOBALS['_mock_submenu_pages'] as $menu ) {
			$registered[ $menu['slug'] ] = $menu['capability'];
		}
		assert( ( $registered['sb-vehicles'] ?? '' ) === Capabilities::MANAGE_INVENTORY );
		assert( ( $registered['sb-stock-opname'] ?? '' ) === Capabilities::MANAGE_INVENTORY );
		assert( ( $registered['sb-flow-map'] ?? '' ) === Capabilities::VIEW_FLOW_MAP );
		assert( ( $registered['sb-sales-targets'] ?? '' ) === Capabilities::MANAGE_SALES_TARGET );
		echo "  [PASS] test_uat_b2_menus_visible_per_capability\n";
	}

	private function test_dashboard_render_and_homepage_unchanged(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_posts'] = [];
		$GLOBALS['_mock_options'] = [ 'show_on_front' => 'page', 'page_on_front' => 999 ];
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_current_roles'] = [ Roles::ROLE_EMPLOYEE ];
		$GLOBALS['_mock_caps'] = array_fill_keys( $this->caps_for( Roles::ROLE_EMPLOYEE ), true );
		SurfaceRegistry::reset_for_tests();
		foreach ( self::ALL_PLUGINS as $plugin ) {
			SurfaceRegistry::declare_role_plugin( $plugin );
		}
		SurfaceRegistry::declare_components( [ 'dashboard_frontend', 'hr_frontend', 'scan_frontend', 'attendance_admin' ] );

		$dashboard_id = DashboardFrontend::ensure_page();
		assert( $dashboard_id > 0 );
		assert( (int) $GLOBALS['_mock_options']['page_on_front'] === 999, 'Membuat dashboard tidak boleh mengubah Beranda company profile.' );

		$html = DashboardFrontend::render_shortcode();
		assert( str_contains( $html, 'Ruang Karyawan' ), 'Dashboard Karyawan harus berjudul Ruang Karyawan.' );
		assert( str_contains( $html, 'Mulai dari sini' ) && str_contains( $html, 'Absensi Saya' ), 'Aksi utama Karyawan adalah Absensi Saya.' );
		assert( str_contains( $html, 'sb-role-karyawan' ), 'Dashboard Karyawan memakai identitas visual Karyawan.' );
		assert( ! str_contains( $html, 'Kasir (POS)' ), 'Dashboard Karyawan tidak boleh memuat POS.' );
		assert( ! str_contains( $html, 'Penggajian' ), 'Dashboard Karyawan tidak boleh memuat Penggajian.' );
		echo "  [PASS] test_dashboard_render_and_homepage_unchanged\n";
	}
}
