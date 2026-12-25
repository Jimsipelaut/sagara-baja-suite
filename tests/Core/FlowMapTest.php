<?php
namespace SagaraBaja\Tests\Core;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Frontend\FlowMapFrontend;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;

/**
 * 0.17.64 — halaman "Peta Alur" gaya n8n (Owner/Admin saja):
 * diagram node + pipa animasi aliran data antar akun/peran.
 * Tes membuktikan gerbang perannya, node/pipa lengkap dan saling
 * terhubung, render berisi diagram + daftar aliran, dan tile
 * dashboard hanya untuk Owner/Admin.
 */
class FlowMapTest {

	public function run(): void {
		$this->test_gate_owner_admin_only();
		$this->test_nodes_and_edges_complete();
		$this->test_render_diagram_and_denied();
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_logged_in'] = false;
	}

	private function loginCaps( array $caps, int $userId = 1 ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps'] = array_fill_keys( $caps, true );
		$GLOBALS['_mock_current_user_id'] = $userId;
	}

	private function roleCaps( string $role ): array {
		return array_keys( array_filter( Roles::get_role_definitions()[ $role ]['caps'] ) );
	}

	private function test_gate_owner_admin_only(): void {
		$defs = Roles::get_role_definitions();
		assert( ! empty( $defs[ Roles::ROLE_OWNER ]['caps'][ Capabilities::VIEW_FLOW_MAP ] ), 'Owner wajib memegang sb_view_flow_map.' );
		assert( ! empty( $defs[ Roles::ROLE_ADMIN ]['caps'][ Capabilities::VIEW_FLOW_MAP ] ), 'Admin wajib memegang sb_view_flow_map.' );
		foreach ( [ Roles::ROLE_CASHIER, Roles::ROLE_MARKETING, Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE, Roles::ROLE_EMPLOYEE, Roles::ROLE_DRIVER, Roles::ROLE_KENEK ] as $role ) {
			assert( empty( $defs[ $role ]['caps'][ Capabilities::VIEW_FLOW_MAP ] ), "{$role} tidak boleh membuka Peta Alur." );
		}
		$this->loginCaps( $this->roleCaps( Roles::ROLE_ADMIN ), 5 );
		$keys = array_column( AppShell::nav_items(), 'key' );
		assert( in_array( 'peta-alur', $keys, true ), 'Nav Peta Alur tampil untuk Admin.' );
		$this->loginCaps( $this->roleCaps( Roles::ROLE_MARKETING ), 2 );
		$keys = array_column( DashboardFrontend::tiles_for_current_user(), 'key' );
		assert( ! in_array( 'peta-alur', $keys, true ), 'Nav Peta Alur tidak tampil untuk Marketing.' );
		assert( SyncEngine::fragment_caps( 'flowmap' ) === [ 'sb_view_flow_map' ], 'Fragmen flowmap digerbang sb_view_flow_map.' );
		echo "  [PASS] test_flow_map_gate_owner_admin_only\n";
	}

	private function test_nodes_and_edges_complete(): void {
		$nodes = FlowMapFrontend::nodes();
		foreach ( [ 'konsumen', 'marketing', 'kasir', 'ramdan', 'supplier', 'stok', 'jurnal', 'penggajian' ] as $key ) {
			assert( isset( $nodes[ $key ] ), "Node {$key} hilang dari Peta Alur." );
			assert( $nodes[ $key ]['tasks'] !== [] && $nodes[ $key ]['desc'] !== '', "Node {$key} wajib berisi tugas + penjelasan." );
		}
		$edges = FlowMapFrontend::edges();
		assert( count( $edges ) >= 12, 'Pipa Peta Alur minimal 12 aliran.' );
		$connected = [];
		foreach ( $edges as $edge ) {
			assert( isset( $nodes[ $edge['from'] ], $nodes[ $edge['to'] ] ), "Pipa {$edge['from']}->{$edge['to']} menunjuk node tidak dikenal." );
			assert( $edge['label'] !== '', 'Setiap pipa wajib berlabel data yang mengalir.' );
			$connected[ $edge['from'] ] = true;
			$connected[ $edge['to'] ] = true;
		}
		foreach ( array_keys( $nodes ) as $key ) {
			assert( ! empty( $connected[ $key ] ), "Node {$key} tidak terhubung pipa mana pun." );
		}
		echo "  [PASS] test_flow_map_nodes_edges_complete\n";
	}

