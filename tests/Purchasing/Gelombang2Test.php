<?php
namespace SagaraBaja\Tests\Purchasing;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_024_AverageCost;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PeriodService;
use SagaraBaja\Modules\Accounting\Services\ReportService;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Purchasing\Services\GoodsReceiptService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Purchasing\Services\SupplierPaymentService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * Gelombang2Test — perbaikan audit 0.17.11 Gelombang 2 (Pembelian & HPP),
 * atas 7 keputusan user 8 Des 2026 butir 2 (C-07 rata-rata, HPP dijurnal
 * tiap jualan) + butir 4 (penyetuju PO ≠ pembuat, bayar hutang ≤ nilai
 * barang diterima) dan temuan S3/S4/S5/M7.
 *
 * Tiap metode tes mulai dari keadaan segar (reset + migrasi + seed) agar
 * tidak bergantung pada urutan tes lain.
 */
class Gelombang2Test {
	private NumberingService $numbering;
	private JournalService $journal;
	private PeriodService $periods;
	private ReportService $reports;
	private StockService $stock;
	private ProductRepository $products;
	private PurchaseOrderService $po_svc;
	private GoodsReceiptService $gr_svc;
	private SupplierPaymentService $pay_svc;
	private SaleService $sale_svc;

	private string $today;
	private string $from;

	public function run(): void {
		$this->test_migration_024_adds_columns();
		$this->test_gr_journal_net_sama_dengan_grand_total();
		$this->test_gr_bertahap_jumlah_jurnal_sama_grand_total();
		$this->test_bayar_hutang_dibatasi_nilai_terima();
		$this->test_bayar_lunas_hanya_setelah_terima_penuh();
		$this->test_terima_ganda_bersamaan_ditolak();
		$this->test_penyetuju_po_harus_berbeda_dari_pembuat();
		$this->test_publish_menjurnal_hpp_dengan_avg_cost();
		$this->test_avg_cost_bergerak_setelah_gr();
		$this->test_hpp_fallback_harga_beli_dan_master();
		$this->test_laba_kotor_di_laporan();
		$this->test_void_membalik_jurnal_hpp();
		$this->test_batas_bayar_po_lama_tanpa_net_amount();
		$this->test_avg_cost_awal_dengan_stok_lama();
	}

	// ── Keadaan segar ────────────────────────────────────────────────────────

