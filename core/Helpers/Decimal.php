<?php
namespace SagaraBaja\Core\Helpers;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Decimal — aritmetika desimal berskala integer (SEDANG Tema 8,
 * 0.17.36).
 *
 * Kolom qty/multiplier/persen di skema adalah DECIMAL(12,4) /
 * DECIMAL(15,4), tetapi PHP selama ini menghitungnya sebagai float
 * biner: 0,1 tidak pernah persis, dan perkalian qty × harga bisa
 * meleset Rp1 dari nilai desimal sebenarnya pada kasus tepi.
 * Helper ini menghitung dengan integer berskala 10.000 (4 desimal,
 * sama dengan presisi kolom) sehingga hasil uang/qty deterministik
 * dan sama dengan aritmetika DECIMAL MySQL.
 *
 * Cakupan yang sudah memakai helper ini: total baris penjualan
 * (qty × harga), diskon persen pelanggan khusus, komponen gaji
 * persen_gaji, tarif lembur, dan konversi satuan. Jalur float lain
 * (tampilan, koordinat GPS, ketebalan) tidak menyentuh uang/qty
 * tersimpan dan dibiarkan.
 */
class Decimal {
	public const SCALE = 10000;

	/**
	 * Nilai desimal (string dari DECIMAL MySQL, int, atau float
	 * lama) menjadi integer berskala. String diparse persis tanpa
	 * float; float dibulatkan ke 4 desimal terdekat (nilai yang
	 * memang berasal dari kolom DECIMAL(.,4) kembali persis).
	 */
	public static function toScaled( int|float|string|null $value ): int {
		if ( $value === null || $value === '' ) {
			return 0;
		}
		if ( is_int( $value ) ) {
			return $value * self::SCALE;
		}
		if ( is_float( $value ) ) {
			return (int) round( $value * self::SCALE );
		}
		$s = trim( str_replace( ',', '.', (string) $value ) );
		if ( ! preg_match( '/^([+-]?)(\d*)(?:\.(\d*))?$/', $s, $m ) || ( $m[2] === '' && ( $m[3] ?? '' ) === '' ) ) {
			return 0;
		}
		$sign  = $m[1] === '-' ? -1 : 1;
		$whole = $m[2] === '' ? 0 : (int) $m[2];
		$frac  = str_pad( substr( $m[3] ?? '', 0, 4 ), 4, '0' );
		// Digit ke-5 dst membulatkan setengah ke atas (jauh dari nol).
		$extra = substr( $m[3] ?? '', 4 );
		$scaled = $whole * self::SCALE + (int) $frac;
		if ( $extra !== '' && $extra[0] >= '5' ) {
			$scaled++;
		}
		return $sign * $scaled;
	}

	/** Integer berskala kembali ke float (API qty lama). */
	public static function fromScaled( int $scaled ): float {
		return $scaled / self::SCALE;
	}

	/**
	 * qty (desimal) × harga satuan (integer Rupiah) menjadi
	 * integer Rupiah, dibulatkan setengah ke atas — sama dengan
	 * ROUND(qty * price) di MySQL atas DECIMAL.
	 */
	public static function qtyTimesMoney( int|float|string|null $qty, int $unitPrice ): int {
		return self::divRoundHalfUp( self::toScaled( $qty ) * $unitPrice, self::SCALE );
	}

	/**
	 * Persen (desimal, mis. 7,5) dari nominal integer menjadi
	 * integer, dibulatkan setengah ke atas.
	 */
	public static function percentOf( int $amount, int|float|string|null $pct ): int {
		return self::divRoundHalfUp( $amount * self::toScaled( $pct ), 100 * self::SCALE );
	}

	/**
	 * qty × multiplier (keduanya desimal 4 angka) menjadi qty
	 * berskala, dibulatkan setengah ke atas ke 4 desimal.
	 */
	public static function multiplyScaled( int $aScaled, int $bScaled ): int {
		return self::divRoundHalfUp( $aScaled * $bScaled, self::SCALE );
	}

	/** qty / multiplier menjadi qty berskala. */
	public static function divideScaled( int $aScaled, int $bScaled ): int {
		if ( $bScaled === 0 ) {
			throw new \InvalidArgumentException( 'Pembagi desimal tidak boleh nol.' );
		}
		return self::divRoundHalfUp( $aScaled * self::SCALE, $bScaled );
	}

	/**
	 * Pembagian integer dibulatkan setengah menjauhi nol
	 * (semantik ROUND MySQL untuk DECIMAL).
	 */
	public static function divRoundHalfUp( int $numerator, int $denominator ): int {
		if ( $denominator === 0 ) {
			throw new \InvalidArgumentException( 'Pembagi tidak boleh nol.' );
		}
		$sign = ( $numerator < 0 ) !== ( $denominator < 0 ) ? -1 : 1;
		$n    = abs( $numerator );
		$d    = abs( $denominator );
		$q    = intdiv( $n, $d );
		if ( ( $n % $d ) * 2 >= $d ) {
			$q++;
		}
		return $sign * $q;
	}
}
