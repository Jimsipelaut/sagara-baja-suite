<?php
namespace SagaraBaja\Modules\Inventory\Repositories;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\SafeError;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * Repository Master Kendaraan (0.17.3, Fase C):
 * pendataan kendaraan milik kantor beserta nomor platnya, dipakai
 * pemilih kendaraan di form surat jalan.
 *
 * Pola mengikuti MasterDataRepository::create_warehouse — validasi +
 * audit + ChangeLog + bump DataVersion('stock'). insert_id ditangkap
 * SEGERA setelah INSERT, sebelum AuditLogger/ChangeLog menulis
 * (pelajaran bug laten 0.17.0: penulisan log menimpa insert_id).
 */
class VehicleRepository {
    private \wpdb $wpdb;
    private string $table_vehicles;
    private string $table_notes;

    public function __construct( ?\wpdb $wpdb = null ) {
        global $wpdb;
        $this->wpdb = $wpdb ?? $GLOBALS['wpdb'];
        $prefix = $this->wpdb->prefix . SB_TABLE_PREFIX;
        $this->table_vehicles = $prefix . 'vehicles';
        $this->table_notes    = $prefix . 'delivery_notes';
    }

    /**
     * Semua kendaraan, urut nama. $active_only = true hanya yang aktif
     * (untuk pemilih di form surat jalan).
     */
    public function list( bool $active_only = false ): array {
        $rows = $this->wpdb->get_results( "SELECT * FROM {$this->table_vehicles} ORDER BY name ASC", ARRAY_A ) ?: [];
        if ( $active_only ) {
            $rows = array_values( array_filter( $rows, static fn ( $r ) => (int) ( $r['is_active'] ?? 1 ) === 1 ) );
        }
        return $rows;
    }

    /** @return array Kendaraan aktif saja, urut nama. */
    public function listActive(): array {
        return $this->list( true );
    }

    public function find( int $id ): ?array {
        $row = $this->wpdb->get_row(
            $this->wpdb->prepare( "SELECT * FROM {$this->table_vehicles} WHERE id = %d", $id ),
            ARRAY_A
        );
        return $row ?: null;
    }

    /**
     * Normalisasi plat ke bentuk kanonis "B 9413 FUD" (0.17.21,
     * RENDAH audit 8 Des 2026): huruf besar, tanda hubung/titik
     * dibuang, dan spasi disisipkan mengikuti pola plat Indonesia
     * (1-2 huruf wilayah, 1-4 angka, 0-3 huruf seri) — sehingga
     * "B9413FUD", "b-9413-fud", dan "B 9413 FUD" adalah plat yang
     * SAMA. Plat yang tidak mengikuti pola itu (mis. plat dinas
     * khusus) hanya dirapikan huruf besar + spasi tunggal.
     */
    public static function normalize_plate( string $plate ): string {
        $compact = (string) preg_replace( '/[^A-Z0-9]/', '', strtoupper( trim( $plate ) ) );
        if ( preg_match( '/^([A-Z]{1,2})([0-9]{1,4})([A-Z]{0,3})$/', $compact, $m ) ) {
            return trim( $m[1] . ' ' . $m[2] . ' ' . $m[3] );
        }
        $plate = strtoupper( trim( $plate ) );
        return (string) preg_replace( '/\s+/', ' ', $plate );
    }

    /**
     * ID kendaraan lain yang platnya sama sesudah normalisasi —
     * dibandingkan di PHP, bukan hanya SQL, agar baris lama yang
     * tersimpan sebelum normalisasi kanonis ("B9413FUD") tetap
     * terdeteksi duplikat. null bila tidak ada.
     */
    private function find_duplicate_plate( string $normalized_plate, ?int $except_id = null ): ?int {
        $rows = $this->wpdb->get_results(
            "SELECT id, plate_no FROM {$this->table_vehicles}",
            ARRAY_A
        ) ?: [];
        foreach ( $rows as $row ) {
            if ( $except_id !== null && (int) $row['id'] === $except_id ) {
                continue;
            }
            if ( self::normalize_plate( (string) $row['plate_no'] ) === $normalized_plate ) {
                return (int) $row['id'];
            }
        }
        return null;
    }

