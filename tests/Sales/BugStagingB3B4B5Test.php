<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * 0.17.48 — Bug uji menyeluruh staging 18 Des 2026 (B3, B4, B5).
 *
 * - B3: keranjang POS dibersihkan langsung saat transaksi berhasil
 *   (tidak menunggu OK dialog), nota dicetak otomatis sesudahnya.
 * - B4: bagian Void Penjualan selalu terlihat di detail penjualan;
 *   lunas dijelaskan koreksinya nota retur.
 * - B5: ringkasan tutup shift (kas seharusnya + selisih), selisih
 *   dijurnal Kas vs Beban Operasional, riwayat shift tersedia.
 */
class BugStagingB3B4B5Test {
	public function run(): void {
		$this->test_b3_reset_keranjang_langsung();
		echo "  [PASS] test_b3_reset_keranjang_langsung\n";
		$this->test_b3_dialog_ok_dan_cetak_nota();
		echo "  [PASS] test_b3_dialog_ok_dan_cetak_nota\n";
		$this->test_b4_bagian_void_selalu_terlihat();
		echo "  [PASS] test_b4_bagian_void_selalu_terlihat\n";
		$this->test_b5_selisih_kas_shift();
		echo "  [PASS] test_b5_selisih_kas_shift\n";
	}

	private function test_b3_reset_keranjang_langsung(): void {
		$pos = (string) file_get_contents( __DIR__ . '/../../modules/sales/Frontend/PosFrontend.php' );
		$reset_pos  = strpos( $pos, 'resetAfterSale();' );
		$dialog_pos = strpos( $pos, "title: 'Transaksi Berhasil Terbit'" );
		assert( $reset_pos !== false && $dialog_pos !== false, 'B3: reset + dialog sukses ada di alur sukses POS.' );
		assert( $reset_pos < $dialog_pos, 'B3: keranjang dibersihkan sebelum dialog, bukan menunggu OK.' );
		assert( ! str_contains( $pos, '}).then(resetAfterSale);' ), 'B3: reset tidak lagi menunggu OK dialog sukses.' );
	}

	/**
	 * B3 lanjutan (uji ulang staging 0.17.49): dialog sukses tidak
	 * tertutup OK/Enter dan nota tidak tampil. Akar: cetak otomatis
	 * print() iframe tersembunyi memanggil pratinjau cetak modal
	 * Chrome yang memblokir halaman. Perbaikan: tanpa iframe/print
	 * otomatis; tombol Cetak Nota di dialog membuka nota tab baru
	 * dari gestur pengguna; OK/Enter/Escape/klik latar selalu
	 * menutup (delegasi overlay); aset notify ber-?ver= anti cache.
	 */
	private function test_b3_dialog_ok_dan_cetak_nota(): void {
		$pos    = (string) file_get_contents( __DIR__ . '/../../modules/sales/Frontend/PosFrontend.php' );
		$notify = (string) file_get_contents( __DIR__ . '/../../assets/js/sb-notify.js' );

		assert( ! str_contains( $pos, 'receipt-frame' ), 'B3: iframe struk tersembunyi dihapus.' );
		assert( ! str_contains( $pos, 'printReceipt' ), 'B3: cetak otomatis iframe dihapus dari alur sukses.' );
		assert( ! str_contains( $pos, 'contentWindow.print' ), 'B3: tidak ada print() iframe yang memblokir halaman.' );
		assert( str_contains( $pos, 'printUrl:' ) && str_contains( $pos, 'action=sb_pos_print' ), 'B3: dialog sukses membawa URL nota untuk tombol Cetak Nota.' );
		assert( str_contains( $pos, "sb-notify.js?ver=' . SB_VERSION" ), 'B3: aset sb-notify ber-versi anti cache basi.' );

		assert( str_contains( $notify, 'sb-notify-print' ), 'B3: dialog punya tombol Cetak Nota.' );
		assert( str_contains( $notify, "window.open(printUrl, '_blank')" ), 'B3: Cetak Nota membuka nota tab baru dari gestur klik.' );
		assert( str_contains( $notify, "closest('.sb-notify-ok')" ), 'B3: OK menutup lewat delegasi overlay.' );
		assert( str_contains( $notify, "e.key === 'Enter'" ), 'B3: Enter menutup dialog.' );
		assert( str_contains( $notify, "overlay.style.display = 'none'" ), 'B3: tutup dialog menyembunyikan overlay secara eksplisit.' );
	}

	private function test_b4_bagian_void_selalu_terlihat(): void {
		$fe = (string) file_get_contents( __DIR__ . '/../../modules/sales/Frontend/SalesFrontend.php' );
		assert( str_contains( $fe, '<h3>Void Penjualan</h3>' ), 'B4: judul Void Penjualan tampil di detail.' );
		assert( str_contains( $fe, "sudah <strong>lunas</strong>, jadi tidak bisa di-void langsung" ), 'B4: penjualan lunas dijelaskan koreksinya nota retur.' );
		assert( str_contains( $fe, 'name="reason" required' ), 'B4: form void alasan wajib tetap ada untuk terbit.' );
	}

	private function test_b5_selisih_kas_shift(): void {
		global $wpdb;
		$wpdb->reset();
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
			'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm',
			'base_unit_id' => 1, 'cost_price' => 40000, 'status' => 'active',
		] );
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		$journal   = new JournalService( $wpdb, $numbering );
		$shifts    = new ShiftService( $wpdb );
		$svc       = new SaleService( $wpdb, $numbering, $stock, $journal, $shifts );
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/001', 1, 40000, 'Stok Awal Testing' );

		$shift_id = $shifts->open( 1, 1, 500000 );
		$svc->checkout( [
			'invoice_type' => 'non_resmi', 'sale_date' => date( 'Y-m-d' ),
			'warehouse_id' => 1, 'cashier_user_id' => 1, 'customer_id' => 1,
			'shift_id' => $shift_id, 'pos_checkout' => true,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
		], [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );

		// Kas seharusnya 600.000, fisik 599.000 → selisih kurang 1.000.
		$summary = $shifts->close( $shift_id, 599000, '', 1 );
		assert( $summary['expected_cash'] === 600000, 'B5: kas seharusnya Rp600.000. Dapat: ' . $summary['expected_cash'] . '.' );
		assert( $summary['difference'] === -1000, 'B5: selisih kurang Rp1.000. Dapat: ' . $summary['difference'] . '.' );

		$j = $journal->findByRef( 'shift_close', $shift_id );
		assert( $j !== null, 'B5: selisih kas dijurnal.' );
		$beban = $journal->getAccountByCode( '5103' );
		$kas   = $journal->getAccountByCode( '1101' );
		$beban_debit = 0;
		$kas_credit  = 0;
		foreach ( $j['lines'] as $line ) {
			if ( (int) $line['account_id'] === (int) $beban['id'] ) {
				$beban_debit += (int) $line['debit'];
			}
			if ( (int) $line['account_id'] === (int) $kas['id'] ) {
				$kas_credit += (int) $line['credit'];
			}
		}
		assert( $beban_debit === 1000 && $kas_credit === 1000, 'B5: jurnal Dr Beban Operasional / Cr Kas Rp1.000.' );

		$history = $shifts->history( 10 );
		assert( count( $history ) === 1 && $history[0]['summary']['difference'] === -1000, 'B5: riwayat shift memuat selisih.' );
	}
}
