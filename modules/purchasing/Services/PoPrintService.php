<?php
namespace SagaraBaja\Modules\Purchasing\Services;

use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Helpers\ActorName;
use SagaraBaja\Core\Helpers\MoneyFormat;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * PoPrintService
 *
 * Menghasilkan HTML Purchase Order yang siap dicetak / disimpan ke PDF
 * via browser print. Tidak menggunakan library eksternal (Rp0
 * constraint) — pola yang sama dengan PdfInvoiceService.
 *
 * Sebelum 0.17.2 PO tidak punya jalur cetak sama sekali. Cetakan ini
 * dibuat untuk Fase B butir 4 (tanda tangan mengikuti konteks).
 *
 * 0.17.3 — blok Marketing kini terisi dari data (keputusan user 6 Des
 * 2026: peran baru sb_marketing). Aturan nama blok Marketing
 * (PoPrintService::marketingNameForPo, diputuskan 6 Des 2026):
 *   (1) penyetuju PO bila ia pemegang peran sb_marketing, lalu
 *       pembuat PO bila ia pemegang peran itu — persetujuan didahulukan
 *       karena penyetujulah yang mengesahkan pesanan ini; keduanya
 *       dibaca dari kolom approved_by / created_by (Migration_021);
 *   (2) bila bukan keduanya, user sb_marketing yang ditunjuk — yakni
 *       pemegang peran itu dengan ID terkecil (paling dulu dibuat;
 *       bila toko hanya punya satu orang Marketing, dialah orangnya);
 *   (3) bila belum ada user Marketing sama sekali, null — cetakan
 *       memakai garis kosong seperti sebelum 0.17.3; nama TIDAK pernah
 *       dikarang.
 * Batas jujur: persetujuan PO lama (sebelum 0.17.3) tidak tercatat di
 * kolom approved_by (nilainya 0), jadi kasus (1) untuk PO lama hanya
 * bisa jatuh ke pembuat (bila tercatat) atau ke aturan (2).
 *
 * 0.17.8 — nama yang tampil BUKAN lagi display_name WordPress, melainkan
 * nama pelaku transaksi (lihat ActorName): nama karyawan yang tertaut
 * ke akun pelaku (via user_id) bila ada, bila belum tertaut tampil
 * jabatan pelakunya saja ("Marketing"). Urutan aturan (1)(2)(3) TIDAK
 * berubah; yang berubah hanya dari mana namanya diambil. Nama yang
 * tercetak adalah nama pelaku saat transaksi dilakukan (disimpan di
 * kolom approved_by / created_by), bukan siapa yang mencetak.
 *
 * Struktur: kop toko → judul PURCHASE ORDER + nomor + tanggal/status →
 * blok Supplier → tabel barang → ringkasan uang → tanda tangan
 * (Dibuat Oleh / Marketing / Supplier).
 *
 * Output: string HTML UTF-8. Caller bertanggung jawab echo + exit.
 */
class PoPrintService {

