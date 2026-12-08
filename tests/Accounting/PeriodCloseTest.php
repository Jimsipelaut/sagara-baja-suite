<?php
namespace SagaraBaja\Tests\Accounting;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_009_PeriodClose;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\ExpenseService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PeriodService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * PeriodCloseTest — Slice C akuntansi (penutupan periode).
 *
 * Yang dibuktikan:
 * - lockedThrough()/isLocked() sebelum & sesudah penutupan.
 * - Kunci periode menolak post()/reverse() bertanggal <= tanggal tutup
 *   (dan operasi sumber ikut rollback — pembayaran penjualan gagal total).
 * - Jurnal penutup memindahkan saldo revenue/expense periode ke Laba
 *   Ditahan (kasus laba dan rugi), saldo periode akun-akun itu menjadi 0.
 * - Penutupan tanpa aktivitas tercatat tanpa jurnal penutup.
 * - Penutupan harus selalu maju; penutupan kedua hanya menutup aktivitas
 *   periodenya sendiri.
 */
class PeriodCloseTest {
	private NumberingService $numbering;
	private JournalService $journal;
	private PeriodService $periods;
	private ExpenseService $expenses;
	private StockService $stock;
	private SaleService $sale_svc;

	public function run(): void {
		$this->setUp();

		$this->test_no_close_yet();
		$this->test_close_profit_period();
		$this->test_lock_rejections();
		$this->test_close_validation_and_reclose_rejected();
		$this->test_second_close_only_new_activity();
		$this->test_close_loss_period();
		$this->test_close_no_activity();

		// Integrasi kunci periode memakai state bersih sendiri: penjualan
		// harus diterbitkan SEBELUM periodenya dikunci.
		$this->setUp();
		$this->test_payment_rolls_back_after_lock();
	}

	// ── Util ─────────────────────────────────────────────────────────────────

	private function setUp(): void {
		global $wpdb;
		$wpdb->reset();

		// Seed bagan akun lewat migrasi aslinya + tabel penutupan Slice C.
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_009_PeriodClose( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$this->numbering = new NumberingService( $wpdb );
		$this->journal   = new JournalService( $wpdb, $this->numbering );
		// 0.17.18: period_end masa depan ditolak terhadap hari ini —
		// skenario tes ini menutup Des 2026–Mar 2027, jadi tanggal
		// acuan diinjeksi sesudah rentang itu.
		$this->periods   = new PeriodService( $wpdb, $this->journal, static fn(): string => '2027-04-01' );
		$this->expenses  = new ExpenseService( $wpdb, $this->journal );
		$this->stock     = new StockService( $wpdb );
		$this->sale_svc  = new SaleService( $wpdb, $this->numbering, $this->stock, $this->journal );

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		// 0.17.0: penjualan wajib berpelanggan — seed satu pelanggan aktif.
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [ 'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji', 'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG-UTAMA', 'name' => 'Gudang Utama' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm', 'base_unit_id' => 1, 'status' => 'active',
		] );
		$this->stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/ACC-001', 1, 45000, 'Stok awal testing penutupan periode' );
	}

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

