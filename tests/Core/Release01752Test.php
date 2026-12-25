<?php
namespace SagaraBaja\Tests\Core;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Admin\AccountingAdmin;
use SagaraBaja\Modules\Accounting\Services\CashBankService;
use SagaraBaja\Modules\Accounting\Services\ExpenseService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Inventory\Frontend\StockFrontend;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
use SagaraBaja\Modules\Inventory\Services\StockOpnameService;
use SagaraBaja\Modules\Inventory\Services\StockService;

/**
 * Release01752Test — tiga butir 0.17.52:
 * (a) jalan pintas dashboard per peran (Kasir/Marketing/Owner/Admin
 *     + Katalog Produk + Stock Opname),
 * (b) UI stock opname (tab Opname: draf Gudang, persetujuan
 *     Owner/Admin lewat sb_approve_stock_opname),
 * (c) form jurnal pembalik (reverseManual) di wp-admin Jurnal,
 *     gerbang sb_manage_journal.
 */
class Release01752Test {

	public function run(): void {
		$this->test_dashboard_shortcuts_per_role();
		$this->test_opname_ui_draft_and_approval();
		$this->test_opname_create_validation();
		$this->test_reverse_journal_wp_admin();
	}

	private function loginWithCaps( array $caps ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = array_fill_keys( $caps, true );
	}

	/** @return string[] */
	private function tileKeysForRole( string $role ): array {
		$defs = Roles::get_role_definitions();
		$caps = array_keys( array_filter( $defs[ $role ]['caps'] ) );
		$this->loginWithCaps( $caps );
		return array_column( DashboardFrontend::tiles_for_current_user(), 'key' );
	}

	/** @return string[] */
	private function navKeysForRole( string $role ): array {
		$this->tileKeysForRole( $role );
		return array_column( AppShell::nav_items(), 'key' );
	}

	private function test_dashboard_shortcuts_per_role(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_options'] = [];

		$kasir = $this->tileKeysForRole( Roles::ROLE_CASHIER );
		// 0.17.89: kasir tidak lagi memakai POS/katalog — Meja Kasir di
		// dashboard, tanpa jalan pintas katalog.
		assert( in_array( 'meja-kasir', $kasir, true ) && ! in_array( 'pos', $kasir, true ) && ! in_array( 'katalog', $this->navKeysForRole( Roles::ROLE_CASHIER ), true ), 'Kasir: Meja Kasir di dashboard, tanpa Katalog di navigasi. Dapat: ' . implode( ',', $kasir ) );
		assert( ! in_array( 'opname', $kasir, true ) && ! in_array( 'pengaturan', $kasir, true ), 'Kasir tidak boleh punya tile Opname/Pengaturan. (Pembelian ada sejak 0.17.62 untuk approve PO sementara.)' );

		$marketing = $this->tileKeysForRole( Roles::ROLE_MARKETING );
		assert( in_array( 'penjualan', $marketing, true ) && in_array( 'pembelian', $marketing, true ) && in_array( 'katalog', $this->navKeysForRole( Roles::ROLE_MARKETING ), true ), 'Marketing: Penjualan + PO di dashboard, Katalog di navigasi. Dapat: ' . implode( ',', $marketing ) );
		assert( in_array( 'pos', $marketing, true ) && ! in_array( 'opname', $marketing, true ) && ! in_array( 'laba', $marketing, true ), 'Marketing punya Buat Penjualan, tanpa Opname/Laba.' );

		$admin = $this->tileKeysForRole( Roles::ROLE_ADMIN );
		assert( in_array( 'opname', $admin, true ) && in_array( 'katalog', $this->navKeysForRole( Roles::ROLE_ADMIN ), true ) && in_array( 'pos', $this->navKeysForRole( Roles::ROLE_ADMIN ), true ), 'Admin: Opname di dashboard, Katalog + POS di navigasi. Dapat: ' . implode( ',', $admin ) );
		assert( ! in_array( 'pengaturan', $admin, true ) && ! in_array( 'penggajian', $admin, true ), 'Admin tetap tanpa tile Pengaturan/Penggajian.' );

		$owner = $this->tileKeysForRole( Roles::ROLE_OWNER );
		foreach ( [ 'persetujuan-po', 'persetujuan-kasbon', 'laporan', 'target-marketing', 'penggajian', 'pengaturan', 'audit-log' ] as $key ) {
			assert( in_array( $key, $owner, true ), "Dashboard Owner harus punya tile {$key}. Dapat: " . implode( ',', $owner ) );
		}
		$owner_nav = $this->navKeysForRole( Roles::ROLE_OWNER );
		foreach ( [ 'pos', 'penjualan', 'stok', 'katalog', 'opname', 'pembelian', 'pembukuan', 'karyawan', 'scan' ] as $key ) {
			assert( in_array( $key, $owner_nav, true ), "Navigasi Owner tetap punya jalan pintas {$key}. Dapat: " . implode( ',', $owner_nav ) );
		}

		// URL katalog menuju master produk, opname menuju tab opname.
		$by_key = [];
		$this->tileKeysForRole( Roles::ROLE_ADMIN );
		foreach ( AppShell::nav_items() as $tile ) {
			$by_key[ $tile['key'] ] = $tile;
		}
		assert( str_contains( (string) $by_key['katalog']['url'], 'view=master' ), 'Tile Katalog harus menuju master produk.' );
		assert( str_contains( (string) $by_key['opname']['url'], 'tab=opname' ), 'Tile Opname harus menuju tab opname halaman Stok.' );
		echo "  [PASS] test_dashboard_shortcuts_per_role\n";
	}

