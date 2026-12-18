<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Helpers\PaymentMethod;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;

/**
 * PaymentFlowSimpleTest — 0.17.41: alur pembayaran disederhanakan
 * sesuai keputusan user 14 Des 2026 (non-tunai cukup dicatat
 * metodenya, tanpa payment gateway; jangan membuat user bingung).
 * Label metode satu sumber (PaymentMethod) dipakai POS, daftar/
 * detail penjualan, dan cetakan; layar POS memakai 4 tombol metode
 * besar dengan nominal transfer/QRIS otomatis pas terkunci.
 */
class PaymentFlowSimpleTest {
	public function run(): void {
		// Label bahasa sehari-hari, konsisten di semua tempat.
		assert( PaymentMethod::label( 'tunai' ) === 'Tunai' );
		assert( PaymentMethod::label( 'transfer' ) === 'Transfer' );
		assert( PaymentMethod::label( 'qris' ) === 'QRIS' );
		assert( PaymentMethod::label( 'kasbon' ) === 'Kasbon / Tempo' );
		assert( PaymentMethod::label( 'aneh' ) === 'aneh', 'metode lama tak dikenal tampil apa adanya' );

		// Ringkasan untuk daftar penjualan & cetakan.
		assert( PaymentMethod::summary( [] ) === '—' );
		assert( PaymentMethod::summary( [ [ 'method' => 'qris' ] ] ) === 'QRIS' );
		assert(
			PaymentMethod::summary( [ [ 'method' => 'kasbon' ], [ 'method' => 'tunai' ], [ 'method' => 'tunai' ] ] )
				=== 'Kasbon / Tempo + Tunai',
			'pelunasan bertahap beda metode diringkas tanpa duplikat'
		);

		// Cetakan nota: cara bayar tercetak, kasbon dijelaskan
		// bukan uang masuk (sebelumnya hanya "KASBON Rp ...").
		$svc  = new PdfInvoiceService();
		$sale = [
			'invoice_type' => 'non_resmi', 'doc_number' => 'NTA-001',
			'sale_date' => '2026-12-14', 'status' => 'terbit',
			'subtotal' => 100000, 'discount_amount' => 0,
			'grand_total' => 100000, 'paid_amount' => 0,
		];
		$html = $svc->render(
			$sale,
			[ [ 'product_name' => 'Besi', 'unit_name' => 'Batang', 'qty' => 1, 'unit_price' => 100000, 'discount_amount' => 0, 'line_total' => 100000 ] ],
			[ [ 'method' => 'kasbon', 'amount' => 100000, 'payment_date' => '2026-12-14 10:00:00' ] ],
			[ 'store_name' => 'Sagara Baja' ],
			[ 'name' => 'Pelanggan Uji', 'address' => 'Jl. Uji' ]
		);
		assert( str_contains( $html, 'Cara Bayar' ), 'nota harus mencetak Cara Bayar' );
		assert( str_contains( $html, 'Kasbon / Tempo (janji bayar — belum uang masuk)' ), 'baris kasbon di nota harus dijelaskan' );

		// Layar POS: 4 tombol metode besar, bukan dropdown kecil;
		// nominal transfer/QRIS otomatis pas + terkunci; metode
		// kembali ke Tunai sesudah transaksi selesai.
		$pos = (string) file_get_contents( SB_PLUGIN_DIR . 'modules/sales/Frontend/PosFrontend.php' );
		foreach ( [ 'tunai', 'transfer', 'qris', 'kasbon' ] as $m ) {
			assert( str_contains( $pos, "setPaymentMethod('{$m}')" ), "tombol metode {$m} harus ada di POS" );
		}
		assert( ! str_contains( $pos, '<select id="pos-payment-method"' ), 'dropdown metode lama harus hilang' );
		assert( str_contains( $pos, 'inp.readOnly = true' ), 'nominal transfer/QRIS harus terkunci' );
		assert( str_contains( $pos, 'Sisa piutang (tempo)' ), 'kasbon menampilkan sisa piutang, bukan kembalian' );
		assert( str_contains( $pos, "setPaymentMethod('tunai');" ), 'metode reset ke Tunai sesudah transaksi' );

		// Daftar penjualan: kolom Cara Bayar; opsi kasbon di form
		// pelunasan tetap ada (jalur gerbang SJ) tapi dijelaskan.
		$fe = (string) file_get_contents( SB_PLUGIN_DIR . 'modules/sales/Frontend/SalesFrontend.php' );
		assert( str_contains( $fe, '<th>Cara Bayar</th>' ), 'daftar penjualan harus punya kolom Cara Bayar' );
		assert( str_contains( $fe, 'catat janji bayar saja (bukan uang masuk, sisa tidak berkurang)' ), 'opsi kasbon di form pelunasan harus dijelaskan bukan uang masuk' );
		echo "  [PASS] test_alur_pembayaran_sederhana\n";
	}
}
