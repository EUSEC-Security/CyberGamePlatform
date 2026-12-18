/* CyberAdvent – Frontend (Vanilla JS, keine Abhängigkeiten)
 * Texte:      ausschließlich aus der Sprachdatei (CFG.i18n)
 * Aussehen:   Theme (window.CAThemes[CFG.theme.name]) + Form (.shape-*)
 * Sicherheit: Datum, Antworten und Losziehung entscheidet ausschließlich der Server.
 */
(() => {
  'use strict';
  const CFG = JSON.parse(document.getElementById('ca-config').textContent);
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
  const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches || !CFG.animations;
  const THEME = Object.assign({ particles: null, burst: ['✨', '⭐', '💫'], decorate() {}, async open(tile, fx) { tile.classList.add('is-open'); await fx.wait(200); }, close(tile) { tile.classList.remove('is-open'); } },
    (window.CAThemes || {})[CFG.theme.name] || {});
  const t = (k, v = {}) => String(CFG.i18n[k] ?? k).replace(/\{(\w+)\}/g, (m, n) => (n in v ? String(v[n]) : m));
  const fmtDate = (iso, opts = { day: 'numeric', month: 'long' }) => {
    if (!iso) return '';
    try { return new Date(iso + 'T12:00:00Z').toLocaleDateString(CFG.locale, Object.assign({ timeZone: 'UTC' }, opts)); } catch (e) { return iso; }
  };
  let STATE = null, soundOn = false, busy = false, unsavedLos = null;

  /* ---------- Gerätemerker (nur Elementnummern, keine personenbezogenen Daten) ---------- */
  // Gespeichert wird je Element nur die Anzahl der auf diesem Gerät gezogenen Lose, z. B. {"5":1}.
  // CFG.marker_max: erlaubte Lose je Tag und Gerät (0 = Merker aus). Alte Liste [5,6] zählt als je 1.
  const MAXM = Math.max(0, Number(CFG.marker_max) || 0);
  const marker = {
    map() {
      if (!MAXM) return {};
      try {
        const v = JSON.parse(localStorage.getItem(CFG.storage_key) || '{}');
        if (Array.isArray(v)) { const o = {}; v.forEach(d => { o[d] = 1; }); return o; }
        return v && typeof v === 'object' ? v : {};
      } catch (e) { return {}; }
    },
    count(d) { return Number(marker.map()[d]) || 0; },
    add(d) { if (!MAXM) return; try { const m = marker.map(); m[d] = (Number(m[d]) || 0) + 1; localStorage.setItem(CFG.storage_key, JSON.stringify(m)); } catch (e) { /* ignorieren */ } },
    drawn(d) { return marker.count(d) > 0; },
    full(d) { return MAXM > 0 && marker.count(d) >= MAXM; },
    clear() { try { localStorage.removeItem(CFG.storage_key); } catch (e) { /* ignorieren */ } },
  };

  /* ---------- DOM-Helfer (kein innerHTML mit Daten) ---------- */
  function el(tag, attrs = {}, ...kids) {
    const n = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs)) {
      if (v === null || v === undefined || v === false) continue;
      if (k === 'class') n.className = v; else if (k === 'text') n.textContent = v;
      else if (k.startsWith('on')) n.addEventListener(k.slice(2), v); else n.setAttribute(k, v === true ? '' : v);
    }
    for (const c of kids.flat()) if (c !== null && c !== undefined) n.append(c.nodeType ? c : document.createTextNode(String(c)));
    return n;
  }
  const paragraphs = text => String(text).split(/\n\s*\n/).filter(Boolean).map(p => el('p', { text: p.trim() }));
  const sleep = ms => new Promise(r => setTimeout(r, ms));

  /* ---------- API ---------- */
  async function api(action, body = {}, extraHeaders = {}) {
    let res, data;
    try {
      res = await fetch(CFG.api + encodeURIComponent(action), { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CyberAdvent': '1', ...extraHeaders },
        body: JSON.stringify(Object.assign({ lang: CFG.lang }, body)), credentials: 'same-origin', cache: 'no-store' });
      data = await res.json();
    } catch (e) { throw Object.assign(new Error(t('net_error')), { code: 'net' }); }
    if (!res.ok || !data.ok) throw Object.assign(new Error(data && data.error ? data.error : t('unknown_error')), { code: data && data.err, status: res.status });
    return data;
  }

  let tt;
  function toast(msg, ms = 3400) { const x = $('#toast'); x.textContent = msg; x.classList.add('show'); clearTimeout(tt); tt = setTimeout(() => x.classList.remove('show'), ms); }

  /* ---------- Effekte (vom Theme nutzbar) ---------- */
  const fx = {
    wait: ms => (reduced ? Promise.resolve() : sleep(ms)),
    burst(x, y, n = 14, chars = THEME.burst) {
      if (reduced) return;
      for (let i = 0; i < n; i++) {
        const s = el('span', { class: 'spark', text: chars[i % chars.length] });
        const a = Math.random() * Math.PI * 2, r = 70 + Math.random() * 110;
        s.style.left = x + 'px'; s.style.top = y + 'px';
        s.style.setProperty('--dx', Math.cos(a) * r + 'px'); s.style.setProperty('--dy', Math.sin(a) * r + 'px');
        $('#fx').append(s); setTimeout(() => s.remove(), 1200);
      }
    },
    rain(n = 50, chars = THEME.burst) {
      if (reduced) return;
      for (let i = 0; i < n; i++) {
        const s = el('span', { class: 'rain', text: chars[i % chars.length] });
        s.style.left = Math.random() * innerWidth + 'px'; s.style.animationDelay = (Math.random() * 0.9) + 's';
        s.style.animationDuration = (1.6 + Math.random() * 1.4) + 's'; s.style.fontSize = (14 + Math.random() * 18) + 'px';
        $('#fx').append(s); setTimeout(() => s.remove(), 3600);
      }
    },
  };

  /* ---------- Ton (standardmäßig AUS, lokal per WebAudio) ---------- */
  let actx = null;
  function chime(big, freq) {
    if (!soundOn) return;
    try {
      actx = actx || new (window.AudioContext || window.webkitAudioContext)();
      (freq ? [freq] : big ? [784, 988, 1175, 1568] : [1175, 1568]).forEach((f, i) => {
        const o = actx.createOscillator(), g = actx.createGain(), s = actx.currentTime + i * 0.11;
        o.type = 'sine'; o.frequency.value = f;
        g.gain.setValueAtTime(0.0001, s); g.gain.exponentialRampToValueAtTime(0.12, s + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, s + (freq ? 0.18 : 0.6));
        o.connect(g).connect(actx.destination); o.start(s); o.stop(s + 0.65);
      });
    } catch (e) { /* ohne Ton */ }
  }
  const sb = $('#soundBtn');
  if (sb) sb.addEventListener('click', () => { soundOn = !soundOn; sb.textContent = t(soundOn ? 'sound_on' : 'sound_off'); sb.setAttribute('aria-pressed', String(soundOn)); if (soundOn) chime(false); });
  $$('a.jump').forEach(a => a.addEventListener('click', e => { e.preventDefault(); const d = $('#rules'); d.open = true; d.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth' }); }));

  /* ---------- Raster ---------- */
  // Reihenfolge: gemischt (deterministisch je Anzahl), damit das Raster wie ein Kalender wirkt
  function order(n) {
    const a = Array.from({ length: n }, (_, i) => i + 1);
    let seed = n * 7919;
    for (let i = n - 1; i > 0; i--) { seed = (seed * 9301 + 49297) % 233280; const j = Math.floor(seed / 233280 * (i + 1)); [a[i], a[j]] = [a[j], a[i]]; }
    return a;
  }
  function renderGrid() {
    const g = $('#grid'); if (!g) return; g.textContent = '';
    const byDay = {}; STATE.days.forEach(x => { byDay[x.d] = x; });
    ((THEME.order && THEME.order(STATE.days.length)) || order(STATE.days.length)).forEach((d, idx) => {
      const s = byDay[d], drawn = marker.drawn(d);
      const state = s.st === 'locked' ? t('door_locked') : s.st === 'today' ? (drawn ? t('door_drawn') : t('door_today')) : t('door_past');
      const tile = el('button', { type: 'button', class: 'tile st-' + s.st + (drawn ? ' drawn' : ''), 'data-day': d, 'aria-label': t('door_label', { n: d, state }) },
        el('span', { class: 'tile-inside', 'aria-hidden': 'true' }),
        el('span', { class: 'tile-face' },
          el('span', { class: 'tile-num', text: String(d), 'aria-hidden': 'true' }),
          s.date && CFG.count <= 31 ? el('span', { class: 'tile-date', text: fmtDate(s.date, { day: 'numeric', month: 'short' }), 'aria-hidden': 'true' }) : null,
          drawn ? el('span', { class: 'tile-chip done', text: '🎟️ ' + t('ribbon_drawn') }) : (s.st === 'today' && !STATE.clock.all ? el('span', { class: 'tile-chip', text: t('ribbon_today') }) : null),
          s.st === 'locked' ? el('span', { class: 'tile-state', text: '🔒', 'aria-hidden': 'true' }) : (s.st === 'past' ? el('span', { class: 'tile-state', text: '📖', 'aria-hidden': 'true' }) : null)));
      try { THEME.decorate(tile, { d, st: s.st, index: idx }); } catch (e) { /* Theme-Fehler nicht fatal */ }
      tile.addEventListener('click', () => onTile(d, tile));
      g.append(tile);
    });
    const c = STATE.clock;
    let line = '';
    if (c.preview_all) line = '🧪 ' + t('today_all', { count: c.count });
    else if (c.phase === 'before') line = '⏳ ' + t('today_before', { date: fmtDate(c.start, { day: 'numeric', month: 'long', year: 'numeric' }) });
    else if (c.phase === 'after') line = '✨ ' + t('today_after');
    else if (c.mode === 'all') line = '✨ ' + t('today_open_all', { date: fmtDate(c.end, { day: 'numeric', month: 'long' }) });
    else if (c.day) line = '✨ ' + t('today_running', { n: c.day });
    const tl = $('#todayLine'); if (tl) tl.textContent = line;
    if (CFG.test) updateTestInfo();
  }
  function onTile(d, tile) {
    const s = STATE.days.find(x => x.d === d);
    if (s.st === 'locked') {
      tile.classList.remove('shake'); void tile.offsetWidth; tile.classList.add('shake');
      toast(s.date ? '🤫 ' + t('locked_toast', { n: d, date: fmtDate(s.date) }) : '🤫 ' + t('locked_soon'));
      return;
    }
    openItem(d, tile);
  }
  async function openItem(d, tile) {
    if (busy) return; busy = true;
    try {
      const req = api('open', { day: d });
      if (!reduced) await THEME.open(tile, fx); else tile.classList.add('is-open');
      chime(false);
      showModal(await req);
    } catch (err) { toast(err.message, 4500); refreshState(); }
    finally { busy = false; setTimeout(() => { try { THEME.close(tile); } catch (e) { tile.classList.remove('is-open'); } }, 500); }
  }

  /* ---------- Dialog ---------- */
  let lastFocus = null;
  function showModal(r) {
    const c = r.content, m = $('#modal');
    m.textContent = ''; lastFocus = document.activeElement;
    const kicker = t('item', { n: c.d }) + (c.date ? ' · ' + fmtDate(c.date, { day: 'numeric', month: 'long' }) : '');
    const head = el('div', { class: 'm-head' }, el('div', { class: 'm-icon', text: c.icon, 'aria-hidden': 'true' }),
      el('div', {}, el('div', { class: 'm-kicker', text: kicker }), el('h2', { class: 'm-title', id: 'mtitle', text: c.title })));
    const close = el('button', { class: 'close', type: 'button', 'aria-label': t('close'), text: '×', onclick: hide });
    const body = el('div', { class: 'm-body' }, ...paragraphs(c.text));
    if (c.example) body.append(el('div', { class: 'box example' }, el('h3', { text: c.example_title || t('example_title') }), el('p', { text: c.example })));
    const quiz = el('div', { class: 'box quiz' }, el('h3', { text: t(c.poll ? 'poll_title' : 'quiz_title') }), el('p', { class: 'q', text: c.question }));
    const opts = el('div', { class: 'opts' });
    const ex = el('div', { class: 'explain', 'aria-live': 'polite' });
    const slot = el('div', { class: 'los-slot' });
    c.options.forEach((o, i) => opts.append(el('button', { class: 'opt', type: 'button', 'data-i': String(i) }, el('span', { class: 'letter', text: String.fromCharCode(65 + i) }), el('span', { text: o }))));
    quiz.append(opts, ex);
    body.append(quiz, slot);
    if (c.tip) body.append(el('div', { class: 'box tip' }, el('h3', { text: t('tip_title') }), el('p', { text: c.tip })));
    m.append(head, close, body);

    if (r.mode === 'past') {
      lockOptions(opts); showExplanation(ex, c.explanation); ex.prepend(el('div', { class: 'note', text: '📖 ' + t('past_note') }));
    } else if (r.prize && marker.full(c.d)) {
      lockOptions(opts); ex.append(el('div', { class: 'note', text: '🎟️ ' + (MAXM > 1 ? t('already_drawn_max', { n: MAXM }) : t('already_drawn')) }));
    } else {
      opts.addEventListener('click', ev => { const b = ev.target.closest('.opt'); if (b && !b.disabled) answer(c, Number(b.dataset.i), b, opts, ex, slot); });
    }
    const ov = $('#overlay'); ov.hidden = false;
    requestAnimationFrame(() => ov.classList.add('show'));
    m.classList.remove('reveal'); void m.offsetWidth; m.classList.add('reveal');
    m.scrollTop = 0; close.focus();
  }
  function lockOptions(opts) { $$('.opt', opts).forEach(o => { o.disabled = true; }); }
  function showExplanation(ex, text) { ex.textContent = ''; ex.append(el('b', { text: '🎉 ' + t('correct') + ' ' }), document.createTextNode(text || '')); }

  async function answer(c, i, btn, opts, ex, slot) {
    if (busy) return; busy = true;
    lockOptions(opts);
    try {
      const r = await api('answer', { day: c.d, choice: i });
      if (!r.correct) {
        btn.classList.add('wrong'); ex.textContent = '🙈 ' + t('wrong');
        $$('.opt', opts).forEach(o => { if (!o.classList.contains('wrong')) o.disabled = false; });
        return;
      }
      btn.classList.add('right'); showExplanation(ex, r.explanation);
      const rr = btn.getBoundingClientRect(); fx.burst(rr.left + rr.width / 2, rr.top, 16);
      if (r.ticket) await drawLos(c, r.ticket, r.delay, slot);
      else { chime(true); fx.rain(); slot.append(el('div', { class: 'los glow' }, el('div', { class: 'los-top', text: '🎉 ' + t('mission_done') }))); }
    } catch (e) {
      ex.textContent = '⚠️ ' + e.message;
      if (!['inactive', 'rate', 'used'].includes(e.code)) $$('.opt', opts).forEach(o => { if (!o.classList.contains('wrong')) o.disabled = false; });
    } finally { busy = false; }
  }

  /* ---------- Losziehung: Countdown → Server zieht → einmalige Anzeige ---------- */
  async function drawLos(c, ticket, delay, slot) {
    const num = el('span', { text: String(delay) });
    const ring = el('div', { class: 'cd-ring' }, num);
    slot.textContent = '';
    slot.append(el('div', { class: 'countdown' }, el('div', { class: 'cd-title', text: '🎟️ ' + t('countdown_title') }), ring));
    slot.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'center' });
    for (let s = delay; s > 0; s--) {
      num.textContent = String(s); num.classList.remove('tick'); void num.offsetWidth; num.classList.add('tick');
      ring.style.setProperty('--p', String(Math.round((delay - s + 1) / delay * 100)));
      chime(false, 660 + (delay - s) * 40);
      await sleep(1000);
    }
    num.textContent = '✨';
    let ref = '';
    if (CFG.referrer && document.referrer) { try { ref = new URL(document.referrer).hostname; } catch (e) { ref = ''; } }
    let los = null;
    for (let i = 0; i < 4 && !los; i++) {
      try { los = await api('draw', { ticket, ref }); } catch (e) { if (e.code === 'too_early') { await sleep(800); continue; } throw e; }
    }
    if (!los) throw new Error(t('draw_failed'));
    marker.add(c.d); unsavedLos = los;
    showLos(slot, los); fx.rain(); chime(true); renderGrid();
  }

  function showLos(slot, L) {
    slot.textContent = '';
    const status = el('p', { class: 'saved', 'aria-live': 'polite' });
    const doneBtn = el('button', { class: 'btn secondary', type: 'button', text: t('btn_done'), onclick: hide }); doneBtn.disabled = true;
    const saved = () => { unsavedLos = null; doneBtn.disabled = false; status.textContent = '✅ ' + t('saved'); };
    slot.append(
      el('div', { class: 'los glow' },
        el('div', { class: 'los-top', text: '🎟️ ' + t('los_title') }),
        el('dl', { class: 'los-data' },
          el('dt', { text: t('los_nr') }), el('dd', { class: 'big', text: L.nr }),
          el('dt', { text: t('los_time') }), el('dd', { text: L.time }),
          el('dt', { text: t('los_check') }), el('dd', { class: 'big', text: L.check })),
        L.test ? el('div', { class: 'los-test', text: t('los_test') }) : null),
      el('div', { class: 'los-warn', role: 'alert', text: '⚠️ ' + t('los_warning') }),
      el('div', { class: 'row center' },
        el('button', { class: 'btn', type: 'button', text: '📄 ' + t('btn_pdf'), onclick: () => { downloadPdf(L); saved(); } }),
        el('button', { class: 'btn secondary', type: 'button', text: '🖨️ ' + t('btn_print'), onclick: () => { printLos(L); saved(); } })),
      status, el('div', { class: 'row center' }, doneBtn));
  }

  function hide() {
    if (unsavedLos && !window.confirm(t('close_confirm', { nr: unsavedLos.nr, time: unsavedLos.time, check: unsavedLos.check }))) return;
    unsavedLos = null;
    const ov = $('#overlay'); ov.classList.remove('show');
    setTimeout(() => { ov.hidden = true; }, reduced ? 0 : 200);
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  }
  addEventListener('beforeunload', e => { if (unsavedLos) { e.preventDefault(); e.returnValue = ''; } });
  $('#overlay').addEventListener('click', e => { if (e.target.id === 'overlay') hide(); });
  document.addEventListener('keydown', e => {
    if ($('#overlay').hidden) return;
    if (e.key === 'Escape') hide();
    if (e.key === 'Tab') {
      const f = $$('button:not([disabled]), a[href]', $('#modal')); if (!f.length) return;
      if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
      else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
    }
  });

  /* ---------- Druck (alle Schriften/Sprachen) ---------- */
  function printLos(L) {
    const p = $('#printLos'); p.textContent = '';
    const LOS = CFG.los || {};
    p.style.setProperty('--los-bg', LOS.bg || '#0b1a33'); p.style.setProperty('--los-fg', LOS.fg || '#ffffff'); p.style.setProperty('--los-logo', (LOS.mm || 16) + 'mm');
    const ok = headerLogos(), foot = footerLogo();
    if (ok.length) p.append(el('div', { class: 'pl-band' }, ...$$('.site-head img.logo').map(i => (ok.includes(i) ? el('img', { src: i.src, alt: i.alt }) : el('span')))));
    p.append(el('h1', { text: CFG.title + ' – ' + t('pdf_heading') + (L.test ? ' (' + t('pdf_test') + ')' : '') }),
      el('p', { text: L.institution }), el('p', { text: t('pdf_item', { n: L.day, title: L.title }) }),
      el('dl', {}, el('dt', { text: t('los_nr') }), el('dd', { text: L.nr }), el('dt', { text: t('los_time') }), el('dd', { text: L.time }), el('dt', { text: t('los_check') }), el('dd', { text: L.check })),
      el('p', { class: 'w', text: t('pdf_warning') }), el('p', { text: t('pdf_contact', { contact: L.pickup }) + (L.deadline ? ' – ' + L.deadline : '') }), el('p', { text: t('pdf_published') }));
    if (foot) p.append(el('div', { class: 'pl-band foot' }, el('img', { src: foot.src, alt: foot.alt })));
    document.body.classList.add('print-los-mode');
    const done = () => { document.body.classList.remove('print-los-mode'); removeEventListener('afterprint', done); };
    addEventListener('afterprint', done); window.print(); setTimeout(done, 1500);
  }

  /* ---------- PDF (einseitig, Helvetica/WinAnsi, ohne Bibliothek) ----------
   * Standard-PDF-Schriften kennen nur westeuropäische Zeichen. Enthält ein Text andere Schriftzeichen
   * (z. B. Kyrillisch, Griechisch), nutzt das PDF automatisch die Texte der Standardsprache;
   * die Druckfunktion des Browsers unterstützt dagegen alle Sprachen. */
  const WIN = { '€': 128, '‚': 130, '„': 132, '…': 133, '‘': 145, '’': 146, '“': 147, '”': 148, '•': 149, '–': 150, '—': 151 };
  const encodable = s => [...String(s)].every(ch => WIN[ch] || ch.codePointAt(0) <= 255 || /\p{Extended_Pictographic}|️/u.test(ch));
  function pdfStr(s) {
    let o = '';
    for (const ch of String(s).normalize('NFC')) {
      let c = ch.codePointAt(0);
      if (WIN[ch]) c = WIN[ch]; else if (c > 255) continue;
      const b = String.fromCharCode(c);
      o += (b === '\\' || b === '(' || b === ')') ? '\\' + b : b;
    }
    return o.trim();
  }
  function wrap(text, size, width) {
    const max = Math.floor(width / (size * 0.52)); const out = []; let line = '';
    for (const w of String(text).split(/\s+/)) { if ((line + ' ' + w).trim().length > max) { out.push(line); line = w; } else line = (line + ' ' + w).trim(); }
    if (line) out.push(line);
    return out;
  }
  /* Logos wie im Seitenkopf (links / rechts); Platzhalter werden nicht übernommen. */
  function headerLogos() {
    return $$('.site-head img.logo').filter(i => i.complete && i.naturalWidth > 0 && !/\/logos\/logo-(left|right)-placeholder\.svg/.test(i.getAttribute('src') || ''));
  }
  function footerLogo() { const i = $('.site-foot img.logo-foot'); return i && i.complete && i.naturalWidth > 0 ? i : null; }
  /* Für das PDF: Logo im Browser auf die Los-Hintergrundfarbe zeichnen und als JPEG einbetten
     (funktioniert für PNG, JPG, WebP und SVG; transparente/weiße Logos bleiben sichtbar). */
  let PDF_LOGOS = null;
  async function prepareLogos() {
    const out = { left: null, right: null, footer: null };
    const imgs = [...$$('.site-head img.logo'), $('.site-foot img.logo-foot')].filter(Boolean);
    for (const img of imgs) {
      const slot = img.classList.contains('logo-foot') ? 'footer' : (img === $$('.site-head img.logo')[0] ? 'left' : 'right');
      try {
        if (!img.complete) await img.decode();
        if (slot !== 'footer' && !headerLogos().includes(img)) continue;
        const w0 = img.naturalWidth || img.width, h0 = img.naturalHeight || img.height; if (!w0 || !h0) continue;
        const scale = Math.min(1, 900 / w0, 300 / h0) * (Math.max(w0, h0) < 300 ? 3 : 1);
        const cw = Math.max(1, Math.round(w0 * scale)), ch = Math.max(1, Math.round(h0 * scale));
        const cv = document.createElement('canvas'); cv.width = cw; cv.height = ch;
        const g = cv.getContext('2d'); g.fillStyle = (CFG.los && CFG.los.bg) || '#ffffff'; g.fillRect(0, 0, cw, ch); g.drawImage(img, 0, 0, cw, ch);
        const b64 = cv.toDataURL('image/jpeg', 0.92).split(',')[1];
        out[slot] = { bin: atob(b64), w: cw, h: ch };
      } catch (e) { /* Logo nicht verwendbar – PDF ohne dieses Logo */ }
    }
    PDF_LOGOS = out;
  }
  if (CFG.prize) addEventListener('load', () => { prepareLogos(); });

  function buildPdf(L) {
    const keys = ['pdf_heading', 'pdf_item', 'pdf_warning', 'pdf_contact', 'pdf_published', 'pdf_created', 'pdf_test', 'los_nr', 'los_time', 'los_check'];
    const useLocal = keys.every(k => encodable(t(k))) && encodable(L.title) && encodable(L.time) && encodable(CFG.title);
    const P = (k, v) => (useLocal ? t(k, v) : String(CFG.pdf_fallback[k] ?? k).replace(/\{(\w+)\}/g, (m, n) => (n in (v || {}) ? String(v[n]) : m)));
    const title = useLocal ? L.title : L.title_fallback;
    const time = useLocal ? L.time : L.time_iso;
    const head = useLocal ? CFG.title : 'CyberAdvent';
    const ops = []; let y = 780;
    const txt = (s, size, bold, x = 60) => { ops.push('BT /' + (bold ? 'F2' : 'F1') + ' ' + size + ' Tf ' + x + ' ' + y + ' Td (' + pdfStr(s) + ') Tj ET'); };
    const para = (s, size, bold, gap) => { for (const l of wrap(s, size, 470)) { txt(l, size, bold); y -= size * 1.35; } y -= gap || 0; };
    // Kopfband in der Los-Hintergrundfarbe (Hauptfarbe): Logos links/rechts, darunter Titel; Fußband mit Footer-Logo.
    const LOS = CFG.los || {}, LG = PDF_LOGOS || {}, imgs = [];
    const rgb = hex => { const m = /^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(hex || '') || [0, '0b', '1a', '33']; return [1, 2, 3].map(i => (parseInt(m[i], 16) / 255).toFixed(3)).join(' '); };
    const BG = rgb(LOS.bg || '#0b1a33'), FG = rgb(LOS.fg || '#fff3c4');
    const LH = Math.max(20, Math.min(115, (LOS.mm || 16) * 2.8346)), PAD = 14;
    const draw = (lg, x, yy, maxW) => {
      const k = Math.min(maxW / lg.w, LH / lg.h), w = +(lg.w * k).toFixed(2), h = +(lg.h * k).toFixed(2);
      const xx = x === 'right' ? 555 - w : (x === 'center' ? (595 - w) / 2 : 40);
      imgs.push(lg); ops.push('q ' + w + ' 0 0 ' + h + ' ' + xx.toFixed(2) + ' ' + (yy + (LH - h) / 2).toFixed(2) + ' cm /Im' + imgs.length + ' Do Q');
    };
    const hasTop = !!(LG.left || LG.right);
    const titleY = 842 - PAD - (hasTop ? LH + 12 : 0) - 22, subY = titleY - 22, bandBottom = subY - 16;
    ops.push(BG + ' rg 0 ' + bandBottom.toFixed(2) + ' 595 ' + (842 - bandBottom).toFixed(2) + ' re f');
    if (LG.left) draw(LG.left, 'left', 842 - PAD - LH, 240);
    if (LG.right) draw(LG.right, 'right', 842 - PAD - LH, 240);
    const footH = LG.footer ? LH + 2 * PAD : 0;
    if (LG.footer) { ops.push(BG + ' rg 0 0 595 ' + footH.toFixed(2) + ' re f'); draw(LG.footer, 'center', PAD, 400); }
    ops.push(FG + ' rg'); y = titleY; para(head, head.length > 46 ? 14 : 18, true, 0); y = subY; txt(P('pdf_heading') + ' · ' + L.institution, 11, false);
    const SH = 742 - bandBottom;
    ops.push('1 0 0 1 0 ' + (-SH).toFixed(2) + ' cm');
    ops.push('0.91 0.76 0.42 RG 2 w 40 330 515 400 re S');
    ops.push('0 0 0 rg'); y = 715;
    if (L.test) { ops.push('0.7 0 0 rg'); para(P('pdf_test'), 13, true, 6); ops.push('0 0 0 rg'); }
    para(P('pdf_item', { n: L.day, title }), 12, false, 14);
    txt(P('los_nr'), 11, false); y -= 26; txt(L.nr, 26, true); y -= 34;
    txt(P('los_time'), 11, false); y -= 22; txt(time, 18, true); y -= 32;
    txt(P('los_check'), 11, false); y -= 26; txt(L.check, 26, true); y -= 40;
    ops.push('0.7 0 0 rg'); para(P('pdf_warning'), 11, true, 6); ops.push('0 0 0 rg');
    para(P('pdf_contact', { contact: L.pickup }) + (L.deadline && encodable(L.deadline) ? ' – ' + L.deadline : ''), 11, false, 4);
    para(P('pdf_published'), 10, false, 0);
    y = 300; para(P('pdf_created', { date: new Date().toLocaleString(useLocal ? CFG.locale : 'en-GB') }), 9, false, 0);
    const content = ops.join('\n');
    const objs = [
      '<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
      '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R /F2 5 0 R >>' + (imgs.length ? ' /XObject << ' + imgs.map((_, i) => '/Im' + (i + 1) + ' ' + (8 + i) + ' 0 R').join(' ') + ' >>' : '') + ' >> /Contents 6 0 R >>',
      '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
      '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
      '<< /Length ' + content.length + ' >>\nstream\n' + content + '\nendstream',
      '<< /Title (' + pdfStr('CyberAdvent ' + L.nr) + ') /Producer (CyberAdvent) >>',
      ...imgs.map(lg => '<< /Type /XObject /Subtype /Image /Width ' + lg.w + ' /Height ' + lg.h + ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' + lg.bin.length + ' >>\nstream\n' + lg.bin + '\nendstream'),
    ];
    let pdf = '%PDF-1.4\n%\xE2\xE3\xCF\xD3\n'; const off = [];
    objs.forEach((o, i) => { off.push(pdf.length); pdf += (i + 1) + ' 0 obj\n' + o + '\nendobj\n'; });
    const xref = pdf.length;
    pdf += 'xref\n0 ' + (objs.length + 1) + '\n0000000000 65535 f \n' + off.map(n => String(n).padStart(10, '0') + ' 00000 n \n').join('');
    pdf += 'trailer\n<< /Size ' + (objs.length + 1) + ' /Root 1 0 R /Info 7 0 R >>\nstartxref\n' + xref + '\n%%EOF\n';
    return Uint8Array.from(pdf, ch => ch.charCodeAt(0) & 255);
  }
  function downloadPdf(L) {
    const url = URL.createObjectURL(new Blob([buildPdf(L)], { type: 'application/pdf' }));
    const a = el('a', { href: url, download: 'CyberAdvent-' + L.nr + '.pdf' });
    document.body.append(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 60000);
    toast('📄 ' + t('pdf_toast'));
  }

  /* ---------- Status ---------- */
  async function refreshState() { try { STATE = await api('state'); renderGrid(); } catch (e) { toast(e.message); } }

  /* ---------- Vorschau-Werkzeuge (nur im geschützten Dashboard) ---------- */
  function updateTestInfo() {
    const c = STATE.clock, i = $('#testInfo'); if (!i) return;
    i.textContent = t('test_info', { date: fmtDate(c.today, { day: '2-digit', month: '2-digit', year: 'numeric' }), kind: t(c.simulated ? 'test_simulated' : 'test_realdate'), mode: t(c.preview_all ? 'test_mode_all' : 'test_mode_rules') });
    $('#tAll').checked = !!c.preview_all;
    if (c.simulated) $('#tDate').value = c.today;
  }
  if (CFG.test && CFG.preview) {
    const pv = async (action, body = {}) => { try { await api(action, body, { 'X-CA-CSRF': CFG.csrf }); await refreshState(); toast('✅ ' + t('test_updated')); } catch (e) { toast(e.message, 5000); } };
    $('#tDateSet').addEventListener('click', () => { const v = $('#tDate').value; if (!v) { toast(t('test_choose_date')); return; } pv('preview_date', { date: v }); });
    $('#tDateReal').addEventListener('click', () => { $('#tDate').value = ''; pv('preview_date', { date: null }); });
    $('#tAll').addEventListener('change', e => pv('preview_all', { on: e.target.checked }));
    $('#tMarker').addEventListener('click', () => { marker.clear(); renderGrid(); toast(t('test_marker_cleared')); });
    $('#tReset').addEventListener('click', async () => {
      if (!window.confirm(t('test_reset_confirm'))) return;
      try { await api('preview_reset', {}, { 'X-CA-CSRF': CFG.csrf }); marker.clear(); await refreshState(); toast('🧹 ' + t('test_reset_done')); } catch (e) { toast(e.message); }
    });
  }

  /* ---------- Partikel (Schnee, Blüten … – vom Theme bestimmt) ---------- */
  const cv = $('#fxCanvas'), cx = cv.getContext('2d'), P = THEME.particles; let parts = [];
  function size() {
    cv.width = innerWidth; cv.height = innerHeight;
    if (!P) return;
    const n = Math.min(P.count || 100, Math.floor(innerWidth / 8)), rnd = (a, b) => a + Math.random() * (b - a);
    parts = Array.from({ length: n }, () => ({ x: Math.random() * cv.width, y: Math.random() * cv.height, r: rnd(P.size[0], P.size[1]), s: rnd(P.speed[0], P.speed[1]), w: Math.random() * 6.3, c: P.colors[Math.floor(Math.random() * P.colors.length)] }));
  }
  function frame() {
    cx.clearRect(0, 0, cv.width, cv.height);
    for (const f of parts) {
      f.y += f.s; f.w += 0.01; f.x += Math.sin(f.w) * (P.sway || 0.4);
      if (f.y > cv.height) { f.y = -5; f.x = Math.random() * cv.width; }
      cx.fillStyle = f.c; cx.beginPath(); cx.arc(f.x, f.y, f.r, 0, 7); cx.fill();
    }
    if (!document.hidden) requestAnimationFrame(frame); else document.addEventListener('visibilitychange', () => requestAnimationFrame(frame), { once: true });
  }
  addEventListener('resize', size); size();
  if (P && !reduced) frame();

  window.CA_buildPdf = CFG.test ? buildPdf : undefined;   // nur Testmodus: automatisierte Tests
  try { if (THEME.setup) THEME.setup({ $, $$, el, cfg: CFG }); } catch (e) { /* Theme-Fehler nicht fatal */ }
  if ($('#grid') || CFG.test) refreshState();   // Unterseiten (Info, Ausgewählte Lose) brauchen keinen Kalenderstatus
})();
