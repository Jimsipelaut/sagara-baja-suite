<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Database\Migrator;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Modules\Hr\Admin\HrAdmin;
use SagaraBaja\Modules\Inventory\Admin\InventoryAdmin;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;

/** wpdb yang insert-nya gagal SQL (false + last_error mentah). */
class ErrorMentahFailingWPDB extends \MockWPDB {
	public function insert( string $table, array $data, ?array $format = null ): int|false {
		$this->last_error = "Unknown column 'kolom_rahasia' in 'field list' ({$table})";
		return false;
	}
}

/** wpdb yang insert-nya melempar TypeError berpesan mentah. */
class ErrorMentahThrowingWPDB extends \MockWPDB {
	public function insert( string $table, array $data, ?array $format = null ): int|false {
		throw new \TypeError( 'detail internal rahasia saat insert ke ' . $table );
	}
}

/**
 * AuditSedangBErrorTest — kelompok SEDANG audit logika 8 Des 2026,
 * batch B butir 4 (0.17.19): error mentah tidak sampai ke user.
 *
 * - Handler seed (karyawan + dummy produk) ber-try/catch: kegagalan
 *   seeder menjadi redirect ?error= berpesan bersih, bukan halaman
 *   error WordPress.
 * - SyncEngine menangkap \Throwable: TypeError menjadi JSON error
 *   bersih (bukan 500 non-JSON), detailnya ke error_log; pesan
 *   domain InvalidArgument/Runtime tetap diteruskan.
 * - Tidak ada pesan exception yang menyertakan $wpdb->last_error
 *   mentah (47 situs lama + WriteGuard + Migrator): detail SQL
 *   hanya ke error_log lewat SafeError.
 * - AuditLogger yang gagal insert mencatat ke error_log dan
 *   mengembalikan false tanpa mengubah hasil operasi utama.
 */
class AuditSedangBErrorTest {

	public function run(): void {
		$this->test_safeerror_dan_writeguard_bersih_tapi_tercatat();
		$this->test_repository_tidak_membocorkan_last_error();
		$this->test_migrator_tidak_membocorkan_last_error();
		$this->test_tidak_ada_last_error_di_pesan_user();
		$this->test_syncengine_throwable_jadi_json_bersih();
		$this->test_handler_seed_gagal_redirect_bersih();
		$this->test_auditlogger_gagal_insert_tercatat_tidak_melempar();
		$this->resetState();
	}

	// ── Bantuan ───────────────────────────────────────────────────────

	private function freshDb(): \MockWPDB {
		global $wpdb;
		$wpdb = new \MockWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		return $wpdb;
	}

	private function resetState(): void {
		$this->freshDb();
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_logged_in'] = false;
		$_POST = [];
		$_REQUEST = [];
	}

	/** @return array{0:string,1:string|false} [file log, nilai ini lama] */
	private function startLogCapture(): array {
		$file = sys_get_temp_dir() . '/sb-error-mentah-' . getmypid() . '-' . uniqid() . '.log';
		$prev = ini_set( 'error_log', $file );
		ini_set( 'log_errors', '1' );
		return [ $file, $prev ];
	}

	private function stopLogCapture( array $capture ): string {
		[ $file, $prev ] = $capture;
		ini_set( 'error_log', $prev === false ? '' : (string) $prev );
		$contents = file_exists( $file ) ? (string) file_get_contents( $file ) : '';
		if ( file_exists( $file ) ) {
			unlink( $file );
		}
		return $contents;
	}

	// ── 1. SafeError + WriteGuard ─────────────────────────────────────

