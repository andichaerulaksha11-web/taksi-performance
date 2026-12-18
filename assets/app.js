(function () {
  'use strict';
  var D = JSON.parse(document.getElementById('dpm-data').textContent);
  var NF = new Intl.NumberFormat('id-ID');
  var NF2 = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2, minimumFractionDigits: 2 });
  var rp = function (n) { return 'Rp ' + NF.format(Math.round(n)); };
  var $ = function (id) { return document.getElementById(id); };
  var esc = function (s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var C = { navy: '#204685', muted: '#5B6577', line: '#DDE3EE', grid: '#EEF1F6', warm: '#B45309', soft: '#7C8BA5' };
  var CHANNEL_COLORS = ['#1F9D6A', '#D97706', '#2563EB', '#9333EA', '#DC2626', '#0891B2', '#64748B'];

  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  Chart.defaults.font.family = "'Plus Jakarta Sans', system-ui, sans-serif";
  Chart.defaults.color = C.muted;
  if (reduce) Chart.defaults.animation = false;

  /* ---------- Cards ---------- */
  $('period').textContent = D.period;
  function deltaText(el, d) {
    if (d === null || d === undefined || !D.prevPeriod) { el.textContent = 'Belum ada pembanding bulan lalu'; return; }
    var cls = d > 0 ? 'up' : d < 0 ? 'down' : '';
    var sign = d > 0 ? '+' : '';
    el.innerHTML = '<span class="' + cls + '">' + sign + NF.format(d) + '%</span> dibanding ' + esc(D.prevPeriod);
  }
  $('k-revenue').textContent = rp(D.cards.revenue.value);
  $('k-avgRevenue').textContent = rp(D.cards.avgRevenue.value);
  $('k-retase').textContent = NF.format(D.cards.retase.value);
  $('k-avgRetase').textContent = NF2.format(D.cards.avgRetase.value);
  ['revenue', 'avgRevenue', 'retase', 'avgRetase'].forEach(function (k) { deltaText($('d-' + k), D.cards[k].delta); });

  /* ---------- Trend retase (legend interaktif) ---------- */
  var T = D.trend, channels = Object.keys(T.channels), selected = null;
  var colorOf = function (c) { return CHANNEL_COLORS[channels.indexOf(c) % CHANNEL_COLORS.length]; };
  var trendChart = new Chart($('c-trend'), {
    type: 'line',
    data: { labels: T.labels, datasets: [{ label: 'Semua channel', data: T.total, borderColor: C.navy, backgroundColor: C.navy, borderWidth: 3, pointRadius: 4, tension: .25,
      segment: { borderDash: function (ctx) { return T.partialIndex !== null && ctx.p1DataIndex === T.partialIndex ? [6, 6] : undefined; } } }] },
    options: { maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
      plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (c) { return c.dataset.label + ': ' + NF.format(c.parsed.y) + ' retase'; },
        afterBody: function (items) { return T.partialIndex !== null && items[0].dataIndex === T.partialIndex ? T.partialNote : ''; } } } },
      scales: { y: { beginAtZero: true, grid: { color: C.grid }, ticks: { callback: function (v) { return NF.format(v); } } }, x: { grid: { display: false } } } }
  });
  function renderTrend() {
    var ds = trendChart.data.datasets[0];
    var col = selected ? colorOf(selected) : C.navy;
    ds.label = selected || 'Semua channel';
    ds.data = selected ? T.channels[selected] : T.total;
    ds.borderColor = col; ds.backgroundColor = col;
    trendChart.update();
    document.querySelectorAll('#legend .chip').forEach(function (b) { b.setAttribute('aria-pressed', String((b.dataset.c || '') === (selected || ''))); });
  }
  var legend = $('legend');
  function chip(label, key, color) {
    var b = document.createElement('button');
    b.type = 'button'; b.className = 'chip'; b.dataset.c = key;
    b.innerHTML = '<i style="background:' + color + '"></i>' + esc(label);
    b.addEventListener('click', function () { selected = (key && selected !== key) ? key : null; renderTrend(); });
    legend.appendChild(b);
  }
  chip('Semua channel', '', C.navy);
  channels.forEach(function (c) { chip(c, c, colorOf(c)); });
  renderTrend();
  $('trend-note').textContent = T.partialNote ? 'Garis putus-putus: ' + T.partialNote + '.' : '';

  /* ---------- Bar horizontal ---------- */
  var valueLabels = { id: 'valueLabels', afterDatasetsDraw: function (chart) {
    var ctx = chart.ctx, m = chart.getDatasetMeta(0); ctx.save(); ctx.fillStyle = '#000'; ctx.font = "600 12px 'Plus Jakarta Sans', sans-serif"; ctx.textBaseline = 'middle';
    m.data.forEach(function (bar, i) { ctx.fillText(NF.format(chart.data.datasets[0].data[i]), bar.x + 6, bar.y); }); ctx.restore(); } };
  function hbar(id, rows, color) {
    new Chart($(id), { type: 'bar',
      data: { labels: rows.map(function (r) { return r.nama; }), datasets: [{ data: rows.map(function (r) { return r.retase; }), backgroundColor: color, borderRadius: 3, maxBarThickness: 20 }] },
      options: { indexAxis: 'y', maintainAspectRatio: false, layout: { padding: { right: 40 } },
        plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (c) { var r = rows[c.dataIndex]; return NF.format(r.retase) + ' retase · ' + rp(r.revenue) + ' · ' + r.days + ' hari kerja'; } } } },
        scales: { x: { beginAtZero: true, grid: { color: C.grid }, ticks: { precision: 0 } }, y: { grid: { display: false }, ticks: { color: '#000' } } } },
      plugins: [valueLabels] });
  }
  hbar('c-top', D.top, C.navy);
  hbar('c-bottom', D.bottom, C.warm);
  $('bottom-note').textContent = 'Hanya driver dengan minimal ' + D.minDays + ' hari kerja di bulan berjalan.';

  /* ---------- Scatter: peta produktivitas ---------- */
  var S = D.scatter;
  function quad(p) { var hx = p.x >= S.medianX, hy = p.y >= S.medianY; return hx && hy ? C.navy : (!hx && !hy ? C.warm : C.soft); }
  var quadrants = { id: 'quadrants', afterDraw: function (chart) {
    var a = chart.chartArea, x = chart.scales.x.getPixelForValue(S.medianX), y = chart.scales.y.getPixelForValue(S.medianY), ctx = chart.ctx;
    ctx.save(); ctx.strokeStyle = '#94A3B8'; ctx.setLineDash([5, 5]); ctx.beginPath(); ctx.moveTo(x, a.top); ctx.lineTo(x, a.bottom); ctx.moveTo(a.left, y); ctx.lineTo(a.right, y); ctx.stroke();
    ctx.setLineDash([]); ctx.fillStyle = C.muted; ctx.font = "600 12px 'Plus Jakarta Sans', sans-serif";
    ctx.textAlign = 'right'; ctx.fillText('Paling produktif', a.right - 8, a.top + 16);
    ctx.textAlign = 'left'; ctx.fillText('Pendapatan tinggi, retase rendah', a.left + 8, a.top + 16);
    ctx.fillText('Perlu perhatian', a.left + 8, a.bottom - 8);
    ctx.textAlign = 'right'; ctx.fillText('Retase tinggi, pendapatan rendah', a.right - 8, a.bottom - 8); ctx.restore(); } };
  new Chart($('c-scatter'), { type: 'scatter',
    data: { datasets: [{ data: S.points, pointRadius: 6, pointHoverRadius: 8, backgroundColor: S.points.map(quad), borderColor: '#fff', borderWidth: 1 }] },
    options: { maintainAspectRatio: false, parsing: false,
      plugins: { legend: { display: false }, tooltip: { callbacks: {
        title: function (items) { return items[0].raw.nama; },
        label: function (c) { return [NF2.format(c.raw.x) + ' retase/hari', rp(c.raw.y) + '/hari', c.raw.days + ' hari kerja']; } } } },
      scales: { x: { title: { display: true, text: 'Rata-rata retase per hari kerja' }, grid: { color: C.grid }, beginAtZero: true },
        y: { title: { display: true, text: 'Rata-rata pendapatan per hari kerja (Rp)' }, grid: { color: C.grid }, beginAtZero: true, ticks: { callback: function (v) { return NF.format(v); } } } } },
    plugins: [quadrants] });
  $('scatter-note').textContent = 'Satu titik = satu driver (minimal ' + D.minDays + ' hari kerja). Garis putus-putus = nilai tengah semua driver.';

  /* ---------- Tabel detail ---------- */
  $('table-note').textContent = D.prevPeriod
    ? D.period + ' dibandingkan dengan ' + D.prevPeriod + ' (periode tanggal yang sama). ' + D.drivers.length + ' driver.'
    : D.period + '. ' + D.drivers.length + ' driver.';
  var state = { k: 'retase', dir: 'desc', q: '' };
  var tbody = document.querySelector('#tbl tbody');
  function render() {
    var q = state.q.trim().toUpperCase();
    var rows = D.drivers.filter(function (r) { return !q || r.nama.indexOf(q) > -1 || r.unit.indexOf(q) > -1; });
    var f = state.dir === 'asc' ? 1 : -1;
    rows.sort(function (a, b) {
      var x = a[state.k], y = b[state.k];
      return (typeof x === 'string' ? x.localeCompare(y) : x - y) * f || a.nama.localeCompare(b.nama);
    });
    if (!rows.length) { tbody.innerHTML = '<tr><td colspan="5" class="empty">Tidak ada driver yang cocok.</td></tr>'; return; }
    tbody.innerHTML = rows.map(function (r) {
      var d = r.delta, cls = d > 0 ? 'up' : d < 0 ? 'down' : '', txt = D.prevPeriod ? (d > 0 ? '+' : d < 0 ? '−' : '') + NF.format(Math.abs(d)) : '–';
      var sub = D.prevPeriod ? '<span class="prev">bulan lalu: ' + NF.format(r.prevRetase) + '</span>' : '';
      return '<tr><td>' + esc(r.nama) + '</td><td>' + esc(r.unit) + '</td><td class="r">' + NF.format(r.retase) + '</td><td class="r">' + rp(r.revenue) +
        '</td><td class="r"><span class="' + cls + '">' + txt + '</span>' + sub + '</td></tr>';
    }).join('');
  }
  document.querySelectorAll('#tbl th button').forEach(function (b) {
    b.addEventListener('click', function () {
      var k = b.dataset.k; state.dir = state.k === k && state.dir === 'desc' ? 'asc' : (state.k === k ? 'desc' : (k === 'nama' || k === 'unit' ? 'asc' : 'desc')); state.k = k;
      document.querySelectorAll('#tbl th button').forEach(function (x) { x.removeAttribute('data-dir'); });
      b.setAttribute('data-dir', state.dir); render();
    });
  });
  document.querySelector('#tbl th button[data-k="retase"]').setAttribute('data-dir', 'desc');
  $('q').addEventListener('input', function (e) { state.q = e.target.value; render(); });
  render();
})();
