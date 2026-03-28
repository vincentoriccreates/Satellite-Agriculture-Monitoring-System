<?php
// ============================================================
// index.php — AgriMonitor main UI
// ============================================================
session_start();
$user = $_SESSION['username'] ?? null;
$today = date('Y-m-d');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no" />
  <title>AgriMonitor — Satellite Agriculture Monitoring</title>
  <link rel="stylesheet" href="style.css" />

  <!-- Leaflet -->
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css" />
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet.draw/1.0.4/leaflet.draw.css" />

  <!-- Chart.js -->
  <script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
</head>
<body>
<div id="app">

  <!-- ── Header ────────────────────────────────────────────── -->
  <header id="header">
    <div class="logo">
      <svg viewBox="0 0 32 32" fill="none">
        <circle cx="16" cy="16" r="14" stroke="#4aa35e" stroke-width="2"/>
        <circle cx="16" cy="16" r="6"  fill="#4aa35e" opacity=".3"/>
        <circle cx="16" cy="16" r="2"  fill="#6bcf80"/>
        <line x1="16" y1="2"  x2="16" y2="8"  stroke="#4aa35e" stroke-width="1.5"/>
        <line x1="16" y1="24" x2="16" y2="30" stroke="#4aa35e" stroke-width="1.5"/>
        <line x1="2"  y1="16" x2="8"  y2="16" stroke="#4aa35e" stroke-width="1.5"/>
        <line x1="24" y1="16" x2="30" y2="16" stroke="#4aa35e" stroke-width="1.5"/>
      </svg>
      AgriMonitor <span>SATELLITE MONITORING</span>
    </div>

    <!-- Layer tabs -->
    <div id="layer-tabs">
      <button class="layer-tab active" data-layer="rgb">🛰 True Colour</button>
      <button class="layer-tab" data-layer="ndvi">🌿 NDVI</button>
      <button class="layer-tab" data-layer="ndwi">💧 NDWI</button>
      <button class="layer-tab" data-layer="moisture">🪣 Moisture</button>
      <button class="layer-tab" data-layer="temperature">🌡 Thermal</button>
    </div>

    <div class="hdr-sep"></div>

    <!-- Date controls -->
    <div id="date-controls">
      <button class="date-btn active" data-days="7">7D</button>
      <button class="date-btn" data-days="30">30D</button>
      <button class="date-btn" data-days="90">90D</button>
      <input type="date" id="date-picker" value="<?= $today ?>" max="<?= $today ?>" />
      <button id="compare-btn">⚖ Compare</button>
    </div>

    <!-- User -->
    <button id="user-btn" style="background:none;border:1px solid var(--border);border-radius:6px;color:var(--text-dim);font-size:11px;padding:5px 12px;cursor:pointer;">
      👤 <span id="header-user"><?= htmlspecialchars($user ?? 'Sign In') ?></span>
    </button>
  </header>

  <!-- ── Body ──────────────────────────────────────────────── -->
  <div id="body-wrap">

    <!-- ── Sidebar ─────────────────────────────────────────── -->
    <aside id="sidebar">
      <div id="sidebar-inner">

        <!-- Saved Farms -->
        <div class="s-section">
          <div class="s-section-hdr">
            🗺 Saved Farms
          </div>
          <div class="s-section-body">
            <div id="farm-list"></div>
          </div>
        </div>

        <!-- Core Indices -->
        <div class="s-section">
          <div class="s-section-hdr">📡 Satellite Indices</div>
          <div class="s-section-body">
            <div class="metric-grid">
              <div class="metric-card" id="m-ndvi">
                <div class="metric-label">NDVI</div>
                <div class="metric-value">—</div>
                <div class="metric-sub">Vegetation density</div>
                <div class="gauge-bar"><div class="gauge-fill" style="width:0%"></div></div>
              </div>
              <div class="metric-card" id="m-ndwi">
                <div class="metric-label">NDWI</div>
                <div class="metric-value">—</div>
                <div class="metric-sub">Water content</div>
                <div class="gauge-bar"><div class="gauge-fill" style="width:0%"></div></div>
              </div>
              <div class="metric-card" id="m-mois">
                <div class="metric-label">Moisture</div>
                <div class="metric-value">—</div>
                <div class="metric-sub">Soil moisture</div>
                <div class="gauge-bar"><div class="gauge-fill" style="width:0%"></div></div>
              </div>
              <div class="metric-card" id="m-veg">
                <div class="metric-label">Veg Score</div>
                <div class="metric-value">—</div>
                <div class="metric-sub">Health / 100</div>
                <div class="gauge-bar"><div class="gauge-fill" style="width:0%"></div></div>
              </div>
            </div>
          </div>
        </div>

        <!-- Weather & Area -->
        <div class="s-section">
          <div class="s-section-hdr">🌤 Climate & Field</div>
          <div class="s-section-body">
            <div class="metric-grid">
              <div class="metric-card">
                <div class="metric-label">Temperature</div>
                <div class="metric-value" id="m-temp" style="font-size:14px">—</div>
                <div class="metric-sub">Max / Min °C</div>
              </div>
              <div class="metric-card">
                <div class="metric-label">Rainfall</div>
                <div class="metric-value" id="m-rain" style="font-size:14px">—</div>
                <div class="metric-sub">Today</div>
              </div>
              <div class="metric-card" style="grid-column:1/-1">
                <div class="metric-label">Field Area</div>
                <div class="metric-value" id="m-area" style="font-size:16px">—</div>
                <div class="metric-sub">Hectares (draw polygon to measure)</div>
              </div>
            </div>
          </div>
        </div>

        <!-- Risk Alerts -->
        <div class="s-section">
          <div class="s-section-hdr">⚠ Risk Indicators</div>
          <div class="s-section-body">
            <div id="alert-flood"   class="alert-pill none" data-label="Flood">
              <div class="alert-dot"></div><span>Flood: None</span>
            </div>
            <div id="alert-drought" class="alert-pill none" data-label="Drought">
              <div class="alert-dot"></div><span>Drought: None</span>
            </div>
          </div>
        </div>

        <!-- NDVI / NDWI Chart -->
        <div class="s-section">
          <div class="s-section-hdr">📈 Index Trend</div>
          <div class="s-section-body">
            <div class="chart-wrap"><canvas id="chart-ndvi" class="chart"></canvas></div>
          </div>
        </div>

        <!-- Weather Chart -->
        <div class="s-section">
          <div class="s-section-hdr">🌧 Weather History</div>
          <div class="s-section-body">
            <div class="chart-wrap"><canvas id="chart-weather" class="chart"></canvas></div>
          </div>
        </div>

        <!-- Vegetation Score Chart -->
        <div class="s-section">
          <div class="s-section-hdr">🌱 Vegetation Score</div>
          <div class="s-section-body">
            <div class="chart-wrap"><canvas id="chart-veg" class="chart"></canvas></div>
          </div>
        </div>

        <!-- Compare Panel -->
        <div class="s-section" id="compare-section" style="display:none">
          <div class="s-section-hdr">⚖ Comparison</div>
          <div class="s-section-body">
            <div id="compare-panel">
              <div class="compare-col">
                <div class="col-date" id="compare-date-curr">Today</div>
              </div>
              <div class="compare-col">
                <div class="col-date" id="compare-date-comp">—</div>
              </div>
            </div>
            <div id="compare-rows" style="margin-top:10px"></div>
          </div>
        </div>

        <!-- Recommendations -->
        <div class="s-section">
          <div class="s-section-hdr">💡 AI Recommendations</div>
          <div class="s-section-body">
            <div id="rec-list">
              <div class="rec-item"><span class="rec-icon">💡</span><span>Draw a polygon on the map to analyse farmland.</span></div>
            </div>
          </div>
        </div>

        <!-- Save / Export -->
        <div class="s-section">
          <div class="s-section-hdr">💾 Actions</div>
          <div class="s-section-body" style="display:flex;flex-direction:column;gap:8px">
            <button id="save-farm-btn" disabled>💾 Save Farmland</button>
            <button id="pdf-btn">📄 Export PDF Report</button>
          </div>
        </div>

      </div><!-- /sidebar-inner -->
    </aside>

    <!-- Sidebar toggle handle -->
    <button id="sidebar-toggle">‹</button>

    <!-- ── Map area ─────────────────────────────────────────── -->
    <div id="map-wrap">

      <!-- Loading overlay -->
      <div id="loading">
        <div class="spinner"></div>
      </div>

      <!-- Map -->
      <div id="map"></div>

      <!-- Draw button -->
      <button id="draw-btn">
        ✏ Draw Farmland
      </button>
      <button id="btn-draw-tool" style="display:none"></button>

      <!-- Map controls -->
      <div id="map-controls">
        <button class="map-ctrl-btn" id="btn-zoomin"  title="Zoom In">+</button>
        <button class="map-ctrl-btn" id="btn-zoomout" title="Zoom Out">−</button>
        <button class="map-ctrl-btn" id="btn-home"    title="Home">⌂</button>
        <button class="map-ctrl-btn" id="btn-locate"  title="My Location">◎</button>
      </div>

      <!-- Legend -->
      <div id="legend" style="display:none">
        <div class="legend-title">NDVI (Vegetation)</div>
        <div class="legend-bar"></div>
        <div class="legend-labels"><span>−1</span><span>1</span></div>
      </div>

      <!-- Status chips -->
      <div id="map-status">
        <div class="status-chip"><div class="chip-dot"></div> Sentinel-2 / GIBS Tiles</div>
        <div class="status-chip" id="status-coords">Click map for coords</div>
        <div class="status-chip" id="status-cloud"></div>
      </div>

    </div><!-- /map-wrap -->
  </div><!-- /body-wrap -->
