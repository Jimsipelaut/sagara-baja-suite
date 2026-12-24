<?php
namespace SagaraBaja\Tests\Core;

use SagaraBaja\Core\Admin\SelfTestAdmin;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\SelfTest\StagingDataWipe;

/**
 * 0.17.69 — Kosongkan Data Uji khusus staging (keputusan pengguna
 * 22 Des 2026: staging dikosongkan seperti live, uji dari nol).
 * Membuktikan: pengaman live menolak di server, staging mengizinkan,
 * konfirmasi salah ditolak, data operasional jadi 0, user/pengaturan/
 * master/audit utuh, dan capability hanya Owner/Admin.
 */
class StagingDataWipeTest {

	public function run(): void {
		$this->test_staging_detection();
		$this->test_capability_owner_admin_only();
		$this->test_live_rejected_data_intact();
		$this->test_wrong_confirmation_rejected();
		$this->test_no_capability_rejected();
		$this->test_staging_wipe_zeroes_operational_keeps_rest();
		$this->test_ui_only_on_staging_for_owner_admin();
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

	/**
	 * Semai 2 baris di SETIAP tabel operasional + data yang wajib
	 * utuh (master, audit lama, pengaturan toko, user WP, sequence
	 * yang sudah berjalan).
	 */
	private function seed(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_options'] = [
			'blogname'    => 'STAGING - Sagara Baja',
			'sb_settings' => [ 'store_name' => 'Sagara Baja', 'store_phone' => '+62 8212 792 0930' ],
			// Riwayat notifikasi data dummy (next_id wajib dipertahankan).
			'sb_change_events' => [
				'next_id' => 50,
				'events'  => [ [ 'id' => 49, 'module' => 'sales', 'message' => 'Penjualan dummy terbit.' ] ],
			],
		];
		$GLOBALS['_mock_transients'] = [];
		$GLOBALS['_mock_filter_callbacks'] = [];
		$GLOBALS['_mock_users'] = [
			1 => [ 'display_name' => 'Ramdan', 'roles' => [ Roles::ROLE_OWNER ] ],
			2 => [ 'display_name' => 'Admin Uji', 'roles' => [ Roles::ROLE_ADMIN ] ],
		];
		foreach ( StagingDataWipe::groups() as $tables ) {
			foreach ( $tables as $table ) {
				$wpdb->insert( $wpdb->prefix . 'sb_' . $table, [ 'id' => 101, 'name' => 'Dummy 1' ] );
				$wpdb->insert( $wpdb->prefix . 'sb_' . $table, [ 'id' => 102, 'name' => 'Dummy 2' ] );
			}
		}
		foreach ( [ 'accounts', 'categories', 'units', 'unit_conversions', 'warehouses', 'positions', 'payroll_components' ] as $table ) {
			$wpdb->insert( $wpdb->prefix . 'sb_' . $table, [ 'id' => 201, 'name' => 'Master tetap' ] );
		}
		$wpdb->insert( $wpdb->prefix . 'sb_audit_logs', [ 'id' => 301, 'action' => 'login', 'object_type' => 'user' ] );
		// Penomoran dokumen sudah berjalan (mis. invoice ke-553).
		$wpdb->tables['wp_sb_document_sequences']['invoice_resmi']['current_number'] = 553;
		$wpdb->tables['wp_sb_document_sequences']['invoice_resmi']['last_period'] = '2026';
	}

	private function operational_total( StagingDataWipe $wipe ): int {
		return array_sum( $wipe->counts() );
	}