	private function fresh(): void {
		global $wpdb;
		$wpdb->reset();

		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_024_AverageCost( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$this->numbering = new NumberingService( $wpdb );
		$this->journal   = new JournalService( $wpdb, $this->numbering );
		$this->periods   = new PeriodService( $wpdb, $this->journal );
		$this->reports   = new ReportService( $wpdb, $this->journal, $this->periods );
		$this->stock     = new StockService( $wpdb );
		$this->products  = new ProductRepository( $wpdb );

		$this->today = substr( current_time( 'mysql' ), 0, 10 );
		$this->from  = substr( $this->today, 0, 8 ) . '01';

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG-UTAMA', 'name' => 'Gudang Utama' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm', 'base_unit_id' => 1, 'status' => 'active',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 2, 'sku' => 'SMN-001', 'name' => 'Semen Tiga Roda 50kg', 'base_unit_id' => 1, 'status' => 'active',
		] );
		// Produk 3 punya harga pokok master (cost_price) untuk tes fallback HPP.
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 3, 'sku' => 'BJA-002', 'name' => 'Besi Beton Polos 10mm', 'base_unit_id' => 1, 'cost_price' => 40000, 'status' => 'active',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [
			'id' => 1, 'code' => 'SUP-001', 'name' => 'PT Krakatau Steel', 'phone' => '021-999', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji', 'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1,
		] );

		$suppliers    = new SupplierRepository( $wpdb );
		$this->po_svc  = new PurchaseOrderService( $wpdb, $this->numbering, $suppliers );
		$this->gr_svc  = new GoodsReceiptService( $wpdb, $this->numbering, $this->stock, $this->po_svc, $this->journal );
		$this->pay_svc = new SupplierPaymentService( $wpdb, $this->numbering, $this->po_svc, $suppliers, $this->journal );
		$this->sale_svc = new SaleService( $wpdb, $this->numbering, $this->stock, $this->journal );
	}

	// ── Pembantu ─────────────────────────────────────────────────────────────

	private function accountId( string $code ): int {
		$account = $this->journal->getAccountByCode( $code );
		assert( $account !== null, "Akun {$code} harus ada." );
		return (int) $account['id'];
	}

	private function balanceOf( string $code ): int {
		return $this->journal->accountBalance( $this->accountId( $code ) );
	}

	private function lineFor( array $journal, string $code ): ?array {
		$account_id = $this->accountId( $code );
		foreach ( $journal['lines'] as $line ) {
			if ( (int) $line['account_id'] === $account_id ) {
				return $line;
			}
		}
		return null;
	}

	private function entryAmount( array $entries, string $code ): ?int {
		foreach ( $entries as $entry ) {
			if ( ( $entry['account']['code'] ?? '' ) === $code ) {
				return (int) $entry['amount'];
			}
		}
		return null;
	}

	/**
	 * Buat PO yang sudah disetujui. Mengembalikan [po_id, po_item_id_1, po_item_id_2].
	 * Tanpa diskon bila $discounts kosong: grand_total = 10 × 50000 + 5 × 20000 = 600000.
	 */
	private function makeApprovedPo( array $discounts = [] ): array {
		$po_id = $this->po_svc->createDraft( [
			'supplier_id'     => 1,
			'warehouse_id'    => 1,
			'po_date'         => $this->today,
			'discount_amount' => $discounts['header'] ?? 0,
			'created_by'      => $discounts['created_by'] ?? 0,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000, 'discount_amount' => $discounts['line1'] ?? 0 ],
				[ 'product_id' => 2, 'unit_id' => 1, 'qty_ordered' => 5,  'unit_cost' => 20000, 'discount_amount' => 0 ],
			],
		] );
		$this->po_svc->approve( $po_id, $discounts['approved_by'] ?? 0 );
		$items = $this->po_svc->getItems( $po_id );
		return [ $po_id, (int) $items[0]['id'], (int) $items[1]['id'] ];
	}

	private function makeSale( int $product_id, int $qty, int $unit_price ): int {
		$sale_id = $this->sale_svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => $this->today,
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => $product_id, 'unit_id' => 1, 'qty' => $qty, 'unit_price' => $unit_price, 'discount_amount' => 0 ],
			],
		] );
		$this->sale_svc->publish( $sale_id );
		// 0.17.91 (gabungan): hanya uang nyata yang melunasi yang
		// mengeluarkan stok + HPP — kasbon tidak lagi. Skenario
		// HPP/laba/void memakai pelunasan tunai penuh.
		$this->sale_svc->addPayment( $sale_id, [ 'method' => 'tunai', 'amount' => $qty * $unit_price, 'created_by' => 1 ] );
		return $sale_id;
	}

	private function expectInvalid( callable $fn, string $message ): void {
		$thrown = false;
		try {
			$fn();
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, $message );
	}

	private function expectRuntime( callable $fn, string $message ): void {
		$thrown = false;
		try {
			$fn();
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, $message );
	}

	// ── Migrasi ──────────────────────────────────────────────────────────────

	private function test_migration_024_adds_columns(): void {
		global $wpdb;
		$this->fresh();
		$alters = array_filter(
			$wpdb->queries,
			fn( $q ) => str_contains( (string) $q, 'ADD COLUMN' )
		);
		$joined = implode( "\n", $alters );
		assert( str_contains( $joined, 'ADD COLUMN `avg_cost`' ), 'Migrasi harus menambah kolom avg_cost di sb_products.' );
		assert( str_contains( $joined, 'ADD COLUMN `last_purchase_cost`' ), 'Migrasi harus menambah kolom last_purchase_cost di sb_products.' );
		assert( str_contains( $joined, 'ADD COLUMN `net_amount`' ), 'Migrasi harus menambah kolom net_amount di sb_goods_receipt_items.' );
		echo "  [PASS] test_migration_024_adds_columns\n";
	}

	// ── S3: jurnal GR nilai bersih ───────────────────────────────────────────

	private function test_gr_journal_net_sama_dengan_grand_total(): void {
		$this->fresh();
		// Baris 1: 10 × 50000 − diskon baris 50000 = 450000.
		// Baris 2: 5 × 20000 = 100000. Subtotal 550000, diskon header
		// 50000 → grand_total 500000.
		// Alokasi diskon header: baris 1 floor(50000×450000/550000) =
		// 40909, baris 2 = sisa 9091. Nilai bersih: 409091 + 90909.
		[ $po_id, $item1, $item2 ] = $this->makeApprovedPo( [ 'line1' => 50000, 'header' => 50000 ] );
		$po = $this->po_svc->find( $po_id );
		assert( (int) $po['grand_total'] === 500000, 'Grand total PO harus 500000.' );

		$receipt_id = $this->gr_svc->receive( $po_id, [
			[ 'po_item_id' => $item1, 'qty_received' => 10 ],
			[ 'po_item_id' => $item2, 'qty_received' => 5 ],
		], 1 );

		$j = $this->journal->findByRef( 'goods_receipt', $receipt_id );
		assert( $j !== null, 'Penerimaan harus membuat jurnal.' );
		$dr = $this->lineFor( $j, '1104' );
		$cr = $this->lineFor( $j, '2101' );
		assert( $dr !== null && (int) $dr['debit'] === 500000, 'Jurnal GR harus Dr Persediaan 500000 (nilai bersih = grand_total). Dapat: ' . var_export( $dr['debit'] ?? null, true ) . '.' );
		assert( $cr !== null && (int) $cr['credit'] === 500000, 'Jurnal GR harus Cr Hutang Usaha 500000.' );

		$rows = [];
		foreach ( $this->gr_svc->getReceiptItems( $receipt_id ) as $row ) {
			$rows[ (int) $row['po_item_id'] ] = (int) $row['net_amount'];
		}
		assert( $rows[ $item1 ] === 409091, 'net_amount baris 1 harus 409091. Dapat: ' . var_export( $rows[ $item1 ] ?? null, true ) . '.' );
		assert( $rows[ $item2 ] === 90909, 'net_amount baris 2 harus 90909. Dapat: ' . var_export( $rows[ $item2 ] ?? null, true ) . '.' );
		assert( $this->po_svc->getReceivedNetValue( $po_id ) === 500000, 'Nilai terima bersih PO harus 500000.' );
		echo "  [PASS] test_gr_journal_net_sama_dengan_grand_total\n";
	}

	private function test_gr_bertahap_jumlah_jurnal_sama_grand_total(): void {
		$this->fresh();
		// PO satu baris: 10 × 50000, diskon header 100000 → grand_total 400000.
		$po_id = $this->po_svc->createDraft( [
			'supplier_id'     => 1,
			'warehouse_id'    => 1,
			'po_date'         => $this->today,
			'discount_amount' => 100000,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000 ],
			],
		] );
		$this->po_svc->approve( $po_id, 6 );
		$items = $this->po_svc->getItems( $po_id );
		$item1 = (int) $items[0]['id'];
		$po = $this->po_svc->find( $po_id );
		assert( (int) $po['grand_total'] === 400000, 'Grand total PO harus 400000.' );

		$r1 = $this->gr_svc->receive( $po_id, [
			[ 'po_item_id' => $item1, 'qty_received' => 4 ],
		], 1 );
		$j1 = $this->journal->findByRef( 'goods_receipt', $r1 );
		$dr1 = $this->lineFor( $j1, '1104' );
		assert( (int) $dr1['debit'] === 160000, 'Jurnal terima pertama harus 160000 (400000 × 4/10). Dapat: ' . var_export( $dr1['debit'] ?? null, true ) . '.' );

		$r2 = $this->gr_svc->receive( $po_id, [
			[ 'po_item_id' => $item1, 'qty_received' => 6 ],
		], 1 );
		$j2 = $this->journal->findByRef( 'goods_receipt', $r2 );
		$dr2 = $this->lineFor( $j2, '1104' );
		assert( (int) $dr2['debit'] === 240000, 'Jurnal terima pelengkap harus 240000 (sisa bersih, bukan pembulatan ulang). Dapat: ' . var_export( $dr2['debit'] ?? null, true ) . '.' );

		assert( (int) $dr1['debit'] + (int) $dr2['debit'] === 400000, 'Σ jurnal penerimaan harus sama dengan grand_total 400000.' );
		assert( $this->po_svc->getReceivedNetValue( $po_id ) === 400000, 'Nilai terima bersih PO harus 400000.' );
		echo "  [PASS] test_gr_bertahap_jumlah_jurnal_sama_grand_total\n";
	}

	// ── S3/M7: batas bayar hutang ────────────────────────────────────────────

	private function test_bayar_hutang_dibatasi_nilai_terima(): void {
		$this->fresh();
		[ $po_id, $item1, $item2 ] = $this->makeApprovedPo();
		$this->gr_svc->receive( $po_id, [
			[ 'po_item_id' => $item1, 'qty_received' => 4 ],
		], 1 );
		assert( $this->po_svc->getReceivedNetValue( $po_id ) === 200000, 'Nilai terima harus 200000 (4 × 50000).' );

		$this->expectInvalid(
			fn() => $this->pay_svc->recordPayment( $po_id, [ 'amount' => 200001, 'method' => 'tunai', 'created_by' => 1 ] ),
			'Bayar 200001 atas barang yang baru diterima 200000 harus ditolak.'
		);
		$po = $this->po_svc->find( $po_id );
		assert( (int) $po['paid_amount'] === 0, 'paid_amount harus tetap 0 — pembayaran yang ditolak tidak boleh mengubah apa pun.' );

		$result = $this->pay_svc->recordPayment( $po_id, [ 'amount' => 200000, 'method' => 'tunai', 'created_by' => 1 ] );
		assert( $result['paid_amount'] === 200000, 'Bayar tepat nilai terima (200000) harus berhasil.' );
		assert( $result['outstanding'] === 400000, 'Sisa hutang harus 400000.' );
		echo "  [PASS] test_bayar_hutang_dibatasi_nilai_terima\n";
	}

	private function test_bayar_lunas_hanya_setelah_terima_penuh(): void {
		$this->fresh();
		[ $po_id, $item1, $item2 ] = $this->makeApprovedPo();
		$this->gr_svc->receive( $po_id, [
			[ 'po_item_id' => $item1, 'qty_received' => 4 ],
		], 1 );

		$thrown = false;
		$message = '';
		try {
			$this->pay_svc->recordPayment( $po_id, [ 'amount' => 600000, 'method' => 'tunai', 'created_by' => 1 ] );
		} catch ( \InvalidArgumentException $e ) {
			$thrown  = true;
			$message = $e->getMessage();
		}
		assert( $thrown, 'Bayar penuh 600000 padahal baru diterima 200000 harus ditolak.' );
		assert( str_contains( $message, 'sudah diterima' ), "Pesan penolakan harus menyebut nilai barang yang sudah diterima. Dapat: {$message}." );

		$this->gr_svc->receive( $po_id, [
			[ 'po_item_id' => $item1, 'qty_received' => 6 ],
			[ 'po_item_id' => $item2, 'qty_received' => 5 ],
		], 1 );
		$result = $this->pay_svc->recordPayment( $po_id, [ 'amount' => 600000, 'method' => 'tunai', 'created_by' => 1 ] );
		assert( $result['status'] === 'lunas', "PO boleh lunas setelah barang diterima penuh. Status: {$result['status']}." );
		assert( $result['outstanding'] === 0, 'Sisa hutang harus 0 setelah pelunasan.' );
		echo "  [PASS] test_bayar_lunas_hanya_setelah_terima_penuh\n";
	}

	// ── S5: kunci baris item PO ──────────────────────────────────────────────

	private function test_terima_ganda_bersamaan_ditolak(): void {
		$this->fresh();
		global $wpdb;
		[ $po_id, $item1, $item2 ] = $this->makeApprovedPo();
		$this->gr_svc->receive( $po_id, [
			[ 'po_item_id' => $item1, 'qty_received' => 6 ],
		], 1 );

		// Simulasi penerimaan kedua yang "bersamaan": mencoba menerima
		// baris yang sama 10 lagi — cek kumulatif di dalam transaksi
		// (setelah kunci baris) harus menolaknya.
		$this->expectInvalid(
			fn() => $this->gr_svc->receive( $po_id, [
				[ 'po_item_id' => $item1, 'qty_received' => 10 ],
			], 1 ),
			'Penerimaan kedua atas baris yang sama (6 + 10 > 10) harus ditolak.'
		);

		$items = $this->po_svc->getItems( $po_id );
		assert( (float) $items[0]['qty_received'] === 6.0, 'qty_received harus tetap 6 — tidak boleh ganda.' );
		assert( $this->stock->get_balance( 1, 1 ) === 6.0, 'Stok harus tetap 6 — penerimaan kedua tidak boleh menambah stok.' );
		assert( count( $this->po_svc->getReceipts( $po_id ) ) === 1, 'PO harus tetap punya 1 tanda terima.' );

		// Lengkapi penerimaan, lalu coba terima lagi — PO 'diterima'
		// tidak bisa diterima lagi sama sekali.
		$this->gr_svc->receive( $po_id, [
			[ 'po_item_id' => $item1, 'qty_received' => 4 ],
			[ 'po_item_id' => $item2, 'qty_received' => 5 ],
		], 1 );
		$this->expectRuntime(
			fn() => $this->gr_svc->receive( $po_id, [
				[ 'po_item_id' => $item1, 'qty_received' => 1 ],
			], 1 ),
			'Penerimaan atas PO yang sudah diterima penuh harus ditolak.'
		);
		$items = $this->po_svc->getItems( $po_id );
		assert( (float) $items[0]['qty_received'] === 10.0, 'qty_received harus tetap 10.' );
		assert( $this->stock->get_balance( 1, 1 ) === 10.0, 'Stok harus tetap 10.' );

		$locked = array_filter(
			$wpdb->queries,
			fn( $q ) => str_contains( (string) $q, 'wp_sb_purchase_items' ) && str_contains( (string) $q, 'FOR UPDATE' )
		);
		assert( count( $locked ) >= 1, 'Penerimaan harus mengunci baris item PO (SELECT ... FOR UPDATE).' );
		echo "  [PASS] test_terima_ganda_bersamaan_ditolak\n";
	}

	// ── M7: penyetuju ≠ pembuat ──────────────────────────────────────────────

	private function test_penyetuju_po_harus_berbeda_dari_pembuat(): void {
		$this->fresh();
		$po_id = $this->po_svc->createDraft( [
			'supplier_id'  => 1,
			'warehouse_id' => 1,
			'po_date'      => $this->today,
			'created_by'   => 5,
			'items'        => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000 ],
			],
		] );

		$this->expectRuntime(
			fn() => $this->po_svc->approve( $po_id, 5 ),
			'Pembuat PO (user 5) tidak boleh menyetujui PO buatannya sendiri.'
		);
		$po = $this->po_svc->find( $po_id );
		assert( $po['status'] === 'draft', 'PO yang ditolak persetujuannya harus tetap draft.' );

		$this->po_svc->approve( $po_id, 6 );
		$po = $this->po_svc->find( $po_id );
		assert( $po['status'] === 'disetujui', 'Penyetuju lain (user 6) harus bisa menyetujui PO.' );
		assert( (int) $po['approved_by'] === 6, 'approved_by harus 6.' );

		// PO lama tanpa pembuat tercatat (created_by 0) tetap bisa disetujui.
		$legacy_id = $this->po_svc->createDraft( [
			'supplier_id'  => 1,
			'warehouse_id' => 1,
			'po_date'      => $this->today,
			'items'        => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 1, 'unit_cost' => 50000 ],
			],
		] );
		$this->po_svc->approve( $legacy_id, 1 );
		assert( $this->po_svc->find( $legacy_id )['status'] === 'disetujui', 'PO tanpa pembuat tercatat harus tetap bisa disetujui.' );
		echo "  [PASS] test_penyetuju_po_harus_berbeda_dari_pembuat\n";
	}

	// ── S4/C-07: jurnal HPP + rata-rata bergerak ─────────────────────────────

	private function test_publish_menjurnal_hpp_dengan_avg_cost(): void {
		$this->fresh();
		[ $po_id, $item1, $item2 ] = $this->makeApprovedPo();
		$this->gr_svc->receive( $po_id, [
			[ 'po_item_id' => $item1, 'qty_received' => 10 ],
		], 1 );
		$product = $this->products->find_by_id( 1 );
		assert( abs( (float) ( $product['avg_cost'] ?? 0 ) - 50000.0 ) < 0.001, 'Harga pokok rata-rata harus 50000 setelah GR 10 × 50000.' );

		$sale_id = $this->makeSale( 1, 4, 60000 );

		$cogs = $this->journal->findByRef( 'sale_cogs', $sale_id );
		assert( $cogs !== null, 'Stok keluar (lunas) harus membuat jurnal HPP (sale_cogs).' );
		$dr = $this->lineFor( $cogs, '5101' );
		$cr = $this->lineFor( $cogs, '1104' );
		assert( $dr !== null && (int) $dr['debit'] === 200000, 'Jurnal HPP harus Dr 5101 sebesar 4 × 50000 = 200000. Dapat: ' . var_export( $dr['debit'] ?? null, true ) . '.' );
		assert( $cr !== null && (int) $cr['credit'] === 200000, 'Jurnal HPP harus Cr 1104 sebesar 200000.' );

		assert( $this->balanceOf( '1104' ) === 300000, 'Saldo Persediaan harus 300000 (500000 GR − 200000 HPP). Dapat: ' . $this->balanceOf( '1104' ) . '.' );
		assert( $this->balanceOf( '5101' ) === 200000, 'Saldo HPP harus 200000.' );
		assert( $this->balanceOf( '4101' ) === -240000, 'Saldo Penjualan harus −240000 (kredit 4 × 60000).' );
		echo "  [PASS] test_publish_menjurnal_hpp_dengan_avg_cost\n";
	}

	private function test_avg_cost_bergerak_setelah_gr(): void {
		$this->fresh();
		[ $po1, $item1, $item2 ] = $this->makeApprovedPo();
		$this->gr_svc->receive( $po1, [
			[ 'po_item_id' => $item1, 'qty_received' => 10 ],
		], 1 );
		$product = $this->products->find_by_id( 1 );
		assert( abs( (float) ( $product['avg_cost'] ?? 0 ) - 50000.0 ) < 0.001, 'Rata-rata pertama harus 50000.' );
		assert( abs( (float) ( $product['last_purchase_cost'] ?? 0 ) - 50000.0 ) < 0.001, 'Harga beli terakhir pertama harus 50000.' );

		// PO kedua, harga naik: 10 × 60000.
		$po2 = $this->po_svc->createDraft( [
			'supplier_id'  => 1,
			'warehouse_id' => 1,
			'po_date'      => $this->today,
			'items'        => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 60000 ],
			],
		] );
		$this->po_svc->approve( $po2, 6 );
		$items2 = $this->po_svc->getItems( $po2 );
		$this->gr_svc->receive( $po2, [
			[ 'po_item_id' => (int) $items2[0]['id'], 'qty_received' => 10 ],
		], 1 );

		$product = $this->products->find_by_id( 1 );
		assert( abs( (float) ( $product['avg_cost'] ?? 0 ) - 55000.0 ) < 0.001, 'Rata-rata harus bergerak ke (10×50000 + 10×60000)/20 = 55000. Dapat: ' . var_export( $product['avg_cost'] ?? null, true ) . '.' );
		assert( abs( (float) ( $product['last_purchase_cost'] ?? 0 ) - 60000.0 ) < 0.001, 'Harga beli terakhir harus 60000.' );
		echo "  [PASS] test_avg_cost_bergerak_setelah_gr\n";
	}

	private function test_hpp_fallback_harga_beli_dan_master(): void {
		$this->fresh();
		// Produk 3 belum pernah ada GR — HPP memakai harga pokok master.
		$this->stock->add_stock( 3, 1, 10.0, 'initial_stock', 'SEED/G2-001', 1, 40000, 'Stok awal produk 3' );
		assert( $this->products->unitCostForCogs( 3 ) === 40000.0, 'Harga pokok produk tanpa GR harus jatuh ke cost_price 40000.' );

		$sale_id = $this->makeSale( 3, 2, 50000 );
		$cogs = $this->journal->findByRef( 'sale_cogs', $sale_id );
		assert( $cogs !== null, 'Penjualan produk tanpa GR tetap harus menjurnal HPP (fallback cost_price).' );
		$dr = $this->lineFor( $cogs, '5101' );
		assert( $dr !== null && (int) $dr['debit'] === 80000, 'HPP fallback harus 2 × 40000 = 80000. Dapat: ' . var_export( $dr['debit'] ?? null, true ) . '.' );

		// Produk 2 tanpa GR dan tanpa cost_price — tidak ada dasar biaya,
		// jadi tidak ada jurnal HPP (bukan angka karangan).
		$this->stock->add_stock( 2, 1, 10.0, 'initial_stock', 'SEED/G2-002', 1, 0, 'Stok awal produk 2' );
		$sale2_id = $this->makeSale( 2, 2, 20000 );
		assert( $this->journal->findByRef( 'sale_cogs', $sale2_id ) === null, 'Penjualan produk tanpa dasar biaya sama sekali tidak boleh membuat jurnal HPP.' );
		echo "  [PASS] test_hpp_fallback_harga_beli_dan_master\n";
	}

	private function test_laba_kotor_di_laporan(): void {
		$this->fresh();
		$this->stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/G2-003', 1, 45000, 'Stok awal testing laba kotor' );
		[ $po_id, $item1, $item2 ] = $this->makeApprovedPo();
		$this->gr_svc->receive( $po_id, [
			[ 'po_item_id' => $item1, 'qty_received' => 9 ],
		], 1 );
		$this->makeSale( 1, 20, 50000 );

		$is = $this->reports->incomeStatement( $this->from, $this->today );
		assert( $is['total_revenue'] === 1000000, 'Total pendapatan harus 1000000.' );
		assert( $this->entryAmount( $is['expenses'], '5101' ) === 1000000, 'HPP (5101) di beban harus 1000000 (20 × 50000).' );
		assert( $is['total_cogs'] === 1000000, 'Total HPP harus 1000000.' );
		assert( $is['gross_profit'] === 0, 'Laba kotor harus 0 (1000000 − 1000000). Dapat: ' . $is['gross_profit'] . '.' );
		assert( $is['total_expense'] === 1000000, 'Total beban harus 1000000.' );
		assert( $is['net_profit'] === 0, 'Laba bersih harus 0.' );
		echo "  [PASS] test_laba_kotor_di_laporan\n";
	}

	private function test_void_membalik_jurnal_hpp(): void {
		$this->fresh();
		[ $po_id, $item1, $item2 ] = $this->makeApprovedPo();
		$this->gr_svc->receive( $po_id, [
			[ 'po_item_id' => $item1, 'qty_received' => 10 ],
		], 1 );
		// 0.17.91 (gabungan): void penjualan lunas ditolak — koreksinya
		// retur. Void hanya atas penjualan antrean kasir (stok belum
		// keluar): tidak ada stok/HPP yang dibalik, saldo tetap.
		$sale_id = $this->sale_svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => $this->today,
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 60000, 'discount_amount' => 0 ],
			],
		] );
		$this->sale_svc->publish( $sale_id );
		assert( $this->balanceOf( '5101' ) === 0, 'Saldo HPP harus 0 sebelum void (stok belum keluar).' );
		assert( $this->balanceOf( '1104' ) === 500000, 'Saldo Persediaan harus 500000 sebelum void.' );
		assert( $this->stock->get_balance( 1, 1 ) === 10.0, 'Stok harus tetap 10 sebelum void.' );

		$this->sale_svc->void( $sale_id, 'Batal uji', 1 );

		assert( $this->journal->findByRef( 'sale_cogs', $sale_id ) === null, 'Void antrean kasir tidak boleh membuat jurnal HPP.' );
		assert( $this->balanceOf( '5101' ) === 0, 'Saldo HPP harus tetap 0 setelah void.' );
		assert( $this->balanceOf( '1104' ) === 500000, 'Saldo Persediaan harus tetap 500000 setelah void.' );
		assert( $this->stock->get_balance( 1, 1 ) === 10.0, 'Stok harus tetap 10 setelah void antrean kasir.' );
		echo "  [PASS] test_void_membalik_jurnal_hpp\n";
	}

	// ── Baris lama (sebelum 0.17.11) ─────────────────────────────────────────

	private function test_batas_bayar_po_lama_tanpa_net_amount(): void {
		$this->fresh();
		global $wpdb;
		[ $po_id, $item1, $item2 ] = $this->makeApprovedPo();
		$po = $this->po_svc->find( $po_id );
		assert( (int) $po['grand_total'] === 600000, 'Grand total PO harus 600000.' );

		// Simulasi tanda terima lama: baris ditulis langsung tanpa
		// net_amount (kolom NULL sebelum 0.17.11).
		$wpdb->insert( $wpdb->prefix . 'sb_goods_receipts', [
			'po_id'          => $po_id,
			'receipt_number' => 'GR-SB/LEGACY',
			'receipt_date'   => $this->today . ' 10:00:00',
			'warehouse_id'   => 1,
			'received_by'    => 1,
		] );
		$receipt_id = (int) $wpdb->insert_id;
		$wpdb->insert( $wpdb->prefix . 'sb_goods_receipt_items', [
			'receipt_id'   => $receipt_id,
			'po_item_id'   => $item1,
			'product_id'   => 1,
			'qty_received' => 4,
			'unit_cost'    => 50000,
		] );
		$wpdb->update( $wpdb->prefix . 'sb_purchase_items', [ 'qty_received' => 4 ], [ 'id' => $item1 ] );
		$wpdb->update( $wpdb->prefix . 'sb_purchase_orders', [ 'status' => 'diterima_sebagian' ], [ 'id' => $po_id ] );

		// Perkiraan proporsional: 600000 × (4×50000)/(10×50000+5×20000)
		// = 600000 × 200000/600000 = 200000.
		assert( $this->po_svc->getReceivedNetValue( $po_id ) === 200000, 'Nilai terima PO lama harus diperkirakan 200000 secara proporsional. Dapat: ' . $this->po_svc->getReceivedNetValue( $po_id ) . '.' );

		$this->expectInvalid(
			fn() => $this->pay_svc->recordPayment( $po_id, [ 'amount' => 200001, 'method' => 'tunai', 'created_by' => 1 ] ),
			'Bayar 200001 atas PO lama yang baru diterima 200000 harus ditolak.'
		);
		$result = $this->pay_svc->recordPayment( $po_id, [ 'amount' => 200000, 'method' => 'tunai', 'created_by' => 1 ] );
		assert( $result['paid_amount'] === 200000, 'Bayar tepat nilai terima PO lama harus berhasil.' );
		$this->expectInvalid(
			fn() => $this->pay_svc->recordPayment( $po_id, [ 'amount' => 1, 'method' => 'tunai', 'created_by' => 1 ] ),
			'Bayar tambahan setelah nilai terima lama lunas dibayar harus ditolak.'
		);
		echo "  [PASS] test_batas_bayar_po_lama_tanpa_net_amount\n";
	}

	private function test_avg_cost_awal_dengan_stok_lama(): void {
		$this->fresh();
		// Stok lama dari stok awal (tanpa GR, tanpa biaya tercatat).
		$this->stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/G2-004', 1, 45000, 'Stok lama tanpa biaya' );
		$product = $this->products->find_by_id( 1 );
		assert( ( $product['avg_cost'] ?? null ) === null, 'Produk yang belum pernah GR harus punya avg_cost NULL.' );

		[ $po_id, $item1, $item2 ] = $this->makeApprovedPo();
		$this->gr_svc->receive( $po_id, [
			[ 'po_item_id' => $item1, 'qty_received' => 10 ],
		], 1 );

		$product = $this->products->find_by_id( 1 );
		assert( abs( (float) ( $product['avg_cost'] ?? 0 ) - 50000.0 ) < 0.001, 'GR pertama harus menetapkan avg_cost = 50000 (stok lama ikut dinilai pada biaya baru). Dapat: ' . var_export( $product['avg_cost'] ?? null, true ) . '.' );
		assert( abs( (float) ( $product['last_purchase_cost'] ?? 0 ) - 50000.0 ) < 0.001, 'Harga beli terakhir harus 50000.' );
		echo "  [PASS] test_avg_cost_awal_dengan_stok_lama\n";
	}
}