	private function expectRuntime( callable $fn, string $message ): void {
		$thrown = false;
		try {
			$fn();
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, $message );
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

	/** Penjualan terbit: qty × Rp 50.000 pada tanggal yang diberikan. */
	private function publishSale( string $date, int $qty ): int {
		$sale_id = $this->sale_svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => $date,
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => $qty, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$this->sale_svc->publish( $sale_id );
		return $sale_id;
	}

	private function recordExpense( string $date, string $code, int $amount, string $source = 'kas' ): void {
		$this->expenses->recordExpense( [
			'date'                 => $date,
			'expense_account_code' => $code,
			'amount'               => $amount,
			'source'               => $source,
			'description'          => 'Biaya uji penutupan periode',
			'created_by'           => 1,
		] );
	}

	// ── Baca kunci sebelum ada penutupan ─────────────────────────────────────

	private function test_no_close_yet(): void {
		assert( $this->periods->lockedThrough() === null, 'lockedThrough harus null sebelum ada penutupan.' );
		assert( $this->periods->isLocked( '2026-12-31' ) === false, 'isLocked harus false sebelum ada penutupan.' );
		assert( count( $this->periods->getCloses() ) === 0, 'getCloses harus kosong sebelum ada penutupan.' );
		echo "  [PASS] test_no_close_yet\n";
	}

	// ── Penutupan laba ───────────────────────────────────────────────────────

	private function test_close_profit_period(): void {
		// Aktivitas Desember 2026: penjualan 20 × 50000 = 1.000.000,
		// biaya operasional 250.000 → laba 750.000.
		$this->publishSale( '2026-12-10', 20 );
		$this->recordExpense( '2026-12-15', '5103', 250000 );

		assert( $this->periods->accountPeriodBalance( $this->accountId( '4101' ), null, '2026-12-31' ) === -1000000, 'Saldo periode Penjualan sebelum tutup harus −1000000 (kredit).' );
		assert( $this->periods->accountPeriodBalance( $this->accountId( '5103' ), null, '2026-12-31' ) === 250000, 'Saldo periode Beban Operasional sebelum tutup harus +250000 (debit).' );

		$close = $this->periods->closePeriod( '2026-12-31', 1 );

		assert( $close['period_end'] === '2026-12-31', 'Baris penutupan harus bertanggal akhir 2026-12-31.' );
		assert( ! empty( $close['closing_journal_id'] ), 'closing_journal_id harus terisi bila ada aktivitas.' );
		assert( $close['closing_journal'] !== null && (int) $close['closing_journal']['id'] === (int) $close['closing_journal_id'], 'Return harus membawa jurnal penutup yang sama dengan closing_journal_id.' );

		$closing = $this->journal->findByRef( 'period_close', (int) $close['id'] );
		assert( $closing !== null && (int) $closing['id'] === (int) $close['closing_journal_id'], 'Jurnal penutup harus ditemukan lewat findByRef(period_close, close_id).' );
		assert( $closing['journal_date'] === '2026-12-31', 'Jurnal penutup harus bertanggal period_end.' );

		$dr_rev = $this->lineFor( $closing, '4101' );
		$cr_exp = $this->lineFor( $closing, '5103' );
		$cr_ret = $this->lineFor( $closing, '3102' );
		assert( $dr_rev !== null && (int) $dr_rev['debit'] === 1000000 && (int) $dr_rev['credit'] === 0, 'Jurnal penutup harus Dr Penjualan 1000000.' );
		assert( $cr_exp !== null && (int) $cr_exp['credit'] === 250000 && (int) $cr_exp['debit'] === 0, 'Jurnal penutup harus Cr Beban Operasional 250000.' );
		assert( $cr_ret !== null && (int) $cr_ret['credit'] === 750000 && (int) $cr_ret['debit'] === 0, 'Jurnal penutup harus Cr Laba Ditahan 750000 (laba).' );

		// Sesudah penutupan: saldo periode akun pendapatan/beban nol,
		// Laba Ditahan bertambah 750.000 kredit.
		assert( $this->periods->accountPeriodBalance( $this->accountId( '4101' ), null, '2026-12-31' ) === 0, 'Saldo periode Penjualan harus 0 sesudah ditutup.' );
		assert( $this->periods->accountPeriodBalance( $this->accountId( '5103' ), null, '2026-12-31' ) === 0, 'Saldo periode Beban Operasional harus 0 sesudah ditutup.' );
		assert( $this->balanceOf( '3102' ) === -750000, 'Saldo Laba Ditahan harus −750000 (kredit 750000). Dapat: ' . $this->balanceOf( '3102' ) . '.' );

		assert( $this->periods->lockedThrough() === '2026-12-31', 'lockedThrough harus 2026-12-31 sesudah penutupan.' );
		assert( $this->periods->isLocked( '2026-12-31' ) === true, 'Tanggal tutup itu sendiri harus terkunci.' );
		assert( $this->periods->isLocked( '2026-12-01' ) === true, 'Tanggal sebelum tanggal tutup harus terkunci.' );
		assert( $this->periods->isLocked( '2027-01-01' ) === false, 'Tanggal sesudah tanggal tutup tidak boleh terkunci.' );
		assert( count( $this->periods->getCloses() ) === 1, 'getCloses harus berisi 1 penutupan.' );
		echo "  [PASS] test_close_profit_period\n";
	}

	// ── Kunci periode di JournalService ──────────────────────────────────────

	private function test_lock_rejections(): void {
		// post() bertanggal tepat pada tanggal tutup → ditolak, tak tersimpan.
		$this->expectRuntime( fn() => $this->journal->post( 'manual', 901, '2026-12-31', [
			[ 'account_code' => '1101', 'debit' => 50000, 'credit' => 0 ],
			[ 'account_code' => '3101', 'debit' => 0, 'credit' => 50000 ],
		] ), 'post() bertanggal pada tanggal tutup harus ditolak (periode terkunci).' );
		assert( $this->journal->findByRef( 'manual', 901 ) === null, 'Jurnal yang ditolak kunci periode tidak boleh tersimpan.' );

		// post() bertanggal sebelum tanggal tutup → ditolak juga.
		$this->expectRuntime( fn() => $this->journal->post( 'manual', 902, '2026-12-01', [
			[ 'account_code' => '1101', 'debit' => 50000, 'credit' => 0 ],
			[ 'account_code' => '3101', 'debit' => 0, 'credit' => 50000 ],
		] ), 'post() bertanggal sebelum tanggal tutup harus ditolak.' );
		assert( $this->journal->findByRef( 'manual', 902 ) === null, 'Jurnal sebelum tanggal tutup tidak boleh tersimpan.' );

		// post() bertanggal sesudah tanggal tutup → berhasil.
		$ok = $this->journal->post( 'manual', 903, '2027-01-05', [
			[ 'account_code' => '1101', 'debit' => 50000, 'credit' => 0 ],
			[ 'account_code' => '3101', 'debit' => 0, 'credit' => 50000 ],
		] );
		assert( (int) $ok['id'] > 0, 'post() bertanggal sesudah tanggal tutup harus berhasil.' );

		// reverse() dengan tanggal pembalik di periode terkunci → ditolak.
		$this->expectRuntime( fn() => $this->journal->reverse( (int) $ok['id'], '2026-12-20' ), 'reverse() bertanggal di periode terkunci harus ditolak.' );
		assert( $this->journal->findReversalOf( (int) $ok['id'] ) === null, 'Pembalikan yang ditolak tidak boleh tersimpan.' );

		// reverse() bertanggal sesudah kunci → berhasil.
		$rev = $this->journal->reverse( (int) $ok['id'], '2027-01-07' );
		assert( (int) $rev['reversal_of'] === (int) $ok['id'], 'reverse() sesudah periode terkunci harus berhasil.' );
		echo "  [PASS] test_lock_rejections\n";
	}

	// ── Validasi & penutupan ulang ───────────────────────────────────────────

	private function test_close_validation_and_reclose_rejected(): void {
		$this->expectInvalid( fn() => $this->periods->closePeriod( '2027-13-40', 1 ), 'Tanggal akhir periode tidak valid harus ditolak.' );
		$this->expectInvalid( fn() => $this->periods->closePeriod( 'bukan-tanggal', 1 ), 'Format tanggal bukan Y-m-d harus ditolak.' );
		$this->expectInvalid( fn() => $this->periods->closePeriod( '2027-06-30', 0 ), 'Penutup kosong (0) harus ditolak.' );

		// Menutup ulang tanggal yang sama dan tanggal lebih awal → ditolak.
		$this->expectRuntime( fn() => $this->periods->closePeriod( '2026-12-31', 1 ), 'Menutup ulang periode yang sama harus ditolak.' );
		$this->expectRuntime( fn() => $this->periods->closePeriod( '2026-12-15', 1 ), 'Menutup periode lebih awal dari penutupan terakhir harus ditolak.' );
		assert( count( $this->periods->getCloses() ) === 1, 'Penutupan yang ditolak tidak boleh tercatat.' );
		echo "  [PASS] test_close_validation_and_reclose_rejected\n";
	}

	// ── Penutupan kedua: hanya aktivitas periodenya ──────────────────────────

	private function test_second_close_only_new_activity(): void {
		// Aktivitas Januari 2027: penjualan 8 × 50000 = 400.000, biaya 100.000.
		$this->publishSale( '2027-01-12', 8 );
		$this->recordExpense( '2027-01-10', '5103', 100000 );

		$close = $this->periods->closePeriod( '2027-01-31', 1 );
		$closing = $close['closing_journal'];
		assert( $closing !== null, 'Penutupan kedua harus punya jurnal penutup.' );

		$dr_rev = $this->lineFor( $closing, '4101' );
		$cr_exp = $this->lineFor( $closing, '5103' );
		$cr_ret = $this->lineFor( $closing, '3102' );
		assert( $dr_rev !== null && (int) $dr_rev['debit'] === 400000, 'Jurnal penutup kedua harus Dr Penjualan 400000 — hanya aktivitas Januari, bukan kumulatif. Dapat: ' . ( $dr_rev['debit'] ?? 'null' ) . '.' );
		assert( $cr_exp !== null && (int) $cr_exp['credit'] === 100000, 'Jurnal penutup kedua harus Cr Beban Operasional 100000.' );
		assert( $cr_ret !== null && (int) $cr_ret['credit'] === 300000, 'Jurnal penutup kedua harus Cr Laba Ditahan 300000.' );

		assert( $this->periods->accountPeriodBalance( $this->accountId( '4101' ), '2026-12-31', '2027-01-31' ) === 0, 'Saldo Penjualan rentang Januari harus 0 sesudah penutupan kedua.' );
		assert( $this->balanceOf( '3102' ) === -1050000, 'Saldo Laba Ditahan total harus −1050000 (750000 + 300000). Dapat: ' . $this->balanceOf( '3102' ) . '.' );

		$closes = $this->periods->getCloses();
		assert( count( $closes ) === 2, 'getCloses harus berisi 2 penutupan.' );
		assert( $closes[0]['period_end'] === '2026-12-31' && $closes[1]['period_end'] === '2027-01-31', 'getCloses harus urut period_end menaik.' );
		assert( $this->periods->lockedThrough() === '2027-01-31', 'lockedThrough harus maju ke 2027-01-31.' );
		echo "  [PASS] test_second_close_only_new_activity\n";
	}

	// ── Penutupan rugi ───────────────────────────────────────────────────────

	private function test_close_loss_period(): void {
		// Februari 2027: penjualan 4 × 50000 = 200.000, sewa 500.000 → rugi 300.000.
		$this->publishSale( '2027-02-06', 4 );
		$this->recordExpense( '2027-02-05', '5104', 500000, 'bank' );

		$close = $this->periods->closePeriod( '2027-02-28', 1 );
		$closing = $close['closing_journal'];
		assert( $closing !== null, 'Penutupan rugi harus punya jurnal penutup.' );

		$dr_rev  = $this->lineFor( $closing, '4101' );
		$cr_exp  = $this->lineFor( $closing, '5104' );
		$dr_ret  = $this->lineFor( $closing, '3102' );
		assert( $dr_rev !== null && (int) $dr_rev['debit'] === 200000, 'Jurnal penutup rugi harus Dr Penjualan 200000.' );
		assert( $cr_exp !== null && (int) $cr_exp['credit'] === 500000, 'Jurnal penutup rugi harus Cr Beban Sewa 500000.' );
		assert( $dr_ret !== null && (int) $dr_ret['debit'] === 300000 && (int) $dr_ret['credit'] === 0, 'Jurnal penutup rugi harus Dr Laba Ditahan 300000.' );

		assert( $this->balanceOf( '3102' ) === -750000, 'Saldo Laba Ditahan harus −750000 sesudah rugi 300000 (−1050000 + 300000). Dapat: ' . $this->balanceOf( '3102' ) . '.' );
		echo "  [PASS] test_close_loss_period\n";
	}

	// ── Penutupan tanpa aktivitas ────────────────────────────────────────────

	private function test_close_no_activity(): void {
		// Maret 2027 tidak ada jurnal revenue/expense sama sekali.
		$close = $this->periods->closePeriod( '2027-03-31', 1 );

		assert( $close['period_end'] === '2027-03-31', 'Penutupan tanpa aktivitas tetap harus tercatat.' );
		assert( empty( $close['closing_journal_id'] ), 'closing_journal_id harus NULL bila tidak ada aktivitas.' );
		assert( $close['closing_journal'] === null, 'closing_journal harus null bila tidak ada aktivitas.' );
		assert( $this->journal->findByRef( 'period_close', (int) $close['id'] ) === null, 'Tidak boleh ada jurnal penutup untuk periode tanpa aktivitas.' );
		assert( $this->periods->lockedThrough() === '2027-03-31', 'Periode tanpa aktivitas tetap terkunci sesudah ditutup.' );
		assert( count( $this->periods->getCloses() ) === 4, 'getCloses harus berisi 4 penutupan.' );
		echo "  [PASS] test_close_no_activity\n";
	}

	// ── Integrasi: pembayaran ikut rollback oleh kunci periode ───────────────

	/**
	 * Penjualan diterbitkan hari ini, lalu periode ditutup s.d. hari ini.
	 * Pembayaran baru sesudah itu membuat jurnal sale_payment bertanggal
	 * hari ini (current_time) → masuk periode terkunci → addPayment gagal
	 * dan seluruh pembayaran ikut rollback.
	 */
	private function test_payment_rolls_back_after_lock(): void {
		global $wpdb;
		$today = substr( current_time( 'mysql' ), 0, 10 );

		$sale_id = $this->publishSale( $today, 2 ); // total 100.000
		$this->periods->closePeriod( $today, 1 );
		assert( $this->periods->isLocked( $today ) === true, 'Hari ini harus terkunci sesudah penutupan s.d. hari ini.' );

		$thrown = false;
		try {
			$this->sale_svc->addPayment( $sale_id, [ 'method' => 'tunai', 'amount' => 40000, 'created_by' => 1 ] );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'addPayment sesudah periode hari ini ditutup harus gagal (jurnal terkunci).' );
		assert( count( $wpdb->tables['wp_sb_payments'] ) === 0, 'Tidak boleh ada baris pembayaran — pembayaran harus ikut rollback.' );
		$sale = $wpdb->tables['wp_sb_sales'][ $sale_id ];
		assert( (int) $sale['paid_amount'] === 0, 'paid_amount penjualan harus tetap 0 sesudah rollback.' );
		assert( $this->journal->findByRef( 'sale_payment', 1 ) === null, 'Tidak boleh ada jurnal pembayaran dari pembayaran yang gagal.' );
		echo "  [PASS] test_payment_rolls_back_after_lock\n";
	}
}
