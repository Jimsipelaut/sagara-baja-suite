<?php
namespace SagaraBaja\Modules\Sales\Services;

use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Helpers\ActorName;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Helpers\PaymentMethod;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * PdfInvoiceService
 *
 * Menghasilkan HTML invoice yang siap dicetak atau disimpan ke PDF via browser print.
 * Tidak menggunakan library eksternal (Rp0 constraint).
 *
 * Menghasilkan dua template berbeda:
 *   - 'resmi'     : Faktur Penjualan (FKP) standar — kop toko, blok pembeli,
 *                   jatuh tempo +14 hari, status pembayaran, syarat pembayaran,
 *                   tanda tangan Hormat Kami dengan nama terang kasir.
 *                   Referensi: Format_Invoice_Faktur_Penjualan.md (1 Des 2026).
 *   - 'non_resmi' : nota/struk ringkas dengan nomor NTA-xxx.
 *
 * Output: string HTML UTF-8. Caller bertanggung jawab echo + wp_die() atau stream ke browser.
 */
class PdfInvoiceService {

	/**
	 * Render HTML invoice.
	 *
	 * @param array $sale      Baris dari sb_sales.
	 * @param array $items     Baris dari sb_sale_items (dengan nama produk & satuan bila tersedia).
	 * @param array $payments  Baris dari sb_payments.
	 * @param array $store     Profil toko dari sb_settings (nama, alamat, telepon).
	 * @param array|null $customer Baris dari sb_customers (null = umum / tanpa nama).
	 * @param string|null $cashier_name Nama terang kasir penerbit (untuk blok Hormat Kami
	 *                                  di faktur resmi; null = garis kosong).
	 * @param array $returns Retur 'selesai' penjualan ini lengkap
	 *        baris+pengganti (ReturnDocumentItems::returnsForSale).
	 *        Bila ada, cetak ulang menampilkan qty BERSIH sesudah
	 *        retur + penanda retur/pengganti dan baris yang
	 *        konsisten dengan subtotal (T6); kosong = cetakan asal.
	 * @return string HTML siap tampil.
	 */
	public function render( array $sale, array $items, array $payments, array $store, ?array $customer = null, ?string $cashier_name = null, array $returns = [] ): string {
		if ( $returns !== [] ) {
			[ $sale, $items ] = ReturnDocumentItems::netInvoice( $sale, $items, $returns );
		}
		if ( ( $sale['invoice_type'] ?? '' ) === 'resmi' ) {
			return $this->renderFakturPenjualan( $sale, $items, $payments, $store, $customer, $cashier_name );
		}
		return $this->renderNota( $sale, $items, $payments, $store, $customer, $cashier_name );
	}

	/**
	 * Jatuh tempo faktur resmi: tanggal jual + DUE_DAYS hari.
	 * Satu-satunya sumber angka tempo adalah ReceivablesAgingService::DUE_DAYS
	 * (14 hari, keputusan Owner 30 Nov 2026) agar invoice dan laporan piutang
	 * tidak pernah berbeda angka.
	 */
	public static function dueDate( string $sale_date ): string {
		return ( new \DateTimeImmutable( $sale_date, new \DateTimeZone( 'Asia/Jakarta' ) ) )
			->modify( '+' . ReceivablesAgingService::DUE_DAYS . ' days' )
			->format( 'Y-m-d' );
	}

