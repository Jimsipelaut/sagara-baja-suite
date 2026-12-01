<?php
namespace SagaraBaja\Tests\Accounting;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\CashBankService;
use SagaraBaja\Modules\Accounting\Services\ExpenseService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Purchasing\Services\GoodsReceiptService;
use SagaraBaja\Modules\Purchasing\Services\SupplierPaymentService;

/**
 * CashBankExpenseTest — Slice B akuntansi (Kas & Bank + biaya operasional).
 *
 * Inti yang dibuktikan: saldo Kas/Bank MURNI turunan baris jurnal (tidak
 * ada saldo tersimpan / pengurang manual), buku besar berurutan
 * kronologis dengan saldo berjalan yang benar, dan pencatatan biaya
 * operasional menurunkan saldo sumber dana persis sebesar biayanya.
 */
class CashBankExpenseTest {
	private NumberingService $numbering;
	private JournalService $journal;
	private CashBankService $cash_bank;
	private ExpenseService $expenses;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();

		// Seed bagan akun + sequence 'journal' lewat migrasi aslinya.
		$migration = new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' );
		$migration->up();

		$this->numbering = new NumberingService( $wpdb );
		$this->journal   = new JournalService( $wpdb, $this->numbering );
		$this->cash_bank = new CashBankService( $wpdb, $this->journal );
		$this->expenses  = new ExpenseService( $wpdb, $this->journal );

