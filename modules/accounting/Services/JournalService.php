<?php
namespace SagaraBaja\Modules\Accounting\Services;

use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\DateValidator;
use SagaraBaja\Core\Helpers\SafeError;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * JournalService
 *
 * Buku jurnal double-entry: setiap dokumen sumber (penjualan, pembayaran,
 * penerimaan barang, pembayaran hutang) dicatat sebagai satu jurnal yang
 * selalu balance — total debit == total kredit.
 *
 * Invariant yang dijaga:
 * 1. Semua nilai uang integer Rupiah. Baris jurnal tepat satu sisi > 0
 *    (debit saja atau kredit saja), sisi lain harus 0.
 * 2. Jurnal minimal 2 baris, total debit == total kredit dan > 0.
 * 3. Akun dirujuk lewat kode bagan akun (mis. '1101') dan harus ada serta
 *    aktif; kode tak dikenal ditolak sebelum ada tulisan apa pun.
 * 4. Idempotensi: satu dokumen sumber hanya punya SATU jurnal, ditegakkan
 *    UNIQUE KEY (ref_type, ref_id) di sb_journals. post() dengan ref yang
 *    sama mengembalikan jurnal lama — tanpa baris baru dan tanpa nomor
 *    jurnal baru. Aman dipanggil ulang dari jalur replay C-13.
 * 5. Pembatalan tidak menghapus jurnal: reverse() membuat jurnal pembalik
 *    dengan baris debit/kredit tertukar, ref_type 'reversal', dan
 *    reversal_of menunjuk jurnal asal. Jurnal pembalik tidak bisa dibalik
 *    lagi, dan satu jurnal asal hanya punya satu pembalik.
 * 6. Semua penulisan dalam Transaction (Core\Database\Transaction).
 *    Bila jurnal dipanggil dari dalam transaksi service sumber, kedalaman
 *    bersarang membuat kegagalan jurnal ikut membatalkan transaksi sumber
 *    — exception TIDAK ditangkap di sini.
 * 7. Setiap jurnal BARU menaikkan versi modul 'accounting' (bump
 *    hilir): penjualan/pembayaran/void/retur/GR/payroll/kasbon yang
 *    berjurnal ikut menyegarkan halaman Pembukuan tanpa service
 *    sumber harus mengingatnya satu per satu. Replay idempoten
 *    (jurnal lama dikembalikan) tidak bump — tidak ada tulisan baru.
 *    Bump di dalam transaksi sumber diantrekan DataVersion sampai
 *    commit terluar, dan digabung dengan bump akuntansi eksplisit
 *    service sumber (biaya/pembayaran hutang/tutup periode) menjadi
 *    satu kenaikan + peristiwa spesifik sumbernya.
 * 8. Kunci periode (Slice C): jurnal bertanggal <= period_end terbesar di
 *    sb_period_closes DITOLAK di createJournal() — titik bersama post()
 *    dan reverse(). Pengecualian: ref_type 'period_close', karena jurnal
 *    penutup memang bertanggal period_end yang sedang dikunci. Batas
 *    kunci dibaca langsung dari sb_period_closes (query MAX sederhana),
 *    BUKAN lewat PeriodService — PeriodService sendiri memanggil post()
 *    untuk jurnal penutup, jadi dependensi ke sana akan sirkular.
 */
class JournalService {

	private \wpdb $wpdb;
	private NumberingService $numbering;

	private string $t_accounts;
	private string $t_journals;
	private string $t_lines;
	private string $t_period_closes;

	public function __construct( \wpdb $wpdb, NumberingService $numbering ) {
		$this->wpdb      = $wpdb;
		$this->numbering = $numbering;
		$this->t_accounts = $wpdb->prefix . 'sb_accounts';
		$this->t_journals = $wpdb->prefix . 'sb_journals';
		$this->t_lines    = $wpdb->prefix . 'sb_journal_lines';
		$this->t_period_closes = $wpdb->prefix . 'sb_period_closes';
	}

