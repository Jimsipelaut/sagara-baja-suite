<?php
namespace SagaraBaja\Tests\Core;

use SagaraBaja\Core\Auth\AccessControl;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_017_PayrollPayableAccount;
use SagaraBaja\Core\Database\Migrations\Migration_027_PayrollDeductionAccounts;
use SagaraBaja\Core\Database\Migrator;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Plugin;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PayablePaymentService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;

/**
 * AuditT10T2T1Test — perbaikan T10 + T2 + T1 audit logika
 * 8 Des 2026 (0.17.14).
 *
 * T10: migrasi yang gagal SQL tidak dicatat terpasang dan run()
 * berhenti keras; pending_migrations() melaporkan yang tertunda;
 * banner penjaga skema tampil saat ada yang tertunda dan hilang
 * sesudah tercatat; update karyawan/pelanggan yang gagal SQL
 * melempar error (bukan notifikasi "berhasil" senyap).
 * T2: sb_driver/sb_kenek + peran kustom Jabatan terkunci wp-admin.
 * T1: pembayaran hutang gaji/BPJS/PPh 21 sebagian & penuh, jurnal
 * seimbang, overpay ditolak, periode terkunci ditolak.
 */
class AuditT10T2T1Test {

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_filters'] = [];
		$GLOBALS['_mock_caps']    = [];
		$GLOBALS['_mock_options'] = [];

