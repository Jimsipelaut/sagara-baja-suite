<?php
/**
 * Verifikasi runtime Sprint 4 (Slice A–D akuntansi) di VM — sekali pakai.
 *
 * Menjalankan skenario end-to-end terhadap WordPress + MySQL nyata:
 *   a) saldo awal Kas
 *   b) penjualan tunai -> jurnal sale + sale_payment
 *   c) PO -> terima penuh -> jurnal goods_receipt; bayar sebagian -> supplier_payment
 *   d) biaya manual -> manual_expense
 *   e) laporan: laba rugi, neraca, arus kas, buku besar Kas
 *   g) tutup periode hari ini -> kunci periode terbukti (hari ini ditolak,
 *      besok diterima)
 *
 * PERINGATAN: skrip ini TIDAK idempoten dan langkah (g) MENGUNCI database
 * runtime s.d. hari ini. Jalankan hanya di runtime disposable, satu kali.
 * Keluar 0 bila semua cek lulus.
 */
require ( getenv( 'HOME' ) ?: '/home/hatch' ) . '/workspace/sagara-wp/wordpress/wp-load.php';

use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\ExpenseService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PeriodService;
use SagaraBaja\Modules\Accounting\Services\ReportService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Purchasing\Services\GoodsReceiptService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Purchasing\Services\SupplierPaymentService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\SaleService;

global $wpdb;
$admin_id = 1;
$today    = current_time( 'Y-m-d' );
$tomorrow = ( new DateTimeImmutable( $today ) )->modify( '+1 day' )->format( 'Y-m-d' );

$failures = [];
function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	echo ( $ok ? 'PASS' : 'FAIL' ) . " | {$label}" . ( $detail !== '' ? " | {$detail}" : '' ) . "\n";
	if ( ! $ok ) {
		$failures[] = $label;
	}
}
function rp( int $n ): string {
	return 'Rp' . number_format( $n, 0, ',', '.' );
}

// ── Wiring service seperti Admin::boot masing-masing modul ──────────────────
$numbering = new NumberingService( $wpdb );
$journal   = new JournalService( $wpdb, $numbering );
$stock     = new StockService( $wpdb );
$suppliers = new SupplierRepository( $wpdb );

$sales    = new SaleService( $wpdb, $numbering, $stock, $journal );
$po_svc   = new PurchaseOrderService( $wpdb, $numbering, $suppliers );
$gr_svc   = new GoodsReceiptService( $wpdb, $numbering, $stock, $po_svc, $journal );
$pay_svc  = new SupplierPaymentService( $wpdb, $numbering, $po_svc, $suppliers, $journal );
$expenses = new ExpenseService( $wpdb, $journal );
$periods  = new PeriodService( $wpdb, $journal );
$reports  = new ReportService( $wpdb, $journal, $periods );

$kas     = $journal->getAccountByCode( '1101' );
$hutang  = $journal->getAccountByCode( '2101' );
$kas_id  = (int) $kas['id'];
$hut_id  = (int) $hutang['id'];

echo "=== Verifikasi akuntansi runtime — tanggal skenario: {$today} ===\n";

// Produk pola lama: Besi Beton 8mm (ID 1), gudang 1, satuan 1.
$product_id = 1; $unit_id = 1; $warehouse_id = 1; $supplier_id = 1;

// ── a) Saldo awal Kas ────────────────────────────────────────────────────────
$kas_awal = $journal->accountBalance( $kas_id );
echo "a) Saldo awal Kas (1101): " . rp( $kas_awal ) . "\n";
check( 'a. saldo awal Kas tercatat', true, rp( $kas_awal ) );

// ── b) Penjualan tunai 10 × Rp45.000 = Rp450.000, dibayar lunas tunai ───────
$sale_id = $sales->createDraft( [
	'invoice_type'    => 'non_resmi',
	'sale_date'       => $today,
	'warehouse_id'    => $warehouse_id,
	'cashier_user_id' => $admin_id,
	'items'           => [ [ 'product_id' => $product_id, 'unit_id' => $unit_id, 'qty' => 10, 'unit_price' => 45000 ] ],
] );
$sales->publish( $sale_id );
$payment_id = $sales->addPayment( $sale_id, [ 'method' => 'tunai', 'amount' => 450000, 'created_by' => $admin_id ] );
$sale       = $sales->find( $sale_id );

