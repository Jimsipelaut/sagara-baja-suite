<?php
namespace SagaraBaja\Modules\Sales\Services;

use SagaraBaja\Core\Helpers\MoneyFormat;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * SaleReturnPrintService
 *
 * Cetakan sederhana nota retur / nota kredit (0.17.11 Gelombang 3,
 * S10). Pola yang sama dengan DeliveryNotePrintService: HTML siap
 * cetak / simpan ke PDF via browser print, tanpa library eksternal.
 *
 * Isi: kop toko → judul NOTA RETUR + nomor + tanggal → penjualan
 * asal + pelanggan → tabel barang (nama, qty, satuan, kondisi,
 * jumlah) → total retur + rincian pengembalian (kurangi piutang /
 * refund tunai/transfer) → keterangan → tanda tangan Penerima /
 * Petugas (nama terang pembuat retur) / Hormat Kami (nama toko).
 */
class SaleReturnPrintService {

	/**
	 * Nama terang petugas pembuat retur (snapshot created_by).
	 * Tidak ditemukan → null (cetakan menampilkan garis kosong).
	 */
	public static function issuerNameForReturn( array $retur, ?\wpdb $wpdb = null ): ?string {
		$user_id = (int) ( $retur['created_by'] ?? 0 );
		if ( $user_id <= 0 ) {
			return null;
		}
		if ( ! function_exists( 'get_userdata' ) ) {
			return null;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return null;
		}
		$name = trim( (string) ( $user->display_name ?? '' ) );
		return $name !== '' ? $name : null;
	}

