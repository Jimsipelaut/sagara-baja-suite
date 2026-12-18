<?php
namespace SagaraBaja\Modules\Sales\Repositories;

use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\SafeError;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * CustomerRepository
 *
 * CRUD master pelanggan. Tidak menyentuh tabel lain.
 * Semua query pakai $wpdb->prepare().
 */
class CustomerRepository {

	private \wpdb $wpdb;
	private string $table;

	public function __construct( \wpdb $wpdb ) {
		$this->wpdb  = $wpdb;
		$this->table = $wpdb->prefix . 'sb_customers';
	}

	/**
	 * Buat pelanggan baru. Kembalikan ID baris baru.
	 *
	 * @param array{code:string, name:string, phone?:string, address?:string, credit_limit?:int, notes?:string, is_special?:bool|int, discount_pct?:float} $data
	 * @throws \InvalidArgumentException jika code atau name kosong, atau code sudah ada,
	 *                                   atau persentase diskon di luar 0–100.
	 * @throws \RuntimeException jika INSERT gagal.
	 */
	public function create( array $data ): int {
		$code = trim( $data['code'] ?? '' );
		$name = trim( $data['name'] ?? '' );

		if ( $code === '' ) {
			throw new \InvalidArgumentException( 'Kode pelanggan wajib diisi.' );
		}
		if ( $name === '' ) {
			throw new \InvalidArgumentException( 'Nama pelanggan wajib diisi.' );
		}

		[ $is_special, $discount_pct ] = self::normalizeSpecial( $data );
		$credit_limit = self::normalizeCreditLimit( $data['credit_limit'] ?? 0 );

		$existing = $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT id FROM {$this->table} WHERE code = %s LIMIT 1", $code )
		);
		if ( $existing ) {
			throw new \InvalidArgumentException( "Kode pelanggan '{$code}' sudah digunakan." );
		}

		$result = $this->wpdb->insert( $this->table, [
			'code'         => $code,
			'name'         => $name,
			'phone'        => $data['phone']        ?? null,
			'address'      => $data['address']      ?? null,
			'credit_limit' => $credit_limit,
			'notes'        => $data['notes']        ?? null,
			'is_special'   => $is_special,
			'discount_pct' => $discount_pct,
		] );

		if ( $result === false ) {
			throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan pelanggan.' );
		}

		// Tangkap insert_id SEKARANG: ChangeLog/DataVersion di bawah
		// menulis option (INSERT wp_options) yang menimpa insert_id —
		// tanpa ini, daftar cepat 0.17.0 mengembalikan ID option.
		$new_id = (int) $this->wpdb->insert_id;

