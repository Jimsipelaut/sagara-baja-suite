<?php
namespace SagaraBaja\Modules\Accounting\Services;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;

use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * PeriodService — penutupan periode akuntansi (Slice C).
 *
 * Menutup periode sampai tanggal $period_end berarti:
 * 1. Satu baris dicatat di sb_period_closes. Sejak baris itu ada,
 *    JournalService menolak jurnal apa pun bertanggal <= period_end
 *    (kecuali jurnal penutup itu sendiri) — periode terkunci.
 * 2. Saldo periode (prev_locked, period_end] semua akun revenue dan
 *    expense — TERMASUK yang sudah dinonaktifkan (0.17.18; akun
 *    nonaktif yang beraktivitas dulu tidak pernah ditutup sehingga
 *    laba ditahan kurang saji permanen) — dipindahkan ke Laba
 *    Ditahan (3102) lewat SATU
 *    jurnal penutup bertanggal period_end (ref_type 'period_close',
 *    ref_id = id baris penutupan). Setelah itu saldo periode akun-akun
 *    tersebut nol — laporan periode berikutnya mulai bersih.
 *
 * Penutupan selalu maju: period_end harus lebih besar dari penutupan
 * terbesar yang sudah ada, jadi aktivitas periode sebelumnya tidak
 * pernah tertutup dua kali dan periode lama tidak bisa dibuka ulang.
 *
 * Perlakuan saldo berlawanan (SIMETRIS): akun revenue yang bersaldo
 * debit bersih di periode itu (mis. pendapatan yang lebih banyak
 * dibalik daripada diakui) ditutup dengan baris KREDIT, dan akun expense
 * yang bersaldo kredit bersih dengan baris DEBIT — cermin persis dari
 * perlakuan saldo normalnya. Dengan begitu setiap akun selalu dinolkan
 * dan jurnal penutup selalu balance; kasus ini nyata (reversal), jadi
 * tidak dilempar sebagai error.
 */
class PeriodService {

	/** Kode akun tujuan selisih laba/rugi periode. */
	public const CODE_LABA_DITAHAN = '3102';

	private \wpdb $wpdb;
	private JournalService $journal;

	private string $t_accounts;
	private string $t_journals;
	private string $t_lines;
	private string $t_closes;

	/** @var callable(): string Penyedia tanggal hari ini (Y-m-d); bisa diinjeksi tes. */
	private $today_provider;

	public function __construct( \wpdb $wpdb, JournalService $journal, ?callable $today_provider = null ) {
		$this->wpdb    = $wpdb;
		$this->journal = $journal;
		$this->today_provider = $today_provider ?? static fn(): string => substr( (string) SbTime::now(), 0, 10 );
		$this->t_accounts = $wpdb->prefix . 'sb_accounts';
		$this->t_journals = $wpdb->prefix . 'sb_journals';
		$this->t_lines    = $wpdb->prefix . 'sb_journal_lines';
		$this->t_closes   = $wpdb->prefix . 'sb_period_closes';
	}

	// ── Baca ─────────────────────────────────────────────────────────────────

	/**
	 * Tanggal tutup terbesar (period_end) yang sudah ditutup, atau null
	 * bila belum ada penutupan sama sekali.
	 */
	public function lockedThrough(): ?string {
		$val = $this->wpdb->get_var(
			"SELECT MAX(period_end) FROM {$this->t_closes}"
		);
		return $val !== null && $val !== '' ? substr( (string) $val, 0, 10 ) : null;
	}

	/**
	 * Apakah tanggal ini (10 char Y-m-d) sudah masuk periode terkunci.
	 */
	/**
	 * lockedThrough() versi mengunci untuk di dalam transaksi
	 * penutupan (T-08, 0.17.25) — query yang sama dengan
	 * JournalService agar kedua jalur mengunci baris/gap indeks
	 * period_end yang sama.
	 */
	private function lockedThroughForUpdate(): ?string {
		$val = $this->wpdb->get_var(
			"SELECT period_end FROM {$this->t_closes} WHERE period_end >= '1970-01-01' ORDER BY period_end DESC LIMIT 1 FOR UPDATE"
		);
		return $val !== null && $val !== '' ? substr( (string) $val, 0, 10 ) : null;
	}

	public function isLocked( string $date ): bool {
		$locked = $this->lockedThrough();
		return $locked !== null && substr( $date, 0, 10 ) <= $locked;
	}

	/**
	 * Semua baris penutupan, urut period_end menaik.
	 */
	public function getCloses(): array {
		return (array) $this->wpdb->get_results(
			"SELECT * FROM {$this->t_closes} ORDER BY period_end ASC",
			ARRAY_A
		);
	}

