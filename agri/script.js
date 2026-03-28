/* ============================================================
   script.js — AgriMonitor frontend logic
   ============================================================ */

'use strict';

// ── Config ───────────────────────────────────────────────────
const API = { satellite: 'api/satellite.php', analysis: 'api/analysis.php', history: 'api/history.php' };
const DEFAULT_CENTER = [41.595, -93.610];  // Demo farm, Iowa
const DEFAULT_ZOOM   = 13;

// Leaflet draw plugin loaded check
const DRAW_AVAILABLE = typeof L !== 'undefined' && typeof L.Draw !== 'undefined';

// ── State ─────────────────────────────────────────────────────
const S = {
  map: null, satelliteLayer: null, overlayLayer: null,
  drawControl: null, drawnLayer: null, currentPolygon: null,
  activeLayer: 'rgb', activeDate: todayStr(),
  activeDays: 30, farmId: null, farms: [],
  compareMode: false, compareDate: null,
  analysis: null, history: null,
  charts: {},
};

// ── Utilities ─────────────────────────────────────────────────
function todayStr() { return new Date().toISOString().slice(0,10); }
function fmtNum(v, d=3) { return v !== null && v !== undefined ? parseFloat(v).toFixed(d) : '—'; }
function clamp01(v) { return Math.max(0, Math.min(1, v)); }
function scoreClass(n) { return n >= 65 ? 'good' : n >= 35 ? 'warn' : 'danger'; }
function riskClass(r) { return r === 'none' ? 'none' : r === 'low' ? 'low' : r === 'medium' ? 'medium' : 'high'; }

let _toastTimer;
function toast(msg, type = '') {
  const el = document.getElementById('toast');
  el.textContent = msg;
  el.className = 'show ' + type;
  clearTimeout(_toastTimer);
  _toastTimer = setTimeout(() => { el.className = ''; }, 3200);
}

function setLoading(show) {
  document.getElementById('loading').classList.toggle('show', show);
}

// ── Map init ──────────────────────────────────────────────────
function initMap() {
  S.map = L.map('map', { center: DEFAULT_CENTER, zoom: DEFAULT_ZOOM, zoomControl: false, attributionControl: true });

  // Base satellite layer (ESRI – no key)
  S.satelliteLayer = L.tileLayer(
    'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
    { attribution: '© Esri, Maxar', maxZoom: 20 }
  ).addTo(S.map);

  // Labels overlay
  L.tileLayer(
    'https://services.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}',
    { attribution: '', maxZoom: 20, opacity: 0.7 }
  ).addTo(S.map);

  // Draw control
  const drawnItems = new L.FeatureGroup();
  S.map.addLayer(drawnItems);

  if (DRAW_AVAILABLE) {
    S.drawControl = new L.Control.Draw({
      edit: { featureGroup: drawnItems, remove: true },
      draw: {
        polygon: { shapeOptions: { color: '#6bcf80', fillColor: '#4aa35e', fillOpacity: 0.15, weight: 2 } },
        polyline: false, rectangle: { shapeOptions: { color: '#6bcf80', fillColor: '#4aa35e', fillOpacity: 0.12 } },
        circle: false, marker: false, circlemarker: false,
      },
    });
    S.map.addControl(S.drawControl);

    S.map.on(L.Draw.Event.CREATED, (e) => {
      drawnItems.clearLayers();
      drawnItems.addLayer(e.layer);
      S.drawnLayer = e.layer;
      S.currentPolygon = e.layer.toGeoJSON();
      document.getElementById('draw-btn').classList.remove('active');
      runAnalysis();
    });
    S.map.on(L.Draw.Event.DELETED, () => { S.currentPolygon = null; clearAnalysis(); });
  }

  // Click on map to show coordinates in status
  S.map.on('click', (e) => {
    document.getElementById('status-coords').textContent =
      `${e.latlng.lat.toFixed(5)}, ${e.latlng.lng.toFixed(5)}`;
  });
}

// ── Layer switcher ────────────────────────────────────────────
function switchLayer(layer) {
  S.activeLayer = layer;
  document.querySelectorAll('.layer-tab').forEach(t =>
    t.classList.toggle('active', t.dataset.layer === layer));
  updateLegend(layer);
  if (S.currentPolygon) loadOverlay();
}