	/**
	 * Status pembayaran yang diturunkan dari uang nyata yang sudah
	 * diterima vs grand_total (bukan dari kolom status dokumen).
	 *
	 * @param array $sale Baris dari sb_sales.
	 * @param array|null $payments Baris dari sb_payments (bila diisi,
	 *        uang nyata dihitung dari baris ini dengan mengabaikan
	 *        metode 'kasbon'; bila kosong, fallback ke paid_amount).
	 *        0.17.11 (S1): kasbon adalah janji bayar, bukan uang masuk —
	 *        dokumen kasbon penuh berlabel BELUM BAYAR dengan sisa penuh,
	 *        termasuk data lama yang paid_amount-nya sempat tercampur
	 *        kasbon. Dokumen total Rp0 berlabel LUNAS (konsisten dengan
	 *        publish() yang langsung melunaskan total 0).
	 * @return array{label:string, outstanding:int, paid:int}
	 */
	public static function paymentStatus( array $sale, ?array $payments = null ): array {
		$total = (int) ( $sale['grand_total'] ?? 0 );
		if ( $payments !== null && count( $payments ) > 0 ) {
			$paid = 0;
			foreach ( $payments as $p ) {
				if ( ( $p['method'] ?? '' ) !== 'kasbon' ) {
					$paid += (int) ( $p['amount'] ?? 0 );
				}
			}
		} else {
			$paid = (int) ( $sale['paid_amount'] ?? 0 );
		}
		$sisa = max( 0, $total - $paid );

		if ( $total === 0 ) {
			$label = 'LUNAS';
		} elseif ( $paid >= $total ) {
			$label = 'LUNAS';
		} elseif ( $paid > 0 ) {
			$label = 'BAYAR SEBAGIAN';
		} else {
			$label = 'BELUM BAYAR';
		}

		return [ 'label' => $label, 'outstanding' => $sisa, 'paid' => $paid ];
	}

	/**
	 * Nama kasir untuk tanda tangan cetakan (0.17.2, direvisi 0.17.8):
	 * kasir dari SHIFT yang aktif saat penjualan itu terjadi — bukan
	 * sembarang kasir, dan bukan siapa yang mencetak. Nama diambil
	 * dari karyawan yang TERTAUT ke akun kasir (via user_id); bila
	 * akun belum tertaut, tampil jabatannya saja ("Kasir") — bukan
	 * display_name WordPress. Sumber: sale.shift_id →
	 * ShiftService::find() → cashier_user_id → ActorName. Bila
	 * penjualan tidak punya shift (mis. dibuat manual dari
	 * wp-admin), jatuh ke sale.cashier_user_id; bila keduanya
	 * kosong, null (cetakan memakai garis kosong).
	 */
	public static function cashierNameForSale( array $sale, \wpdb $wpdb ): ?string {
		$cashier_label = ActorName::labelForRole( Roles::ROLE_CASHIER, 'Kasir' );
		$shift_id = (int) ( $sale['shift_id'] ?? 0 );
		if ( $shift_id > 0 ) {
			$shift = ( new ShiftService( $wpdb ) )->find( $shift_id );
			$cashier_id = (int) ( $shift['cashier_user_id'] ?? 0 );
			if ( $cashier_id > 0 ) {
				return ActorName::forUserId( $cashier_id, $cashier_label, $wpdb );
			}
		}
		$cashier_id = (int) ( $sale['cashier_user_id'] ?? 0 );
		if ( $cashier_id > 0 ) {
			return ActorName::forUserId( $cashier_id, $cashier_label, $wpdb );
		}
		return null;
	}