	/**
	 * Saldo bertanda satu akun dalam rentang jurnal (from_exclusive,
	 * to_inclusive]: Σ(debit) − Σ(credit) atas baris jurnal yang headernya
	 * bertanggal > $from_exclusive (null = dari awal) dan <= $to_inclusive.
	 * Dipakai jurnal penutup di sini dan laporan Slice D nanti.
	 */
	public function accountPeriodBalance( int $account_id, ?string $from_exclusive, string $to_inclusive ): int {
		$sql  = "SELECT COALESCE(SUM(l.debit), 0) - COALESCE(SUM(l.credit), 0) "
			. "FROM {$this->t_lines} l "
			. "INNER JOIN {$this->t_journals} j ON j.id = l.journal_id "
			. "WHERE l.account_id = %d AND j.journal_date <= %s";
		$args = [ $account_id, substr( $to_inclusive, 0, 10 ) ];
		if ( $from_exclusive !== null ) {
			$sql   .= " AND j.journal_date > %s";
			$args[] = substr( $from_exclusive, 0, 10 );
		}
		$val = $this->wpdb->get_var( $this->wpdb->prepare( $sql, ...$args ) );
		return $val !== null ? (int) $val : 0;
	}

	public function reopenLatest(int $user_id): array { return Transaction::run($this->wpdb,function() use($user_id){ $close=$this->wpdb->get_row("SELECT * FROM {$this->t_closes} ORDER BY period_end DESC LIMIT 1 FOR UPDATE",ARRAY_A); if(!$close) throw new \RuntimeException('Belum ada periode ditutup.'); if(!empty($close['closing_journal_id'])){ $this->wpdb->query($this->wpdb->prepare("DELETE FROM {$this->t_lines} WHERE journal_id=%d",(int)$close['closing_journal_id'])); $this->wpdb->query($this->wpdb->prepare("DELETE FROM {$this->t_journals} WHERE id=%d",(int)$close['closing_journal_id'])); } $this->wpdb->query($this->wpdb->prepare("DELETE FROM {$this->t_closes} WHERE id=%d",(int)$close['id'])); AuditLogger::log('period_reopen','period_close',(string)$close['period_end'],null,['by'=>$user_id]); ChangeLog::note('accounting','Periode s.d. '.$close['period_end'].' dibuka kembali.'); DataVersion::bump('accounting'); return $close; }); }
	// ── Penutupan ────────────────────────────────────────────────────────────

