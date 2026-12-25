<?php
namespace SagaraBaja\Modules\Sales\Services;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * SalesTargetService — target penjualan Marketing (0.17.62).
 *
 * Keputusan user 22 Des 2026: Marketing tidak dapat komisi, hanya
 * gaji + target. Ramdan (sb_manage_sales_target) mengatur target
 * nominal per Marketing per bulan dan bonus bila capaian MELEBIHI
 * target. Capaian = total grand_total penjualan LUNAS yang dibuat
 * Marketing itu (created_by), dihitung pada bulan LUNASnya
 * (pembayaran nyata terakhir), bukan bulan sale_date (audit B:
 * nota akhir bulan yang baru dibayar bulan berikutnya adalah
 * capaian bulan pembayaran, sejalan bonus masuk gaji bulan itu).
 * Bonus masuk bruto penggajian periode yang sama (PayrollService).
 */
class SalesTargetService {
	private \wpdb $wpdb;
	private string $targets;
	private string $sales;
	private string $payments;

	public function __construct( ?\wpdb $wpdb = null ) {
		global $wpdb;
		$this->wpdb    = $wpdb ?? $GLOBALS['wpdb'];
		$this->targets = $this->wpdb->prefix . 'sb_sales_targets';
		$this->sales   = $this->wpdb->prefix . 'sb_sales';
		$this->payments = $this->wpdb->prefix . 'sb_payments';
	}

