<?php
namespace SagaraBaja\Modules\Sales\Services;

use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * DeliveryNotePrintService
 *
 * Menghasilkan HTML surat jalan yang siap dicetak / disimpan ke PDF
 * via browser print. Tidak menggunakan library eksternal (Rp0
 * constraint) — pola yang sama dengan PdfInvoiceService.
 *
 * Struktur mengikuti contoh surat jalan lapangan asli (Aneka Baja
 * Padurenan + PT Star Prima Mandiri, diterima 1 Des 2026):
 *   kop toko → judul SURAT JALAN + nomor + tanggal/jam → blok
 *   DIANTAR KEPADA (penerima + alamat antar + telepon; fallback data
 *   pelanggan, sejak 0.16.1) → pelanggan (kode — nama, telepon,
 *   alamat) → kotak No. Kendaraan + driver →
 *   tabel barang (Nama & Ukuran | Jumlah + satuan) + total item →
 *   keterangan → tanda tangan Penerima / Driver / Hormat Kami
 *   (nama terang kasir penerbit).
 *
 * Kop logo: ditampilkan HANYA bila pengaturan 'store_logo' terisi
 * (URL gambar). Pengaturan kini punya field logo di halaman Pengaturan
 * dan default-nya logo bawaan toko (assets/images/logo.png).
 *
 * Output: string HTML UTF-8. Caller bertanggung jawab echo + exit.
 */
class DeliveryNotePrintService {

	/**
	 * Nama driver untuk kotak kendaraan surat jalan (0.17.8).
	 *
	 * driver_name di baris surat jalan adalah SNAPSHOT teks dari data
	 * karyawan (diisi DeliveryNoteService::resolveTransport dari
	 * $driver['name']) — snapshot itu sudah nama karyawan, jadi
	 * dipakai apa adanya dan tidak pernah diganti nama siapa pun
	 * yang sedang mencetak. Hanya bila snapshot kosong, nama
	 * diambil dari data karyawan lewat driver_employee_id:
	 * karyawan ditemukan → namanya; karyawan tidak ditemukan
	 * (dihapus) → label jabatan "Driver"; tanpa driver sama sekali
	 * (employee_id kosong) → null, sehingga kotak kendaraan tetap
	 * menampilkan "—" seperti sebelumnya.
	 *
	 * @param array $note Baris dari sb_delivery_notes.
	 * @param \wpdb|null $wpdb Koneksi database (null = $GLOBALS['wpdb']).
	 */
	public static function driverNameForNote( array $note, ?\wpdb $wpdb = null ): ?string {
		$snapshot = trim( (string) ( $note['driver_name'] ?? '' ) );
		if ( $snapshot !== '' ) {
			return $snapshot;
		}
		$employee_id = (int) ( $note['driver_employee_id'] ?? 0 );
		if ( $employee_id <= 0 ) {
			return null;
		}
		$db = $wpdb ?? ( $GLOBALS['wpdb'] ?? null );
		if ( $db !== null ) {
			$employee = ( new EmployeeRepository( $db ) )->find( $employee_id );
			if ( $employee !== null && trim( (string) ( $employee['name'] ?? '' ) ) !== '' ) {
				return (string) $employee['name'];
			}
		}
		return 'Driver';
	}

