<?php
namespace SagaraBaja\Tests\Purchasing;

use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Database\Migrations\Migration_021_PoActors;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Purchasing\Services\PoPrintService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;

/**
 * MarketingPoPrintTest — peran Marketing 0.17.3.
 *
 * (a) Aturan nama blok Marketing di cetak PO, tiga kasus:
 *     penyetuju/pembuat Marketing → namanya; bukan keduanya → user
 *     sb_marketing yang ditunjuk (ID terkecil); belum ada user
 *     Marketing sama sekali → garis kosong (null).
 * (b) Kolom pelaku PO: Migration_021 + createDraft menyimpan
 *     created_by + approve menyimpan approved_by.
 * (c) Marketing di Dashboard/nav: tile + nav sesuai haknya.
 *
 * User mock ($GLOBALS['_mock_users'], lihat tests/bootstrap.php):
 *   10 = Rina Marketing (sb_marketing), 11 = Andi Admin (sb_admin),
 *   12 = Budi Marketing (sb_marketing).
 */
class MarketingPoPrintTest {

	public function run(): void {
		$this->resetState();
		$this->test_migration_021_alters();
		$this->test_create_stores_created_by_and_approve_stores_approved_by();
		$this->test_approver_defaults_to_current_user();
		$this->test_approver_marketing_wins();
		$this->test_creator_marketing_when_approver_not_marketing();
		$this->test_approver_beats_creator_when_both_marketing();
		$this->test_designated_marketing_when_neither_actor();
		$this->test_no_marketing_user_returns_null();
		$this->test_render_shows_marketing_name();
		$this->test_marketing_tiles_and_nav();
		$this->test_linked_employee_name_wins_over_display_name();
		$this->test_viewer_print_does_not_change_po_signature();
		$GLOBALS['_mock_users'] = [];
	}

	private function resetState(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_users']     = [];
		$GLOBALS['_mock_caps']      = [];
		$GLOBALS['_mock_logged_in'] = false;
		$GLOBALS['_mock_options']   = [];
		$GLOBALS['_mock_filters']   = [];
		$this->seedMaster( $wpdb );
		$this->registerUsers();
	}

	private function registerUsers(): void {
		$GLOBALS['_mock_users'] = [
			10 => [ 'display_name' => 'Rina Marketing', 'user_login' => 'rina', 'roles' => [ Roles::ROLE_MARKETING ] ],
			11 => [ 'display_name' => 'Andi Admin', 'user_login' => 'andi', 'roles' => [ Roles::ROLE_ADMIN ] ],
			12 => [ 'display_name' => 'Budi Marketing', 'user_login' => 'budi', 'roles' => [ Roles::ROLE_MARKETING ] ],
			// 13 = admin kedua — dipakai sebagai penyetuju bila pembuatnya
			// 11, supaya fixture tidak melanggar M7 (0.17.11 Gel.2):
			// penyetuju PO harus berbeda dari pembuatnya.
			13 => [ 'display_name' => 'Sari Admin', 'user_login' => 'sari', 'roles' => [ Roles::ROLE_ADMIN ] ],
		];
	}

	private function seedMaster( $wpdb ): void {
		$wpdb->insert( $wpdb->prefix . 'sb_units', [
			'id'   => 1,
			'code' => 'BTM',
			'name' => 'Batang',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [
			'id'   => 1,
			'code' => 'GDG-UTAMA',
			'name' => 'Gudang Utama',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id'           => 1,
			'sku'          => 'BJA-001',
			'name'         => 'Besi Beton Polos 8mm',
			'base_unit_id' => 1,
			'status'       => 'active',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [
			'id'        => 1,
			'code'      => 'SUP-001',
			'name'      => 'PT Krakatau Steel',
			'phone'     => '021-999',
			'is_active' => 1,
		] );
	}

	private function service(): PurchaseOrderService {
		global $wpdb;
		return new PurchaseOrderService( $wpdb, new NumberingService( $wpdb ), new SupplierRepository( $wpdb ) );
	}

	private function base_data( int $created_by = 0 ): array {
		return [
			'supplier_id'     => 1,
			'warehouse_id'    => 1,
			'po_date'         => date( 'Y-m-d' ),
			'expected_date'   => date( 'Y-m-d', strtotime( '+7 days' ) ),
			'discount_amount' => 0,
			'created_by'      => $created_by,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000, 'discount_amount' => 0 ],
			],
		];
	}