	/**
	 * Tutup periode sampai $period_end (inklusif).
	 *
	 * @return array Baris penutupan (sb_period_closes) ditambah kunci
	 *               'closing_journal' (array jurnal penutup atau null bila
	 *               periode tidak punya aktivitas).
	 * @throws \InvalidArgumentException Bila tanggal tidak valid / penutup kosong.
	 * @throws \RuntimeException Bila periode itu sudah ditutup atau tulisan DB gagal.
	 */
	public function closePeriod( string $period_end, int $closed_by ): array {
		// ── Validasi SEBELUM transaksi. ──
		$period_end = substr( trim( $period_end ), 0, 10 );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $period_end )
			|| ! checkdate( (int) substr( $period_end, 5, 2 ), (int) substr( $period_end, 8, 2 ), (int) substr( $period_end, 0, 4 ) ) ) {
			throw new \InvalidArgumentException( 'Tanggal akhir periode tidak valid (harus Y-m-d).' );
		}
		if ( $closed_by <= 0 ) {
			throw new \InvalidArgumentException( 'Penutup periode wajib diisi.' );
		}
		// 0.17.18: period_end masa depan ditolak — menutup periode
		// yang belum berakhir mengunci transaksi yang belum terjadi
		// dan tidak ada fitur reopen untuk membatalkannya.
		$today = (string) ( $this->today_provider )();
		if ( $period_end > $today ) {
			throw new \InvalidArgumentException( "Tanggal akhir periode {$period_end} masih di masa depan (hari ini {$today}) — periode yang belum berakhir tidak bisa ditutup." );
		}

		$prev_locked = $this->lockedThrough();
		if ( $prev_locked !== null && $period_end <= $prev_locked ) {
			throw new \RuntimeException( 'Periode sampai tanggal itu sudah ditutup.' );
		}

		Transaction::begin( $this->wpdb );
		try {
			// T-08 (0.17.25): baca ulang MENGUNCI di dalam transaksi
			// — serialisasi dengan posting jurnal bersamaan (yang
			// mengunci baris/gap yang sama di JournalService) dan
			// penutupan bersamaan. Nilai inilah yang dipakai
			// menghitung saldo penutup, bukan bacaan pra-transaksi.
			$prev_locked = $this->lockedThroughForUpdate();
			if ( $prev_locked !== null && $period_end <= $prev_locked ) {
				throw new \RuntimeException( 'Periode sampai tanggal itu sudah ditutup.' );
			}

			// a) Catat penutupan dulu (closing_journal_id menyusul) — baris
			// ini sekaligus mengunci periode bagi jurnal lain.
			$ok = $this->wpdb->insert( $this->t_closes, [
				'period_end'         => $period_end,
				'closing_journal_id' => null,
				'closed_by'          => $closed_by,
			] );
			if ( $ok === false ) {
				throw SafeError::dbException( $this->wpdb, 'Gagal mencatat penutupan periode.' );
			}
			$close_id = (int) $this->wpdb->insert_id;

			// b) Baris penutup per akun revenue/expense aktif. Saldo mentah
			// B = Σdebit − Σcredit dalam rentang (prev_locked, period_end].
			// Akun revenue normal-kredit: saldo kredit bersih = −B → ditutup
			// Dr sebesar itu. Akun expense normal-debit: saldo debit bersih
			// = B → ditutup Cr sebesar itu. Bila tandanya berlawanan
			// (revenue B > 0 / expense B < 0), baris dibuat di sisi cermin
			// (SIMETRIS — lihat docblock kelas) supaya akun tetap nol.
			$lines          = [];
			$total_revenue  = 0; // pendapatan bersih (kredit positif)
			$total_expense  = 0; // beban bersih (debit positif)
			foreach ( $this->closableAccounts() as $account ) {
				$balance = $this->accountPeriodBalance( (int) $account['id'], $prev_locked, $period_end );
				if ( $balance === 0 ) {
					continue;
				}
				if ( $account['type'] === 'revenue' ) {
					$net_credit      = -$balance;
					$total_revenue  += $net_credit;
					$lines[] = $net_credit > 0
						? [ 'account_code' => (string) $account['code'], 'debit' => $net_credit, 'credit' => 0 ]
						: [ 'account_code' => (string) $account['code'], 'debit' => 0, 'credit' => -$net_credit ];
				} else { // expense
					$net_debit       = $balance;
					$total_expense  += $net_debit;
					$lines[] = $net_debit > 0
						? [ 'account_code' => (string) $account['code'], 'debit' => 0, 'credit' => $net_debit ]
						: [ 'account_code' => (string) $account['code'], 'debit' => -$net_debit, 'credit' => 0 ];
				}
			}

			// c) Selisih ke Laba Ditahan: laba → Cr, rugi → Dr. Tanpa baris
			// penutup (tidak ada aktivitas) jurnal TIDAK diposting — post()
			// menolak total 0 — dan closing_journal_id tetap NULL.
			$profit           = $total_revenue - $total_expense;
			$closing_journal  = null;
			$closing_journal_id = null;
			if ( $lines !== [] ) {
				if ( $profit > 0 ) {
					$lines[] = [ 'account_code' => self::CODE_LABA_DITAHAN, 'debit' => 0, 'credit' => $profit ];
				} elseif ( $profit < 0 ) {
					$lines[] = [ 'account_code' => self::CODE_LABA_DITAHAN, 'debit' => -$profit, 'credit' => 0 ];
				}
				// Profit tepat 0 dengan aktivitas non-nol: tidak perlu baris
				// Laba Ditahan — baris-baris penutupnya sendiri sudah balance.

				$closing_journal = $this->journal->post(
					'period_close',
					$close_id,
					$period_end,
					$lines,
					'Jurnal penutup periode s.d. ' . $period_end,
					$closed_by
				);
				$closing_journal_id = (int) $closing_journal['id'];

				WriteGuard::mustAffect(
					$this->wpdb->update(
						$this->t_closes,
						[ 'closing_journal_id' => $closing_journal_id ],
						[ 'id' => $close_id ]
					),
					$this->wpdb,
					'Gagal menautkan jurnal penutup'
				);
			}

			// d) Audit.
			AuditLogger::log(
				'period_closed',
				'sb_period_closes',
				(string) $close_id,
				[],
				[
					'period_end'         => $period_end,
					'closing_journal_id' => $closing_journal_id,
					'profit'             => $profit,
				]
			);

			ChangeLog::note( 'accounting', "Periode pembukuan s.d. {$period_end} ditutup." );
			DataVersion::bump( 'accounting' );
			Transaction::commit( $this->wpdb );

			$close = $this->getClose( $close_id );
			if ( $close === null ) {
				throw new \RuntimeException( 'Baris penutupan yang baru dicatat tidak ditemukan kembali.' );
			}
			$close['closing_journal'] = $closing_journal;
			return $close;

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	// ── Helper Privat ─────────────────────────────────────────────────────────

	/**
	 * Semua akun revenue dan expense, aktif maupun nonaktif
	 * (0.17.18) — saldo akun nonaktif yang beraktivitas tetap harus
	 * dipindahkan jurnal penutup ke laba ditahan. JournalService
	 * memberi pengecualian akun nonaktif khusus ref period_close.
	 */
	private function closableAccounts(): array {
		return (array) $this->wpdb->get_results(
			"SELECT * FROM {$this->t_accounts} WHERE type IN ('revenue', 'expense') ORDER BY code ASC",
			ARRAY_A
		);
	}

	private function getClose( int $id ): ?array {
		return $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_closes} WHERE id = %d", $id ),
			ARRAY_A
		) ?: null;
	}
}
