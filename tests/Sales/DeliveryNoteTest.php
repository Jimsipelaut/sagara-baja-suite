<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\DeliveryNotePrintService;

/**
 * DeliveryNoteServiceTest — surat jalan (Sprint 2, 0.8.6).
 *
 * Penjualan dibangun lewat SaleService asli (pola SaleServiceTest):
 * draft → publish. Surat jalan hanya boleh terbit atas penjualan
 * berstatus 'terbit'/'lunas', maksimal satu aktif per penjualan,
 * nomor sequence sendiri SJ-SB/.
 */
class DeliveryNoteServiceTest {
	private SaleService $sales;
	private DeliveryNoteService $notes;
	private int $published_sale = 0;
	private int $second_sale = 0;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();

		$wpdb->insert( $wpdb->prefix . 'sb_units', [
			'id'   => 1,
			'code' => 'BTG',
			'name' => 'Batang',
		] );
		// 0.17.0: penjualan wajib berpelanggan — seed satu pelanggan aktif.
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id'        => 1,
			'code'      => 'PLG-0001',
			'name'      => 'Pelanggan Uji',
			'phone'     => '081200000001',
			'address'   => 'Jl. Uji No. 1',
			'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id'           => 1,
			'sku'          => 'HLO-4040',
			'name'         => 'Hollow Galvanis 40x40',
			'base_unit_id' => 1,
			'status'       => 'active',
			'thickness_mm' => 1.2,
		] );

		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		$this->sales = new SaleService( $wpdb, $numbering, $stock );
		$this->notes = new DeliveryNoteService( $wpdb, $numbering );
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/SJ', 1, 45000, 'Stok Awal Testing' );

		// 0.17.21: SJ baru wajib ID master kendaraan + Driver
		// (teks bebas ditolak) — seed keduanya.
		$wpdb->insert( $wpdb->prefix . 'sb_vehicles', [
			'id' => 1, 'name' => 'Truk Engkel', 'type' => 'Truk',
			'plate_no' => 'B 9413 FUD', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_vehicles', [
			'id' => 2, 'name' => 'Pickup', 'type' => 'Pickup',
			'plate_no' => 'B 1234 CD', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_employees', [
			'id' => 1, 'employee_code' => 'KRY-0001', 'name' => 'Aziz',
			'position' => 'Driver', 'is_active' => 1,
		] );

		$this->published_sale = $this->makePublishedSale();
		$this->second_sale    = $this->makePublishedSale();

		$this->test_create_from_published_sale();
		$this->test_numbering_unique_and_sequential();
		$this->test_second_full_rejected_when_nothing_remaining();
		$this->test_create_from_draft_rejected();
		$this->test_create_from_void_sale_rejected();
		$this->test_create_from_missing_sale_rejected();
		$this->test_void_then_recreate();
		$this->test_void_requires_reason_and_rejects_double_void();
	}

	private function base_data(): array {
		return [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 4, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		];
	}

	private function makePublishedSale(): int {
		$id = $this->sales->createDraft( $this->base_data() );
		$this->sales->publish( $id );
		// 0.17.11 Gel.4: SJ atas penjualan 'terbit' yang belum lunas
		// hanya untuk Kasbon/Mitra — penjualan uji ini Kasbon penuh
		// (4 × 50.000 = 200.000), jadi gerbang mengizinkan.
		$this->sales->addPayment( $id, [ 'method' => 'kasbon', 'amount' => 200000, 'created_by' => 1 ] );
		return $id;
	}

	private function test_create_from_published_sale(): void {
		$note = $this->notes->create( $this->published_sale, [
			'vehicle_id'         => 1,
			'driver_employee_id' => 1,
			'notes'              => 'PENGAMBILAN BARANG',
		], 1 );
		assert( (int) $note['id'] > 0, 'ID surat jalan harus positif.' );
		assert( preg_match( '/^SJ-SB\/\d{4}\/00001$/', (string) $note['doc_number'] ) === 1, "Nomor harus SJ-SB/<tahun>/00001. Dapat: {$note['doc_number']}." );
		assert( $note['status'] === 'issued', "Status awal harus 'issued'." );
		assert( (int) $note['sale_id'] === $this->published_sale, 'sale_id harus menunjuk penjualan asal.' );
		assert( $note['vehicle_no'] === 'B 9413 FUD' && $note['driver_name'] === 'Aziz', 'Kendaraan + driver harus tersimpan.' );
		$active = $this->notes->findActiveBySale( $this->published_sale );
		assert( $active !== null && (int) $active['id'] === (int) $note['id'], 'findActiveBySale harus menemukan surat jalan ini.' );
		echo "  [PASS] test_create_from_published_sale\n";
	}

	private function test_numbering_unique_and_sequential(): void {
		$note = $this->notes->create( $this->second_sale, [], 1 );
		assert( preg_match( '/^SJ-SB\/\d{4}\/00002$/', (string) $note['doc_number'] ) === 1, "Nomor kedua harus urut 00002. Dapat: {$note['doc_number']}." );
		echo "  [PASS] test_numbering_unique_and_sequential\n";
	}

	private function test_second_full_rejected_when_nothing_remaining(): void {
		// 0.17.11 Gel.4: bukan lagi "maksimal satu SJ aktif" — SJ
		// kedua DITOLAK di sini karena SJ pertama sudah memuat
		// SELURUH isi penjualan (sisa 0), bukan karena sudah ada SJ
		// aktif. Pesan harus menyebut sisa yang bisa dikirim.
		try {
			$this->notes->create( $this->published_sale, [], 1 );
			assert( false, 'Surat jalan kedua atas penjualan yang sudah terkirim penuh harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( str_contains( $e->getMessage(), 'sisa' ), 'Pesan harus menyebut sisa yang bisa dikirim. Dapat: ' . $e->getMessage() );
		}
		echo "  [PASS] test_second_full_rejected_when_nothing_remaining\n";
	}

	private function test_create_from_draft_rejected(): void {
		$draft = $this->sales->createDraft( $this->base_data() );
		try {
			$this->notes->create( $draft, [], 1 );
			assert( false, 'Surat jalan dari draft harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		echo "  [PASS] test_create_from_draft_rejected\n";
	}

	private function test_create_from_void_sale_rejected(): void {
		$draft = $this->sales->createDraft( $this->base_data() );
		$this->sales->void( $draft, 'Salah input', 1 );
		try {
			$this->notes->create( $draft, [], 1 );
			assert( false, 'Surat jalan dari penjualan batal harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		echo "  [PASS] test_create_from_void_sale_rejected\n";
	}

	private function test_create_from_missing_sale_rejected(): void {
		try {
			$this->notes->create( 999999, [], 1 );
			assert( false, 'Surat jalan untuk penjualan yang tidak ada harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		echo "  [PASS] test_create_from_missing_sale_rejected\n";
	}

	private function test_void_then_recreate(): void {
		$active = $this->notes->findActiveBySale( $this->published_sale );
		assert( $active !== null, 'Harus ada surat jalan aktif sebelum void.' );
		$this->notes->void( (int) $active['id'], 'Supir berhalangan, ganti jadwal', 1 );

		$voided = $this->notes->find( (int) $active['id'] );
		assert( $voided['status'] === 'void', "Status harus 'void' setelah dibatalkan." );
		assert( $voided['void_reason'] === 'Supir berhalangan, ganti jadwal', 'Alasan void harus tersimpan.' );
		assert( $this->notes->findActiveBySale( $this->published_sale ) === null, 'Tidak boleh ada surat jalan aktif setelah void.' );

		$new = $this->notes->create( $this->published_sale, [ 'vehicle_id' => 2 ], 1 );
		assert( preg_match( '/^SJ-SB\/\d{4}\/00003$/', (string) $new['doc_number'] ) === 1, "Surat jalan pengganti harus bernomor baru 00003. Dapat: {$new['doc_number']}." );
		assert( count( $this->notes->listBySale( $this->published_sale ) ) === 2, 'Riwayat penjualan harus memuat 2 surat jalan (void + aktif).' );
		echo "  [PASS] test_void_then_recreate\n";
	}

	private function test_void_requires_reason_and_rejects_double_void(): void {
		$active = $this->notes->findActiveBySale( $this->second_sale );
		assert( $active !== null, 'Penjualan kedua harus punya surat jalan aktif.' );

		try {
			$this->notes->void( (int) $active['id'], '  ', 1 );
			assert( false, 'Void tanpa alasan harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}

		$this->notes->void( (int) $active['id'], 'Dibatalkan pelanggan', 1 );
		try {
			$this->notes->void( (int) $active['id'], 'Sekali lagi', 1 );
			assert( false, 'Void kedua atas surat jalan yang sama harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		echo "  [PASS] test_void_requires_reason_and_rejects_double_void\n";
	}
}

/**
 * DeliveryNotePrintServiceTest — renderer HTML surat jalan memuat
 * semua blok format contoh lapangan.
 */
class DeliveryNotePrintServiceTest {
	public function run(): void {
		$svc = new DeliveryNotePrintService();

		$note = [
			'doc_number'  => 'SJ-SB/2026/00001',
			'sale_id'     => 7,
			'issued_at'   => '2026-12-02 11:08:00',
			'vehicle_no'  => 'B 9413 FUD',
			'driver_name' => 'Aziz',
			'notes'       => 'PENGAMBILAN BARANG',
			'status'      => 'issued',
			'created_by'  => 1,
		];
		$sale = [
			'doc_number'  => 'NOT-NR/2026/00007',
			'invoice_type' => 'non_resmi',
			'sale_date'   => '2026-12-02',
			'customer_id' => 3,
			'status'      => 'terbit',
		];
		$items = [[
			'product_id'           => 1,
			'product_name'         => 'Hollow Galvanis 40x40',
			'product_thickness_mm' => 1.2,
			'unit_id'              => 1,
			'unit_name'            => 'Batang',
			'qty'                  => 4,
			'unit_price'           => 50000,
			'discount_amount'      => 0,
			'line_total'           => 200000,
		]];
		$store = [
			'store_name'    => 'Sagara Baja',
			'store_tagline' => 'Toko Material & Logistik Bangunan',
			'store_address' => 'Jl. Raya Bantar Gebang No 53, Setu, Bekasi',
			'store_phone'   => '082127920930',
			'store_email'   => '',
		];
		$customer = [
			'code'    => 'CS26000359',
			'name'    => 'Toko Berkah',
			'phone'   => '08123456789',
			'address' => 'Setu, Bekasi',
		];

		$html = $svc->render( $note, $sale, $items, $store, $customer, 'Dita' );

		assert( str_contains( $html, 'SURAT JALAN' ), 'Judul harus SURAT JALAN.' );
		assert( str_contains( $html, 'SJ-SB/2026/00001' ), 'Nomor surat jalan harus tampil.' );
		assert( str_contains( $html, '02/12/2026' ) && str_contains( $html, '11:08:00' ), 'Tanggal + jam terbit harus tampil.' );
		assert( str_contains( $html, 'CS26000359 - Toko Berkah' ), 'Pelanggan harus tampil sebagai kode - nama.' );
		assert( str_contains( $html, '08123456789' ), 'Telepon pelanggan harus tampil.' );
		assert( str_contains( $html, 'B 9413 FUD' ) && str_contains( $html, 'Aziz' ), 'Kotak kendaraan + driver harus tampil.' );
		assert( str_contains( $html, 'Hollow Galvanis 40x40' ), 'Nama barang harus tampil.' );
		assert( str_contains( $html, 'Tebal 1,2 mm' ) && str_contains( $html, '(Biru)' ), 'Ketebalan + warna kategori harus tampil seperti FKP.' );
		assert( str_contains( $html, '4 Batang' ), 'Jumlah + satuan harus tampil sebagai nilai aktual (0.16.1: bukan "4,00").' );
		assert( str_contains( $html, 'PENGAMBILAN BARANG' ), 'Keterangan harus tampil.' );
		assert( str_contains( $html, 'Penerima' ) && str_contains( $html, 'Driver' ) && str_contains( $html, 'Hormat Kami' ) && ! str_contains( $html, 'Gudang' ), 'Tanda tangan harus 3 pihak: Penerima, Driver, Hormat Kami (tanpa Gudang).' );
		assert( str_contains( $html, '( Aziz )' ), 'Nama terang driver harus tercetak di blok Driver.' );
		assert( str_contains( $html, '( Toko Berkah )' ), 'Blok Penerima harus memuat nama pelanggan pemesan bila isian penerima SJ kosong (0.17.51).' );
		assert( substr_count( $html, '____________________' ) === 0, 'Tidak ada garis kosong bila penerima + driver + penerbit terisi.' );
		assert( str_contains( $html, '( Dita )' ), 'Nama terang penerbit harus tercetak di Hormat Kami.' );
		assert( ! str_contains( $html, '<img' ), 'Tanpa pengaturan logo, kop tidak boleh memuat gambar.' );
		echo "  [PASS] test_render_delivery_note_blocks\n";

		// Dengan logo terisi di pengaturan, kop memuat gambar logo.
		$store_logo = array_merge( $store, [ 'store_logo' => 'https://example.test/logo.png' ] );
		$html_logo  = $svc->render( $note, $sale, $items, $store_logo, $customer, 'Dita' );
		assert( str_contains( $html_logo, '<img' ) && str_contains( $html_logo, 'https://example.test/logo.png' ), 'Logo harus tampil bila pengaturan logo terisi.' );
		echo "  [PASS] test_render_delivery_note_logo_slot\n";

		// Logo bawaan dari default pengaturan tampil tanpa perlu diisi manual.
		$GLOBALS['_mock_options'] = [];
		$store_default = SettingsRepository::get_all();
		$html_default  = $svc->render( $note, $sale, $items, $store_default, $customer, 'Dita' );
		assert( str_contains( $html_default, '<img' ) && str_contains( $html_default, SB_PLUGIN_URL . 'assets/images/logo.png' ), 'Logo bawaan harus tampil di surat jalan bila store_logo default.' );
		echo "  [PASS] test_render_delivery_note_default_logo\n";

		$this->test_driver_name_snapshot_wins();
		$this->test_driver_name_from_employee_when_snapshot_empty();
		$this->test_driver_name_falls_back_to_driver_label_when_employee_missing();
		$this->test_driver_name_null_without_driver();
		$this->test_two_notes_keep_their_own_drivers();
		$this->test_signature_driver_blank_without_driver();
		$this->test_signature_driver_label_when_employee_missing();
		$this->test_signature_recipient_name();
	}

	private function seedDriver( int $id, string $name ): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'sb_employees', [
			'id'            => $id,
			'employee_code' => 'KRY-' . $id,
			'name'          => $name,
			'position'      => 'Driver',
			'is_active'     => 1,
		] );
	}

	private function noteFixtures(): array {
		return [
			'note' => [
				'doc_number'  => 'SJ-SB/2026/00001',
				'sale_id'     => 7,
				'issued_at'   => '2026-12-02 11:08:00',
				'vehicle_no'  => 'B 9413 FUD',
				'driver_name' => 'Aziz',
				'notes'       => 'PENGAMBILAN BARANG',
				'status'      => 'issued',
				'created_by'  => 1,
			],
			'sale' => [
				'doc_number'   => 'NOT-NR/2026/00007',
				'invoice_type' => 'non_resmi',
				'sale_date'    => '2026-12-02',
				'customer_id'  => 3,
				'status'       => 'terbit',
			],
			'items' => [[
				'product_id'           => 1,
				'product_name'         => 'Hollow Galvanis 40x40',
				'product_thickness_mm' => 1.2,
				'unit_id'              => 1,
				'unit_name'            => 'Batang',
				'qty'                  => 4,
				'unit_price'           => 50000,
				'discount_amount'      => 0,
				'line_total'           => 200000,
			]],
			'store' => [
				'store_name'    => 'Sagara Baja',
				'store_tagline' => 'Toko Material & Logistik Bangunan',
				'store_address' => 'Jl. Raya Bantar Gebang No 53, Setu, Bekasi',
				'store_phone'   => '082127920930',
				'store_email'   => '',
			],
			'customer' => [
				'code'    => 'CS26000359',
				'name'    => 'Toko Berkah',
				'phone'   => '08123456789',
				'address' => 'Setu, Bekasi',
			],
		];
	}

	private function renderNote( array $note ): string {
		global $wpdb;
		$f = $this->noteFixtures();
		return ( new DeliveryNotePrintService() )->render( $note, $f['sale'], $f['items'], $f['store'], $f['customer'], 'Dita', $wpdb );
	}

	private function test_driver_name_snapshot_wins(): void {
		global $wpdb;
		$this->seedDriver( 902, 'Fahad Fadilah' );
		$note = $this->noteFixtures()['note'];
		// Snapshot 'Aziz' terisi DAN employee_id menunjuk karyawan lain:
		// snapshot menang — nama di kotak kendaraan tidak boleh
		// diganti nama karyawan dari employee_id.
		$note['driver_employee_id'] = 902;
		$name = DeliveryNotePrintService::driverNameForNote( $note, $wpdb );
		assert( $name === 'Aziz', "Snapshot driver harus dipakai apa adanya. Dapat: " . var_export( $name, true ) );
		assert( str_contains( $this->renderNote( $note ), 'Driver: Aziz' ), 'Kotak kendaraan harus menampilkan snapshot Aziz, bukan Fahad.' );
		assert( ! str_contains( $this->renderNote( $note ), 'Fahad Fadilah' ), 'Nama karyawan dari employee_id tidak boleh muncul bila snapshot terisi.' );
		echo "  [PASS] test_driver_name_snapshot_wins\n";
	}

	private function test_driver_name_from_employee_when_snapshot_empty(): void {
		global $wpdb;
		$this->seedDriver( 901, 'Didan Sulamarela' );
		$note = $this->noteFixtures()['note'];
		$note['driver_name']        = '';
		$note['driver_employee_id'] = 901;
		$name = DeliveryNotePrintService::driverNameForNote( $note, $wpdb );
		assert( $name === 'Didan Sulamarela', "Snapshot kosong + employee_id harus memakai nama karyawan. Dapat: " . var_export( $name, true ) );
		assert( str_contains( $this->renderNote( $note ), 'Driver: Didan Sulamarela' ), 'Kotak kendaraan harus menampilkan nama karyawan Didan Sulamarela.' );
		echo "  [PASS] test_driver_name_from_employee_when_snapshot_empty\n";
	}

	private function test_driver_name_falls_back_to_driver_label_when_employee_missing(): void {
		global $wpdb;
		$note = $this->noteFixtures()['note'];
		$note['driver_name']        = '';
		$note['driver_employee_id'] = 999;
		$name = DeliveryNotePrintService::driverNameForNote( $note, $wpdb );
		assert( $name === 'Driver', "Karyawan driver tidak ditemukan harus tampil label jabatan 'Driver'. Dapat: " . var_export( $name, true ) );
		assert( str_contains( $this->renderNote( $note ), 'Driver: Driver' ), 'Kotak kendaraan harus menampilkan label Driver bila data karyawan hilang.' );
		echo "  [PASS] test_driver_name_falls_back_to_driver_label_when_employee_missing\n";
	}

	private function test_driver_name_null_without_driver(): void {
		global $wpdb;
		$note = $this->noteFixtures()['note'];
		$note['driver_name']        = '';
		$note['driver_employee_id'] = 0;
		$name = DeliveryNotePrintService::driverNameForNote( $note, $wpdb );
		assert( $name === null, 'Tanpa driver sama sekali resolver harus null. Dapat: ' . var_export( $name, true ) );

		// Tanpa driver + tanpa kendaraan: kotak menampilkan "—".
		$note['vehicle_no'] = '';
		$html = $this->renderNote( $note );
		assert( str_contains( $html, 'No. Kendaraan: —' ) && str_contains( $html, 'Driver: —' ), 'Tanpa kendaraan + driver, kotak harus menampilkan "—" seperti sebelumnya.' );

		// Kendaraan terisi, driver kosong: hanya nomor kendaraan tampil.
		$note['vehicle_no'] = 'B 1234 CD';
		$html = $this->renderNote( $note );
		assert( str_contains( $html, 'No. Kendaraan: B 1234 CD' ) && ! str_contains( $html, 'Driver:' ), 'Kendaraan tanpa driver tidak boleh memuat label Driver.' );
		echo "  [PASS] test_driver_name_null_without_driver\n";
	}

	private function test_two_notes_keep_their_own_drivers(): void {
		$this->seedDriver( 902, 'Fahad Fadilah' );
		$f = $this->noteFixtures();

		$note_a = $f['note'];
		$note_a['doc_number'] = 'SJ-SB/2026/00001';
		$note_a['driver_name'] = 'Didan Sulamarela';
		$note_a['driver_employee_id'] = 901;

		$note_b = $f['note'];
		$note_b['doc_number'] = 'SJ-SB/2026/00002';
		$note_b['driver_name'] = '';
		$note_b['driver_employee_id'] = 902;

		$html_a = $this->renderNote( $note_a );
		$html_b = $this->renderNote( $note_b );
		assert( str_contains( $html_a, 'Driver: Didan Sulamarela' ) && ! str_contains( $html_a, 'Fahad Fadilah' ), 'Surat jalan A harus memuat Didan saja.' );
		assert( str_contains( $html_b, 'Driver: Fahad Fadilah' ) && ! str_contains( $html_b, 'Didan Sulamarela' ), 'Surat jalan B harus memuat Fahad saja.' );

		// Penonton non-pelaku mencetak ulang: tanda tangan tidak berubah.
		assert( $this->renderNote( $note_a ) === $html_a, 'Cetak ulang surat jalan A harus identik (nama tidak boleh berubah).' );
		assert( $this->renderNote( $note_b ) === $html_b, 'Cetak ulang surat jalan B harus identik (nama tidak boleh berubah).' );
		echo "  [PASS] test_two_notes_keep_their_own_drivers\n";
	}

	private function test_signature_driver_blank_without_driver(): void {
		$note = $this->noteFixtures()['note'];
		$note['driver_name']        = '';
		$note['driver_employee_id'] = 0;
		$note['vehicle_no']         = 'B 1234 CD';
		$html = $this->renderNote( $note );
		assert( str_contains( $html, 'Driver,' ), 'Blok tengah harus berlabel Driver meski tanpa driver.' );
		assert( substr_count( $html, '____________________' ) === 1, 'Tanpa driver, hanya blok Driver yang garis kosong; Penerima terisi nama pelanggan.' );
		assert( str_contains( $html, 'No. Kendaraan: B 1234 CD' ) && ! str_contains( $html, 'Driver: ' ), 'Kotak kendaraan tanpa driver tidak boleh memuat nama driver.' );
		echo "  [PASS] test_signature_driver_blank_without_driver\n";
	}

	private function test_signature_driver_label_when_employee_missing(): void {
		$note = $this->noteFixtures()['note'];
		$note['driver_name']        = '';
		$note['driver_employee_id'] = 999;
		$html = $this->renderNote( $note );
		assert( str_contains( $html, '( Driver )' ), 'Karyawan driver hilang: blok Driver harus tampil label jabatan "Driver".' );
		echo "  [PASS] test_signature_driver_label_when_employee_missing\n";
	}

	private function test_signature_recipient_name(): void {
		$f = $this->noteFixtures();

		// Isian penerima SJ menang atas nama pelanggan pemesan.
		$note = $f['note'];
		$note['recipient_name'] = 'Pak Haji Umar';
		$html = ( new DeliveryNotePrintService() )->render( $note, $f['sale'], $f['items'], $f['store'], $f['customer'], 'Dita' );
		assert( str_contains( $html, '( Pak Haji Umar )' ), 'Blok Penerima harus memuat isian penerima SJ bila terisi.' );
		assert( ! str_contains( $html, '( Toko Berkah )' ), 'Nama pelanggan tidak boleh menggantikan isian penerima SJ di blok Penerima.' );

		// Tanpa isian penerima dan tanpa pelanggan: garis kosong.
		$html_umum = ( new DeliveryNotePrintService() )->render( $f['note'], $f['sale'], $f['items'], $f['store'], null, 'Dita' );
		assert( str_contains( $html_umum, '( ____________________ )' ), 'Tanpa penerima/pelanggan, blok Penerima tetap garis kosong.' );
		echo "  [PASS] test_signature_recipient_name\n";
	}
}