		ChangeLog::note( 'sales', "Pelanggan baru ditambahkan: {$name}." );
		DataVersion::bump( 'sales' );
		return $new_id;
	}

	/**
	 * Hasilkan kode pelanggan otomatis berikutnya: 'PLG-' + nomor urut
	 * 4 digit dari kode PLG terbesar yang sudah ada (PLG-0001, PLG-0002, …).
	 * Dipakai daftar cepat (0.17.0) agar kasir tidak perlu mengarang kode.
	 */
	public function generateCode(): string {
		$rows = $this->wpdb->get_results(
			"SELECT code FROM {$this->table} WHERE code LIKE 'PLG-%'",
			ARRAY_A
		);
		$max = 0;
		foreach ( (array) $rows as $row ) {
			if ( preg_match( '/^PLG-(\d+)$/', (string) ( $row['code'] ?? '' ), $m ) ) {
				$max = max( $max, (int) $m[1] );
			}
		}
		return 'PLG-' . str_pad( (string) ( $max + 1 ), 4, '0', STR_PAD_LEFT );
	}

	/**
	 * Daftar cepat pelanggan baru (0.17.0) — jalur walk-in dari POS /
	 * form penjualan: nama, alamat, dan telepon WAJIB lengkap; kode
	 * dibuat otomatis. Mengembalikan ID pelanggan baru agar langsung
	 * terpilih untuk penjualan semasa.
	 *
	 * Daftar cepat SELALU membuat pelanggan BIASA (0.17.2): pelanggan
	 * baru tidak pernah masuk suggestion/pemilih pelanggan khusus —
	 * jenis khusus hanya ditetapkan lewat master pelanggan.
	 *
	 * @param array{name:string, address:string, phone:string} $data
	 * @throws \InvalidArgumentException jika nama/alamat/telepon kosong.
	 */
	public function createQuick( array $data ): int {
		$name    = trim( (string) ( $data['name'] ?? '' ) );
		$address = trim( (string) ( $data['address'] ?? '' ) );
		$phone   = trim( (string) ( $data['phone'] ?? '' ) );

		if ( $name === '' ) {
			throw new \InvalidArgumentException( 'Nama pelanggan wajib diisi.' );
		}
		if ( $address === '' ) {
			throw new \InvalidArgumentException( 'Alamat pelanggan wajib diisi — semua pembeli harus punya alamat lengkap.' );
		}
		if ( $phone === '' ) {
			throw new \InvalidArgumentException( 'Telepon pelanggan wajib diisi.' );
		}

		// Kode otomatis; bila balapan dengan pendaftaran lain sampai
		// kode bentrok, coba lagi dengan kode berikutnya (maks 3 kali).
		$last_exception = null;
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			try {
				return $this->create( [
					'code'    => $this->generateCode(),
					'name'    => $name,
					'address' => $address,
					'phone'   => $phone,
				] );
			} catch ( \InvalidArgumentException $e ) {
				$last_exception = $e;
				if ( stripos( $e->getMessage(), 'sudah digunakan' ) === false ) {
					throw $e;
				}
			}
		}
		throw $last_exception ?? new \RuntimeException( 'Gagal membuat kode pelanggan otomatis.' );
	}

	/**
	 * Ambil pelanggan berdasarkan ID. Null jika tidak ditemukan.
	 */
	public function find( int $id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE id = %d", $id ),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Ambil pelanggan berdasarkan Kode. Null jika tidak ditemukan.
	 */
	public function findByCode( string $code ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->table} WHERE code = %s", $code ),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Daftar pelanggan aktif, bisa disaring nama/kode dan jenis.
	 *
	 * @param string $type 'all' | 'regular' | 'special' — 'special' hanya
	 *                     mengembalikan pelanggan khusus (dipakai tabel
	 *                     Pelanggan Khusus + pemilih khusus; pelanggan
	 *                     baru dari daftar cepat tidak pernah muncul di sini).
	 * @return array[]
	 */
	public function list( string $search = '', int $limit = 50, int $offset = 0, string $type = 'all' ): array {
		$type_filter = '';
		if ( $type === 'special' ) {
			$type_filter = ' AND is_special = 1';
		} elseif ( $type === 'regular' ) {
			$type_filter = ' AND is_special = 0';
		}

		if ( $search !== '' ) {
			$like = '%' . $this->wpdb->esc_like( $search ) . '%';
			return (array) $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT * FROM {$this->table}
					 WHERE is_active = 1{$type_filter} AND (name LIKE %s OR code LIKE %s)
					 ORDER BY name ASC LIMIT %d OFFSET %d",
					$like, $like, $limit, $offset
				),
				ARRAY_A
			);
		}

		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE is_active = 1{$type_filter} ORDER BY name ASC LIMIT %d OFFSET %d",
				$limit, $offset
			),
			ARRAY_A
		);
	}

	/**
	 * Perbarui data pelanggan. Kembalikan jumlah baris yang berubah.
	 *
	 * @param array{name?:string, phone?:string, address?:string, credit_limit?:int, notes?:string, is_active?:int, is_special?:bool|int, discount_pct?:float} $data
	 * @throws \InvalidArgumentException jika name kosong atau persentase
	 *                                   diskon di luar 0–100.
	 */
	public function update( int $id, array $data ): int {
		$name = trim( $data['name'] ?? '' );
		if ( $name === '' ) {
			throw new \InvalidArgumentException( 'Nama pelanggan wajib diisi.' );
		}

		$payload = [ 'name' => $name ];
		if ( isset( $data['phone'] ) )        $payload['phone']        = $data['phone'];
		if ( isset( $data['address'] ) )      $payload['address']      = $data['address'];
		if ( isset( $data['credit_limit'] ) ) $payload['credit_limit'] = self::normalizeCreditLimit( $data['credit_limit'] );
		if ( isset( $data['notes'] ) )        $payload['notes']        = $data['notes'];
		if ( isset( $data['is_active'] ) )    $payload['is_active']    = (int) $data['is_active'];
		if ( isset( $data['is_special'] ) || isset( $data['discount_pct'] ) ) {
			$current = $this->find( $id );
			[ $is_special, $discount_pct ] = self::normalizeSpecial( array_merge(
				[
					'is_special'   => (int) ( $current['is_special'] ?? 0 ),
					'discount_pct' => (float) ( $current['discount_pct'] ?? 0 ),
				],
				$data
			) );
			$payload['is_special']   = $is_special;
			$payload['discount_pct'] = $discount_pct;
		}

		// 0.17.14 (T10): kegagalan tulis tidak boleh senyap — tanpa
		// ini update yang gagal SQL tetap mengirim notifikasi
		// "berhasil" (skema tertinggal adalah pemicu khasnya).
		// false = error SQL; 0 = tidak ada baris berubah (bukan error).
		$result = $this->wpdb->update( $this->table, $payload, [ 'id' => $id ] );
		if ( $result === false ) {
			throw SafeError::dbException( $this->wpdb, 'Gagal mengubah data pelanggan.' );
		}

		ChangeLog::note( 'sales', "Data pelanggan {$name} diubah." );
		DataVersion::bump( 'sales' );
		return (int) $result;
	}

	// RENDAH Batch B (0.17.39): batas kredit negatif mustahil —
	// tolak di server, jangan simpan diam-diam.
	private static function normalizeCreditLimit( mixed $value ): int {
		$limit = (int) $value;
		if ( $limit < 0 ) {
			throw new \InvalidArgumentException( 'Batas kredit tidak boleh negatif.' );
		}
		return $limit;
	}

	/**
	 * Normalisasi jenis + persentase diskon pelanggan khusus.
	 *
	 * Aturan: persentase hanya bermakna bila is_special = 1; pelanggan
	 * biasa selalu 0%. Persentase di luar 0–100 ditolak.
	 *
	 * @return array{0:int, 1:float} [is_special, discount_pct]
	 * @throws \InvalidArgumentException jika persentase di luar 0–100.
	 */
	public static function normalizeSpecial( array $data ): array {
		$is_special   = ! empty( $data['is_special'] ) ? 1 : 0;
		$discount_pct = (float) ( $data['discount_pct'] ?? 0 );
		if ( $is_special === 0 ) {
			$discount_pct = 0.0;
		} elseif ( $discount_pct < 0 || $discount_pct > 100 ) {
			throw new \InvalidArgumentException( 'Persentase diskon pelanggan mitra harus 0–100%.' );
		}
		return [ $is_special, $discount_pct ];
	}

	/**
	 * Gerbang otorisasi jenis khusus/Mitra (0.17.13, K4 audit logika
	 * 8 Des 2026): menetapkan pelanggan menjadi khusus/Mitra, memindah
	 * jenisnya, atau mengubah persen diskonnya hanya boleh pemegang
	 * capability sb_manage_special_customers (Owner/Admin). Kasir
	 * (sb_process_sale) tetap boleh membuat/mengubah data dasar
	 * pelanggan biasa dan mengedit pelanggan Mitra yang sudah ada
	 * SELAMA jenis + persennya tidak berubah (form mengembalikan nilai
	 * yang sama).
	 *
	 * @param array|null $current Baris pelanggan saat ini; null = buat baru.
	 * @throws \InvalidArgumentException bila perubahan khusus tanpa capability.
	 */
	public static function assertSpecialChangeAllowed( ?array $current, int $is_special, float $discount_pct, bool $can_manage_special ): void {
		if ( $can_manage_special ) {
			return;
		}
		[ $new_special, $new_pct ] = self::normalizeSpecial( [
			'is_special'   => $is_special,
			'discount_pct' => $discount_pct,
		] );
		$cur_special = (int) ( $current['is_special'] ?? 0 );
		$cur_pct     = $cur_special === 1 ? (float) ( $current['discount_pct'] ?? 0 ) : 0.0;
		if ( $new_special === $cur_special && abs( $new_pct - $cur_pct ) < 0.0001 ) {
			return;
		}
		throw new \InvalidArgumentException(
			'Menetapkan pelanggan Mitra atau mengubah diskon mitranya hanya boleh Owner/Admin. '
			. 'Minta Owner/Admin yang mengubah jenis/diskon pelanggan ini.'
		);
	}

	/**
	 * Gerbang otorisasi batas kredit (T-02 audit menyeluruh
	 * Naufal, 0.17.23): menetapkan/mengubah credit_limit hanya
	 * boleh pemegang sb_manage_special_customers (Owner/Admin) —
	 * pola yang sama dengan jenis Mitra/diskon (K4). Kasir tetap
	 * boleh membuat/mengubah data dasar pelanggan SELAMA batas
	 * kreditnya tidak berubah (form mengembalikan nilai yang
	 * sama; pelanggan baru dari kasir selalu limit 0).
	 *
	 * @param array|null $current Baris pelanggan saat ini; null = buat baru.
	 * @throws \InvalidArgumentException bila perubahan limit tanpa capability.
	 */
	public static function assertCreditLimitChangeAllowed( ?array $current, int $new_limit, bool $can_manage_special ): void {
		if ( $can_manage_special ) {
			return;
		}
		$cur_limit = max( 0, (int) ( $current['credit_limit'] ?? 0 ) );
		if ( max( 0, $new_limit ) === $cur_limit ) {
			return;
		}
		throw new \InvalidArgumentException(
			'Menetapkan atau mengubah batas kredit pelanggan hanya boleh Owner/Admin. '
			. 'Minta Owner/Admin yang mengubah batas kredit pelanggan ini.'
		);
	}

	/**
	 * Non-aktifkan pelanggan (soft delete). Data tidak dihapus.
	 */
	public function deactivate( int $id ): void {
		$current = $this->find( $id );
		$result = WriteGuard::mustSucceed(
			$this->wpdb->update( $this->table, [ 'is_active' => 0 ], [ 'id' => $id ] ),
			$this->wpdb,
			'Gagal menonaktifkan pelanggan'
		);
		if ( $result > 0 ) {
			ChangeLog::note( 'sales', 'Pelanggan ' . (string) ( $current['name'] ?? "#{$id}" ) . ' dinonaktifkan.' );
			DataVersion::bump( 'sales' );
		}
	}
}