	// ── Posting Jurnal ───────────────────────────────────────────────────────

	/**
	 * Posting jurnal untuk satu dokumen sumber.
	 *
	 * @param array<int, array{account_code:string, debit:int, credit:int}> $lines
	 * @return array Baris jurnal (sb_journals) ditambah kunci 'lines'.
	 * @throws \InvalidArgumentException Bila baris tidak valid / tidak balance / akun tak dikenal.
	 * @throws \RuntimeException Bila tulisan database gagal.
	 */
	public function post( string $ref_type, int $ref_id, string $date, array $lines, string $description = '', int $created_by = 0 ): array {
		// Validasi + resolve akun SEBELUM transaksi: kegagalan di sini belum
		// menyentuh database sama sekali. Pengecualian akun nonaktif
		// HANYA untuk jurnal penutup periode (0.17.18): akun beban/
		// pendapatan yang dinonaktifkan sesudah beraktivitas tetap
		// harus bisa ditutup ke laba ditahan, kalau tidak saldonya
		// menggantung permanen. Transaksi biasa tetap menolak akun
		// nonaktif.
		$resolved = $this->resolveLines( $lines, $ref_type === 'period_close' );

		Transaction::begin( $this->wpdb );
		try {
			// Idempotensi: jurnal untuk ref ini sudah ada → kembalikan apa
			// adanya, tanpa nomor baru dan tanpa baris baru.
			$existing = $this->findByRef( $ref_type, $ref_id );
			if ( $existing !== null ) {
				Transaction::commit( $this->wpdb );
				return $existing;
			}

			$journal = $this->createJournal( $ref_type, $ref_id, $date, $resolved, $description, $created_by, null );

			AuditLogger::log(
				'journal_posted',
				'sb_journals',
				(string) $journal['id'],
				[],
				[
					'journal_no'   => $journal['journal_no'],
					'ref_type'     => $ref_type,
					'ref_id'       => $ref_id,
					'total_debit'  => array_sum( array_column( $resolved, 'debit' ) ),
					'total_credit' => array_sum( array_column( $resolved, 'credit' ) ),
				]
			);

			DataVersion::bump( 'accounting' );

			Transaction::commit( $this->wpdb );
			return $journal;

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	/**
	 * Buat jurnal pembalik atas jurnal yang sudah terposting.
	 *
	 * @return array Baris jurnal pembalik ditambah kunci 'lines'.
	 * @throws \RuntimeException Bila jurnal asal tidak ada atau jurnal asal sendiri adalah reversal.
	 */
	public function reverse( int $journal_id, string $date, string $description = '', int $created_by = 0 ): array {
		Transaction::begin( $this->wpdb );
		try {
			$original = $this->getJournal( $journal_id );
			if ( $original === null ) {
				throw new \RuntimeException( "Jurnal ID {$journal_id} tidak ditemukan." );
			}
			if ( ! empty( $original['reversal_of'] ) ) {
				throw new \RuntimeException( "Jurnal ID {$journal_id} adalah jurnal pembalik — tidak bisa dibalik lagi." );
			}

			// Idempotensi: jurnal asal sudah punya pembalik → kembalikan itu.
			$existing = $this->findReversalOf( $journal_id );
			if ( $existing !== null ) {
				Transaction::commit( $this->wpdb );
				return $existing;
			}

			$swapped = [];
			foreach ( $original['lines'] as $line ) {
				$swapped[] = [
					'account_id' => (int) $line['account_id'],
					'debit'      => (int) $line['credit'],
					'credit'     => (int) $line['debit'],
				];
			}

			if ( $description === '' ) {
				$description = 'Pembalikan jurnal ' . $original['journal_no'];
			}

			$journal = $this->createJournal( 'reversal', $journal_id, $date, $swapped, $description, $created_by, $journal_id );

			AuditLogger::log(
				'journal_reversed',
				'sb_journals',
				(string) $journal['id'],
				[ 'original_journal_id' => $journal_id, 'original_journal_no' => $original['journal_no'] ],
				[ 'journal_no' => $journal['journal_no'], 'reversal_of' => $journal_id ]
			);

			DataVersion::bump( 'accounting' );

			Transaction::commit( $this->wpdb );
			return $journal;

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	/**
	 * Jenis jurnal yang boleh dikoreksi manual lewat jurnal pembalik.
	 *
	 * 0.17.21 membuka biaya operasional, pembayaran supplier, GR,
	 * kasbon, payroll, dan pelunasan hutang titipan. T-06 audit
	 * menyeluruh Naufal (0.17.24) mempersempitnya HANYA ke
	 * manual_expense: jurnal lain punya subledger dokumen sumber
	 * (paid_amount PO, status periode gaji, sisa hutang titipan)
	 * yang tidak ikut berubah bila jurnalnya dibalik manual —
	 * buku besar dan subledger berpisah permanen dan pembayaran
	 * pengganti ditolak cap sisa. Koreksi jurnal bersubledger
	 * harus lewat dokumen sumbernya (void/batal dokumen), bukan
	 * membalik jurnalnya saja. Biaya operasional manual tidak
	 * punya dokumen sumber, jadi pembalik adalah koreksi yang sah.
	 */
	public const CORRECTABLE_REF_TYPES = [
		'manual_expense',
	];

	/**
	 * Koreksi manual satu jurnal: buat jurnal pembalik bertanggal
	 * $date dengan alasan wajib. Jurnal asal tidak diubah/dihapus.
	 * Berbeda dari reverse() internal (idempoten untuk jalur void),
	 * koreksi manual atas jurnal yang SUDAH punya pembalik DITOLAK
	 * — pembalik kedua akan menggandakan koreksi.
	 *
	 * Gerbang capability (sb_manage_journal: Owner/Admin/Keuangan)
	 * dijaga handler pemanggil; service menegakkan jenis jurnal,
	 * alasan, dan tanggal.
	 *
	 * @return array Baris jurnal pembalik ditambah kunci 'lines'.
	 * @throws \InvalidArgumentException Alasan kosong / tanggal tidak
	 *         valid / masa depan / jenis jurnal tidak bisa dikoreksi.
	 * @throws \RuntimeException Jurnal tidak ada / jurnal pembalik /
	 *         sudah pernah dibalik / periode tertutup.
	 */
	public function reverseManual( int $journal_id, string $date, string $reason, int $created_by = 0 ): array {
		$reason = trim( $reason );
		if ( $reason === '' ) {
			throw new \InvalidArgumentException( 'Alasan koreksi jurnal wajib diisi.' );
		}
		$date = DateValidator::normalizeDate( $date, 'Tanggal koreksi jurnal' );
		DateValidator::assertNotFuture( $date, 'Tanggal koreksi jurnal' );

		$original = $this->getJournal( $journal_id );
		if ( $original === null ) {
			throw new \RuntimeException( "Jurnal ID {$journal_id} tidak ditemukan." );
		}
		if ( ! empty( $original['reversal_of'] ) ) {
			throw new \RuntimeException( "Jurnal {$original['journal_no']} adalah jurnal pembalik — tidak bisa dibalik lagi." );
		}
		if ( ! in_array( (string) ( $original['ref_type'] ?? '' ), self::CORRECTABLE_REF_TYPES, true ) ) {
			throw new \InvalidArgumentException(
				"Jurnal {$original['journal_no']} (jenis {$original['ref_type']}) tidak bisa dikoreksi manual — hanya jurnal biaya operasional manual yang boleh dibalik; jurnal lain koreksi lewat dokumen sumbernya (mis. void penjualan/retur, batal pembayaran/dokumen asal) agar buku besar dan subledger tetap sama."
			);
		}
		$existing = $this->findReversalOf( $journal_id );
		if ( $existing !== null ) {
			throw new \RuntimeException( "Jurnal {$original['journal_no']} sudah pernah dibalik oleh jurnal {$existing['journal_no']} — tidak bisa dibalik lagi." );
		}

		return $this->reverse(
			$journal_id,
			$date,
			'Koreksi jurnal ' . $original['journal_no'] . ': ' . $reason,
			$created_by
		);
	}

	// ── Baca ─────────────────────────────────────────────────────────────────

	/**
	 * Jurnal untuk satu dokumen sumber, lengkap dengan barisnya.
	 */
	public function findByRef( string $ref_type, int $ref_id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_journals} WHERE ref_type = %s AND ref_id = %d", $ref_type, $ref_id ),
			ARRAY_A
		);
		if ( ! $row ) {
			return null;
		}
		$row['lines'] = $this->getLines( (int) $row['id'] );
		return $row;
	}

	/**
	 * Jurnal berdasarkan ID, lengkap dengan barisnya.
	 */
	public function getJournal( int $id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_journals} WHERE id = %d", $id ),
			ARRAY_A
		);
		if ( ! $row ) {
			return null;
		}
		$row['lines'] = $this->getLines( (int) $row['id'] );
		return $row;
	}