		$this->test_migrasi_gagal_tidak_tercatat();
		$this->test_pending_dan_banner_penjaga_skema();
		$this->test_update_gagal_sql_melempar_error();
		$this->test_driver_kenek_jabatan_terkunci();
		$this->test_bayar_hutang_sebagian_dan_penuh();
		$this->test_bayar_hutang_overpay_ditolak();
		$this->test_bayar_hutang_periode_terkunci_ditolak();
	}

	// ── T10: migrasi gagal keras ─────────────────────────────────────

	/**
	 * Direktori migrasi sementara berisi satu migrasi baik dan satu
	 * migrasi yang up()-nya meninggalkan last_error (SQL gagal).
	 */
	private function temp_migrations_dir(): string {
		$dir = sys_get_temp_dir() . '/sb-migrator-test-' . getmypid();
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}
		file_put_contents( $dir . '/Migration_901_Baik.php', <<<'PHP'
<?php
namespace SagaraBaja\Core\Database\Migrations;
class Migration_901_Baik {
	private \wpdb $wpdb;
	private string $prefix;
	public function __construct( \wpdb $wpdb, string $prefix ) { $this->wpdb = $wpdb; $this->prefix = $prefix; }
	public function up(): void { $this->wpdb->last_error = ''; }
}
PHP );
		file_put_contents( $dir . '/Migration_902_Gagal.php', <<<'PHP'
<?php
namespace SagaraBaja\Core\Database\Migrations;
class Migration_902_Gagal {
	private \wpdb $wpdb;
	private string $prefix;
	public function __construct( \wpdb $wpdb, string $prefix ) { $this->wpdb = $wpdb; $this->prefix = $prefix; }
	public function up(): void { $this->wpdb->last_error = "Unknown column 'created_by' in 'field list'"; }
}
PHP );
		return $dir;
	}

	private function test_migrasi_gagal_tidak_tercatat(): void {
		global $wpdb;
		$wpdb->reset();
		$dir      = $this->temp_migrations_dir();
		$migrator = new Migrator( $wpdb, $dir );

		assert(
			$migrator->pending_migrations() === [ 'Migration_901_Baik', 'Migration_902_Gagal' ],
			'Kedua migrasi contoh harus tertunda sebelum run().'
		);

		$thrown = null;
		try {
			$migrator->run();
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'run() harus berhenti keras saat migrasi gagal SQL.' );
		assert( str_contains( $thrown->getMessage(), 'Migration_902_Gagal' ), 'Pesan error harus menyebut migrasi yang gagal. Dapat: ' . $thrown->getMessage() );
		// Batch error mentah (0.17.19): pesan SQL mentah TIDAK lagi
		// disertakan ke pesan exception (detailnya ke error_log,
		// dibuktikan AuditSedangBErrorTest); nama migrasinya tetap.
		assert( ! str_contains( $thrown->getMessage(), "Unknown column 'created_by'" ), 'Pesan error tidak boleh menyertakan pesan SQL mentah.' );

		$applied = $migrator->get_applied_migrations();
		assert( in_array( 'Migration_901_Baik', $applied, true ), 'Migrasi baik sebelum yang gagal tetap tercatat.' );
		assert( ! in_array( 'Migration_902_Gagal', $applied, true ), 'Migrasi gagal TIDAK boleh tercatat terpasang.' );
		assert( $migrator->pending_migrations() === [ 'Migration_902_Gagal' ], 'Migrasi gagal tetap tertunda untuk dicoba lagi.' );

		// Percobaan ulang (aktivasi berikutnya) mencoba lagi migrasi
		// yang sama — bukan melewatinya.
		$wpdb->last_error = '';
		$thrown2 = null;
		try {
			$migrator->run();
		} catch ( \RuntimeException $e ) {
			$thrown2 = $e;
		}
		assert( $thrown2 !== null, 'Aktivasi berikutnya harus mencoba lagi migrasi yang gagal.' );
		$wpdb->last_error = '';
		echo "  [PASS] test_migrasi_gagal_tidak_tercatat\n";
	}

	private function test_pending_dan_banner_penjaga_skema(): void {
		global $wpdb;
		// Keadaan dari tes sebelumnya: Migration_902_Gagal tertunda di
		// tabel pelacak mock, TAPI banner membaca direktori migrasi
		// plugin asli — jadi untuk banner, kosongkan pelacak agar
		// migrasi asli tertunda, lalu catat semuanya.
		$wpdb->reset();
		$GLOBALS['_mock_caps'] = [ 'activate_plugins' => true ];

		ob_start();
		Plugin::schema_guard_notice();
		$banner = (string) ob_get_clean();
		assert( str_contains( $banner, 'skema database tertinggal' ), 'Banner harus tampil saat ada migrasi tertunda. Dapat: ' . $banner );
		assert( str_contains( $banner, 'nonaktifkan semua plugin peran' ) && str_contains( $banner, 'aktifkan Sagara Baja Core' ), 'Banner harus menyebut urutan peran dulu, baru Core (audit B).' );
		assert( str_contains( $banner, 'Migration_001_Initial_Core' ), 'Banner harus mendaftar migrasi tertunda.' );

		// Catat semua migrasi asli sebagai terpasang → banner hilang.
		$migrator = new Migrator( $wpdb );
		foreach ( $migrator->available_migrations() as $name ) {
			$wpdb->insert( 'wp_sb_schema_versions', [ 'version' => $name, 'applied_at' => '2026-12-08 00:00:00' ] );
		}
		assert( $migrator->pending_migrations() === [], 'Sesudah semua tercatat, tidak ada migrasi tertunda.' );

		ob_start();
		Plugin::schema_guard_notice();
		$banner2 = (string) ob_get_clean();
		assert( $banner2 === '', 'Banner harus hilang sesudah migrasi tercatat (aktivasi ulang).' );

		// Tanpa capability pengelola, banner tidak ditampilkan.
		$wpdb->reset();
		$GLOBALS['_mock_caps'] = [ 'sb_record_attendance' => true ];
		ob_start();
		Plugin::schema_guard_notice();
		$banner3 = (string) ob_get_clean();
		assert( $banner3 === '', 'Banner hanya untuk pengelola situs.' );
		$GLOBALS['_mock_caps'] = [];
		echo "  [PASS] test_pending_dan_banner_penjaga_skema\n";
	}

	private function test_update_gagal_sql_melempar_error(): void {
		global $wpdb;
		$wpdb->reset();

		$employees = new EmployeeRepository();
		$emp_id    = $employees->create( [ 'name' => 'Budi Santoso', 'position' => 'Driver' ] );
		$customers = new CustomerRepository( $wpdb );
		$cust_id   = $customers->create( [ 'code' => 'PLG-T10', 'name' => 'Toko Uji' ] );

		// wpdb yang update()-nya gagal SQL (false + last_error),
		// meniru skema tertinggal.
		$failing = new class extends \MockWPDB {
			public function update( string $table, array $data, array $where, ?array $format = null, ?array $where_format = null ): int|false {
				$this->last_error = "Unknown column 'user_id' in 'field list'";
				return false;
			}
		};
		$failing->tables = $wpdb->tables;

		$thrown = false;
		try {
			( new EmployeeRepository( $failing ) )->update( $emp_id, [ 'name' => 'Budi Berubah' ] );
		} catch ( \RuntimeException $e ) {
			$thrown = str_contains( $e->getMessage(), 'Gagal mengubah data karyawan' );
		}
		assert( $thrown, 'Update karyawan yang gagal SQL harus melempar RuntimeException.' );

		$thrown = false;
		try {
			( new CustomerRepository( $failing ) )->update( $cust_id, [ 'name' => 'Toko Berubah' ] );
		} catch ( \RuntimeException $e ) {
			$thrown = str_contains( $e->getMessage(), 'Gagal mengubah data pelanggan' );
		}
		assert( $thrown, 'Update pelanggan yang gagal SQL harus melempar RuntimeException.' );

		// Update normal tetap jalan.
		$employees->update( $emp_id, [ 'name' => 'Budi Berubah' ] );
		assert( $employees->find( $emp_id )['name'] === 'Budi Berubah', 'Update karyawan normal tetap tersimpan.' );
		echo "  [PASS] test_update_gagal_sql_melempar_error\n";
	}

	// ── T2: kunci wp-admin ───────────────────────────────────────────

	private function test_driver_kenek_jabatan_terkunci(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_filters'] = [];

		assert( AccessControl::user_is_locked( [ Roles::ROLE_DRIVER ] ), 'Driver harus terkunci dari wp-admin.' );
		assert( AccessControl::user_is_locked( [ Roles::ROLE_KENEK ] ), 'Kenek harus terkunci dari wp-admin.' );
		assert( AccessControl::should_block_access( [ Roles::ROLE_DRIVER ], [ 'pagenow' => 'admin.php' ] ), 'Driver membuka admin.php harus diblokir.' );
		assert( ! AccessControl::user_is_locked( [ Roles::ROLE_DRIVER, Roles::ROLE_OWNER ] ), 'Driver + owner sekaligus tetap lolos (istimewa menang).' );

		// Peran kustom master Jabatan ikut terkunci.
		$wpdb->insert( 'wp_sb_positions', [
			'name' => 'Mandor', 'slug' => 'sb_mandor', 'role_key' => 'sb_mandor', 'is_builtin' => 0,
		] );
		assert( in_array( 'sb_mandor', AccessControl::locked_roles(), true ), 'Peran jabatan kustom harus ada di daftar kunci.' );
		assert( AccessControl::user_is_locked( [ 'sb_mandor' ] ), 'Pemegang peran jabatan kustom harus terkunci dari wp-admin.' );
		assert( ! AccessControl::user_is_locked( [ 'sb_mandor', 'administrator' ] ), 'Jabatan kustom + administrator tetap lolos.' );
		echo "  [PASS] test_driver_kenek_jabatan_terkunci\n";
	}

	// ── T1: bayar hutang gaji & titipan ──────────────────────────────

	/** @return array{0: JournalService, 1: PayablePaymentService} */
	private function accounting_setup(): array {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_017_PayrollPayableAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_027_PayrollDeductionAccounts( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$journal = new JournalService( $wpdb, new NumberingService( $wpdb ) );

		// Modal masuk ke Bank + hutang gaji/BPJS/PPh dari kunci gaji.
		$journal->post( 'manual', 901, '2026-12-01', [
			[ 'account_code' => '1102', 'debit' => 50000000, 'credit' => 0 ],
			[ 'account_code' => '3101', 'debit' => 0, 'credit' => 50000000 ],
		], 'Setoran modal', 1 );
		$journal->post( 'payroll_lock', 902, '2026-12-05', [
			[ 'account_code' => '5101', 'debit' => 12000000, 'credit' => 0 ],
			[ 'account_code' => '2102', 'debit' => 0, 'credit' => 10000000 ],
			[ 'account_code' => '2103', 'debit' => 0, 'credit' => 1200000 ],
			[ 'account_code' => '2104', 'debit' => 0, 'credit' => 800000 ],
		], 'Kunci gaji Desember', 1 );

		return [ $journal, new PayablePaymentService( $wpdb, $journal ) ];
	}

	private function outstanding( PayablePaymentService $payables, string $code ): int {
		foreach ( $payables->payableBalances() as $entry ) {
			if ( (string) $entry['account']['code'] === $code ) {
				return (int) $entry['outstanding'];
			}
		}
		assert( false, "Akun {$code} harus ada di payableBalances()." );
		return 0;
	}

	private function test_bayar_hutang_sebagian_dan_penuh(): void {
		[ $journal, $payables ] = $this->accounting_setup();

		assert( $this->outstanding( $payables, '2102' ) === 10000000, 'Sisa Hutang Gaji awal harus Rp10.000.000.' );
		assert( $this->outstanding( $payables, '2103' ) === 1200000, 'Sisa Hutang BPJS awal harus Rp1.200.000.' );
		assert( $this->outstanding( $payables, '2104' ) === 800000, 'Sisa Hutang PPh 21 awal harus Rp800.000.' );

		// Bayar sebagian gaji dari Bank.
		$j1 = $payables->recordPayment( [
			'date' => '2026-12-08', 'account_code' => '2102', 'amount' => 6000000,
			'source' => 'bank', 'description' => 'Gaji Desember tahap 1', 'created_by' => 1,
		] );
		$debit = array_sum( array_column( $j1['lines'], 'debit' ) );
		$credit = array_sum( array_column( $j1['lines'], 'credit' ) );
		assert( $debit === 6000000 && $credit === 6000000, 'Jurnal pembayaran harus seimbang Rp6.000.000.' );
		assert( $this->outstanding( $payables, '2102' ) === 4000000, 'Sisa Hutang Gaji sesudah bayar sebagian harus Rp4.000.000.' );

		// Lunasi sisanya + BPJS + PPh penuh.
		$payables->recordPayment( [
			'date' => '2026-12-08', 'account_code' => '2102', 'amount' => 4000000,
			'source' => 'bank', 'description' => 'Gaji Desember tahap 2', 'created_by' => 1,
		] );
		$payables->recordPayment( [
			'date' => '2026-12-08', 'account_code' => '2103', 'amount' => 1200000,
			'source' => 'bank', 'description' => 'Setor BPJS Desember', 'created_by' => 1,
		] );
		$payables->recordPayment( [
			'date' => '2026-12-08', 'account_code' => '2104', 'amount' => 800000,
			'source' => 'kas', 'description' => 'Setor PPh 21 Desember', 'created_by' => 1,
		] );
		assert( $this->outstanding( $payables, '2102' ) === 0, 'Hutang Gaji harus lunas.' );
		assert( $this->outstanding( $payables, '2103' ) === 0, 'Hutang BPJS harus lunas.' );
		assert( $this->outstanding( $payables, '2104' ) === 0, 'Hutang PPh 21 harus lunas.' );

		// Bank berkurang persis pembayaran dari bank; audit tercatat.
		$bank = $journal->getAccountByCode( '1102' );
		assert( $journal->accountBalance( (int) $bank['id'] ) === 50000000 - 11200000, 'Saldo Bank harus berkurang sebesar pembayaran dari bank.' );
		global $wpdb;
		$audit_actions = array_column( $wpdb->tables['wp_sb_audit_logs'] ?? [], 'action' );
		assert( in_array( 'payable_payment', $audit_actions, true ), 'Pembayaran hutang harus tercatat di audit log.' );
		assert( count( $payables->listPayments() ) === 4, 'Empat jurnal pembayaran harus terdaftar.' );
		echo "  [PASS] test_bayar_hutang_sebagian_dan_penuh\n";
	}

	private function test_bayar_hutang_overpay_ditolak(): void {
		[ , $payables ] = $this->accounting_setup();

		$thrown = false;
		try {
			$payables->recordPayment( [
				'date' => '2026-12-08', 'account_code' => '2103', 'amount' => 1200001,
				'source' => 'bank', 'description' => 'Setor BPJS kelebihan', 'created_by' => 1,
			] );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = str_contains( $e->getMessage(), 'melebihi sisa' );
		}
		assert( $thrown, 'Overpay di atas sisa hutang harus ditolak.' );
		assert( $this->outstanding( $payables, '2103' ) === 1200000, 'Sisa hutang tidak berubah sesudah overpay ditolak.' );

		// Akun di luar daftar (Hutang Usaha) juga ditolak jalur ini.
		$thrown = false;
		try {
			$payables->recordPayment( [
				'date' => '2026-12-08', 'account_code' => '2101', 'amount' => 1000,
				'source' => 'kas', 'description' => 'Bayar supplier lewat jalur salah', 'created_by' => 1,
			] );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Akun selain 2102/2103/2104 harus ditolak.' );
		echo "  [PASS] test_bayar_hutang_overpay_ditolak\n";
	}

	private function test_bayar_hutang_periode_terkunci_ditolak(): void {
		global $wpdb;
		[ , $payables ] = $this->accounting_setup();

		// Periode sampai 2026-12-31 ditutup.
		$wpdb->insert( 'wp_sb_period_closes', [
			'period_end' => '2026-12-31', 'closing_journal_id' => null, 'closed_by' => 1,
		] );

		$thrown = false;
		try {
			$payables->recordPayment( [
				'date' => '2026-12-08', 'account_code' => '2102', 'amount' => 1000000,
				'source' => 'bank', 'description' => 'Gaji di periode terkunci', 'created_by' => 1,
			] );
		} catch ( \RuntimeException $e ) {
			$thrown = str_contains( $e->getMessage(), 'ditutup' );
		}
		assert( $thrown, 'Pembayaran bertanggal periode terkunci harus ditolak.' );
		assert( $this->outstanding( $payables, '2102' ) === 10000000, 'Sisa hutang tidak berubah sesudah penolakan periode.' );

		// Tanggal sesudah kunci tetap bisa.
		$payables->recordPayment( [
			'date' => '2027-01-05', 'account_code' => '2102', 'amount' => 1000000,
			'source' => 'bank', 'description' => 'Gaji dibayar Januari', 'created_by' => 1,
		] );
		assert( $this->outstanding( $payables, '2102' ) === 9000000, 'Pembayaran sesudah periode terkunci harus jalan.' );
		echo "  [PASS] test_bayar_hutang_periode_terkunci_ditolak\n";
	}
}