		$this->test_ledger_order_and_running_balance();
		$this->test_ledger_date_filter();
		$this->test_balances_derived_from_journals();
		$this->test_record_expense_cash();
		$this->test_record_expense_bank();
		$this->test_record_expense_rejections();
		$this->test_record_expense_sequential_ref_ids();
		$this->test_supplier_payment_reduces_cash_balance();
	}

	// ── Util ─────────────────────────────────────────────────────────────────

	private function accountId( string $code ): int {
		$account = $this->journal->getAccountByCode( $code );
		assert( $account !== null, "Akun {$code} harus ada." );
		return (int) $account['id'];
	}

	private function balanceOf( string $code ): int {
		return $this->journal->accountBalance( $this->accountId( $code ) );
	}

	/** Saldo satu akun dari CashBankService::getBalances() (null bila akun tak ada). */
	private function cashBankBalance( string $code ): ?int {
		foreach ( $this->cash_bank->getBalances() as $entry ) {
			if ( $entry['account']['code'] === $code ) {
				return (int) $entry['balance'];
			}
		}
		return null;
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

	private function expectInvalid( callable $fn, string $message ): void {
		$thrown = false;
		try {
			$fn();
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, $message );
	}

	// ── Buku besar (ledger) ──────────────────────────────────────────────────

	private function test_ledger_order_and_running_balance(): void {
		// Sengaja diposting TIDAK urut tanggal: ledger harus mengurutkan
		// kronologis, bukan urutan posting.
		$this->journal->post( 'manual', 501, '2026-12-05', [
			[ 'account_code' => '1101', 'debit' => 100000, 'credit' => 0 ],
			[ 'account_code' => '3101', 'debit' => 0, 'credit' => 100000 ],
		], 'Setoran modal kedua', 1 );
		$this->journal->post( 'manual', 502, '2026-12-01', [
			[ 'account_code' => '1101', 'debit' => 50000, 'credit' => 0 ],
			[ 'account_code' => '3101', 'debit' => 0, 'credit' => 50000 ],
		], 'Setoran modal pertama', 1 );
		$this->journal->post( 'manual', 503, '2026-12-03', [
			[ 'account_code' => '5103', 'debit' => 30000, 'credit' => 0 ],
			[ 'account_code' => '1101', 'debit' => 0, 'credit' => 30000 ],
		], 'Bayar operasional tunai', 1 );

		$ledger = $this->cash_bank->getLedger( $this->accountId( '1101' ) );
		assert( count( $ledger ) === 3, 'Ledger Kas harus berisi 3 baris. Dapat: ' . count( $ledger ) . '.' );
		assert( $ledger[0]['journal_date'] === '2026-12-01' && (int) $ledger[0]['debit'] === 50000, 'Baris pertama ledger harus setoran 2026-12-01 (Dr 50000).' );
		assert( (int) $ledger[0]['running_balance'] === 50000, 'Saldo berjalan baris 1 harus 50000.' );
		assert( $ledger[1]['journal_date'] === '2026-12-03' && (int) $ledger[1]['credit'] === 30000, 'Baris kedua ledger harus pengeluaran 2026-12-03 (Cr 30000).' );
		assert( (int) $ledger[1]['running_balance'] === 20000, 'Saldo berjalan baris 2 harus 20000 (50000 − 30000).' );
		assert( $ledger[2]['journal_date'] === '2026-12-05' && (int) $ledger[2]['debit'] === 100000, 'Baris ketiga ledger harus setoran 2026-12-05 (Dr 100000).' );
		assert( (int) $ledger[2]['running_balance'] === 120000, 'Saldo berjalan baris 3 harus 120000.' );
		assert( (int) $ledger[2]['running_balance'] === $this->balanceOf( '1101' ), 'Saldo berjalan terakhir harus sama dengan saldo akun dari jurnal.' );
		assert( $ledger[0]['journal_no'] !== '' && $ledger[0]['description'] === 'Setoran modal pertama' && $ledger[0]['ref_type'] === 'manual', 'Ledger harus membawa nomor jurnal, keterangan, dan ref_type dari header jurnal.' );
		echo "  [PASS] test_ledger_order_and_running_balance\n";
	}

	private function test_ledger_date_filter(): void {
		$kas_id = $this->accountId( '1101' );

		$range = $this->cash_bank->getLedger( $kas_id, '2026-12-02', '2026-12-04' );
		assert( count( $range ) === 1, 'Filter 2026-12-02 s/d 2026-12-04 harus menyisakan 1 baris. Dapat: ' . count( $range ) . '.' );
		assert( $range[0]['journal_date'] === '2026-12-03' && (int) $range[0]['credit'] === 30000, 'Satu-satunya baris dalam rentang harus pengeluaran 2026-12-03.' );

		$from_only = $this->cash_bank->getLedger( $kas_id, '2026-12-03' );
		assert( count( $from_only ) === 2, 'Filter dari 2026-12-03 harus berisi 2 baris (03 dan 05).' );

		$to_only = $this->cash_bank->getLedger( $kas_id, null, '2026-12-01' );
		assert( count( $to_only ) === 1 && $to_only[0]['journal_date'] === '2026-12-01', 'Filter sampai 2026-12-01 harus berisi 1 baris.' );

		$empty = $this->cash_bank->getLedger( $kas_id, '2027-01-01', '2027-01-31' );
		assert( count( $empty ) === 0, 'Rentang tanpa jurnal harus menghasilkan ledger kosong.' );
		echo "  [PASS] test_ledger_date_filter\n";
	}

	// ── Saldo turunan ────────────────────────────────────────────────────────

	private function test_balances_derived_from_journals(): void {
		$balances = $this->cash_bank->getBalances();
		assert( count( $balances ) === 2, 'getBalances harus berisi tepat 2 akun (Kas + Bank). Dapat: ' . count( $balances ) . '.' );
		assert( $balances[0]['account']['code'] === '1101' && $balances[0]['account']['name'] === 'Kas', 'Entri pertama harus Kas (1101).' );
		assert( $balances[1]['account']['code'] === '1102' && $balances[1]['account']['name'] === 'Bank', 'Entri kedua harus Bank (1102).' );
		// Kas 120000 dari tes ledger; Bank belum ada jurnal sama sekali.
		assert( $this->cashBankBalance( '1101' ) === 120000, 'Saldo Kas harus 120000 — murni Σ jurnal. Dapat: ' . var_export( $this->cashBankBalance( '1101' ), true ) . '.' );
		assert( $this->cashBankBalance( '1102' ) === 0, 'Saldo Bank harus 0 — belum ada jurnal Bank.' );
		assert( $this->cashBankBalance( '1101' ) === $this->balanceOf( '1101' ), 'Saldo Kas dari getBalances harus sama dengan accountBalance jurnal.' );

		$this->journal->post( 'manual', 504, '2026-12-06', [
			[ 'account_code' => '1102', 'debit' => 200000, 'credit' => 0 ],
			[ 'account_code' => '3101', 'debit' => 0, 'credit' => 200000 ],
		], 'Setoran modal ke bank', 1 );
		assert( $this->cashBankBalance( '1102' ) === 200000, 'Saldo Bank harus 200000 setelah setoran terjurnal.' );
		assert( $this->cashBankBalance( '1101' ) === 120000, 'Saldo Kas tidak boleh berubah oleh jurnal Bank.' );
		echo "  [PASS] test_balances_derived_from_journals\n";
	}

	// ── Biaya operasional ────────────────────────────────────────────────────

	private function expenseData( array $override = [] ): array {
		return array_merge( [
			'date'                 => '2026-12-07',
			'expense_account_code' => '5103',
			'amount'               => 25000,
			'source'               => 'kas',
			'description'          => 'Beli ATK dan materai',
			'created_by'           => 1,
		], $override );
	}

	private function test_record_expense_cash(): void {
		$kas_before = $this->balanceOf( '1101' );

		$journal = $this->expenses->recordExpense( $this->expenseData() );

		assert( $journal['ref_type'] === 'manual_expense', "ref_type jurnal biaya harus 'manual_expense'." );
		assert( (int) $journal['ref_id'] === 1, 'Biaya pertama harus dapat ref_id 1.' );
		assert( $journal['description'] === 'Beli ATK dan materai', 'Keterangan jurnal harus keterangan biaya.' );
		$dr = $this->lineFor( $journal, '5103' );
		$cr = $this->lineFor( $journal, '1101' );
		assert( $dr !== null && (int) $dr['debit'] === 25000 && (int) $dr['credit'] === 0, 'Jurnal biaya tunai harus Dr Beban Operasional 25000.' );
		assert( $cr !== null && (int) $cr['credit'] === 25000 && (int) $cr['debit'] === 0, 'Jurnal biaya tunai harus Cr Kas 25000.' );

		$found = $this->journal->findByRef( 'manual_expense', 1 );
		assert( $found !== null && (int) $found['id'] === (int) $journal['id'], 'Jurnal biaya harus bisa ditemukan lewat findByRef.' );
		assert( $this->balanceOf( '1101' ) === $kas_before - 25000, 'Saldo Kas harus turun persis 25000 setelah biaya dicatat.' );
		assert( $this->cashBankBalance( '1101' ) === $kas_before - 25000, 'Saldo Kas di Kas & Bank harus ikut turun 25000.' );
		assert( $this->balanceOf( '5103' ) === 30000 + 25000, 'Saldo Beban Operasional harus 55000 (30000 manual + 25000 biaya).' );
		echo "  [PASS] test_record_expense_cash\n";
	}

	private function test_record_expense_bank(): void {
		$bank_before = $this->balanceOf( '1102' );

		$journal = $this->expenses->recordExpense( $this->expenseData( [
			'date'                 => '2026-12-08',
			'expense_account_code' => '5104',
			'amount'               => 50000,
			'source'               => 'bank',
			'description'          => 'Sewa ruko Desember',
		] ) );

		assert( (int) $journal['ref_id'] === 2, 'Biaya kedua harus dapat ref_id 2.' );
		$dr = $this->lineFor( $journal, '5104' );
		$cr = $this->lineFor( $journal, '1102' );
		assert( $dr !== null && (int) $dr['debit'] === 50000, 'Jurnal biaya bank harus Dr Beban Sewa 50000.' );
		assert( $cr !== null && (int) $cr['credit'] === 50000 && (int) $cr['debit'] === 0, 'Jurnal biaya sumber bank harus Cr Bank 50000.' );
		assert( $this->balanceOf( '1102' ) === $bank_before - 50000, 'Saldo Bank harus turun persis 50000.' );
		assert( $this->cashBankBalance( '1102' ) === $bank_before - 50000, 'Saldo Bank di Kas & Bank harus ikut turun 50000.' );
		echo "  [PASS] test_record_expense_bank\n";
	}

	private function test_record_expense_rejections(): void {
		$count_before = count( $this->expenses->listExpenses( 500 ) );
		$kas_before   = $this->balanceOf( '1101' );

		$this->expectInvalid( fn() => $this->expenses->recordExpense( $this->expenseData( [ 'expense_account_code' => '1101' ] ) ), 'Akun non-expense (Kas) sebagai akun beban harus ditolak.' );
		$this->expectInvalid( fn() => $this->expenses->recordExpense( $this->expenseData( [ 'expense_account_code' => '4101' ] ) ), 'Akun revenue sebagai akun beban harus ditolak.' );
		$this->expectInvalid( fn() => $this->expenses->recordExpense( $this->expenseData( [ 'expense_account_code' => '9999' ] ) ), 'Akun beban tak dikenal harus ditolak.' );
		$this->expectInvalid( fn() => $this->expenses->recordExpense( $this->expenseData( [ 'amount' => 0 ] ) ), 'Jumlah 0 harus ditolak.' );
		$this->expectInvalid( fn() => $this->expenses->recordExpense( $this->expenseData( [ 'amount' => -5000 ] ) ), 'Jumlah negatif harus ditolak.' );
		$this->expectInvalid( fn() => $this->expenses->recordExpense( $this->expenseData( [ 'description' => '' ] ) ), 'Keterangan kosong harus ditolak.' );
		$this->expectInvalid( fn() => $this->expenses->recordExpense( $this->expenseData( [ 'description' => '   ' ] ) ), 'Keterangan hanya spasi harus ditolak.' );
		$this->expectInvalid( fn() => $this->expenses->recordExpense( $this->expenseData( [ 'source' => 'qris' ] ) ), "Sumber dana tak dikenal ('qris') harus ditolak." );
		$this->expectInvalid( fn() => $this->expenses->recordExpense( $this->expenseData( [ 'created_by' => 0 ] ) ), 'Pencatat kosong (0) harus ditolak.' );

		assert( count( $this->expenses->listExpenses( 500 ) ) === $count_before, 'Penolakan tidak boleh menyisakan jurnal biaya baru.' );
		assert( $this->balanceOf( '1101' ) === $kas_before, 'Saldo Kas tidak boleh berubah oleh pencatatan yang ditolak.' );
		echo "  [PASS] test_record_expense_rejections\n";
	}

	private function test_record_expense_sequential_ref_ids(): void {
		$third  = $this->expenses->recordExpense( $this->expenseData( [ 'description' => 'Bensin operasional', 'amount' => 10000 ] ) );
		$fourth = $this->expenses->recordExpense( $this->expenseData( [ 'description' => 'Parkir dan tol', 'amount' => 15000 ] ) );

		assert( (int) $third['ref_id'] === 3 && (int) $fourth['ref_id'] === 4, 'Dua pencatatan berurutan harus dapat ref_id berurutan 3 dan 4. Dapat: ' . $third['ref_id'] . ' dan ' . $fourth['ref_id'] . '.' );
		assert( (int) $third['id'] !== (int) $fourth['id'], 'Dua pencatatan harus menjadi dua jurnal berbeda — tidak tertelan idempotensi post().' );
		assert( $this->journal->findByRef( 'manual_expense', 3 ) !== null, 'Biaya ref_id 3 harus tersimpan.' );
		assert( $this->journal->findByRef( 'manual_expense', 4 ) !== null, 'Biaya ref_id 4 harus tersimpan.' );

		$list = $this->expenses->listExpenses();
		assert( count( $list ) === 4, 'listExpenses harus memuat 4 biaya. Dapat: ' . count( $list ) . '.' );
		assert( (int) $list[0]['ref_id'] === 4, 'listExpenses harus terbaru dulu — entri pertama ref_id 4.' );
		echo "  [PASS] test_record_expense_sequential_ref_ids\n";
	}

	// ── Integrasi: rantai jurnal → saldo ─────────────────────────────────────

	/**
	 * Bayar hutang tunai lewat SupplierPaymentService (rantai Slice A):
	 * jurnal Dr Hutang / Cr Kas yang dibuat hook harus langsung terlihat
	 * sebagai penurunan saldo Kas di CashBankService — tanpa pengurang
	 * manual apa pun.
	 */
	private function test_supplier_payment_reduces_cash_balance(): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG-UTAMA', 'name' => 'Gudang Utama' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm', 'base_unit_id' => 1, 'status' => 'active',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [
			'id' => 1, 'code' => 'SUP-001', 'name' => 'PT Krakatau Steel', 'phone' => '021-999', 'is_active' => 1,
		] );

		$suppliers = new SupplierRepository( $wpdb );
		$stock     = new StockService( $wpdb );
		$po_svc    = new PurchaseOrderService( $wpdb, $this->numbering, $suppliers );
		$gr_svc    = new GoodsReceiptService( $wpdb, $this->numbering, $stock, $po_svc, $this->journal );
		$pay_svc   = new SupplierPaymentService( $wpdb, $this->numbering, $po_svc, $suppliers, $this->journal );

		$po_id = $po_svc->createDraft( [
			'supplier_id'  => 1,
			'warehouse_id' => 1,
			'po_date'      => '2026-12-09',
			'items'        => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000 ],
			],
		] );
		$po_svc->approve( $po_id );
		$items = $po_svc->getItems( $po_id );
		$gr_svc->receive( $po_id, [
			[ 'po_item_id' => (int) $items[0]['id'], 'qty_received' => 10 ],
		], 1 );

		$kas_before = $this->cashBankBalance( '1101' );
		assert( $kas_before !== null, 'Saldo Kas harus terbaca sebelum pembayaran.' );

		$result = $pay_svc->recordPayment( $po_id, [
			'amount' => 200000, 'method' => 'tunai', 'created_by' => 1,
		] );

		assert( $this->journal->findByRef( 'supplier_payment', $result['payment_id'] ) !== null, 'Pembayaran hutang tunai harus membuat jurnal.' );
		assert( $this->cashBankBalance( '1101' ) === $kas_before - 200000, 'Saldo Kas di Kas & Bank harus turun persis 200000 setelah bayar hutang tunai. Sebelum: ' . $kas_before . ', sesudah: ' . var_export( $this->cashBankBalance( '1101' ), true ) . '.' );

		$ledger = $this->cash_bank->getLedger( $this->accountId( '1101' ) );
		$last   = $ledger[ count( $ledger ) - 1 ];
		assert( (int) $last['running_balance'] === $this->cashBankBalance( '1101' ), 'Saldo berjalan terakhir ledger Kas harus sama dengan saldo Kas & Bank.' );
		echo "  [PASS] test_supplier_payment_reduces_cash_balance\n";
	}
}