	/**
	 * Jurnal pembalik atas jurnal asal, bila sudah ada.
	 */
	public function findReversalOf( int $journal_id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_journals} WHERE reversal_of = %d", $journal_id ),
			ARRAY_A
		);
		if ( ! $row ) {
			return null;
		}
		$row['lines'] = $this->getLines( (int) $row['id'] );
		return $row;
	}

	public function getLines( int $journal_id ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_lines} WHERE journal_id = %d ORDER BY id ASC", $journal_id ),
			ARRAY_A
		);
	}

	/**
	 * Daftar jurnal, terbaru dulu (tanpa baris — pakai getJournal() untuk detail).
	 */
	public function listJournals( int $limit = 100 ): array {
		$limit = max( 1, min( 500, $limit ) );
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_journals} ORDER BY journal_date DESC, id DESC LIMIT %d", $limit ),
			ARRAY_A
		);
	}

	// ── Bagan Akun ───────────────────────────────────────────────────────────

	public function getAccountByCode( string $code ): ?array {
		return $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_accounts} WHERE code = %s", $code ),
			ARRAY_A
		) ?: null;
	}

	/**
	 * Daftar akun terurut kode. $active_only=true menyaring akun nonaktif.
	 */
	public function listAccounts( bool $active_only = false ): array {
		if ( $active_only ) {
			return (array) $this->wpdb->get_results(
				"SELECT * FROM {$this->t_accounts} WHERE is_active = 1 ORDER BY code ASC",
				ARRAY_A
			);
		}
		return (array) $this->wpdb->get_results(
			"SELECT * FROM {$this->t_accounts} ORDER BY code ASC",
			ARRAY_A
		);
	}

	/**
	 * Saldo mentah akun: Σ(debit) − Σ(credit) dari seluruh baris jurnal.
	 * Bertanda: positif berarti saldo debit, negatif berarti saldo kredit.
	 * Untuk akun normal-kredit (hutang, penjualan), saldo wajarnya negatif.
	 */
	public function accountBalance( int $account_id ): int {
		$val = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) FROM {$this->t_lines} WHERE account_id = %d",
				$account_id
			)
		);
		return $val !== null ? (int) $val : 0;
	}

	// ── Helper Privat ─────────────────────────────────────────────────────────

	/**
	 * Validasi baris mentah dan resolve account_code → account_id.
	 *
	 * @param array<int, array{account_code:string, debit:int, credit:int}> $lines
	 * @return array<int, array{account_id:int, debit:int, credit:int}>
	 * @throws \InvalidArgumentException
	 */
	private function resolveLines( array $lines, bool $allow_inactive = false ): array {
		if ( count( $lines ) < 2 ) {
			throw new \InvalidArgumentException( 'Jurnal harus memiliki minimal 2 baris.' );
		}

		$resolved     = [];
		$total_debit  = 0;
		$total_credit = 0;
		foreach ( $lines as $i => $line ) {
			$no = $i + 1;
			$debit  = $line['debit']  ?? null;
			$credit = $line['credit'] ?? null;
			if ( ! is_int( $debit ) && ! ( is_string( $debit ) && preg_match( '/^-?\d+$/', $debit ) ) ) {
				throw new \InvalidArgumentException( "Baris {$no}: debit harus bilangan bulat." );
			}
			if ( ! is_int( $credit ) && ! ( is_string( $credit ) && preg_match( '/^-?\d+$/', $credit ) ) ) {
				throw new \InvalidArgumentException( "Baris {$no}: kredit harus bilangan bulat." );
			}
			$debit  = (int) $debit;
			$credit = (int) $credit;
			if ( $debit < 0 || $credit < 0 ) {
				throw new \InvalidArgumentException( "Baris {$no}: debit/kredit tidak boleh negatif." );
			}
			if ( ( $debit > 0 && $credit > 0 ) || ( $debit === 0 && $credit === 0 ) ) {
				throw new \InvalidArgumentException( "Baris {$no}: tepat satu sisi (debit atau kredit) yang boleh terisi." );
			}

			$code = (string) ( $line['account_code'] ?? '' );
			$account = $this->getAccountByCode( $code );
			if ( $account === null ) {
				throw new \InvalidArgumentException( "Baris {$no}: akun '{$code}' tidak dikenal." );
			}
			if ( ! $allow_inactive && (int) ( $account['is_active'] ?? 1 ) !== 1 ) {
				throw new \InvalidArgumentException( "Baris {$no}: akun '{$code}' tidak aktif." );
			}

			$resolved[] = [
				'account_id' => (int) $account['id'],
				'debit'      => $debit,
				'credit'     => $credit,
			];
			$total_debit  += $debit;
			$total_credit += $credit;
		}

		if ( $total_debit !== $total_credit ) {
			throw new \InvalidArgumentException(
				"Jurnal tidak balance: total debit Rp " . number_format( $total_debit, 0, ',', '.' )
				. " ≠ total kredit Rp " . number_format( $total_credit, 0, ',', '.' ) . "."
			);
		}
		if ( $total_debit <= 0 ) {
			throw new \InvalidArgumentException( 'Total jurnal harus lebih dari nol.' );
		}
		return $resolved;
	}

	/**
	 * Tulis header + baris jurnal. Pemanggil bertanggung jawab atas
	 * transaksi, validasi balance, dan audit log.
	 *
	 * @param array<int, array{account_id:int, debit:int, credit:int}> $resolved
	 * @return array Baris jurnal ditambah kunci 'lines'.
	 */
	private function createJournal( string $ref_type, int $ref_id, string $date, array $resolved, string $description, int $created_by, ?int $reversal_of ): array {
		// Kunci periode (Slice C): penolakan di titik bersama post() dan
		// reverse() ini membuat jurnal sumber apa pun yang bertanggal di
		// periode terkunci gagal — dan karena exception tidak ditelan,
		// transaksi service sumbernya ikut rollback.
		$this->assertDateNotLocked( $date, $ref_type );

		$journal_no = $this->numbering->generate( 'journal' );

		$ok = $this->wpdb->insert( $this->t_journals, [
			'journal_no'   => $journal_no,
			'journal_date' => substr( $date, 0, 10 ),
			'ref_type'     => $ref_type,
			'ref_id'       => $ref_id,
			'description'  => $description !== '' ? $description : null,
			'reversal_of'  => $reversal_of,
			'created_by'   => $created_by,
		] );
		if ( $ok === false ) {
			throw SafeError::dbException( $this->wpdb, 'Gagal mencatat jurnal.' );
		}
		$journal_id = (int) $this->wpdb->insert_id;

		foreach ( $resolved as $line ) {
			$ok = $this->wpdb->insert( $this->t_lines, [
				'journal_id' => $journal_id,
				'account_id' => $line['account_id'],
				'debit'      => $line['debit'],
				'credit'     => $line['credit'],
			] );
			if ( $ok === false ) {
				throw SafeError::dbException( $this->wpdb, 'Gagal mencatat baris jurnal.' );
			}
		}

		$journal = $this->getJournal( $journal_id );
		if ( $journal === null ) {
			throw new \RuntimeException( 'Jurnal yang baru dicatat tidak ditemukan kembali.' );
		}
		return $journal;
	}

	// ── Kunci Periode (Slice C) ──────────────────────────────────────────────

	/**
	 * Tanggal tutup terbesar (period_end) dari sb_period_closes, atau null
	 * bila belum ada penutupan. Sengaja query langsung ke tabel — lihat
	 * catatan desain invariant 7 di docblock kelas (anti-sirkular).
	 */
	private function lockedThrough(): ?string {
		// T-08 (0.17.25): baca MENGUNCI (FOR UPDATE atas indeks
		// unik period_end), bukan MAX() snapshot. Penutupan
		// periode menyisipkan baris close di awal transaksinya;
		// posting jurnal bersamaan yang membaca di sini menunggu
		// penutupan commit/rollback lalu melihat period_end
		// terbaru — dan sebaliknya insert close menunggu posting
		// yang sedang berjalan commit, sehingga jurnal bertanggal
		// periode tertutup tidak bisa lolos sesudah saldo penutup
		// dihitung. Di luar transaksi (guard Rp0 mandiri) kunci
		// lepas seketika (autocommit) dan perilaku = cek biasa.
		$val = $this->wpdb->get_var(
			"SELECT period_end FROM {$this->t_period_closes} WHERE period_end >= '1970-01-01' ORDER BY period_end DESC LIMIT 1 FOR UPDATE"
		);
		return $val !== null && $val !== '' ? substr( (string) $val, 0, 10 ) : null;
	}

	/**
	 * Tolak transaksi bertanggal di periode terkunci — termasuk
	 * transaksi Rp0/tanpa jurnal (0.17.18). Service sumber yang
	 * jurnalnya kondisional (penjualan Rp0, GR Rp0, penyesuaian
	 * stok bernilai 0, kunci payroll bruto 0, kasbon) memanggil
	 * guard ini eksplisit agar kunci periode tidak bisa dilewati
	 * hanya karena tidak ada jurnal yang diposting.
	 *
	 * @throws \RuntimeException Bila tanggal <= tanggal tutup terakhir.
	 */
	public function assertPeriodOpen( string $date ): void {
		$this->assertDateNotLocked( $date, 'transaction' );
	}

	/**
	 * Tolak pembuatan jurnal yang tanggalnya masuk periode terkunci.
	 *
	 * @throws \RuntimeException Bila tanggal jurnal <= tanggal tutup terakhir.
	 */
	private function assertDateNotLocked( string $date, string $ref_type ): void {
		// Jurnal penutup sendiri dikecualikan: ia bertanggal period_end
		// yang justru sedang dikunci oleh penutupan yang membuatnya.
		if ( $ref_type === 'period_close' ) {
			return;
		}
		$locked = $this->lockedThrough();
		if ( $locked === null ) {
			return;
		}
		$date = substr( $date, 0, 10 );
		if ( $date <= $locked ) {
			throw new \RuntimeException(
				"Jurnal bertanggal {$date} ditolak: periode sampai {$locked} sudah ditutup (terkunci)."
			);
		}
	}
}