$j_sale = $journal->findByRef( 'sale', $sale_id );
$j_pay  = $journal->findByRef( 'sale_payment', $payment_id );
// 0.17.11 Gel.2: publish juga menjurnal HPP (sale_cogs) bila produk
// punya dasar biaya (rata-rata / harga beli terakhir / cost_price).
$j_cogs = $journal->findByRef( 'sale_cogs', $sale_id );
$cogs_total = 0;
if ( $j_cogs !== null ) {
	$hpp_id = (int) $journal->getAccountByCode( '5101' )['id'];
	foreach ( $j_cogs['lines'] as $line ) {
		if ( (int) $line['account_id'] === $hpp_id ) {
			$cogs_total = (int) $line['debit'];
		}
	}
}
echo "   Jurnal sale_cogs: " . ( $j_cogs['journal_no'] ?? 'TIDAK ADA (produk tanpa dasar biaya)' ) . " | HPP " . rp( $cogs_total ) . "\n";
$kas_b  = $journal->accountBalance( $kas_id );

echo "b) Penjualan {$sale['doc_number']} (ID {$sale_id}) total " . rp( (int) $sale['grand_total'] ) . " status {$sale['status']}\n";
echo "   Jurnal sale: " . ( $j_sale['journal_no'] ?? 'TIDAK ADA' ) . " | Jurnal sale_payment: " . ( $j_pay['journal_no'] ?? 'TIDAK ADA' ) . "\n";
echo "   Kas: " . rp( $kas_awal ) . " -> " . rp( $kas_b ) . "\n";
check( 'b. jurnal sale ada', $j_sale !== null, $j_sale['journal_no'] ?? '-' );
check( 'b. jurnal sale_payment ada', $j_pay !== null, $j_pay['journal_no'] ?? '-' );
check( 'b. Kas naik persis Rp450.000', $kas_b - $kas_awal === 450000, rp( $kas_b - $kas_awal ) );

// ── c) PO 10 × Rp45.000 = Rp450.000 -> terima penuh -> bayar Rp200.000 tunai ─
$po_id = $po_svc->createDraft( [
	'supplier_id'  => $supplier_id,
	'warehouse_id' => $warehouse_id,
	'po_date'      => $today,
	'items'        => [ [ 'product_id' => $product_id, 'unit_id' => $unit_id, 'qty_ordered' => 10, 'unit_cost' => 45000 ] ],
] );
$po_svc->approve( $po_id );
$po_items   = $po_svc->getItems( $po_id );
$receipt_id = $gr_svc->receive( $po_id, [ [ 'po_item_id' => (int) $po_items[0]['id'], 'qty_received' => 10 ] ], $admin_id, 'Uji runtime akuntansi' );
$receipt    = $gr_svc->findReceipt( $receipt_id );
$po         = $po_svc->find( $po_id );

$j_gr       = $journal->findByRef( 'goods_receipt', $receipt_id );
$hutang_c1  = -$journal->accountBalance( $hut_id ); // saldo kredit positif
echo "c) PO {$po['doc_number']} (ID {$po_id}) total " . rp( (int) $po['grand_total'] ) . " status {$po['status']}\n";
echo "   GR {$receipt['receipt_number']} (ID {$receipt_id}) | Jurnal goods_receipt: " . ( $j_gr['journal_no'] ?? 'TIDAK ADA' ) . " | Hutang Usaha: " . rp( $hutang_c1 ) . "\n";
check( 'c. jurnal goods_receipt ada', $j_gr !== null, $j_gr['journal_no'] ?? '-' );
check( 'c. Hutang Usaha = Rp450.000 sesudah penerimaan', $hutang_c1 === 450000, rp( $hutang_c1 ) );