    public function create( string $name, string $type, string $plate_no ): int {
        $name  = trim( $name );
        $type  = trim( $type );
        $plate = self::normalize_plate( $plate_no );
        if ( $name === '' || $plate === '' ) {
            throw new \InvalidArgumentException( 'Nama kendaraan dan nomor plat wajib diisi.' );
        }
        if ( $this->find_duplicate_plate( $plate ) !== null ) {
            throw new \InvalidArgumentException( "Nomor plat '{$plate}' sudah terdaftar." );
        }
        $ok = $this->wpdb->insert( $this->table_vehicles, [
            'name'      => $name,
            'type'      => $type === '' ? null : $type,
            'plate_no'  => $plate,
            'is_active' => 1,
        ] );
        if ( $ok === false ) {
            throw SafeError::dbException( $this->wpdb, 'Gagal menyimpan kendaraan.' );
        }
        $id = (int) $this->wpdb->insert_id;
        AuditLogger::log( 'create_vehicle', 'vehicle', (string) $id, null, [ 'name' => $name, 'plate_no' => $plate ] );
        ChangeLog::note( 'stock', "Kendaraan '{$name}' ({$plate}) ditambahkan." );
        DataVersion::bump( 'stock' );
        return $id;
    }

    public function update( int $id, string $name, string $type, string $plate_no, bool $is_active ): void {
        $existing = $this->find( $id );
        if ( ! $existing ) {
            throw new \InvalidArgumentException( 'Kendaraan tidak ditemukan.' );
        }
        $name  = trim( $name );
        $type  = trim( $type );
        $plate = self::normalize_plate( $plate_no );
        if ( $name === '' || $plate === '' ) {
            throw new \InvalidArgumentException( 'Nama kendaraan dan nomor plat wajib diisi.' );
        }
        if ( $this->find_duplicate_plate( $plate, $id ) !== null ) {
            throw new \InvalidArgumentException( "Nomor plat '{$plate}' sudah dipakai kendaraan lain." );
        }
        $ok = $this->wpdb->update( $this->table_vehicles, [
            'name'      => $name,
            'type'      => $type === '' ? null : $type,
            'plate_no'  => $plate,
            'is_active' => $is_active ? 1 : 0,
        ], [ 'id' => $id ] );
        if ( $ok === false ) {
            throw SafeError::dbException( $this->wpdb, 'Gagal mengubah kendaraan.' );
        }
        AuditLogger::log( 'update_vehicle', 'vehicle', (string) $id, [ 'plate_no' => $existing['plate_no'] ], [ 'name' => $name, 'plate_no' => $plate, 'is_active' => $is_active ? 1 : 0 ] );
        ChangeLog::note( 'stock', "Kendaraan '{$name}' ({$plate}) diubah." );
        DataVersion::bump( 'stock' );
    }

    public function delete( int $id ): void {
        $existing = $this->find( $id );
        if ( ! $existing ) {
            throw new \InvalidArgumentException( 'Kendaraan tidak ditemukan.' );
        }
        $used = (int) $this->wpdb->get_var(
            $this->wpdb->prepare( "SELECT COUNT(*) FROM {$this->table_notes} WHERE vehicle_id = %d", $id )
        );
        if ( $used > 0 ) {
            throw new \RuntimeException( 'Kendaraan sudah dipakai surat jalan — nonaktifkan saja, jangan dihapus.' );
        }
        WriteGuard::mustAffect( $this->wpdb->delete( $this->table_vehicles, [ 'id' => $id ] ), $this->wpdb, 'Gagal menghapus kendaraan' );
        AuditLogger::log( 'delete_vehicle', 'vehicle', (string) $id, [ 'plate_no' => $existing['plate_no'] ], null );
        ChangeLog::note( 'stock', "Kendaraan '{$existing['plate_no']}' dihapus." );
        DataVersion::bump( 'stock' );
    }
}