	/**
	 * Render HTML nota retur.
	 *
	 * @param array $retur    Baris dari sb_sale_returns.
	 * @param array $sale     Baris dari sb_sales (dokumen asal).
	 * @param array $items    Baris dari sb_sale_return_items (dengan nama produk & satuan bila tersedia).
	 * @param array $store    Profil toko dari sb_settings.
	 * @param array|null $customer Baris dari sb_customers (null = umum).
	 * @param string|null $issuer_name Nama terang petugas pembuat retur.
	 */
	public function render( array $retur, array $sale, array $items, array $store, ?array $customer = null, ?string $issuer_name = null ): string {
		$doc_no = esc_html( $retur['doc_number'] );
		$date   = esc_html( date( 'd/m/Y', strtotime( (string) ( $retur['return_date'] ?? 'now' ) ) ) );

		$store_name    = esc_html( $store['store_name']    ?? 'Sagara Baja' );
		$store_tagline = esc_html( $store['store_tagline'] ?? '' );
		$store_address = esc_html( $store['store_address'] ?? '' );
		$store_phone   = esc_html( $store['store_phone']   ?? '' );
		$store_email   = esc_html( $store['store_email']   ?? '' );
		$store_logo    = trim( (string) ( $store['store_logo'] ?? '' ) );

		$logo_html = '';
		if ( $store_logo !== '' ) {
			$logo_html = "<img src='" . esc_html( $store_logo ) . "' alt='' style='max-height:60px;max-width:180px;object-fit:contain'><br>";
		}

		if ( $customer ) {
			$code       = trim( (string) ( $customer['code'] ?? '' ) );
			$cust_label = esc_html( $code !== '' ? $code . ' - ' . $customer['name'] : $customer['name'] );
			$cust_addr  = esc_html( $customer['address'] ?? '' );
			$cust_phone = esc_html( $customer['phone'] ?? '' );
		} else {
			$cust_label = 'Umum';
			$cust_addr  = '';
			$cust_phone = '';
		}

		// ── Baris Barang ─────────────────────────────────────────────────
		$rows_html = '';
		$no = 1;
		$total_qty = 0.0;
		foreach ( $items as $item ) {
			$desc = esc_html( $item['product_name'] ?? "Produk #{$item['product_id']}" );
			$thickness = $item['product_thickness_mm'] ?? $item['thickness_mm'] ?? null;
			if ( $thickness !== null && $thickness !== '' && is_numeric( $thickness ) && (float) $thickness > 0 ) {
				$desc .= ' — Tebal ' . number_format( (float) $thickness, 1, ',', '' ) . ' mm';
			}
			$unit_name = esc_html( $item['unit_name'] ?? "Sat.#{$item['unit_id']}" );
			$qty_val   = (float) $item['qty'];
			$total_qty += $qty_val;
			$qty       = MoneyFormat::qty( $qty_val );
			$condition = ( $item['condition'] ?? 'baik' ) === 'rusak' ? 'Rusak' : 'Baik';
			$amount    = MoneyFormat::rupiah( (int) ( $item['line_total'] ?? 0 ) );

			$rows_html .= "
			<tr>
				<td>{$no}</td>
				<td>{$desc}</td>
				<td style='text-align:right'>{$qty} {$unit_name}</td>
				<td>{$condition}</td>
				<td style='text-align:right'>{$amount}</td>
			</tr>";
			$no++;
		}
		$total_qty_fmt = MoneyFormat::qty( $total_qty );

		// ── Rincian Pengembalian ─────────────────────────────────────────
		$total_amount      = (int) ( $retur['total_amount'] ?? 0 );
		$refund_receivable = (int) ( $retur['refund_receivable_amount'] ?? 0 );
		$refund_cash       = (int) ( $retur['refund_cash_amount'] ?? 0 );
		$refund_method     = ( $retur['refund_method'] ?? 'tunai' ) === 'transfer' ? 'Transfer' : 'Tunai';
		$detail_html = '';
		if ( $refund_receivable > 0 ) {
			$detail_html .= "<p style='margin:2px 0'>Mengurangi piutang: <strong>" . MoneyFormat::rupiah( $refund_receivable ) . "</strong></p>";
		}
		if ( $refund_cash > 0 ) {
			$detail_html .= "<p style='margin:2px 0'>Refund {$refund_method}: <strong>" . MoneyFormat::rupiah( $refund_cash ) . "</strong></p>";
		}
		if ( $detail_html === '' ) {
			$detail_html = "<p style='margin:2px 0'>Tidak ada pengembalian uang — nilai retur Rp 0.</p>";
		}

		// ── Keterangan ───────────────────────────────────────────────────
		$reason = trim( (string) ( $retur['reason'] ?? '' ) );
		$notes  = trim( (string) ( $retur['notes'] ?? '' ) );
		$notes_html = '';
		if ( $reason !== '' || $notes !== '' ) {
			$notes_html = "<p style='margin-top:14px'><strong>Keterangan:</strong> " . esc_html( trim( $reason . ( $notes !== '' ? ' — ' . $notes : '' ) ) ) . "</p>";
		}

		// ── Status batal ─────────────────────────────────────────────────
		$void_html = '';
		if ( ( $retur['status'] ?? 'selesai' ) === 'batal' ) {
			$void_html = "<p style='margin-top:10px;color:#b00'><strong>DIBATALKAN</strong> — " . esc_html( $retur['void_reason'] ?? '' ) . "</p>";
		}

		// ── Tanda Tangan ─────────────────────────────────────────────────
		$signer = $issuer_name !== null && trim( $issuer_name ) !== ''
			? esc_html( $issuer_name )
			: '____________________';
		$ttd_block = "
			<div style='display:flex;justify-content:space-between;margin-top:40px'>
				<div style='text-align:center;width:200px'>
					<p style='margin:0'>Penerima,</p>
					<div style='height:60px'></div>
					<p style='margin:0;border-top:1px solid #000'>(____________________)</p>
				</div>
				<div style='text-align:center;width:200px'>
					<p style='margin:0'>Petugas,</p>
					<div style='height:60px'></div>
					<p style='margin:0;border-top:1px solid #000'>( {$signer} )</p>
				</div>
				<div style='text-align:center;width:200px'>
					<p style='margin:0'>Hormat Kami,</p>
					<p style='margin:0'>{$store_name}</p>
					<div style='height:60px'></div>
					<p style='margin:0;border-top:1px solid #000'>( {$signer} )</p>
				</div>
			</div>";

		$sale_doc = esc_html( $sale['doc_number'] ?? '' );

		return "<!DOCTYPE html>
<html lang='id'>
<head>
<meta charset='UTF-8'>
<title>NOTA RETUR {$doc_no}</title>
<style>
  body { font-family: Arial, sans-serif; font-size: 12px; color: #111; margin: 30px; }
  h1   { font-size: 20px; margin: 0; }
  h2   { font-size: 16px; margin: 0 0 4px; letter-spacing: 1px; }
  table { width: 100%; border-collapse: collapse; margin-top: 12px; }
  th, td { padding: 6px 8px; border: 1px solid #ccc; vertical-align: top; }
  th { background: #f4f4f4; }
  @media print { body { margin: 10px; } button { display: none; } }
</style>
</head>
<body>
<button onclick='window.print()' style='margin-bottom:12px;padding:6px 16px;cursor:pointer'>🖨 Cetak</button>

<div style='display:flex;justify-content:space-between;align-items:flex-start'>
  <div>
    {$logo_html}
    <h1>{$store_name}</h1>
" . ( $store_tagline ? "    <p style='margin:4px 0'>{$store_tagline}</p>\n" : '' ) .
"    <p style='margin:4px 0'>{$store_address}</p>
" . ( $store_phone ? "    <p style='margin:4px 0'>Telp: {$store_phone}</p>\n" : '' ) .
( $store_email ? "    <p style='margin:4px 0'>Email: {$store_email}</p>\n" : '' ) .
"  </div>
  <div style='text-align:right'>
    <h2>NOTA RETUR</h2>
    <p style='margin:2px 0'><strong>{$doc_no}</strong></p>
    <p style='margin:2px 0'>Tanggal: {$date}</p>
    <p style='margin:2px 0'>Dari penjualan: {$sale_doc}</p>
  </div>
</div>

<hr>
<p style='margin:12px 0 2px'><strong>Pelanggan:</strong></p>
<p style='margin:2px 0'><strong>{$cust_label}</strong></p>
" . ( $cust_addr ? "<p style='margin:2px 0'>{$cust_addr}</p>" : '' ) .
( $cust_phone ? "<p style='margin:2px 0'>Telp: {$cust_phone}</p>" : '' ) . "

<table>
  <thead>
    <tr>
      <th style='width:30px'>No</th>
      <th>Nama &amp; Ukuran Barang</th>
      <th style='width:130px'>Jumlah</th>
      <th style='width:80px'>Kondisi</th>
      <th style='width:140px'>Nilai</th>
    </tr>
  </thead>
  <tbody>
    {$rows_html}
    <tr>
      <td colspan='2' style='text-align:right'><strong>Total Item</strong></td>
      <td style='text-align:right'><strong>{$total_qty_fmt}</strong></td>
      <td></td>
      <td style='text-align:right'><strong>" . MoneyFormat::rupiah( $total_amount ) . "</strong></td>
    </tr>
  </tbody>
</table>

<div style='margin-top:12px'>{$detail_html}</div>

{$notes_html}
{$void_html}

{$ttd_block}
</body>
</html>";
	}
}
