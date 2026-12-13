<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\IdempotencyRegistry;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;

/**
 * MockWPDB yang menggagalkan upsert klaim idempotensi — injeksi
 * kegagalan DB untuk membuktikan claim() melempar pesan bersih.
 */
class IdemFailingWPDB extends \MockWPDB {
	public function query( string $query ): int|false {
		if ( stripos( $query, 'INSERT INTO' ) !== false && stripos( $query, 'sb_idempotency_keys' ) !== false ) {
			$this->queries[]  = $query;
			$this->last_error = 'Simulasi gagal upsert klaim idempotensi';
			return false;
		}
		return parent::query( $query );
	}
}

/**
 * IdempotencyRegistryTest — regresi deadlock draft PO bersamaan
 * (0.17.22): claim() lama membaca SELECT ... FOR UPDATE sebelum
 * INSERT; gap lock rentang indeks uniknya mendeadlock insert
 * transaksi lain bahkan dengan kunci berbeda. Klaim kini satu
 * upsert atomik bersentinel (NULL = klaim baru, 0 = baris lama
 * belum selesai, > 0 = replay), dibaca FOR UPDATE sesudahnya.
 *
 * Konkurensi sungguhan tidak bisa dibuktikan mock satu proses —
 * itu dibuktikan koordinator di MariaDB; tes ini mengunci
 * semantik sentinel, urutan SQL, dan perilaku PO di atasnya.
 */
class IdempotencyRegistryTest {

	public function run(): void {
		$this->test_dua_kunci_berbeda_scope_sama_klaim_baru_dan_complete();
		$this->test_kunci_sama_sesudah_complete_replay_tanpa_baris_kedua();
		$this->test_baris_lama_belum_selesai_ditolak();
		$this->test_sql_klaim_upsert_tanpa_select_for_update_sebelumnya();
		$this->test_kegagalan_db_melempar_pesan_bersih();
		$this->test_po_dua_kunci_berbeda_dan_kunci_sama_replay();
	}

	private function freshDb(): \MockWPDB {
		global $wpdb;
		$wpdb = new \MockWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		return $wpdb;
	}

