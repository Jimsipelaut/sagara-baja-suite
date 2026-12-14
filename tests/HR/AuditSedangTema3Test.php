<?php
namespace SagaraBaja\Tests\Hr;

use SagaraBaja\Modules\Hr\Repositories\EmployeeHistoryRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Payroll\Services\PayrollService;

/**
 * AuditSedangTema3Test — SEDANG Tema 3 audit menyeluruh Naufal
 * (0.17.31): bypass gaji sendiri lewat lepas tautan akun ->
 * ubah base_salary -> tautkan lagi ditutup total; perubahan
 * gaji pokok tercatat audit dengan pelaku.
 */
class AuditSedangTema3Test {
	private EmployeeRepository $employees;
	private int $admin_emp = 0;
	private int $other = 0;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_options'] = [];
		$GLOBALS['_mock_users']   = [
			31 => [ 'roles' => [ 'sb_admin' ], 'display_name' => 'Admin Toko' ],
			32 => [ 'roles' => [ 'sb_owner' ], 'display_name' => 'Owner Toko' ],
		];
		unset( $GLOBALS['_mock_current_user_id'] );
		$GLOBALS['_mock_caps'] = [];

		$this->employees = new EmployeeRepository();
		$this->admin_emp = $this->employees->create( [ 'name' => 'Admin Sendiri', 'position' => 'Admin', 'base_salary' => 5000000, 'user_id' => 31 ] );
		$this->other     = $this->employees->create( [ 'name' => 'Karyawan Lain', 'position' => 'Kasir', 'base_salary' => 2000000 ] );