	/**
	 * Buat PO lewat service dengan pelaku yang ditentukan, kembalikan
	 * baris PO segar dari find().
	 */
	private function make_po( int $created_by, int $approved_by ): array {
		$svc = $this->service();
		$id  = $svc->createDraft( $this->base_data( $created_by ) );
		if ( $approved_by > 0 ) {
			$svc->approve( $id, $approved_by );
		}
		$po = $svc->find( $id );
		assert( is_array( $po ), 'PO uji harus bisa dibaca kembali.' );
		return $po;
	}

	private function test_migration_021_alters(): void {
		global $wpdb;
		$wpdb->reset();

		$migration = new Migration_021_PoActors( $wpdb, $wpdb->prefix . 'sb_' );
		$migration->up();

		$alters = array_filter( $wpdb->queries, static fn ( string $q ): bool => stripos( $q, 'ALTER TABLE' ) !== false && stripos( $q, 'purchase_orders' ) !== false );
		$joined = implode( ' ', $alters );
		foreach ( [ 'created_by', 'approved_by' ] as $col ) {
			assert( str_contains( $joined, "ADD COLUMN `{$col}`" ), "Migration_021 harus menambah kolom {$col}. Query: {$joined}" );
		}
		// reset() di atas menghapus seed master — pulihkan untuk tes
		// service berikutnya.
		$this->seedMaster( $wpdb );
		$this->registerUsers();
		echo "  [PASS] test_migration_021_alters\n";
	}

	private function test_create_stores_created_by_and_approve_stores_approved_by(): void {
		$svc = $this->service();
		$id  = $svc->createDraft( $this->base_data( 10 ) );
		$po  = $svc->find( $id );
		assert( (int) ( $po['created_by'] ?? 0 ) === 10, 'createDraft harus menyimpan created_by pembuat. Dapat: ' . (string) ( $po['created_by'] ?? 'null' ) );
		assert( (int) ( $po['approved_by'] ?? 0 ) === 0, 'Draft baru harus punya approved_by 0 (belum disetujui).' );

		$svc->approve( $id, 11 );
		$po = $svc->find( $id );
		assert( $po['status'] === 'disetujui', "Status harus 'disetujui' setelah approve." );
		assert( (int) ( $po['approved_by'] ?? 0 ) === 11, 'approve harus menyimpan approved_by penyetuju. Dapat: ' . (string) ( $po['approved_by'] ?? 'null' ) );
		assert( (int) ( $po['created_by'] ?? 0 ) === 10, 'approve tidak boleh mengubah created_by.' );
		echo "  [PASS] test_create_stores_created_by_and_approve_stores_approved_by\n";
	}

	private function test_approver_defaults_to_current_user(): void {
		$svc = $this->service();
		$id  = $svc->createDraft( $this->base_data( 11 ) );
		$svc->approve( $id );
		$po = $svc->find( $id );
		// Stub get_current_user_id() di bootstrap mengembalikan 1.
		assert( (int) ( $po['approved_by'] ?? 0 ) === 1, 'approve tanpa penyetuju eksplisit harus memakai user login saat ini. Dapat: ' . (string) ( $po['approved_by'] ?? 'null' ) );
		echo "  [PASS] test_approver_defaults_to_current_user\n";
	}

	private function test_approver_marketing_wins(): void {
		$po   = $this->make_po( 11, 10 );
		$name = PoPrintService::marketingNameForPo( $po );
		assert( $name === 'Marketing', "Penyetuju Marketing tanpa karyawan tertaut harus tampil jabatannya ('Marketing'), bukan display_name. Dapat: " . var_export( $name, true ) );
		echo "  [PASS] test_approver_marketing_wins\n";
	}

	private function test_creator_marketing_when_approver_not_marketing(): void {
		$po   = $this->make_po( 10, 11 );
		$name = PoPrintService::marketingNameForPo( $po );
		assert( $name === 'Marketing', "Pembuat Marketing tanpa karyawan tertaut harus tampil jabatannya ('Marketing'), bukan display_name. Dapat: " . var_export( $name, true ) );
		echo "  [PASS] test_creator_marketing_when_approver_not_marketing\n";
	}

