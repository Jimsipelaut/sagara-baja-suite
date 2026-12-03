<?php
namespace SagaraBaja\Tests\Accounting;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Purchasing\Services\GoodsReceiptService;
use SagaraBaja\Modules\Purchasing\Services\SupplierPaymentService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * JournalServiceTest — Slice A akuntansi.
 *
 * Bagan akun di-seed dengan menjalankan Migration_008::up() terhadap
 * MockWPDB (migrasi aman di mock: CREATE TABLE dicatat saja, seed sequence
 * dan akun lewat get_var/insert biasa). Sequence 'journal' juga sudah
 * di-seed bootstrap meniru migrasi, sama seperti pola sequence lain.
 */
class JournalServiceTest {
	private NumberingService $numbering;
	private JournalService $journal;
	private StockService $stock;
	private PurchaseOrderService $po_svc;
	private GoodsReceiptService $gr_svc;
	private SupplierPaymentService $pay_svc;
	private SaleService $sale_svc;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();

		// Seed bagan akun + sequence 'journal' lewat migrasi aslinya.
		$migration = new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' );
		$migration->up();

		$this->numbering = new NumberingService( $wpdb );
		$this->journal   = new JournalService( $wpdb, $this->numbering );

		$this->test_seed_chart_of_accounts();
		$this->test_post_valid();
		$this->test_post_unbalanced_rejected();
		$this->test_post_zero_total_rejected();
		$this->test_post_both_sides_rejected();
		$this->test_post_negative_rejected();
		$this->test_post_unknown_account_rejected();
		$this->test_post_inactive_account_rejected();
		$this->test_post_too_few_lines_rejected();
		$this->test_post_idempotent();
		$this->test_reverse_swaps_lines();
		$this->test_reverse_idempotent();
		$this->test_reverse_of_reversal_rejected();
		$this->test_reverse_unknown_rejected();
		$this->test_account_balances();

		// Integrasi hook jurnal otomatis di service sumber.
		$this->seedMaster( $wpdb );
		$suppliers       = new SupplierRepository( $wpdb );
		$this->stock     = new StockService( $wpdb );
		$this->po_svc    = new PurchaseOrderService( $wpdb, $this->numbering, $suppliers );
		$this->gr_svc    = new GoodsReceiptService( $wpdb, $this->numbering, $this->stock, $this->po_svc, $this->journal );
		$this->pay_svc   = new SupplierPaymentService( $wpdb, $this->numbering, $this->po_svc, $suppliers, $this->journal );
		$this->sale_svc  = new SaleService( $wpdb, $this->numbering, $this->stock, $this->journal );
		$this->stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/ACC-001', 1, 45000, 'Stok awal testing akuntansi' );

