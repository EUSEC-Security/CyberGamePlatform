/* =====================================================================
   Theme „classic“ – Aussehen und Verhalten wie CyberAdvent 2.0.0
   - feste Türchen-Reihenfolge von 2.0.0 (bei 24 Türchen), Türchen 24 doppelt breit
   - Deko-Symbole, Türknauf, „Heute!“-Schleife, 🔒/📖
   - Öffnen: Aufladen mit Goldschein + Funkeln (✦), dann schwingt die Tür auf, Sternen-Burst
   - Reiter (Kalender · So funktioniert's · Ausgewählte Lose) unter dem Titel wie in 2.0.0
   - Schneefall wie 2.0.0 (bis 140 Flocken)
   ===================================================================== */
(window.CAThemes = window.CAThemes || {}).classic = {
  // Schneefall wie 2.0.0: weiß, 0,6–3,2 px, langsam, leichtes Pendeln
  particles: { count: 140, colors: ['rgba(255,255,255,.85)'], size: [0.6, 3.2], speed: [0.3, 1.0], sway: 0.4, shape: 'dot' },
  // Sterne für richtige Antwort und Sternenregen beim Los (wie 2.0.0)
  burst: ['⭐', '✨', '🌟', '❄️', '💫'],

  // Reihenfolge der Türchen exakt wie in 2.0.0 (nur bei 24 Türchen; sonst Standard-Mischung)
  order(n) {
    return n === 24 ? [7, 15, 3, 20, 11, 1, 18, 9, 24, 5, 13, 22, 2, 16, 10, 6, 21, 14, 19, 4, 12, 23, 8, 17] : null;
  },

  // Seitenaufbau wie 2.0.0: Logos oben links/rechts, darunter Girlande, Titel, Untertitel, Organisation, Reiter
  count: 0,
  setup({ $, cfg }) {
    this.count = Number(cfg.count) || 0;
    const hero = $('.hero'), nav = $('.head-nav');
    if (hero && nav) {
      nav.classList.add('tabs');
      if (hero.classList.contains('hero-sub')) hero.append(nav);
      else { const st = $('#todayLine', hero); hero.insertBefore(nav, st || null); }
    }
  },

  decorate(tile, info) {
    const DECOS = ['❄️', '🎄', '⭐', '🔔', '🎁', '🕯️', '🔐', '🛡️'];
    tile.classList.add('v' + (info.index % 4));
    if (this.count === 24 && info.d === 24) tile.classList.add('big');   // wie 2.0.0: Türchen 24 doppelt breit
    const face = tile.querySelector('.tile-face');
    const d = document.createElement('span'); d.className = 'deco'; d.setAttribute('aria-hidden', 'true'); d.textContent = DECOS[info.index % DECOS.length];
    const k = document.createElement('span'); k.className = 'knob'; k.setAttribute('aria-hidden', 'true');
    face.append(d, k);
    const inside = tile.querySelector('.tile-inside');
    if (inside && !inside.firstChild) { const i = document.createElement('span'); i.className = 'iicon'; i.textContent = '✨'; inside.append(i); }
  },

  async open(tile, fx) {
    // Phase 1: Aufladen (Goldschein, Puls, Funkeln)
    const r = tile.getBoundingClientRect();
    tile.classList.add('activating');
    const layer = document.getElementById('fx');
    if (layer) {
      for (let i = 0; i < 8; i++) {
        const s = document.createElement('span'); s.className = 'twinkle'; s.textContent = '✦';
        s.style.left = (r.left + Math.random() * r.width) + 'px'; s.style.top = (r.top + Math.random() * r.height) + 'px';
        s.style.animationDelay = (Math.random() * 0.35) + 's';
        layer.append(s); setTimeout(() => s.remove(), 1100);
      }
    }
    await fx.wait(500);
    // Phase 2: Tür schwingt auf, warmer Lichtschein, Sternen-Burst
    tile.classList.add('opening', 'is-open');
    fx.burst(r.left + r.width / 2, r.top + r.height / 2, 18, ['⭐', '✨', '🌟', '❄️']);
    await fx.wait(700);
    tile.classList.remove('activating', 'opening');
  },

  close(tile) { tile.classList.remove('is-open', 'activating', 'opening'); },
};
