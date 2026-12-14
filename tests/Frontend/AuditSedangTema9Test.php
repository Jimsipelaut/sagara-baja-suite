<?php
namespace SagaraBaja\Tests\Frontend;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Helpers\Decimal;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * AuditSedangTema9Test — SEDANG Tema 9 frontend audit menyeluruh
 * Naufal (0.17.37):
 * - innerHTML keranjang POS meng-escape nama/SKU/satuan produk
 *   (sink sejenis lain diperiksa: sb-sync menerima fragmen HTML
 *   server yang sudah ter-escape, sb-notify/sb-confirm memakai
 *   template statis + textContent);
 * - total layar POS dihitung integer berskala persis server
 *   (Decimal), tidak selisih Rp1;
 * - kas buka/tutup shift negatif ditolak server + UI.
 */
class AuditSedangTema9Test {

	public function run(): void {
		$this->test_keranjang_pos_escape_innerhtml();
		$this->test_total_layar_sama_server();
		$this->test_kas_shift_negatif_ditolak_server();
		$this->test_kas_shift_negatif_ditolak_ui();
	}

	private function posSource(): string {
		return (string) file_get_contents( __DIR__ . '/../../modules/sales/Frontend/PosFrontend.php' );
	}

	private function test_keranjang_pos_escape_innerhtml(): void {
		$source = $this->posSource();
		assert( str_contains( $source, 'function escapeHtml(value)' ), 'POS harus punya helper escapeHtml.' );
		foreach ( [ '${escapeHtml(item.name)}', '${escapeHtml(item.sku)}', '${escapeHtml(item.unit)}' ] as $escaped ) {
			assert( str_contains( $source, $escaped ), "Keranjang harus meng-escape {$escaped}." );
		}
		foreach ( [ '${item.name}', '${item.sku}', '${item.unit}' ] as $raw ) {
			assert( ! str_contains( $source, $raw ), "Interpolasi mentah {$raw} tidak boleh tersisa di innerHTML keranjang." );
		}
		// Sink sejenis: notify/confirm tidak menginterpolasi data
		// user ke innerHTML (template statis + textContent).
		foreach ( [ 'sb-notify.js', 'sb-confirm.js' ] as $file ) {
			$js = (string) file_get_contents( __DIR__ . '/../../assets/js/' . $file );
			assert( str_contains( $js, 'textContent' ), "{$file} harus memakai textContent untuk pesan." );
		}
		echo "  [PASS] test_keranjang_pos_escape_innerhtml\n";
	}

	private function test_total_layar_sama_server(): void {
		$source = $this->posSource();
		assert( str_contains( $source, 'Math.round(item.qty * 10000) * item.unit_price + 5000' ), 'Total baris layar harus berskala 4 desimal seperti Decimal server.' );
		assert( str_contains( $source, 'Math.round(pct * 10000) + 500000' ), 'Diskon khusus layar harus berskala seperti Decimal::percentOf.' );
		assert( ! str_contains( $source, '(i.qty * i.unit_price)' ), 'Subtotal float lama tidak boleh tersisa.' );
		assert( ! str_contains( $source, 'Math.round(subtotal * pct / 100)' ), 'Diskon khusus float lama tidak boleh tersisa.' );
		// Nilai acuan server untuk kasus tepi yang sama dengan
		// rumus JS di atas (diverifikasi node saat pengembangan:
		// 2,675x1000=2675, 1,005x10000=10050, 7,5% dari 999999=75000).
		assert( Decimal::qtyTimesMoney( '2.675', 1000 ) === 2675, 'Acuan server 2,675 x 1000 = 2675.' );
		assert( Decimal::qtyTimesMoney( '1.005', 10000 ) === 10050, 'Acuan server 1,005 x 10000 = 10050.' );
		assert( Decimal::percentOf( 999999, '7.5' ) === 75000, 'Acuan server 7,5% dari 999999 = 75000.' );
		echo "  [PASS] test_total_layar_sama_server\n";
	}

	private function test_kas_shift_negatif_ditolak_server(): void {
		global $wpdb;
		$wpdb = new \MockWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG-1', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$shifts = new ShiftService( $wpdb );

		try {
			$shifts->open( 7, 1, -50000 );
			assert( false, 'Kas buka negatif harus ditolak server.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( str_contains( $e->getMessage(), 'negatif' ), 'Pesan kas buka harus menyebut negatif.' );
		}
		$shift_id = $shifts->open( 7, 1, 100000 );
		assert( $shift_id > 0, 'Kas buka positif harus tetap bisa.' );
		try {
			$shifts->close( $shift_id, -1, '', 7 );
			assert( false, 'Kas tutup negatif harus ditolak server.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( str_contains( $e->getMessage(), 'negatif' ), 'Pesan kas tutup harus menyebut negatif.' );
		}
		// Nol tetap sah (menyerahkan semua ke brankas).
		$shifts->close( $shift_id, 0, '', 7 );
		echo "  [PASS] test_kas_shift_negatif_ditolak_server\n";
	}

	private function test_kas_shift_negatif_ditolak_ui(): void {
		$pos = $this->posSource();
		assert( str_contains( $pos, "parseRupiah(this.querySelector('[name=\"opening_cash\"]').value) < 0" ), 'Form buka shift POS harus menolak kas negatif di UI.' );
		assert( str_contains( $pos, "parseRupiah(this.querySelector('[name=\"closing_cash\"]').value) < 0" ), 'Form tutup shift POS harus menolak kas negatif di UI.' );
		$admin = (string) file_get_contents( __DIR__ . '/../../modules/sales/Admin/SalesAdmin.php' );
		assert( str_contains( $admin, 'parseRupiah(this.opening_cash.value) < 0' ), 'Form buka shift wp-admin harus menolak kas negatif di UI.' );
		assert( str_contains( $admin, 'parseRupiah(this.closing_cash.value) < 0' ), 'Form tutup shift wp-admin harus menolak kas negatif di UI.' );
		echo "  [PASS] test_kas_shift_negatif_ditolak_ui\n";
	}
}
