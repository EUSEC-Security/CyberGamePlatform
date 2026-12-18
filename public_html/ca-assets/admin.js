/* CyberAdvent – Administration & Einrichtungsassistent (kleine Komfortfunktionen, keine Sicherheitslogik) */
(() => {
  'use strict';
  document.documentElement.classList.add('js');

  // Rückfrage vor gefährlichen Aktionen
  document.querySelectorAll('form[data-confirm]').forEach(f => f.addEventListener('submit', e => {
    if (!window.confirm(f.dataset.confirm)) e.preventDefault();
  }));

  // JSON-Editor: Syntax sofort prüfen (die verbindliche Prüfung macht der Server), Herunterladen, Datei laden
  const jt = document.getElementById('jsonText');
  if (jt) {
    const st = document.getElementById('jsonStatus');
    const check = () => {
      try { JSON.parse(jt.value); st.textContent = '✓ JSON-Syntax in Ordnung'; st.className = 'ok'; }
      catch (e) {
        const m = /position (\d+)/.exec(e.message); let where = '';
        if (m) { const before = jt.value.slice(0, Number(m[1])); where = ' (Zeile ' + before.split('\n').length + ')'; }
        st.textContent = '✗ JSON-Fehler' + where + ': ' + e.message; st.className = 'bad';
      }
    };
    let tm; jt.addEventListener('input', () => { clearTimeout(tm); tm = setTimeout(check, 300); }); check();
    jt.addEventListener('keydown', e => { if (e.key === 'Tab') { e.preventDefault(); const p = jt.selectionStart; jt.setRangeText('  ', p, jt.selectionEnd, 'end'); } });
    const dl = document.getElementById('jsonDownload');
    if (dl) dl.addEventListener('click', () => {
      const url = URL.createObjectURL(new Blob([jt.value], { type: 'application/json' }));
      const a = document.createElement('a'); a.href = url; a.download = dl.dataset.name || 'sprache.json'; document.body.append(a); a.click(); a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 30000);
    });
    const up = document.getElementById('jsonUpload');
    if (up) up.addEventListener('change', () => {
      const f = up.files && up.files[0]; if (!f) return;
      if (f.size > 1048576) { st.textContent = '✗ Datei größer als 1 MB'; st.className = 'bad'; return; }
      f.text().then(txt => { jt.value = txt; check(); st.textContent += ' – Datei geladen, noch nicht gespeichert'; });
    });
  }

  // Lose: alle auf der Seite auswählen
  const selAll = document.getElementById('selAll');
  if (selAll) selAll.addEventListener('change', () => document.querySelectorAll('input[name="sel[]"]').forEach(c => { c.checked = selAll.checked; }));

  // Einrichtungsassistent: Schrittnavigation (ohne JS sind alle Schritte sichtbar)
  const steps = Array.from(document.querySelectorAll('fieldset.step'));
  if (steps.length) {
    const marks = Array.from(document.querySelectorAll('.steps li'));
    const prev = document.getElementById('wPrev'), next = document.getElementById('wNext'), submit = document.getElementById('wSubmit');
    let cur = 0;
    const errStep = steps.findIndex(s => s.querySelector('.fielderr'));
    if (errStep >= 0) cur = errStep;
    const go = i => {
      cur = Math.max(0, Math.min(steps.length - 1, i));
      steps.forEach((s, j) => s.classList.toggle('on', j === cur));
      marks.forEach((m, j) => { m.classList.toggle('on', j === cur); m.classList.toggle('done', j < cur); });
      prev.disabled = cur === 0;
      next.hidden = cur === steps.length - 1;
      submit.hidden = cur !== steps.length - 1;
      window.scrollTo(0, 0);
    };
    prev.addEventListener('click', () => go(cur - 1));
    next.addEventListener('click', () => {
      const bad = Array.from(steps[cur].querySelectorAll('input,select,textarea')).find(x => !x.checkValidity());
      if (bad) { bad.reportValidity(); return; }
      go(cur + 1);
    });
    go(cur);

    // Verzeichnisname automatisch vorschlagen
    const name = document.getElementById('inst_name'), slug = document.getElementById('slug');
    if (name && slug) {
      let touched = slug.value !== '';
      slug.addEventListener('input', () => { touched = true; });
      name.addEventListener('input', () => {
        if (touched) return;
        slug.value = name.value.toLowerCase()
          .replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss')
          .normalize('NFD').replace(/[̀-ͯ]/g, '')
          .replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').replace(/_+/g, '_').slice(0, 48);
      });
    }
    // Sprachblöcke nur für angekreuzte Sprachen anzeigen
    const picks = Array.from(document.querySelectorAll('input[name="langs[]"]'));
    if (picks.length) {
      const upd = () => {
        const on = new Set(picks.filter(p => p.checked).map(p => p.value));
        document.querySelectorAll('.langblock').forEach(b => { b.hidden = !on.has(b.dataset.lang); });
      };
      picks.forEach(p => p.addEventListener('change', upd)); upd();
    }
    // Gewinnspielfelder ein-/ausblenden
    const pz = document.getElementById('prize_enabled'), pzBox = document.getElementById('prizeFields');
    if (pz && pzBox) { const t = () => { pzBox.hidden = !pz.checked; }; pz.addEventListener('change', t); t(); }
  }
})();
