<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Services\ReceivablesAgingService;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * Gelombang 1 (0.17.11) — Kasbon & pembayaran (S1, S6) + shift &
 * checkout atomik (S2, S7).
 *
 * Aturan yang dibuktikan di sini:
 * - Kasbon adalah janji bayar, bukan uang masuk: dicatat sebagai baris
 *   pembayaran (jejak audit) tapi paid_amount tetap 0, status tetap
 *   'terbit' dengan sisa penuh, tanpa jurnal — sampai dilunasi uang nyata.
 * - Pembayaran tidak boleh melebihi sisa tagihan: transfer/QRIS/kasbon
 *   ditolak, tunai dipotong ke sisa (kelebihan = kembalian).
 * - Checkout POS ditolak server bila shift tidak sah (tidak ada shift
 *   terbuka, shift milik kasir lain, shift sudah ditutup, gudang beda).
 * - Checkout atomik: gagal di pembayaran = rollback total (tanpa draft,
 *   stok tidak terpotong, tanpa jurnal, nomor dokumen tidak terpakai).
 */
class KasbonShiftCheckoutTest {
	private SaleService $svc;
	private ShiftService $shifts;
	private StockService $stock;
	private JournalService $journal;
	private NumberingService $numbering;
	private ReceivablesAgingService $aging;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();