	/**
	 * Nama Marketing untuk blok tanda tangan cetakan PO.
	 *
	 * Pola yang sama dengan PdfInvoiceService::cashierNameForSale():
	 * resolver murni atas baris PO + pengguna WordPress, null bila
	 * tidak ada nama yang bisa dipakai. Aturan (0.17.3, lihat docblock
	 * kelas): penyetuju Marketing → pembuat Marketing → user
	 * sb_marketing pertama (ID terkecil) → null (garis kosong).
	 *
	 * 0.17.8 — nama diselesaikan lewat ActorName: nama karyawan yang
	 * tertaut ke akun pelaku (via user_id) bila ada; bila akun pelaku
	 * belum tertaut ke data karyawan, tampil label jabatannya
	 * ("Marketing"), BUKAN display_name WordPress. Urutan aturan
	 * (1)(2)(3) tidak berubah; null hanya bila tidak ada user
	 * Marketing sama sekali.
	 *
	 * @param array $po Baris dari sb_purchase_orders.
	 * @param \wpdb|null $wpdb Koneksi database (null = $GLOBALS['wpdb']).
	 * @return string|null Nama karyawan tertaut / "Marketing", atau null.
	 */
	public static function marketingNameForPo( array $po, ?\wpdb $wpdb = null ): ?string {
		$definitions = Roles::get_role_definitions();
		$marketing_label = (string) ( $definitions[ Roles::ROLE_MARKETING ]['label'] ?? 'Marketing' );

		// (1) Penyetuju, lalu pembuat — hanya bila pemegang sb_marketing.
		foreach ( [ (int) ( $po['approved_by'] ?? 0 ), (int) ( $po['created_by'] ?? 0 ) ] as $user_id ) {
			if ( $user_id <= 0 ) {
				continue;
			}
			$user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : false;
			if ( $user && self::user_has_role( $user, Roles::ROLE_MARKETING ) ) {
				$resolved = ActorName::forUserId( $user_id, $marketing_label, $wpdb );
				if ( $resolved !== null && trim( $resolved ) !== '' ) {
					return $resolved;
				}
			}
		}

		// (2) User sb_marketing yang ditunjuk: ID terkecil.
		if ( function_exists( 'get_users' ) ) {
			$users = get_users( [
				'role'    => Roles::ROLE_MARKETING,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'number'  => 1,
			] );
			if ( is_array( $users ) && $users !== [] ) {
				$first = $users[0];
				if ( is_object( $first ) && (int) ( $first->ID ?? 0 ) > 0 ) {
					$resolved = ActorName::forUserId( (int) $first->ID, $marketing_label, $wpdb );
					if ( $resolved !== null && trim( $resolved ) !== '' ) {
						return $resolved;
					}
				}
			}
		}

		// (3) Belum ada user Marketing sama sekali.
		return null;
	}

	/**
	 * Apakah user WordPress ini memegang peran yang diminta?
	 * Menerima objek WP_User maupun array (dipakai tes).
	 *
	 * @param object|array $user
	 */
	private static function user_has_role( $user, string $role ): bool {
		$roles = [];
		if ( is_array( $user ) ) {
			$roles = $user['roles'] ?? [];
		} elseif ( is_object( $user ) && isset( $user->roles ) ) {
			$roles = $user->roles;
		}
		return is_array( $roles ) && in_array( $role, $roles, true );
	}