	/**
	 * Render HTML surat jalan.
	 *
	 * @param array $note    Baris dari sb_delivery_notes.
	 * @param array $sale    Baris dari sb_sales (dokumen asal).
	 * @param array $items   Baris dari sb_sale_items (dengan nama produk & satuan bila tersedia).
	 * @param array $store   Profil toko dari sb_settings.
	 * @param array|null $customer Baris dari sb_customers (null = umum).
	 * @param string|null $issuer_name Nama terang penerbit (untuk blok Hormat Kami).
	 * @param \wpdb|null $wpdb Koneksi database untuk nama driver (null = $GLOBALS['wpdb']).
	 */
	public function render( array $note, array $sale, array $items, array $store, ?array $customer = null, ?string $issuer_name = null, ?\wpdb $wpdb = null ): string {
		$doc_no = esc_html( $note['doc_number'] );
		$issued = strtotime( (string) ( $note['issued_at'] ?? $note['created_at'] ?? 'now' ) );
		$date   = esc_html( date( 'd/m/Y', $issued ) );
		$time   = esc_html( date( 'H:i:s', $issued ) );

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

		// ── Pelanggan ──────────────────────────────────────────────────────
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

		// ── Diantar Kepada (penerima di lokasi antar, 0.16.1) ─────────────
		// Blok UTAMA surat jalan: barang diterima oleh orang di alamat
		// ini, yang sering berbeda dari pembeli. Rantai fallback:
		// isian penerima pada surat jalan → data pelanggan → "Umum".
		$rcp_name  = trim( (string) ( $note['recipient_name'] ?? '' ) );
		$rcp_addr  = trim( (string) ( $note['recipient_address'] ?? '' ) );
		$rcp_phone = trim( (string) ( $note['recipient_phone'] ?? '' ) );
		if ( $rcp_name === '' && $customer ) {
			$rcp_name = trim( (string) ( $customer['name'] ?? '' ) );
		}
		if ( $rcp_addr === '' && $customer ) {
			$rcp_addr = trim( (string) ( $customer['address'] ?? '' ) );
		}
		if ( $rcp_phone === '' && $customer ) {
			$rcp_phone = trim( (string) ( $customer['phone'] ?? '' ) );
		}
		if ( $rcp_name === '' ) {
			$rcp_name = 'Umum';
		}
		$rcp_name_html  = esc_html( $rcp_name );
		$rcp_addr_html  = $rcp_addr !== '' ? "<p style='margin:2px 0'>" . nl2br( esc_html( $rcp_addr ) ) . '</p>' : '';
		$rcp_phone_html = $rcp_phone !== '' ? "<p style='margin:2px 0'>Telp: " . esc_html( $rcp_phone ) . '</p>' : '';
		$recipient_box  = "
<div style='border:2px solid #111;padding:10px 12px;margin-top:12px'>
  <p style='margin:0 0 4px;font-size:13px;letter-spacing:1px'><strong>DIANTAR KEPADA:</strong></p>
  <p style='margin:2px 0;font-size:14px'><strong>{$rcp_name_html}</strong></p>
  {$rcp_addr_html}
  {$rcp_phone_html}
</div>";

		// ── Kendaraan / Driver ─────────────────────────────────────────────
		// Nama driver dari driverNameForNote(): snapshot bila ada, bila
		// kosong nama karyawan lewat driver_employee_id, bila tidak ada
		// driver sama sekali null → tampil "—" (0.17.8).
		$vehicle = esc_html( $note['vehicle_no'] ?? '' );
		$driver_name = self::driverNameForNote( $note, $wpdb );
		$driver  = $driver_name !== null ? esc_html( $driver_name ) : '';
		$vehicle_line = trim( implode( ' — ', array_filter( [
			$vehicle !== '' ? 'No. Kendaraan: ' . $vehicle : '',
			$driver !== '' ? 'Driver: ' . $driver : '',
		] ) ) );
		if ( $vehicle_line === '' ) {
			// 0.17.61: supir ditulis tangan di kertas.
			$vehicle_line = 'No. Kendaraan: ________________ &nbsp;&nbsp; Supir: ________________ (tulis tangan)';
		}

		// ── Baris Barang ───────────────────────────────────────────────────
		$rows_html = '';
		$no = 1;
		$total_qty = 0.0;
		foreach ( $items as $item ) {
			$desc = esc_html( $item['product_name'] ?? "Produk #{$item['product_id']}" );

			// Ketebalan + warna kategori bila produk memilikinya (pola FKP).
			$thickness = $item['product_thickness_mm'] ?? $item['thickness_mm'] ?? null;
			if ( $thickness !== null && $thickness !== '' && is_numeric( $thickness ) && (float) $thickness > 0 ) {
				$mm    = number_format( (float) $thickness, 1, ',', '' );
				$desc .= ' — Grade ' . $mm . ' mm';
				$color = class_exists( \SagaraBaja\Modules\Inventory\Services\ThicknessColorService::class )
					? \SagaraBaja\Modules\Inventory\Services\ThicknessColorService::color_name( $thickness )
					: null;
				if ( $color ) {
					$desc .= ' (' . esc_html( ucfirst( $color ) ) . ')';
				}
			}

			// T5: penanda retur/pengganti pada cetak ulang qty bersih.
			if ( ! empty( $item['return_marker'] ) ) {
				$desc .= "<br><span style='color:#92400e;font-size:11px'>(" . esc_html( $item['return_marker'] ) . ')</span>';
			}
			$unit_name = esc_html( $item['unit_name'] ?? "Sat.#{$item['unit_id']}" );
			$qty_val   = (float) $item['qty'];
			$total_qty += $qty_val;
			$qty = MoneyFormat::qty( $qty_val );

			$rows_html .= "
			<tr>
				<td>{$no}</td>
				<td>{$desc}</td>
				<td style='text-align:right'>{$qty} {$unit_name}</td>
			</tr>";
			$no++;
		}
		$total_qty_fmt = MoneyFormat::qty( $total_qty );

		// ── Keterangan ─────────────────────────────────────────────────────
		$notes = trim( (string) ( $note['notes'] ?? '' ) );
		$notes_html = $notes !== ''
			? "<p style='margin-top:14px'><strong>Keterangan:</strong> " . esc_html( $notes ) . "</p>"
			: '';

		// ── Status void ────────────────────────────────────────────────────
		$void_html = '';
		if ( ( $note['status'] ?? 'issued' ) === 'void' ) {
			$void_html = "<p style='margin-top:10px;color:#b00'><strong>DIBATALKAN</strong> — " . esc_html( $note['void_reason'] ?? '' ) . "</p>";
		}

		// ── Tanda Tangan (3 pihak) ─────────────────────────────────────────
		$signer = $issuer_name !== null && trim( $issuer_name ) !== ''
			? esc_html( $issuer_name )
			: '____________________';
		// Blok tengah "Driver" (0.17.10, ganti "Gudang"): tidak ada jabatan
		// Gudang di Master Jabatan — driver jabatan nyata dan namanya
		// sudah dihitung untuk kotak kendaraan di atas.
		$driver_signer = $driver !== '' ? $driver : '____________________';
		// Blok "Penerima" (0.17.51): nama yang sama dengan kotak DIANTAR
		// KEPADA — isian penerima SJ, bila kosong nama pelanggan pemesan.
		// Tanpa nama nyata tetap garis kosong untuk diisi tangan.
		$recipient_raw = trim( (string) ( $note['recipient_name'] ?? '' ) );
		if ( $recipient_raw === '' && $customer ) {
			$recipient_raw = trim( (string) ( $customer['name'] ?? '' ) );
		}
		$recipient_signer = $recipient_raw !== '' ? esc_html( $recipient_raw ) : '____________________';
		$ttd_block = "
			<div style='display:flex;justify-content:space-between;margin-top:14px'>
				<div style='text-align:center;width:200px'>
					<p style='margin:0'>Penerima,</p>
					<div style='height:28px'></div>
					<p style='margin:0;border-top:1px solid #000'>( {$recipient_signer} )</p>
				</div>
				<div style='text-align:center;width:200px'>
					<p style='margin:0'>Driver,</p>
					<div style='height:28px'></div>
					<p style='margin:0;border-top:1px solid #000'>( {$driver_signer} )</p>
				</div>
				<div style='text-align:center;width:200px'>
					<p style='margin:0'>Hormat Kami,</p>
					<p style='margin:0'>{$store_name}</p>
					<div style='height:28px'></div>
					<p style='margin:0;border-top:1px solid #000'>( {$signer} )</p>
				</div>
			</div>";

		$sale_doc = esc_html( $sale['doc_number'] ?? '' );

		return "<!DOCTYPE html>
<html lang='id'>
<head>
<meta charset='UTF-8'>
<title>SURAT JALAN {$doc_no}</title>
<style>
  body { font-family: Arial, sans-serif; font-size: 10px; color: #111; margin: 12px; line-height: 1.25; }
  h1   { font-size: 15px; margin: 0; }
  h2   { font-size: 13px; margin: 0 0 4px; letter-spacing: 1px; }
  table { width: 100%; border-collapse: collapse; margin-top: 6px; }
  th, td { padding: 3px 5px; border: 1px solid #ccc; vertical-align: top; }
  th { background: #f4f4f4; }
  .vehicle-box { border: 1px solid #111; padding: 8px 12px; margin-top: 12px; font-weight: bold; }
  /* 0.18.5 dot matrix: continuous form 9,5x11 inci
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
    <h2>SURAT JALAN</h2>
    <p style='margin:2px 0'><strong>{$doc_no}</strong></p>
    <p style='margin:2px 0'>Tanggal: {$date}</p>
    <p style='margin:2px 0'>Jam: {$time}</p>
    <p style='margin:2px 0'>Dari penjualan: {$sale_doc}</p>
  </div>
</div>

<hr>
{$recipient_box}
<p style='margin:12px 0 2px'><strong>Pelanggan:</strong></p>
<p style='margin:2px 0'><strong>{$cust_label}</strong></p>
" . ( $cust_addr ? "<p style='margin:2px 0'>{$cust_addr}</p>" : '' ) .
( $cust_phone ? "<p style='margin:2px 0'>Telp: {$cust_phone}</p>" : '' ) . "

<div class='vehicle-box'>{$vehicle_line}</div>

<table>
  <thead>
    <tr>
      <th style='width:30px'>No</th>
      <th>Nama &amp; Ukuran Barang</th>
      <th style='width:160px'>Jumlah</th>
    </tr>
  </thead>
  <tbody>
    {$rows_html}
    <tr>
      <td colspan='2' style='text-align:right'><strong>Total Item</strong></td>
      <td style='text-align:right'><strong>{$total_qty_fmt}</strong></td>
    </tr>
  </tbody>
</table>

{$notes_html}
{$void_html}

{$ttd_block}
</body>
</html>";
	}
}