	private function rowOf( \MockWPDB $wpdb, string $scope, string $key ): ?array {
		foreach ( $wpdb->tables['wp_sb_idempotency_keys'] as $row ) {
			if ( ( $row['scope'] ?? '' ) === $scope && ( $row['idem_key'] ?? '' ) === $key ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Inti bug: dua kunci BERBEDA dalam scope sama harus sama-sama
	 * klaim baru (return null) dan bisa complete masing-masing —
	 * kunci kedua tidak boleh tertelan/tertolak gara-gara kunci
	 * pertama. Actor 0 tersimpan NULL, bukan 0.
	 */
	private function test_dua_kunci_berbeda_scope_sama_klaim_baru_dan_complete(): void {
		$wpdb     = $this->freshDb();
		$registry = new IdempotencyRegistry( $wpdb );

		assert( $registry->claim( 'purchase_order_create', 'po-kunci-a', 7 ) === null, 'Klaim kunci pertama harus baru (null).' );
		assert( $registry->claim( 'purchase_order_create', 'po-kunci-b', 0 ) === null, 'Klaim kunci berbeda harus baru (null), bukan replay/tolak.' );

		$row_a = $this->rowOf( $wpdb, 'purchase_order_create', 'po-kunci-a' );
		$row_b = $this->rowOf( $wpdb, 'purchase_order_create', 'po-kunci-b' );
		assert( $row_a !== null && $row_b !== null, 'Dua baris klaim harus tercatat.' );
		assert( $row_a['result_id'] === null && $row_b['result_id'] === null, 'Klaim baru result_id harus NULL sebelum complete.' );
		assert( (int) $row_a['actor_user_id'] === 7, 'Actor klaim pertama harus tercatat.' );
		assert( $row_b['actor_user_id'] === null, 'Actor 0 harus tersimpan NULL, bukan 0.' );
		assert( ! empty( $row_a['created_at'] ) && $row_a['created_at'] === $row_a['updated_at'], 'Tanggal klaim harus terisi dari current_time.' );

		$registry->complete( 'purchase_order_create', 'po-kunci-a', 101 );
		$registry->complete( 'purchase_order_create', 'po-kunci-b', 102 );
		assert( $registry->findResult( 'purchase_order_create', 'po-kunci-a' ) === 101, 'Hasil kunci pertama harus 101.' );
		assert( $registry->findResult( 'purchase_order_create', 'po-kunci-b' ) === 102, 'Hasil kunci kedua harus 102.' );
		echo "  [PASS] test_dua_kunci_berbeda_scope_sama_klaim_baru_dan_complete\n";
	}

	/**
	 * Kunci sama sesudah complete: replay result_id asal, tanpa
	 * baris kedua dan tanpa menimpa actor/result baris asal.
	 */
	private function test_kunci_sama_sesudah_complete_replay_tanpa_baris_kedua(): void {
		$wpdb     = $this->freshDb();
		$registry = new IdempotencyRegistry( $wpdb );

		assert( $registry->claim( 'purchase_order_create', 'po-kunci-sama', 7 ) === null, 'Klaim pertama harus baru.' );
		$registry->complete( 'purchase_order_create', 'po-kunci-sama', 55 );

		assert( $registry->claim( 'purchase_order_create', 'po-kunci-sama', 9 ) === 55, 'Kunci sama sesudah complete harus replay result_id asal.' );
		assert( count( $wpdb->tables['wp_sb_idempotency_keys'] ) === 1, 'Replay tidak boleh membuat baris kedua.' );
		$row = $this->rowOf( $wpdb, 'purchase_order_create', 'po-kunci-sama' );
		assert( (int) $row['result_id'] === 55 && (int) $row['actor_user_id'] === 7, 'Upsert replay tidak boleh menimpa result/actor asal.' );
		echo "  [PASS] test_kunci_sama_sesudah_complete_replay_tanpa_baris_kedua\n";
	}

	/**
	 * Baris lama belum selesai (result_id NULL, mis. operasi asal
	 * commit tanpa complete) ditolak — tidak dianggap klaim baru.
	 * Upsert mengubahnya jadi sentinel 0; klaim berikutnya atas
	 * sentinel 0 juga ditolak, dan findResult tidak mengembalikan
	 * 0 sebagai hasil.
	 */
	private function test_baris_lama_belum_selesai_ditolak(): void {
		$wpdb     = $this->freshDb();
		$registry = new IdempotencyRegistry( $wpdb );
		$wpdb->insert( $wpdb->prefix . 'sb_idempotency_keys', [
			'scope' => 'purchase_order_create', 'idem_key' => 'po-kunci-gantung',
			'result_id' => null, 'actor_user_id' => 7,
			'created_at' => '2026-12-13 00:00:00', 'updated_at' => '2026-12-13 00:00:00',
		] );

		foreach ( [ 1, 2 ] as $attempt ) {
			$thrown = false;
			try {
				$registry->claim( 'purchase_order_create', 'po-kunci-gantung', 7 );
			} catch ( \RuntimeException $e ) {
				$thrown = str_contains( $e->getMessage(), 'sedang diproses' );
			}
			assert( $thrown, "Klaim atas baris belum selesai (percobaan {$attempt}) harus ditolak." );
		}
		assert( count( $wpdb->tables['wp_sb_idempotency_keys'] ) === 1, 'Penolakan tidak boleh membuat baris kedua.' );
		$row = $this->rowOf( $wpdb, 'purchase_order_create', 'po-kunci-gantung' );
		assert( (int) $row['result_id'] === 0, 'Baris lama NULL harus menjadi sentinel 0 sesudah upsert.' );
		assert( $registry->findResult( 'purchase_order_create', 'po-kunci-gantung' ) === null, 'findResult sentinel 0 harus null, bukan 0.' );
		echo "  [PASS] test_baris_lama_belum_selesai_ditolak\n";
	}

	/**
	 * Urutan SQL adalah perbaikannya: upsert ON DUPLICATE KEY
	 * UPDATE sentinel harus query klaim PERTAMA — tidak ada
	 * SELECT ... FOR UPDATE sebelum upsert (gap lock itulah
	 * penyebab deadlock); baca FOR UPDATE hanya sesudahnya.
	 * Actor 0 tampil sebagai literal NULL di VALUES.
	 */
	private function test_sql_klaim_upsert_tanpa_select_for_update_sebelumnya(): void {
		$wpdb     = $this->freshDb();
		$registry = new IdempotencyRegistry( $wpdb );
		$wpdb->queries = [];

		assert( $registry->claim( 'purchase_order_create', 'po-kunci-sql', 0 ) === null, 'Klaim baru harus null.' );

		$upsert_idx = null;
		$select_idx = null;
		foreach ( $wpdb->queries as $i => $q ) {
			if ( $upsert_idx === null && stripos( (string) $q, 'ON DUPLICATE KEY UPDATE' ) !== false ) {
				$upsert_idx = $i;
			}
			if ( $select_idx === null && preg_match( '/SELECT .*FOR UPDATE/is', (string) $q ) ) {
				$select_idx = $i;
			}
		}
		assert( $upsert_idx !== null, 'SQL klaim harus memakai ON DUPLICATE KEY UPDATE.' );
		assert( stripos( (string) $wpdb->queries[ $upsert_idx ], 'result_id = IF(result_id IS NULL, 0, result_id)' ) !== false, 'Upsert harus memakai sentinel IF(result_id IS NULL, 0, result_id).' );
		assert( $select_idx !== null && $select_idx > $upsert_idx, 'SELECT ... FOR UPDATE hanya boleh sesudah upsert, tidak sebelumnya.' );
		assert( preg_match( "/VALUES \('purchase_order_create', 'po-kunci-sql', NULL, NULL, '/", (string) $wpdb->queries[ $upsert_idx ] ) === 1, 'Actor 0 harus literal NULL di VALUES, bukan 0.' );
		echo "  [PASS] test_sql_klaim_upsert_tanpa_select_for_update_sebelumnya\n";
	}

	/**
	 * Kegagalan DB pada upsert melempar pesan bersih yang sama
	 * seperti perilaku lama, tanpa last_error mentah.
	 */
	private function test_kegagalan_db_melempar_pesan_bersih(): void {
		global $wpdb;
		$wpdb = new IdemFailingWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		$registry = new IdempotencyRegistry( $wpdb );

		$thrown = false;
		try {
			$registry->claim( 'purchase_order_create', 'po-kunci-gagal', 7 );
		} catch ( \RuntimeException $e ) {
			$thrown = $e->getMessage() === 'Gagal mencatat kunci idempotensi.';
		}
		assert( $thrown, 'Upsert gagal harus melempar pesan bersih Gagal mencatat kunci idempotensi.' );
		echo "  [PASS] test_kegagalan_db_melempar_pesan_bersih\n";
	}

	/**
	 * Level PO (seed minimal pola AuditSedangATest): dua kunci
	 * berbeda menghasilkan dua draft PO; kunci sama mengembalikan
	 * PO asal tanpa PO ketiga.
	 */
	private function test_po_dua_kunci_berbeda_dan_kunci_sama_replay(): void {
		$wpdb = $this->freshDb();
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG-1', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton 8mm', 'base_unit_id' => 1,
			'cost_price' => 40000, 'avg_cost' => 40000,
			'sell_price_retail' => 50000, 'sell_price_wholesale' => 48000, 'sell_price_project' => 46000,
			'status' => 'active', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [
			'id' => 1, 'code' => 'SUP-001', 'name' => 'Supplier Uji', 'phone' => '021-999', 'is_active' => 1,
		] );

		$po_svc = new PurchaseOrderService( $wpdb, new NumberingService( $wpdb ), new SupplierRepository( $wpdb ) );
		$data   = [
			'supplier_id' => 1, 'warehouse_id' => 1, 'po_date' => '2026-12-01', 'created_by' => 1,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000 ] ],
		];

		$data['idempotency_key'] = 'po-draft-kunci-a';
		$first = $po_svc->createDraft( $data );
		$data['idempotency_key'] = 'po-draft-kunci-b';
		$second = $po_svc->createDraft( $data );
		assert( $second !== $first, 'Dua kunci berbeda harus menghasilkan dua PO berbeda.' );
		assert( count( $wpdb->tables['wp_sb_purchase_orders'] ) === 2, 'Harus tepat dua PO dari dua kunci berbeda.' );

		$data['idempotency_key'] = 'po-draft-kunci-a';
		$replay = $po_svc->createDraft( $data );
		assert( $replay === $first, 'Kunci sama harus replay PO asal.' );
		assert( count( $wpdb->tables['wp_sb_purchase_orders'] ) === 2, 'Replay kunci sama tidak boleh membuat PO ketiga.' );
		echo "  [PASS] test_po_dua_kunci_berbeda_dan_kunci_sama_replay\n";
	}
}
