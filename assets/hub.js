/* hub.ap.it — tabellone a palette.
   Le righe del tabellone "Partenze" sono lette dall'elenco dei terminal (attributi data-*),
   quindi per aggiungere un prodotto basta aggiungere una voce in index.html. */
(() => {
  'use strict';

  const CH = ' ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789.-/:@';
  const N = CH.length;
  const IDX = Object.create(null);
  for (let i = 0; i < N; i++) IDX[CH[i]] = i;

  const still = matchMedia('(prefers-reduced-motion: reduce)').matches;
  const canHover = matchMedia('(hover: hover)').matches;

  /* ── Motore delle alette ── */
  const moving = new Set();
  let timer = 0;
  let audio = null, noise = null, soundOn = false;

  function clack(n) {
    const src = audio.createBufferSource();
    const band = audio.createBiquadFilter();
    const gain = audio.createGain();
    src.buffer = noise;
    band.type = 'bandpass';
    band.frequency.value = 1400 + Math.random() * 1600;
    band.Q.value = 0.8;
    gain.gain.value = Math.min(0.2, 0.03 + n * 0.003);
    src.connect(band); band.connect(gain); gain.connect(audio.destination);
    src.start();
  }

  function tick() {
    let flips = 0;
    moving.forEach(c => {
      if (c.wait > 0) { c.wait--; return; }
      if (c.cur === c.tgt) { moving.delete(c); return; }
      c.cur = (c.cur + 1) % N;
      c.b.textContent = c.cur ? CH[c.cur] : '';
      const a = c.el.classList.toggle('f1');
      c.el.classList.toggle('f2', !a);
      flips++;
    });
    if (flips && soundOn && audio) clack(flips);
    if (!moving.size) { clearInterval(timer); timer = 0; }
  }

  function setCell(c, ch, wait, force) {
    const t = IDX[ch] || 0;
    c.tgt = t;
    if (still) { c.cur = t; c.b.textContent = t ? CH[t] : ''; return; }
    if (force && !t) return;
    if (c.cur === t && !force) return;
    const max = 4 + (Math.random() * 7 | 0);
    if (force || (t - c.cur + N) % N > max) c.cur = (t - max + N) % N;
    c.wait = wait;
    moving.add(c);
    if (!timer) timer = setInterval(tick, 42);
  }

  function field(len, cls) {
    const el = document.createElement('span');
    el.className = 'fld ' + cls;
    el.setAttribute('aria-hidden', 'true');
    const cells = [];
    for (let i = 0; i < len; i++) {
      const c = document.createElement('span');
      const b = document.createElement('b');
      c.className = 'c';
      c.appendChild(b);
      el.appendChild(c);
      cells.push({ el: c, b, cur: 0, tgt: 0, wait: 0 });
    }
    return { el, cells };
  }

  function write(f, text, wait, force) {
    const s = (text || '').toUpperCase();
    f.cells.forEach((c, i) => setCell(c, s[i] || ' ', Math.round(wait + i * 0.6), force));
  }

  /* ── Partenze ── */
  const rowsEl = document.getElementById('rows');
  const hint = document.getElementById('b-hint');
  const input = document.getElementById('b-q');

  const items = [...document.querySelectorAll('.gate[data-cod]')].map(a => ({
    cod: a.dataset.cod,
    label: a.querySelector('.n').textContent.trim(),
    serv: a.dataset.serv,
    st: a.dataset.st,
    t: a.dataset.t,
    order: +a.dataset.o,
    gate: a.querySelector('.g').textContent.trim(),
    url: a.getAttribute('href') ? a.href : '',
    text: (a.textContent + ' ' + a.dataset.serv + ' ' + a.dataset.cod).toLowerCase()
  })).sort((a, b) => a.order - b.order);

  const rows = items.map(() => {
    const a = document.createElement('a');
    const sr = document.createElement('span');
    const sub = document.createElement('span');
    const f = {
      cod: field(3, 'f-cod'), name: field(14, 'f-name'), serv: field(26, 'f-serv'),
      gate: field(2, 'f-gate'), st: field(11, 'f-st')
    };
    a.className = 'row off';
    a.target = '_blank';
    a.rel = 'noopener';
    sr.className = 'sr';
    sub.className = 'sub';
    sub.setAttribute('aria-hidden', 'true');
    a.append(sr, f.cod.el, f.name.el, f.serv.el, f.gate.el, f.st.el, sub);
    rowsEl.appendChild(a);
    const r = { a, f, sr, sub, item: null };
    const on = () => { if (r.item && r.item.url) write(f.st, 'Vai al sito', 0); };
    const off = () => { if (r.item && r.item.url) write(f.st, r.item.st, 0); };
    if (canHover) { a.addEventListener('pointerenter', on); a.addEventListener('pointerleave', off); }
    a.addEventListener('focus', on);
    a.addEventListener('blur', off);
    return r;
  });

  function show(list) {
    rows.forEach((r, i) => {
      const it = list[i] || null;
      const wait = i * 1.5;
      r.item = it;
      r.a.classList.toggle('off', !it);
      r.a.classList.toggle('nolink', !!it && !it.url);
      if (it && it.url) {
        r.a.href = it.url;
        r.a.setAttribute('aria-describedby', 'nt');
      } else {
        r.a.removeAttribute('href');
        r.a.removeAttribute('aria-describedby');
      }
      if (it) {
        // le voci senza sito (in progress) restano righe non cliccabili
        const wip = it.url ? '' : `, ${it.st.toLowerCase()}`;
        r.a.removeAttribute('aria-hidden');
        r.a.removeAttribute('tabindex');
        r.sr.textContent = `${it.label}, ${it.serv.toLowerCase()}, gate ${it.gate}${wip}`;
        r.sub.textContent = it.serv + wip;
      } else {
        r.a.setAttribute('aria-hidden', 'true');
        r.a.tabIndex = -1;
        r.sr.textContent = '';
        r.sub.textContent = '';
      }
      write(r.f.cod, it ? it.cod : '', wait);
      write(r.f.name, it ? it.label : '', wait);
      write(r.f.serv, it ? it.serv : '', wait);
      write(r.f.gate, it ? it.gate : '', wait);
      write(r.f.st, it ? it.st : '', wait);
    });
  }

  let term = 'all', q = '';

  function apply() {
    const list = items.filter(it => (term === 'all' || it.t === term) && (!q || it.text.includes(q)));
    show(list);
    if (!list.length) {
      write(rows[0].f.name, 'Nessuna', 0);
      write(rows[0].f.serv, 'Destinazione trovata', 0);
      hint.textContent = `Nessuna destinazione per «${input.value.trim()}». Cancella la ricerca o scegli un altro terminal.`;
    } else if (list.length === items.length) {
      hint.textContent = `${items.length} destinazioni. Scegli una riga: il sito si apre in una nuova scheda. Le voci in progress non hanno ancora un sito.`;
    } else {
      hint.textContent = `${list.length} destinazioni su ${items.length}.`;
    }
  }

  const tabs = [...document.querySelectorAll('.tabs button')];
  tabs.forEach(b => b.addEventListener('click', () => {
    tabs.forEach(x => x.setAttribute('aria-pressed', String(x === b)));
    term = b.dataset.t;
    apply();
  }));

  input.addEventListener('input', () => { q = input.value.trim().toLowerCase(); apply(); });

  document.addEventListener('keydown', e => {
    const el = document.activeElement;
    if (e.key === '/' && el !== input) { e.preventDefault(); input.focus(); return; }
    if (e.key === 'Escape' && el === input) { input.value = ''; q = ''; apply(); input.blur(); return; }
    if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && el && el.classList.contains('row')) {
      const on = [...el.parentNode.querySelectorAll('.row[href]')];
      const next = on[on.indexOf(el) + (e.key === 'ArrowDown' ? 1 : -1)];
      if (next) { e.preventDefault(); next.focus(); }
    }
  });

  /* ── Suono ── */
  const snd = document.getElementById('b-snd');
  snd.addEventListener('click', () => {
    soundOn = !soundOn;
    if (soundOn && !audio) {
      const AC = window.AudioContext || window.webkitAudioContext;
      if (AC) {
        audio = new AC();
        const len = audio.sampleRate * 0.035 | 0;
        noise = audio.createBuffer(1, len, audio.sampleRate);
        const d = noise.getChannelData(0);
        for (let i = 0; i < len; i++) d[i] = (Math.random() * 2 - 1) * Math.pow(1 - i / len, 3);
      }
    }
    if (soundOn && audio) audio.resume();
    snd.setAttribute('aria-pressed', String(soundOn));
    snd.title = soundOn ? 'Suono acceso' : 'Suono spento';
    if (soundOn) rows.forEach((r, i) => {
      if (!r.item) return;
      write(r.f.name, r.item.label, i, true);
      write(r.f.serv, r.item.serv, i, true);
    });
  });

  /* ── Orologio (ora di Milano) ── */
  const clock = field(5, 'f-clock');
  const dateEl = document.getElementById('b-date');
  document.getElementById('b-time').appendChild(clock.el);
  const fmtT = new Intl.DateTimeFormat('it-IT', { timeZone: 'Europe/Rome', hour: '2-digit', minute: '2-digit', hour12: false });
  const fmtD = new Intl.DateTimeFormat('it-IT', { timeZone: 'Europe/Rome', weekday: 'long', day: 'numeric', month: 'long' });
  function now() {
    const d = new Date();
    write(clock, fmtT.format(d), 0);
    dateEl.textContent = fmtD.format(d);
  }
  now();
  setInterval(now, 15000);

  /* ── Arrivi: l'elenco di link diventa un secondo tabellone ── */
  const arrEl = document.getElementById('arr-rows');
  const arr = [...arrEl.querySelectorAll('a')].map(a => {
    const sr = document.createElement('span');
    const f = { cod: field(3, 'f-cod'), name: field(9, 'f-name'), info: field(16, 'f-info') };
    sr.className = 'sr';
    sr.textContent = a.textContent;
    a.textContent = '';
    a.className = 'row';
    a.append(sr, f.cod.el, f.name.el, f.info.el);
    return { f, d: a.dataset };
  });
  function land() {
    arr.forEach((r, i) => {
      write(r.f.cod, r.d.cod, i * 2);
      write(r.f.name, r.d.name, i * 2);
      write(r.f.info, r.d.info, i * 2);
    });
  }
  if ('IntersectionObserver' in window && !still) {
    const io = new IntersectionObserver(es => {
      if (es.some(e => e.isIntersecting)) { land(); io.disconnect(); }
    }, { threshold: 0.4 });
    io.observe(arrEl);
  } else {
    land();
  }

  document.getElementById('y').textContent = new Date().getFullYear();
  apply();
})();
