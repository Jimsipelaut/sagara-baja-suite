<?php
namespace SagaraBaja\Modules\Payroll\Services;

use SagaraBaja\Core\Helpers\ActorName;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * PayslipService
 *
 * Menghasilkan HTML slip gaji yang siap dicetak atau disimpan ke PDF
 * via browser print. Tidak menggunakan library eksternal (Rp0
 * constraint) — pola yang sama dengan PdfInvoiceService di modul Sales:
 * repo ini tidak memakai TCPDF/dompdf.
 *
 * Output: string HTML UTF-8. Caller bertanggung jawab echo + exit
 * (admin-post) atau menampilkannya di halaman admin.
 */
class PayslipService {

	/**
	 * @param array $item     Baris sb_payroll_items.
	 * @param array $period   Baris sb_payroll_periods.
	 * @param array|null $employee Baris sb_employees (null = pakai
	 *                             snapshot nama/jabatan di item).
	 * @param array $store    Profil toko dari sb_settings.
	 * @param \wpdb|null $wpdb Koneksi database untuk nama pengunci
	 *                         (null = $GLOBALS['wpdb']).
	 * @param array $components Baris sb_payroll_item_components item
	 *                         ini (SEDANG Tema 7, 0.17.35): komponen
	 *                         potongan dinamis dirinci satu per satu
	 *                         agar total potongan bisa direkonsiliasi;
	 *                         potongan otomatis yang terpotong
	 *                         sebagian (amount < expected_amount)
	 *                         menampilkan nilai penuhnya.
	 */
	public function render( array $item, array $period, ?array $employee, array $store, ?\wpdb $wpdb = null, array $components = [] ): string {
		$period_label = self::periodLabel( (string) ( $period['period'] ?? '' ) );
		$status       = (string) ( $item['status'] ?? 'draft' );
		$status_lbl   = $status === 'terkunci' ? 'TERKUNCI' : 'DRAFT';

		$store_name    = esc_html( $store['store_name']    ?? 'Sagara Baja' );
		$store_address = esc_html( $store['store_address'] ?? '' );
		$store_phone   = esc_html( $store['store_phone']   ?? '' );
		$store_logo    = trim( (string) ( $store['store_logo'] ?? '' ) );

		$emp_code = esc_html( (string) ( $item['employee_code'] ?? '' ) );
		$emp_name = esc_html( (string) ( $item['name'] ?? '' ) );
		$position = esc_html( (string) ( $item['position'] ?? '' ) );

		$fmt = static fn( int $v ): string => 'Rp ' . number_format( $v, 0, ',', '.' );

		$base_salary = $fmt( (int) ( $item['base_salary'] ?? 0 ) );
		$overtime    = $fmt( (int) ( $item['overtime_amount'] ?? 0 ) );
		$bonus       = $fmt( (int) ( $item['bonus_amount'] ?? 0 ) );
		$bonus_row   = (int) ( $item['bonus_amount'] ?? 0 ) > 0 ? "<tr><td>Bonus Target Penjualan</td><td style='text-align:right'>{$bonus}</td></tr>" : '';
		$gross       = $fmt( (int) ( $item['gross'] ?? 0 ) );
		$cash        = $fmt( (int) ( $item['cash_advance_deduction'] ?? 0 ) );
		$bpjs        = $fmt( (int) ( $item['bpjs_amount'] ?? 0 ) );
		$pph21       = $fmt( (int) ( $item['pph21_amount'] ?? 0 ) );
		$other       = $fmt( (int) ( $item['other_deduction'] ?? 0 ) );
		$total_ded   = $fmt( (int) ( $item['total_deductions'] ?? 0 ) );
		$net         = $fmt( (int) ( $item['net'] ?? 0 ) );

		$minutes = (int) ( $item['overtime_minutes'] ?? 0 );
		$ot_label = self::minutesLabel( $minutes );

		$bpjs_row = '';
		if ( (int) ( $item['bpjs_amount'] ?? 0 ) > 0 ) {
			$bpjs_row = "<tr><td>BPJS</td><td style='text-align:right'>{$bpjs}</td></tr>";
		}
		$pph21_row = '';
		if ( (int) ( $item['pph21_amount'] ?? 0 ) > 0 ) {
			$pph21_row = "<tr><td>PPh 21</td><td style='text-align:right'>{$pph21}</td></tr>";
		}
		$other_row = '';
		if ( (int) ( $item['other_deduction'] ?? 0 ) > 0 ) {
			$other_row = "<tr><td>Potongan lain-lain</td><td style='text-align:right'>{$other}</td></tr>";
		}

		// SEDANG Tema 7 (0.17.35): rincian komponen potongan
		// dinamis. Baris lembur komponen tidak dirinci di sini
		// karena sudah termasuk baris Lembur di atas (merincinya
		// akan terlihat dobel). Potongan terpotong sebagian
		// ditampilkan dengan nilai penuhnya supaya karyawan tahu
		// selisihnya, bukan hilang diam-diam.
		$dynamic_rows = '';
		foreach ( $components as $component ) {
			if ( (string) ( $component['component_kind'] ?? '' ) !== 'potongan' ) {
				continue;
			}
			$amount   = (int) ( $component['amount'] ?? 0 );
			$expected = isset( $component['expected_amount'] ) && $component['expected_amount'] !== null
				? (int) $component['expected_amount'] : $amount;
			if ( $amount <= 0 && $expected <= 0 ) {
				continue;
			}
			$name  = esc_html( (string) ( $component['component_name'] ?? 'Komponen' ) );
			$label = $name;
			if ( $expected > $amount ) {
				$label .= " (seharusnya {$fmt( $expected )}, terpotong sebagian karena sisa gaji tidak cukup)";
			}
			$dynamic_rows .= "<tr><td>{$label}</td><td style='text-align:right'>- {$fmt( $amount )}</td></tr>";
		}

		// ── Tanda Tangan ─────────────────────────────────────────────────
		// "Diterima oleh" memakai snapshot nama karyawan di item (sudah
		// benar — nama penerima saat gaji dihitung, bukan data master
		// yang bisa berubah sesudahnya).
		// "Hormat Kami" memakai pengunci periode (0.17.8): kolom
		// locked_by di sb_payroll_periods (Migration_012) diisi
		// PayrollService::lock() dengan ID akun yang mengunci
		// (get_current_user_id di kedua caller lock) — nama karyawan
		// yang tertaut ke akun itu via ActorName, bila belum tertaut
		// tampil label perannya saja. Periode belum terkunci
		// (locked_by kosong) tetap garis kosong.
		$signer = '____________________';
		$locked_by = (int) ( $period['locked_by'] ?? 0 );
		if ( $locked_by > 0 ) {
			$role_label = ActorName::roleLabelForUser( $locked_by );
			if ( $role_label !== null && trim( $role_label ) !== '' ) {
				$resolved = ActorName::forUserId( $locked_by, $role_label, $wpdb );
				if ( $resolved !== null && trim( $resolved ) !== '' ) {
					$signer = esc_html( $resolved );
				}
			}
		}

		return "<!DOCTYPE html>
<html lang='id'>
<head>
<meta charset='UTF-8'>
<title>SLIP GAJI {$emp_code} — {$period_label}</title>
<style>
  body { font-family: Arial, sans-serif; font-size: 12px; color: #111; margin: 30px; }
  h1   { font-size: 20px; margin: 0; }
  h2   { font-size: 16px; margin: 0 0 4px; letter-spacing: 1px; }
  table { width: 100%; border-collapse: collapse; margin-top: 12px; }
  th, td { padding: 6px 8px; border: 1px solid #ccc; vertical-align: top; }
  th { background: #f4f4f4; }
  .summary td { border: none; }
  .label { font-weight: bold; }
  .badge { display: inline-block; padding: 2px 8px; border-radius: 4px;
           background: #e0f0e0; color: #165016; font-size: 11px; }
  .badge-draft { background: #fef3c7; color: #92400e; }
  @media print { body { margin: 10px; } button { display: none; } }
</style>
</head>
<body>
<button onclick='window.print()' style='margin-bottom:12px;padding:6px 16px;cursor:pointer'>Cetak</button>

<div style='display:flex;justify-content:space-between;align-items:flex-start'>
  <div>
" . ( $store_logo ? "    <img src='" . esc_html( $store_logo ) . "' alt='' style='max-height:60px;max-width:180px;object-fit:contain;margin-bottom:8px'><br>\n" : '' ) .
"    <h1>{$store_name}</h1>
    <p style='margin:4px 0'>{$store_address}</p>
" . ( $store_phone ? "    <p style='margin:4px 0'>Telp: {$store_phone}</p>\n" : '' ) .
"  </div>
  <div style='text-align:right'>
    <h2>SLIP GAJI</h2>
    <p style='margin:2px 0'>Periode: <strong>{$period_label}</strong></p>
    <span class='badge" . ( $status === 'terkunci' ? '' : ' badge-draft' ) . "'>{$status_lbl}</span>
  </div>
</div>

<hr>
<p style='margin-bottom:2px'><strong>Karyawan:</strong> {$emp_name} ({$emp_code})</p>
<p style='margin:2px 0'><strong>Jabatan:</strong> {$position}</p>

<table>
  <thead>
    <tr><th>Uraian</th><th style='text-align:right'>Jumlah</th></tr>
  </thead>
  <tbody>
    <tr><td>Gaji Pokok</td><td style='text-align:right'>{$base_salary}</td></tr>
    <tr><td>Lembur ({$ot_label})</td><td style='text-align:right'>{$overtime}</td></tr>
    {$bonus_row}
    <tr><td class='label'>Bruto</td><td style='text-align:right'><strong>{$gross}</strong></td></tr>
    <tr><td>Potongan Kasbon</td><td style='text-align:right'>- {$cash}</td></tr>
    {$bpjs_row}{$pph21_row}{$other_row}{$dynamic_rows}
    <tr><td class='label'>Total Potongan</td><td style='text-align:right'><strong>- {$total_ded}</strong></td></tr>
    <tr><td class='label' style='font-size:14px'>Gaji Bersih (Neto)</td><td style='text-align:right;font-size:14px'><strong>{$net}</strong></td></tr>
  </tbody>
</table>

<p style='margin-top:20px'>Slip ini adalah bukti perhitungan gaji periode {$period_label}. Gaji yang sudah dikunci tidak dapat diubah; koreksi dilakukan lewat penyesuaian di periode berikutnya.</p>

<div style='display:flex;justify-content:space-between;margin-top:40px'>
  <div style='text-align:center;width:200px'>
    <p style='margin:0'>Diterima oleh,</p>
    <div style='height:60px'></div>
    <p style='margin:0;border-top:1px solid #000'>( {$emp_name} )</p>
  </div>
  <div style='text-align:center;width:200px'>
    <p style='margin:0'>Hormat Kami,</p>
    <p style='margin:0'>{$store_name}</p>
    <div style='height:60px'></div>
    <p style='margin:0;border-top:1px solid #000'>( {$signer} )</p>
  </div>
</div>
</body>
</html>";
	}

	/**
	 * Label periode "2026-12" menjadi "Desember 2026".
	 */
	public static function periodLabel( string $period ): string {
		$months = [ 1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember' ];
		if ( ! preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/', $period, $m ) ) {
			return $period;
		}
		return $months[ (int) $m[2] ] . ' ' . $m[1];
	}

	/**
	 * Label durasi menit menjadi "2 jam 30 menit" / "45 menit".
	 */
	public static function minutesLabel( int $minutes ): string {
		if ( $minutes <= 0 ) {
			return '0 menit';
		}
		$hours = intdiv( $minutes, 60 );
		$rest  = $minutes % 60;
		if ( $hours === 0 ) {
			return "{$rest} menit";
		}
		if ( $rest === 0 ) {
			return "{$hours} jam";
		}
		return "{$hours} jam {$rest} menit";
	}
}