		$this->test_hook_supplier_payment();
		$this->test_hook_goods_receipt();
		$this->test_hook_sale_publish_and_payments();
		$this->test_hook_void_reverses_journals();
		$this->test_journal_failure_rolls_back_payment();
	}

	// ── Util ─────────────────────────────────────────────────────────────────

	private function balanceOf( string $code ): int {
		$account = $this->journal->getAccountByCode( $code );
		assert( $account !== null, "Akun {$code} harus ada." );
		return $this->journal->accountBalance( (int) $account['id'] );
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

	// ── Unit: seed & posting ─────────────────────────────────────────────────

	private function test_seed_chart_of_accounts(): void {
		$accounts = $this->journal->listAccounts();
		assert( count( $accounts ) === 14, 'Bagan akun harus berisi 14 akun seed. Dapat: ' . count( $accounts ) . '.' );
		assert( $accounts[0]['code'] === '1101', "Akun pertama terurut kode harus '1101'." );
		assert( $accounts[0]['name'] === 'Kas', "Akun 1101 harus bernama 'Kas'." );
		$hutang = $this->journal->getAccountByCode( '2101' );
		assert( $hutang !== null && $hutang['type'] === 'liability' && $hutang['normal_balance'] === 'credit', 'Akun 2101 harus liability normal kredit.' );
		assert( count( $this->journal->listAccounts( true ) ) === 14, 'Semua akun seed harus aktif.' );
		echo "  [PASS] test_seed_chart_of_accounts\n";
	}

	private function test_post_valid(): void {
		$journal = $this->journal->post( 'manual', 1, '2026-12-01', [
			[ 'account_code' => '1101', 'debit' => 100000, 'credit' => 0 ],
			[ 'account_code' => '4101', 'debit' => 0, 'credit' => 100000 ],
		], 'Setoran penjualan manual', 1 );

		assert( (int) $journal['id'] > 0, 'ID jurnal harus positif.' );
		assert( str_starts_with( (string) $journal['journal_no'], 'JUR-SB/' ), "Nomor jurnal harus berawalan 'JUR-SB/'. Dapat: {$journal['journal_no']}." );
		assert( count( $journal['lines'] ) === 2, 'Jurnal harus punya 2 baris.' );
		$total_debit  = array_sum( array_column( $journal['lines'], 'debit' ) );
		$total_credit = array_sum( array_column( $journal['lines'], 'credit' ) );
		assert( (int) $total_debit === 100000 && (int) $total_credit === 100000, 'Total debit/kredit jurnal harus 100000 (balance).' );

		$found = $this->journal->findByRef( 'manual', 1 );
		assert( $found !== null && (int) $found['id'] === (int) $journal['id'], 'findByRef harus menemukan jurnal yang sama.' );
		assert( $this->balanceOf( '1101' ) === 100000, 'Saldo Kas harus +100000 (debit).' );
		assert( $this->balanceOf( '4101' ) === -100000, 'Saldo Penjualan harus −100000 (kredit, bertanda negatif).' );

		$list = $this->journal->listJournals();
		assert( count( $list ) === 1 && (int) $list[0]['id'] === (int) $journal['id'], 'listJournals harus memuat jurnal ini.' );
		echo "  [PASS] test_post_valid\n";
	}

	private function test_post_unbalanced_rejected(): void {
		$this->expectInvalid( fn() => $this->journal->post( 'manual', 2, '2026-12-01', [
			[ 'account_code' => '1101', 'debit' => 100000, 'credit' => 0 ],
			[ 'account_code' => '4101', 'debit' => 0, 'credit' => 90000 ],
		] ), 'Jurnal tidak balance (100000 ≠ 90000) harus ditolak.' );
		assert( $this->journal->findByRef( 'manual', 2 ) === null, 'Jurnal yang ditolak tidak boleh tersimpan.' );
		echo "  [PASS] test_post_unbalanced_rejected\n";
	}

	private function test_post_zero_total_rejected(): void {
		$this->expectInvalid( fn() => $this->journal->post( 'manual', 3, '2026-12-01', [
			[ 'account_code' => '1101', 'debit' => 0, 'credit' => 0 ],
			[ 'account_code' => '4101', 'debit' => 0, 'credit' => 0 ],
		] ), 'Jurnal dengan total 0 harus ditolak.' );
		assert( $this->journal->findByRef( 'manual', 3 ) === null, 'Jurnal total 0 tidak boleh tersimpan.' );
		echo "  [PASS] test_post_zero_total_rejected\n";
	}

	private function test_post_both_sides_rejected(): void {
		$this->expectInvalid( fn() => $this->journal->post( 'manual', 4, '2026-12-01', [
			[ 'account_code' => '1101', 'debit' => 50000, 'credit' => 50000 ],
			[ 'account_code' => '4101', 'debit' => 0, 'credit' => 50000 ],
		] ), 'Baris dengan debit dan kredit sama-sama terisi harus ditolak.' );
		echo "  [PASS] test_post_both_sides_rejected\n";
	}

	private function test_post_negative_rejected(): void {
		$this->expectInvalid( fn() => $this->journal->post( 'manual', 5, '2026-12-01', [
			[ 'account_code' => '1101', 'debit' => -50000, 'credit' => 0 ],
			[ 'account_code' => '4101', 'debit' => 0, 'credit' => -50000 ],
		] ), 'Jumlah negatif harus ditolak.' );
		echo "  [PASS] test_post_negative_rejected\n";
	}

	private function test_post_unknown_account_rejected(): void {
		$this->expectInvalid( fn() => $this->journal->post( 'manual', 6, '2026-12-01', [
			[ 'account_code' => '9999', 'debit' => 50000, 'credit' => 0 ],
			[ 'account_code' => '4101', 'debit' => 0, 'credit' => 50000 ],
		] ), "Akun tak dikenal '9999' harus ditolak." );
		assert( $this->journal->findByRef( 'manual', 6 ) === null, 'Jurnal akun tak dikenal tidak boleh tersimpan.' );
		echo "  [PASS] test_post_unknown_account_rejected\n";
	}

	private function test_post_inactive_account_rejected(): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'sb_accounts', [
			'id'             => 9001,
			'code'           => '9998',
			'name'           => 'Akun Nonaktif Uji',
			'type'           => 'asset',
			'normal_balance' => 'debit',
			'parent_id'      => null,
			'is_active'      => 0,
		] );
		$this->expectInvalid( fn() => $this->journal->post( 'manual', 7, '2026-12-01', [
			[ 'account_code' => '9998', 'debit' => 50000, 'credit' => 0 ],
			[ 'account_code' => '4101', 'debit' => 0, 'credit' => 50000 ],
		] ), 'Akun nonaktif harus ditolak.' );
		assert( count( $this->journal->listAccounts( true ) ) === 14, 'listAccounts(active_only) harus tetap 14 — akun nonaktif tersaring.' );
		echo "  [PASS] test_post_inactive_account_rejected\n";
	}

	private function test_post_too_few_lines_rejected(): void {
		$this->expectInvalid( fn() => $this->journal->post( 'manual', 8, '2026-12-01', [
			[ 'account_code' => '1101', 'debit' => 50000, 'credit' => 0 ],
		] ), 'Jurnal dengan kurang dari 2 baris harus ditolak.' );
		echo "  [PASS] test_post_too_few_lines_rejected\n";
	}

	private function test_post_idempotent(): void {
		$lines = [
			[ 'account_code' => '1102', 'debit' => 75000, 'credit' => 0 ],
			[ 'account_code' => '3101', 'debit' => 0, 'credit' => 75000 ],
		];
		$first  = $this->journal->post( 'manual', 100, '2026-12-01', $lines, 'Setoran modal', 1 );
		$second = $this->journal->post( 'manual', 100, '2026-12-01', $lines, 'Setoran modal', 1 );

		assert( (int) $second['id'] === (int) $first['id'], 'Post ulang ref yang sama harus mengembalikan jurnal yang sama.' );
		assert( $second['journal_no'] === $first['journal_no'], 'Post ulang tidak boleh menerbitkan nomor baru.' );
		$same_ref = array_filter( $this->journal->listJournals( 500 ), fn( $j ) => $j['ref_type'] === 'manual' && (int) $j['ref_id'] === 100 );
		assert( count( $same_ref ) === 1, 'Harus tetap 1 jurnal untuk ref (manual, 100).' );
		assert( $this->balanceOf( '1102' ) === 75000, 'Saldo Bank harus 75000 — post ulang tidak boleh menggandakan baris.' );
		echo "  [PASS] test_post_idempotent\n";
	}

	// ── Unit: reversal & saldo ───────────────────────────────────────────────

	private function test_reverse_swaps_lines(): void {
		$original = $this->journal->findByRef( 'manual', 1 );
		$reversal = $this->journal->reverse( (int) $original['id'], '2026-12-02', 'Koreksi setoran manual', 1 );

		assert( (int) $reversal['reversal_of'] === (int) $original['id'], 'reversal_of harus menunjuk jurnal asal.' );
		assert( $reversal['ref_type'] === 'reversal', "ref_type pembalik harus 'reversal'." );
		assert( (int) $reversal['ref_id'] === (int) $original['id'], 'ref_id pembalik harus id jurnal asal.' );
		assert( count( $reversal['lines'] ) === 2, 'Jurnal pembalik harus punya 2 baris.' );
		foreach ( $original['lines'] as $i => $line ) {
			$rev = $reversal['lines'][ $i ];
			assert( (int) $rev['account_id'] === (int) $line['account_id'], 'Baris pembalik harus akun yang sama.' );
			assert( (int) $rev['debit'] === (int) $line['credit'] && (int) $rev['credit'] === (int) $line['debit'], 'Baris pembalik harus tertukar debit/kredit.' );
		}
		assert( $this->balanceOf( '1101' ) === 0, 'Saldo Kas harus kembali 0 setelah jurnalnya dibalik.' );
		assert( $this->balanceOf( '4101' ) === 0, 'Saldo Penjualan harus kembali 0 setelah jurnalnya dibalik.' );
		echo "  [PASS] test_reverse_swaps_lines\n";
	}

	private function test_reverse_idempotent(): void {
		$original = $this->journal->findByRef( 'manual', 1 );
		$first    = $this->journal->findReversalOf( (int) $original['id'] );
		$second   = $this->journal->reverse( (int) $original['id'], '2026-12-02' );
		assert( $first !== null, 'Jurnal asal harus sudah punya pembalik dari tes sebelumnya.' );
		assert( (int) $second['id'] === (int) $first['id'], 'Reverse ulang harus mengembalikan pembalik yang sama.' );
		$reversals = array_filter( $this->journal->listJournals( 500 ), fn( $j ) => (int) ( $j['reversal_of'] ?? 0 ) === (int) $original['id'] );
		assert( count( $reversals ) === 1, 'Harus tetap 1 jurnal pembalik untuk jurnal asal ini.' );
		echo "  [PASS] test_reverse_idempotent\n";
	}

	private function test_reverse_of_reversal_rejected(): void {
		$original = $this->journal->findByRef( 'manual', 1 );
		$reversal = $this->journal->findReversalOf( (int) $original['id'] );
		$thrown = false;
		try {
			$this->journal->reverse( (int) $reversal['id'], '2026-12-03' );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Membalik jurnal pembalik harus ditolak.' );
		echo "  [PASS] test_reverse_of_reversal_rejected\n";
	}

	private function test_reverse_unknown_rejected(): void {
		$thrown = false;
		try {
			$this->journal->reverse( 99999, '2026-12-03' );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Membalik jurnal yang tidak ada harus ditolak.' );
		echo "  [PASS] test_reverse_unknown_rejected\n";
	}

	private function test_account_balances(): void {
		// Kas saat ini 0 dan Bank 75000 dari tes-tes sebelumnya.
		$this->journal->post( 'manual', 200, '2026-12-03', [
			[ 'account_code' => '1101', 'debit' => 200000, 'credit' => 0 ],
			[ 'account_code' => '3101', 'debit' => 0, 'credit' => 200000 ],
		] );
		$this->journal->post( 'manual', 201, '2026-12-03', [
			[ 'account_code' => '1102', 'debit' => 50000, 'credit' => 0 ],
			[ 'account_code' => '1101', 'debit' => 0, 'credit' => 50000 ],
		] );
		assert( $this->balanceOf( '1101' ) === 150000, 'Saldo Kas harus 150000 (0 + 200000 − 50000). Dapat: ' . $this->balanceOf( '1101' ) . '.' );
		assert( $this->balanceOf( '1102' ) === 125000, 'Saldo Bank harus 125000 (75000 + 50000). Dapat: ' . $this->balanceOf( '1102' ) . '.' );
		assert( $this->balanceOf( '1103' ) === 0, 'Saldo Piutang harus 0 — belum ada jurnal piutang.' );
		assert( $this->balanceOf( '3101' ) === -275000, 'Saldo Modal harus −275000 (kredit 75000 + 200000, bertanda negatif).' );
		echo "  [PASS] test_account_balances\n";
	}

	// ── Integrasi hook ───────────────────────────────────────────────────────

	private function seedMaster( $wpdb ): void {
		$wpdb->insert( $wpdb->prefix . 'sb_units', [
			'id'   => 1,
			'code' => 'BTM',
			'name' => 'Batang',
		] );
		// 0.17.0: penjualan wajib berpelanggan — seed satu pelanggan aktif.
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
			'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [
			'id'   => 1,
			'code' => 'GDG-UTAMA',
			'name' => 'Gudang Utama',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id'           => 1,
			'sku'          => 'BJA-001',
			'name'         => 'Besi Beton Polos 8mm',
			'base_unit_id' => 1,
			'status'       => 'active',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id'           => 2,
			'sku'          => 'SMN-001',
			'name'         => 'Semen Tiga Roda 50kg',
			'base_unit_id' => 1,
			'status'       => 'active',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [
			'id'        => 1,
			'code'      => 'SUP-001',
			'name'      => 'PT Krakatau Steel',
			'phone'     => '021-999',
			'is_active' => 1,
		] );
	}

	/**
	 * PO disetujui: 10 × 50000 + 5 × 20000 = 600000.
	 * Mengembalikan [po_id, po_item_id_1, po_item_id_2].
	 */
	private function makeApprovedPo(): array {
		$po_id = $this->po_svc->createDraft( [
			'supplier_id'  => 1,
			'warehouse_id' => 1,
			'po_date'      => date( 'Y-m-d' ),
			'items'        => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000 ],
				[ 'product_id' => 2, 'unit_id' => 1, 'qty_ordered' => 5,  'unit_cost' => 20000 ],
			],
		] );
		$this->po_svc->approve( $po_id );
		$items = $this->po_svc->getItems( $po_id );
		return [ $po_id, (int) $items[0]['id'], (int) $items[1]['id'] ];
	}

	private function makeReceivedPo(): int {
		[ $po_id, $item1, $item2 ] = $this->makeApprovedPo();
		$this->gr_svc->receive( $po_id, [
			[ 'po_item_id' => $item1, 'qty_received' => 10 ],
			[ 'po_item_id' => $item2, 'qty_received' => 5 ],
		], 1 );
		return $po_id;
	}

	private function lineFor( array $journal, string $code ): ?array {
		$account = $this->journal->getAccountByCode( $code );
		foreach ( $journal['lines'] as $line ) {
			if ( (int) $line['account_id'] === (int) $account['id'] ) {
				return $line;
			}
		}
		return null;
	}

	private function test_hook_supplier_payment(): void {
		$po_id = $this->makeReceivedPo();
		$kas0   = $this->balanceOf( '1101' );
		$bank0  = $this->balanceOf( '1102' );
		$hutang0 = $this->balanceOf( '2101' );

		// Tunai → Cr Kas.
		$result = $this->pay_svc->recordPayment( $po_id, [
			'amount' => 200000, 'method' => 'tunai', 'created_by' => 1,
		] );
		$j = $this->journal->findByRef( 'supplier_payment', $result['payment_id'] );
		assert( $j !== null, 'Pembayaran hutang tunai harus membuat jurnal.' );
		$dr = $this->lineFor( $j, '2101' );
		$cr = $this->lineFor( $j, '1101' );
		assert( $dr !== null && (int) $dr['debit'] === 200000 && (int) $dr['credit'] === 0, 'Jurnal pembayaran tunai harus Dr Hutang Usaha 200000.' );
		assert( $cr !== null && (int) $cr['credit'] === 200000 && (int) $cr['debit'] === 0, 'Jurnal pembayaran tunai harus Cr Kas 200000.' );

		// Transfer → Cr Bank.
		$result2 = $this->pay_svc->recordPayment( $po_id, [
			'amount' => 150000, 'method' => 'transfer', 'created_by' => 1,
		] );
		$j2 = $this->journal->findByRef( 'supplier_payment', $result2['payment_id'] );
		assert( $j2 !== null, 'Pembayaran hutang transfer harus membuat jurnal.' );
		$cr2 = $this->lineFor( $j2, '1102' );
		assert( $cr2 !== null && (int) $cr2['credit'] === 150000, 'Jurnal pembayaran transfer harus Cr Bank 150000.' );

		assert( $this->balanceOf( '2101' ) === $hutang0 + 350000, 'Saldo Hutang harus naik 350000 (hutang berkurang; saldo kredit menyusut).' );
		assert( $this->balanceOf( '1101' ) === $kas0 - 200000, 'Saldo Kas harus turun 200000.' );
		assert( $this->balanceOf( '1102' ) === $bank0 - 150000, 'Saldo Bank harus turun 150000.' );
		echo "  [PASS] test_hook_supplier_payment\n";
	}

	private function test_hook_goods_receipt(): void {
		$persediaan0 = $this->balanceOf( '1104' );
		$hutang0     = $this->balanceOf( '2101' );

		[ $po_id, $item1, $item2 ] = $this->makeApprovedPo();
		// Terima sebagian: 4 × 50000 = 200000.
		$receipt_id = $this->gr_svc->receive( $po_id, [
			[ 'po_item_id' => $item1, 'qty_received' => 4 ],
		], 1 );

		$j = $this->journal->findByRef( 'goods_receipt', $receipt_id );
		assert( $j !== null, 'Penerimaan barang harus membuat jurnal.' );
		$dr = $this->lineFor( $j, '1104' );
		$cr = $this->lineFor( $j, '2101' );
		assert( $dr !== null && (int) $dr['debit'] === 200000, 'Jurnal penerimaan harus Dr Persediaan 200000 (4 × 50000).' );
		assert( $cr !== null && (int) $cr['credit'] === 200000, 'Jurnal penerimaan harus Cr Hutang Usaha 200000.' );
		assert( $this->balanceOf( '1104' ) === $persediaan0 + 200000, 'Saldo Persediaan harus naik 200000.' );
		assert( $this->balanceOf( '2101' ) === $hutang0 - 200000, 'Saldo Hutang harus turun 200000 (kredit bertambah).' );
		echo "  [PASS] test_hook_goods_receipt\n";
	}

	private function saleData(): array {
		return [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		];
	}

	private function test_hook_sale_publish_and_payments(): void {
		$piutang0 = $this->balanceOf( '1103' );
		$kas0     = $this->balanceOf( '1101' );
		$bank0    = $this->balanceOf( '1102' );

		$sale_id = $this->sale_svc->createDraft( $this->saleData() );
		$this->sale_svc->publish( $sale_id );

		$j = $this->journal->findByRef( 'sale', $sale_id );
		assert( $j !== null, 'Publish penjualan harus membuat jurnal.' );
		$dr = $this->lineFor( $j, '1103' );
		$cr = $this->lineFor( $j, '4101' );
		assert( $dr !== null && (int) $dr['debit'] === 100000, 'Jurnal publish harus Dr Piutang 100000.' );
		assert( $cr !== null && (int) $cr['credit'] === 100000, 'Jurnal publish harus Cr Penjualan 100000.' );
		assert( $this->balanceOf( '1103' ) === $piutang0 + 100000, 'Saldo Piutang harus naik 100000 setelah publish.' );

		// Bayar tunai sebagian → Dr Kas / Cr Piutang.
		$pay1 = $this->sale_svc->addPayment( $sale_id, [ 'method' => 'tunai', 'amount' => 40000, 'created_by' => 1 ] );
		$jp = $this->journal->findByRef( 'sale_payment', $pay1 );
		assert( $jp !== null, 'Pembayaran penjualan tunai harus membuat jurnal.' );
		$drp = $this->lineFor( $jp, '1101' );
		$crp = $this->lineFor( $jp, '1103' );
		assert( $drp !== null && (int) $drp['debit'] === 40000, 'Jurnal pembayaran harus Dr Kas 40000.' );
		assert( $crp !== null && (int) $crp['credit'] === 40000, 'Jurnal pembayaran harus Cr Piutang 40000.' );
		assert( $this->balanceOf( '1103' ) === $piutang0 + 60000, 'Saldo Piutang harus tinggal 60000 setelah bayar 40000.' );
		assert( $this->balanceOf( '1101' ) === $kas0 + 40000, 'Saldo Kas harus naik 40000.' );

		// QRIS → Dr Bank (penyelesaian masuk rekening).
		$pay2 = $this->sale_svc->addPayment( $sale_id, [ 'method' => 'qris', 'amount' => 20000, 'created_by' => 1 ] );
		$jq = $this->journal->findByRef( 'sale_payment', $pay2 );
		assert( $jq !== null, 'Pembayaran QRIS harus membuat jurnal.' );
		$drq = $this->lineFor( $jq, '1102' );
		assert( $drq !== null && (int) $drq['debit'] === 20000, 'Jurnal pembayaran QRIS harus Dr Bank 20000.' );
		assert( $this->balanceOf( '1102' ) === $bank0 + 20000, 'Saldo Bank harus naik 20000 dari QRIS.' );

		// Kasbon → TIDAK ada jurnal baru.
		$count_before = count( $this->journal->listJournals( 500 ) );
		$pay3 = $this->sale_svc->addPayment( $sale_id, [ 'method' => 'kasbon', 'amount' => 10000, 'created_by' => 1 ] );
		assert( $this->journal->findByRef( 'sale_payment', $pay3 ) === null, 'Pembayaran kasbon TIDAK boleh membuat jurnal.' );
		assert( count( $this->journal->listJournals( 500 ) ) === $count_before, 'Jumlah jurnal tidak boleh berubah oleh kasbon.' );
		echo "  [PASS] test_hook_sale_publish_and_payments\n";
	}

	private function test_hook_void_reverses_journals(): void {
		$piutang0 = $this->balanceOf( '1103' );
		$kas0     = $this->balanceOf( '1101' );

		$sale_id = $this->sale_svc->createDraft( $this->saleData() );
		$this->sale_svc->publish( $sale_id );
		$pay_id = $this->sale_svc->addPayment( $sale_id, [ 'method' => 'tunai', 'amount' => 40000, 'created_by' => 1 ] );

		$sale_journal = $this->journal->findByRef( 'sale', $sale_id );
		$pay_journal  = $this->journal->findByRef( 'sale_payment', $pay_id );
		assert( $sale_journal !== null && $pay_journal !== null, 'Jurnal penjualan dan pembayarannya harus ada sebelum void.' );

		$this->sale_svc->void( $sale_id, 'Salah input harga', 1 );

		assert( $this->journal->findReversalOf( (int) $sale_journal['id'] ) !== null, 'Jurnal penjualan harus punya jurnal pembalik setelah void.' );
		assert( $this->journal->findReversalOf( (int) $pay_journal['id'] ) !== null, 'Jurnal pembayaran harus punya jurnal pembalik setelah void.' );
		assert( $this->balanceOf( '1103' ) === $piutang0, 'Saldo Piutang harus kembali seperti sebelum penjualan di-void.' );
		assert( $this->balanceOf( '1101' ) === $kas0, 'Saldo Kas harus kembali seperti sebelum penjualan di-void.' );
		echo "  [PASS] test_hook_void_reverses_journals\n";
	}

	/**
	 * Kegagalan jurnal di tengah recordPayment harus menggagalkan seluruh
	 * pembayaran: tidak ada baris pembayaran dan paid_amount tidak berubah.
	 * Pemicu: akun Kas (1101) dihapus dari mock sehingga post() melempar
	 * akun tak dikenal setelah baris pembayaran sempat tertulis.
	 */
	private function test_journal_failure_rolls_back_payment(): void {
		global $wpdb;
		$po_id = $this->makeReceivedPo();

		$kas = $this->journal->getAccountByCode( '1101' );
		$kas_id = (int) $kas['id'];
		$kas_row = $wpdb->tables['wp_sb_accounts'][ $kas_id ];
		unset( $wpdb->tables['wp_sb_accounts'][ $kas_id ] );

		$thrown = false;
		try {
			$this->pay_svc->recordPayment( $po_id, [
				'amount' => 100000, 'method' => 'tunai', 'created_by' => 1,
			] );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'recordPayment harus melempar bila jurnal gagal (akun Kas hilang).' );
		assert( count( $this->pay_svc->getPaymentsByPo( $po_id ) ) === 0, 'Tidak boleh ada baris pembayaran — pembayaran harus ikut rollback.' );
		$po = $this->po_svc->find( $po_id );
		assert( (int) $po['paid_amount'] === 0, 'paid_amount PO harus tetap 0 setelah rollback.' );
		assert( Transaction::depth( $wpdb ) === 0, 'Kedalaman transaksi harus kembali 0 setelah kegagalan.' );

		// Pulihkan akun Kas untuk kebersihan state.
		$wpdb->tables['wp_sb_accounts'][ $kas_id ] = $kas_row;
		echo "  [PASS] test_journal_failure_rolls_back_payment\n";
	}
}