	private function test_safeerror_dan_writeguard_bersih_tapi_tercatat(): void {
		$wpdb = $this->freshDb();
		$wpdb->last_error = "Unknown column 'kolom_rahasia' in 'field list'";

		$capture = $this->startLogCapture();
		$e = SafeError::dbException( $wpdb, 'Gagal menyimpan data uji:' );
		$log = $this->stopLogCapture( $capture );
		assert( $e->getMessage() === 'Gagal menyimpan data uji.', 'Pesan dbException harus bersih. Dapat: ' . $e->getMessage() );
		assert( ! str_contains( $e->getMessage(), 'kolom_rahasia' ), 'Pesan dbException tidak boleh memuat last_error.' );
		assert( str_contains( $log, 'kolom_rahasia' ), 'Detail SQL harus tercatat di error_log.' );

		$capture = $this->startLogCapture();
		$thrown = null;
		try {
			WriteGuard::mustSucceed( false, $wpdb, 'Gagal memperbarui status uji' );
		} catch ( \RuntimeException $ex ) {
			$thrown = $ex;
		}
		$log = $this->stopLogCapture( $capture );
		assert( $thrown !== null && $thrown->getMessage() === 'Gagal memperbarui status uji.', 'WriteGuard mustSucceed harus berpesan bersih.' );
		assert( str_contains( $log, 'kolom_rahasia' ), 'WriteGuard harus mencatat detail SQL ke error_log.' );

		// mustAffect 0 baris = race, bukan error SQL: pesan bersih.
		$thrown = null;
		try {
			WriteGuard::mustAffect( 0, $wpdb, 'Gagal mengubah status uji' );
		} catch ( \RuntimeException $ex ) {
			$thrown = $ex;
		}
		assert( $thrown !== null && $thrown->getMessage() === 'Gagal mengubah status uji.', 'WriteGuard mustAffect 0 harus berpesan bersih.' );
		assert( WriteGuard::mustSucceed( 0, $wpdb, 'Tidak dipakai' ) === 0, 'mustSucceed menerima 0.' );

		// publicMessage: domain diteruskan, Throwable lain diganti umum.
		assert( SafeError::publicMessage( new \InvalidArgumentException( 'Stok tidak cukup.' ), 'Umum.' ) === 'Stok tidak cukup.', 'Pesan validasi harus diteruskan.' );
		assert( SafeError::publicMessage( new \TypeError( 'rahasia tipe' ), 'Umum.' ) === 'Umum.', 'TypeError harus diganti pesan umum.' );
		echo "  [PASS] test_safeerror_dan_writeguard_bersih_tapi_tercatat\n";
	}

	// ── 2. Repository representatif + pindai sistematis ──────────────

	private function test_repository_tidak_membocorkan_last_error(): void {
		global $wpdb;
		$wpdb = new ErrorMentahFailingWPDB();
		$GLOBALS['wpdb'] = $wpdb;

		$capture = $this->startLogCapture();
		$thrown = null;
		try {
			( new SupplierRepository( $wpdb ) )->create( [ 'code' => 'SUP-UJI', 'name' => 'Supplier Uji' ] );
		} catch ( \RuntimeException $ex ) {
			$thrown = $ex;
		}
		$log = $this->stopLogCapture( $capture );
		assert( $thrown !== null, 'Insert gagal harus melempar RuntimeException.' );
		assert( $thrown->getMessage() === 'Gagal menyimpan supplier.', 'Pesan repository harus bersih. Dapat: ' . $thrown->getMessage() );
		assert( str_contains( $log, 'kolom_rahasia' ), 'Detail SQL repository harus ke error_log.' );
		echo "  [PASS] test_repository_tidak_membocorkan_last_error\n";
	}

	private function test_migrator_tidak_membocorkan_last_error(): void {
		$wpdb = $this->freshDb();
		$dir = sys_get_temp_dir() . '/sb-migrator-error-' . getmypid();
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}
		file_put_contents( $dir . '/Migration_951_GagalSql.php', <<<'PHP'
<?php
namespace SagaraBaja\Core\Database\Migrations;
class Migration_951_GagalSql {
	private \wpdb $wpdb;
	private string $prefix;
	public function __construct( \wpdb $wpdb, string $prefix ) { $this->wpdb = $wpdb; $this->prefix = $prefix; }
	public function up(): void { $this->wpdb->last_error = "Unknown column 'kolom_rahasia' in 'field list'"; }
}
PHP );