$pay_result = $pay_svc->recordPayment( $po_id, [ 'amount' => 200000, 'method' => 'tunai', 'created_by' => $admin_id ] );
$j_sup      = $journal->findByRef( 'supplier_payment', (int) $pay_result['payment_id'] );
$kas_c      = $journal->accountBalance( $kas_id );
$hutang_c2  = -$journal->accountBalance( $hut_id );
echo "   Pembayaran {$pay_result['payment_number']} (ID {$pay_result['payment_id']}) " . rp( (int) $pay_result['amount'] ) . " status {$pay_result['status']} sisa " . rp( (int) $pay_result['outstanding'] ) . "\n";
echo "   Jurnal supplier_payment: " . ( $j_sup['journal_no'] ?? 'TIDAK ADA' ) . " | Kas: " . rp( $kas_b ) . " -> " . rp( $kas_c ) . " | Hutang Usaha: " . rp( $hutang_c2 ) . "\n";
check( 'c. jurnal supplier_payment ada', $j_sup !== null, $j_sup['journal_no'] ?? '-' );
check( 'c. Kas turun persis Rp200.000', $kas_b - $kas_c === 200000, rp( $kas_b - $kas_c ) );
check( 'c. sisa Hutang Usaha = Rp250.000', $hutang_c2 === 250000, rp( $hutang_c2 ) );

// ── d) Biaya operasional manual Rp50.000 dari Kas (5103) ────────────────────
$j_exp  = $expenses->recordExpense( [
	'date'                 => $today,
	'expense_account_code' => '5103',
	'amount'               => 50000,
	'source'               => 'kas',
	'description'          => 'Biaya operasional uji runtime akuntansi',
	'created_by'           => $admin_id,
] );
$kas_d = $journal->accountBalance( $kas_id );
echo "d) Jurnal manual_expense: {$j_exp['journal_no']} (ref_id {$j_exp['ref_id']}) | Kas: " . rp( $kas_c ) . " -> " . rp( $kas_d ) . "\n";
check( 'd. jurnal manual_expense ada', ( $j_exp['ref_type'] ?? '' ) === 'manual_expense', $j_exp['journal_no'] ?? '-' );
check( 'd. Kas turun persis Rp50.000', $kas_c - $kas_d === 50000, rp( $kas_c - $kas_d ) );

// ── e) Laporan ───────────────────────────────────────────────────────────────
$is = $reports->incomeStatement( $today, $today );
echo "e) Laba rugi {$today}: pendapatan " . rp( $is['total_revenue'] ) . ", HPP " . rp( $is['total_cogs'] ) . ", laba kotor " . rp( $is['gross_profit'] ) . ", beban " . rp( $is['total_expense'] ) . ", laba bersih " . rp( $is['net_profit'] ) . "\n";
check( 'e. laba rugi: pendapatan Rp450.000', $is['total_revenue'] === 450000, rp( $is['total_revenue'] ) );
check( 'e. laba rugi: HPP sesuai jurnal sale_cogs', $is['total_cogs'] === $cogs_total, rp( $is['total_cogs'] ) );
check( 'e. laba rugi: laba kotor 450000 - HPP', $is['gross_profit'] === 450000 - $cogs_total, rp( $is['gross_profit'] ) );
check( 'e. laba rugi: laba bersih 400.000 - HPP', $is['net_profit'] === 400000 - $cogs_total, rp( $is['net_profit'] ) );

$bs = $reports->balanceSheet( $today );
echo "   Neraca: total aset " . rp( $bs['total_assets'] ) . " vs hutang " . rp( $bs['total_liabilities'] ) . " + modal/laba " . rp( $bs['total_equity'] ) . " -> balanced=" . ( $bs['balanced'] ? 'true' : 'false' ) . "\n";
check( 'e. neraca balanced', $bs['balanced'] === true, rp( $bs['total_assets'] ) . ' vs ' . rp( $bs['total_liabilities'] + $bs['total_equity'] ) );

