<?php
namespace SagaraBaja\Tests\Hr;

use SagaraBaja\Modules\Hr\Repositories\EmployeeDocumentRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeHistoryRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * EmployeeDocumentRepositoryTest
 *
 * CRUD dokumen karyawan + validasi jenis/judul/ukuran/tipe berkas.
 * Data dummy saja — NIK/telp asli tidak pernah masuk tes.
 */
class EmployeeDocumentRepositoryTest {
	private int $assertions = 0;

	public function run(): int {
		$this->test_create_success();
		$this->test_create_rejects_invalid_doc_type();
		$this->test_create_rejects_oversize();
		$this->test_create_rejects_disallowed_mime();
		$this->test_create_rejects_empty_label();
		$this->test_create_rejects_unknown_employee();
		$this->test_list_by_employee_orders_newest_first();
		$this->test_delete_removes_row_and_records_history();
		return $this->assertions;
	}

	private function reset(): void {
		global $wpdb;
		$wpdb->reset();
	}

	private function seedEmployee(): int {
		$repo = new EmployeeRepository();
		return $repo->create( [
			'name'        => 'Putri Test',
			'position'    => 'Marketing & Admin',
			'nik'         => '1111222233334444',
			'birth_place' => 'Jakarta',
			'birth_date'  => '1995-01-01',
			'gender'      => 'P',
			'religion'    => 'Islam',
			'address'     => 'Jl. Contoh No. 1',
			'phone'       => '081200000001',
			'base_salary' => 3000000,
		] );
	}

	/** @param array<string,mixed> $overrides */
	private function docData( array $overrides = [] ): array {
		return array_merge( [
			'doc_type'    => 'KTP',
			'label'       => 'KTP Putri',
			'file_path'   => 'sb-employee-docs/ktp-putri.pdf',
			'file_size'   => 102400,
			'mime_type'   => 'application/pdf',
			'uploaded_by' => 1,
		], $overrides );
	}

	public function test_create_success(): void {
		$this->reset();
		$employee_id = $this->seedEmployee();
		$repo        = new EmployeeDocumentRepository();

		$id = $repo->create( $employee_id, $this->docData() );

		assert( $id > 0 );
		$this->assertions++;
		$doc = $repo->find( $id );
		assert( $doc !== null );
		assert( (int) $doc['employee_id'] === $employee_id );
		assert( $doc['doc_type'] === 'KTP' );
		assert( $doc['label'] === 'KTP Putri' );
		assert( $doc['file_path'] === 'sb-employee-docs/ktp-putri.pdf' );
		assert( (int) $doc['file_size'] === 102400 );
		assert( $doc['mime_type'] === 'application/pdf' );
		$this->assertions += 7;

		// Riwayat dokumen_diupload tercatat otomatis.
		$history = ( new EmployeeHistoryRepository() )->listByEmployee( $employee_id );
		$events  = array_column( $history, 'event' );
		assert( in_array( EmployeeHistoryRepository::EVENT_DOCUMENT_ADDED, $events, true ) );
		$this->assertions++;
		echo "  [PASS] test_create_success\n";
	}

	public function test_create_rejects_invalid_doc_type(): void {
		$this->reset();
		$employee_id = $this->seedEmployee();
		$repo        = new EmployeeDocumentRepository();

		$caught = false;
		try {
			$repo->create( $employee_id, $this->docData( [ 'doc_type' => 'SIM' ] ) );
		} catch ( \InvalidArgumentException $e ) {
			$caught = true;
			assert( $e->getMessage() === 'Jenis dokumen tidak dikenal.' );
			$this->assertions++;
		}
		assert( $caught );
		$this->assertions++;
		echo "  [PASS] test_create_rejects_invalid_doc_type\n";
	}

	public function test_create_rejects_oversize(): void {
		$this->reset();
		$employee_id = $this->seedEmployee();
		$repo        = new EmployeeDocumentRepository();

		$caught = false;
		try {
			$repo->create( $employee_id, $this->docData( [ 'file_size' => EmployeeDocumentRepository::MAX_SIZE + 1 ] ) );
		} catch ( \InvalidArgumentException $e ) {
			$caught = true;
			assert( $e->getMessage() === 'Dokumen maksimal 5 MB.' );
			$this->assertions++;
		}
		assert( $caught );
		$this->assertions++;
		echo "  [PASS] test_create_rejects_oversize\n";
	}

