/* Theme „advent“: Ornamente, Öffnungsanimation und Schneefall.
 * Schnittstelle für eigene Themes (z. B. themes/easter.js):
 *   particles: {count, colors[], size:[min,max], speed:[min,max], sway, shape:'dot'|'char', chars[]} oder null
 *   burst:     Zeichen für Funken beim Öffnen/Erfolg
 *   decorate(tile, info): Elemente zum Kästchen hinzufügen (info: {d, st, index})
 *   open(tile, fx): Promise – Öffnungsanimation; fx.burst(x, y, n), fx.wait(ms)
 */
(window.CAThemes = window.CAThemes || {}).advent = {
  particles: { count: 130, colors: ['rgba(255,255,255,.85)'], size: [0.6, 3.2], speed: [0.3, 1.0], sway: 0.4, shape: 'dot' },
  burst: ['⭐', '✨', '🌟', '❄️'],
  decorate(tile, info) {
    tile.classList.add('v' + (info.index % 4));
    const k = document.createElement('span'); k.className = 'knob'; k.setAttribute('aria-hidden', 'true');
    tile.querySelector('.tile-face').append(k);
  },
  async open(tile, fx) {
    tile.classList.add('is-charging');
    await fx.wait(480);
    const r = tile.getBoundingClientRect();
    tile.classList.remove('is-charging');
    tile.classList.add('is-open', 'is-opening');
    fx.burst(r.left + r.width / 2, r.top + r.height / 2, 18);
    await fx.wait(650);
  },
  close(tile) { tile.classList.remove('is-open', 'is-opening'); },
};