const LEGENDS = {
  ndvi:        { label:'NDVI (Vegetation)', gradient:'linear-gradient(90deg,#9b2226,#ee9b00,#e9d8a6,#94d2bd,#005f73)', lo:'−1', hi:'1' },
  ndwi:        { label:'NDWI (Water)',      gradient:'linear-gradient(90deg,#8B4513,#DEB887,#ADD8E6,#4169E1,#000080)', lo:'−1', hi:'1' },
  moisture:    { label:'Soil Moisture',     gradient:'linear-gradient(90deg,#D2691E,#F4A460,#AFEEEE,#4682B4,#000080)', lo:'Dry', hi:'Wet' },
  temperature: { label:'Thermal Index',     gradient:'linear-gradient(90deg,#313695,#74add1,#fee090,#f46d43,#a50026)', lo:'Cool', hi:'Hot' },
  rgb:         { label:'True Colour (RGB)', gradient:'', lo:'', hi:'' },
};
function updateLegend(layer) {
  const L_ = LEGENDS[layer] || LEGENDS.rgb;
  const el = document.getElementById('legend');
  if (!L_.gradient) { el.style.display = 'none'; return; }
  el.style.display = 'block';
  el.querySelector('.legend-title').textContent = L_.label;
  el.querySelector('.legend-bar').style.background = L_.gradient;
  const lbl = el.querySelectorAll('.legend-labels span');
  if (lbl[0]) lbl[0].textContent = L_.lo;
  if (lbl[1]) lbl[1].textContent = L_.hi;
}

// ── Overlay (GIBS WMS) ────────────────────────────────────────
async function loadOverlay() {
  if (!S.currentPolygon) return;
  const bbox = bboxFromGeojson(S.currentPolygon);
  const params = new URLSearchParams({ layer: S.activeLayer, date: S.activeDate, bbox: bbox.join(',') });

  try {
    const res = await fetch(`${API.satellite}?${params}`);
    const data = await res.json();

    if (S.overlayLayer) { S.map.removeLayer(S.overlayLayer); S.overlayLayer = null; }

    if (data.image_base64) {
      const bounds = [[bbox[1], bbox[0]], [bbox[3], bbox[2]]];
      S.overlayLayer = L.imageOverlay(`data:${data.image_mime};base64,${data.image_base64}`, bounds, { opacity: 0.8 }).addTo(S.map);
    } else if (data.gibs_wms_url) {
      // Fallback to GIBS tile
      const bounds = [[bbox[1], bbox[0]], [bbox[3], bbox[2]]];
      S.overlayLayer = L.imageOverlay(data.gibs_wms_url, bounds, { opacity: 0.7 }).addTo(S.map);
    }

    const cloud = data.catalog?.cloud;
    document.getElementById('status-cloud').textContent = cloud !== null ? `☁ ${cloud}%` : '';
  } catch { /* overlay failure is non-critical */ }
}

// ── Analysis ──────────────────────────────────────────────────
async function runAnalysis() {
  if (!S.currentPolygon) { toast('Draw a farmland polygon first'); return; }
  setLoading(true);
  document.getElementById('save-farm-btn').disabled = false;

  try {
    const body = { geojson: S.currentPolygon, date: S.activeDate, farm_id: S.farmId };
    const res  = await fetch(API.analysis, { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify(body) });
    const data = await res.json();
    if (data.error) { toast(data.error, 'error'); return; }

    S.analysis = data;
    renderAnalysis(data);
    loadOverlay();
    await loadHistory();
    fitToPolygon();
  } catch(e) {
    toast('Analysis failed: ' + e.message, 'error');
  } finally { setLoading(false); }
}

