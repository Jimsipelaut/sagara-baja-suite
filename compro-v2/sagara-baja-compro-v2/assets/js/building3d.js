/* =====================================================================
   Bangunan 3D "Dari Fondasi Sampai Atap" (2.2.0) — Three.js.
   Gedung rangka baja prosedural dari geometri sederhana; enam grup
   komponen sama dengan label 01–06 dan kategori katalog produk.json:
   penulangan, profil, pipa, plat, atap, aksesoris.
   Kamera dasar mengikuti scroll halaman (GSAP ScrollTrigger scrub).
   Scroll roda/seret di atas preview menjadi orbit manual dan tidak
   menggulir halaman; scroll di luar preview tetap menggulir halaman.
   Komponen aktif ter-highlight sinkron label, klik komponen
   memfilter katalog (lewat window.__sbBld dari script.js).
   Fallback: tanpa WebGL / prefers-reduced-motion / CDN gagal,
   file ini tidak melakukan apa-apa dan SVG lama tetap tampil.
   Performa: pixelRatio dibatasi, geometri ringan (±200 mesh),
   render berhenti saat di luar layar / tab tersembunyi.
   ===================================================================== */
(function () {
  'use strict';
  var stage = document.querySelector('[data-bld]');
  var holder = document.querySelector('[data-bld-canvas]');
  if (!stage || !holder || typeof window.THREE === 'undefined') return;
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

  var test = document.createElement('canvas');
  var gl = null;
  try { gl = test.getContext('webgl2') || test.getContext('webgl'); } catch (e) { gl = null; }
  if (!gl) return;

  var THREE = window.THREE;
  var ORDER = ['penulangan', 'pipa', 'profil', 'plat', 'atap', 'aksesoris']; // urutan katalog

  var renderer;
  try {
    renderer = new THREE.WebGLRenderer({ antialias: Math.min(window.devicePixelRatio || 1, 2) < 1.5, alpha: true, powerPreference: 'high-performance' });
  } catch (e) { return; }
  var smallScreen = Math.min(window.innerWidth, window.innerHeight) < 760;
  renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, smallScreen ? 1.25 : 1.5));
  renderer.shadowMap.enabled = true;
  if ('toneMapping' in renderer && THREE.ACESFilmicToneMapping) { renderer.toneMapping = THREE.ACESFilmicToneMapping; renderer.toneMappingExposure = 1.25; }
  renderer.shadowMap.type = THREE.PCFSoftShadowMap;
  if ('outputColorSpace' in renderer && THREE.SRGBColorSpace) {
    renderer.outputColorSpace = THREE.SRGBColorSpace;
  }
  renderer.domElement.setAttribute('aria-hidden', 'true');
  holder.appendChild(renderer.domElement);
  stage.classList.add('is-3d');

  var scene = new THREE.Scene();
  scene.fog = new THREE.Fog(0x141416, 30, 58);

  var camera = new THREE.PerspectiveCamera(42, 1.4, 0.1, 100);

  /* ---------- Pencahayaan dramatis hitam–merah–abu ---------- */
  scene.add(new THREE.HemisphereLight(0xe8eef6, 0x2a2a2a, 1.0));
  var key = new THREE.DirectionalLight(0xffffff, 2.9);
  key.position.set(10, 16, 9);
  key.castShadow = true;
  key.shadow.mapSize.set(smallScreen ? 512 : 1024, smallScreen ? 512 : 1024);
  key.shadow.camera.left = -12; key.shadow.camera.right = 12;
  key.shadow.camera.top = 12; key.shadow.camera.bottom = -12;
  key.shadow.camera.far = 45;
  key.shadow.bias = -0.0004;
  scene.add(key);
  var rim = new THREE.DirectionalLight(0x1256c4, 1.6); // rim biru dari belakang-kiri
  rim.position.set(-12, 7, -10);
  scene.add(rim);
  var fill = new THREE.DirectionalLight(0xbcd2ea, 0.95);
  fill.position.set(-8, 5, 12);
  scene.add(fill);

  /* ---------- Material baja per grup (kloning agar highlight mandiri) ---------- */
  function steel(color, rough, metal) {
    return new THREE.MeshStandardMaterial({
      color: color, roughness: rough, metalness: metal,
      emissive: 0x000000, emissiveIntensity: 1, transparent: true
    });
  }
  var MAT = {
    penulangan: steel(0x8f8f8f, 0.95, 0.05),   // beton + besi beton
    profil: steel(0xb9c0c7, 0.34, 0.88),       // WF/H-Beam
    pipa: steel(0xd3d8dd, 0.26, 0.92),         // galvanis mengkilap
    plat: steel(0x9aa1a8, 0.45, 0.85),         // plat/deck
    atap: steel(0xc7ccd1, 0.4, 0.8),           // spandek
    aksesoris: steel(0xe8e8e8, 0.3, 0.9)       // baut
  };
  var MAT_DARK = { // varian gelap per grup (hollow hitam, plat hitam, kaca kusen)
    penulangan: steel(0x5c5c5c, 0.6, 0.7),
    pipa: steel(0x2b2b2e, 0.5, 0.75),
    plat: steel(0x3a3d40, 0.55, 0.8),
    atap: steel(0x6e747a, 0.5, 0.8)
  };
  var MAT_GLASS = new THREE.MeshStandardMaterial({
    color: 0x8fb6cc, roughness: 0.12, metalness: 0.4,
    transparent: true, opacity: 0.28, emissive: 0x000000
  });

  var groups = {};
  ORDER.forEach(function (cat) {
    groups[cat] = new THREE.Group();
    groups[cat].userData.cat = cat;
    scene.add(groups[cat]);
  });

  /* ---------- Pembantu geometri ---------- */
  var V3 = function (x, y, z) { return new THREE.Vector3(x, y, z); };
  function box(cat, mat, w, h, d, x, y, z, rx, ry, rz) {
    var m = new THREE.Mesh(new THREE.BoxGeometry(w, h, d), mat);
    m.position.set(x, y, z);
    m.rotation.set(rx || 0, ry || 0, rz || 0);
    m.castShadow = true; m.receiveShadow = true;
    groups[cat].add(m);
    return m;
  }
  function beamBetween(cat, mat, a, b, thick, depth) {
    var dir = V3(b.x - a.x, b.y - a.y, b.z - a.z);
    var len = dir.length();
    var m = new THREE.Mesh(new THREE.BoxGeometry(thick, len, depth || thick), mat);
    m.position.copy(a).add(b).multiplyScalar(0.5);
    m.quaternion.setFromUnitVectors(V3(0, 1, 0), dir.normalize());
    m.castShadow = true; m.receiveShadow = true;
    groups[cat].add(m);
    return m;
  }
  function cylBetween(cat, mat, a, b, r) {
    var dir = V3(b.x - a.x, b.y - a.y, b.z - a.z);
    var len = dir.length();
    var m = new THREE.Mesh(new THREE.CylinderGeometry(r, r, len, 10), mat);
    m.position.copy(a).add(b).multiplyScalar(0.5);
    m.quaternion.setFromUnitVectors(V3(0, 1, 0), dir.normalize());
    m.castShadow = true; m.receiveShadow = true;
    groups[cat].add(m);
    return m;
  }
  function cyl(cat, mat, r, h, x, y, z, rx, rz) {
    var m = new THREE.Mesh(new THREE.CylinderGeometry(r, r, h, 14), mat);
    m.position.set(x, y, z);
    m.rotation.set(rx || 0, 0, rz || 0);
    m.castShadow = true; m.receiveShadow = true;
    groups[cat].add(m);
    return m;
  }
  /* Balok I sederhana: badan + dua sayap, sepanjang sumbu Y lokal. */
  function iBeam(cat, mat, a, b, h, w) {
    var g = new THREE.Group();
    var len = a.distanceTo(b);
    [[0.07, h, 0], [w, 0.07, h / 2], [w, 0.07, -h / 2]].forEach(function (s) {
      var m = new THREE.Mesh(new THREE.BoxGeometry(s[0] === 0.07 ? 0.07 : w, len, s[0] === 0.07 ? h : 0.07), mat);
      if (s[0] !== 0.07) m.position.z = s[2];
      m.castShadow = true; m.receiveShadow = true;
      g.add(m);
    });
    g.position.copy(a).add(b).multiplyScalar(0.5);
    g.quaternion.setFromUnitVectors(V3(0, 1, 0),
      V3(b.x - a.x, b.y - a.y, b.z - a.z).normalize());
    groups[cat].add(g);
    return g;
  }

  /* Dimensi gedung: lebar X 12, dalam Z 8, tepi atap Y 5, bubungan Y 7. */
  var XS = [-6, 0, 6], ZS = [-4, 4], EAVE = 5, RIDGE = 7;

  /* ---------- Tanah ---------- */
  var ground = new THREE.Mesh(
    new THREE.PlaneGeometry(60, 60),
    new THREE.MeshStandardMaterial({ color: 0x232326, roughness: 1, metalness: 0 })
  );
  ground.rotation.x = -Math.PI / 2;
  ground.position.y = -0.02;
  ground.receiveShadow = true;
  scene.add(ground);
  var grid = new THREE.GridHelper(40, 40, 0x1256c4, 0x1a2436);
  grid.position.y = 0.001;
  grid.material.transparent = true;
  grid.material.opacity = 0.5;
  scene.add(grid);

  /* ---------- 01 Fondasi: cakar ayam, penulangan, wiremesh ---------- */
  (function () {
    var cat = 'penulangan';
    // Pelat lantai beton + wiremesh di atasnya
    box(cat, MAT[cat], 13.4, 0.22, 9.4, 0, 0.11, 0);
    for (var gx = -6; gx <= 6.01; gx += 1) {
      box(cat, MAT_DARK[cat], 0.045, 0.045, 8.6, gx, 0.26, 0);
    }
    for (var gz = -4; gz <= 4.01; gz += 1) {
      box(cat, MAT_DARK[cat], 12.6, 0.045, 0.045, 0, 0.3, gz);
    }
    XS.forEach(function (x) {
      ZS.forEach(function (z) {
        // Tapak cakar ayam berundak
        box(cat, MAT[cat], 1.7, 0.34, 1.7, x, 0.39, z);
        box(cat, MAT[cat], 1.15, 0.34, 1.15, x, 0.72, z);
        // Sangkar besi beton menjulang dari tapak
        [[-0.3, -0.3], [0.3, -0.3], [-0.3, 0.3], [0.3, 0.3]].forEach(function (o) {
          cylBetween(cat, MAT_DARK[cat], V3(x + o[0], 0.55, z + o[1]), V3(x + o[0], 1.75, z + o[1]), 0.035);
        });
        [0.85, 1.2, 1.55].forEach(function (y) { // ring/sengkang
          box(cat, MAT_DARK[cat], 0.68, 0.04, 0.04, x, y, z - 0.3);
          box(cat, MAT_DARK[cat], 0.68, 0.04, 0.04, x, y, z + 0.3);
          box(cat, MAT_DARK[cat], 0.04, 0.04, 0.68, x - 0.3, y, z);
          box(cat, MAT_DARK[cat], 0.04, 0.04, 0.68, x + 0.3, y, z);
        });
      });
    });
  })();

  /* ---------- 02 Rangka baja profil: kolom, rafter, gording, bracing ---------- */
  (function () {
    var cat = 'profil';
    XS.forEach(function (x) {
      ZS.forEach(function (z) {
        iBeam(cat, MAT[cat], V3(x, 0.85, z), V3(x, EAVE, z), 0.42, 0.3); // kolom WF
      });
      // Rafter miring ke bubungan (portal frame)
      iBeam(cat, MAT[cat], V3(x, EAVE, -4), V3(x, RIDGE, 0), 0.4, 0.28);
      iBeam(cat, MAT[cat], V3(x, EAVE, 4), V3(x, RIDGE, 0), 0.4, 0.28);
      // Balok pengikat antar kolom depan-belakang di ketinggian deck
      beamBetween(cat, MAT[cat], V3(x, 2.72, -4), V3(x, 2.72, 4), 0.24, 0.34);
    });
    // Balok tepi memanjang + gording atap
    ZS.forEach(function (z) {
      beamBetween(cat, MAT[cat], V3(-6, EAVE, z), V3(6, EAVE, z), 0.26, 0.36);
      beamBetween(cat, MAT[cat], V3(-6, 2.72, z), V3(6, 2.72, z), 0.2, 0.3);
    });
    for (var i = 1; i <= 4; i++) {
      var t = i / 5, y = EAVE + (RIDGE - EAVE) * t, z = 4 * (1 - t);
      beamBetween(cat, MAT[cat], V3(-6.2, y, z), V3(6.2, y, z), 0.13, 0.18);
      beamBetween(cat, MAT[cat], V3(-6.2, y, -z), V3(6.2, y, -z), 0.13, 0.18);
    }
    beamBetween(cat, MAT[cat], V3(-6.2, RIDGE, 0), V3(6.2, RIDGE, 0), 0.16, 0.2);
    // Bracing silang dinding samping + belakang (siku)
    [[-6, -4], [6, 4]].forEach(function (c) {
      var x = c[0];
      cylBetween(cat, MAT[cat], V3(x, 0.9, -4), V3(x, EAVE - 0.2, 4), 0.045);
      cylBetween(cat, MAT[cat], V3(x, 0.9, 4), V3(x, EAVE - 0.2, -4), 0.045);
    });
    cylBetween(cat, MAT[cat], V3(-6, 0.9, -4), V3(0, EAVE - 0.2, -4), 0.045);
    cylBetween(cat, MAT[cat], V3(0, 0.9, -4), V3(-6, EAVE - 0.2, -4), 0.045);
    cylBetween(cat, MAT[cat], V3(0, 0.9, -4), V3(6, EAVE - 0.2, -4), 0.045);
    cylBetween(cat, MAT[cat], V3(6, 0.9, -4), V3(0, EAVE - 0.2, -4), 0.045);
  })();

  /* ---------- 03 Pipa & hollow: kusen jendela/pintu, pipa tegak ---------- */
  (function () {
    var cat = 'pipa';
    function frame(cx, cy, z, w, h, mat) {
      var t = 0.09;
      box(cat, mat, w, t, t, cx, cy + h / 2, z);
      box(cat, mat, w, t, t, cx, cy - h / 2, z);
      box(cat, mat, t, h, t, cx - w / 2, cy, z);
      box(cat, mat, t, h, t, cx + w / 2, cy, z);
      box(cat, mat, t * 0.8, h, t * 0.8, cx, cy, z);
      box(cat, mat, w, t * 0.8, t * 0.8, cx, cy, z);
      var glass = new THREE.Mesh(new THREE.PlaneGeometry(w - 0.1, h - 0.1), MAT_GLASS);
      glass.position.set(cx, cy, z);
      groups[cat].add(glass);
    }
    // Kusen hollow galvanis di dinding depan (lantai atas + bawah)
    [-3, 3].forEach(function (cx) {
      frame(cx, 3.95, 4.02, 4.4, 1.7, MAT[cat]);
      frame(cx, 1.55, 4.02, 4.4, 1.9, MAT_DARK[cat]);
    });
    // Kusen dinding samping kanan
    [-2, 2].forEach(function (cz) {
      var t = 0.09;
      box(cat, MAT[cat], t, t, 3, 6.02, 4.8, cz);
      box(cat, MAT[cat], t, t, 3, 6.02, 3.1, cz);
      box(cat, MAT[cat], t, 1.7, t, 6.02, 3.95, cz - 1.5);
      box(cat, MAT[cat], t, 1.7, t, 6.02, 3.95, cz + 1.5);
      box(cat, MAT[cat], t * 0.8, 1.7, t * 0.8, 6.02, 3.95, cz);
    });
    // Pipa galvanis tegak (talang turun) + pipa mendatar di bubungan samping
    cyl(cat, MAT[cat], 0.11, EAVE, 6.45, EAVE / 2, 4.45);
    cyl(cat, MAT[cat], 0.11, 0.9, 6.45, 0.25, 4.85, Math.PI / 3.2);
    cylBetween(cat, MAT[cat], V3(-6.3, EAVE + 0.15, 4.45), V3(6.45, EAVE + 0.15, 4.45), 0.09);
    // Tumpukan pipa cadangan di samping gedung
    [[0, 0.14], [0.3, 0.14], [0.15, 0.4]].forEach(function (o) {
      cyl(cat, MAT[cat], 0.14, 5.2, -8.1 + o[0], o[1], 1.6, 0, Math.PI / 2);
    });
  })();

  /* ---------- 04 Plat & lantai deck: mezzanine bondek + tumpukan plat ---------- */
  (function () {
    var cat = 'plat';
    box(cat, MAT[cat], 12.3, 0.16, 8.3, 0, 2.86, 0); // pelat deck
    for (var x = -5.7; x <= 5.71; x += 0.6) { // rusuk bondek di tepi depan
      box(cat, MAT_DARK[cat], 0.22, 0.2, 0.1, x, 2.72, 4.16);
    }
    // Plat bordes sebagai bordes tangga kecil di depan
    box(cat, MAT_DARK[cat], 2.2, 0.1, 1.1, -4.6, 1.42, 4.85);
    box(cat, MAT_DARK[cat], 2.2, 0.1, 1.1, -4.6, 0.72, 5.5);
    // Tumpukan plat eser di yard
    for (var i = 0; i < 5; i++) {
      box(cat, i % 2 ? MAT_DARK[cat] : MAT[cat], 3.2, 0.07, 1.8,
        8.3 + (i % 2) * 0.06, 0.12 + i * 0.09, -1.4, 0, (i - 2) * 0.02);
    }
  })();

  /* ---------- 05 Atap spandek + rangka baja ringan ---------- */
  (function () {
    var cat = 'atap';
    var slope = Math.atan2(RIDGE - EAVE, 4.6);
    var len = Math.hypot(RIDGE - EAVE, 4.6) + 0.5;
    [1, -1].forEach(function (s) {
      var cy = (EAVE + RIDGE) / 2 + 0.16, cz = s * 2.28;
      box(cat, MAT[cat], 13.2, 0.07, len, 0, cy, cz, s * slope);
      // Rusuk spandek memanjang mengikuti kemiringan
      for (var x = -6.3; x <= 6.31; x += 0.7) {
        var rib = box(cat, MAT_DARK[cat], 0.09, 0.09, len - 0.1, x, cy + 0.06, cz, s * slope);
        rib.position.y += Math.cos(slope) * 0.03;
      }
      // Lisplang tepi
      box(cat, MAT_DARK[cat], 13.2, 0.22, 0.06, 0, EAVE - 0.02, s * 4.62);
    });
    // Bubungan
    cyl(cat, MAT_DARK[cat], 0.17, 13.2, 0, RIDGE + 0.2, 0, 0, Math.PI / 2);
    // Rangka baja ringan (truss) terlihat di ujung kiri-kanan
    [-6.45, 6.45].forEach(function (x) {
      cylBetween(cat, MAT[cat], V3(x, EAVE + 0.05, -4.4), V3(x, RIDGE + 0.12, 0), 0.05);
      cylBetween(cat, MAT[cat], V3(x, EAVE + 0.05, 4.4), V3(x, RIDGE + 0.12, 0), 0.05);
      cylBetween(cat, MAT[cat], V3(x, EAVE + 0.05, -4.4), V3(x, EAVE + 0.05, 4.4), 0.05);
      [-2.9, -1.45, 0, 1.45, 2.9].forEach(function (z) {
        var topY = RIDGE + 0.12 - Math.abs(z) / 4.4 * (RIDGE - EAVE + 0.07);
        cylBetween(cat, MAT[cat], V3(x, EAVE + 0.05, z), V3(x, topY, z), 0.035);
      });
    });
  })();

  /* ---------- 06 Aksesoris: baut sambungan + titik las ---------- */
  (function () {
    var cat = 'aksesoris';
    var boltGeo = new THREE.CylinderGeometry(0.085, 0.085, 0.14, 6);
    var sparkGeo = new THREE.SphereGeometry(0.07, 10, 8);
    function bolt(x, y, z, rx, rz) {
      var m = new THREE.Mesh(boltGeo, MAT[cat]);
      m.position.set(x, y, z);
      m.rotation.set(rx || 0, 0, rz || 0);
      m.castShadow = true;
      groups[cat].add(m);
    }
    XS.forEach(function (x) {
      ZS.forEach(function (z) {
        bolt(x, EAVE - 0.05, z + (z > 0 ? 0.3 : -0.3), Math.PI / 2);   // sambungan kolom-rafter
        bolt(x, 2.72, z + (z > 0 ? 0.28 : -0.28), Math.PI / 2);        // sambungan balok deck
        bolt(x - 0.32, 0.95, z, 0, Math.PI / 2);                        // angkur tapak
        bolt(x + 0.32, 0.95, z, 0, Math.PI / 2);
      });
      var s = new THREE.Mesh(sparkGeo, MAT[cat]); // titik las bubungan
      s.position.set(x, RIDGE + 0.05, 0);
      groups[cat].add(s);
    });
    // Gulungan kawat las + batang las di yard
    var coil = new THREE.Mesh(new THREE.TorusGeometry(0.42, 0.13, 10, 28), MAT[cat]);
    coil.position.set(7.9, 0.45, 3.4);
    coil.rotation.y = 0.5;
    coil.castShadow = true;
    groups[cat].add(coil);
    for (var i = 0; i < 4; i++) {
      cylBetween(cat, MAT[cat], V3(7.2 + i * 0.09, 0.06, 4.6), V3(8.5 + i * 0.09, 0.06, 4.15), 0.028);
    }
  })();

  /* ---------- Status highlight sinkron label ---------- */
  var activeCat = null;
  function applyState() {
    var aktif = ORDER.indexOf(activeCat);
    ORDER.forEach(function (cat, i) {
      var mats = [MAT[cat], MAT_DARK[cat]].filter(Boolean);
      mats.forEach(function (m) {
        if (aktif === -1) {           // belum ada aktif: semua tampil penuh
          m.opacity = 1; m.emissive.setHex(0x000000); m.depthWrite = true;
        } else if (i === aktif) {     // aktif: penuh + pijar merah
          m.opacity = 1; m.emissive.setHex(0x2f7de1); m.emissiveIntensity = 0.38; m.depthWrite = true;
        } else if (i < aktif) {       // sudah dilewati: penuh, netral
          m.opacity = 1; m.emissive.setHex(0x000000); m.depthWrite = true;
        } else {                      // belum: hantu transparan
          m.opacity = 0.13; m.emissive.setHex(0x000000); m.depthWrite = false;
        }
      });
      groups[cat].traverse(function (o) {
        if (o.isMesh) o.castShadow = aktif === -1 || i <= aktif;
      });
    });
    MAT_GLASS.opacity = aktif === -1 || ORDER.indexOf('pipa') <= aktif ? 0.28 : 0.06;
    MAT_GLASS.depthWrite = false;
  }
  applyState();

  /* ---------- Kamera scroll halaman + orbit manual ---------- */
  var progress = 0, progressTarget = 0;
  var orbitYaw = 0, orbitYawTarget = 0, orbitVelocity = 0;
  var orbitPitch = 0, orbitPitchTarget = 0;
  var dragState = null;
  var camPos = V3(0, 8, 20), camTarget = V3(0, 2.6, 0);
  function clampOrbitPitch(value) {
    return Math.max(-0.38, Math.min(0.48, value));
  }
  function desiredCamera(p, outPos, outTarget) {
    var az = -0.68 + p * 1.36 + orbitYaw;            // dasar -39° → +39°, lalu orbit bebas
    var radius = 20.5 - Math.sin(p * Math.PI) * 3.2; // mendekat di tengah
    var height = 6.4 + p * 4.6 + orbitPitch * 7;     // naik fondasi → atap / seret vertikal
    height = Math.max(3.6, Math.min(13.2, height));
    outPos.set(Math.sin(az) * radius, height, Math.cos(az) * radius);
    outTarget.set(0, Math.max(1.2, Math.min(4.4, 1.5 + p * 2.3 + orbitPitch * 1.4)), 0);
  }
  desiredCamera(0, camPos, camTarget);

  var hasGsap = typeof window.gsap !== 'undefined' &&
    typeof window.ScrollTrigger !== 'undefined';
  if (hasGsap) {
    window.gsap.registerPlugin(window.ScrollTrigger);
    window.ScrollTrigger.create({
      trigger: '.building', start: 'top 75%', end: 'bottom 45%',
      onUpdate: function (self) { progressTarget = self.progress; }
    });
  }

  /* ---------- Ukuran & render loop (pause di luar layar) ---------- */
  function resize() {
    var w = holder.clientWidth || 800;
    var h = holder.clientHeight || Math.round(w * 0.68);
    renderer.setSize(w, h, false);
    camera.aspect = w / h;
    camera.updateProjectionMatrix();
  }
  resize();
  if ('ResizeObserver' in window) new ResizeObserver(resize).observe(holder);
  else window.addEventListener('resize', resize);

  var visible = false, raf = null;
  var tmpPos = V3(0, 0, 0), tmpTarget = V3(0, 0, 0);
  function frame() {
    raf = null;
    if (!visible || document.hidden) return;
    progress += (progressTarget - progress) * 0.07; // damping halus
    if (!dragState && Math.abs(orbitVelocity) > 0.00001) {
      orbitYawTarget += orbitVelocity;
      orbitVelocity *= 0.94; // inersia sesudah roda/seret dilepas
    }
    orbitYaw += (orbitYawTarget - orbitYaw) * 0.11;
    orbitPitch += (orbitPitchTarget - orbitPitch) * 0.11;
    desiredCamera(progress, tmpPos, tmpTarget);
    camPos.lerp(tmpPos, 0.08);
    camTarget.lerp(tmpTarget, 0.08);
    camera.position.copy(camPos);
    camera.lookAt(camTarget);
    renderer.render(scene, camera);
    raf = requestAnimationFrame(frame);
  }
  function kick() { if (visible && raf === null) raf = requestAnimationFrame(frame); }
  if ('IntersectionObserver' in window) {
    new IntersectionObserver(function (entries) {
      visible = entries[0].isIntersecting;
      kick();
    }, { threshold: 0.05 }).observe(holder);
  } else { visible = true; kick(); }
  document.addEventListener('visibilitychange', kick);

  /* ---------- Klik / hover komponen ---------- */
  var ray = new THREE.Raycaster();
  var pointer = new THREE.Vector2();
  function catAt(e) {
    var r = renderer.domElement.getBoundingClientRect();
    pointer.x = ((e.clientX - r.left) / r.width) * 2 - 1;
    pointer.y = -((e.clientY - r.top) / r.height) * 2 + 1;
    ray.setFromCamera(pointer, camera);
    var hits = ray.intersectObjects(ORDER.map(function (c) { return groups[c]; }), true);
    for (var i = 0; i < hits.length; i++) {
      var o = hits[i].object;
      while (o && !o.userData.cat) o = o.parent;
      if (o) return o.userData.cat;
    }
    return null;
  }
  function markOrbited() {
    holder.classList.add('has-orbited');
    kick();
  }

  /* Roda di atas bangunan = orbit. Listener non-passive pada holder
     menghentikan scroll bawaan dan Lenis; di luar holder tidak ada
     handler ini, jadi halaman tetap menggulir normal. */
  holder.addEventListener('wheel', function (e) {
    e.preventDefault();
    e.stopPropagation();
    var unit = e.deltaMode === 1 ? 16 : (e.deltaMode === 2 ? holder.clientHeight : 1);
    var delta = (e.deltaY + e.deltaX) * unit;
    if (!delta) return;
    delta = Math.max(-180, Math.min(180, delta));
    orbitVelocity = 0;
    orbitYawTarget += delta * 0.0022;
    markOrbited();
  }, { passive: false });

  /* Seret mouse/sentuh = orbit. touch-action:none pada canvas
     memastikan gerakan di bangunan tidak menjadi scroll halaman. */
  renderer.domElement.addEventListener('pointerdown', function (e) {
    if (e.pointerType === 'mouse' && e.button !== 0) return;
    dragState = {
      id: e.pointerId,
      startX: e.clientX,
      startY: e.clientY,
      lastX: e.clientX,
      lastY: e.clientY,
      moved: 0
    };
    orbitVelocity = 0;
    holder.classList.add('is-dragging');
    try { renderer.domElement.setPointerCapture(e.pointerId); } catch (err) {}
  });
  renderer.domElement.addEventListener('pointermove', function (e) {
    if (dragState && e.pointerId === dragState.id) {
      var dx = e.clientX - dragState.lastX;
      var dy = e.clientY - dragState.lastY;
      dragState.lastX = e.clientX;
      dragState.lastY = e.clientY;
      dragState.moved = Math.max(dragState.moved,
        Math.hypot(e.clientX - dragState.startX, e.clientY - dragState.startY));
      if (dragState.moved > 3) {
        e.preventDefault();
        orbitYawTarget += dx * 0.008;
        orbitPitchTarget = clampOrbitPitch(orbitPitchTarget + dy * 0.0035);
        orbitVelocity = Math.max(-0.09, Math.min(0.09, dx * 0.0016));
        markOrbited();
      }
      return;
    }
    if (e.pointerType !== 'mouse') return;
    var cat = catAt(e);
    renderer.domElement.style.cursor = cat ? 'pointer' : '';
    if (cat && window.__sbBld) window.__sbBld.markOn(cat);
  });
  function endDrag(e, allowClick) {
    if (!dragState || e.pointerId !== dragState.id) return;
    var moved = dragState.moved;
    dragState = null;
    holder.classList.remove('is-dragging');
    try { renderer.domElement.releasePointerCapture(e.pointerId); } catch (err) {}
    if (!allowClick || moved > 8) return; // seret, bukan klik komponen
    orbitVelocity = 0;
    var cat = catAt(e);
    if (cat && window.__sbBld) window.__sbBld.goCat(cat);
  }
  renderer.domElement.addEventListener('pointerup', function (e) { endDrag(e, true); });
  renderer.domElement.addEventListener('pointercancel', function (e) { endDrag(e, false); });

  /* ---------- Jembatan ke script.js ---------- */
  window.__sbBld3D = {
    setActive: function (cat) {
      if (cat === activeCat) return;
      activeCat = cat;
      applyState();
      kick();
    }
  };
  if (window.__sbBld && window.__sbBld.getActive) {
    window.__sbBld3D.setActive(window.__sbBld.getActive());
  }
})();