	private function test_approver_beats_creator_when_both_marketing(): void {
		$po   = $this->make_po( 12, 10 );
		$name = PoPrintService::marketingNameForPo( $po );
		assert( $name === 'Marketing', "Bila pembuat DAN penyetuju Marketing tanpa karyawan tertaut, tampil jabatannya ('Marketing'). Dapat: " . var_export( $name, true ) );
		echo "  [PASS] test_approver_beats_creator_when_both_marketing\n";
	}

	private function test_designated_marketing_when_neither_actor(): void {
		// Pembuat 11 (Admin) + penyetuju 13 (Admin kedua): bukan
		// keduanya Marketing, dan penyetuju ≠ pembuat (aturan M7).
		$po   = $this->make_po( 11, 13 );
		$name = PoPrintService::marketingNameForPo( $po );
		assert( $name === 'Marketing', "Bukan pembuat/penyetuju: pakai user Marketing yang ditunjuk (ID terkecil, 10 sebelum 12) — tanpa karyawan tertaut tampil 'Marketing'. Dapat: " . var_export( $name, true ) );
		echo "  [PASS] test_designated_marketing_when_neither_actor\n";
	}

	private function test_no_marketing_user_returns_null(): void {
		// Hanya admin yang terdaftar — tidak ada pemegang sb_marketing.
		$GLOBALS['_mock_users'] = [
			11 => [ 'display_name' => 'Andi Admin', 'user_login' => 'andi', 'roles' => [ Roles::ROLE_ADMIN ] ],
			13 => [ 'display_name' => 'Sari Admin', 'user_login' => 'sari', 'roles' => [ Roles::ROLE_ADMIN ] ],
		];
		// Pembuat 11 + penyetuju 13 (keduanya Admin, penyetuju ≠
		// pembuat — aturan M7): tidak ada pemegang sb_marketing.
		$po   = $this->make_po( 11, 13 );
		$name = PoPrintService::marketingNameForPo( $po );
		assert( $name === null, 'Tanpa user Marketing sama sekali resolver harus null (garis kosong, bukan nama karangan). Dapat: ' . var_export( $name, true ) );

		// PO lama (sebelum 0.17.3): kedua kolom 0 + registry kosong.
		$GLOBALS['_mock_users'] = [];
		$name = PoPrintService::marketingNameForPo( [ 'created_by' => 0, 'approved_by' => 0 ] );
		assert( $name === null, 'PO lama tanpa pelaku + tanpa user Marketing harus null. Dapat: ' . var_export( $name, true ) );
		$this->registerUsers();
		echo "  [PASS] test_no_marketing_user_returns_null\n";
	}

	private function test_render_shows_marketing_name(): void {
		$po = [
			'doc_number' => 'PO-SB/2026/00001', 'po_date' => date( 'Y-m-d' ), 'status' => 'disetujui',
			'subtotal' => 500000, 'grand_total' => 500000, 'paid_amount' => 0, 'discount_amount' => 0,
		];
		$supplier = [ 'name' => 'PT Krakatau Steel', 'address' => 'Jl. Baja No. 1', 'phone' => '021-999' ];
		$store    = [ 'store_name' => 'Sagara Baja' ];
		$svc      = new PoPrintService();

		$html = $svc->render( $po, [], $supplier, $store, 'Rina Marketing' );
		$seg  = substr( $html, (int) strpos( $html, 'Marketing,' ), 300 );
		assert( str_contains( $seg, '(Rina Marketing)' ), 'Blok Marketing harus memuat nama terang Rina Marketing.' );
		assert( substr_count( $html, '(____________________)' ) === 2, 'Dengan nama Marketing, hanya Dibuat Oleh + Supplier yang bergaris kosong (2).' );

		$html_null = $svc->render( $po, [], $supplier, $store, null );
		$seg_null  = substr( $html_null, (int) strpos( $html_null, 'Marketing,' ), 300 );
		assert( str_contains( $seg_null, '(____________________)' ), 'Tanpa nama Marketing, bloknya tetap garis kosong.' );
		assert( substr_count( $html_null, '(____________________)' ) === 3, 'Tanpa nama, ketiga blok tanda tangan bergaris kosong.' );
		echo "  [PASS] test_render_shows_marketing_name\n";
	}

