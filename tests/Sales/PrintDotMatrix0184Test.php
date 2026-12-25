<?php
namespace SagaraBaja\Tests\Sales;

use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;

/**
 * 0.18.6 — cetak dot matrix: faktur/nota harus muat 1 lembar
 * continuous form setengah lembar 9,5x11 inci,
 * tidak melebar ke lembar berikutnya (foto cetakan user 25 Des).
 */
class PrintDotMatrix0184Test {
	public function run(): void {
		$sale = [
			'invoice_type'    => 'resmi',
			'doc_number'      => 'INV-RES/2026/00002',
			'sale_date'       => '2026-12-25',
			'subtotal'        => 230000,
			'discount_amount' => 0,
			'grand_total'     => 230000,
			'paid_amount'     => 230000,
			'status'          => 'lunas',
		];
		$items = [ [
			'product_id'   => 1,
			'product_name' => 'HOLLO HITAM 40X80 1,6 mm',
			'unit_id'      => 1,
			'unit_name'    => 'batang',
			'qty'          => 1,
			'unit_price'   => 230000,
			'discount_amount' => 0,
			'line_total'   => 230000,
		] ];
		$payments = [ [ 'method' => 'tunai', 'amount' => 230000, 'payment_date' => '2026-12-25 14:00:00' ] ];
		$store    = [ 'store_name' => 'Sagara Baja', 'store_address' => 'Bekasi', 'store_phone' => '' ];

		$faktur = ( new PdfInvoiceService() )->render( $sale, $items, $payments, $store );
		assert( str_contains( $faktur, '@page { size: 9.5in 11in;' ), 'Faktur harus @page continuous form 9,5x11 inci' );
		assert( str_contains( $faktur, 'font-size: 10px' ), 'Font faktur dipadatkan agar muat 1 lembar' );
		assert( ! str_contains( $faktur, 'height:60px' ), 'Blok tanda tangan tidak boleh setinggi layout A4 lama' );
		assert( ! str_contains( $faktur, 'margin: 30px' ), 'Margin body A4 lama harus hilang' );
		assert( str_contains( $faktur, 'Custom Size' ), 'Panduan custom size printer harus tampil di layar' );

		$sale['invoice_type'] = 'non_resmi';
		$nota = ( new PdfInvoiceService() )->render( $sale, $items, $payments, $store );
		assert( str_contains( $nota, '@page { size: 9.5in 11in;' ), 'Nota harus @page continuous form 9,5x11 inci' );

		foreach ( [ 'DeliveryNotePrintService', 'SaleReturnPrintService' ] as $svc ) {
			$src = file_get_contents( dirname( __DIR__, 2 ) . "/modules/sales/Services/{$svc}.php" );
			assert( str_contains( $src, '@page { size: 9.5in 11in;' ), "{$svc} harus @page dot matrix 1 lembar" );
		}
		echo "  [PASS] PrintDotMatrix0184Test\n";
	}
}
