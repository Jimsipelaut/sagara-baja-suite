<?php
namespace SagaraBaja\Core\Frontend;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Settings\SettingsRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * FlowMapFrontend — halaman "Peta Alur" gaya n8n (0.17.64).
 *
 * Shortcode: [sb_flow_map]
 * Halaman otomatis: /peta-alur/ (id tersimpan di option
 * 'sb_flow_map_page_id', dibuat idempoten via PageManager).
 *
 * Diagram node + pipa animasi aliran data antar akun/peran:
 * Konsumen → Marketing → Kasir → Ramdan → Supplier/Gudang →
 * Stok, Jurnal/Laporan/Laba, Penggajian. Klik node menyorot pipa
 * terkait + penjelasan singkat. Tanpa library berat: SVG + CSS +
 * sedikit JS inline. Hanya Owner/Admin (sb_view_flow_map).
 */
class FlowMapFrontend {

	public const PAGE_SLUG   = 'peta-alur';
	public const PAGE_OPTION = 'sb_flow_map_page_id';
	public const PAGE_TITLE  = 'Peta Alur';

	public static function register(): void {
		add_shortcode( 'sb_flow_map', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
	}

	public static function ensure_page(): int {
		return PageManager::ensure_page( self::PAGE_SLUG, self::PAGE_TITLE, '[sb_flow_map]', self::PAGE_OPTION );
	}

	public static function maybe_ensure_page(): void {
		if ( (int) get_option( self::PAGE_OPTION, 0 ) <= 0 ) {
			self::ensure_page();
		}
	}

	public static function page_url(): string {
		return PageManager::page_url( self::PAGE_OPTION, self::PAGE_SLUG );
	}

	/**
	 * Node diagram: peran/akun + tugas bahasa sederhana + posisi
	 * kanvas desktop (x,y sudut kiri atas, kanvas 1180×720).
	 *
	 * @return array<string,array{label:string,icon:string,x:int,y:int,tasks:string[],desc:string}>
	 */
	public static function nodes(): array {
		return [
			'konsumen'   => [
				'label' => 'Konsumen',
				'icon'  => '🧑',
				'x'     => 16,
				'y'     => 292,
				'tasks' => [ 'Pesan / beli barang', 'Bayar lunas di kasir', 'Terima barang + surat jalan' ],
				'desc'  => 'Konsumen beli lewat Marketing, bayar lunas ke Kasir, lalu terima barang dengan surat jalan (nama supir ditulis tangan).',
			],
			'marketing'  => [
				'label' => 'Marketing (2 orang)',
				'icon'  => '📣',
				'x'     => 252,
				'y'     => 96,
				'tasks' => [ 'Buat penjualan + nota/invoice', 'Buat PO ke supplier', 'Catat retur tukar barang', 'Tambah pelanggan baru' ],
				'desc'  => 'Marketing membuat penjualan dan PO punya sendiri saja. Diskon bebas asal tidak di bawah modal. Tidak lihat laba, tidak terima uang.',
			],
			'kasir'      => [
				'label' => 'Kasir (1 orang)',
				'icon'  => '🧾',
				'x'     => 492,
				'y'     => 96,
				'tasks' => [ 'Terima uang — harus lunas', 'Cetak nota/invoice/surat jalan', 'Scan QR absensi karyawan', 'Approve sementara PO/kasbon' ],
				'desc'  => 'Kasir menerima uang penjualan Marketing (tunai/transfer/QRIS, harus lunas), mencetak dokumen, melihat laba, dan scan absensi. Bila Ramdan tidak di tempat, kasir boleh approve sementara.',
			],
			'ramdan'     => [
				'label' => 'Ramdan (Owner)',
				'icon'  => '👑',
				'x'     => 492,
				'y'     => 436,
				'tasks' => [ 'Approve PO + kasbon', 'Atur harga modal + target/bonus', 'Terima barang, bayar supplier', 'Penggajian + semua laporan' ],
				'desc'  => 'Ramdan pegang semuanya: approve PO/kasbon, harga modal, target dan bonus Marketing, terima barang, bayar supplier, penggajian, dan dashboard lengkap.',
			],
			'supplier'   => [
				'label' => 'Supplier / Gudang',
				'icon'  => '🚚',
				'x'     => 252,
				'y'     => 436,
				'tasks' => [ 'Terima PO yang disetujui', 'Kirim barang ke gudang', 'Barang diterima Ramdan' ],
				'desc'  => 'Supplier mengirim barang sesuai PO yang sudah di-approve. Barang yang datang diterima dan dicatat Ramdan, lalu masuk stok.',
			],
			'stok'       => [
				'label' => 'Stok Barang',
				'icon'  => '📦',
				'x'     => 756,
				'y'     => 40,
				'tasks' => [ 'Berkurang saat penjualan terbit', 'Bertambah saat barang datang', 'Retur tukar: lama masuk, pengganti keluar' ],
				'desc'  => 'Stok berubah otomatis: penjualan mengurangi, penerimaan barang menambah, retur tukar menukar. Stok kurang membuat penjualan ditolak sistem.',
			],
			'jurnal'     => [
				'label' => 'Jurnal, Laporan & Laba',
				'icon'  => '📊',
				'x'     => 756,
				'y'     => 292,
				'tasks' => [ 'Uang masuk tercatat otomatis', 'Laba kotor & bersih', 'Piutang, kas & bank' ],
				'desc'  => 'Semua transaksi jadi jurnal otomatis. Laba kotor dan bersih hanya dilihat Kasir dan Ramdan.',
			],
			'penggajian' => [
				'label' => 'Penggajian',
				'icon'  => '💰',
				'x'     => 756,
				'y'     => 540,
				'tasks' => [ 'Gaji pokok + lembur', 'Bonus target Marketing', 'Slip gaji karyawan' ],
				'desc'  => 'Penggajian hanya dibuat Ramdan. Bonus Marketing dihitung dari persen kelebihan target, capaian dari penjualan lunas saja, lalu masuk gaji.',
			],
		];
	}

	/**
	 * Pipa aliran data antar node + label data yang mengalir.
	 *
	 * @return array<int,array{from:string,to:string,label:string}>
	 */
	public static function edges(): array {
		return [
			[ 'from' => 'konsumen', 'to' => 'marketing', 'label' => 'pesanan / beli barang' ],
			[ 'from' => 'marketing', 'to' => 'kasir', 'label' => 'nota/invoice + surat jalan' ],
			[ 'from' => 'konsumen', 'to' => 'kasir', 'label' => 'uang lunas' ],
			[ 'from' => 'marketing', 'to' => 'ramdan', 'label' => 'PO + kasbon minta approve' ],
			[ 'from' => 'ramdan', 'to' => 'supplier', 'label' => 'PO disetujui' ],
			[ 'from' => 'supplier', 'to' => 'stok', 'label' => 'barang datang' ],
			[ 'from' => 'marketing', 'to' => 'stok', 'label' => 'penjualan & retur tukar' ],
			[ 'from' => 'kasir', 'to' => 'jurnal', 'label' => 'uang masuk + laba' ],
			[ 'from' => 'ramdan', 'to' => 'jurnal', 'label' => 'modal, bayar supplier, laporan' ],
			[ 'from' => 'stok', 'to' => 'jurnal', 'label' => 'nilai stok & HPP' ],
			[ 'from' => 'kasir', 'to' => 'ramdan', 'label' => 'absensi karyawan (scan QR)' ],
			[ 'from' => 'marketing', 'to' => 'penggajian', 'label' => 'capaian lunas → bonus target' ],
			[ 'from' => 'ramdan', 'to' => 'penggajian', 'label' => 'gaji + atur target/bonus' ],
		];
	}

	public static function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( Capabilities::VIEW_FLOW_MAP ) ) {
			return self::render_denied_view();
		}
		SyncEngine::enqueue();
		return AppShell::page( 'peta-alur', 'flowmap', [], self::render_fragment( [] ) );
	}

	/**
	 * Fragmen modul 'flowmap' untuk mesin sinkron.
	 *
	 * @param array<string,mixed> $params
	 */
	public static function render_fragment( array $params ): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( Capabilities::VIEW_FLOW_MAP ) ) {
			return self::render_denied_view();
		}
		return AppShell::head( 'Peta Alur', self::page_url() ) . self::render_body();
	}

	/** Isi diagram (node + pipa + penjelasan). */
	public static function render_body(): string {
		$nodes = self::nodes();
		$edges = self::edges();
		$w     = 208; // lebar node desktop
		$h     = 132; // tinggi node desktop (perkiraan untuk titik pipa)

		ob_start();
		?>
		<div class="sb-flowmap" data-sb-flowmap>
			<p class="sb-flowmap-hint">Klik satu kotak untuk melihat data yang masuk dan keluar dari akun itu. Titik yang mengalir di pipa = data yang bergerak.</p>
			<div class="sb-flowmap-canvas">
				<svg class="sb-flowmap-pipes" viewBox="0 0 1180 720" preserveAspectRatio="none" aria-hidden="true">
					<defs>
						<marker id="sb-flow-arrow" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" orient="auto-start-reverse">
							<path d="M0,0 L10,5 L0,10 z" fill="#1256C4"></path>
						</marker>
					</defs>
					<?php foreach ( $edges as $i => $edge ) :
						$a  = $nodes[ $edge['from'] ];
						$b  = $nodes[ $edge['to'] ];
						$x1 = $a['x'] + $w;
						$y1 = $a['y'] + (int) ( $h / 2 );
						$x2 = $b['x'];
						$y2 = $b['y'] + (int) ( $h / 2 );
						if ( $x2 <= $x1 ) { // pipa mundur (mis. Ramdan → Supplier): keluar kiri, masuk kanan.
							$x1 = $a['x'];
							$x2 = $b['x'] + $w;
						}
						$mx   = (int) ( ( $x1 + $x2 ) / 2 );
						$path = "M{$x1},{$y1} C{$mx},{$y1} {$mx},{$y2} {$x2},{$y2}";
						?>
						<path class="sb-flow-pipe" data-from="<?php echo esc_attr( $edge['from'] ); ?>" data-to="<?php echo esc_attr( $edge['to'] ); ?>" d="<?php echo esc_attr( $path ); ?>" marker-end="url(#sb-flow-arrow)"></path>
						<circle class="sb-flow-dot" data-from="<?php echo esc_attr( $edge['from'] ); ?>" data-to="<?php echo esc_attr( $edge['to'] ); ?>" r="5">
							<animateMotion dur="<?php echo esc_attr( (string) ( 3 + ( $i % 4 ) ) ); ?>s" repeatCount="indefinite" path="<?php echo esc_attr( $path ); ?>"></animateMotion>
						</circle>
						<text class="sb-flow-pipe-label" data-from="<?php echo esc_attr( $edge['from'] ); ?>" data-to="<?php echo esc_attr( $edge['to'] ); ?>" x="<?php echo esc_attr( (string) $mx ); ?>" y="<?php echo esc_attr( (string) ( (int) ( ( $y1 + $y2 ) / 2 ) - 6 ) ); ?>" text-anchor="middle"><?php echo esc_html( $edge['label'] ); ?></text>
					<?php endforeach; ?>
				</svg>
				<?php foreach ( $nodes as $key => $node ) : ?>
					<button type="button" class="sb-flow-node" data-node="<?php echo esc_attr( $key ); ?>"
						data-desc="<?php echo esc_attr( $node['desc'] ); ?>"
						style="left:<?php echo esc_attr( (string) $node['x'] ); ?>px;top:<?php echo esc_attr( (string) $node['y'] ); ?>px;"
						aria-pressed="false">
						<span class="sb-flow-node-head"><span aria-hidden="true"><?php echo esc_html( $node['icon'] ); ?></span> <?php echo esc_html( $node['label'] ); ?></span>
						<?php foreach ( $node['tasks'] as $task ) : ?>
							<span class="sb-flow-node-task"><?php echo esc_html( $task ); ?></span>
						<?php endforeach; ?>
						<span class="sb-flow-port sb-flow-port-in" aria-hidden="true"></span>
						<span class="sb-flow-port sb-flow-port-out" aria-hidden="true"></span>
					</button>
				<?php endforeach; ?>
			</div>
			<div class="sb-flowmap-info" data-sb-flowmap-info aria-live="polite">
				<strong>Peta Alur Sagara Baja</strong> — konsumen beli ke Marketing, uang diterima Kasir, PO di-approve Ramdan. Klik kotak mana pun untuk penjelasan dan sorotan pipanya.
			</div>
			<ul class="sb-flowmap-list">
				<?php foreach ( $edges as $edge ) : ?>
					<li data-from="<?php echo esc_attr( $edge['from'] ); ?>" data-to="<?php echo esc_attr( $edge['to'] ); ?>">
						<strong><?php echo esc_html( $nodes[ $edge['from'] ]['label'] ); ?></strong>
						<span aria-hidden="true">→</span>
						<strong><?php echo esc_html( $nodes[ $edge['to'] ]['label'] ); ?></strong>
						: <?php echo esc_html( $edge['label'] ); ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<style>
				.sb-flowmap{font-family:sans-serif;color:#0f172a}
				.sb-flowmap-hint{color:#475569;font-size:14px;margin:0 0 12px}
				.sb-flowmap-canvas{position:relative;height:720px;background:#f8fafc radial-gradient(#cbd5e1 1.2px,transparent 1.2px);background-size:22px 22px;border:1px solid #dbeafe;border-radius:16px;overflow:hidden}
				.sb-flowmap-pipes{position:absolute;inset:0;width:100%;height:100%}
				.sb-flow-pipe{fill:none;stroke:#1256C4;stroke-width:2.5;stroke-dasharray:7 6;opacity:.55;animation:sb-flow-dash 1.2s linear infinite;transition:opacity .2s}
				.sb-flow-dot{fill:#FFC400;stroke:#1256C4;stroke-width:1.5;transition:opacity .2s}
				.sb-flow-pipe-label{font-size:12.5px;font-weight:600;fill:#0B3C8C;paint-order:stroke;stroke:#f8fafc;stroke-width:4px;transition:opacity .2s}
				@keyframes sb-flow-dash{to{stroke-dashoffset:-13}}
				.sb-flow-node{position:absolute;width:208px;min-height:132px;text-align:left;background:#fff;border:2px solid #1256C4;border-radius:14px;padding:12px 14px;cursor:pointer;box-shadow:0 4px 14px rgba(11,60,140,.12);transition:opacity .2s,box-shadow .2s,border-color .2s;font:inherit}
				.sb-flow-node:hover,.sb-flow-node:focus-visible{box-shadow:0 6px 20px rgba(11,60,140,.25);outline:none}
				.sb-flow-node.is-active{border-color:#FFC400;box-shadow:0 0 0 3px #FFC400,0 8px 22px rgba(11,60,140,.3)}
				.sb-flow-node-head{display:block;font-weight:800;color:#0B3C8C;font-size:15px;margin-bottom:6px}
				.sb-flow-node-task{display:block;font-size:12.5px;color:#334155;line-height:1.45}
				.sb-flow-node-task::before{content:"• ";color:#1256C4;font-weight:700}
				.sb-flow-port{position:absolute;top:50%;width:12px;height:12px;margin-top:-6px;border-radius:50%;background:#fff;border:3px solid #1256C4}
				.sb-flow-port-in{left:-8px}.sb-flow-port-out{right:-8px;background:#FFC400}
				.sb-flowmap.has-selection .sb-flow-pipe,.sb-flowmap.has-selection .sb-flow-dot,.sb-flowmap.has-selection .sb-flow-pipe-label,.sb-flowmap.has-selection .sb-flow-node,.sb-flowmap.has-selection .sb-flowmap-list li{opacity:.18}
				.sb-flowmap.has-selection .is-related{opacity:1}
				.sb-flowmap.has-selection .sb-flow-pipe.is-related{stroke-width:4}
				.sb-flowmap-info{margin-top:14px;background:#eff6ff;border:1px solid #bfdbfe;border-left:5px solid #FFC400;border-radius:12px;padding:14px 16px;font-size:15px;line-height:1.55}
				.sb-flowmap-list{margin:14px 0 0;padding:0;list-style:none;display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:8px}
				.sb-flowmap-list li{background:#fff;border:1px solid #dbeafe;border-radius:10px;padding:10px 12px;font-size:13.5px;transition:opacity .2s}
				@media (max-width:900px){
					.sb-flowmap-canvas{height:auto;padding:14px;display:flex;flex-direction:column;gap:26px}
					.sb-flowmap-pipes{display:none}
					.sb-flow-node{position:relative;left:auto!important;top:auto!important;width:100%;min-height:0}
					.sb-flow-node::after{content:"↓";position:absolute;left:50%;bottom:-24px;transform:translateX(-50%);color:#1256C4;font-weight:800;font-size:18px}
					.sb-flow-node:last-of-type::after{display:none}
					.sb-flow-port{display:none}
				}
				@media (prefers-reduced-motion:reduce){.sb-flow-pipe{animation:none}.sb-flow-dot{display:none}}
			</style>
			<script>
			(function(){
				var root=document.querySelector('[data-sb-flowmap]');
				if(!root||root.dataset.sbFlowReady){return;}
				root.dataset.sbFlowReady='1';
				var info=root.querySelector('[data-sb-flowmap-info]');
				var nodes=root.querySelectorAll('.sb-flow-node');
				nodes.forEach(function(node){
					node.addEventListener('click',function(){
						var key=node.getAttribute('data-node');
						var was=node.classList.contains('is-active');
						nodes.forEach(function(n){n.classList.remove('is-active');n.setAttribute('aria-pressed','false');});
						root.querySelectorAll('.is-related').forEach(function(el){el.classList.remove('is-related');});
						if(was){root.classList.remove('has-selection');return;}
						root.classList.add('has-selection');
						node.classList.add('is-active','is-related');
						node.setAttribute('aria-pressed','true');
						root.querySelectorAll('[data-from],[data-to]').forEach(function(el){
							if(el.getAttribute('data-from')===key||el.getAttribute('data-to')===key){el.classList.add('is-related');}
						});
						nodes.forEach(function(n){
							var k=n.getAttribute('data-node');
							root.querySelectorAll('.sb-flowmap-list li.is-related').forEach(function(li){
								if(li.getAttribute('data-from')===k||li.getAttribute('data-to')===k){n.classList.add('is-related');}
							});
						});
						info.innerHTML='<strong></strong> — ';
						info.querySelector('strong').textContent=node.querySelector('.sb-flow-node-head').textContent.trim();
						info.appendChild(document.createTextNode(node.getAttribute('data-desc')||''));
					});
				});
			})();
			</script>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_denied_view(): string {
		return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">'
			. esc_html__( 'Halaman Peta Alur hanya untuk Owner/Admin.', 'sagara-baja-suite' )
			. '</p><p><a href="' . esc_url( wp_logout_url( home_url() ) ) . '">Keluar (Logout)</a></p></div>';
	}

	private static function render_login_view(): string {
		$settings  = SettingsRepository::get_all();
		$login_url = wp_login_url( self::page_url() );
		ob_start();
		?>
		<div class="sb-app sb-auth-card" style="max-width:480px;margin:60px auto;padding:36px;background:#fff;border:1px solid #e2e8f0;border-radius:16px;text-align:center;font-family:sans-serif;color:#0f172a;box-shadow:0 10px 30px rgba(15,23,42,.08);">
			<div style="font-size:40px;margin-bottom:12px;">🗺️</div>
			<h2 style="margin:0 0 8px;font-size:22px;">Peta Alur — <?php echo esc_html( (string) ( $settings['store_name'] ?? '' ) ); ?></h2>
			<p style="margin:0 0 22px;color:#64748b;font-size:14px;">Silakan masuk dengan akun Owner/Admin untuk melihat peta alur.</p>
			<a href="<?php echo esc_url( $login_url ); ?>" style="display:inline-block;background:#1256C4;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;">Masuk (Login)</a>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