		try {
			$this->test_bypass_unlink_relink_ditolak();
			$this->test_gaji_tetap_terkunci_sesudah_unlink_owner();
			$this->test_admin_ubah_gaji_orang_lain_beraudit();
		} finally {
			$GLOBALS['_mock_caps']  = [];
			$GLOBALS['_mock_users'] = [];
			unset( $GLOBALS['_mock_current_user_id'] );
		}
	}

	private function asAdmin(): void {
		$GLOBALS['_mock_current_user_id'] = 31;
		$GLOBALS['_mock_caps']            = array_fill_keys( [ 'sb_manage_employees', 'sb_view_employees', 'sb_record_attendance' ], true );
	}

	private function asOwner(): void {
		$GLOBALS['_mock_current_user_id'] = 32;
		$GLOBALS['_mock_caps']            = array_fill_keys( [ 'sb_manage_employees', 'sb_view_employees', 'sb_manage_settings', 'sb_record_attendance' ], true );
	}

	private function expectReject( callable $fn, string $needle, string $message ): void {
		try {
			$fn();
			assert( false, $message );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			assert( str_contains( $e->getMessage(), $needle ), $message . ' Pesan: ' . $e->getMessage() );
		}
	}

	public function test_bypass_unlink_relink_ditolak(): void {
		$this->asAdmin();
		// Langkah 1 bypass lama: lepas tautan sendiri.
		$this->expectReject(
			fn() => $this->employees->update( $this->admin_emp, [ 'user_id' => null ] ),
			'akun login Anda sendiri',
			'Admin tidak boleh melepas tautan akunnya sendiri.'
		);
		// Langkah 2: ubah gaji sendiri (tautan masih utuh).
		$this->expectReject(
			fn() => $this->employees->update( $this->admin_emp, [ 'base_salary' => 9000000 ] ),
			'gaji pokok sendiri',
			'Admin tidak boleh mengubah gaji pokoknya sendiri.'
		);
		// Satu kiriman: lepas tautan + naik gaji sekaligus.
		$this->expectReject(
			fn() => $this->employees->update( $this->admin_emp, [ 'user_id' => null, 'base_salary' => 9000000 ] ),
			'sendiri',
			'Unlink+gaji satu kiriman harus ditolak.'
		);
		// Tautkan akun sendiri ke data karyawan lain / data baru.
		$this->expectReject(
			fn() => $this->employees->update( $this->other, [ 'user_id' => 31 ] ),
			'sudah ditautkan',
			'Admin tidak boleh menautkan akunnya ke data karyawan lain.'
		);
		$this->expectReject(
			fn() => $this->employees->create( [ 'name' => 'Admin Baru', 'position' => 'Admin', 'base_salary' => 9000000, 'user_id' => 31 ] ),
			'sudah ditautkan',
			'Admin tidak boleh membuat data karyawan tertaut akunnya sendiri.'
		);
		$row = $this->employees->find( $this->admin_emp );
		assert( (int) $row['user_id'] === 31 && (int) $row['base_salary'] === 5000000, 'Tautan + gaji Admin harus utuh sesudah bypass ditolak.' );
		echo "  [PASS] test_bypass_unlink_relink_ditolak\n";
	}

	public function test_gaji_tetap_terkunci_sesudah_unlink_owner(): void {
		global $wpdb;
		// Owner melepas tautan Admin (sah) — tercatat riwayat+audit.
		$this->asOwner();
		$this->employees->update( $this->admin_emp, [ 'user_id' => null ] );
		$events = array_column( ( new EmployeeHistoryRepository() )->listByEmployee( $this->admin_emp ), 'event' );
		assert( in_array( EmployeeHistoryRepository::EVENT_ACCOUNT_LINK_CHANGED, $events, true ), 'Perubahan tautan harus tercatat di riwayat karyawan.' );
		$logs  = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}sb_audit_logs", ARRAY_A ) ?: [];
		$found = false;
		foreach ( $logs as $log ) {
			if ( ( $log['action'] ?? '' ) === 'employee_account_link_changed' ) {
				$found = true;
			}
		}
		assert( $found, 'Perubahan tautan harus tercatat di audit log.' );

		// Walau sudah tidak tertaut, Admin tetap tidak bisa
		// mengubah gaji data yang pernah miliknya, dan tidak
		// bisa menautkan akunnya sendiri ke data lain.
		$this->asAdmin();
		$this->expectReject(
			fn() => $this->employees->update( $this->other, [ 'user_id' => 31 ] ),
			'akun login Anda sendiri',
			'Admin tidak boleh menautkan akunnya sendiri ke data karyawan lain.'
		);
		$this->expectReject(
			fn() => $this->employees->create( [ 'name' => 'Admin Baru', 'position' => 'Admin', 'base_salary' => 9000000, 'user_id' => 31 ] ),
			'akun login Anda sendiri',
			'Admin tidak boleh membuat data karyawan baru tertaut akunnya sendiri.'
		);
		$this->expectReject(
			fn() => $this->employees->update( $this->admin_emp, [ 'base_salary' => 9000000 ] ),
			'gaji pokok sendiri',
			'Gaji data bekas tautan sendiri tetap terkunci untuk Admin.'
		);
		$this->expectReject(
			fn() => ( new PayrollService() )->setBaseSalary( $this->admin_emp, 9000000 ),
			'gaji pokok sendiri',
			'Jalur payroll pun tidak boleh mengubah gaji sendiri.'
		);

		// Owner mengubah gaji + menautkan lagi: sah.
		$this->asOwner();
		$this->employees->update( $this->admin_emp, [ 'base_salary' => 5500000 ] );
		$this->employees->update( $this->admin_emp, [ 'user_id' => 31 ] );
		$row = $this->employees->find( $this->admin_emp );
		assert( (int) $row['base_salary'] === 5500000 && (int) $row['user_id'] === 31, 'Owner harus tetap bisa mengubah gaji + menautkan lagi.' );
		echo "  [PASS] test_gaji_tetap_terkunci_sesudah_unlink_owner\n";
	}

	public function test_admin_ubah_gaji_orang_lain_beraudit(): void {
		global $wpdb;
		$this->asAdmin();
		$this->employees->update( $this->other, [ 'base_salary' => 2500000 ] );
		( new PayrollService() )->setBaseSalary( $this->other, 2600000 );
		$row = $this->employees->find( $this->other );
		assert( (int) $row['base_salary'] === 2600000, 'Admin tetap boleh mengubah gaji karyawan lain.' );

		$logs  = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}sb_audit_logs", ARRAY_A ) ?: [];
		$found = [ 'employee_base_salary_changed' => false, 'payroll_set_base_salary' => false ];
		foreach ( $logs as $log ) {
			$action = (string) ( $log['action'] ?? '' );
			if ( isset( $found[ $action ] )
				&& str_contains( (string) ( $log['new_values'] ?? '' ), 'changed_by' )
				&& str_contains( (string) ( $log['new_values'] ?? '' ), '31' ) ) {
				$found[ $action ] = true;
			}
		}
		assert( $found['employee_base_salary_changed'], 'Perubahan gaji via repository harus ber-audit pelaku.' );
		assert( $found['payroll_set_base_salary'], 'Perubahan gaji via payroll harus ber-audit pelaku.' );
		echo "  [PASS] test_admin_ubah_gaji_orang_lain_beraudit\n";
	}
}