function renderAnalysis(d) {
  const ndvi = d.indices?.ndvi?.mean ?? 0;
  const ndwi = d.indices?.ndwi?.mean ?? 0;
  const mois = d.indices?.moisture?.mean ?? 0;
  const vegScore = d.vegetation_score ?? 0;

  // Metric cards
  setMetric('m-ndvi', fmtNum(ndvi), ndvi >= 0.5 ? 'good' : ndvi >= 0.2 ? 'warn' : 'danger', Math.round(clamp01((ndvi+1)/2)*100));
  setMetric('m-ndwi', fmtNum(ndwi), ndwi >= 0.2 ? 'danger' : ndwi >= 0 ? 'warn' : 'good', Math.round(clamp01((ndwi+1)/2)*100));
  setMetric('m-mois', fmtNum(mois), mois >= 0.2 ? 'good' : mois >= 0 ? 'warn' : 'danger', Math.round(clamp01((mois+1)/2)*100));
  setMetric('m-veg',  `${Math.round(vegScore)}`, scoreClass(vegScore), vegScore);

  // Weather
  const w = d.weather;
  document.getElementById('m-temp').textContent  = w ? `${w.temp_max ?? '—'}° / ${w.temp_min ?? '—'}°` : '—';
  document.getElementById('m-rain').textContent  = w ? `${w.rainfall_mm ?? 0} mm` : '—';
  document.getElementById('m-area').textContent  = `${d.area_ha ?? '—'} ha`;

  // Risk pills
  setAlert('alert-flood',   d.flood_risk);
  setAlert('alert-drought', d.drought_risk);

  // Recommendations
  const recList = document.getElementById('rec-list');
  recList.innerHTML = '';
  const icons = { drought:'🌵', flood:'🌊', vegetation:'🌿', default:'💡' };
  (d.recommendations || []).forEach(r => {
    const icon = r.includes('irrig') || r.includes('moisture') ? '💧' :
                 r.includes('rain') || r.includes('flood') ? '🌊' :
                 r.includes('pest') || r.includes('monitor') ? '🔍' : '💡';
    recList.innerHTML += `<div class="rec-item"><span class="rec-icon">${icon}</span><span>${r}</span></div>`;
  });

  if (d.simulated) toast('Demo mode: Sentinel credentials not configured. Showing simulated data.', '');
}

function setMetric(id, val, cls, pct) {
  const card = document.getElementById(id);
  if (!card) return;
  card.querySelector('.metric-value').textContent = val;
  card.querySelector('.metric-value').className   = `metric-value ${cls}`;
  const fill = card.querySelector('.gauge-fill');
  if (fill) { fill.style.width = pct + '%'; fill.className = `gauge-fill ${cls}`; }
}

function setAlert(id, risk) {
  const el = document.getElementById(id);
  if (!el) return;
  el.className = `alert-pill ${risk}`;
  const labels = { none:'None', low:'Low', medium:'Medium', high:'HIGH' };
  el.querySelector('span').textContent = el.dataset.label + ': ' + (labels[risk] ?? risk);
}

function clearAnalysis() {
  ['m-ndvi','m-ndwi','m-mois','m-veg'].forEach(id => setMetric(id, '—', '', 0));
}

// ── History & Charts ──────────────────────────────────────────
async function loadHistory() {
  const bbox = S.currentPolygon ? bboxFromGeojson(S.currentPolygon) : null;
  const lat  = bbox ? (bbox[1]+bbox[3])/2 : DEFAULT_CENTER[0];
  const lng  = bbox ? (bbox[0]+bbox[2])/2 : DEFAULT_CENTER[1];
  const params = new URLSearchParams({ lat, lng, days: S.activeDays, farm_id: S.farmId || '' });
  if (S.compareMode && S.compareDate) params.set('compare_date', S.compareDate);

  const res  = await fetch(`${API.history}?${params}`);
  const data = await res.json();
  S.history  = data;
  renderCharts(data);
  if (S.compareMode) renderCompare(data);
}