$cf     = $reports->cashFlow( $today, $today );
$groups = [];
foreach ( $cf['groups'] as $g ) {
	$groups[ $g['ref_type'] ] = $g;
	echo "   Arus kas [{$g['ref_type']}]: in " . rp( $g['inflow'] ) . ", out " . rp( $g['outflow'] ) . ", net " . rp( $g['net'] ) . "\n";
}
check( 'e. arus kas sale_payment +450.000', ( $groups['sale_payment']['net'] ?? null ) === 450000 );
check( 'e. arus kas supplier_payment -200.000', ( $groups['supplier_payment']['net'] ?? null ) === -200000 );
check( 'e. arus kas manual_expense -50.000', ( $groups['manual_expense']['net'] ?? null ) === -50000 );

$ledger = $reports->generalLedger( $kas_id );
$last   = end( $ledger );
echo "   Buku besar Kas: " . count( $ledger ) . " baris, running balance akhir " . rp( (int) $last['running_balance'] ) . " vs accountBalance " . rp( $kas_d ) . "\n";
check( 'e. buku besar Kas akhir == accountBalance(Kas)', (int) $last['running_balance'] === $kas_d, rp( (int) $last['running_balance'] ) );

// ── g) Tutup periode hari ini + uji kunci ────────────────────────────────────
$close = $periods->closePeriod( $today, $admin_id );
$cj    = $close['closing_journal'] ?? null;
echo "g) Tutup periode s.d. {$today}: close ID {$close['id']}, jurnal penutup " . ( $cj['journal_no'] ?? 'TIDAK ADA' ) . "\n";
check( 'g. jurnal penutup ada', $cj !== null, $cj['journal_no'] ?? '-' );

$journals_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sb_journals" );
$rejected = null;
try {
	$expenses->recordExpense( [
		'date' => $today, 'expense_account_code' => '5103', 'amount' => 10000,
		'source' => 'kas', 'description' => 'Uji kunci periode (harus ditolak)', 'created_by' => $admin_id,
	] );
} catch ( RuntimeException $e ) {
	$rejected = $e->getMessage();
}
$journals_after_reject = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sb_journals" );
echo "   Expense tanggal {$today} sesudah tutup: " . ( $rejected !== null ? "DITOLAK — {$rejected}" : 'DITERIMA (GAGAL)' ) . " | jurnal {$journals_before} -> {$journals_after_reject}\n";
check( 'g. expense hari ini ditolak RuntimeException (periode terkunci)', $rejected !== null && stripos( $rejected, 'terkunci' ) !== false, $rejected ?? '-' );
check( 'g. penolakan tidak meninggalkan jurnal', $journals_after_reject === $journals_before, "{$journals_before} -> {$journals_after_reject}" );

$j_tomorrow = $expenses->recordExpense( [
	'date' => $tomorrow, 'expense_account_code' => '5103', 'amount' => 10000,
	'source' => 'kas', 'description' => 'Uji kunci periode — tanggal besok (harus diterima)', 'created_by' => $admin_id,
] );
echo "   Expense tanggal {$tomorrow}: DITERIMA — jurnal {$j_tomorrow['journal_no']}\n";
check( 'g. expense besok diterima', ! empty( $j_tomorrow['journal_no'] ), $j_tomorrow['journal_no'] ?? '-' );

echo "\n=== Ringkasan dokumen uji ===\n";
echo "Penjualan: {$sale['doc_number']} | PO: {$po['doc_number']} | GR: {$receipt['receipt_number']} | BYR: {$pay_result['payment_number']}\n";
echo 'Jurnal: ' . implode( ', ', array_filter( [
	$j_sale['journal_no'] ?? null, $j_pay['journal_no'] ?? null, $j_gr['journal_no'] ?? null,
	$j_sup['journal_no'] ?? null, $j_exp['journal_no'] ?? null, $cj['journal_no'] ?? null, $j_tomorrow['journal_no'] ?? null,
] ) ) . "\n";

echo $failures === [] ? "\nSEMUA CEK LULUS\n" : "\nGAGAL: " . implode( '; ', $failures ) . "\n";
exit( $failures === [] ? 0 : 1 );
