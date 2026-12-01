/* News.NetWorkXXIII.de status page.
   Fetches the JSON files the server exports every minute (see README, "Status page") and renders
   the live tables and charts. Without JavaScript the live blocks stay hidden and the raw files are linked.
   Everything that comes from the data is inserted with textContent, never as HTML. */
(() => {
  'use strict';

  const SRC = document.body.dataset.src || '/status/data/';
  const REFRESH_MS = 60 * 1000;
  const STALE_S = 10 * 60;  // ten missed exports
  const SVG = 'http://www.w3.org/2000/svg';
  const SERIES = 8;

  const $ = sel => document.querySelector(sel);
  const el = (tag, attrs = {}, text) => {
    const node = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs)) node.setAttribute(k, v);
    if (text !== undefined) node.textContent = text;
    return node;
  };
  const svg = (tag, attrs = {}) => {
    const node = document.createElementNS(SVG, tag);
    for (const [k, v] of Object.entries(attrs)) node.setAttribute(k, v);
    return node;
  };

  /* ---------- formatting ---------- */
  const nf = new Intl.NumberFormat('en-US');
  const isNum = v => typeof v === 'number' && Number.isFinite(v);
  const fmtInt = v => isNum(v) ? nf.format(Math.round(v)) : '–';
  const fmtPct = (part, whole) => isNum(part) && isNum(whole) && whole > 0 ? (100 * part / whole).toFixed(1) + '%' : '–';
  const fmtBytes = v => {
    if (!isNum(v)) return '–';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let i = 0;
    while (v >= 1024 && i < units.length - 1) { v /= 1024; i++; }
    return (i === 0 ? String(Math.round(v)) : v.toFixed(v < 10 ? 2 : 1)) + ' ' + units[i];
  };
  const fmtCompact = v => v >= 10000 ? (v / 1000).toFixed(v % 1000 === 0 ? 0 : 1) + 'K' : nf.format(v);
  const fmtDuration = s => {
    if (!isNum(s) || s < 0) return '–';
    const d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60);
    if (d >= 1) return d + ' d' + (h ? ' ' + h + ' h' : '');
    if (h >= 1) return h + ' h' + (m ? ' ' + m + ' min' : '');
    return Math.max(m, 0) + ' min';
  };
  const parseTime = v => { const t = typeof v === 'string' ? Date.parse(v) : NaN; return Number.isNaN(t) ? null : t; };
  const pad = n => String(n).padStart(2, '0');
  const fmtDay = t => { const d = new Date(t); return d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate()); };
  const fmtHM = t => { const d = new Date(t); return pad(d.getUTCHours()) + ':' + pad(d.getUTCMinutes()); };
  const fmtUTC = t => t === null ? '–' : fmtDay(t) + ' ' + fmtHM(t);
  const fmtDays = s => !isNum(s) ? '–' : s >= 2 * 86400 ? Math.floor(s / 86400) + ' days' : fmtDuration(s);

  /* ---------- peers: one label and one colour per peer, wherever it appears ---------- */
  function peerIndex(u) {
    const byId = new Map();
    const labels = new Map();
    for (const dir of ['incoming', 'outgoing']) {
      for (const p of (u?.[dir]?.peers || [])) {
        if (!p || typeof p.id !== 'string') continue;
        const label = typeof p.label === 'string' && p.label ? p.label : p.id;
        byId.set(p.id, label);
        const since = typeof p.since === 'string' ? p.since : '9999';
        if (!labels.has(label) || since < labels.get(label)) labels.set(label, since);
      }
    }
    // Colour follows the peer: fixed order by "since", then name. Never by rank in a chart.
    const order = [...labels.keys()].sort((a, b) => labels.get(a).localeCompare(labels.get(b)) || a.localeCompare(b));
    const colour = new Map(order.map((label, i) => [label, i < SERIES ? `var(--series-${i + 1})` : 'var(--muted)']));
    return {
      label: id => byId.get(id) || (id === 'localhost' ? 'Posted here' : id),  // localhost: local posts (web reader)
      colour: label => colour.get(label) || 'var(--muted)',
      rank: label => { const i = order.indexOf(label); return i < 0 ? order.length : i; },
      count: labels.size,
    };
  }

  const keyDot = colour => { const k = el('span', { class: 'key', 'aria-hidden': 'true' }); k.style.background = colour; return k; };
  const cell = (row, text, cls) => { const td = el('td', cls ? { class: cls } : {}, text); row.append(td); return td; };
  const peerCell = (row, label, peers) => {
    const th = el('th', { scope: 'row' });
    th.append(keyDot(peers.colour(label)), document.createTextNode(label));
    row.append(th);
  };
  const pill = (cls, text) => el('span', { class: 'pill ' + cls }, text);
  const setText = (sel, text) => { const n = $(sel); if (n) n.textContent = text; };

  /* ---------- headline ---------- */
  function renderHeadline(u, peers, now) {
    const gen = parseTime(u.generated);
    const age = gen === null ? null : Math.max(0, (now - gen) / 1000);
    const mode = u.server?.mode;
    const state = $('#s-state');
    state.replaceChildren();
    let note = '';
    if (age === null || age > STALE_S) {
      state.append(pill('lost', 'No signal'));
      note = age === null ? 'no timestamp in the data' : 'data is ' + fmtDuration(age) + ' old';
    } else if (mode === 'running') {
      state.append(pill('on', 'On air'));
      note = 'innd is running';
    } else {
      state.append(pill('standby', 'Stand by'));
      note = 'innd is ' + (typeof mode === 'string' ? mode : 'not reporting');
    }
    setText('#s-state-note', note);

    const started = parseTime(u.server?.started);
    setText('#s-uptime', started !== null && gen !== null ? fmtDuration((gen - started) / 1000) : '–');
    setText('#s-started', started !== null ? 'since ' + fmtUTC(started) + ' UTC' : '');
    setText('#s-groups', fmtInt(u.server?.groups));
    setText('#s-peers', peers.count ? String(peers.count) : '–');
    const cx = [...(u.incoming?.peers || []), ...(u.outgoing?.peers || [])].reduce((n, p) => n + (isNum(p?.cxns_active) ? p.cxns_active : 0), 0);
    setText('#s-peers-note', cx + (cx === 1 ? ' connection open' : ' connections open'));

    const oldest = (u.spool?.buffers || []).map(b => parseTime(b?.oldest)).filter(t => t !== null);
    setText('#s-retention', oldest.length && gen !== null ? fmtDays((gen - Math.min(...oldest)) / 1000) : '–');

    const asOf = $('#as-of');
    asOf.textContent = gen === null ? '' : 'Data from ' + fmtUTC(gen) + ' UTC (' + (age < 90 ? 'just now' : fmtDuration(age) + ' ago') + '), refreshed every minute';
    asOf.classList.toggle('stale', age !== null && age > STALE_S);
  }

  /* ---------- feeds ---------- */
  function renderIncoming(u, peers) {
    const inc = u.incoming || {};
    const rows = $('#in-rows');
    rows.replaceChildren();
    const list = [...(inc.peers || [])].sort((a, b) => peers.rank(peers.label(a.id)) - peers.rank(peers.label(b.id)));
    for (const p of list) {
      const tr = el('tr');
      const label = peers.label(p.id);
      peerCell(tr, label, peers);
      if (isNum(p.period_s) && isNum(inc.period_s) && p.period_s < inc.period_s - 60) tr.firstChild.title = 'Counted over the last ' + fmtDuration(p.period_s);
      cell(tr, fmtInt(p.offered), 'n'); cell(tr, fmtInt(p.accepted), 'n'); cell(tr, fmtInt(p.refused), 'n'); cell(tr, fmtInt(p.rejected), 'n');
      cell(tr, fmtPct(p.accepted, p.offered), 'n'); cell(tr, fmtBytes(p.bytes), 'n');
      cell(tr, (isNum(p.cxns_active) ? p.cxns_active : '–') + (isNum(p.cxns_max) ? ' / ' + p.cxns_max : ''), 'n');
      rows.append(tr);
    }
    if (!list.length) { const tr = el('tr'); const td = cell(tr, 'No incoming feeds right now.', 'empty'); td.colSpan = 8; rows.append(tr); }

    const foot = $('#in-total');
    foot.replaceChildren();
    if (list.length > 1) {
      const tr = el('tr');
      tr.append(el('th', { scope: 'row' }, 'All peers'));
      cell(tr, fmtInt(inc.offered), 'n'); cell(tr, fmtInt(inc.accepted), 'n'); cell(tr, fmtInt(inc.refused), 'n'); cell(tr, fmtInt(inc.rejected), 'n');
      cell(tr, fmtPct(inc.accepted, inc.offered), 'n'); cell(tr, fmtBytes(inc.bytes), 'n');
      cell(tr, String(list.reduce((n, p) => n + (isNum(p.cxns_active) ? p.cxns_active : 0), 0)), 'n');
      foot.append(tr);
    }
    setText('#in-note', isNum(inc.period_s)
      ? 'Counted over the last ' + fmtDuration(inc.period_s) + ', since innd last reset its counters. A peer that connected later is counted from then.'
      : '');
  }

  function renderOutgoing(u, peers) {
    const out = u.outgoing || {};
    const rows = $('#out-rows');
    rows.replaceChildren();
    const list = [...(out.peers || [])].sort((a, b) => peers.rank(peers.label(a.id)) - peers.rank(peers.label(b.id)));
    const states = { connected: ['on', 'Connected'], sleeping: ['standby', 'Sleeping'], down: ['lost', 'Down'] };
    for (const p of list) {
      const tr = el('tr');
      peerCell(tr, peers.label(p.id), peers);
      cell(tr, fmtInt(p.offered), 'n'); cell(tr, fmtInt(p.accepted), 'n'); cell(tr, fmtInt(p.refused), 'n'); cell(tr, fmtInt(p.rejected), 'n');
      cell(tr, fmtInt(p.deferred), 'n'); cell(tr, fmtInt(p.backlog), 'n');
      const td = cell(tr, '');
      const [cls, text] = states[p.state] || ['standby', typeof p.state === 'string' ? p.state : 'Unknown'];
      td.append(pill(cls, text));
      rows.append(tr);
    }
    if (!list.length) { const tr = el('tr'); const td = cell(tr, 'No outgoing feeds right now.', 'empty'); td.colSpan = 8; rows.append(tr); }
    const period = Math.max(0, ...list.map(p => isNum(p.period_s) ? p.period_s : 0));
    setText('#out-note', period
      ? 'Counted over the last ' + fmtDuration(period) + (isNum(out.stats_reset_s) ? '; innfeed resets its counters every ' + fmtDuration(out.stats_reset_s) + '.' : '.') + ' Queue: articles waiting in the backlog.'
      : '');
  }

  /* ---------- charts: stacked columns, one series per peer ---------- */
  const charts = new Map();

  function niceStep(max, ticks) {
    const raw = max / ticks;
    const mag = Math.pow(10, Math.floor(Math.log10(raw)));
    const n = raw / mag;
    return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 5 ? 5 : 10) * mag;
  }

  function topRounded(x, y, w, h, r) {
    r = Math.min(r, w / 2, h);
    return `M${x},${y + h}V${y + r}Q${x},${y} ${x + r},${y}H${x + w - r}Q${x + w},${y} ${x + w},${y + r}V${y + h}Z`;
  }

  /* spec: { title, sub, note, start, bucket, series: [{label, colour, values}], label(t), head(t), every } */
  function drawChart(fig, spec) {
    charts.set(fig, spec);
    fig.replaceChildren();
    const cap = el('figcaption');
    cap.append(el('span', { class: 'chart-title' }, spec.title));
    if (spec.sub) cap.append(el('span', { class: 'chart-sub' }, spec.sub));
    fig.append(cap);

    const n = Math.max(0, ...spec.series.map(s => s.values.length));
    const totals = Array.from({ length: n }, (_, i) => spec.series.reduce((sum, s) => sum + (isNum(s.values[i]) ? s.values[i] : 0), 0));
    const max = Math.max(0, ...totals);

    const width = Math.max(260, Math.round(fig.clientWidth || 600));
    const height = 190;
    const m = { top: 18, right: 4, bottom: 24, left: 44 };
    const iw = width - m.left - m.right, ih = height - m.top - m.bottom;
    const root = svg('svg', { width, height, viewBox: `0 0 ${width} ${height}`, role: 'img', 'aria-label': spec.title + '. Values are in the table below the chart.', tabindex: '0' });
    fig.append(root);

    const step = max > 0 ? niceStep(max, 4) : 1;
    const top = max > 0 ? Math.ceil(max / step) * step : 4;
    const yOf = v => m.top + ih - (v / top) * ih;
    for (let v = 0; v <= top + 1e-9; v += step) {
      const y = Math.round(yOf(v)) + .5;
      root.append(svg('line', { class: 'grid', x1: m.left, x2: width - m.right, y1: y, y2: y }));
      const t = svg('text', { class: 'axis', x: m.left - 8, y: y + 4, 'text-anchor': 'end' });
      t.textContent = fmtCompact(v);
      root.append(t);
    }

    const slot = iw / Math.max(n, 1);
    const bw = Math.max(2, Math.min(24, slot * 0.72));
    const every = Math.max(spec.every || 1, Math.ceil(42 / slot));
    for (let i = 0; i < n; i++) {
      const t = spec.start + i * spec.bucket;
      const cx = m.left + slot * i + slot / 2;
      if ((n - 1 - i) % every === 0) {
        const lab = svg('text', { class: 'axis', x: cx, y: height - 6, 'text-anchor': 'middle' });
        lab.textContent = spec.label(t);
        root.append(lab);
      }
      let y = m.top + ih;
      const drawn = spec.series.map((s, k) => ({ v: isNum(s.values[i]) ? s.values[i] : 0, colour: s.colour, k })).filter(d => d.v > 0);
      drawn.forEach((d, j) => {
        let h = (d.v / top) * ih;
        const gap = j > 0 ? 2 : 0;
        const y0 = y - h;
        const hh = Math.max(h - gap, 1);
        const isTop = j === drawn.length - 1;
        const shape = isTop
          ? svg('path', { class: 'bar', d: topRounded(cx - bw / 2, y0, bw, hh, 4) })
          : svg('rect', { class: 'bar', x: cx - bw / 2, y: y0, width: bw, height: hh });
        // Through CSS, not the fill attribute: var() in SVG presentation attributes is not reliable everywhere.
        shape.style.fill = d.colour;
        root.append(shape);
        y = y0;
      });
    }

    if (max === 0) {
      const t = svg('text', { class: 'empty-msg', x: m.left + iw / 2, y: m.top + ih / 2, 'text-anchor': 'middle' });
      t.textContent = spec.empty || 'No articles in this period.';
      root.append(t);
    } else {
      // label the peak only
      const peak = totals.indexOf(max);
      const t = svg('text', { class: 'axis', x: m.left + slot * peak + slot / 2, y: yOf(max) - 6, 'text-anchor': 'middle' });
      t.textContent = fmtInt(max);
      root.append(t);
    }

    // hover / keyboard layer
    const tip = el('div', { class: 'tip', hidden: '' });
    fig.append(tip);
    const hits = [];
    for (let i = 0; i < n; i++) {
      const r = svg('rect', { class: 'hit', x: m.left + slot * i, y: m.top, width: slot, height: ih });
      r.dataset.i = i;
      root.append(r);
      hits.push(r);
    }
    let active = -1;
    const show = i => {
      active = i;
      hits.forEach((h, k) => h.classList.toggle('active', k === i));
      const t = spec.start + i * spec.bucket;
      tip.replaceChildren(el('div', { class: 'tip-head' }, spec.head(t)));
      const rows = spec.series.length > 1 ? [...spec.series, { label: 'Total', total: true }] : spec.series;
      for (const s of rows) {
        const v = s.total ? totals[i] : s.values[i];
        const row = el('div', { class: 'tip-row' });
        const name = el('span');
        if (!s.total) { const k = el('span', { class: 'line-key', 'aria-hidden': 'true' }); k.style.background = s.colour; name.append(k); }
        name.append(document.createTextNode(s.label));
        row.append(el('strong', {}, fmtInt(v)), name);
        tip.append(row);
      }
      tip.hidden = false;
      // beside the column, never on top of it: right of it in the left half, left of it in the right half
      const x = m.left + slot * i + slot / 2;
      const tw = tip.offsetWidth;
      const left = Math.min(Math.max(0, x < width / 2 ? x + bw / 2 + 10 : x - bw / 2 - 10 - tw), width - tw);
      tip.style.left = left + 'px';
      tip.style.top = (cap.offsetHeight + 4) + 'px';
    };
    const hide = () => { active = -1; tip.hidden = true; hits.forEach(h => h.classList.remove('active')); };
    root.addEventListener('pointermove', e => {
      const box = root.getBoundingClientRect();
      const i = Math.floor((e.clientX - box.left - m.left) / slot);
      if (i >= 0 && i < n) show(i); else hide();
    });
    root.addEventListener('pointerleave', hide);
    root.addEventListener('focus', () => { if (n) show(active >= 0 ? active : n - 1); });
    root.addEventListener('blur', hide);
    root.addEventListener('keydown', e => {
      if (!n) return;
      if (e.key === 'ArrowLeft') { show(Math.max(0, (active < 0 ? n : active) - 1)); e.preventDefault(); }
      else if (e.key === 'ArrowRight') { show(Math.min(n - 1, active + 1)); e.preventDefault(); }
      else if (e.key === 'Home') { show(0); e.preventDefault(); }
      else if (e.key === 'End') { show(n - 1); e.preventDefault(); }
      else if (e.key === 'Escape') hide();
    });

    if (spec.series.length > 1) {
      const legend = el('ul', { class: 'legend', 'aria-label': 'Peers' });
      for (const s of spec.series) { const li = el('li'); li.append(keyDot(s.colour), document.createTextNode(s.label)); legend.append(li); }
      fig.append(legend);
    }
    if (spec.note) fig.append(el('p', { class: 'chart-note' }, spec.note));

    // the same numbers as a table
    const details = el('details', { class: 'chart-table' });
    details.append(el('summary', {}, 'Show as table'));
    const wrap = el('div', { class: 'table-scroll', tabindex: '0' });
    const table = el('table', { class: 'data' });
    const head = el('tr');
    head.append(el('th', { scope: 'col' }, spec.colLabel || 'Time (UTC)'));
    for (const s of spec.series) head.append(el('th', { scope: 'col', class: 'n' }, s.label));
    if (spec.series.length > 1) head.append(el('th', { scope: 'col', class: 'n' }, 'Total'));
    const thead = el('thead'); thead.append(head);
    const tbody = el('tbody');
    for (let i = n - 1; i >= 0; i--) {
      const tr = el('tr');
      tr.append(el('th', { scope: 'row' }, spec.head(spec.start + i * spec.bucket)));
      for (const s of spec.series) cell(tr, fmtInt(s.values[i]), 'n');
      if (spec.series.length > 1) cell(tr, fmtInt(totals[i]), 'n');
      tbody.append(tr);
    }
    table.append(thead, tbody);
    wrap.append(table);
    details.append(wrap);
    fig.append(details);
  }

  function seriesFrom(map, peers) {
    const out = [];
    for (const [id, values] of Object.entries(map || {})) {
      if (!Array.isArray(values)) continue;
      const label = peers.label(id);
      out.push({ label, colour: peers.colour(label), values: values.map(v => isNum(v) ? v : 0) });
    }
    return out.sort((a, b) => peers.rank(a.label) - peers.rank(b.label));
  }
  const sumAll = series => series.reduce((n, s) => n + s.values.reduce((a, b) => a + b, 0), 0);

  function renderHourly(h, peers) {
    const start = parseTime(h?.start);
    const bucket = (isNum(h?.bucket_s) ? h.bucket_s : 3600) * 1000;
    const figIn = $('#chart-in24'), figOut = $('#chart-out24');
    if (start === null) {
      for (const fig of [figIn, figOut]) { fig.replaceChildren(el('p', { class: 'chart-note' }, 'The hourly figures are not available right now.')); charts.delete(fig); }
      return;
    }
    const label = t => pad(new Date(t).getUTCHours());
    const head = t => fmtDay(t) + ' ' + fmtHM(t) + '–' + fmtHM(t + bucket) + ' UTC';
    const inc = seriesFrom(h.incoming, peers);
    drawChart(figIn, {
      title: figIn.dataset.title, sub: fmtInt(sumAll(inc)) + ' accepted from peers in 24 hours · hours in UTC',
      start, bucket, series: inc, label, head, every: 3,
    });
    const offered = seriesFrom(h.outgoing_offered || h.outgoing, peers);
    const accepted = h.outgoing_offered ? sumAll(seriesFrom(h.outgoing, peers)) : null;
    drawChart(figOut, {
      title: figOut.dataset.title,
      sub: fmtInt(sumAll(offered)) + ' offered' + (accepted !== null ? ', ' + fmtInt(accepted) + ' accepted' : '') + ' in 24 hours · hours in UTC',
      note: accepted === 0 && sumAll(offered) > 0 ? 'None accepted: the peers already had every article we offered.' : '',
      start, bucket, series: offered, label, head, every: 3, empty: 'Nothing offered in this period.',
    });
  }

  function renderDaily(d, peers) {
    const fig = $('#chart-daily');
    const start = parseTime(d?.start);
    if (start === null) { fig.replaceChildren(el('p', { class: 'chart-note' }, 'The daily figures are not available right now.')); charts.delete(fig); return; }
    const bucket = (isNum(d.bucket_s) ? d.bucket_s : 86400) * 1000;
    let series = seriesFrom(d.incoming, peers);
    const n = Math.max(0, ...series.map(s => s.values.length));
    let first = 0;
    while (first < n && series.every(s => !s.values[first])) first++;
    if (n - first < 2) {
      fig.replaceChildren(el('p', { class: 'chart-note' }, 'Daily history has only just started; this chart fills in day by day.'));
      charts.delete(fig);
      return;
    }
    series = series.map(s => ({ ...s, values: s.values.slice(first) }));
    const from = start + first * bucket;
    drawChart(fig, {
      title: fig.dataset.title,
      sub: (first > 0 ? 'Records start on ' + fmtDay(from) + '. ' : '') + 'Days in UTC; today is still counting.',
      start: from, bucket, series, label: t => fmtDay(t).slice(5), head: t => fmtDay(t), every: 1, colLabel: 'Day (UTC)',
    });
  }

  /* ---------- spool and filter ---------- */
  function renderSpool(u) {
    const list = $('#buffers');
    list.replaceChildren();
    const bufs = u.spool?.buffers || [];
    let used = 0, total = 0;
    for (const b of bufs) {
      const li = el('li', { class: 'buffer' });
      const frac = isNum(b.position) && isNum(b.size) && b.size > 0 ? Math.min(1, b.position / b.size) : 0;
      used += isNum(b.cycles) && b.cycles >= 1 ? (b.size || 0) : (b.position || 0);
      total += b.size || 0;
      const meter = el('span', { class: 'meter', role: 'img', 'aria-label': (b.name || 'Buffer') + ': write position ' + Math.round(frac * 100) + '%' });
      const fill = el('span'); fill.style.width = (frac * 100).toFixed(1) + '%';
      meter.append(fill);
      li.append(el('span', { class: 'name' }, b.name || '?'), meter, el('span', { class: 'val' }, fmtBytes(b.position) + ' / ' + fmtBytes(b.size)));
      const cyc = isNum(b.cycles) && b.cycles >= 1 ? 'wrapped ' + Math.floor(b.cycles) + '× · ' : '';
      const oldest = parseTime(b.oldest);
      li.append(el('span', { class: 'detail' }, oldest !== null ? cyc + 'oldest article ' + fmtUTC(oldest) + ' UTC' : cyc + 'empty, waiting its turn'));
      list.append(li);
    }
    setText('#spool-note', total ? fmtBytes(used) + ' of ' + fmtBytes(total) + ' in use (' + fmtPct(used, total) + ').' : '');
  }

  function renderFilter(u, f, peers, now) {
    const c = u.filter || {};
    const dl = $('#filter-counters');
    dl.replaceChildren();
    for (const [k, label] of [['accepted', 'Accepted'], ['rejected', 'Rejected'], ['refused', 'Refused']]) {
      const d = el('div'); d.append(el('dt', {}, label), el('dd', {}, fmtInt(c[k]))); dl.append(d);
    }
    const since = parseTime(c.since);
    setText('#filter-note', 'Cleanfeed\'s counters' + (since !== null ? ' since it started on ' + fmtUTC(since) + ' UTC' : '') + '. Accepted articles passed the filter; refused ones were turned down before transfer.');

    const rows = $('#filterlog-rows');
    rows.replaceChildren();
    if (!f) {
      setText('#filterlog-note', 'The filter log is not available right now.');
      const tr = el('tr'); const td = cell(tr, 'No data.', 'empty'); td.colSpan = 4; rows.append(tr);
      return;
    }
    const days = isNum(f.window_days) ? f.window_days : null;
    const entries = (Array.isArray(f.entries) ? f.entries : []).filter(e => e && typeof e === 'object')
      .sort((a, b) => (parseTime(b.time) || 0) - (parseTime(a.time) || 0));
    setText('#filterlog-note', 'Articles innd rejected' + (days ? ' in the last ' + days + (days === 1 ? ' day' : ' days') : '') + ', newest first. Duplicates offered by two peers at the same moment are left out.');
    for (const e of entries) {
      const tr = el('tr');
      cell(tr, fmtUTC(parseTime(e.time)));
      cell(tr, typeof e.reason === 'string' ? e.reason : '–');
      const label = typeof e.peer === 'string' ? peers.label(e.peer) : '–';
      const td = cell(tr, '');
      td.append(keyDot(peers.colour(label)), document.createTextNode(label));
      cell(tr, typeof e.message_id === 'string' ? e.message_id : '–', 'mid');
      rows.append(tr);
    }
    if (!entries.length) {
      const tr = el('tr');
      const td = cell(tr, 'No rejections' + (days ? ' in the last ' + days + (days === 1 ? ' day.' : ' days.') : '.'), 'empty');
      td.colSpan = 4;
      rows.append(tr);
    }
  }

  /* ---------- loading ---------- */
  async function getJSON(name) {
    const res = await fetch(SRC + name, { cache: 'no-store' });
    if (!res.ok) throw new Error(name + ': HTTP ' + res.status);
    return res.json();
  }

  let lastLoad = 0, loading = false;
  async function load() {
    if (loading) return;
    loading = true;
    try {
      const [u, h, d, f] = await Promise.allSettled(['usenet.json', 'peers24h.json', 'daily.json', 'filter.json'].map(getJSON));
      const err = $('#load-error');
      if (u.status !== 'fulfilled' || !u.value || typeof u.value !== 'object') {
        err.textContent = 'The live data could not be loaded' + (u.reason ? ' (' + u.reason.message + ')' : '') + '. The raw files under Raw data may still help.';
        err.hidden = false;
        const state = $('#s-state');
        if (state && lastLoad) { state.replaceChildren(pill('lost', 'No signal')); setText('#s-state-note', 'the data could not be loaded'); }
        return;
      }
      err.hidden = true;
      const now = Date.now();
      const peers = peerIndex(u.value);
      renderHeadline(u.value, peers, now);
      renderIncoming(u.value, peers);
      renderOutgoing(u.value, peers);
      document.querySelectorAll('[data-live]').forEach(n => { n.hidden = false; });
      renderHourly(h.status === 'fulfilled' ? h.value : null, peers);
      renderDaily(d.status === 'fulfilled' ? d.value : null, peers);
      renderSpool(u.value);
      renderFilter(u.value, f.status === 'fulfilled' ? f.value : null, peers, now);
      lastLoad = now;
    } finally {
      loading = false;
    }
  }

  /* ---------- small enhancements ---------- */
  function contacts() {
    document.querySelectorAll('.contact[data-contact-user]').forEach(span => {
      const address = span.dataset.contactUser + '@' + span.dataset.contactHost;
      const a = el('a', { href: 'mailto:' + address + (span.dataset.contactSubject ? '?subject=' + encodeURIComponent(span.dataset.contactSubject) : '') }, address);
      span.replaceChildren(a);
    });
  }

  function copyButtons() {
    if (!navigator.clipboard) return;
    document.querySelectorAll('.snippet').forEach(fig => {
      const code = fig.querySelector('code');
      const btn = el('button', { type: 'button', class: 'btn' }, 'Copy');
      btn.addEventListener('click', async () => {
        try { await navigator.clipboard.writeText(code.textContent + '\n'); btn.textContent = 'Copied'; }
        catch { btn.textContent = 'Copy failed'; }
        setTimeout(() => { btn.textContent = 'Copy'; }, 2000);
      });
      fig.querySelector('figcaption').append(btn);
    });
  }

  let resizeTimer = 0;
  const redraw = () => { for (const [fig, spec] of charts) drawChart(fig, spec); };
  if ('ResizeObserver' in window) {
    let lastWidth = 0;
    new ResizeObserver(entries => {
      const w = Math.round(entries[0].contentRect.width);
      if (w === lastWidth) return;
      lastWidth = w;
      clearTimeout(resizeTimer);
      resizeTimer = setTimeout(redraw, 120);
    }).observe(document.querySelector('#status'));
  }

  contacts();
  copyButtons();
  load();
  setInterval(() => { if (!document.hidden) load(); }, REFRESH_MS);
  document.addEventListener('visibilitychange', () => { if (!document.hidden && Date.now() - lastLoad > REFRESH_MS) load(); });
})();
