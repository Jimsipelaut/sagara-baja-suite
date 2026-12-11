<?php
namespace SagaraBaja\Tests\Inventory;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_022_Vehicles;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Inventory\Frontend\StockFrontend;
use SagaraBaja\Modules\Inventory\Repositories\VehicleRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Services\DeliveryNotePrintService;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * VehicleDriverTest — Fase C (0.17.3) laporan pengujian user 6 Des 2026:
 *
 * 1. Master kendaraan: tabel sb_vehicles + CRUD (nama/jenis/plat wajib
 *    unik) di tab Master Data /stok/.
 * 2. Pemilih driver di surat jalan hanya karyawan berjabatan Driver
 *    (0.17.5: jabatan supir bernama "Driver" saja — keputusan user
 *    6 Des 2026; ejaan lama "Supir"/"Sopir"/"Supir Truk" TIDAK dihitung).
 *    Jabatan adalah teks bebas di sb_employees; yang dihitung "Driver"
 *    adalah nilai yang dirapikan persis 'driver'. Validasi service
 *    (0.17.5, port dari implementasi alternatif Fase C): surat jalan
 *    menolak karyawan bukan Driver / nonaktif dan kendaraan nonaktif
 *    — baik lewat resolveTransport() maupun langsung di create().
 * 3. Surat jalan menyimpan referensi vehicle_id + driver_employee_id
 *    beserta snapshot teks (plat + nama driver) untuk cetakan.
 */
class VehicleDriverTest {

	private VehicleRepository $vehicles;
	private EmployeeRepository $employees;
	private DeliveryNoteService $notes;
	private SaleService $sales;
	private int $published_sale = 0;

	public function run(): void {
		global $wpdb;

		$this->vehicles  = new VehicleRepository( $wpdb );
		$this->employees = new EmployeeRepository( $wpdb );

		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		$this->sales = new SaleService( $wpdb, $numbering, $stock );
		$this->notes = new DeliveryNoteService( $wpdb, $numbering );

		// Tes migrasi jalan dulu (reset + seed ulang di dalamnya).
		$this->test_migration_021();

		$this->test_vehicle_crud_and_plate_rules();
		$this->test_list_drivers_only_driver();
		$this->test_resolve_transport();
		$this->test_delivery_note_stores_refs_and_prints();
		$this->test_create_validates_transport_refs();
		$this->test_process_master_save_vehicle();
	}

