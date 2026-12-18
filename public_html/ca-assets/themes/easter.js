/* Theme „easter“ (Beispiel): Eier mit Muster brechen beim Öffnen auf, dazu fallen Blütenblätter. */
(window.CAThemes = window.CAThemes || {}).easter = {
  particles: { count: 50, colors: ['#ffd1dc', '#c9f2e3', '#e3dcff', '#fff1b8'], size: [2, 4.5], speed: [0.25, 0.7], sway: 0.9, shape: 'dot' },
  burst: ['🌸', '✨', '🐣', '🌼'],
  decorate(tile, info) {
    tile.classList.add('v' + (info.index % 4));
    const face = tile.querySelector('.tile-face');
    for (const part of ['top', 'bottom']) {
      const s = document.createElement('span'); s.className = 'shell ' + part; s.setAttribute('aria-hidden', 'true');
      face.prepend(s);
    }
  },
  async open(tile, fx) {
    tile.classList.add('is-charging');
    await fx.wait(500);
    const r = tile.getBoundingClientRect();
    tile.classList.remove('is-charging');
    tile.classList.add('is-open', 'is-opening');
    fx.burst(r.left + r.width / 2, r.top + r.height * 0.45, 16);
    await fx.wait(700);
  },
  close(tile) { tile.classList.remove('is-open', 'is-opening'); },
};