	public static function normalizePeriod( string $period ): string {
		$period = trim( $period );
		if ( ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $period ) ) {
			throw new \InvalidArgumentException( 'Periode target harus format YYYY-MM.' );
		}
		return $period;
	}

	/**
	 * Atur/ubah target satu Marketing satu bulan (upsert).
	 * Hanya pemegang sb_manage_sales_target yang memanggil ini
	 * (dijaga di handler dashboard).
	 */
	public function setTarget( int $userId, string $period, int $targetAmount, float $bonusPercent, int $actorId = 0 ): array {
		$period = self::normalizePeriod( $period );
		if ( $userId <= 0 ) {
			throw new \InvalidArgumentException( 'Marketing target tidak valid.' );
		}
		if ( $targetAmount < 0 || $bonusPercent < 0 || $bonusPercent > 100 ) {
			throw new \InvalidArgumentException( 'Target tidak boleh negatif dan persen bonus harus 0-100.' );
		}
		$existing = $this->getTarget( $userId, $period );
		$now      = SbTime::now();
		if ( $existing !== null ) {
			$result = $this->wpdb->update( $this->targets, [
				'target_amount' => $targetAmount,
				'bonus_percent' => $bonusPercent,
				'created_by'    => $actorId > 0 ? $actorId : ( $existing['created_by'] ?? null ),
				'updated_at'    => $now,
			], [ 'id' => (int) $existing['id'] ] );
		} else {
			$result = $this->wpdb->insert( $this->targets, [
				'user_id'       => $userId,
				'period'        => $period,
				'target_amount' => $targetAmount,
				'bonus_percent' => $bonusPercent,
				'created_by'    => $actorId > 0 ? $actorId : null,
				'created_at'    => $now,
				'updated_at'    => $now,
			] );
		}
		if ( $result === false ) {
			throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan target penjualan.' );
		}
		AuditLogger::log( 'sales_target_set', 'sales_target', $period . ':' . $userId, $existing, [
			'user_id' => $userId, 'period' => $period,
			'target_amount' => $targetAmount, 'bonus_percent' => $bonusPercent,
		] );
		// Notifikasi target/bonus hanya untuk Marketing
		// bersangkutan + Ramdan (sb_manage_sales_target) — kasir
		// dan Marketing lain tidak boleh melihat nominalnya.
		ChangeLog::note(
			'sales',
			'Target penjualan Marketing periode ' . $period . ' diatur Ramdan: ' . MoneyFormat::rupiah( $targetAmount ) . ', bonus ' . rtrim( rtrim( number_format( $bonusPercent, 2, ',', '.' ), '0' ), ',' ) . '% dari kelebihan.',
			[ $userId ],
			[ Capabilities::MANAGE_SALES_TARGET ]
		);
		DataVersion::bump( 'sales' );
		return $this->progress( $userId, $period );
	}

	public function getTarget( int $userId, string $period ): ?array {
		$period = self::normalizePeriod( $period );
		foreach ( (array) $this->wpdb->get_results( "SELECT * FROM {$this->targets}", ARRAY_A ) as $row ) {
			if ( (int) ( $row['user_id'] ?? 0 ) === $userId && (string) ( $row['period'] ?? '' ) === $period ) {
				return $row;
			}
		}
		return null;
	}

	/** @return array<int, array> semua target satu periode */
	public function listTargets( string $period ): array {
		$period = self::normalizePeriod( $period );
		$rows = array_values( array_filter(
			(array) $this->wpdb->get_results( "SELECT * FROM {$this->targets}", ARRAY_A ),
			static fn( $r ) => (string) ( $r['period'] ?? '' ) === $period
		) );
		usort( $rows, static fn( $a, $b ) => (int) $a['user_id'] <=> (int) $b['user_id'] );
		return $rows;
	}

	/**
	 * Capaian penjualan Marketing satu bulan: LUNAS saja, punya
	 * sendiri, bulan LUNAS (audit B). Tanggal lunas = pembayaran
	 * nyata (bukan kasbon) terakhir; penjualan Rp0 tanpa baris
	 * pembayaran memakai sale_date.
	 */
	public function achieved( int $userId, string $period ): int {
		$period = self::normalizePeriod( $period );
		$from   = $period . '-01';
		$to     = date( 'Y-m-t', strtotime( $from ) );
		$total  = 0;
		foreach ( (array) $this->wpdb->get_results( "SELECT * FROM {$this->sales}", ARRAY_A ) as $row ) {
			$creator = (int) ( $row['created_by'] ?? 0 ) ?: (int) ( $row['cashier_user_id'] ?? 0 );
			if ( $creator !== $userId || (string) ( $row['status'] ?? '' ) !== 'lunas' ) {
				continue;
			}
			$paid_date = '';
			foreach ( (array) $this->wpdb->get_results(
				$this->wpdb->prepare( "SELECT * FROM {$this->payments} WHERE sale_id = %d", (int) $row['id'] ),
				ARRAY_A
			) as $payment ) {
				if ( (string) ( $payment['method'] ?? '' ) === 'kasbon' ) {
					continue;
				}
				$date = substr( (string) ( $payment['payment_date'] ?? '' ), 0, 10 );
				if ( $date > $paid_date ) {
					$paid_date = $date;
				}
			}
			if ( $paid_date === '' ) {
				$paid_date = substr( (string) ( $row['sale_date'] ?? '' ), 0, 10 );
			}
			if ( $paid_date >= $from && $paid_date <= $to ) {
				$total += (int) ( $row['grand_total'] ?? 0 );
			}
		}
		return $total;
	}

	/**
	 * Progres target satu Marketing.
	 *
	 * @return array{user_id:int, period:string, target:int, bonus_percent:float, excess:int,
	 *               achieved:int, percent:float, exceeded:bool,
	 *               bonus_due:int, remaining:int}
	 */
	public function progress( int $userId, string $period ): array {
		$period   = self::normalizePeriod( $period );
		$row      = $this->getTarget( $userId, $period );
		$target   = (int) ( $row['target_amount'] ?? 0 );
		$bonusPct = (float) ( $row['bonus_percent'] ?? 0 );
		$achieved = $this->achieved( $userId, $period );
		$exceeded = $target > 0 && $achieved > $target;
		$excess   = $exceeded ? $achieved - $target : 0;
		return [
			'user_id'   => $userId,
			'period'    => $period,
			'target'    => $target,
			'bonus_percent' => $bonusPct,
			'excess'    => $excess,
			'achieved'  => $achieved,
			'percent'   => $target > 0 ? round( $achieved * 100 / $target, 1 ) : 0.0,
			'exceeded'  => $exceeded,
			'bonus_due' => $exceeded ? (int) round( $excess * $bonusPct / 100 ) : 0,
			'remaining' => max( 0, $target - $achieved ),
		];
	}

	/** Bonus siap masuk gaji Marketing (user WP) pada periode itu. */
	public function bonusDue( int $userId, string $period ): int {
		if ( $userId <= 0 ) {
			return 0;
		}
		return (int) $this->progress( $userId, $period )['bonus_due'];
	}
}
