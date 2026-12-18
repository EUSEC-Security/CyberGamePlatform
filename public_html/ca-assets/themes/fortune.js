/* Theme „fortune“: Glückskekse zerbrechen in zwei Hälften und geben einen Zettel frei. */
(window.CAThemes = window.CAThemes || {}).fortune = {
  particles: { count: 45, colors: ['rgba(255,214,130,.55)', 'rgba(255,255,255,.5)', 'rgba(220,60,60,.45)'], size: [1, 3], speed: [0.2, 0.6], sway: 0.6, shape: 'dot' },
  burst: ['🥠', '✨', '⭐', '🏮'],
  decorate(tile, info) {
    tile.classList.add('v' + (info.index % 3));
    const face = tile.querySelector('.tile-face');
    for (const side of ['l', 'r']) {
      const s = document.createElement('span'); s.className = 'half ' + side; s.setAttribute('aria-hidden', 'true');
      face.prepend(s);
    }
  },
  async open(tile, fx) {
    tile.classList.add('is-charging');
    await fx.wait(450);
    const r = tile.getBoundingClientRect();
    tile.classList.remove('is-charging');
    tile.classList.add('is-open', 'is-opening');
    fx.burst(r.left + r.width / 2, r.top + r.height / 2, 14);
    await fx.wait(700);
  },
  close(tile) { tile.classList.remove('is-open', 'is-opening'); },
};
