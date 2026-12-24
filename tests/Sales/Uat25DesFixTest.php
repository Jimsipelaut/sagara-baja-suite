<?php
namespace SagaraBaja\Tests\Sales;

use SagaraBaja\Core\Helpers\SbTime;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;

/**
 * 0.17.94 — perbaikan 5 bug UAT staging 25 Des 2026:
 * 2) angka modal tidak bocor ke Marketing lewat pesan error,
 * 3) stok tersedia vs fisik konsisten (pesan + badge POS),
 * 4) nota/faktur menampilkan diskon baris, bukan "Diskon Rp0",
 * 5) tanggal dokumen memakai zona toko (SbTime), bukan date() UTC.
 * Bug 1 (/dashboard/ langsung) diuji di FrontendAssets/AppCanvas.
 */
class Uat25DesFixTest {
	public function run(): void {
		$this->test_nota_diskon_baris();
		$this->test_faktur_diskon_baris();
		$this->test_sumber_tanggal_dan_modal();
		echo "  [PASS] Uat25DesFixTest\n";
	}

	private function sale( string $type ): array {
		return [
			'invoice_type'    => $type,
			'doc_number'      => 'NOT-NR/2026/00004',
			'sale_date'       => '2026-12-25',
			'subtotal'        => 14000, // bersih sesudah diskon baris
			'discount_amount' => 0,
			'grand_total'     => 14000,
			'paid_amount'     => 14000,
			'status'          => 'lunas',
		];
	}

	private function items(): array {
		return [ [
			'product_id'      => 1,
			'product_name'    => 'DUMMY-UAT-01',
			'unit_id'         => 1,
			'unit_name'       => 'pcs',
			'qty'             => 1,
			'unit_price'      => 15000,
			'discount_amount' => 1000,
			'line_total'      => 14000,
		] ];
	}

	private function test_nota_diskon_baris(): void {
		$html = ( new PdfInvoiceService() )->render(
			$this->sale( 'non_resmi' ),
			$this->items(),
			[ [ 'payment_date' => '2026-12-25 01:50:00', 'method' => 'tunai', 'amount' => 14000 ] ],
			[ 'store_name' => 'Sagara Baja' ],
			[ 'name' => 'Pelanggan UAT', 'address' => '' ],
			'Kasir'
		);
		assert( str_contains( $html, 'Diskon Barang' ), 'Nota menampilkan baris Diskon Barang.' );
		assert( str_contains( $html, 'Rp 15.000' ), 'Nota subtotal kotor Rp15.000.' );
		assert( str_contains( $html, '- Rp 1.000' ), 'Nota diskon baris -Rp1.000.' );
		assert( ! str_contains( $html, 'Diskon Dokumen' ), 'Nota tanpa baris Diskon Dokumen Rp0.' );
	}

	private function test_faktur_diskon_baris(): void {
		$html = ( new PdfInvoiceService() )->render(
			$this->sale( 'resmi' ),
			$this->items(),
			[ [ 'payment_date' => '2026-12-25 01:50:00', 'method' => 'tunai', 'amount' => 14000 ] ],
			[ 'store_name' => 'Sagara Baja' ],
			[ 'name' => 'Pelanggan UAT', 'address' => '', 'phone' => '' ],
			'Kasir'
		);
		assert( str_contains( $html, 'Diskon Barang' ), 'Faktur menampilkan baris Diskon Barang.' );
		assert( str_contains( $html, '- Rp 1.000' ), 'Faktur diskon baris -Rp1.000.' );
	}

	private function test_sumber_tanggal_dan_modal(): void {
		$root = __DIR__ . '/../..';
		$pos  = (string) file_get_contents( $root . '/modules/sales/Frontend/PosFrontend.php' );
		assert( str_contains( $pos, "'sale_date'       => SbTime::today()" ), 'POS sale_date memakai SbTime::today().' );
		assert( ! str_contains( $pos, "'sale_date'       => date(" ), 'POS tidak lagi date() UTC untuk sale_date.' );
		assert( str_contains( $pos, 'Tersedia:' ) && str_contains( $pos, 'reserved_qty' ), 'Badge POS menampilkan stok tersedia.' );

		$svc = (string) file_get_contents( $root . '/modules/sales/Services/SaleService.php' );
		assert( str_contains( $svc, 'Capabilities::MANAGE_COST_PRICE' ), 'Pesan modal digerbangi sb_manage_cost_price.' );
		assert( str_contains( $svc, 'ter-reservasi antrean kasir' ), 'Pesan stok menyebut reservasi antrean.' );

		// SbTime sendiri: zona toko Asia/Jakarta, bukan UTC server.
		assert( SbTime::timezone()->getName() === 'Asia/Jakarta', 'SbTime zona Asia/Jakarta.' );
	}
}
