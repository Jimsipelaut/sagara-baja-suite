<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_025_SaleReturns;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Services\SaleReturnPrintService;
use SagaraBaja\Modules\Sales\Services\SaleReturnService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * Gelombang 3 (0.17.11) — Retur / nota kredit (S10).
 *
 * Aturan yang dibuktikan di sini:
 * - Retur sebagian item baik → stok kembali + jurnal balik penjualan
 *   (Dr 4101 / Cr 1103) + HPP dibalik (Dr 1104 / Cr 5101); penjualan
 *   tetap 'terbit' dengan sisa yang disesuaikan.
 * - Kondisi rusak → stok TIDAK kembali, tapi nilai penjualan tetap
 *   dibalik; HPP tidak dibalik (barang tidak kembali ke persediaan).
 * - Refund: penjualan lunas → uang keluar Kas 1101 / Bank 1102;
 *   penjualan belum lunas → mengurangi piutang 1103 tanpa uang
 *   keluar; dibayar sebagian → piutang dulu sampai habis, sisanya
 *   refund tunai/transfer.
 * - Qty retur kumulatif per baris tidak boleh melebihi qty terjual
 *   (retur kedua atas sisa yang sama ditolak).
 * - Retur penuh → penjualan berstatus 'diretur' (grand_total 0) dan
 *   tidak bisa di-void lagi; void retur memulihkan semuanya.
 * - Retur atas penjualan batal/draft ditolak; kunci idempotensi
 *   mencegah retur ganda; cetakan nota retur memuat nomor, kondisi,
 *   jumlah, dan blok tanda tangan.
 */