	public function test_create_rejects_disallowed_mime(): void {
		$this->reset();
		$employee_id = $this->seedEmployee();
		$repo        = new EmployeeDocumentRepository();

		$caught = false;
		try {
			$repo->create( $employee_id, $this->docData( [ 'mime_type' => 'application/x-php' ] ) );
		} catch ( \InvalidArgumentException $e ) {
			$caught = true;
			assert( $e->getMessage() === 'Dokumen harus berupa file pdf, jpg, jpeg, atau png.' );
			$this->assertions++;
		}
		assert( $caught );
		$this->assertions++;
		echo "  [PASS] test_create_rejects_disallowed_mime\n";
	}

	public function test_create_rejects_empty_label(): void {
		$this->reset();
		$employee_id = $this->seedEmployee();
		$repo        = new EmployeeDocumentRepository();

		$caught = false;
		try {
			$repo->create( $employee_id, $this->docData( [ 'label' => '   ' ] ) );
		} catch ( \InvalidArgumentException $e ) {
			$caught = true;
			assert( $e->getMessage() === 'Judul dokumen wajib diisi.' );
			$this->assertions++;
		}
		assert( $caught );
		$this->assertions++;
		echo "  [PASS] test_create_rejects_empty_label\n";
	}

	public function test_create_rejects_unknown_employee(): void {
		$this->reset();
		$repo = new EmployeeDocumentRepository();

		$caught = false;
		try {
			$repo->create( 999999, $this->docData() );
		} catch ( \InvalidArgumentException $e ) {
			$caught = true;
			assert( $e->getMessage() === 'Karyawan tidak ditemukan.' );
			$this->assertions++;
		}
		assert( $caught );
		$this->assertions++;
		echo "  [PASS] test_create_rejects_unknown_employee\n";
	}

	public function test_list_by_employee_orders_newest_first(): void {
		$this->reset();
		$employee_id = $this->seedEmployee();
		$repo        = new EmployeeDocumentRepository();

		$repo->create( $employee_id, $this->docData( [ 'label' => 'KTP lama' ] ) );
		$repo->create( $employee_id, $this->docData( [ 'doc_type' => 'KK', 'label' => 'KK baru' ] ) );

		$list = $repo->listByEmployee( $employee_id );
		assert( count( $list ) === 2 );
		assert( $list[0]['label'] === 'KK baru' );
		assert( $list[1]['label'] === 'KTP lama' );
		$this->assertions += 3;

		// Karyawan lain tidak ikut terbawa.
		$other_id = ( new EmployeeRepository() )->create( [
			'name' => 'Atep Test', 'position' => 'Kenek', 'nik' => '2222333344445555',
			'phone' => '081200000002', 'base_salary' => 2500000,
		] );
		assert( count( $repo->listByEmployee( $other_id ) ) === 0 );
		$this->assertions++;
		echo "  [PASS] test_list_by_employee_orders_newest_first\n";
	}

	public function test_delete_removes_row_and_records_history(): void {
		$this->reset();
		$employee_id = $this->seedEmployee();
		$repo        = new EmployeeDocumentRepository();

		$id      = $repo->create( $employee_id, $this->docData() );
		$deleted = $repo->delete( $id );

		assert( $deleted !== null );
		assert( (string) $deleted['label'] === 'KTP Putri' );
		assert( $repo->find( $id ) === null );
		$this->assertions += 3;

		$history = ( new EmployeeHistoryRepository() )->listByEmployee( $employee_id );
		$events  = array_column( $history, 'event' );
		assert( in_array( EmployeeHistoryRepository::EVENT_DOCUMENT_REMOVED, $events, true ) );
		$this->assertions++;

		// Hapus kedua kalinya: tidak ada baris, tidak ada riwayat baru.
		assert( $repo->delete( $id ) === null );
		$this->assertions++;
		echo "  [PASS] test_delete_removes_row_and_records_history\n";
	}
}