	private function seedSaleFixtures( StockService $stock ): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
			'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'HLO-4040', 'name' => 'Hollow Galvanis 40x40',
			'base_unit_id' => 1, 'status' => 'active', 'thickness_mm' => 1.2,
		] );
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/VD', 1, 45000, 'Stok Awal Testing' );
		$id = $this->sales->createDraft( [
			'invoice_type' => 'non_resmi', 'sale_date' => date( 'Y-m-d' ), 'warehouse_id' => 1,
			'cashier_user_id' => 1, 'customer_id' => 1,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 4, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
		] );
		$this->sales->publish( $id );
		// 0.17.11 Gel.4: gerbang SJ — penjualan 'terbit' belum lunas
		// hanya untuk Kasbon/Mitra; penjualan uji ini Kasbon penuh.
		$this->sales->addPayment( $id, [ 'method' => 'kasbon', 'amount' => 200000, 'created_by' => 1 ] );
		$this->published_sale = $id;
	}

	private function seedEmployees(): void {
		global $wpdb;
		$rows = [
			[ 'id' => 11, 'employee_code' => 'KRY-011', 'name' => 'Budi Driver',  'position' => 'Driver',     'is_active' => 1 ],
			[ 'id' => 12, 'employee_code' => 'KRY-012', 'name' => 'Agus Driver',  'position' => ' DRIVER ',   'is_active' => 1 ],
			[ 'id' => 13, 'employee_code' => 'KRY-013', 'name' => 'Citra Kenek',  'position' => 'Kenek',      'is_active' => 1 ],
			[ 'id' => 14, 'employee_code' => 'KRY-014', 'name' => 'Dedi Kasir',   'position' => 'Kasir',      'is_active' => 1 ],
			[ 'id' => 15, 'employee_code' => 'KRY-015', 'name' => 'Eko Driver',   'position' => 'Driver',     'is_active' => 0 ],
			[ 'id' => 16, 'employee_code' => 'KRY-016', 'name' => 'Fajar Supir',  'position' => 'Supir Truk', 'is_active' => 1 ],
			[ 'id' => 17, 'employee_code' => 'KRY-017', 'name' => 'Gita Sopir',   'position' => 'Sopir',      'is_active' => 1 ],
			[ 'id' => 18, 'employee_code' => 'KRY-018', 'name' => 'Hadi Supir',   'position' => 'Supir',      'is_active' => 1 ],
		];
		foreach ( $rows as $row ) {
			$wpdb->insert( $wpdb->prefix . 'sb_employees', $row );
		}
	}

	private function test_migration_021(): void {
		global $wpdb;
		$wpdb->reset();
		// Seed ulang yang dibutuhkan tes berikutnya (reset mengosongkan tabel).
		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		$this->seedSaleFixtures( $stock );
		$this->seedEmployees();

		$migration = new Migration_022_Vehicles( $wpdb, $wpdb->prefix . 'sb_' );
		$migration->up();

		$create = array_filter( $wpdb->queries, static fn ( string $q ): bool => stripos( $q, 'CREATE TABLE IF NOT EXISTS' ) !== false && stripos( $q, 'vehicles' ) !== false );
		assert( count( $create ) === 1, 'Migration_021 harus membuat tabel sb_vehicles.' );
		$alters = array_filter( $wpdb->queries, static fn ( string $q ): bool => stripos( $q, 'ALTER TABLE' ) !== false && stripos( $q, 'delivery_notes' ) !== false );
		$joined = implode( ' ', $alters );
		foreach ( [ 'vehicle_id', 'driver_employee_id' ] as $col ) {
			assert( str_contains( $joined, "ADD COLUMN `{$col}`" ), "Migration_021 harus menambah kolom {$col} di delivery_notes. Query: {$joined}" );
		}
		assert( str_contains( implode( ' ', $create ), 'UNIQUE KEY `uq_vehicles_plate`' ), 'Tabel kendaraan harus punya UNIQUE KEY plat.' );
		echo "  [PASS] test_migration_021\n";
	}

	private function test_vehicle_crud_and_plate_rules(): void {
		$id = $this->vehicles->create( 'Truk Engkel', 'Truk', 'b 9413 fud' );
		assert( $id > 0, 'ID kendaraan harus positif.' );
		$found = $this->vehicles->find( $id );
		assert( $found !== null && $found['plate_no'] === 'B 9413 FUD', 'Plat harus dinormalisasi ke huruf besar. Dapat: ' . ( $found['plate_no'] ?? '' ) );
		assert( $found['name'] === 'Truk Engkel' && $found['type'] === 'Truk', 'Nama + jenis harus tersimpan.' );

		$thrown = false;
		try {
			$this->vehicles->create( 'Truk Lain', 'Truk', 'B 9413 FUD' );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Plat duplikat harus ditolak.' );

		$thrown = false;
		try {
			$this->vehicles->create( 'Tanpa Plat', 'Pickup', '' );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Plat kosong harus ditolak.' );

		$this->vehicles->update( $id, 'Truk Engkel Baru', 'Truk', 'B 9413 FUD', false );
		$updated = $this->vehicles->find( $id );
		assert( $updated['name'] === 'Truk Engkel Baru' && (int) $updated['is_active'] === 0, 'Update nama + nonaktif harus tersimpan.' );
		assert( $this->vehicles->listActive() === [], 'listActive harus mengecualikan kendaraan nonaktif.' );
		assert( count( $this->vehicles->list() ) === 1, 'list() harus tetap memuat kendaraan nonaktif.' );

		$this->vehicles->update( $id, 'Truk Engkel Baru', 'Truk', 'B 9413 FUD', true );
		$this->vehicles->delete( $id );
		assert( $this->vehicles->find( $id ) === null, 'Kendaraan yang dihapus harus hilang.' );
		echo "  [PASS] test_vehicle_crud_and_plate_rules\n";
	}

	private function test_list_drivers_only_driver(): void {
		$drivers = $this->employees->listDrivers();
		$names   = array_map( static fn ( array $d ): string => (string) $d['name'], $drivers );
		assert( $names === [ 'Agus Driver', 'Budi Driver' ], 'Hanya driver aktif berjabatan persis Driver yang boleh dipilih. Dapat: ' . implode( ', ', $names ) );
		echo "  [PASS] test_list_drivers_only_driver\n";
	}

	private function test_resolve_transport(): void {
		$vehicle_id = $this->vehicles->create( 'Pickup Gran Max', 'Pickup', 'B 1234 XYZ' );

		$resolved = DeliveryNoteService::resolveTransport( [
			'vehicle_id' => $vehicle_id, 'driver_employee_id' => 11,
			'vehicle_no' => '', 'driver_name' => '',
		], $this->vehicles, $this->employees );
		assert( $resolved['vehicle_no'] === 'B 1234 XYZ', 'Plat harus diisi dari master kendaraan. Dapat: ' . $resolved['vehicle_no'] );
		assert( $resolved['driver_name'] === 'Budi Driver', 'Nama driver harus diisi dari data karyawan. Dapat: ' . $resolved['driver_name'] );
		assert( $resolved['vehicle_id'] === $vehicle_id && $resolved['driver_employee_id'] === 11, 'ID referensi harus dipertahankan.' );

		$thrown = false;
		try {
			DeliveryNoteService::resolveTransport( [ 'vehicle_id' => 9999, 'driver_employee_id' => 0 ], $this->vehicles, $this->employees );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Kendaraan tak dikenal harus ditolak.' );

		$thrown = false;
		try {
			DeliveryNoteService::resolveTransport( [ 'vehicle_id' => 0, 'driver_employee_id' => 13 ], $this->vehicles, $this->employees );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Karyawan berjabatan Kenek tidak boleh dipilih sebagai driver.' );

		// Ejaan lama bukan Driver: "Sopir" (id 17) dan "Supir Truk" (id 16) ditolak.
		foreach ( [ 16, 17, 18 ] as $not_driver_id ) {
			$thrown = false;
			try {
				DeliveryNoteService::resolveTransport( [ 'vehicle_id' => 0, 'driver_employee_id' => $not_driver_id ], $this->vehicles, $this->employees );
			} catch ( \InvalidArgumentException $e ) {
				$thrown = true;
			}
			assert( $thrown, "Karyawan id {$not_driver_id} (bukan Driver) tidak boleh dipilih sebagai driver." );
		}

		// Driver nonaktif (id 15, Eko Driver) → ditolak, pesan menyebut nonaktif.
		$thrown = false;
		$msg    = '';
		try {
			DeliveryNoteService::resolveTransport( [ 'vehicle_id' => 0, 'driver_employee_id' => 15 ], $this->vehicles, $this->employees );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
			$msg    = $e->getMessage();
		}
		assert( $thrown && str_contains( $msg, 'nonaktif' ), 'Driver nonaktif tidak boleh dipilih sebagai driver.' );

		// Kendaraan nonaktif → ditolak, pesan menyebut nonaktif.
		$dead_vehicle = $this->vehicles->create( 'Truk Mati', 'Truk', 'B 0000 ZZ' );
		$this->vehicles->update( $dead_vehicle, 'Truk Mati', 'Truk', 'B 0000 ZZ', false );
		$thrown = false;
		$msg    = '';
		try {
			DeliveryNoteService::resolveTransport( [ 'vehicle_id' => $dead_vehicle, 'driver_employee_id' => 0 ], $this->vehicles, $this->employees );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
			$msg    = $e->getMessage();
		}
		assert( $thrown && str_contains( $msg, 'nonaktif' ), 'Kendaraan nonaktif tidak boleh dipilih.' );

		// 0.17.21 (RENDAH): teks bebas tanpa ID master DITOLAK.
		$thrown = false;
		try {
			DeliveryNoteService::resolveTransport( [
				'vehicle_id' => 0, 'driver_employee_id' => 0,
				'vehicle_no' => 'B 0000 AA', 'driver_name' => 'Driver Lepas',
			], $this->vehicles, $this->employees );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Teks bebas kendaraan/driver tanpa ID master harus ditolak.' );
		$empty = DeliveryNoteService::resolveTransport( [
			'vehicle_id' => 0, 'driver_employee_id' => 0,
			'vehicle_no' => '', 'driver_name' => '',
		], $this->vehicles, $this->employees );
		assert( $empty['vehicle_id'] === null && $empty['driver_employee_id'] === null, 'Tanpa info angkutan sama sekali tetap boleh.' );
		echo "  [PASS] test_resolve_transport\n";
	}

	private function test_delivery_note_stores_refs_and_prints(): void {
		$vehicle_id = $this->vehicles->create( 'Truk Fuso', 'Truk', 'B 7777 TT' );
		$data = DeliveryNoteService::resolveTransport( [
			'vehicle_id' => $vehicle_id, 'driver_employee_id' => 12,
			'vehicle_no' => '', 'driver_name' => '',
			'recipient_name' => 'Pak Proyek', 'recipient_address' => 'Jl. Proyek 5', 'recipient_phone' => '0819',
		], $this->vehicles, $this->employees );
		$note = $this->notes->create( $this->published_sale, $data, 1 );

		assert( (int) ( $note['vehicle_id'] ?? 0 ) === $vehicle_id, 'Surat jalan harus menyimpan vehicle_id.' );
		assert( (int) ( $note['driver_employee_id'] ?? 0 ) === 12, 'Surat jalan harus menyimpan driver_employee_id.' );
		assert( $note['vehicle_no'] === 'B 7777 TT', 'Snapshot plat harus tersimpan. Dapat: ' . ( $note['vehicle_no'] ?? '' ) );
		assert( $note['driver_name'] === 'Agus Driver', 'Snapshot nama driver harus tersimpan. Dapat: ' . ( $note['driver_name'] ?? '' ) );

		$html = ( new DeliveryNotePrintService() )->render(
			$note,
			[ 'doc_number' => 'NOT-NR/2026/00001' ],
			[ [ 'product_id' => 1, 'product_name' => 'Hollow Galvanis 40x40', 'unit_id' => 1, 'unit_name' => 'batang', 'qty' => 4 ] ],
			[ 'store_name' => 'Sagara Baja', 'store_address' => 'Bekasi', 'store_phone' => '021-123' ],
			null,
			'Owner Sagara'
		);
		assert( str_contains( $html, 'B 7777 TT' ), 'Cetakan harus memuat plat kendaraan dari master.' );
		assert( str_contains( $html, 'Driver: Agus Driver' ), 'Cetakan harus memuat nama driver dari karyawan.' );

		$thrown = false;
		try {
			$this->vehicles->delete( $vehicle_id );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Kendaraan yang sudah dipakai surat jalan tidak boleh dihapus.' );
		echo "  [PASS] test_delivery_note_stores_refs_and_prints\n";
	}

	private function test_create_validates_transport_refs(): void {
		// Void dulu surat jalan dari tes sebelumnya agar bisa terbit lagi.
		$active = $this->notes->findActiveBySale( $this->published_sale );
		assert( $active !== null, 'Harus ada surat jalan aktif untuk di-void.' );
		$this->notes->void( (int) $active['id'], 'Uji validasi ulang', 1 );

		$dead_vehicle = $this->vehicles->create( 'Truk Mati Dua', 'Truk', 'B 0000 ZY' );
		$this->vehicles->update( $dead_vehicle, 'Truk Mati Dua', 'Truk', 'B 0000 ZY', false );

		$base = [
			'recipient_name' => 'Pak Proyek', 'recipient_address' => 'Jl. Proyek 5', 'recipient_phone' => '0819',
		];

		// create() langsung (tanpa resolveTransport) harus menolak referensi tak valid.
		foreach ( [
			[ 'driver_employee_id' => 15, 'vehicle_id' => 0, 'label' => 'driver nonaktif' ],
			[ 'driver_employee_id' => 13, 'vehicle_id' => 0, 'label' => 'bukan driver' ],
			[ 'driver_employee_id' => 17, 'vehicle_id' => 0, 'label' => 'jabatan Sopir lama' ],
			[ 'driver_employee_id' => 0, 'vehicle_id' => $dead_vehicle, 'label' => 'kendaraan nonaktif' ],
			[ 'driver_employee_id' => 9999, 'vehicle_id' => 0, 'label' => 'driver tidak ada' ],
		] as $case ) {
			$thrown = false;
			try {
				$this->notes->create( $this->published_sale, array_merge( $base, $case ), 1 );
			} catch ( \InvalidArgumentException $e ) {
				$thrown = true;
			}
			assert( $thrown, "create() langsung harus menolak {$case['label']}." );
		}

		// Referensi valid langsung ke create() → berhasil.
		$note = $this->notes->create( $this->published_sale, array_merge( $base, [ 'driver_employee_id' => 11, 'vehicle_id' => 0 ] ), 1 );
		assert( (int) ( $note['driver_employee_id'] ?? 0 ) === 11, 'create() langsung harus menyimpan driver_employee_id yang valid.' );
		echo "  [PASS] test_create_validates_transport_refs\n";
	}

	private function test_process_master_save_vehicle(): void {
		$result = StockFrontend::processMasterSave( [
			'entity' => 'vehicle', 'master_id' => 0,
			'name' => 'Mobil Box', 'type' => 'Box', 'plate_no' => 'B 5555 BX',
		] );
		assert( ( $result['frag_params']['master_tab'] ?? '' ) === 'vehicles', 'Simpan kendaraan harus kembali ke tab Kendaraan.' );
		$rows = $this->vehicles->list();
		$plates = array_map( static fn ( array $v ): string => (string) $v['plate_no'], $rows );
		assert( in_array( 'B 5555 BX', $plates, true ), 'Kendaraan dari processMasterSave harus tersimpan. Plat: ' . implode( ', ', $plates ) );

		$target = null;
		foreach ( $rows as $row ) {
			if ( $row['plate_no'] === 'B 5555 BX' ) {
				$target = (int) $row['id'];
			}
		}
		assert( $target !== null, 'Kendaraan uji harus ditemukan untuk penghapusan.' );
		$result = StockFrontend::processMasterDelete( [ 'entity' => 'vehicle', 'master_id' => $target ] );
		assert( str_contains( (string) ( $result['message'] ?? '' ), 'dihapus' ), 'Hapus kendaraan harus mengembalikan pesan sukses.' );
		assert( $this->vehicles->find( $target ) === null, 'Kendaraan harus hilang setelah dihapus.' );
		echo "  [PASS] test_process_master_save_vehicle\n";
	}
}