	private function test_staging_detection(): void {
		assert( StagingDataWipe::is_staging_site( 'STAGING - Sagara Baja', 'https://sagarabaja.com/' ), 'Judul mengandung STAGING = staging.' );
		assert( StagingDataWipe::is_staging_site( 'Sagara Baja (staging)', 'https://sagarabaja.com/' ), 'Judul mengandung staging huruf kecil = staging.' );
		assert( StagingDataWipe::is_staging_site( 'Sagara Baja', 'https://staging.sagarabaja.com/' ), 'Domain staging.* = staging.' );
		assert( StagingDataWipe::is_staging_site( 'Sagara Baja', 'https://STAGING.sagarabaja.com/' ), 'Domain STAGING.* huruf besar = staging.' );
		assert( ! StagingDataWipe::is_staging_site( 'Sagara Baja', 'https://sagarabaja.com/' ), 'Live judul+domain biasa BUKAN staging.' );
		assert( ! StagingDataWipe::is_staging_site( 'Sagara Baja', 'https://sagarabaja.com/staging/' ), 'Path /staging/ di domain live BUKAN staging.' );
		assert( ! StagingDataWipe::is_staging_site( 'Sagara Baja', 'https://notstaging.sagarabaja.com/' ), 'Subdomain notstaging.* BUKAN staging.' );
		assert( ! StagingDataWipe::is_staging_site( '', '' ), 'Tanpa judul/domain BUKAN staging (fail-closed).' );
		echo "  [PASS] test_wipe_staging_detection\n";
	}

	private function test_capability_owner_admin_only(): void {
		$defs = Roles::get_role_definitions();
		assert( ! empty( $defs[ Roles::ROLE_OWNER ]['caps'][ Capabilities::WIPE_TEST_DATA ] ), 'Owner wajib memegang sb_wipe_test_data.' );
		assert( ! empty( $defs[ Roles::ROLE_ADMIN ]['caps'][ Capabilities::WIPE_TEST_DATA ] ), 'Admin wajib memegang sb_wipe_test_data.' );
		foreach ( [ Roles::ROLE_CASHIER, Roles::ROLE_MARKETING, Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE, Roles::ROLE_EMPLOYEE, Roles::ROLE_DRIVER, Roles::ROLE_KENEK ] as $role ) {
			assert( empty( $defs[ $role ]['caps'][ Capabilities::WIPE_TEST_DATA ] ), "{$role} tidak boleh mengosongkan data uji." );
		}
		echo "  [PASS] test_wipe_capability_owner_admin_only\n";
	}

	private function test_live_rejected_data_intact(): void {
		global $wpdb;
		$this->seed();
		$live = new StagingDataWipe( $wpdb, 'Sagara Baja', 'https://sagarabaja.com/' );
		$before = $this->operational_total( $live );
		assert( $before > 0, 'Fixture operasional terisi.' );

		$thrown = null;
		try { $live->wipe( 'KOSONGKAN' ); } catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null, 'Di live wipe() wajib menolak walau kata konfirmasi benar.' );
		assert( str_contains( $thrown->getMessage(), 'bukan staging' ), 'Penolakan live menyebut bukan staging.' );
		assert( $this->operational_total( $live ) === $before, 'Data live utuh sesudah penolakan.' );

