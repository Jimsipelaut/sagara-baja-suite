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
 * asal + pelanggan → tabel barang diretur (nama, qty, satuan,
 * kondisi, jumlah) → untuk retur tukar: tabel barang PENGGANTI
 * (nama, qty, satuan, harga satuan, nilai) + label tukar yang
 * benar (uang tidak kembali, bukan Rp0 / bukan kurangi piutang,
 * T4) → total retur + rincian penyelesaian → keterangan → tanda
 * tangan Penerima / Petugas / Hormat Kami (nama toko).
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
	 * @param array|null $replacements Baris pengganti ter-enrich
	 *        (ReturnDocumentItems); null = dibaca dari
	 *        replacement_json retur ini (toleran format lama,
	 *        snapshot menang, fallback master bila $wpdb ada).
	 * @param \wpdb|null $wpdb Untuk fallback master pengganti.
	 */
	public function render( array $retur, array $sale, array $items, array $store, ?array $customer = null, ?string $issuer_name = null, ?array $replacements = null, ?\wpdb $wpdb = null ): string {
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
			$logo_html = "<img src='" . esc_html( $store_logo ) . "' alt='' style='max-height:28px;max-width:180px;object-fit:contain'><br>";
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

		// ── Rincian Penyelesaian (T4) ────────────────────────────────────
		$total_amount = (int) ( $retur['total_amount'] ?? 0 );
		$is_exchange  = ReturnDocumentItems::isExchange( $retur );
		$detail_html  = "<p style='margin:2px 0'><strong>" . esc_html( ReturnDocumentItems::settlementLabel( $retur ) ) . "</strong></p>";
		if ( $is_exchange ) {
			$detail_html .= "<p style='margin:2px 0'>Jenis retur: <strong>Tukar barang</strong> — barang pengganti di bawah senilai total barang yang diretur.</p>";
		}

		// ── Barang Pengganti (retur tukar, T4) ───────────────────────────
		$replacement_html = '';
		if ( $is_exchange ) {
			$repl_rows = $replacements !== null
				? ReturnDocumentItems::enrichReplacements( ReturnDocumentItems::parseReplacements( $replacements ), $wpdb ?? ( $GLOBALS['wpdb'] ?? null ) )
				: ReturnDocumentItems::replacementsForReturn( $retur, $wpdb ?? ( $GLOBALS['wpdb'] ?? null ) );
			$repl_body = '';
			$repl_total = 0;
			$repl_no = 1;
			foreach ( $repl_rows as $repl ) {
				$desc = esc_html( $repl['product_name'] ?? "Produk #{$repl['product_id']}" );
				$thickness = $repl['product_thickness_mm'] ?? null;
				if ( $thickness !== null && (float) $thickness > 0 ) {
					$desc .= ' — Tebal ' . number_format( (float) $thickness, 1, ',', '' ) . ' mm';
				}
				$unit_name = esc_html( $repl['unit_name'] ?? ( $repl['unit_id'] ? "Sat.#{$repl['unit_id']}" : '' ) );
				$repl_total += (int) $repl['line_total'];
				$repl_body .= "
			<tr>
				<td>{$repl_no}</td>
				<td>{$desc}</td>
				<td style='text-align:right'>" . MoneyFormat::qty( (float) $repl['qty'] ) . " {$unit_name}</td>
				<td style='text-align:right'>" . MoneyFormat::rupiah( (int) $repl['unit_price'] ) . "</td>
				<td style='text-align:right'>" . MoneyFormat::rupiah( (int) $repl['line_total'] ) . "</td>
			</tr>";
				$repl_no++;
			}
			if ( $repl_body === '' ) {
				$repl_body = "<tr><td colspan='5'>Data barang pengganti tidak terbaca dari dokumen retur — periksa retur ini di aplikasi.</td></tr>";
			}
			$replacement_html = "
<h3 style='margin:18px 0 0'>Barang Pengganti</h3>
<table>
  <thead>
    <tr>
      <th style='width:30px'>No</th>
      <th>Nama &amp; Ukuran Barang Pengganti</th>
      <th style='width:130px'>Jumlah</th>
      <th style='width:130px'>Harga Satuan</th>
      <th style='width:140px'>Nilai</th>
    </tr>
  </thead>
  <tbody>
    {$repl_body}
    <tr>
      <td colspan='4' style='text-align:right'><strong>Total Pengganti</strong></td>
      <td style='text-align:right'><strong>" . MoneyFormat::rupiah( $repl_total ) . "</strong></td>
    </tr>
  </tbody>
</table>";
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
			<div style='display:flex;justify-content:space-between;margin-top:14px'>
				<div style='text-align:center;width:200px'>
					<p style='margin:0'>Penerima,</p>
					<div style='height:28px'></div>
					<p style='margin:0;border-top:1px solid #000'>(____________________)</p>
				</div>
				<div style='text-align:center;width:200px'>
					<p style='margin:0'>Petugas,</p>
					<div style='height:28px'></div>
					<p style='margin:0;border-top:1px solid #000'>( {$signer} )</p>
				</div>
				<div style='text-align:center;width:200px'>
					<p style='margin:0'>Hormat Kami,</p>
					<p style='margin:0'>{$store_name}</p>
					<div style='height:28px'></div>
					<p style='margin:0;border-top:1px solid #000'>( {$signer} )</p>
				</div>
			</div>";

		$sale_doc = esc_html( $sale['doc_number'] ?? '' );
		$exchange_label_html = $is_exchange
			? "<p style='margin:2px 0'><strong>Tukar Barang (uang tidak kembali)</strong></p>"
			: '';

		return "<!DOCTYPE html>
<html lang='id'>
<head>
<meta charset='UTF-8'>
<title>NOTA RETUR {$doc_no}</title>
<style>
  body { font-family: Arial, sans-serif; font-size: 10px; color: #111; margin: 12px; line-height: 1.25; }
  h1   { font-size: 15px; margin: 0; }
  h2   { font-size: 13px; margin: 0 0 4px; letter-spacing: 1px; }
  table { width: 100%; border-collapse: collapse; margin-top: 6px; }
  th, td { padding: 3px 5px; border: 1px solid #ccc; vertical-align: top; }
  th { background: #f4f4f4; }
  /* 0.18.7 dot matrix: continuous form 9,5x11 inci
     (foto cetakan user 25 Des; Paper size browser hanya Letter/A4
     sehingga ukuran ini harus dideklarasikan lewat @page) — faktur/nota/SJ/retur harus
     muat 1 lembar, tidak melebar ke lembar berikutnya. */
  @page { size: 9.5in 11in; margin: 0.3in 0.4in; }
  @media print {
    body { margin: 0; }
    button, .sb-print-guide { display: none; }
    table, .stamp { page-break-inside: avoid; }
  }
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
    {$exchange_label_html}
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

{$replacement_html}

<div style='margin-top:12px'>{$detail_html}</div>

{$notes_html}
{$void_html}

{$ttd_block}
</body>
</html>";
	}
}
