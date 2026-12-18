<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\MigrationWpdb;
use SagaraBaja\Core\Database\Transaction;

/** wpdb palsu: query mengandung 'GAGAL' gagal SQL, sisanya sukses. */
class AuditT11FailingWPDB extends \MockWPDB {
	public function query( string $query ): int|false {
		$this->queries[] = $query;
		if ( str_contains( $query, 'GAGAL' ) ) {
			$this->last_error = "Unknown column 'kolom_x' in 'field list'";
			return false;
		}
		$this->last_error = '';
		return 1;
	}
}

/**
 * AuditT11T12Test — fondasi T-11/T-12 audit menyeluruh Naufal
 * (0.17.27): error statement migrasi mana pun menghentikan
 * migrasi (tidak tertelan statement sukses sesudahnya), dan
 * helper transaksi melempar exception bila START/COMMIT/
 * ROLLBACK gagal.
 */
class AuditT11T12Test {
	public function run(): void {
		$this->test_t11_error_statement_awal_menghentikan_migrasi();
		$this->test_t12_start_commit_rollback_gagal_melempar();
	}

	private function test_t11_error_statement_awal_menghentikan_migrasi(): void {
		$inner   = new AuditT11FailingWPDB();
		$wrapped = new MigrationWpdb( $inner );

		// Statement pertama gagal, kedua (yang dulu menelan
		// errornya) tidak boleh pernah jalan.
		$thrown = null;
		try {
			$wrapped->query( 'ALTER TABLE GAGAL ADD COLUMN x INT' );
			$wrapped->query( 'CREATE TABLE sukses (id INT)' );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T-11: error statement migrasi harus melempar' );
		assert( ! str_contains( $thrown->getMessage(), 'kolom_x' ), 'T-11: pesan tidak memuat SQL mentah' );
		assert( count( $inner->queries ) === 1, 'T-11: statement sesudah yang gagal tidak jalan' );

		// Statement sukses biasa lewat tanpa exception.
		$wrapped->query( 'CREATE TABLE sukses (id INT)' );
		assert( count( $inner->queries ) === 2, 'T-11: statement sukses diteruskan' );
		echo "  [PASS] test_t11_error_statement_awal_menghentikan_migrasi\n";
	}

	private function test_t12_start_commit_rollback_gagal_melempar(): void {
		// START gagal.
		$db = new AuditT11FailingWPDB();
		$db->queries = [];
		// query() palsu hanya gagal untuk 'GAGAL'; pakai subkelas
		// anonim yang gagal untuk perintah transaksi tertentu.
		$fail_start = new class extends \MockWPDB {
			public function query( string $query ): int|false {
				if ( $query === 'START TRANSACTION' ) {
					$this->last_error = 'server gone';
					return false;
				}
				$this->last_error = '';
				return 1;
			}
		};
		$thrown = null;
		try {
			Transaction::begin( $fail_start );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T-12: START gagal harus melempar' );
		assert( Transaction::depth( $fail_start ) === 0, 'T-12: kedalaman tetap 0 sesudah START gagal' );

		// COMMIT gagal.
		$fail_commit = new class extends \MockWPDB {
			public function query( string $query ): int|false {
				if ( $query === 'COMMIT' ) {
					$this->last_error = 'deadlock found';
					return false;
				}
				$this->last_error = '';
				return 1;
			}
		};
		Transaction::begin( $fail_commit );
		$thrown = null;
		try {
			Transaction::commit( $fail_commit );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T-12: COMMIT gagal harus melempar' );
		assert( Transaction::depth( $fail_commit ) === 0, 'T-12: kedalaman kembali 0 sesudah COMMIT gagal' );

		// ROLLBACK gagal.
		$fail_rollback = new class extends \MockWPDB {
			public function query( string $query ): int|false {
				if ( $query === 'ROLLBACK' ) {
					$this->last_error = 'server gone';
					return false;
				}
				$this->last_error = '';
				return 1;
			}
		};
		Transaction::begin( $fail_rollback );
		$thrown = null;
		try {
			Transaction::rollback( $fail_rollback );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T-12: ROLLBACK gagal harus melempar' );
		assert( Transaction::depth( $fail_rollback ) === 0, 'T-12: kedalaman kembali 0 sesudah ROLLBACK gagal' );

		// Jalur normal tetap jalan.
		$ok = new \MockWPDB();
		Transaction::begin( $ok );
		Transaction::commit( $ok );
		assert( Transaction::depth( $ok ) === 0, 'T-12: transaksi normal selesai' );
		echo "  [PASS] test_t12_start_commit_rollback_gagal_melempar\n";
	}
}