		// Request langsung lewat handler pun ditolak di live, walau
		// pemanggilnya Owner/Admin ber-capability penuh.
		$this->loginCaps( $this->roleCaps( Roles::ROLE_OWNER ), 1 );
		$thrown = null;
		try {
			SelfTestAdmin::process_wipe( [ 'sb_wipe_confirm' => 'KOSONGKAN' ], $live );
		} catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null, 'Handler di live wajib menolak request langsung.' );
		assert( $this->operational_total( $live ) === $before, 'Data live tetap utuh sesudah request langsung ditolak.' );
		echo "  [PASS] test_wipe_live_rejected_data_intact\n";
	}

	private function test_wrong_confirmation_rejected(): void {
		global $wpdb;
		$this->seed();
		$staging = new StagingDataWipe( $wpdb, 'STAGING - Sagara Baja', 'https://staging.sagarabaja.com/' );
		$before = $this->operational_total( $staging );
		foreach ( [ '', 'kosongkan', 'Kosongkan', 'KOSONGKAN ', ' KOSONGKAN', 'HAPUS', 'KOSONGKA' ] as $wrong ) {
			$thrown = null;
			try { $staging->wipe( $wrong ); } catch ( \Throwable $e ) { $thrown = $e; }
			assert( $thrown !== null, "Konfirmasi '{$wrong}' wajib ditolak." );
			assert( $this->operational_total( $staging ) === $before, "Data utuh sesudah konfirmasi '{$wrong}' ditolak." );
		}
		echo "  [PASS] test_wipe_wrong_confirmation_rejected\n";
	}

	private function test_no_capability_rejected(): void {
		global $wpdb;
		$this->seed();
		$staging = new StagingDataWipe( $wpdb, 'STAGING - Sagara Baja', 'https://staging.sagarabaja.com/' );
		$before = $this->operational_total( $staging );
		$this->loginCaps( $this->roleCaps( Roles::ROLE_CASHIER ), 4 );
		$thrown = null;
		try {
			SelfTestAdmin::process_wipe( [ 'sb_wipe_confirm' => 'KOSONGKAN' ], $staging );
		} catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null, 'Tanpa sb_wipe_test_data handler wajib menolak.' );
		assert( $this->operational_total( $staging ) === $before, 'Data utuh sesudah penolakan capability.' );
		echo "  [PASS] test_wipe_no_capability_rejected\n";
	}

	private function test_staging_wipe_zeroes_operational_keeps_rest(): void {
		global $wpdb;
		$this->seed();
		$staging = new StagingDataWipe( $wpdb, 'STAGING - Sagara Baja', 'https://staging.sagarabaja.com/' );
		$counts_before = $staging->counts();
		$this->loginCaps( $this->roleCaps( Roles::ROLE_ADMIN ), 2 );

		$result = SelfTestAdmin::process_wipe( [ 'sb_wipe_confirm' => 'KOSONGKAN' ], $staging );

		// Hasil per kelompok cocok jumlah sebelum + totalnya.
		assert( $result['groups'] === $counts_before, 'Hasil terhapus per kelompok cocok pratinjau.' );
		assert( $result['total'] === array_sum( $counts_before ) && $result['total'] > 0, 'Total terhapus benar.' );
		assert( $result['sequences_reset'] >= 1, 'Penomoran dokumen yang berjalan ikut direset.' );

		// Seluruh data operasional 0 seperti live.
		foreach ( $staging->counts() as $label => $count ) {
			assert( $count === 0, "Kelompok {$label} wajib 0 sesudah pengosongan." );
		}
		foreach ( [ 'products', 'employees', 'sales', 'purchase_orders', 'journals', 'stock_moves', 'sale_returns', 'delivery_notes', 'attendances', 'payroll_periods', 'sales_targets', 'customers', 'suppliers' ] as $table ) {
			assert( count( $wpdb->tables[ 'wp_sb_' . $table ] ?? [] ) === 0, "Tabel {$table} wajib kosong." );
		}

		// Master/konfigurasi utuh.
		foreach ( [ 'accounts', 'categories', 'units', 'unit_conversions', 'warehouses', 'positions', 'payroll_components' ] as $table ) {
			assert( count( $wpdb->tables[ 'wp_sb_' . $table ] ?? [] ) >= 1, "Master {$table} tidak boleh ikut terhapus." );
		}
		// Pengaturan toko + user WP utuh.
		assert( ( $GLOBALS['_mock_options']['sb_settings']['store_phone'] ?? '' ) === '+62 8212 792 0930', 'Pengaturan toko utuh.' );
		assert( count( $GLOBALS['_mock_users'] ) === 2, 'User WordPress utuh.' );
		// Penomoran kembali 0, baris sequence dipertahankan.
		assert( (int) $wpdb->tables['wp_sb_document_sequences']['invoice_resmi']['current_number'] === 0, 'Nomor invoice kembali 0.' );
		assert( ( $wpdb->tables['wp_sb_document_sequences']['invoice_resmi']['last_period'] ?? null ) === null, 'Periode penomoran dibersihkan.' );
		// Audit: baris lama utuh + catatan pengosongan baru tercatat.
		$audit = array_values( $wpdb->tables['wp_sb_audit_logs'] );
		assert( count( $audit ) === 2, 'Audit lama utuh dan pengosongan tercatat satu baris.' );
		$wipe_log = null;
		foreach ( $audit as $row ) {
			if ( ( $row['action'] ?? '' ) === 'wipe_test_data' ) { $wipe_log = $row; }
		}
		assert( $wipe_log !== null, 'Audit log wipe_test_data wajib ada.' );
		$logged = json_decode( (string) ( $wipe_log['new_values'] ?? '' ), true );
		assert( (int) ( $logged['total'] ?? 0 ) === $result['total'], 'Audit mencatat total terhapus.' );
		assert( ( $logged['groups'] ?? null ) === $result['groups'], 'Audit mencatat jumlah per kelompok.' );
		// Riwayat notifikasi dummy bersih, next_id tidak mundur.
		$events = $GLOBALS['_mock_options']['sb_change_events'] ?? [];
		assert( ( $events['events'] ?? null ) === [], 'Riwayat notifikasi data dummy dibersihkan.' );
		assert( (int) ( $events['next_id'] ?? 0 ) >= 50, 'next_id notifikasi dipertahankan agar penanda baca user utuh.' );
		echo "  [PASS] test_wipe_staging_zeroes_operational_keeps_rest\n";
	}

	private function test_ui_only_on_staging_for_owner_admin(): void {
		global $wpdb;
		$this->seed();
		$staging = new StagingDataWipe( $wpdb, 'STAGING - Sagara Baja', 'https://staging.sagarabaja.com/' );
		$live    = new StagingDataWipe( $wpdb, 'Sagara Baja', 'https://sagarabaja.com/' );

		$this->loginCaps( $this->roleCaps( Roles::ROLE_ADMIN ), 2 );
		$html = SelfTestAdmin::render_wipe_section( 'frontend', $staging );
		assert( str_contains( $html, 'Kosongkan Data Uji' ), 'Bagian pengosongan tampil di staging untuk Admin.' );
		assert( str_contains( $html, 'name="sb_wipe_confirm"' ), 'Input ketik KOSONGKAN tampil.' );
		assert( str_contains( $html, 'id="sb-wipe-submit" disabled' ), 'Tombol hapus mulai nonaktif sampai kata diketik persis.' );
		assert( str_contains( $html, "input.value === 'KOSONGKAN'" ), 'JS hanya mengaktifkan tombol untuk kata persis.' );
		assert( SelfTestAdmin::render_wipe_section( 'frontend', $live ) === '', 'Di live bagian pengosongan tidak tampil sama sekali.' );

		$this->loginCaps( $this->roleCaps( Roles::ROLE_CASHIER ), 4 );
		assert( SelfTestAdmin::render_wipe_section( 'frontend', $staging ) === '', 'Tanpa capability bagian pengosongan tidak tampil.' );

		// Lewat halaman Uji Otomatis utuh: judul situs staging dari
		// option blogname (jalur deteksi bawaan) menampilkan bagian
		// ini; judul live menyembunyikannya.
		$this->loginCaps( $this->roleCaps( Roles::ROLE_ADMIN ), 2 );
		$GLOBALS['_mock_options']['blogname'] = 'STAGING - Sagara Baja';
		assert( str_contains( SelfTestAdmin::render_body( 'frontend' ), 'Kosongkan Data Uji' ), 'Halaman Uji Otomatis staging menampilkan Kosongkan Data Uji.' );
		$GLOBALS['_mock_options']['blogname'] = 'Sagara Baja';
		assert( ! str_contains( SelfTestAdmin::render_body( 'frontend' ), 'Kosongkan Data Uji' ), 'Halaman Uji Otomatis live TIDAK menampilkan Kosongkan Data Uji.' );
		echo "  [PASS] test_wipe_ui_only_on_staging_for_owner_admin\n";
	}
}