function renderCharts(data) {
  const series  = data.series || [];
  const labels  = series.map(s => s.date.slice(5));    // MM-DD
  const ndvis   = series.map(s => s.ndvi);
  const ndwis   = series.map(s => s.ndwi);
  const rains   = series.map(s => s.rainfall_mm ?? 0);
  const temps   = series.map(s => s.temp_max ?? null);
  const vegScores = series.map(s => s.vegetation_score ?? 0);

  destroyChart('ndvi');
  destroyChart('weather');
  destroyChart('veg');

  const gridColor = 'rgba(74,163,94,0.07)';
  const axisColor = '#2a4030';

  // NDVI / NDWI chart
  S.charts.ndvi = new Chart(document.getElementById('chart-ndvi'), {
    type: 'line',
    data: {
      labels,
      datasets: [
        { label: 'NDVI', data: ndvis, borderColor: '#6bcf80', backgroundColor: 'rgba(107,207,128,0.1)', tension: 0.4, pointRadius: 0, fill: true, borderWidth: 2 },
        { label: 'NDWI', data: ndwis, borderColor: '#4a9fd4', backgroundColor: 'rgba(74,159,212,0.07)', tension: 0.4, pointRadius: 0, fill: true, borderWidth: 1.5, borderDash:[4,3] },
      ],
    },
    options: chartOpts('NDVI / NDWI', gridColor, axisColor, [-1, 1]),
  });

  // Weather chart
  S.charts.weather = new Chart(document.getElementById('chart-weather'), {
    data: {
      labels,
      datasets: [
        { type:'bar',  label:'Rainfall (mm)',  data: rains, backgroundColor: 'rgba(74,159,212,0.4)', yAxisID:'y1', order:2 },
        { type:'line', label:'Temp Max (°C)',  data: temps, borderColor: '#f5a623', tension: 0.4, pointRadius:0, yAxisID:'y2', order:1, borderWidth:1.5 },
      ],
    },
    options: {
      responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
      plugins: { legend: { labels: { color: '#5a7a62', font:{ size:10, family:'DM Mono' } } } },
      scales: {
        x:  { ticks:{ color:'#2a4030', font:{size:9}, maxTicksLimit:8 }, grid:{ color:gridColor } },
        y1: { position:'left',  ticks:{ color:'#4a9fd4', font:{size:9} }, grid:{ color:gridColor } },
        y2: { position:'right', ticks:{ color:'#f5a623', font:{size:9} }, grid:{ display:false } },
      },
    },
  });

  // Vegetation score
  S.charts.veg = new Chart(document.getElementById('chart-veg'), {
    type: 'line',
    data: {
      labels,
      datasets: [{
        label: 'Vegetation Score',
        data: vegScores,
        borderColor: '#b5f45a',
        backgroundColor: 'rgba(181,244,90,0.08)',
        fill: true, tension: 0.4, pointRadius: 0, borderWidth: 2,
      }],
    },
    options: chartOpts('Vegetation Score (0-100)', gridColor, axisColor, [0, 100]),
  });
}

function chartOpts(title, gridColor, axisColor, minMax) {
  return {
    responsive: true, maintainAspectRatio: false,
    interaction: { mode: 'index', intersect: false },
    plugins: {
      legend: { labels: { color: '#5a7a62', font:{ size:10, family:'DM Mono' } } },
      tooltip: { backgroundColor: '#111a15', titleColor: '#6bcf80', bodyColor: '#c8d8cc', borderColor: '#2a5c35', borderWidth: 1 },
    },
    scales: {
      x: { ticks:{ color: axisColor, font:{size:9}, maxTicksLimit:8 }, grid:{ color: gridColor } },
      y: { min: minMax[0], max: minMax[1], ticks:{ color: axisColor, font:{size:9} }, grid:{ color: gridColor } },
    },
  };
}

function destroyChart(key) {
  if (S.charts[key]) { S.charts[key].destroy(); delete S.charts[key]; }
}

// ── Compare mode ──────────────────────────────────────────────
function renderCompare(data) {
  const panel = document.getElementById('compare-panel');
  if (!data.compare) { panel.classList.remove('open'); return; }
  panel.classList.add('open');

  const curr = S.analysis?.indices;
  const comp = data.compare;

  const rows = [
    { k: 'NDVI',     cv: curr?.ndvi?.mean,     cc: comp.ndvi },
    { k: 'NDWI',     cv: curr?.ndwi?.mean,     cc: comp.ndwi },
    { k: 'Moisture', cv: curr?.moisture?.mean,  cc: comp.moisture },
  ];

  document.getElementById('compare-date-curr').textContent = S.activeDate;
  document.getElementById('compare-date-comp').textContent = comp.date;

  const tbody = document.getElementById('compare-rows');
  tbody.innerHTML = rows.map(r => {
    const delta = r.cv !== undefined && r.cc !== undefined ? (r.cv - r.cc) : null;
    const dStr  = delta !== null ? (delta >= 0 ? `+${fmtNum(delta)}` : fmtNum(delta)) : '—';
    const dCls  = delta !== null ? (delta >= 0 ? 'delta-pos' : 'delta-neg') : '';
    return `<div class="compare-val"><span>${r.k}</span><span>${fmtNum(r.cv)}</span><span>${fmtNum(r.cc)}</span><span class="${dCls}">${dStr}</span></div>`;
  }).join('');
}