	private function test_render_diagram_and_denied(): void {
		$this->loginCaps( $this->roleCaps( Roles::ROLE_ADMIN ), 5 );
		$html = FlowMapFrontend::render_fragment( [] );
		foreach ( [ 'Peta Alur', 'Marketing (2 orang)', 'Kasir (1 orang)', 'Ramdan (Owner)', 'sb-flow-pipe', 'animateMotion', 'uang lunas', 'minta approve', 'gaji + bonus' ] as $needle ) {
			assert( str_contains( $html, $needle ), "Render Peta Alur harus berisi: {$needle}" );
		}
		assert( substr_count( $html, 'class="sb-flow-node"' ) === 8, 'Diagram harus merender 8 node.' );
		// 0.17.65 kerapihan: node grid sejajar (bukan kanvas 1180px kepotong),
		// pipa digambar JS dari posisi node nyata, label digeser anti-tumpuk.
		assert( str_contains( $html, 'grid-template-columns:repeat(4' ), 'Node Peta Alur harus grid 4 kolom sejajar.' );
		assert( ! str_contains( $html, '1180' ), 'Kanvas tetap 1180px yang kepotong harus hilang.' );
		assert( str_contains( $html, 'getBoundingClientRect' ), 'Pipa harus digambar dari posisi node nyata.' );
		foreach ( FlowMapFrontend::nodes() as $node ) {
			assert( $node['col'] >= 1 && $node['col'] <= 4 && $node['row'] >= 1 && $node['row'] <= 3, 'Posisi grid node di luar 4x3.' );
		}
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/sb-frontend.css' );
		assert( str_contains( $css, '0.17.65 Kerapihan' ), 'CSS kerapihan 0.17.65 harus ada.' );
		assert( str_contains( $css, '.sb-brand-logo { width: 34px' ), 'Logo header harus kecil 34px.' );
		assert( str_contains( $css, 'clamp(16px, 4vw, 36px)' ), 'Margin container harus penuh aman tepi.' );
		// 0.17.66 akar logo raksasa/menu polos: slug + shortcode Peta Alur
		// (dan Uji Otomatis) wajib terdaftar agar CSS aplikasi + kanvas termuat.
		assert( in_array( 'sb_flow_map', \SagaraBaja\Core\Frontend\FrontendAssets::shortcodes(), true ), 'sb_flow_map wajib memicu CSS aplikasi.' );
		assert( in_array( 'peta-alur', \SagaraBaja\Core\Frontend\FrontendAssets::page_slugs(), true ), 'Slug peta-alur wajib memicu CSS aplikasi.' );
		assert( in_array( 'sb_self_test', \SagaraBaja\Core\Frontend\FrontendAssets::shortcodes(), true ), 'sb_self_test wajib memicu CSS aplikasi.' );
		assert( in_array( 'uji-otomatis', \SagaraBaja\Core\Frontend\FrontendAssets::page_slugs(), true ), 'Slug uji-otomatis wajib memicu CSS aplikasi.' );
		$post = (object) [ 'post_name' => 'peta-alur', 'post_content' => '[sb_flow_map]' ];
		assert( \SagaraBaja\Core\Frontend\FrontendAssets::post_needs_assets( $post ), 'Halaman peta-alur wajib butuh aset aplikasi.' );
		// 0.17.67 audit UI/UX: satu lebar penuh sama semua halaman,
		// tidak ada container sempit/khusus yang memadatkan isi ke tengah.
		assert( str_contains( $css, '0.17.67 Audit UI/UX' ), 'CSS audit UI/UX 0.17.67 harus ada.' );
		assert( str_contains( $css, 'max-width: 1280px' ), 'Lebar container seragam 1280px.' );
		foreach ( [ 'SalesFrontend', 'StockFrontend', 'PurchasingFrontend', 'HrFrontend', 'PayrollFrontend', 'ReportsFrontend', 'SettingsFrontend', 'ScanFrontend', 'FlowMapFrontend' ] as $cls ) {
			$found = array_merge( glob( dirname( __DIR__, 2 ) . '/core/*/' . $cls . '.php' ) ?: [], glob( dirname( __DIR__, 2 ) . '/core/*/Frontend/' . $cls . '.php' ) ?: [], glob( dirname( __DIR__, 2 ) . '/modules/*/Frontend/' . $cls . '.php' ) ?: [] );
			foreach ( $found as $file ) {
				$src = (string) file_get_contents( $file );
				assert( ! str_contains( $src, 'max-width:1100px;margin' ), "{$cls} masih container inline 1100px." );
				assert( ! str_contains( $src, 'sb-container-narrow' ), "{$cls} masih container sempit." );
				assert( ! str_contains( $src, 'sb-container-wide' ), "{$cls} masih container khusus." );
			}
		}
		assert( str_contains( $html, 'font-size:17px' ), 'Judul node Peta Alur harus besar terbaca.' );
		foreach ( FlowMapFrontend::edges() as $edge ) {
			assert( strlen( $edge['label'] ) <= 18, "Label pipa terlalu panjang: {$edge['label']}" );
		}
		// 0.17.68 label pipa di lapisan atas + POS selebar halaman lain.
		assert( str_contains( $html, 'data-sb-flowmap-labels' ), 'Label pipa wajib lapisan SVG terpisah di atas node.' );
		assert( str_contains( $html, 'z-index:3' ), 'Lapisan label pipa harus paling atas (z-index 3).' );
		assert( str_contains( $html, 'sb-flow-pipe-label-bg' ), 'Label pipa wajib latar pill solid.' );
		assert( str_contains( $html, 'pipa ORTOGONAL siku rapi' ), 'Pipa Peta Alur harus ortogonal siku, bukan kurva menyilang.' );
		assert( ! str_contains( $html, "' C'" ), 'Kurva bezier pipa lama harus hilang.' );
		assert( str_contains( $html, "' H'+mx+' V'" ), 'Pipa siku horizontal-vertikal harus ada.' );
		assert( FlowMapFrontend::nodes()['ramdan']['row'] === 2, 'Ramdan di baris tengah mengikuti alur.' );
		foreach ( FlowMapFrontend::edges() as $edge ) {
			assert( ! ( $edge['from'] === 'marketing' && $edge['to'] === 'penggajian' ), 'Pipa silang jauh marketing->penggajian harus dibuang.' );
			assert( in_array( $edge['route'], [ 'elbow', 'top1', 'top2', 'bottom' ], true ), 'Rute pipa tidak dikenal.' );
		}
		$pos = (string) file_get_contents( dirname( __DIR__, 2 ) . '/modules/sales/Frontend/PosFrontend.php' );
		assert( str_contains( $pos, 'max-width:none;margin:0;background:#f4f6f8' ), 'POS lebar penuh terang (0.18.5, user: sempit menyulitkan).' );
		assert( str_contains( $css, '0.17.68 Label pipa' ), 'CSS 0.17.68 harus ada.' );
		$this->loginCaps( $this->roleCaps( Roles::ROLE_CASHIER ), 4 );
		$denied = FlowMapFrontend::render_fragment( [] );
		assert( str_contains( $denied, 'Akses Ditolak' ) && ! str_contains( $denied, 'sb-flow-node' ), 'Halaman Peta Alur menolak Kasir.' );
		echo "  [PASS] test_flow_map_render_and_denied\n";
	}
}
