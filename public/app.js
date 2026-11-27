/* DHS Reporter – Vanilla JS SPA */
'use strict';

const App = (() => {

  // ── Konstanten ─────────────────────────────────────────────────────────────
  const API_BASE   = '/api';
  const TOKEN_KEY  = 'dhs_token';
  const USER_KEY   = 'dhs_user';
  const TOKEN_TTL  = 86400;

  // ── App-State ──────────────────────────────────────────────────────────────
  const s = {
    activeTab:      'kpi',
    kpiFrom:        yesterday(),
    kpiTo:          yesterday(),
    chartFrom:      daysAgo(30),
    chartTo:        today(),
    analysisPeriod: 'all',
    charts:         [],
    analysisCharts: [],
    leafletMap:     null,
    mapMarkers:     [],
    coordCache:     {},
    mapData:        null,
    chartsLoaded:   false,
    analysisLoaded: false,
  };

  // ── Auth ───────────────────────────────────────────────────────────────────
  function getToken()    { return localStorage.getItem(TOKEN_KEY); }
  function getUsername() { return localStorage.getItem(USER_KEY); }

  function saveSession(token, username) {
    localStorage.setItem(TOKEN_KEY, token);
    localStorage.setItem(USER_KEY,  username);
  }

  function clearSession() {
    localStorage.removeItem(TOKEN_KEY);
    localStorage.removeItem(USER_KEY);
  }

  function isLoggedIn() {
    const token = getToken();
    if (!token) return false;
    try {
      const decoded = atob(token);
      const parts   = decoded.split(':');
      if (parts.length < 2) return false;
      const ts = parseInt(parts[1], 10);
      return !isNaN(ts) && (Date.now() / 1000) - ts < TOKEN_TTL;
    } catch {
      return false;
    }
  }

  // ── API-Hilfsfunktion ──────────────────────────────────────────────────────
  async function api(method, path, body = null, params = null) {
    const url = new URL(API_BASE + path, location.origin);
    if (params) {
      Object.entries(params).forEach(([k, v]) => {
        if (v !== null && v !== undefined && v !== '') url.searchParams.set(k, v);
      });
    }
    const opts = {
      method,
      headers: { 'Content-Type': 'application/json' },
    };
    const token = getToken();
    if (token) opts.headers['Authorization'] = `Bearer ${token}`;
    if (body)  opts.body = JSON.stringify(body);

    const res  = await fetch(url.toString(), opts);
    const json = await res.json();
    if (!res.ok) throw new Error(json.error || `HTTP ${res.status}`);
    return json;
  }

  // ── Views ──────────────────────────────────────────────────────────────────
  function showView(name) {
    document.querySelectorAll('.view').forEach(v => v.classList.add('hidden'));
    const el = document.getElementById('view-' + name);
    if (el) el.classList.remove('hidden');
  }

  // ── Login ──────────────────────────────────────────────────────────────────
  function initLogin() {
    showView('login');
    const form  = document.getElementById('login-form');
    const errEl = document.getElementById('login-error');
    const btn   = document.getElementById('login-btn');

    form.onsubmit = async (e) => {
      e.preventDefault();
      errEl.textContent = '';
      const username = document.getElementById('username').value.trim();
      const password = document.getElementById('password').value;
      if (!username || !password) { errEl.textContent = 'Bitte alle Felder ausfüllen.'; return; }

      setBtn(btn, true, 'Anmelden…');
      try {
        const data = await api('POST', '/login', { username, password });
        saveSession(data.token, data.username);
        initDashboard();
      } catch (err) {
        errEl.textContent = err.message;
      } finally {
        setBtn(btn, false, 'Anmelden');
      }
    };
  }

  // ── Dashboard ──────────────────────────────────────────────────────────────
  function initDashboard() {
    showView('dashboard');
    document.getElementById('dash-username').textContent = getUsername() ?? '';

    // Datumseingaben initialisieren
    document.getElementById('kpi-from').value   = s.kpiFrom;
    document.getElementById('kpi-to').value     = s.kpiTo;
    document.getElementById('chart-from').value = s.chartFrom;
    document.getElementById('chart-to').value   = s.chartTo;

    // Tabs
    document.querySelectorAll('.tab-btn').forEach(btn => {
      btn.onclick = () => switchTab(btn.dataset.tab);
    });

    // Logout
    document.getElementById('logout-btn').onclick = () => {
      clearSession();
      destroyCharts();
      destroyAnalysisCharts();
      if (s.leafletMap) { s.leafletMap.remove(); s.leafletMap = null; }
      s.mapData = null; s.coordCache = {};
      s.chartsLoaded = false; s.analysisLoaded = false;
      initLogin();
    };

    // KPI-Formular
    document.getElementById('kpi-form').onsubmit = (e) => {
      e.preventDefault();
      s.kpiFrom = document.getElementById('kpi-from').value;
      s.kpiTo   = document.getElementById('kpi-to').value;
      loadKpis();
    };

    // Chart-Formular
    document.getElementById('chart-form').onsubmit = (e) => {
      e.preventDefault();
      s.chartFrom    = document.getElementById('chart-from').value;
      s.chartTo      = document.getElementById('chart-to').value;
      s.chartsLoaded = false;
      loadCharts();
    };

    // Analyse-Zeitraum-Umschalter
    document.querySelectorAll('.period-btn').forEach(btn => {
      btn.onclick = () => {
        document.querySelectorAll('.period-btn').forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
        s.analysisPeriod  = btn.dataset.period;
        s.analysisLoaded  = false;
        loadAnalysis();
      };
    });

    // Karte
    document.getElementById('map-btn').onclick = () => openMap();

    // Karten-Toggles (Listener bereits via inline onchange im HTML)

    switchTab('kpi');
    loadKpis();
  }

  function switchTab(tab) {
    if (s.activeTab === tab) return;
    s.activeTab = tab;

    document.querySelectorAll('.tab-btn').forEach(b => {
      b.classList.toggle('active', b.dataset.tab === tab);
      b.setAttribute('aria-selected', b.dataset.tab === tab ? 'true' : 'false');
    });
    document.querySelectorAll('.tab-content').forEach(c => {
      c.classList.toggle('hidden', c.dataset.tab !== tab);
    });

    if (tab === 'chart'    && !s.chartsLoaded)   loadCharts();
    if (tab === 'analysis' && !s.analysisLoaded) loadAnalysis();
  }

  // ── KPIs ───────────────────────────────────────────────────────────────────
  async function loadKpis() {
    const btn     = document.getElementById('kpi-btn');
    const errEl   = document.getElementById('kpi-error');
    const content = document.getElementById('kpi-content');

    setBtn(btn, true, 'Lädt…');
    errEl.textContent = '';
    content.classList.add('hidden');

    try {
      const data = await api('GET', '/kpis', null, { from: s.kpiFrom, to: s.kpiTo });
      renderKpis(data);
      content.classList.remove('hidden');
    } catch (err) {
      errEl.textContent = err.message;
    } finally {
      setBtn(btn, false, 'Auswerten');
    }
  }

  function renderKpis(data) {
    document.getElementById('kpi-members-count').textContent  = data.members.count;
    document.getElementById('kpi-donations-count').textContent = data.donations.count + ' Spender';
    document.getElementById('kpi-donations-total').textContent = fmtCurrency(data.donations.total);
    document.getElementById('kpi-orders-count').textContent   = data.orders.count;
    document.getElementById('kpi-orders-total').textContent   = fmtCurrency(data.orders.total);
    document.getElementById('kpi-period').textContent         = `Zeitraum: ${data.period.from} – ${data.period.to}`;
  }

  // ── Charts ─────────────────────────────────────────────────────────────────
  async function loadCharts() {
    const btn   = document.getElementById('chart-btn');
    const errEl = document.getElementById('chart-error');

    setBtn(btn, true, 'Lädt…');
    errEl.textContent = '';

    try {
      const data = await api('GET', '/chart', null, { from: s.chartFrom, to: s.chartTo });
      s.chartsLoaded = true;
      setTimeout(() => renderCharts(data), 50);
    } catch (err) {
      errEl.textContent = err.message;
    } finally {
      setBtn(btn, false, 'Diagramme laden');
    }
  }

  function renderCharts(data) {
    destroyCharts();
    const labels = data.labels.map(d => {
      const [, m, dd] = d.split('-');
      return `${dd}.${m}.`;
    });

    const c1 = createDualChart('chart-members', labels,
      { label: 'Anzahl',  data: data.members.counts,   color: 'rgba(200,16,46,0.75)' },
      { label: 'Summe €', data: data.members.totals,   color: 'rgba(200,16,46,1)'    });
    const c2 = createDualChart('chart-donations', labels,
      { label: 'Anzahl',  data: data.donations.counts, color: 'rgba(255,140,0,0.75)' },
      { label: 'Summe €', data: data.donations.totals, color: 'rgba(255,140,0,1)'    });
    const c3 = createBarChart('chart-orders', 'Anzahl', labels, data.orders.counts, 'rgba(30,100,200,0.75)');

    if (c1) s.charts.push(c1);
    if (c2) s.charts.push(c2);
    if (c3) s.charts.push(c3);
  }

  // ── Analyse ────────────────────────────────────────────────────────────────
  async function loadAnalysis() {
    const loadingEl = document.getElementById('analysis-loading');
    const errEl     = document.getElementById('analysis-error');
    const content   = document.getElementById('analysis-content');

    loadingEl.classList.remove('hidden');
    errEl.textContent = '';
    content.classList.add('hidden');
    destroyAnalysisCharts();

    try {
      const data = await api('GET', '/analysis', null, { period: s.analysisPeriod });
      s.analysisLoaded = true;
      renderAnalysis(data);
      content.classList.remove('hidden');
    } catch (err) {
      errEl.textContent = err.message;
    } finally {
      loadingEl.classList.add('hidden');
    }
  }

  function renderAnalysis(data) {
    // Insights-Listen befüllen
    for (const section of ['members', 'donations', 'orders']) {
      const el = document.getElementById(`insights-${section}`);
      if (el) {
        el.innerHTML = (data[section].insights || [])
          .map(i => `<li>${renderMd(i)}</li>`)
          .join('');
      }
    }

    const periodEl = document.getElementById('analysis-period');
    if (periodEl) periodEl.textContent = `Zeitraum: ${data.from} – ${data.to}`;

    setTimeout(() => {
      // Mitglieder
      buildWeekdayChart('ac-members-wd', data.members.weekday, '#c8102e');
      buildMonthChart  ('ac-members-mo', data.members.month,   '#c8102e');

      // Spenden (dual)
      buildDualWeekdayChart('ac-donations-wd', data.donations.weekday, 'rgba(255,140,0,0.75)', 'rgba(255,140,0,1)');
      buildDualMonthChart  ('ac-donations-mo', data.donations.month,   'rgba(255,140,0,0.75)', 'rgba(255,140,0,1)');

      // Bestellungen
      buildWeekdayChart('ac-orders-wd', data.orders.weekday, '#1e64c8');
      buildMonthChart  ('ac-orders-mo', data.orders.month,   '#1e64c8');
      if (data.orders.hour) buildHourChart('ac-orders-hr', data.orders.hour, '#1e64c8');
    }, 100);
  }

  // ── Karte ──────────────────────────────────────────────────────────────────
  function openMap() {
    document.getElementById('modal-map').classList.remove('hidden');

    setTimeout(() => {
      if (!s.leafletMap) {
        s.leafletMap = L.map('leaflet-map', { zoomControl: true }).setView([51.2, 10.4], 6);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
          attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
          maxZoom: 18,
        }).addTo(s.leafletMap);
      }
      setTimeout(() => s.leafletMap.invalidateSize(), 100);
      if (!s.mapData) {
        loadMapData();
      } else {
        renderMapMarkers();
      }
    }, 350);
  }

  function closeMap() {
    document.getElementById('modal-map').classList.add('hidden');
  }

  async function loadMapData() {
    const statusEl = document.getElementById('map-status');
    statusEl.textContent = 'Lade Daten…';

    try {
      const data = await api('GET', '/map', null, { from: s.kpiFrom, to: s.kpiTo });
      s.mapData = data;

      // Einzigartige Orte für Geocoding sammeln
      const seen  = new Set();
      const queue = [];
      for (const loc of [...data.members, ...data.donations]) {
        const key = coordKey(loc);
        if (!seen.has(key)) { seen.add(key); queue.push(loc); }
      }

      for (let i = 0; i < queue.length; i++) {
        const loc = queue[i];
        statusEl.textContent = `Geocodiere ${i + 1}/${queue.length}: ${loc.city || loc.plz}`;
        const coords = await geocode(loc);
        s.coordCache[coordKey(loc)] = coords;
        renderMapMarkers();
      }
      statusEl.textContent = '';
      renderMapMarkers();
    } catch (err) {
      statusEl.textContent = 'Fehler: ' + err.message;
    }
  }

  async function geocode(loc) {
    const key = coordKey(loc);
    if (key in s.coordCache) return s.coordCache[key];

    try {
      const res = await api('GET', '/geocode', null, {
        plz:     loc.plz     || '',
        city:    loc.city    || '',
        country: loc.country || 'DE',
      });
      return res.lat != null ? [parseFloat(res.lat), parseFloat(res.lng)] : null;
    } catch {
      return null;
    }
  }

  function renderMapMarkers() {
    if (!s.leafletMap || !s.mapData) return;

    s.mapMarkers.forEach(m => s.leafletMap.removeLayer(m));
    s.mapMarkers = [];

    const showMembers   = document.getElementById('toggle-members')?.checked   ?? true;
    const showDonations = document.getElementById('toggle-donations')?.checked ?? true;
    const data          = s.mapData;

    const maxCount = Math.max(
      ...data.members.map(l => l.count),
      ...data.donations.map(l => l.count),
      1
    );

    if (showMembers) {
      for (const loc of data.members) {
        const c = s.coordCache[coordKey(loc)];
        if (!c) continue;
        const r = radius(loc.count, maxCount);
        const m = L.circleMarker(c, { radius: r, color: '#c8102e', fillColor: '#c8102e', fillOpacity: 0.55, weight: 1.5 })
          .bindPopup(`<strong>${escHtml(loc.city || loc.plz)}</strong><br>Mitglieder: <strong>${loc.count}</strong>`);
        m.addTo(s.leafletMap);
        s.mapMarkers.push(m);
      }
    }

    if (showDonations) {
      for (const loc of data.donations) {
        const c = s.coordCache[coordKey(loc)];
        if (!c) continue;
        const r = radius(loc.count, maxCount);
        const m = L.circleMarker(c, { radius: r, color: '#ff8c00', fillColor: '#ff8c00', fillOpacity: 0.55, weight: 1.5 })
          .bindPopup(`<strong>${escHtml(loc.city || loc.plz)}</strong><br>Spender: <strong>${loc.count}</strong><br>Summe: <strong>${fmtCurrency(loc.total || 0)}</strong>`);
        m.addTo(s.leafletMap);
        s.mapMarkers.push(m);
      }
    }
  }

  function radius(count, max) {
    return Math.max(6, Math.round(8 + (count / max) * 22));
  }

  function coordKey(loc) {
    return `${loc.plz || ''}_${loc.city || ''}_${loc.country || 'DE'}`.toLowerCase();
  }

  // ── Detail-Modal ───────────────────────────────────────────────────────────
  async function openDetail(type) {
    const modal   = document.getElementById('modal-detail');
    const titleEl = document.getElementById('detail-title');
    const loadEl  = document.getElementById('detail-loading');
    const errEl   = document.getElementById('detail-error');
    const content = document.getElementById('detail-content');

    const titles = { members: 'Mitglieder', donations: 'Spenden', orders: 'Bestellungen' };
    titleEl.textContent = titles[type] || type;
    content.innerHTML   = '';
    errEl.textContent   = '';
    loadEl.classList.remove('hidden');
    modal.classList.remove('hidden');

    try {
      const data = await api('GET', '/detail', null, { type, from: s.kpiFrom, to: s.kpiTo });
      renderDetailTable(data, content);
    } catch (err) {
      errEl.textContent = err.message;
    } finally {
      loadEl.classList.add('hidden');
    }
  }

  function renderDetailTable(data, container) {
    if (!data.rows || data.rows.length === 0) {
      container.innerHTML = '<p class="no-data">Keine Daten im gewählten Zeitraum.</p>';
      return;
    }

    const keys  = Object.keys(data.rows[0]);
    const table = document.createElement('table');
    table.className = 'detail-table';

    const thead     = table.createTHead();
    const headerRow = thead.insertRow();
    data.columns.forEach(col => {
      const th = document.createElement('th');
      th.textContent = col;
      headerRow.appendChild(th);
    });

    const tbody = table.createTBody();
    data.rows.forEach(row => {
      const tr = tbody.insertRow();
      keys.forEach(key => {
        const td = tr.insertCell();
        const v  = row[key];
        td.textContent = v ?? '';
      });
    });

    container.appendChild(table);
  }

  function closeDetail() {
    document.getElementById('modal-detail').classList.add('hidden');
  }

  // ── Chart-Fabriken ─────────────────────────────────────────────────────────
  function createDualChart(canvasId, labels, counts, totals) {
    const canvas = document.getElementById(canvasId);
    if (!canvas) return null;
    return new Chart(canvas, {
      type: 'bar',
      data: {
        labels,
        datasets: [
          {
            label: counts.label,
            data: counts.data,
            backgroundColor: counts.color,
            borderRadius: 4,
            yAxisID: 'yCount',
            order: 2,
          },
          {
            label: totals.label,
            data: totals.data,
            type: 'line',
            borderColor: totals.color,
            backgroundColor: 'transparent',
            borderWidth: 2,
            pointRadius: 3,
            fill: false,
            yAxisID: 'yTotal',
            order: 1,
          },
        ],
      },
      options: {
        responsive: true,
        interaction: { mode: 'index', intersect: false },
        plugins: { legend: { display: true, position: 'top' } },
        scales: {
          x: { ticks: { maxRotation: 45, font: { size: 10 } } },
          yCount: { type: 'linear', position: 'left',  beginAtZero: true, title: { display: true, text: 'Anzahl' }, ticks: { precision: 0 } },
          yTotal: { type: 'linear', position: 'right', beginAtZero: true, title: { display: true, text: '€'      }, grid: { drawOnChartArea: false } },
        },
      },
    });
  }

  function createBarChart(canvasId, label, labels, data, color) {
    const canvas = document.getElementById(canvasId);
    if (!canvas) return null;
    return new Chart(canvas, {
      type: 'bar',
      data: { labels, datasets: [{ label, data, backgroundColor: color, borderRadius: 4 }] },
      options: {
        responsive: true,
        plugins: { legend: { display: false } },
        scales: {
          x: { ticks: { maxRotation: 45, font: { size: 10 } } },
          y: { beginAtZero: true, ticks: { precision: 0 } },
        },
      },
    });
  }

  function barOptions(showLegend) {
    return {
      responsive: true,
      plugins: { legend: { display: showLegend } },
      scales: {
        x: { ticks: { maxRotation: 0, font: { size: 11 } } },
        y: { beginAtZero: true, ticks: { precision: 0 } },
      },
    };
  }

  function buildWeekdayChart(id, data, color) {
    const canvas = document.getElementById(id);
    if (!canvas) return;
    const full = hexOrRgba(color, 0.85);
    const dim  = hexOrRgba(color, 0.35);
    const c = new Chart(canvas, {
      type: 'bar',
      data: {
        labels: data.map(d => d.label),
        datasets: [{
          label: 'Anzahl',
          data:  data.map(d => d.count),
          backgroundColor: data.map((_, i) => i >= 5 ? dim : full),
          borderRadius: 4,
        }],
      },
      options: barOptions(false),
    });
    s.analysisCharts.push(c);
  }

  function buildMonthChart(id, data, color) {
    const canvas = document.getElementById(id);
    if (!canvas) return;
    const c = new Chart(canvas, {
      type: 'bar',
      data: {
        labels: data.map(d => d.label),
        datasets: [{ label: 'Anzahl', data: data.map(d => d.count), backgroundColor: hexOrRgba(color, 0.8), borderRadius: 4 }],
      },
      options: barOptions(false),
    });
    s.analysisCharts.push(c);
  }

  function buildDualWeekdayChart(id, data, barColor, lineColor) {
    const canvas = document.getElementById(id);
    if (!canvas) return;
    const c = new Chart(canvas, {
      type: 'bar',
      data: {
        labels: data.map(d => d.label),
        datasets: [
          { label: 'Anzahl',  data: data.map(d => d.count), backgroundColor: barColor, borderRadius: 4, yAxisID: 'yCount', order: 2 },
          { label: 'Summe €', data: data.map(d => d.total), type: 'line', borderColor: lineColor, backgroundColor: 'transparent', borderWidth: 2, pointRadius: 3, fill: false, yAxisID: 'yTotal', order: 1 },
        ],
      },
      options: {
        responsive: true,
        plugins: { legend: { display: true, position: 'top' } },
        scales: {
          x: { ticks: { maxRotation: 0, font: { size: 11 } } },
          yCount: { type: 'linear', position: 'left',  beginAtZero: true, title: { display: true, text: 'Anzahl' }, ticks: { precision: 0 } },
          yTotal: { type: 'linear', position: 'right', beginAtZero: true, title: { display: true, text: '€'      }, grid: { drawOnChartArea: false } },
        },
      },
    });
    s.analysisCharts.push(c);
  }

  function buildDualMonthChart(id, data, barColor, lineColor) {
    buildDualWeekdayChart(id, data, barColor, lineColor);
  }

  function buildHourChart(id, data, color) {
    const canvas = document.getElementById(id);
    if (!canvas) return;
    const c = new Chart(canvas, {
      type: 'bar',
      data: {
        labels: data.map(d => d.label),
        datasets: [{ label: 'Bestellungen', data: data.map(d => d.count), backgroundColor: hexOrRgba(color, 0.75), borderRadius: 3 }],
      },
      options: {
        responsive: true,
        plugins: { legend: { display: false } },
        scales: {
          x: { ticks: { maxRotation: 45, font: { size: 9 } } },
          y: { beginAtZero: true, ticks: { precision: 0 } },
        },
      },
    });
    s.analysisCharts.push(c);
  }

  function destroyCharts() {
    s.charts.forEach(c => c.destroy());
    s.charts = [];
  }

  function destroyAnalysisCharts() {
    s.analysisCharts.forEach(c => c.destroy());
    s.analysisCharts = [];
  }

  // ── Hilfsfunktionen ────────────────────────────────────────────────────────
  function today() {
    return new Date().toISOString().split('T')[0];
  }

  function yesterday() {
    const d = new Date();
    d.setDate(d.getDate() - 1);
    return d.toISOString().split('T')[0];
  }

  function daysAgo(n) {
    const d = new Date();
    d.setDate(d.getDate() - n);
    return d.toISOString().split('T')[0];
  }

  function fmtCurrency(v) {
    return new Intl.NumberFormat('de-DE', { style: 'currency', currency: 'EUR' }).format(v);
  }

  function renderMd(text) {
    return text.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
  }

  function escHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function hexOrRgba(color, alpha) {
    if (color.startsWith('rgba') || color.startsWith('rgb')) return color;
    const r = parseInt(color.slice(1, 3), 16);
    const g = parseInt(color.slice(3, 5), 16);
    const b = parseInt(color.slice(5, 7), 16);
    return `rgba(${r},${g},${b},${alpha})`;
  }

  function setBtn(btn, loading, label) {
    btn.disabled     = loading;
    btn.textContent  = label;
  }

  // ── Init ───────────────────────────────────────────────────────────────────
  document.addEventListener('DOMContentLoaded', () => {
    if (isLoggedIn()) initDashboard();
    else              initLogin();
  });

  // Öffentliche API (für inline-Handler im HTML)
  return {
    openDetail,
    openMap,
    closeMap,
    closeDetail,
    refreshMapMarkers: renderMapMarkers,
  };

})();