// ── Farm save / load ──────────────────────────────────────────
async function saveFarm() {
  if (!S.currentPolygon) return;
  const name = prompt('Farm name:', 'My Farm');
  if (!name) return;

  const bbox = bboxFromGeojson(S.currentPolygon);
  const area = S.analysis?.area_ha ?? 0;
  const lat  = (bbox[1]+bbox[3])/2;
  const lng  = (bbox[0]+bbox[2])/2;

  // Persist locally (in real app this hits a save-farm.php)
  const farm = { id: Date.now(), name, geojson: S.currentPolygon, area_ha: area, centroid_lat: lat, centroid_lng: lng };
  S.farms.push(farm);
  localStorage.setItem('agri_farms', JSON.stringify(S.farms));
  renderFarmList();
  toast(`"${name}" saved`, 'success');
}

function loadFarmsFromStorage() {
  try { S.farms = JSON.parse(localStorage.getItem('agri_farms') || '[]'); } catch { S.farms = []; }
  renderFarmList();
}

function renderFarmList() {
  const el = document.getElementById('farm-list');
  if (!el) return;
  el.innerHTML = S.farms.length ? '' : '<div style="color:var(--text-dim);font-size:11px;padding:4px 0">No saved farms yet.</div>';
  S.farms.forEach(f => {
    const item = document.createElement('div');
    item.className = 'farm-item' + (f.id === S.farmId ? ' active' : '');
    item.innerHTML = `<div class="farm-dot"></div><div class="farm-name">${f.name}</div><div class="farm-area">${f.area_ha} ha</div>`;
    item.addEventListener('click', () => loadFarm(f));
    el.appendChild(item);
  });
}

function loadFarm(farm) {
  S.farmId = farm.id;
  S.currentPolygon = farm.geojson;

  if (S.drawnLayer) { S.map.removeLayer(S.drawnLayer); }
  S.drawnLayer = L.geoJSON(farm.geojson, {
    style: { color: '#6bcf80', fillColor: '#4aa35e', fillOpacity: 0.15, weight: 2 }
  }).addTo(S.map);

  renderFarmList();
  runAnalysis();
  fitToPolygon();
}

function fitToPolygon() {
  if (!S.drawnLayer) return;
  try { S.map.fitBounds(S.drawnLayer.getBounds(), { padding: [40, 40] }); } catch {}
}