	/**
	 * Render Faktur Penjualan (invoice resmi) — REDESAIN 0.17.2
	 * (disetujui user 6 Des 2026): 5 blok tegas berurutan —
	 *   (1) kop toko + nomor FAKTUR PENJUALAN,
	 *   (2) "Ditagihkan Kepada" (nama + alamat pelanggan),
	 *   (3) tabel barang,
	 *   (4) ringkasan uang (subtotal, diskon, sudah dibayar, sisa)
	 *       + cap status LUNAS/BELUM LUNAS yang besar,
	 *   (5) tanda tangan kasir sesuai shift.
	 * Tanpa baris PPN (non-PKP, tax_amount selalu 0). Riwayat pembayaran
	 * per baris tidak lagi dicetak di faktur — angkanya sudah diringkas
	 * di blok (4) (Sudah Dibayar + Sisa); detail per pembayaran tetap
	 * terlihat di aplikasi.
	 */
	private function renderFakturPenjualan( array $sale, array $items, array $payments, array $store, ?array $customer, ?string $cashier_name ): string {
		$doc_no = esc_html( $sale['doc_number'] );
		$date   = esc_html( date( 'd/m/Y', strtotime( $sale['sale_date'] ) ) );
		$due    = esc_html( date( 'd/m/Y', strtotime( self::dueDate( (string) $sale['sale_date'] ) ) ) );

		$store_name    = esc_html( $store['store_name']    ?? 'Sagara Baja' );
		$store_tagline = esc_html( $store['store_tagline'] ?? '' );
		$store_address = esc_html( $store['store_address'] ?? '' );
		$store_phone   = esc_html( $store['store_phone']   ?? '' );
		$store_email   = esc_html( $store['store_email']   ?? '' );
		// Logo toko dari pengaturan 'store_logo' (default: logo bawaan).
		// Info rekening belum ada field-nya, jadi dilewati tanpa baris kosong.
		$store_logo = trim( (string) ( $store['store_logo'] ?? '' ) );

		$cust_name  = $customer ? esc_html( $customer['name'] ) : 'Umum';
		$cust_addr  = $customer ? esc_html( $customer['address'] ?? '' ) : '';
		$cust_phone = $customer ? esc_html( $customer['phone'] ?? '' ) : '';

		// ── Baris Barang ───────────────────────────────────────────────────
		$rows_html = '';
		$no = 1;
		foreach ( $items as $item ) {
			$desc = esc_html( $item['product_name'] ?? "Produk #{$item['product_id']}" );

			// Ketebalan + warna kategori bila produk memilikinya (Migration_007).
			$thickness = $item['product_thickness_mm'] ?? $item['thickness_mm'] ?? null;
			if ( $thickness !== null && $thickness !== '' && is_numeric( $thickness ) && (float) $thickness > 0 ) {
				$mm     = number_format( (float) $thickness, 1, ',', '' );
				$desc  .= ' — Grade ' . $mm . ' mm';
				$color  = class_exists( \SagaraBaja\Modules\Inventory\Services\ThicknessColorService::class )
					? \SagaraBaja\Modules\Inventory\Services\ThicknessColorService::color_name( $thickness )
					: null;
				if ( $color ) {
					$desc .= ' (' . esc_html( ucfirst( $color ) ) . ')';
				}
			}

			if ( ! empty( $item['return_marker'] ) ) {
				$desc .= "<br><span style='color:#92400e;font-size:11px'>(" . esc_html( $item['return_marker'] ) . ')</span>';
			}
			$unit_name = esc_html( $item['unit_name'] ?? "Sat.#{$item['unit_id']}" );
			$qty       = MoneyFormat::qty( (float) $item['qty'] );
			$price     = 'Rp ' . number_format( (int) $item['unit_price'], 0, ',', '.' );
			$total     = 'Rp ' . number_format( (int) $item['line_total'], 0, ',', '.' );

			$rows_html .= "
			<tr>
				<td>{$no}</td>
				<td>{$desc}</td>
				<td>{$qty} {$unit_name}</td>
				<td style='text-align:right'>{$price}</td>
				<td style='text-align:right'>{$total}</td>
			</tr>";
			$no++;
		}

		// ── Pembayaran (dipakai ringkasan blok 4; riwayat per baris tidak dicetak) ──
		// ── Angka Ringkasan + Cap Status (Blok 4) ────────────────────────
		// 0.17.11: status + "Sudah Dibayar" dihitung dari baris
		// pembayaran (kasbon diabaikan), bukan dari paid_amount mentah.
		$pay_status  = self::paymentStatus( $sale, $payments );
		// 0.17.41: cara bayar tercetak di faktur (sebelumnya tidak ada).
		$cara_bayar  = esc_html( PaymentMethod::summary( $payments ) );
		$status_lbl  = esc_html( $pay_status['label'] );
		// 0.17.94: subtotal kotor (header bersih + diskon baris) agar
		// selisih harga satuan vs subtotal terjelaskan di faktur.
		$line_disc_total = 0;
		foreach ( $items as $item ) {
			$line_disc_total += (int) ( $item['discount_amount'] ?? 0 );
		}
		$subtotal    = 'Rp ' . number_format( (int) $sale['subtotal'] + $line_disc_total, 0, ',', '.' );
		$grand_total = 'Rp ' . number_format( (int) $sale['grand_total'], 0, ',', '.' );
		$paid        = 'Rp ' . number_format( (int) $pay_status['paid'], 0, ',', '.' );
		$sisa        = 'Rp ' . number_format( $pay_status['outstanding'], 0, ',', '.' );

		$discount_row = '';
		if ( $line_disc_total > 0 ) {
			$discount_row .= "<tr><td class='label'>Diskon Barang</td><td style='text-align:right'>- Rp " . number_format( $line_disc_total, 0, ',', '.' ) . '</td></tr>';
		}
		if ( (int) ( $sale['discount_amount'] ?? 0 ) > 0 ) {
			$discount     = 'Rp ' . number_format( (int) $sale['discount_amount'], 0, ',', '.' );
			$special_note = '';
			if ( (int) ( $sale['special_discount_amount'] ?? 0 ) > 0 ) {
				$special_note = ' <span style="font-weight:normal;color:#475569">(termasuk diskon pelanggan mitra ' . 'Rp ' . number_format( (int) $sale['special_discount_amount'], 0, ',', '.' ) . ')</span>';
			}
			// T6: diskon barang DAN diskon dokumen sama-sama tampil
			// (dulu baris dokumen menimpa baris barang sehingga
			// subtotal tidak bisa ditelusur ke total).
			$discount_row .= "<tr><td class='label'>Diskon{$special_note}</td><td style='text-align:right'>- {$discount}</td></tr>";
		}

		// Cap status besar: hijau bila LUNAS, merah bila masih ada sisa.
		$stamp_color = $pay_status['outstanding'] <= 0 && (int) ( $sale['grand_total'] ?? 0 ) > 0 ? '#166534' : '#b91c1c';
		$stamp_html  = "<div class='stamp' style='border-color:{$stamp_color};color:{$stamp_color}'>{$status_lbl}</div>";

		// 0.17.11 Gel.4 (S9): penjualan batal harus TERLIHAT batal di
		// faktur — cap BATAL merah di samping cap status bayar, plus
		// alasannya bila tercatat. Cap status bayar tetap dari uang
		// nyata (kasbon diabaikan, Gel.1) dan tidak diubah.
		$void_stamp_html = '';
		if ( ( $sale['status'] ?? '' ) === 'draft' ) {
			$void_stamp_html = "<div class='stamp' style='border-color:#b45309;color:#b45309'>DRAF</div>"
				. "<p style='margin:4px 0;color:#b45309'><strong>Draf — belum diterbitkan, bukan dokumen sah.</strong></p>";
		}
		if ( ( $sale['status'] ?? '' ) === 'batal' ) {
			$void_stamp_html = "<div class='stamp' style='border-color:#b91c1c;color:#b91c1c'>BATAL</div>";
			$void_reason = trim( (string) ( $sale['void_reason'] ?? '' ) );
			if ( $void_reason !== '' ) {
				$void_stamp_html .= "<p style='margin:4px 0;color:#b91c1c'><strong>Dibatalkan:</strong> " . esc_html( $void_reason ) . '</p>';
			}
		}

		// ── Tanda Tangan ───────────────────────────────────────────────────
		$signer = $cashier_name !== null && trim( $cashier_name ) !== ''
			? esc_html( $cashier_name )
			: '____________________';
		// Blok "Penerima" (0.17.51): nama pelanggan yang pesan; penjualan
		// lama tanpa pelanggan tetap garis kosong untuk diisi tangan.
		$recipient_signer = $customer && trim( (string) ( $customer['name'] ?? '' ) ) !== ''
			? esc_html( trim( (string) $customer['name'] ) )
			: '____________________';
		$ttd_block = "
			<div style='display:flex;justify-content:space-between;margin-top:14px'>
				<div style='text-align:center;width:200px'>
					<p style='margin:0'>Penerima,</p>
					<div style='height:28px'></div>
					<p style='margin:0;border-top:1px solid #000'>( {$recipient_signer} )</p>
				</div>
				<div style='text-align:center;width:200px'>
					<p style='margin:0'>Hormat Kami,</p>
					<p style='margin:0'>{$store_name}</p>
					<div style='height:28px'></div>
					<p style='margin:0;border-top:1px solid #000'>( {$signer} )</p>
				</div>
			</div>";

		$tempo_days = ReceivablesAgingService::DUE_DAYS;

		return "<!DOCTYPE html>
<html lang='id'>
<head>
<meta charset='UTF-8'>
<title>FAKTUR PENJUALAN {$doc_no}</title>
<style>
  body { font-family: Arial, sans-serif; font-size: 10px; color: #111; margin: 12px; line-height: 1.25; }
  h1   { font-size: 15px; margin: 0; }
  h2   { font-size: 13px; margin: 0 0 4px; letter-spacing: 1px; }
  table { width: 100%; border-collapse: collapse; margin-top: 6px; }
  th, td { padding: 3px 5px; border: 1px solid #ccc; vertical-align: top; }
  th { background: #f4f4f4; }
  .summary td { border: none; }
  .label { font-weight: bold; }
  .stamp { display: inline-block; padding: 3px 12px; border: 3px double currentColor;
           border-radius: 6px; font-size: 16px; font-weight: bold; letter-spacing: 3px;
           margin: 6px 0 2px; }
  /* 0.18.4 dot matrix: continuous form 9,5x11 inci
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
<p class='sb-print-guide' style='margin:0 0 12px;color:#475569'>Konfigurasi cetak invoice — Printer: <strong>Epson LX-310</strong> · Kertas: <strong>Continuous Form 3 Ply NCR</strong> · Ukuran: <strong>9,5 × 11 inci</strong> (241,3 × 279,4 mm) · Metode cetak: <strong>Browser → Windows Driver</strong>. Bila Paper size hanya Letter/A4, buat Custom Size 9,5 x 11 inci di pengaturan printer/driver, pilih ukuran itu, skala 100%, margin None/Minimum. Ukuran kertas sudah dideklarasikan halaman ini agar muat 1 lembar continuous form.</p>

<!-- Blok 1: kop toko + nomor FAKTUR PENJUALAN -->
<div style='display:flex;justify-content:space-between;align-items:flex-start'>
  <div>
" . ( $store_logo ? "    <img src='" . esc_html( $store_logo ) . "' alt='' style='max-height:28px;max-width:180px;object-fit:contain;margin-bottom:8px'><br>\n" : '' ) .
"    <h1>{$store_name}</h1>
" . ( $store_tagline ? "    <p style='margin:4px 0'>{$store_tagline}</p>\n" : '' ) .
"    <p style='margin:4px 0'>{$store_address}</p>
" . ( $store_phone ? "    <p style='margin:4px 0'>Telp: {$store_phone}</p>\n" : '' ) .
( $store_email ? "    <p style='margin:4px 0'>Email: {$store_email}</p>\n" : '' ) .
"  </div>
  <div style='text-align:right'>
    <h2>FAKTUR PENJUALAN</h2>
    <p style='margin:2px 0'>Invoice Resmi</p>
    <p style='margin:2px 0'><strong>{$doc_no}</strong></p>
    <p style='margin:2px 0'>Tanggal: {$date}</p>
    <p style='margin:2px 0'>Jatuh Tempo: {$due}</p>
  </div>
</div>

<hr>
<!-- Blok 2: Ditagihkan Kepada -->
<p style='margin-bottom:2px'><strong>Ditagihkan Kepada:</strong></p>
<p style='margin:2px 0'><strong>{$cust_name}</strong></p>
" . ( $cust_addr ? "<p style='margin:2px 0'>{$cust_addr}</p>" : '' ) .
( $cust_phone ? "<p style='margin:2px 0'>Telp: {$cust_phone}</p>" : '' ) . "

<!-- Blok 3: tabel barang -->
<table>
  <thead>
    <tr>
      <th style='width:30px'>No</th>
      <th>Deskripsi Barang</th>
      <th>Jumlah</th>
      <th>Harga Satuan</th>
      <th>Subtotal</th>
    </tr>
  </thead>
  <tbody>
    {$rows_html}
  </tbody>
</table>

<!-- Blok 4: ringkasan uang + cap status -->
<div style='display:flex;justify-content:space-between;align-items:flex-start;margin-top:8px'>
  <div>{$stamp_html}{$void_stamp_html}</div>
  <table class='summary' style='width:300px;margin-left:auto'>
    <tr><td class='label'>Subtotal</td><td style='text-align:right'>{$subtotal}</td></tr>
    {$discount_row}
    <tr><td class='label' style='font-size:14px'>TOTAL</td><td style='text-align:right;font-size:14px'><strong>{$grand_total}</strong></td></tr>
    <tr><td class='label'>Cara Bayar</td><td style='text-align:right'>{$cara_bayar}</td></tr>
    <tr><td class='label'>Sudah Dibayar</td><td style='text-align:right'>{$paid}</td></tr>
    <tr><td class='label'>Sisa Tagihan</td><td style='text-align:right'><strong>{$sisa}</strong></td></tr>
  </table>
</div>

<p style='margin-top:8px'><strong>Syarat Pembayaran:</strong> Pembayaran paling lambat {$tempo_days} hari sejak tanggal faktur (jatuh tempo {$due}), tunai atau transfer sesuai kesepakatan.</p>

<!-- Blok 5: tanda tangan kasir sesuai shift -->
{$ttd_block}
</body>
</html>";
	}

	/**
	 * Render nota non-resmi (struk ringkas). Jalur ini tidak mengikuti
	 * 5 blok faktur resmi — hanya invoice resmi yang mengikuti format
	 * faktur. 0.17.2: nota ikut menampilkan nama kasir sesuai shift di
	 * blok tanda tangan (sebelumnya bloknya mati — hanya dirender bila
	 * resmi, yang tidak pernah terjadi di jalur nota).
	 */
	private function renderNota( array $sale, array $items, array $payments, array $store, ?array $customer = null, ?string $cashier_name = null ): string {
		$is_resmi = $sale['invoice_type'] === 'resmi';
		$title    = $is_resmi ? 'INVOICE' : 'NOTA';
		$doc_no   = esc_html( $sale['doc_number'] );
		$date     = esc_html( date( 'd/m/Y', strtotime( $sale['sale_date'] ) ) );

		$store_name    = esc_html( $store['store_name']    ?? 'Sagara Baja' );
		$store_address = esc_html( $store['store_address'] ?? '' );
		$store_phone   = esc_html( $store['store_phone']   ?? '' );
		$store_logo    = trim( (string) ( $store['store_logo'] ?? '' ) );

		$cust_name = $customer ? esc_html( $customer['name'] ) : 'Umum';
		$cust_addr = $customer ? esc_html( $customer['address'] ?? '' ) : '';

		// ── Baris Barang ───────────────────────────────────────────────────
		$rows_html = '';
		$no = 1;
		foreach ( $items as $item ) {
			$product_name = esc_html( $item['product_name'] ?? "Produk #{$item['product_id']}" );
			if ( ! empty( $item['return_marker'] ) ) {
				$product_name .= "<br><span style='color:#92400e;font-size:11px'>(" . esc_html( $item['return_marker'] ) . ')</span>';
			}
			$unit_name    = esc_html( $item['unit_name']    ?? "Sat.#{$item['unit_id']}" );
			$qty          = MoneyFormat::qty( (float) $item['qty'] );
			$price        = 'Rp ' . number_format( (int) $item['unit_price'], 0, ',', '.' );
			$disc         = (int) $item['discount_amount'];
			$total        = 'Rp ' . number_format( (int) $item['line_total'], 0, ',', '.' );

			$disc_cell = $disc > 0
				? 'Rp ' . number_format( $disc, 0, ',', '.' )
				: '-';

			$rows_html .= "
			<tr>
				<td>{$no}</td>
				<td>{$product_name}</td>
				<td>{$qty} {$unit_name}</td>
				<td style='text-align:right'>{$price}</td>
				<td style='text-align:right'>{$disc_cell}</td>
				<td style='text-align:right'>{$total}</td>
			</tr>";
			$no++;
		}

		// ── Pembayaran ─────────────────────────────────────────────────────
		$cara_bayar    = esc_html( PaymentMethod::summary( $payments ) );
		$payments_html = '';
		foreach ( $payments as $p ) {
			$pdate  = esc_html( date( 'd/m/Y H:i', strtotime( $p['payment_date'] ) ) );
			$method = esc_html( PaymentMethod::label( (string) $p['method'] ) )
				. ( $p['method'] === 'kasbon' ? ' (janji bayar — belum uang masuk)' : '' );
			$amt    = 'Rp ' . number_format( (int) $p['amount'], 0, ',', '.' );
			$payments_html .= "<tr><td>{$pdate}</td><td>{$method}</td><td style='text-align:right'>{$amt}</td></tr>";
		}

		// ── Angka Ringkasan ─────────────────────────────────────────────────
		// 0.17.94 (UAT 25 Des): subtotal header sudah BERSIH dari diskon
		// baris, discount_amount header hanya diskon dokumen — nota
		// lama mencetak "Diskon Dokumen - Rp0" walau ada diskon baris
		// Rp1.000. Tampilkan subtotal kotor + diskon baris + diskon
		// dokumen (hanya bila > 0) agar hitungannya terbaca benar.
		$line_disc_total = 0;
		foreach ( $items as $item ) {
			$line_disc_total += (int) ( $item['discount_amount'] ?? 0 );
		}
		$subtotal    = 'Rp ' . number_format( (int) $sale['subtotal'] + $line_disc_total, 0, ',', '.' );
		$discount    = 'Rp ' . number_format( (int) $sale['discount_amount'], 0, ',', '.' );
		$line_disc_row = $line_disc_total > 0
			? "<tr><td class='label'>Diskon Barang</td><td style='text-align:right'>- Rp " . number_format( $line_disc_total, 0, ',', '.' ) . '</td></tr>'
			: '';
		$doc_disc_row = (int) $sale['discount_amount'] > 0
			? "<tr><td class='label'>Diskon Dokumen</td><td style='text-align:right'>- {$discount}</td></tr>"
			: '';
		$grand_total = 'Rp ' . number_format( (int) $sale['grand_total'],     0, ',', '.' );
		// Audit sisa: label + angka nota konsisten dengan
		// invoice resmi — dari uang nyata (kasbon diabaikan),
		// bukan status mentah/paid_amount.
		$pay_status  = self::paymentStatus( $sale, $payments );
		$paid        = 'Rp ' . number_format( (int) $pay_status['paid'], 0, ',', '.' );
		$sisa        = 'Rp ' . number_format( (int) $pay_status['outstanding'], 0, ',', '.' );
		$status_lbl  = esc_html( $pay_status['label'] );
		// Cap BATAL/DRAF + alasan, sama seperti invoice resmi.
		$void_stamp_html = '';
		if ( ( $sale['status'] ?? '' ) === 'batal' ) {
			$void_stamp_html = "<div style='display:inline-block;padding:3px 12px;border:3px double #b91c1c;border-radius:6px;font-size:16px;font-weight:bold;letter-spacing:3px;color:#b91c1c;margin:6px 0 2px'>BATAL</div>";
			$void_reason = trim( (string) ( $sale['void_reason'] ?? '' ) );
			if ( $void_reason !== '' ) {
				$void_stamp_html .= "<p style='margin:4px 0;color:#b91c1c'><strong>Dibatalkan:</strong> " . esc_html( $void_reason ) . '</p>';
			}
		} elseif ( ( $sale['status'] ?? '' ) === 'draft' ) {
			$void_stamp_html = "<div style='display:inline-block;padding:3px 12px;border:3px double #b45309;border-radius:6px;font-size:16px;font-weight:bold;letter-spacing:3px;color:#b45309;margin:6px 0 2px'>DRAF</div>"
				. "<p style='margin:4px 0;color:#b45309'><strong>Draf — belum diterbitkan, bukan dokumen sah.</strong></p>";
		}

		// ── Blok Tanda Tangan (kasir sesuai shift; 0.17.2) ─────────────────
		$signer = $cashier_name !== null && trim( $cashier_name ) !== ''
			? esc_html( $cashier_name )
			: '____________________';
		// Blok "Penerima" (0.17.51): nama pelanggan yang pesan; penjualan
		// lama tanpa pelanggan tetap garis kosong untuk diisi tangan.
		$recipient_signer = $customer && trim( (string) ( $customer['name'] ?? '' ) ) !== ''
			? esc_html( trim( (string) $customer['name'] ) )
			: '____________________';
		$ttd_block = "
			<div style='display:flex;justify-content:space-between;margin-top:14px'>
				<div style='text-align:center;width:200px'>
					<p style='margin:0'>Penerima,</p>
					<div style='height:28px'></div>
					<p style='margin:0;border-top:1px solid #000'>( {$recipient_signer} )</p>
				</div>
				<div style='text-align:center;width:200px'>
					<p style='margin:0'>Hormat Kami,</p>
					<p style='margin:0'>{$store_name}</p>
					<div style='height:28px'></div>
					<p style='margin:0;border-top:1px solid #000'>( {$signer} )</p>
				</div>
			</div>";

		// ── Render HTML ─────────────────────────────────────────────────────
		return "<!DOCTYPE html>
<html lang='id'>
<head>
<meta charset='UTF-8'>
<title>{$title} {$doc_no}</title>
<style>
  body { font-family: Arial, sans-serif; font-size: 10px; color: #111; margin: 12px; line-height: 1.25; }
  h1   { font-size: 15px; margin: 0; }
  h2   { font-size: 13px; margin: 0 0 4px; }
  table { width: 100%; border-collapse: collapse; margin-top: 6px; }
  th, td { padding: 3px 5px; border: 1px solid #ccc; vertical-align: top; }
  th { background: #f4f4f4; }
  .summary td { border: none; }
  .label { font-weight: bold; }
  .badge { display: inline-block; padding: 2px 8px; border-radius: 4px;
           background: #e0f0e0; color: #165016; font-size: 11px; }
  /* 0.18.4 dot matrix: continuous form 9,5x11 inci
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
<p class='sb-print-guide' style='margin:0 0 12px;color:#475569'>Konfigurasi cetak invoice — Printer: <strong>Epson LX-310</strong> · Kertas: <strong>Continuous Form 3 Ply NCR</strong> · Ukuran: <strong>9,5 × 11 inci</strong> (241,3 × 279,4 mm) · Metode cetak: <strong>Browser → Windows Driver</strong>. Bila Paper size hanya Letter/A4, buat Custom Size 9,5 x 11 inci di pengaturan printer/driver, pilih ukuran itu, skala 100%, margin None/Minimum. Ukuran kertas sudah dideklarasikan halaman ini agar muat 1 lembar continuous form.</p>

<div style='display:flex;justify-content:space-between;align-items:flex-start'>
  <div>
" . ( $store_logo ? "    <img src='" . esc_html( $store_logo ) . "' alt='' style='max-height:28px;max-width:180px;object-fit:contain;margin-bottom:8px'><br>\n" : '' ) .
"    <h1>{$store_name}</h1>
    <p style='margin:4px 0'>{$store_address}</p>
    <p style='margin:4px 0'>Telp: {$store_phone}</p>
  </div>
  <div style='text-align:right'>
    <h2>{$title}</h2>
    <p style='margin:2px 0'><strong>{$doc_no}</strong></p>
    <p style='margin:2px 0'>Tanggal: {$date}</p>
    <span class='badge'>{$status_lbl}</span>
  </div>
</div>

<hr>
{$void_stamp_html}
<p><strong>Pelanggan:</strong> {$cust_name}</p>
" . ( $cust_addr ? "<p style='margin-top:-8px'>{$cust_addr}</p>" : '' ) . "

<table>
  <thead>
    <tr>
      <th style='width:30px'>No</th>
      <th>Nama Barang</th>
      <th>Qty</th>
      <th>Harga Satuan</th>
      <th>Diskon</th>
      <th>Total</th>
    </tr>
  </thead>
  <tbody>
    {$rows_html}
  </tbody>
</table>

<table class='summary' style='width:300px;margin-left:auto;margin-top:8px'>
  <tr><td class='label'>Subtotal</td><td style='text-align:right'>{$subtotal}</td></tr>
  {$line_disc_row}
  {$doc_disc_row}
  <tr><td class='label' style='font-size:14px'>Total</td><td style='text-align:right;font-size:14px'><strong>{$grand_total}</strong></td></tr>
  <tr><td class='label'>Cara Bayar</td><td style='text-align:right'>{$cara_bayar}</td></tr>
  <tr><td class='label'>Dibayar</td><td style='text-align:right'>{$paid}</td></tr>
  <tr><td class='label'>Sisa</td><td style='text-align:right'>{$sisa}</td></tr>
</table>

" . ( $payments_html ? "
<h3 style='margin-top:20px'>Riwayat Pembayaran</h3>
<table>
  <thead><tr><th>Tanggal</th><th>Cara Bayar</th><th>Jumlah</th></tr></thead>
  <tbody>{$payments_html}</tbody>
</table>" : '' ) . "

{$ttd_block}
</body>
</html>";
	}
}