	/**
	 * Render HTML PO.
	 *
	 * @param array $po       Baris dari sb_purchase_orders.
	 * @param array $items    Baris dari sb_purchase_items (dengan nama
	 *                        produk & satuan bila tersedia).
	 * @param array|null $supplier Baris dari sb_suppliers (null = tidak dikenal).
	 * @param array $store    Profil toko dari sb_settings.
	 * @param string|null $marketing_name Nama Marketing untuk blok tanda
	 *                        tangan (null = garis kosong; isi dari
	 *                        marketingNameForPo()).
	 */
	public function render( array $po, array $items, ?array $supplier, array $store, ?string $marketing_name = null ): string {
		$doc_no = esc_html( $po['doc_number'] );
		$date   = esc_html( date( 'd/m/Y', strtotime( (string) $po['po_date'] ) ) );
		$status_raw = (string) ( $po['status'] ?? '' );
		$status_labels = [
			'draft' => 'Draf — belum disetujui',
			'disetujui' => 'Disetujui',
			'diterima_sebagian' => 'Diterima sebagian',
			'diterima' => 'Diterima',
			'batal' => 'Batal',
		];
		$status = esc_html( $status_labels[ $status_raw ] ?? $status_raw );
		// Audit sisa: cap besar DRAF/BATAL agar cetakan PO yang
		// belum disetujui / sudah batal tidak terlihat sah.
		$stamp_html = '';
		if ( $status_raw === 'draft' ) {
			$stamp_html = "<div style='display:inline-block;padding:6px 22px;border:3px double #b45309;border-radius:6px;font-size:26px;font-weight:bold;letter-spacing:4px;color:#b45309;margin:14px 0 4px'>DRAF</div>"
				. "<p style='margin:4px 0;color:#b45309'><strong>Draf — belum disetujui Ramdan (Owner), bukan pesanan sah.</strong></p>";
		} elseif ( $status_raw === 'batal' ) {
			$stamp_html = "<div style='display:inline-block;padding:6px 22px;border:3px double #b91c1c;border-radius:6px;font-size:26px;font-weight:bold;letter-spacing:4px;color:#b91c1c;margin:14px 0 4px'>BATAL</div>";
			$cancel_reason = trim( (string) ( $po['cancel_reason'] ?? '' ) );
			if ( $cancel_reason !== '' ) {
				$stamp_html .= "<p style='margin:4px 0;color:#b91c1c'><strong>Dibatalkan:</strong> " . esc_html( $cancel_reason ) . '</p>';
			}
		}
		$expected = ! empty( $po['expected_date'] )
			? esc_html( date( 'd/m/Y', strtotime( (string) $po['expected_date'] ) ) )
			: '';

		$store_name    = esc_html( $store['store_name']    ?? 'Sagara Baja' );
		$store_tagline = esc_html( $store['store_tagline'] ?? '' );
		$store_address = esc_html( $store['store_address'] ?? '' );
		$store_phone   = esc_html( $store['store_phone']   ?? '' );
		$store_email   = esc_html( $store['store_email']   ?? '' );
		$store_logo    = trim( (string) ( $store['store_logo'] ?? '' ) );

		$supp_name  = $supplier ? esc_html( $supplier['name'] ) : '—';
		$supp_addr  = $supplier ? esc_html( $supplier['address'] ?? '' ) : '';
		$supp_phone = $supplier ? esc_html( $supplier['phone'] ?? '' ) : '';

		// ── Baris Barang ───────────────────────────────────────────────────
		$rows_html = '';
		$no = 1;
		foreach ( $items as $item ) {
			$desc = esc_html( $item['product_name'] ?? "Produk #{$item['product_id']}" );
			$sku  = ! empty( $item['product_sku'] ) ? ' (' . esc_html( $item['product_sku'] ) . ')' : '';
			$desc .= $sku;

			$thickness = $item['product_thickness_mm'] ?? $item['thickness_mm'] ?? null;
			if ( $thickness !== null && $thickness !== '' && is_numeric( $thickness ) && (float) $thickness > 0 ) {
				$desc .= ' — Tebal ' . number_format( (float) $thickness, 1, ',', '' ) . ' mm';
			}

			$unit_name = esc_html( $item['unit_name'] ?? "Sat.#{$item['unit_id']}" );
			$qty       = MoneyFormat::qty( (float) $item['qty_ordered'] );
			$price     = 'Rp ' . number_format( (int) $item['unit_cost'], 0, ',', '.' );
			$total     = 'Rp ' . number_format( (int) $item['line_total'], 0, ',', '.' );

			$rows_html .= "
			<tr>
				<td>{$no}</td>
				<td>{$desc}</td>
				<td style='text-align:right'>{$qty} {$unit_name}</td>
				<td style='text-align:right'>{$price}</td>
				<td style='text-align:right'>{$total}</td>
			</tr>";
			$no++;
		}

		// ── Angka Ringkasan ────────────────────────────────────────────────
		$subtotal = 'Rp ' . number_format( (int) $po['subtotal'], 0, ',', '.' );
		$grand    = 'Rp ' . number_format( (int) $po['grand_total'], 0, ',', '.' );
		$paid     = 'Rp ' . number_format( (int) $po['paid_amount'], 0, ',', '.' );
		$sisa     = 'Rp ' . number_format( max( 0, (int) $po['grand_total'] - (int) $po['paid_amount'] ), 0, ',', '.' );

		$discount_row = '';
		if ( (int) ( $po['discount_amount'] ?? 0 ) > 0 ) {
			$discount     = 'Rp ' . number_format( (int) $po['discount_amount'], 0, ',', '.' );
			$discount_row = "<tr><td class='label'>Diskon</td><td style='text-align:right'>- {$discount}</td></tr>";
		}

		$notes_html = trim( (string) ( $po['notes'] ?? '' ) ) !== ''
			? "<p style='margin-top:14px'><strong>Catatan:</strong> " . esc_html( (string) $po['notes'] ) . '</p>'
			: '';

		// ── Tanda Tangan (3 pihak; Marketing dari marketingNameForPo —
		//    nama terang bila ada, garis kosong bila belum ada user
		//    Marketing; pola yang sama dengan DeliveryNotePrintService) ──
		$marketing = $marketing_name !== null && trim( $marketing_name ) !== ''
			? esc_html( $marketing_name )
			: '____________________';
		$ttd_block = "
			<div style='display:flex;justify-content:space-between;margin-top:40px'>
				<div style='text-align:center;width:200px'>
					<p style='margin:0'>Dibuat Oleh,</p>
					<div style='height:60px'></div>
					<p style='margin:0;border-top:1px solid #000'>(____________________)</p>
				</div>
				<div style='text-align:center;width:200px'>
					<p style='margin:0'>Marketing,</p>
					<div style='height:60px'></div>
					<p style='margin:0;border-top:1px solid #000'>({$marketing})</p>
				</div>
				<div style='text-align:center;width:200px'>
					<p style='margin:0'>Supplier,</p>
					<div style='height:60px'></div>
					<p style='margin:0;border-top:1px solid #000'>(____________________)</p>
				</div>
			</div>";

		return "<!DOCTYPE html>
<html lang='id'>
<head>
<meta charset='UTF-8'>
<title>PURCHASE ORDER {$doc_no}</title>
<style>
  body { font-family: Arial, sans-serif; font-size: 12px; color: #111; margin: 30px; }
  h1   { font-size: 20px; margin: 0; }
  h2   { font-size: 16px; margin: 0 0 4px; letter-spacing: 1px; }
  table { width: 100%; border-collapse: collapse; margin-top: 12px; }
  th, td { padding: 6px 8px; border: 1px solid #ccc; vertical-align: top; }
  th { background: #f4f4f4; }
  .summary td { border: none; }
  .label { font-weight: bold; }
  @media print { body { margin: 10px; } button { display: none; } }
</style>
</head>
<body>
<button onclick='window.print()' style='margin-bottom:12px;padding:6px 16px;cursor:pointer'>🖨 Cetak</button>

<div style='display:flex;justify-content:space-between;align-items:flex-start'>
  <div>
" . ( $store_logo ? "    <img src='" . esc_html( $store_logo ) . "' alt='' style='max-height:60px;max-width:180px;object-fit:contain;margin-bottom:8px'><br>\n" : '' ) .
"    <h1>{$store_name}</h1>
" . ( $store_tagline ? "    <p style='margin:4px 0'>{$store_tagline}</p>\n" : '' ) .
"    <p style='margin:4px 0'>{$store_address}</p>
" . ( $store_phone ? "    <p style='margin:4px 0'>Telp: {$store_phone}</p>\n" : '' ) .
( $store_email ? "    <p style='margin:4px 0'>Email: {$store_email}</p>\n" : '' ) .
"  </div>
  <div style='text-align:right'>
    <h2>PURCHASE ORDER</h2>
    <p style='margin:2px 0'><strong>{$doc_no}</strong></p>
    <p style='margin:2px 0'>Tanggal: {$date}</p>
" . ( $expected ? "    <p style='margin:2px 0'>Rencana Datang: {$expected}</p>\n" : '' ) .
"    <p style='margin:2px 0'>Status: {$status}</p>
  </div>
</div>

<hr>
{$stamp_html}
<p style='margin-bottom:2px'><strong>Supplier:</strong></p>
<p style='margin:2px 0'><strong>{$supp_name}</strong></p>
" . ( $supp_addr ? "<p style='margin:2px 0'>{$supp_addr}</p>" : '' ) .
( $supp_phone ? "<p style='margin:2px 0'>Telp: {$supp_phone}</p>" : '' ) . "

<table>
  <thead>
    <tr>
      <th style='width:30px'>No</th>
      <th>Nama Barang</th>
      <th>Jumlah Pesan</th>
      <th>Harga Satuan</th>
      <th>Subtotal</th>
    </tr>
  </thead>
  <tbody>
    {$rows_html}
  </tbody>
</table>

<table class='summary' style='width:300px;margin-left:auto;margin-top:8px'>
  <tr><td class='label'>Subtotal</td><td style='text-align:right'>{$subtotal}</td></tr>
  {$discount_row}
  <tr><td class='label' style='font-size:14px'>TOTAL</td><td style='text-align:right;font-size:14px'><strong>{$grand}</strong></td></tr>
  <tr><td class='label'>Sudah Dibayar</td><td style='text-align:right'>{$paid}</td></tr>
  <tr><td class='label'>Sisa Hutang</td><td style='text-align:right'><strong>{$sisa}</strong></td></tr>
</table>

{$notes_html}

{$ttd_block}
</body>
</html>";
	}
}