	/**
	 * Tautkan satu karyawan ke satu akun login (0.17.8): nama yang
	 * tercetak harus nama karyawan ini, bukan display_name akunnya.
	 */
	private function seedLinkedEmployee( int $id, string $name, int $user_id ): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'sb_employees', [
			'id'            => $id,
			'employee_code' => 'KRY-' . $id,
			'name'          => $name,
			'position'      => 'Marketing',
			'user_id'       => $user_id,
			'is_active'     => 1,
		] );
	}

	private function test_linked_employee_name_wins_over_display_name(): void {
		$this->seedLinkedEmployee( 900, 'Rina Wijaya', 10 );
		$this->seedLinkedEmployee( 901, 'Budi Santoso', 12 );

		// Penyetuju tertaut → nama karyawannya, bukan 'Rina Marketing'.
		$po   = $this->make_po( 11, 10 );
		$name = PoPrintService::marketingNameForPo( $po );
		assert( $name === 'Rina Wijaya', "Penyetuju Marketing yang tertaut harus tampil nama karyawannya. Dapat: " . var_export( $name, true ) );

		// Pembuat tertaut → nama karyawannya.
		$po   = $this->make_po( 10, 11 );
		$name = PoPrintService::marketingNameForPo( $po );
		assert( $name === 'Rina Wijaya', "Pembuat Marketing yang tertaut harus tampil nama karyawannya. Dapat: " . var_export( $name, true ) );

		// Bukan pelaku: user yang ditunjuk (ID terkecil, 10) tertaut.
		// Pembuat 11 + penyetuju 13 (Admin, penyetuju ≠ pembuat — M7).
		$po   = $this->make_po( 11, 13 );
		$name = PoPrintService::marketingNameForPo( $po );
		assert( $name === 'Rina Wijaya', "User Marketing yang ditunjuk dan tertaut harus tampil nama karyawannya. Dapat: " . var_export( $name, true ) );

		// Nama mengikuti PELAKUNYA, bukan user Marketing pertama: bila
		// penyetujunya Budi (12), yang tampil nama Budi.
		$po   = $this->make_po( 11, 12 );
		$name = PoPrintService::marketingNameForPo( $po );
		assert( $name === 'Budi Santoso', "Penyetuju Budi yang tertaut harus tampil nama karyawannya, bukan Rina. Dapat: " . var_export( $name, true ) );
		echo "  [PASS] test_linked_employee_name_wins_over_display_name\n";
	}

	private function test_viewer_print_does_not_change_po_signature(): void {
		$po_a = $this->make_po( 11, 10 );
		$po_b = $this->make_po( 11, 12 );

		$name_a = PoPrintService::marketingNameForPo( $po_a );
		$name_b = PoPrintService::marketingNameForPo( $po_b );
		assert( $name_a === 'Rina Wijaya' && $name_b === 'Budi Santoso', "Dua PO dengan penyetuju berbeda harus membawa namanya masing-masing. Dapat: A=" . var_export( $name_a, true ) . " B=" . var_export( $name_b, true ) );

		// Penonton (bukan pelaku) ikut terdaftar lalu mencetak ulang:
		// nama tidak boleh berubah atau tertukar.
		$GLOBALS['_mock_users'][20] = [ 'display_name' => 'Penonton', 'user_login' => 'penonton', 'roles' => [ Roles::ROLE_ADMIN ] ];
		assert( PoPrintService::marketingNameForPo( $po_a ) === 'Rina Wijaya', 'Cetak ulang PO A oleh penonton harus tetap Rina Wijaya.' );
		assert( PoPrintService::marketingNameForPo( $po_b ) === 'Budi Santoso', 'Cetak ulang PO B oleh penonton harus tetap Budi Santoso.' );

		$store    = [ 'store_name' => 'Sagara Baja' ];
		$supplier = [ 'name' => 'PT Krakatau Steel', 'address' => 'Jl. Baja No. 1', 'phone' => '021-999' ];
		$svc      = new PoPrintService();
		$base_po  = [
			'po_date' => date( 'Y-m-d' ), 'status' => 'disetujui',
			'subtotal' => 500000, 'grand_total' => 500000, 'paid_amount' => 0, 'discount_amount' => 0,
		];
		$html_a = $svc->render( array_merge( $base_po, [ 'doc_number' => 'PO-SB/2026/00001' ] ), [], $supplier, $store, $name_a );
		$html_b = $svc->render( array_merge( $base_po, [ 'doc_number' => 'PO-SB/2026/00002' ] ), [], $supplier, $store, $name_b );
		assert( str_contains( $html_a, '(Rina Wijaya)' ) && ! str_contains( $html_a, 'Budi Santoso' ), 'Cetakan PO A harus memuat Rina Wijaya saja.' );
		assert( str_contains( $html_b, '(Budi Santoso)' ) && ! str_contains( $html_b, 'Rina Wijaya' ), 'Cetakan PO B harus memuat Budi Santoso saja.' );
		unset( $GLOBALS['_mock_users'][20] );
		echo "  [PASS] test_viewer_print_does_not_change_po_signature\n";
	}

	private function test_marketing_tiles_and_nav(): void {
		$caps = array_keys( Roles::get_role_definitions()[ Roles::ROLE_MARKETING ]['caps'] );
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = array_fill_keys( $caps, true );

		$keys = array_column( DashboardFrontend::tiles_for_current_user(), 'key' );
		// Penjualan + Stok + Pembelian (cap intinya; Stok sejak
		// 0.17.20 lewat sb_view_inventory, lihat saja) — Karyawan &
		// Scan Absensi ikut tampil lewat sb_record_attendance, sama
		// seperti peran karyawan lain (absensi diri sendiri, bukan
		// kelola karyawan).
		assert( $keys === [ 'buat-po', 'pembelian', 'pos', 'penjualan', 'retur', 'stok', 'pelanggan', 'target-saya', 'scan' ], 'Tile Marketing: Buat PO, PO Saya, Buat Penjualan, Penjualan Saya, Retur Penjualan Saya, Lihat Stok, Pelanggan, Target Saya, Absensi Saya. Dapat: ' . implode( ',', $keys ) );

		$nav_keys = array_column( AppShell::nav_items(), 'key' );
		assert( $nav_keys === [ 'dashboard', 'buat-po', 'pembelian', 'pos', 'penjualan', 'retur', 'stok', 'pelanggan', 'target-saya', 'scan', 'katalog' ], 'Nav AppShell Marketing mengikuti tile + Katalog sekunder. Dapat: ' . implode( ',', $nav_keys ) );

		$html = DashboardFrontend::render_shortcode();
		assert( str_contains( $html, 'Penjualan Saya' ) && str_contains( $html, 'PO Saya' ), 'Dashboard Marketing harus menampilkan Penjualan Saya + PO Saya.' );
		assert( str_contains( $html, 'Buat Penjualan' ), 'Marketing melihat tile Buat Penjualan.' );
		assert( str_contains( $html, 'Lihat Stok' ) && ! str_contains( $html, 'Stok &amp; Gudang' ), 'Marketing melihat Lihat Stok (jumlah, tanpa modal).' );
		assert( ! str_contains( $html, 'Pembukuan' ), 'Marketing TIDAK boleh melihat tile Pembukuan.' );
		assert( ! str_contains( $html, 'Penggajian' ), 'Marketing TIDAK boleh melihat tile Penggajian.' );
		assert( ! str_contains( $html, 'Pengaturan' ), 'Marketing TIDAK boleh melihat tile Pengaturan.' );
		assert( str_contains( $html, 'Penjualan Saya Hari Ini' ), 'Ringkasan penjualan Marketing hanya miliknya.' );
		assert( str_contains( $html, 'Stok Menipis' ), 'Ringkasan stok tampil untuk sb_view_inventory (0.17.20).' );
		assert( ! str_contains( $html, 'Shift Kasir Saya' ), 'Ringkasan shift TIDAK tampil tanpa sb_manage_shifts.' );
		echo "  [PASS] test_marketing_tiles_and_nav\n";
	}
}