		$capture = $this->startLogCapture();
		$thrown = null;
		try {
			( new Migrator( $wpdb, $dir ) )->run();
		} catch ( \RuntimeException $ex ) {
			$thrown = $ex;
		}
		$log = $this->stopLogCapture( $capture );
		assert( $thrown !== null, 'Migrasi gagal SQL harus tetap gagal keras.' );
		assert( str_contains( $thrown->getMessage(), 'Migration_951_GagalSql' ), 'Pesan migrasi harus menyebut nama migrasi.' );
		assert( ! str_contains( $thrown->getMessage(), 'kolom_rahasia' ), 'Pesan migrasi tidak boleh memuat SQL mentah.' );
		assert( str_contains( $log, 'kolom_rahasia' ), 'Detail SQL migrasi harus ke error_log.' );
		$wpdb->last_error = '';
		echo "  [PASS] test_migrator_tidak_membocorkan_last_error\n";
	}

	private function test_tidak_ada_last_error_di_pesan_user(): void {
		// Pindai sistematis seluruh core/ + modules/: tidak ada baris
		// throw/wp_die/JSON/redirect-error yang menyertakan last_error.
		// Sisa pemakaian last_error yang sah: deteksi 'Duplicate'
		// internal dan pemeriksaan untuk dicatat ke error_log.
		$root = dirname( __DIR__, 2 );
		$offenders = [];
		foreach ( [ 'core', 'modules' ] as $dir ) {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/' . $dir ) );
			foreach ( $it as $file ) {
				if ( ! $file->isFile() || $file->getExtension() !== 'php' ) {
					continue;
				}
				foreach ( file( $file->getPathname() ) as $i => $line ) {
					if ( str_contains( $line, 'last_error' )
						&& preg_match( '/throw|wp_die|wp_send_json|getMessage/', $line ) ) {
						$offenders[] = $file->getPathname() . ':' . ( $i + 1 );
					}
				}
			}
		}
		assert( $offenders === [], 'last_error masih masuk pesan user di: ' . implode( ', ', $offenders ) );

		// Kedua handler seed + SyncEngine menangkap Throwable.
		$hr = (string) file_get_contents( $root . '/modules/hr/Admin/HrAdmin.php' );
		$inv = (string) file_get_contents( $root . '/modules/inventory/Admin/InventoryAdmin.php' );
		$sync = (string) file_get_contents( $root . '/core/Frontend/SyncEngine.php' );
		assert( str_contains( $hr, 'catch ( \\Throwable $e )' ), 'Handler seed karyawan harus menangkap Throwable.' );
		assert( str_contains( $inv, 'catch ( \\Throwable $e )' ), 'Handler seed dummy harus menangkap Throwable.' );
		assert( substr_count( $sync, 'catch ( \\Throwable $e )' ) >= 4, 'SyncEngine harus menangkap Throwable di semua endpoint + handler form.' );
		assert( ! str_contains( $sync, 'catch ( \\InvalidArgumentException | \\RuntimeException' ), 'SyncEngine tidak boleh lagi hanya menangkap InvalidArgument|Runtime.' );
		echo "  [PASS] test_tidak_ada_last_error_di_pesan_user\n";
	}

	// ── 3. SyncEngine ─────────────────────────────────────────────────

	private function test_syncengine_throwable_jadi_json_bersih(): void {
		$this->freshDb();
		$GLOBALS['_mock_caps'] = [ 'uji_cap' => true ];
		$GLOBALS['_mock_logged_in'] = true;
		$_REQUEST['_wpnonce'] = 'nonce-aksi_uji';
		$_POST = [];

		// TypeError -> JSON error bersih + detail ke log.
		$capture = $this->startLogCapture();
		$payload = null;
		try {
			SyncEngine::handle_ajax( 'uji_cap', 'aksi_uji', static function (): array {
				throw new \TypeError( 'detail internal rahasia' );
			} );
		} catch ( \SB_Test_Json_Exception $e ) {
			$payload = $e->payload;
		}
		$log = $this->stopLogCapture( $capture );
		assert( $payload !== null && $payload['success'] === false, 'TypeError harus dijawab JSON error, bukan 500 non-JSON.' );
		assert( ! str_contains( (string) $payload['data']['message'], 'rahasia' ), 'Pesan JSON tidak boleh memuat detail TypeError.' );
		assert( str_contains( $log, 'detail internal rahasia' ), 'Detail TypeError harus ke error_log.' );

		// Pesan domain Runtime diteruskan apa adanya.
		$payload = null;
		try {
			SyncEngine::handle_ajax( 'uji_cap', 'aksi_uji', static function (): array {
				throw new \RuntimeException( 'Stok tidak cukup.' );
			} );
		} catch ( \SB_Test_Json_Exception $e ) {
			$payload = $e->payload;
		}
		assert( $payload !== null && $payload['data']['message'] === 'Stok tidak cukup.', 'Pesan domain harus diteruskan ke JSON.' );

		// Jalur sukses tetap sukses (payload dibangun di dalam try,
		// wp_send_json_success di luar try).
		$payload = null;
		try {
			SyncEngine::handle_ajax( 'uji_cap', 'aksi_uji', static fn(): array => [ 'message' => 'Tersimpan uji.' ] );
		} catch ( \SB_Test_Json_Exception $e ) {
			$payload = $e->payload;
		}
		assert( $payload !== null && $payload['success'] === true && $payload['data']['message'] === 'Tersimpan uji.', 'Jalur sukses SyncEngine harus tetap bekerja.' );

		// Endpoint versi data tetap sukses untuk staf sinkron ber-nonce
		// (0.17.19 batch B butir 3: login saja tidak cukup).
		$GLOBALS['_mock_caps'] = [ 'sb_view_sales' => true ];
		$_POST = [ '_ajax_nonce' => wp_create_nonce( SyncEngine::NONCE_ACTION ) ];
		$payload = null;
		try {
			SyncEngine::ajax_versions();
		} catch ( \SB_Test_Json_Exception $e ) {
			$payload = $e->payload;
		}
		assert( $payload !== null && $payload['success'] === true, 'ajax_versions harus tetap sukses.' );
		echo "  [PASS] test_syncengine_throwable_jadi_json_bersih\n";
	}

	// ── 4. Handler seed ───────────────────────────────────────────────

	private function test_handler_seed_gagal_redirect_bersih(): void {
		global $wpdb;

		// Seed karyawan: insert melempar TypeError -> redirect ?error=
		// berpesan umum, bukan halaman error / pesan mentah.
		$wpdb = new ErrorMentahThrowingWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		$GLOBALS['_mock_caps'] = [ 'sb_manage_employees' => true ];
		$_REQUEST = [ 'sb_seed_employees_nonce' => 'nonce-sb_seed_employees_action' ];
		$_POST = [];

		$capture = $this->startLogCapture();
		$url = null;
		try {
			HrAdmin::handle_seed_employees();
		} catch ( \SB_Test_Redirect_Exception $e ) {
			$url = $e->url;
		}
		$log = $this->stopLogCapture( $capture );
		assert( $url !== null, 'Handler seed karyawan yang gagal harus redirect, bukan melempar.' );
		assert( str_contains( $url, 'page=sb-employees' ) && str_contains( $url, 'error=' ), 'Redirect seed karyawan harus ke daftar dengan ?error=. Dapat: ' . $url );
		assert( ! str_contains( urldecode( $url ), 'rahasia' ), 'Pesan redirect seed tidak boleh memuat detail mentah.' );
		assert( str_contains( urldecode( $url ), 'Gagal memuat data contoh karyawan' ), 'Pesan redirect seed harus bersih dan jelas.' );
		assert( str_contains( $log, 'detail internal rahasia' ), 'Detail kegagalan seed harus ke error_log.' );

		// Seed dummy produk: pola yang sama.
		$wpdb = new ErrorMentahThrowingWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		$GLOBALS['_mock_caps'] = [ 'sb_manage_products' => true ];
		$_REQUEST = [ 'sb_seed_dummy_nonce' => 'nonce-sb_seed_dummy_action' ];

		$capture = $this->startLogCapture();
		$url = null;
		try {
			InventoryAdmin::handle_seed_dummy();
		} catch ( \SB_Test_Redirect_Exception $e ) {
			$url = $e->url;
		}
		$log = $this->stopLogCapture( $capture );
		assert( $url !== null, 'Handler seed dummy yang gagal harus redirect, bukan melempar.' );
		assert( str_contains( $url, 'page=sb-products' ) && str_contains( $url, 'error=' ), 'Redirect seed dummy harus ke daftar produk dengan ?error=. Dapat: ' . $url );
		assert( ! str_contains( urldecode( $url ), 'rahasia' ), 'Pesan redirect seed dummy tidak boleh memuat detail mentah.' );
		assert( str_contains( $log, 'detail internal rahasia' ), 'Detail kegagalan seed dummy harus ke error_log.' );
		echo "  [PASS] test_handler_seed_gagal_redirect_bersih\n";
	}

	// ── 5. AuditLogger ────────────────────────────────────────────────

	private function test_auditlogger_gagal_insert_tercatat_tidak_melempar(): void {
		// Insert gagal SQL: false + tercatat, operasi utama tidak berubah.
		$failing = new ErrorMentahFailingWPDB();
		$capture = $this->startLogCapture();
		$result = ( new AuditLogger( $failing ) )->record( 'void_sale', 'sale', 'INV-UJI' );
		$log = $this->stopLogCapture( $capture );
		assert( $result === false, 'AuditLogger gagal insert harus mengembalikan false.' );
		assert( str_contains( $log, 'void_sale' ) && str_contains( $log, 'kolom_rahasia' ), 'Kegagalan audit harus tercatat di error_log beserta detail SQL.' );

		// Insert melempar TypeError: tetap false + tercatat, tidak melempar.
		$throwing = new ErrorMentahThrowingWPDB();
		$capture = $this->startLogCapture();
		$result = ( new AuditLogger( $throwing ) )->record( 'lock_payroll', 'payroll', '2026-12' );
		$log = $this->stopLogCapture( $capture );
		assert( $result === false, 'AuditLogger yang insert-nya melempar harus mengembalikan false.' );
		assert( str_contains( $log, 'lock_payroll' ) && str_contains( $log, 'detail internal rahasia' ), 'Throwable audit harus tercatat di error_log.' );

		// Jalur sukses tidak berubah.
		$wpdb = $this->freshDb();
		$id = ( new AuditLogger( $wpdb ) )->record( 'create_sale', 'sale', 'INV-UJI-2' );
		assert( $id > 0, 'AuditLogger sukses harus tetap mengembalikan id.' );
		echo "  [PASS] test_auditlogger_gagal_insert_tercatat_tidak_melempar\n";
	}
}