// ── PDF report ─────────────────────────────────────────────────
function generatePDF() {
  if (!S.analysis) { toast('Run an analysis first', 'error'); return; }
  const d = S.analysis;
  const w = window.open('', '_blank', 'width=900,height=700');
  const ndvi = fmtNum(d.indices?.ndvi?.mean);
  const ndwi = fmtNum(d.indices?.ndwi?.mean);
  const mois = fmtNum(d.indices?.moisture?.mean);
  const vegScore = Math.round(d.vegetation_score ?? 0);

  const recs = (d.recommendations || []).map(r => `<li>${r}</li>`).join('');

  w.document.write(`<!DOCTYPE html><html><head>
  <meta charset="utf-8"><title>AgriMonitor Report – ${d.date}</title>
  <style>
    body{font-family:Georgia,serif;margin:40px;color:#1a2a1a;background:#fff}
    h1{color:#2a6640;font-size:28px;border-bottom:3px solid #4aa35e;padding-bottom:12px}
    h2{color:#2a6640;font-size:16px;margin:24px 0 8px}
    .meta{color:#666;font-size:13px;margin-bottom:24px}
    .grid{display:grid;grid-template-columns:repeat(3,1fr);gap:16px;margin:16px 0}
    .card{background:#f0f7f2;border:1px solid #cde8d4;border-radius:8px;padding:16px;text-align:center}
    .card .label{font-size:11px;color:#666;letter-spacing:1px;text-transform:uppercase}
    .card .value{font-size:28px;font-weight:700;color:#2a6640;margin:6px 0}
    .risk-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin:12px 0}
    .risk{padding:10px 16px;border-radius:6px;font-size:13px}
    .risk.none{background:#e8f5e9;color:#2a6640} .risk.low{background:#fff8e1;color:#f57f17}
    .risk.medium{background:#fff3e0;color:#e65100} .risk.high{background:#fce4ec;color:#b71c1c}
    ul{margin:8px 0 0 18px;line-height:2}
    table{width:100%;border-collapse:collapse;font-size:13px}
    th{background:#2a6640;color:#fff;padding:8px 12px;text-align:left}
    td{padding:7px 12px;border-bottom:1px solid #ddd}
    .footer{margin-top:48px;font-size:11px;color:#999;border-top:1px solid #ddd;padding-top:12px}
    @media print{body{margin:20px}}
  </style></head><body>
  <h1>🌿 AgriMonitor — Satellite Analysis Report</h1>
  <div class="meta">Date: <strong>${d.date}</strong> &nbsp;|&nbsp; Area: <strong>${d.area_ha} ha</strong> &nbsp;|&nbsp; Generated: ${new Date().toLocaleString()}</div>

  <h2>Index Summary</h2>
  <div class="grid">
    <div class="card"><div class="label">NDVI</div><div class="value">${ndvi}</div><div class="label">Vegetation</div></div>
    <div class="card"><div class="label">NDWI</div><div class="value">${ndwi}</div><div class="label">Water Index</div></div>
    <div class="card"><div class="label">Moisture</div><div class="value">${mois}</div><div class="label">Soil Moisture</div></div>
    <div class="card"><div class="label">Veg Score</div><div class="value">${vegScore}</div><div class="label">/ 100</div></div>
    <div class="card"><div class="label">Flood Risk</div><div class="value" style="font-size:18px">${d.flood_risk?.toUpperCase()}</div><div class="label">&nbsp;</div></div>
    <div class="card"><div class="label">Drought Risk</div><div class="value" style="font-size:18px">${d.drought_risk?.toUpperCase()}</div><div class="label">&nbsp;</div></div>
  </div>

  ${d.weather ? `
  <h2>Weather Conditions</h2>
  <table>
    <tr><th>Parameter</th><th>Value</th></tr>
    <tr><td>Max Temperature</td><td>${d.weather.temp_max ?? '—'} ${d.weather.unit_temp ?? '°C'}</td></tr>
    <tr><td>Min Temperature</td><td>${d.weather.temp_min ?? '—'} ${d.weather.unit_temp ?? '°C'}</td></tr>
    <tr><td>Rainfall</td><td>${d.weather.rainfall_mm ?? '—'} mm</td></tr>
    <tr><td>Humidity</td><td>${d.weather.humidity ?? '—'} %</td></tr>
  </table>` : ''}

  <h2>AI Recommendations</h2>
  <ul>${recs}</ul>

  <div class="footer">
    Generated by AgriMonitor — Satellite Agriculture Monitoring System<br>
    Data sources: Sentinel-2 L2A (ESA Copernicus), Open-Meteo, NASA GIBS<br>
    ${d.simulated ? '⚠ Note: Sentinel Hub not configured — data is simulated for demonstration.' : ''}
  </div>
  <script>window.onload = () => { window.print(); }<\/script>
  </body></html>`);
  w.document.close();
}

// ── GeoJSON bbox helper ───────────────────────────────────────
function bboxFromGeojson(gj) {
  const coords = [];
  const collect = (c) => {
    if (typeof c[0] === 'number') { coords.push(c); }
    else c.forEach(collect);
  };
  const features = gj.features || [{ geometry: gj.geometry || gj }];
  features.forEach(f => collect(f.geometry?.coordinates || []));
  const lngs = coords.map(c=>c[0]), lats = coords.map(c=>c[1]);
  return [Math.min(...lngs), Math.min(...lats), Math.max(...lngs), Math.max(...lats)];
}

