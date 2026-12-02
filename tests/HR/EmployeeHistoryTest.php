<?php
namespace SagaraBaja\Tests\Hr;

use SagaraBaja\Modules\Hr\Repositories\EmployeeDocumentRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeHistoryRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * EmployeeHistoryTest
 *
 * Riwayat karyawan tercatat OTOMATIS (bukan lewat halaman admin):
 * tambah, jabatan/gaji pokok diubah, nonaktifkan, dokumen
 * diunggah/dihapus. Perubahan field lain (mis. nama saja) tidak
 * menghasilkan baris riwayat.
 * Data dummy saja — NIK/telp asli tidak pernah masuk tes.
 */
class EmployeeHistoryTest {
	private int $assertions = 0;

	public function run(): int {
		$this->test_create_records_event();
		$this->test_update_records_position_and_salary_changes();
		$this->test_update_records_nothing_for_name_only();
		$this->test_deactivate_records_status_change();
		$this->test_document_create_and_delete_record_events();
		$this->test_record_rejects_unknown_event_and_employee();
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

	/** @return string[] */
	private function eventsFor( int $employee_id ): array {
		return array_column( ( new EmployeeHistoryRepository() )->listByEmployee( $employee_id ), 'event' );
	}

	public function test_create_records_event(): void {
		$this->reset();
		$employee_id = $this->seedEmployee();

		$rows = ( new EmployeeHistoryRepository() )->listByEmployee( $employee_id );
		assert( count( $rows ) === 1 );
		assert( $rows[0]['event'] === EmployeeHistoryRepository::EVENT_CREATED );
		assert( (string) $rows[0]['new_value'] === 'KRY-001' );
		assert( $rows[0]['old_value'] === null );
		$this->assertions += 4;
		echo "  [PASS] test_create_records_event\n";
	}

	public function test_update_records_position_and_salary_changes(): void {
		$this->reset();
		$employee_id = $this->seedEmployee();
		$repo        = new EmployeeRepository();

		$repo->update( $employee_id, [ 'position' => 'Kenek' ] );
		$repo->update( $employee_id, [ 'base_salary' => 3500000 ] );

		$rows = ( new EmployeeHistoryRepository() )->listByEmployee( $employee_id );
		assert( count( $rows ) === 3 );
		$this->assertions++;

		$by_event = [];
		foreach ( $rows as $row ) {
			$by_event[ $row['event'] ] = $row;
		}
		assert( isset( $by_event[ EmployeeHistoryRepository::EVENT_POSITION_CHANGED ] ) );
		assert( $by_event[ EmployeeHistoryRepository::EVENT_POSITION_CHANGED ]['old_value'] === 'Marketing & Admin' );
		assert( $by_event[ EmployeeHistoryRepository::EVENT_POSITION_CHANGED ]['new_value'] === 'Kenek' );
		assert( isset( $by_event[ EmployeeHistoryRepository::EVENT_SALARY_CHANGED ] ) );
		assert( $by_event[ EmployeeHistoryRepository::EVENT_SALARY_CHANGED ]['old_value'] === '3000000' );
		assert( $by_event[ EmployeeHistoryRepository::EVENT_SALARY_CHANGED ]['new_value'] === '3500000' );
		$this->assertions += 6;

		// Nilai sama: tidak ada baris baru.
		$repo->update( $employee_id, [ 'position' => 'Kenek' ] );
		assert( count( ( new EmployeeHistoryRepository() )->listByEmployee( $employee_id ) ) === 3 );
		$this->assertions++;
		echo "  [PASS] test_update_records_position_and_salary_changes\n";
	}

	public function test_update_records_nothing_for_name_only(): void {
		$this->reset();
		$employee_id = $this->seedEmployee();
		$repo        = new EmployeeRepository();

		$repo->update( $employee_id, [ 'name' => 'Putri Novy Test' ] );

		$rows = ( new EmployeeHistoryRepository() )->listByEmployee( $employee_id );
		assert( count( $rows ) === 1 );
		assert( $rows[0]['event'] === EmployeeHistoryRepository::EVENT_CREATED );
		$this->assertions += 2;
		echo "  [PASS] test_update_records_nothing_for_name_only\n";
	}

	public function test_deactivate_records_status_change(): void {
		$this->reset();
		$employee_id = $this->seedEmployee();
		$repo        = new EmployeeRepository();

		$repo->deactivate( $employee_id );

		$rows = ( new EmployeeHistoryRepository() )->listByEmployee( $employee_id );
		assert( count( $rows ) === 2 );
		$events = $this->eventsFor( $employee_id );
		assert( in_array( EmployeeHistoryRepository::EVENT_STATUS_CHANGED, $events, true ) );
		$this->assertions += 2;

		// Nonaktifkan kedua kalinya: sudah nonaktif, tidak ada baris baru.
		$repo->deactivate( $employee_id );
		assert( count( ( new EmployeeHistoryRepository() )->listByEmployee( $employee_id ) ) === 2 );
		$this->assertions++;
		echo "  [PASS] test_deactivate_records_status_change\n";
	}

	public function test_document_create_and_delete_record_events(): void {
		$this->reset();
		$employee_id = $this->seedEmployee();
		$doc_repo    = new EmployeeDocumentRepository();

		$doc_id = $doc_repo->create( $employee_id, [
			'doc_type'  => 'Kontrak Kerja',
			'label'     => 'Kontrak 2026',
			'file_path' => 'sb-employee-docs/kontrak-putri.pdf',
			'file_size' => 204800,
			'mime_type' => 'application/pdf',
		] );
		$doc_repo->delete( $doc_id );

		$events = $this->eventsFor( $employee_id );
		assert( in_array( EmployeeHistoryRepository::EVENT_DOCUMENT_ADDED, $events, true ) );
		assert( in_array( EmployeeHistoryRepository::EVENT_DOCUMENT_REMOVED, $events, true ) );
		$this->assertions += 2;

		// Urutan timeline: terbaru dulu (hapus di atas unggah).
		$rows = ( new EmployeeHistoryRepository() )->listByEmployee( $employee_id );
		assert( count( $rows ) === 3 );
		assert( $rows[0]['event'] === EmployeeHistoryRepository::EVENT_DOCUMENT_REMOVED );
		assert( $rows[1]['event'] === EmployeeHistoryRepository::EVENT_DOCUMENT_ADDED );
		assert( $rows[2]['event'] === EmployeeHistoryRepository::EVENT_CREATED );
		$this->assertions += 4;
		echo "  [PASS] test_document_create_and_delete_record_events\n";
	}

	public function test_record_rejects_unknown_event_and_employee(): void {
		$this->reset();
		$employee_id = $this->seedEmployee();
		$repo        = new EmployeeHistoryRepository();

		$caught = false;
		try {
			$repo->record( $employee_id, 'dipecat', null, null );
		} catch ( \InvalidArgumentException $e ) {
			$caught = true;
			assert( $e->getMessage() === "Jenis riwayat 'dipecat' tidak dikenal." );
			$this->assertions++;
		}
		assert( $caught );
		$this->assertions++;

		$caught = false;
		try {
			$repo->record( 999999, EmployeeHistoryRepository::EVENT_CREATED, null, 'KRY-999' );
		} catch ( \InvalidArgumentException $e ) {
			$caught = true;
			assert( $e->getMessage() === 'Karyawan tidak ditemukan.' );
			$this->assertions++;
		}
		assert( $caught );
		$this->assertions++;
		echo "  [PASS] test_record_rejects_unknown_event_and_employee\n";
	}
}
