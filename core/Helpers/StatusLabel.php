<?php
namespace SagaraBaja\Core\Helpers;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * StatusLabel — label status manusiawi satu sumber untuk layar
 * dan cetak. Nilai status yang disimpan/dibandingkan di service
 * TIDAK berubah; helper ini hanya menerjemahkan untuk tampilan
 * supaya pengguna tidak membaca istilah internal mentah seperti
 * "draft", "void", "pending_excused", atau "diajukan".
 *
 * Status tak dikenal tidak ditampilkan apa adanya: pemisah
 * "_" / "-" menjadi spasi dan tiap kata dikapitalkan, sehingga
 * status baru pun tetap terbaca wajar sebelum dipetakan di sini.
 */
class StatusLabel {

	/** @var array<string,string> */
	private const LABELS = [
		// Penjualan / dokumen.
		'draft'            => 'Draf',
		'terbit'           => 'Terbit — menunggu kasir',
		'lunas'            => 'Lunas',
		'void'             => 'Dibatalkan (Void)',
		'batal'            => 'Dibatalkan',
		'gagal'            => 'Gagal',
		'diretur'          => 'Diretur',
		'issued'           => 'Aktif',
		'approved'         => 'Disetujui',
		'disetujui'        => 'Disetujui',
		'ditolak'          => 'Ditolak',
		'diajukan'         => 'Menunggu keputusan',
		'menunggu'         => 'Menunggu',
		'selesai'          => 'Selesai',
		'terkunci'         => 'Terkunci (final)',
		'open'             => 'Terbuka',
		'closed'           => 'Ditutup',
		'aktif'            => 'Aktif',
		'nonaktif'         => 'Nonaktif',
		// Absensi / izin.
		'present'          => 'Hadir',
		'late'             => 'Terlambat',
		'excused'          => 'Izin/Cuti disetujui',
		'sick'             => 'Sakit disetujui',
		'absent'           => 'Belum absen',
		'pending_excused'  => 'Menunggu persetujuan izin/cuti',
		'pending_sick'     => 'Menunggu persetujuan sakit',
		'izin'             => 'Izin',
		'cuti'             => 'Cuti',
		'sakit'            => 'Sakit',
		// Metode absensi.
		'manual'           => 'Manual (admin)',
		'qr'               => 'Scan QR/barcode',
		'hp'               => 'Scan dari HP',
		// Kasbon / lembur / penggajian.
		'belum_lunas'      => 'Belum lunas',
		'sebagian'         => 'Lunas sebagian',
		'dipotong'         => 'Sedang dipotong gaji',
		'belum_bayar'      => 'Belum bayar',
	];

	public static function label( string $status ): string {
		$key = strtolower( trim( $status ) );
		if ( $key === '' ) {
			return '-';
		}
		if ( isset( self::LABELS[ $key ] ) ) {
			return self::LABELS[ $key ];
		}
		$words = preg_split( '/[_\-]+/', $key ) ?: [];
		$words = array_filter( $words, static fn( string $w ): bool => $w !== '' );
		if ( $words === [] ) {
			return '-';
		}
		return implode( ' ', array_map( static fn( string $w ): string => ucfirst( $w ), $words ) );
	}
}