// ── Event wiring ──────────────────────────────────────────────
function wireEvents() {
  // Layer tabs
  document.querySelectorAll('.layer-tab').forEach(btn =>
    btn.addEventListener('click', () => switchLayer(btn.dataset.layer)));

  // Date picker
  const dp = document.getElementById('date-picker');
  dp.value = S.activeDate;
  dp.addEventListener('change', () => {
    S.activeDate = dp.value;
    if (S.currentPolygon) runAnalysis();
  });

  // Period buttons
  document.querySelectorAll('.date-btn').forEach(btn =>
    btn.addEventListener('click', () => {
      document.querySelectorAll('.date-btn').forEach(b => b.classList.remove('active'));
      btn.classList.add('active');
      S.activeDays = parseInt(btn.dataset.days, 10);
      if (S.history) loadHistory();
    }));

  // Compare button
  document.getElementById('compare-btn').addEventListener('click', () => {
    S.compareMode = !S.compareMode;
    document.getElementById('compare-btn').classList.toggle('active', S.compareMode);
    if (S.compareMode) {
      const d = prompt('Enter comparison date (YYYY-MM-DD):', date30DaysAgo());
      if (d) { S.compareDate = d; loadHistory(); }
      else S.compareMode = false;
    } else {
      document.getElementById('compare-panel').classList.remove('open');
    }
  });

  // Draw button
  document.getElementById('draw-btn').addEventListener('click', () => {
    if (!DRAW_AVAILABLE) { toast('Draw plugin not loaded — reload page', 'error'); return; }
    document.getElementById('draw-btn').classList.add('active');
    new L.Draw.Polygon(S.map).enable();
  });

  // Map controls
  document.getElementById('btn-zoomin').addEventListener('click',  () => S.map.zoomIn());
  document.getElementById('btn-zoomout').addEventListener('click', () => S.map.zoomOut());
  document.getElementById('btn-home').addEventListener('click', () => S.map.setView(DEFAULT_CENTER, DEFAULT_ZOOM));
  document.getElementById('btn-locate').addEventListener('click', () => {
    navigator.geolocation.getCurrentPosition(p =>
      S.map.setView([p.coords.latitude, p.coords.longitude], 14));
  });

  // Draw polygon toolbar hide button
  document.getElementById('btn-draw-tool').addEventListener('click', () => {
    const btn = document.getElementById('draw-btn');
    btn.click();
  });

  // Sidebar toggle
  document.getElementById('sidebar-toggle').addEventListener('click', () => {
    const sb = document.getElementById('sidebar');
    sb.classList.toggle('collapsed');
    const tog = document.getElementById('sidebar-toggle');
    const collapsed = sb.classList.contains('collapsed');
    tog.style.left = collapsed ? '0' : 'var(--sidebar-w)';
    tog.innerHTML  = collapsed ? '›' : '‹';
  });

  // Save farm
  document.getElementById('save-farm-btn').addEventListener('click', saveFarm);

  // PDF
  document.getElementById('pdf-btn').addEventListener('click', generatePDF);

  // Login modal
  document.getElementById('login-close').addEventListener('click', () =>
    document.getElementById('login-modal').classList.remove('open'));
  document.getElementById('login-skip').addEventListener('click', () =>
    document.getElementById('login-modal').classList.remove('open'));
  document.getElementById('user-btn').addEventListener('click', () =>
    document.getElementById('login-modal').classList.add('open'));

  // Login form (demo only)
  document.getElementById('login-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const un = document.getElementById('login-user').value;
    toast(`Welcome, ${un}! (Demo mode — no backend auth)`, 'success');
    document.getElementById('header-user').textContent = un;
    document.getElementById('login-modal').classList.remove('open');
  });
}

function date30DaysAgo() {
  const d = new Date(); d.setDate(d.getDate()-30);
  return d.toISOString().slice(0,10);
}

// ── Boot ──────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
  initMap();
  wireEvents();
  updateLegend('rgb');
  loadFarmsFromStorage();

  // Auto-load demo data
  setTimeout(async () => {
    setLoading(true);
    try { await loadHistory(); } catch {} finally { setLoading(false); }
  }, 500);
});