</div><!-- /app -->

<!-- Toast -->
<div id="toast"></div>

<!-- Login Modal -->
<div id="login-modal">
  <div class="modal-box">
    <h2>🌿 AgriMonitor</h2>
    <p>Sign in to save farms and access historical data.</p>
    <form id="login-form" style="display:flex;flex-direction:column;gap:10px">
      <input type="text"     id="login-user" class="form-input" placeholder="Username" required />
      <input type="password" id="login-pass" class="form-input" placeholder="Password" required />
      <button type="submit" class="form-btn">Sign In</button>
    </form>
    <button class="modal-skip" id="login-skip">Continue without signing in →</button>
    <button class="modal-skip" id="login-close" style="margin-top:4px;opacity:.4">✕ Close</button>
    <p style="font-size:10px;color:var(--text-dim);text-align:center">Demo: any username / password</p>
  </div>
</div>

<!-- Leaflet JS + Draw plugin -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet.draw/1.0.4/leaflet.draw.js"></script>

<!-- App JS -->
<script src="script.js"></script>

<script>
// Show compare section when compare mode active
document.getElementById('compare-btn').addEventListener('click', function() {
  document.getElementById('compare-section').style.display =
    this.classList.contains('active') ? 'block' : 'none';
});
</script>
</body>
</html>