		$wpdb->insert( $wpdb->prefix . 'sb_units', [
			'id'   => 1,
			'code' => 'BTM',
			'name' => 'Batang',
		] );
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
			'sku'          => 'BJA-001',
			'name'         => 'Besi Beton Polos 8mm',
			'base_unit_id' => 1,
			'status'       => 'active',
		] );

		$migration = new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' );
		$migration->up();

		$this->numbering = new NumberingService( $wpdb );
		$this->stock     = new StockService( $wpdb );
		$this->journal   = new JournalService( $wpdb, $this->numbering );
		$this->shifts    = new ShiftService( $wpdb );
		$this->svc       = new SaleService( $wpdb, $this->numbering, $this->stock, $this->journal, $this->shifts );
		$this->aging     = new ReceivablesAgingService( $wpdb );

		$this->stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/001', 1, 45000, 'Stok Awal Testing' );

		$this->test_kasbon_penuh_tetap_terbit();
		$this->test_pelunasan_kasbon_via_tunai_lunas_dan_jurnal();
		$this->test_pelunasan_via_kasbon_tidak_mengubah_paid();
		$this->test_lebih_bayar_transfer_ditolak();
		$this->test_lebih_bayar_tunai_dipotong_ke_sisa();
		$this->test_checkout_tanpa_shift_ditolak();
		$this->test_checkout_shift_kasir_lain_ditolak();
		$this->test_checkout_gudang_tidak_cocok_ditolak();
		$this->test_checkout_gagal_di_payment_rollback_total();
		$this->test_aging_mencakup_kasbon_penuh();
		$this->test_fkp_payment_status_kasbon_penuh();
		$this->test_checkout_pos_berhasil_dengan_shift();
	}

	private function base_data(): array {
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

	/** Buat + terbitkan penjualan Rp100.000 (2 × Rp50.000). */
	private function published_sale(): int {
		$id = $this->svc->createDraft( $this->base_data() );
		$this->svc->publish( $id );
		return $id;
	}

	private function checkout_data( int $shift_id, int $cashier = 1, int $warehouse = 1 ): array {
		$data = $this->base_data();
		$data['cashier_user_id'] = $cashier;
		$data['warehouse_id']    = $warehouse;
		$data['shift_id']        = $shift_id;
		$data['pos_checkout']    = true;
		return $data;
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

	private function sales_count(): int {
		global $wpdb;
		return count( $wpdb->tables[ $wpdb->prefix . 'sb_sales' ] );
	}

	/** 1) Kasbon penuh → status 'terbit', paid 0, sisa penuh, tanpa jurnal. */
	private function test_kasbon_penuh_tetap_terbit(): void {
		$id = $this->published_sale();
		$pid = $this->svc->addPayment( $id, [ 'method' => 'kasbon', 'amount' => 100000, 'created_by' => 1 ] );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'terbit', "Kasbon penuh harus tetap 'terbit', bukan lunas. Dapat: {$sale['status']}." );
		assert( (int) $sale['paid_amount'] === 0, 'Kasbon tidak boleh menambah paid_amount. Dapat: ' . $sale['paid_amount'] . '.' );
		assert( (int) $sale['grand_total'] - (int) $sale['paid_amount'] === 100000, 'Sisa tagihan kasbon penuh harus 100000.' );
		$payments = $this->svc->getPayments( $id );
		assert( count( $payments ) === 1, 'Kasbon harus tercatat sebagai 1 baris pembayaran (jejak audit).' );
		assert( $payments[0]['method'] === 'kasbon' && (int) $payments[0]['amount'] === 100000, 'Baris kasbon harus menyimpan metode + nominalnya.' );
		assert( $this->journal->findByRef( 'sale_payment', $pid ) === null, 'Kasbon TIDAK boleh membuat jurnal.' );
		echo "  [PASS] test_kasbon_penuh_tetap_terbit\n";
	}

	/** 2) Pelunasan kasbon via tunai → lunas + jurnal Dr 1101 / Cr 1103. */
	private function test_pelunasan_kasbon_via_tunai_lunas_dan_jurnal(): void {
		$id = $this->published_sale();
		$this->svc->addPayment( $id, [ 'method' => 'kasbon', 'amount' => 100000, 'created_by' => 1 ] );
		$pid = $this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'lunas', "Setelah bayar tunai penuh status harus 'lunas'. Dapat: {$sale['status']}." );
		assert( (int) $sale['paid_amount'] === 100000, 'paid_amount harus 100000 setelah pelunasan tunai.' );
		$j = $this->journal->findByRef( 'sale_payment', $pid );
		assert( $j !== null, 'Pelunasan tunai harus membuat jurnal.' );
		$dr = $this->lineFor( $j, '1101' );
		$cr = $this->lineFor( $j, '1103' );
		assert( $dr !== null && (int) $dr['debit'] === 100000, 'Jurnal pelunasan harus Dr Kas 1101 sebesar 100000.' );
		assert( $cr !== null && (int) $cr['credit'] === 100000, 'Jurnal pelunasan harus Cr Piutang 1103 sebesar 100000.' );
		echo "  [PASS] test_pelunasan_kasbon_via_tunai_lunas_dan_jurnal\n";
	}

	/** 3) "Pelunasan" via kasbon → paid_amount tidak berubah, tetap terbit. */
	private function test_pelunasan_via_kasbon_tidak_mengubah_paid(): void {
		$id = $this->published_sale();
		$pid = $this->svc->addPayment( $id, [ 'method' => 'kasbon', 'amount' => 100000, 'created_by' => 1 ] );
		assert( $pid > 0, 'Baris kasbon harus tercatat (jejak audit).' );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['paid_amount'] === 0, 'Melunasi dengan kasbon tidak boleh menambah paid_amount.' );
		assert( $sale['status'] === 'terbit', "Dokumen tetap 'terbit' setelah dicatat kasbon." );
		assert( $this->journal->findByRef( 'sale_payment', $pid ) === null, 'Kasbon TIDAK boleh membuat jurnal.' );
		echo "  [PASS] test_pelunasan_via_kasbon_tidak_mengubah_paid\n";
	}

	/** 4) Lebih-bayar transfer/QRIS ditolak, paid + baris tidak berubah. */
	private function test_lebih_bayar_transfer_ditolak(): void {
		$id = $this->published_sale();
		foreach ( [ 'transfer', 'qris' ] as $method ) {
			$thrown = false;
			try {
				$this->svc->addPayment( $id, [ 'method' => $method, 'amount' => 150000, 'created_by' => 1 ] );
			} catch ( \InvalidArgumentException $e ) {
				$thrown = true;
			}
			assert( $thrown, "Lebih-bayar {$method} Rp150.000 atas sisa Rp100.000 harus ditolak." );
		}
		$sale = $this->svc->find( $id );
		assert( (int) $sale['paid_amount'] === 0, 'Pembayaran yang ditolak tidak boleh mengubah paid_amount.' );
		assert( $sale['status'] === 'terbit', "Status tetap 'terbit' setelah penolakan lebih-bayar." );
		assert( count( $this->svc->getPayments( $id ) ) === 0, 'Pembayaran yang ditolak tidak boleh meninggalkan baris.' );
		echo "  [PASS] test_lebih_bayar_transfer_ditolak\n";
	}

	/** 5) Lebih-bayar tunai → dicatat sebesar sisa, kelebihan = kembalian. */
	private function test_lebih_bayar_tunai_dipotong_ke_sisa(): void {
		$id = $this->published_sale();
		$pid = $this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 150000, 'created_by' => 1 ] );
		$payments = $this->svc->getPayments( $id );
		assert( count( $payments ) === 1 && (int) $payments[0]['amount'] === 100000, 'Tunai berlebih harus dicatat sebesar sisa (100000), bukan 150000.' );
		assert( str_contains( (string) ( $payments[0]['notes'] ?? '' ), 'Kembali: Rp 50.000' ), 'Catatan pembayaran harus mencatat kembalian Rp 50.000.' );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['paid_amount'] === 100000 && $sale['status'] === 'lunas', 'Setelah tunai dipotong ke sisa, dokumen harus lunas dengan paid 100000.' );
		$j = $this->journal->findByRef( 'sale_payment', $pid );
		$dr = $j !== null ? $this->lineFor( $j, '1101' ) : null;
		assert( $dr !== null && (int) $dr['debit'] === 100000, 'Jurnal tunai berlebih harus Dr Kas 100000 (bukan 150000).' );
		echo "  [PASS] test_lebih_bayar_tunai_dipotong_ke_sisa\n";
	}

	/** 6) Checkout tanpa shift (shift_id 0 / tidak ada shift terbuka / shift sudah ditutup) ditolak. */
	private function test_checkout_tanpa_shift_ditolak(): void {
		// Tanpa shift terbuka sama sekali.
		$before = $this->sales_count();
		$thrown = false;
		try {
			$this->svc->checkout( $this->checkout_data( 0 ), [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Checkout tanpa shift terbuka harus ditolak server.' );
		assert( $this->sales_count() === $before, 'Checkout yang ditolak tidak boleh meninggalkan draft.' );

		// Shift sudah ditutup.
		$shift_id = $this->shifts->open( 1, 1, 0 );
		$this->shifts->close( $shift_id, 0 );
		$before = $this->sales_count();
		$thrown = false;
		try {
			$this->svc->checkout( $this->checkout_data( $shift_id ), [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Checkout dengan shift yang sudah ditutup harus ditolak.' );
		assert( $this->sales_count() === $before, 'Checkout dengan shift tertutup tidak boleh meninggalkan draft.' );
		echo "  [PASS] test_checkout_tanpa_shift_ditolak\n";
	}

	/** 7) Checkout dengan shift milik kasir lain ditolak. */
	private function test_checkout_shift_kasir_lain_ditolak(): void {
		$shift_kasir2 = $this->shifts->open( 2, 1, 0 );
		$before = $this->sales_count();
		$thrown = false;
		try {
			$this->svc->checkout( $this->checkout_data( $shift_kasir2, 1, 1 ), [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Checkout kasir 1 dengan shift milik kasir 2 harus ditolak.' );
		assert( $this->sales_count() === $before, 'Checkout shift kasir lain tidak boleh meninggalkan draft.' );
		$this->shifts->close( $shift_kasir2, 0, '', 2 ); // 0.17.18: hanya pemilik shift yang menutup
		echo "  [PASS] test_checkout_shift_kasir_lain_ditolak\n";
	}

	/** 8) Checkout gudang ≠ gudang shift ditolak. */
	private function test_checkout_gudang_tidak_cocok_ditolak(): void {
		$shift_id = $this->shifts->open( 1, 1, 0 );
		$before = $this->sales_count();
		$thrown = false;
		try {
			$this->svc->checkout( $this->checkout_data( $shift_id, 1, 2 ), [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Checkout gudang 2 dengan shift gudang 1 harus ditolak.' );
		assert( $this->sales_count() === $before, 'Checkout gudang tidak cocok tidak boleh meninggalkan draft.' );
		$this->shifts->close( $shift_id, 0 );
		echo "  [PASS] test_checkout_gudang_tidak_cocok_ditolak\n";
	}

	/** 9) Checkout gagal di payment → tidak ada draft, stok utuh, tanpa jurnal, nomor tidak terpakai. */
	private function test_checkout_gagal_di_payment_rollback_total(): void {
		global $wpdb;
		$shift_id = $this->shifts->open( 1, 1, 0 );
		$stock_before   = $this->stock->get_balance( 1, 1 );
		$journals_before = count( $this->journal->listJournals( 500 ) );
		$sales_before   = $this->sales_count();
		$seq_before     = $this->numbering->peek( 'nota_non_resmi' );

		$thrown = false;
		try {
			// Transfer Rp150.000 atas total Rp100.000 → addPayment menolak.
			$this->svc->checkout( $this->checkout_data( $shift_id ), [ 'method' => 'transfer', 'amount' => 150000, 'created_by' => 1 ] );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Checkout dengan pembayaran yang ditolak harus melempar.' );
		assert( $this->sales_count() === $sales_before, 'Rollback: tidak boleh ada draft penjualan yang tersisa.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_before, 'Rollback: stok tidak boleh terpotong.' );
		assert( count( $this->journal->listJournals( 500 ) ) === $journals_before, 'Rollback: tidak boleh ada jurnal yang tersisa.' );
		assert( $this->numbering->peek( 'nota_non_resmi' ) === $seq_before, 'Rollback: nomor dokumen tidak boleh terpakai.' );
		assert( Transaction::depth( $wpdb ) === 0, 'Kedalaman transaksi harus kembali 0 setelah rollback.' );
		$this->shifts->close( $shift_id, 0 );
		echo "  [PASS] test_checkout_gagal_di_payment_rollback_total\n";
	}

	/** 10) Aging mencakup penjualan kasbon 'terbit' dengan outstanding penuh; jatuh tempo 14 hari. */
	private function test_aging_mencakup_kasbon_penuh(): void {
		assert( ReceivablesAgingService::DUE_DAYS === 14, 'Jatuh tempo piutang harus 14 hari.' );
		$id = $this->published_sale();
		$this->svc->addPayment( $id, [ 'method' => 'kasbon', 'amount' => 100000, 'created_by' => 1 ] );
		$doc_number = (string) $this->svc->find( $id )['doc_number'];
		$result = $this->aging->getAging();
		$row = null;
		foreach ( $result['rows'] as $r ) {
			if ( $r['doc_number'] === $doc_number ) {
				$row = $r;
				break;
			}
		}
		assert( $row !== null, "Aging harus mencakup penjualan kasbon {$doc_number}." );
		assert( $row['outstanding'] === 100000, 'Sisa piutang kasbon harus penuh 100000.' );
		assert( $row['due_date'] === PdfInvoiceService::dueDate( date( 'Y-m-d' ) ), 'Jatuh tempo kasbon harus tanggal jual + 14 hari.' );
		assert( $result['totals']['total'] >= 100000, 'Total piutang harus mencakup sisa kasbon 100000.' );
		echo "  [PASS] test_aging_mencakup_kasbon_penuh\n";
	}

	/** 11) FKP paymentStatus kasbon penuh → BELUM BAYAR, sisa penuh (termasuk data lama). */
	private function test_fkp_payment_status_kasbon_penuh(): void {
		$sale = [
			'doc_number' => 'INV-1711', 'invoice_type' => 'resmi', 'sale_date' => date( 'Y-m-d' ),
			'subtotal' => 100000, 'discount_amount' => 0, 'tax_amount' => 0,
			'grand_total' => 100000, 'paid_amount' => 0, 'status' => 'terbit',
		];
		$payments = [ [ 'method' => 'kasbon', 'amount' => 100000, 'payment_date' => date( 'Y-m-d H:i:s' ) ] ];
		$status = PdfInvoiceService::paymentStatus( $sale, $payments );
		assert( $status['label'] === 'BELUM BAYAR', "Kasbon penuh harus BELUM BAYAR. Dapat: {$status['label']}." );
		assert( $status['outstanding'] === 100000, 'Sisa kasbon penuh harus 100000.' );
		assert( $status['paid'] === 0, 'Uang nyata kasbon penuh harus 0.' );

		// Data lama: paid_amount sempat tercampur kasbon (100000) — baris
		// pembayaran yang mengabaikan kasbon harus tetap mengoreksinya.
		$legacy = array_merge( $sale, [ 'paid_amount' => 100000 ] );
		$status_legacy = PdfInvoiceService::paymentStatus( $legacy, $payments );
		assert( $status_legacy['label'] === 'BELUM BAYAR', "Data lama kasbon penuh harus BELUM BAYAR. Dapat: {$status_legacy['label']}." );
		assert( $status_legacy['outstanding'] === 100000, 'Sisa data lama kasbon penuh harus 100000.' );

		// Render FKP ikut menampilkan cap + sisa yang benar.
		$items = [[
			'product_id' => 1, 'product_name' => 'Besi Beton 8mm', 'unit_id' => 1, 'unit_name' => 'batang',
			'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0, 'line_total' => 100000,
		]];
		$store = [ 'store_name' => 'Sagara Baja', 'store_address' => 'Bekasi', 'store_phone' => '021-123' ];
		$html = ( new PdfInvoiceService() )->render( $sale, $items, $payments, $store );
		assert( str_contains( $html, 'BELUM BAYAR' ), 'Faktur kasbon penuh harus berlabel BELUM BAYAR.' );
		assert( str_contains( $html, 'Rp 100.000' ), 'Faktur kasbon penuh harus menampilkan sisa Rp 100.000.' );

		// Dokumen total Rp0 → LUNAS (konsisten dengan publish()).
		$zero = PdfInvoiceService::paymentStatus( [ 'grand_total' => 0, 'paid_amount' => 0 ] );
		assert( $zero['label'] === 'LUNAS', "Dokumen total Rp0 harus LUNAS. Dapat: {$zero['label']}." );
		assert( $zero['outstanding'] === 0, 'Sisa dokumen Rp0 harus 0.' );
		echo "  [PASS] test_fkp_payment_status_kasbon_penuh\n";
	}

	/** 12) Jalur sukses checkout(): shift sah + tunai penuh → lunas, stok terpotong, jurnal ada. */
	private function test_checkout_pos_berhasil_dengan_shift(): void {
		$shift_id = $this->shifts->open( 1, 1, 0 );
		$stock_before = $this->stock->get_balance( 1, 1 );
		$sale_id = $this->svc->checkout( $this->checkout_data( $shift_id ), [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		assert( $sale_id > 0, 'Checkout sukses harus mengembalikan ID sale.' );
		$sale = $this->svc->find( $sale_id );
		assert( $sale['status'] === 'lunas', "Checkout tunai penuh harus 'lunas'. Dapat: {$sale['status']}." );
		assert( (int) $sale['paid_amount'] === 100000, 'paid_amount checkout tunai penuh harus 100000.' );
		assert( (int) $sale['shift_id'] === $shift_id, 'Shift checkout harus tersimpan di dokumen.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_before - 2.0, 'Stok harus terpotong 2 batang setelah checkout.' );
		assert( $this->journal->findByRef( 'sale', $sale_id ) !== null, 'Checkout harus membuat jurnal penjualan.' );
		$payments = $this->svc->getPayments( $sale_id );
		assert( count( $payments ) === 1 && $this->journal->findByRef( 'sale_payment', (int) $payments[0]['id'] ) !== null, 'Checkout harus membuat jurnal pembayaran.' );
		echo "  [PASS] test_checkout_pos_berhasil_dengan_shift\n";
	}
}