	private function test_opname_ui_draft_and_approval(): void {
		global $wpdb;
		$wpdb->reset();
		$_GET = [];
		$wpdb->insert( 'wp_sb_units', [ 'id' => 1, 'code' => 'btg', 'name' => 'Batang' ] );
		$wpdb->insert( 'wp_sb_warehouses', [ 'id' => 1, 'code' => 'GDG', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$product_id = ( new ProductRepository() )->create( [ 'sku' => 'OPN-UI-01', 'name' => 'Besi Opname UI', 'base_unit_id' => 1 ] );
		$stock = new StockService( $wpdb );
		$stock->add_stock( $product_id, 1, 50.0, 'initial' );

		// Gudang membuat draf lewat proses form; qty sistem dari POST
		// (999) harus diabaikan — server membaca saldo 50.
		$this->loginWithCaps( [ Capabilities::VIEW_INVENTORY, Capabilities::MANAGE_INVENTORY ] );
		$result = StockFrontend::processOpnameCreate( [
			'warehouse_id' => 1,
			'product_id'   => [ $product_id, 0 ],
			'physical_qty' => [ '48', '' ],
			'system_qty'   => [ 999 ],
			'item_notes'   => [ '2 bengkok', '' ],
			'notes'        => 'Opname UI',
		] );
		$opname_id = (int) $result['opname_id'];
		assert( $opname_id > 0, 'Draf opname dari UI harus tersimpan.' );
		$detail = ( new StockOpnameService( $wpdb ) )->get_opname( $opname_id );
		assert( $detail !== null && $detail['status'] === 'draft', 'Opname UI harus berstatus draf.' );
		assert( (float) $detail['items'][0]['system_qty'] === 50.0, 'Qty sistem harus dari server (50), bukan POST.' );
		assert( (float) $detail['items'][0]['diff_qty'] === -2.0, 'Selisih draf harus -2.' );
		assert( $stock->get_balance( $product_id, 1 ) === 50.0, 'Draf belum boleh mengubah stok.' );

		// Tab opname: Gudang melihat form draf, TIDAK tombol setujui.
		$html = StockFrontend::render_fragment( [ 'view' => '', 'tab' => 'opname', 'warehouse_id' => 0 ] );
		assert( str_contains( $html, 'sb_fe_opname_create' ), 'Gudang harus melihat form draf opname.' );
		assert( ! str_contains( $html, 'sb_fe_opname_approve' ), 'Gudang TIDAK boleh melihat tombol persetujuan opname.' );
		assert( str_contains( $html, 'Draf — menunggu persetujuan' ), 'Daftar opname harus menandai draf menunggu persetujuan.' );

		// Handler persetujuan menolak tanpa cap persetujuan.
		$_POST    = [ 'opname_id' => $opname_id ];
		$_REQUEST = [ '_wpnonce' => wp_create_nonce( 'sb_opname_approve' ) ];
		try {
			StockFrontend::handleOpnameApprove();
			assert( false, 'Persetujuan tanpa sb_approve_stock_opname harus ditolak.' );
		} catch ( \SB_Test_Wp_Die_Exception $e ) {
			assert( str_contains( $e->getMessage(), 'Akses ditolak' ), 'Penolakan persetujuan harus Akses ditolak.' );
		}
		assert( $stock->get_balance( $product_id, 1 ) === 50.0, 'Persetujuan yang ditolak tidak boleh mengubah stok.' );

		// Owner/Admin menyetujui lewat handler: stok jadi 48.
		// T4 (0.17.96): penyetuju user lain, bukan pembuat draf.
		$GLOBALS['_mock_current_user_id'] = 2;
		$this->loginWithCaps( [ Capabilities::VIEW_INVENTORY, Capabilities::APPROVE_STOCK_OPNAME ] );
		$html = StockFrontend::render_fragment( [ 'view' => '', 'tab' => 'opname', 'warehouse_id' => 0 ] );
		assert( str_contains( $html, 'sb_fe_opname_approve' ), 'Penyetuju harus melihat tombol Setujui.' );
		try {
			StockFrontend::handleOpnameApprove();
			assert( false, 'Handler persetujuan harus redirect.' );
		} catch ( \SB_Test_Redirect_Exception $e ) {
			assert( str_contains( $e->url, 'opname_approved=1' ), 'Redirect persetujuan harus membawa opname_approved=1. URL: ' . $e->url );
		}
		assert( $stock->get_balance( $product_id, 1 ) === 48.0, 'Sesudah persetujuan stok harus 48.' );
		$GLOBALS['_mock_current_user_id'] = 1;

		// Persetujuan kedua ditolak service.
		$thrown = false;
		try {
			StockFrontend::processOpnameApprove( [ 'opname_id' => $opname_id ] );
		} catch ( \LogicException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Opname yang sudah disetujui tidak boleh disetujui lagi.' );
		echo "  [PASS] test_opname_ui_draft_and_approval\n";
	}

	private function test_opname_create_validation(): void {
		global $wpdb;
		// Keadaan dari tes sebelumnya: produk + gudang masih ada.
		$service = new StockOpnameService( $wpdb );
		$product = ( new ProductRepository() )->find_by_sku( 'OPN-UI-01' );
		$product_id = (int) ( $product['id'] ?? 0 );
		assert( $product_id > 0, 'Produk opname UI harus ada.' );

		foreach ( [
			'duplikat' => [ [ 'product_id' => $product_id, 'system_qty' => 48, 'physical_qty' => 48 ], [ 'product_id' => $product_id, 'system_qty' => 48, 'physical_qty' => 47 ] ],
			'negatif'  => [ [ 'product_id' => $product_id, 'system_qty' => 48, 'physical_qty' => -1 ] ],
		] as $label => $items ) {
			$thrown = false;
			try {
				$service->create_draft( 1, $items, 'Uji ' . $label );
			} catch ( \InvalidArgumentException $e ) {
				$thrown = true;
			}
			assert( $thrown, "Draf opname {$label} harus ditolak." );
		}
		echo "  [PASS] test_opname_create_validation\n";
	}

	private function test_reverse_journal_wp_admin(): void {
		global $wpdb;
		$wpdb->reset();
		$_GET = [];
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$numbering = new NumberingService( $wpdb );
		$journal   = new JournalService( $wpdb, $numbering );
		$cash_bank = new CashBankService( $wpdb, $journal );
		$expenses  = new ExpenseService( $wpdb, $journal );
		$admin     = new AccountingAdmin( $cash_bank, $expenses, $journal );

		$yesterday = date( 'Y-m-d', strtotime( '-1 day' ) );
		$expense   = $expenses->recordExpense( [
			'date'                 => $yesterday,
			'expense_account_code' => '5103',
			'amount'               => 75000,
			'source'               => 'kas',
			'description'          => 'Biaya salah catat uji pembalik',
			'created_by'           => 1,
		] );
		$journal_id = (int) $expense['id'];
		$kas_id     = (int) $journal->getAccountByCode( '1101' )['id'];
		assert( $journal->accountBalance( $kas_id ) === -75000, 'Saldo Kas harus -75000 sesudah biaya.' );

		// Tanpa sb_manage_journal form pembalik tidak tampil.
		$this->loginWithCaps( [ Capabilities::VIEW_ACCOUNTING ] );
		ob_start();
		$admin->pageJournals();
		$html = (string) ob_get_clean();
		assert( ! str_contains( $html, 'sb_reverse_journal' ), 'Tanpa sb_manage_journal form pembalik wp-admin TIDAK boleh tampil.' );

		// Dengan sb_manage_journal form tampil (daftar jurnal).
		$this->loginWithCaps( [ Capabilities::VIEW_ACCOUNTING, Capabilities::MANAGE_JOURNAL ] );
		ob_start();
		$admin->pageJournals();
		$html = (string) ob_get_clean();
		assert( str_contains( $html, 'name="action" value="sb_reverse_journal"' ), 'Form jurnal pembalik harus tampil di wp-admin Jurnal.' );
		assert( str_contains( $html, 'Alasan koreksi (wajib)' ), 'Form pembalik harus meminta alasan wajib.' );

		// Handler menolak tanpa cap.
		$_POST    = [ 'journal_id' => $journal_id, 'date' => date( 'Y-m-d' ), 'reason' => 'Salah nominal' ];
		$_REQUEST = [ '_wpnonce' => wp_create_nonce( 'sb_reverse_journal_admin' ) ];
		$this->loginWithCaps( [ Capabilities::VIEW_ACCOUNTING ] );
		try {
			$admin->handleReverseJournal();
			assert( false, 'Pembalik tanpa sb_manage_journal harus ditolak.' );
		} catch ( \SB_Test_Wp_Die_Exception $e ) {
			assert( str_contains( $e->getMessage(), 'Akses ditolak' ), 'Penolakan pembalik harus Akses ditolak.' );
		}

		// Handler sukses: redirect reversed=1, saldo Kas kembali 0.
		$this->loginWithCaps( [ Capabilities::VIEW_ACCOUNTING, Capabilities::MANAGE_JOURNAL ] );
		try {
			$admin->handleReverseJournal();
			assert( false, 'Handler pembalik harus redirect.' );
		} catch ( \SB_Test_Redirect_Exception $e ) {
			assert( str_contains( $e->url, 'reversed=1' ), 'Redirect pembalik harus membawa reversed=1. URL: ' . $e->url );
		}
		assert( $journal->findReversalOf( $journal_id ) !== null, 'Jurnal pembalik harus tercatat menunjuk jurnal asal.' );
		assert( $journal->accountBalance( $kas_id ) === 0, 'Saldo Kas harus kembali 0 sesudah pembalik.' );

		// Pembalik kedua ditolak dengan pesan di redirect.
		try {
			$admin->handleReverseJournal();
			assert( false, 'Pembalik kedua harus redirect error.' );
		} catch ( \SB_Test_Redirect_Exception $e ) {
			assert( str_contains( $e->url, 'reverse_error=' ) && str_contains( urldecode( $e->url ), 'sudah pernah dibalik' ), 'Pembalik kedua harus ditolak. URL: ' . $e->url );
		}
		echo "  [PASS] test_reverse_journal_wp_admin\n";
	}
}