class Gelombang3Test {
	private SaleService $svc;
	private SaleReturnService $returns;
	private SaleReturnPrintService $print;
	private StockService $stock;
	private JournalService $journal;
	private NumberingService $numbering;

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
			'cost_price'   => 40000,
			'status'       => 'active',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id'           => 2,
			'sku'          => 'BJA-002',
			'name'         => 'Besi Beton Polos 10mm',
			'base_unit_id' => 1,
			'cost_price'   => 60000,
			'status'       => 'active',
		] );

		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_025_SaleReturns( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$this->numbering = new NumberingService( $wpdb );
		$this->stock     = new StockService( $wpdb );
		$this->journal   = new JournalService( $wpdb, $this->numbering );
		$this->svc       = new SaleService( $wpdb, $this->numbering, $this->stock, $this->journal );
		$this->returns   = new SaleReturnService( $wpdb, $this->numbering, $this->stock, $this->svc, $this->journal );
		$this->print     = new SaleReturnPrintService();

		$this->stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/001', 1, 40000, 'Stok Awal Testing' );
		$this->stock->add_stock( 2, 1, 100.0, 'initial_stock', 'SEED/002', 1, 60000, 'Stok Awal Testing' );

		$this->test_retur_sebagian_baik_stok_kembali_dan_jurnal();
		$this->test_retur_rusak_tidak_kembali_ke_stok();
		$this->test_retur_lunas_refund_tunai_kas_berkurang();
		$this->test_retur_lunas_refund_transfer_bank();
		$this->test_retur_piutang_kasbon_tanpa_uang_keluar();
		$this->test_retur_bayar_sebagian_campur_piutang_dan_refund();
		$this->test_qty_melebihi_terjual_ditolak();
		$this->test_retur_kedua_kumulatif_ditolak();
		$this->test_retur_penuh_status_diretur();
		$this->test_retur_penjualan_batal_dan_draft_ditolak();
		$this->test_void_retur_memulihkan_semua();
		$this->test_idempotensi_kunci_sama();
		$this->test_cetak_nota_retur();
		$this->test_retur_nilai_proporsional_diskon_baris();
	}

	/** Penjualan 2 × Rp50.000 = Rp100.000, terbit. */
	private function sale_100k(): int {
		$id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$this->svc->publish( $id );
		// 0.17.91 (gabungan): barang keluar hanya sesudah kasir
		// menerima lunas penuh (tunai) — kasbon tidak lagi.
		$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		return $id;
	}

	private function first_item_id( int $sale_id ): int {
		$items = $this->svc->getItems( $sale_id );
		return (int) $items[0]['id'];
	}

	private function retur_data( int $sale_id, array $items, string $method = 'tunai', ?string $idem = null ): array {
		$data = [
			'sale_id'       => $sale_id,
			'return_date'   => date( 'Y-m-d' ),
			'created_by'    => 1,
			'refund_method' => $method,
			'reason'        => 'Barang cacat',
			'items'         => $items,
		];
		if ( $idem !== null ) {
			$data['idempotency_key'] = $idem;
		}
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

	private function returns_count( ?int $sale_id = null ): int {
		if ( $sale_id === null ) {
			global $wpdb;
			return count( $wpdb->tables[ $wpdb->prefix . 'sb_sale_returns' ] );
		}
		return count( $this->returns->listBySale( $sale_id ) );
	}

	/** 1) Retur sebagian item baik → stok kembali + jurnal balik + HPP dibalik. */
	private function test_retur_sebagian_baik_stok_kembali_dan_jurnal(): void {
		$id = $this->sale_100k();
		assert( $this->stock->get_balance( 1, 1 ) === 98.0, 'Stok harus 98 setelah penjualan 2 batang.' );
		$rid = $this->returns->create( $this->retur_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
		] ) );
		$retur = $this->returns->find( $rid );
		assert( str_starts_with( (string) $retur['doc_number'], 'RT-SB/' ), "Nomor retur harus berawalan RT-SB/. Dapat: {$retur['doc_number']}." );
		assert( $retur['status'] === 'selesai', "Retur baru harus 'selesai'. Dapat: {$retur['status']}." );
		assert( (int) $retur['total_amount'] === 50000, 'Nilai retur 1 batang harus 50000.' );
		// 0.17.91: penjualan lunas tunai — retur refund tunai,
		// bukan pengurangan piutang (piutang kasbon tidak lagi
		// mengeluarkan barang).
		assert( (int) $retur['refund_receivable_amount'] === 0, 'Penjualan lunas tidak punya piutang untuk dikurangi.' );
		assert( (int) $retur['refund_cash_amount'] === 50000, 'Refund tunai harus 50000.' );
		assert( (int) $retur['cogs_amount'] === 40000, 'HPP retur 1 batang baik harus 40000 (avg cost).' );
		assert( $this->stock->get_balance( 1, 1 ) === 99.0, 'Stok harus kembali 99 setelah retur 1 batang baik.' );

		$j = $this->journal->findByRef( 'sale_return', $rid );
		assert( $j !== null, 'Retur harus membuat jurnal balik penjualan.' );
		$dr = $this->lineFor( $j, '4101' );
		$cr = $this->lineFor( $j, '1101' );
		assert( $dr !== null && (int) $dr['debit'] === 50000, 'Jurnal retur harus Dr Penjualan 4101 sebesar 50000.' );
		assert( $cr !== null && (int) $cr['credit'] === 50000, 'Jurnal retur harus Cr Kas 1101 sebesar 50000.' );
		assert( $this->lineFor( $j, '1103' ) === null, 'Jurnal retur atas penjualan lunas tidak boleh menyentuh Piutang 1103.' );

		$cogs = $this->journal->findByRef( 'sale_return_cogs', $rid );
		assert( $cogs !== null, 'Retur item baik harus membuat jurnal balik HPP.' );
		$dr_cogs = $this->lineFor( $cogs, '1104' );
		$cr_cogs = $this->lineFor( $cogs, '5101' );
		assert( $dr_cogs !== null && (int) $dr_cogs['debit'] === 40000, 'Jurnal balik HPP harus Dr Persediaan 1104 sebesar 40000.' );
		assert( $cr_cogs !== null && (int) $cr_cogs['credit'] === 40000, 'Jurnal balik HPP harus Cr HPP 5101 sebesar 40000.' );

		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'lunas', "Penjualan diretur sebagian harus tetap 'lunas'. Dapat: {$sale['status']}." );
		assert( (int) $sale['grand_total'] === 50000, 'Grand total penjualan harus disesuaikan jadi 50000.' );
		assert( (int) $sale['paid_amount'] === 50000, 'Paid amount penjualan lunas harus disesuaikan jadi 50000.' );
		echo "  [PASS] test_retur_sebagian_baik_stok_kembali_dan_jurnal\n";
	}

	/** 2) Kondisi rusak → stok TIDAK kembali, nilai tetap dibalik, HPP tidak dibalik. */
	private function test_retur_rusak_tidak_kembali_ke_stok(): void {
		$stock_before = $this->stock->get_balance( 1, 1 );
		$id = $this->sale_100k();
		$stock_after_sale = $this->stock->get_balance( 1, 1 );
		assert( $stock_after_sale === $stock_before - 2.0, 'Stok harus berkurang 2 setelah penjualan.' );
		$rid = $this->returns->create( $this->retur_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'rusak' ],
		] ) );
		$retur = $this->returns->find( $rid );
		assert( (int) $retur['total_amount'] === 50000, 'Nilai retur rusak tetap 50000.' );
		assert( (int) $retur['cogs_amount'] === 0, 'Item rusak tidak boleh membalik HPP (cogs_amount harus 0).' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_after_sale, 'Stok harus TETAP — barang rusak tidak kembali ke stok jual.' );
		$j = $this->journal->findByRef( 'sale_return', $rid );
		assert( $j !== null, 'Retur rusak tetap harus membuat jurnal balik penjualan.' );
		assert( $this->journal->findByRef( 'sale_return_cogs', $rid ) === null, 'Retur rusak TIDAK boleh membuat jurnal balik HPP.' );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['grand_total'] === 50000, 'Grand total harus disesuaikan jadi 50000 walau barang rusak.' );
		echo "  [PASS] test_retur_rusak_tidak_kembali_ke_stok\n";
	}

	/** 3) Penjualan lunas + refund tunai → Kas 1101 berkurang. */
	private function test_retur_lunas_refund_tunai_kas_berkurang(): void {
		$id = $this->sale_100k();
		assert( $this->svc->find( $id )['status'] === 'lunas', 'Penjualan harus lunas sebelum diretur.' );
		$rid = $this->returns->create( $this->retur_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
		], 'tunai' ) );
		$retur = $this->returns->find( $rid );
		assert( (int) $retur['refund_receivable_amount'] === 0, 'Penjualan lunas tidak punya piutang untuk dikurangi.' );
		assert( (int) $retur['refund_cash_amount'] === 50000, 'Refund tunai harus 50000.' );
		$j = $this->journal->findByRef( 'sale_return', $rid );
		$cr_kas = $this->lineFor( $j, '1101' );
		assert( $cr_kas !== null && (int) $cr_kas['credit'] === 50000, 'Jurnal refund tunai harus Cr Kas 1101 sebesar 50000.' );
		assert( $this->lineFor( $j, '1103' ) === null, 'Jurnal refund tunai atas penjualan lunas tidak boleh menyentuh Piutang 1103.' );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'lunas', "Penjualan diretur sebagian harus tetap 'lunas'. Dapat: {$sale['status']}." );
		assert( (int) $sale['grand_total'] === 50000 && (int) $sale['paid_amount'] === 50000, 'Grand total dan paid harus sama-sama disesuaikan jadi 50000.' );
		echo "  [PASS] test_retur_lunas_refund_tunai_kas_berkurang\n";
	}

	/** 4) Penjualan lunas + refund transfer → Bank 1102 berkurang. */
	private function test_retur_lunas_refund_transfer_bank(): void {
		$id = $this->sale_100k();
		$rid = $this->returns->create( $this->retur_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
		], 'transfer' ) );
		$j = $this->journal->findByRef( 'sale_return', $rid );
		$cr_bank = $this->lineFor( $j, '1102' );
		assert( $cr_bank !== null && (int) $cr_bank['credit'] === 50000, 'Jurnal refund transfer harus Cr Bank 1102 sebesar 50000.' );
		assert( $this->lineFor( $j, '1101' ) === null, 'Jurnal refund transfer tidak boleh menyentuh Kas 1101.' );
		echo "  [PASS] test_retur_lunas_refund_transfer_bank\n";
	}

	/** 5) Retur atas piutang kasbon ditolak — barang belum keluar. */
	private function test_retur_piutang_kasbon_tanpa_uang_keluar(): void {
		$stock_before = $this->stock->get_balance( 1, 1 );
		$id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$this->svc->publish( $id );
		$this->svc->addPayment( $id, [ 'method' => 'kasbon', 'amount' => 100000, 'created_by' => 1 ] );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'terbit' && (int) $sale['paid_amount'] === 0, 'Kasbon penuh harus tetap terbit dengan paid 0.' );
		assert( ! empty( $sale['stock_pending'] ), 'Kasbon tidak mengeluarkan stok (masih antrean kasir).' );
		// 0.17.91: retur atas barang yang belum keluar ditolak —
		// koreksinya void nota/invoice, bukan retur.
		$thrown = null;
		try {
			$this->returns->create( $this->retur_data( $id, [
				[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 2, 'condition' => 'baik' ],
			] ) );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'belum keluar stok' ), 'Retur atas piutang kasbon (barang belum keluar) harus ditolak.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_before, 'Stok harus tetap — tidak ada yang keluar/dikembalikan.' );
		$this->svc->void( $id, 'Kasbon batal', 1 );
		assert( $this->svc->find( $id )['status'] === 'batal', 'Void nota kasbon harus membatalkan penjualan.' );
		echo "  [PASS] test_retur_piutang_kasbon_tanpa_uang_keluar\n";
	}

	/** 6) Bayar sebagian tidak mengeluarkan stok; sesudah lunas retur tunai jalan. */
	private function test_retur_bayar_sebagian_campur_piutang_dan_refund(): void {
		$id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$this->svc->publish( $id );
		$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 60000, 'created_by' => 1 ] );
		assert( ! empty( $this->svc->find( $id )['stock_pending'] ), 'Bayar sebagian belum mengeluarkan stok.' );
		$thrown = null;
		try {
			$this->returns->create( $this->retur_data( $id, [
				[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
			], 'tunai' ) );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'Retur sebelum lunas (stok belum keluar) harus ditolak.' );
		// Lunasi sisa, barang keluar, retur 1 batang refund tunai penuh.
		$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 40000, 'created_by' => 1 ] );
		assert( $this->svc->find( $id )['status'] === 'lunas', 'Penjualan harus lunas sesudah sisa dibayar.' );
		$rid = $this->returns->create( $this->retur_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
		], 'tunai' ) );
		$retur = $this->returns->find( $rid );
		assert( (int) $retur['refund_receivable_amount'] === 0, 'Penjualan lunas tidak punya piutang untuk dikurangi.' );
		assert( (int) $retur['refund_cash_amount'] === 50000, 'Refund tunai harus 50000.' );
		$j = $this->journal->findByRef( 'sale_return', $rid );
		$cr_kas = $this->lineFor( $j, '1101' );
		assert( $cr_kas !== null && (int) $cr_kas['credit'] === 50000, 'Jurnal refund tunai harus Cr Kas 1101 sebesar 50000.' );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['grand_total'] === 50000 && (int) $sale['paid_amount'] === 50000, 'Grand total dan paid harus sama-sama 50000 setelah retur.' );
		assert( $sale['status'] === 'lunas', "Penjualan harus 'lunas' setelah retur. Dapat: {$sale['status']}." );
		echo "  [PASS] test_retur_bayar_sebagian_campur_piutang_dan_refund\n";
	}

	/** 7) Qty retur melebihi qty terjual ditolak tanpa sisa. */
	private function test_qty_melebihi_terjual_ditolak(): void {
		$id = $this->sale_100k();
		$stock_after_sale = $this->stock->get_balance( 1, 1 );
		$before_returns = $this->returns_count();
		$thrown = false;
		try {
			$this->returns->create( $this->retur_data( $id, [
				[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 3, 'condition' => 'baik' ],
			] ) );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Retur 3 batang atas penjualan 2 batang harus ditolak.' );
		assert( $this->returns_count() === $before_returns, 'Retur yang ditolak tidak boleh meninggalkan dokumen.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_after_sale, 'Retur yang ditolak tidak boleh mengubah stok.' );
		assert( (int) $this->svc->find( $id )['grand_total'] === 100000, 'Retur yang ditolak tidak boleh mengubah total penjualan.' );
		assert( Transaction::depth( $GLOBALS['wpdb'] ) === 0, 'Kedalaman transaksi harus kembali 0 setelah penolakan.' );
		echo "  [PASS] test_qty_melebihi_terjual_ditolak\n";
	}

	/** 8) Retur kedua kumulatif: 1 + 1 diterima (pas 2 terjual), retur ke-3 ditolak. */
	private function test_retur_kedua_kumulatif_ditolak(): void {
		$id = $this->sale_100k();
		$stock_after_sale = $this->stock->get_balance( 1, 1 );
		$item_id = $this->first_item_id( $id );
		$this->returns->create( $this->retur_data( $id, [
			[ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ],
		] ) );
		$this->returns->create( $this->retur_data( $id, [
			[ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ],
		] ) );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_after_sale + 2.0, 'Stok harus kembali penuh setelah retur 1 + 1.' );
		$thrown = false;
		try {
			$this->returns->create( $this->retur_data( $id, [
				[ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ],
			] ) );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Retur ketiga (kumulatif 3 atas terjual 2) harus ditolak.' );
		assert( $this->returns_count( $id ) === 2, 'Hanya 2 retur yang boleh tercatat untuk penjualan ini.' );
		echo "  [PASS] test_retur_kedua_kumulatif_ditolak\n";
	}

	/** 9) Retur penuh → status 'diretur', grand_total 0; void penjualan ditolak. */
	private function test_retur_penuh_status_diretur(): void {
		$id = $this->sale_100k();
		$stock_after_sale = $this->stock->get_balance( 1, 1 );
		$this->returns->create( $this->retur_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 2, 'condition' => 'baik' ],
		], 'tunai' ) );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'diretur', "Retur penuh harus membuat penjualan 'diretur'. Dapat: {$sale['status']}." );
		assert( (int) $sale['grand_total'] === 0 && (int) $sale['paid_amount'] === 0, 'Retur penuh harus membuat grand_total dan paid_amount 0.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_after_sale + 2.0, 'Stok harus kembali penuh setelah retur penuh.' );
		$thrown = false;
		try {
			$this->svc->void( $id, 'Batal saja', 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = str_contains( $e->getMessage(), 'diretur' );
		}
		assert( $thrown, 'Void penjualan yang sudah diretur penuh harus ditolak dengan pesan soal diretur.' );
		echo "  [PASS] test_retur_penuh_status_diretur\n";
	}

	/** 10) Retur atas penjualan batal dan draft ditolak. */
	private function test_retur_penjualan_batal_dan_draft_ditolak(): void {
		// Draft (belum terbit).
		$draft_id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$thrown = false;
		try {
			$this->returns->create( $this->retur_data( $draft_id, [
				[ 'sale_item_id' => $this->first_item_id( $draft_id ), 'qty' => 1, 'condition' => 'baik' ],
			] ) );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Retur atas draft harus ditolak.' );

		// Batal (terbit antrean kasir lalu di-void — penjualan
		// lunas tidak bisa di-void, koreksinya retur).
		$id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$this->svc->publish( $id );
		$this->svc->void( $id, 'Pelanggan batal', 1 );
		assert( $this->svc->find( $id )['status'] === 'batal', 'Penjualan harus batal setelah void.' );
		$thrown = false;
		try {
			$this->returns->create( $this->retur_data( $id, [
				[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
			] ) );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Retur atas penjualan batal harus ditolak.' );
		assert( $this->returns_count( $id ) === 0 && $this->returns_count( $draft_id ) === 0, 'Tidak boleh ada retur tercatat dari penolakan ini.' );
		echo "  [PASS] test_retur_penjualan_batal_dan_draft_ditolak\n";
	}

	/** 11) Void retur → stok, jurnal, dan penjualan asal pulih seperti semula. */
	private function test_void_retur_memulihkan_semua(): void {
		$id = $this->sale_100k();
		$stock_after_sale = $this->stock->get_balance( 1, 1 );
		$rid = $this->returns->create( $this->retur_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
		], 'tunai' ) );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_after_sale + 1.0, 'Stok harus bertambah 1 setelah retur.' );
		$this->returns->void( $rid, 'Retur salah catat', 1 );
		$retur = $this->returns->find( $rid );
		assert( $retur['status'] === 'batal', "Retur yang di-void harus 'batal'. Dapat: {$retur['status']}." );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_after_sale, 'Stok harus kembali seperti setelah penjualan, setelah void retur.' );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'lunas', "Penjualan asal harus kembali 'lunas'. Dapat: {$sale['status']}." );
		assert( (int) $sale['grand_total'] === 100000 && (int) $sale['paid_amount'] === 100000, 'Total dan paid penjualan asal harus pulih ke 100000.' );
		$orig_journal = $this->journal->findByRef( 'sale_return', $rid );
		assert( $orig_journal !== null && $this->journal->findReversalOf( (int) $orig_journal['id'] ) !== null, 'Jurnal retur harus punya jurnal pembalik setelah void.' );
		$orig_cogs = $this->journal->findByRef( 'sale_return_cogs', $rid );
		assert( $orig_cogs !== null && $this->journal->findReversalOf( (int) $orig_cogs['id'] ) !== null, 'Jurnal HPP retur harus punya jurnal pembalik setelah void.' );
		$thrown = false;
		try {
			$this->returns->void( $rid, 'Void kedua', 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Void retur yang sudah batal harus ditolak.' );
		echo "  [PASS] test_void_retur_memulihkan_semua\n";
	}

	/** 12) Kunci idempotensi sama → retur lama dikembalikan, tanpa duplikat. */
	private function test_idempotensi_kunci_sama(): void {
		$id = $this->sale_100k();
		$before_stock = $this->stock->get_balance( 1, 1 );
		$rid1 = $this->returns->create( $this->retur_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
		], 'tunai', 'RT-KEY-1' ) );
		$rid2 = $this->returns->create( $this->retur_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
		], 'tunai', 'RT-KEY-1' ) );
		assert( $rid1 === $rid2, 'Pengiriman ulang dengan kunci sama harus mengembalikan ID retur yang sama.' );
		assert( $this->returns_count( $id ) === 1, 'Hanya 1 retur yang boleh tercatat untuk kunci yang sama.' );
		assert( $this->stock->get_balance( 1, 1 ) === $before_stock + 1.0, 'Stok hanya boleh bertambah 1 batang (tanpa duplikat).' );
		echo "  [PASS] test_idempotensi_kunci_sama\n";
	}

	/** 13) Cetakan nota retur memuat nomor, kondisi, jumlah, dan tanda tangan. */
	private function test_cetak_nota_retur(): void {
		$id = $this->sale_100k();
		$rid = $this->returns->create( $this->retur_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'rusak' ],
		] ) );
		$retur    = $this->returns->find( $rid );
		$sale     = $this->svc->find( $id );
		$items    = $this->returns->getItems( $rid );
		$store    = [ 'store_name' => 'Sagara Baja', 'store_address' => 'Bekasi', 'store_phone' => '021-123' ];
		$customer = [ 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji', 'address' => 'Jl. Uji No. 1', 'phone' => '081200000001' ];
		$html = $this->print->render( $retur, $sale, $items, $store, $customer, 'Owner Sagara' );
		assert( str_contains( $html, 'NOTA RETUR' ), 'Cetakan harus berjudul NOTA RETUR.' );
		assert( str_contains( $html, $retur['doc_number'] ), 'Cetakan harus memuat nomor retur.' );
		assert( str_contains( $html, $sale['doc_number'] ), 'Cetakan harus memuat nomor penjualan asal.' );
		assert( str_contains( $html, 'Rusak' ), 'Cetakan harus memuat kondisi Rusak.' );
		assert( str_contains( $html, 'Rp 50.000' ), 'Cetakan harus memuat nilai retur Rp 50.000.' );
		// 0.17.91: penjualan lunas tunai — cetakan memuat refund
		// tunai, bukan pengurangan piutang.
		assert( str_contains( $html, 'Refund Tunai' ), 'Cetakan harus memuat rincian refund tunai.' );
		assert( str_contains( $html, 'Penerima' ) && str_contains( $html, 'Petugas' ), 'Cetakan harus memuat blok tanda tangan Penerima dan Petugas.' );
		assert( str_contains( $html, 'Owner Sagara' ), 'Cetakan harus memuat nama terang petugas.' );
		echo "  [PASS] test_cetak_nota_retur\n";
	}

	/** 14) Nilai retur proporsional terhadap diskon baris. */
	private function test_retur_nilai_proporsional_diskon_baris(): void {
		$id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 20000 ],
				[ 'product_id' => 2, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 70000, 'discount_amount' => 0 ],
			],
		] );
		$this->svc->publish( $id );
		$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 150000, 'created_by' => 1 ] );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['grand_total'] === 150000, 'Grand total harus 150000 (80000 + 70000).' );
		$items = $this->svc->getItems( $id );
		$rid = $this->returns->create( $this->retur_data( $id, [
			[ 'sale_item_id' => (int) $items[0]['id'], 'qty' => 1, 'condition' => 'baik' ],
		] ) );
		$retur = $this->returns->find( $rid );
		assert( (int) $retur['total_amount'] === 40000, 'Retur 1 dari 2 batang (line 80000) harus bernilai 40000, bukan 50000.' );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['grand_total'] === 110000, 'Grand total harus disesuaikan jadi 110000.' );
		echo "  [PASS] test_retur_nilai_proporsional_diskon_baris\n";
	}
}
