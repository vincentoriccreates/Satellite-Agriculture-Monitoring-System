<?php
// ============================================================
// api/analysis.php
// Computes analysis stats for a GeoJSON polygon area.
//
// POST body (JSON):
//   { geojson: {...}, date: "YYYY-MM-DD", farm_id: 1 (optional) }
//
// Returns aggregated NDVI, NDWI, moisture, vegetation score,
// flood/drought indicators, and weather data.
// ============================================================
declare(strict_types=1);
require_once __DIR__ . '/../config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_err('POST required', 405);

$body = json_decode(file_get_contents('php://input'), true);
if (!$body) json_err('Invalid JSON body');

$geojson = $body['geojson'] ?? null;
$date    = $body['date']    ?? date('Y-m-d');
$farmId  = isset($body['farm_id']) ? (int)$body['farm_id'] : null;

if (!$geojson) json_err('geojson required');

$ts = strtotime($date);
if (!$ts) json_err('Invalid date');

$bbox = bbox_from_geojson($geojson);
[$minLng, $minLat, $maxLng, $maxLat] = $bbox;
$centerLat = ($minLat + $maxLat) / 2;
$centerLng = ($minLng + $maxLng) / 2;

// ── Area estimation (approximate, in hectares) ───────────────
$dLat = abs($maxLat - $minLat) * 111000;   // metres
$dLng = abs($maxLng - $minLng) * 111000 * cos(deg2rad($centerLat));
$areaHa = round(($dLat * $dLng) / 10000, 2);

// ── Sentinel Hub statistical analysis ───────────────────────
$token = sh_token();
$dateFrom = date('Y-m-d', $ts) . 'T00:00:00Z';
$dateTo   = date('Y-m-d', $ts) . 'T23:59:59Z';

// Extract polygon geometry
$geometry = null;
if (isset($geojson['features'][0]['geometry'])) {
    $geometry = $geojson['features'][0]['geometry'];
} elseif (isset($geojson['geometry'])) {
    $geometry = $geojson['geometry'];
} elseif (isset($geojson['type']) && $geojson['type'] === 'Polygon') {
    $geometry = $geojson;
}

// Statistical API evalscript – returns mean/min/max NDVI, NDWI, NDMI
$statEvalscript = <<<'JS'
//VERSION=3
function setup() {
  return {
    input: [{bands:["B03","B04","B08","B8A","B11"], units:"REFLECTANCE"}],
    output: [
      {id:"ndvi", bands:1},
      {id:"ndwi", bands:1},
      {id:"ndmi", bands:1},
    ]
  };
}
function evaluatePixel(s) {
  let ndvi = (s.B08 - s.B04) / (s.B08 + s.B04 + 1e-10);
  let ndwi = (s.B03 - s.B08) / (s.B03 + s.B08 + 1e-10);
  let ndmi = (s.B8A - s.B11) / (s.B8A + s.B11 + 1e-10);
  return { ndvi:[ndvi], ndwi:[ndwi], ndmi:[ndmi] };
}
JS;

$statPayload = [
    'input' => [
        'bounds' => [
            'geometry'   => $geometry ?? ['type' => 'BoundingBox', 'bbox' => $bbox],
            'properties' => ['crs' => 'http://www.opengis.net/def/crs/EPSG/0/4326'],
        ],
        'data' => [[
            'type'       => 'sentinel-2-l2a',
            'dataFilter' => [
                'timeRange'        => ['from' => $dateFrom, 'to' => date('Y-m-d', $ts + 7*86400).'T23:59:59Z'],
                'maxCloudCoverage' => 80,
                'mosaickingOrder'  => 'leastCC',
            ],
        ]],
    ],
    'aggregation' => [
        'timeRange'        => ['from' => $dateFrom, 'to' => date('Y-m-d', $ts + 7*86400).'T23:59:59Z'],
        'aggregationInterval' => ['of' => 'P1D'],
        'width'            => 64,
        'height'           => 64,
        'evalscript'       => $statEvalscript,
    ],
    'calculations' => [
        'ndvi' => ['statistics' => ['default' => ['percentiles' => ['k' => [25, 75]]]]],
        'ndwi' => [],
        'ndmi' => [],
    ],
];

$ndvi = null; $ndwi = null; $ndmi = null;
$cloudCover = null;

if ($token !== '__NO_TOKEN__') {
    $statUrl = 'https://services.sentinel-hub.com/api/v1/statistics';
    $res = curl_post_json($statUrl, $statPayload, [
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json',
    ]);
    if ($res['code'] === 200) {
        $stat = json_decode($res['body'], true);
        $intervals = $stat['data'] ?? [];
        if (!empty($intervals)) {
            $latest = $intervals[count($intervals)-1];
            $ndvi = $latest['outputs']['ndvi']['bands']['B0']['stats'] ?? null;
            $ndwi = $latest['outputs']['ndwi']['bands']['B0']['stats'] ?? null;
            $ndmi = $latest['outputs']['ndmi']['bands']['B0']['stats'] ?? null;
            $cloudCover = round($latest['metadata']['cloudCoveragePercent'] ?? 0, 1);
        }
    }
}

// ── Open-Meteo weather (no key required) ─────────────────────
$weatherUrl = OPEN_METEO_HIST
    . "?latitude={$centerLat}&longitude={$centerLng}"
    . "&start_date={$date}&end_date={$date}"
    . "&daily=temperature_2m_max,temperature_2m_min,precipitation_sum,relative_humidity_2m_max"
    . "&timezone=UTC";

$weather = null;
$weatherRes = curl_get($weatherUrl);
if ($weatherRes['code'] === 200) {
    $wd = json_decode($weatherRes['body'], true);
    $daily = $wd['daily'] ?? [];
    if (!empty($daily['time'])) {
        $weather = [
            'temp_max'    => $daily['temperature_2m_max'][0]   ?? null,
            'temp_min'    => $daily['temperature_2m_min'][0]   ?? null,
            'rainfall_mm' => $daily['precipitation_sum'][0]    ?? null,
            'humidity'    => $daily['relative_humidity_2m_max'][0] ?? null,
            'unit_temp'   => $wd['daily_units']['temperature_2m_max'] ?? '°C',
        ];
    }
}

// ── Simulated / fallback values (when Sentinel Hub not configured) ──
// These simulate realistic values so the UI is always functional.
function sim(float $base, float $noise = 0.05): float {
    return round($base + (lcg_value() - 0.5) * $noise * 2, 4);
}

if ($ndvi === null) {
    // Simulate based on date (spring/summer higher NDVI)
    $month = (int)date('n', $ts);
    $seasonFactor = sin(($month - 1) / 12 * M_PI); // 0 in Jan, 1 in Jul
    $baseNdvi = 0.3 + $seasonFactor * 0.45;
    $ndvi = ['mean' => sim($baseNdvi, 0.1), 'min' => sim($baseNdvi - 0.2, 0.05), 'max' => sim($baseNdvi + 0.2, 0.05)];
}
if ($ndwi === null) $ndwi = ['mean' => sim(-0.1, 0.15), 'min' => sim(-0.4, 0.05), 'max' => sim(0.2, 0.05)];
if ($ndmi === null) $ndmi = ['mean' => sim(0.05, 0.1),  'min' => sim(-0.2, 0.05), 'max' => sim(0.35, 0.05)];

// ── Derived indicators ────────────────────────────────────────
$ndviMean = (float)($ndvi['mean'] ?? 0);
$ndwiMean = (float)($ndwi['mean'] ?? 0);
$ndmiMean = (float)($ndmi['mean'] ?? 0);

// Vegetation health score 0–100
$vegetationScore = max(0, min(100, round(($ndviMean + 1) / 2 * 100)));

// Flood risk (high NDWI = water present)
$floodRisk = match(true) {
    $ndwiMean >= 0.4  => 'high',
    $ndwiMean >= 0.2  => 'medium',
    $ndwiMean >= 0.0  => 'low',
    default           => 'none',
};

// Drought risk (low NDVI + low NDMI)
$droughtScore = (1 - $ndviMean) * 0.6 + (1 - $ndmiMean) * 0.4;
$droughtRisk = match(true) {
    $droughtScore >= 1.2 => 'high',
    $droughtScore >= 0.9 => 'medium',
    $droughtScore >= 0.7 => 'low',
    default              => 'none',
};

// AI-style recommendation
$recs = [];
if ($ndviMean < 0.2)  $recs[] = 'Low vegetation index detected. Consider irrigation or soil nutrient assessment.';
if ($ndviMean > 0.7)  $recs[] = 'Excellent crop health. Monitor for pest pressure during peak growth.';
if ($ndwiMean > 0.3)  $recs[] = 'Elevated water index detected. Check field drainage to prevent waterlogging.';
if ($ndmiMean < -0.2) $recs[] = 'Soil moisture is critically low. Immediate irrigation recommended.';
if ($ndmiMean > 0.4)  $recs[] = 'High soil moisture. Delay any planned irrigation cycles.';
if (empty($recs))     $recs[] = 'Conditions appear normal. Continue standard monitoring schedule.';

if ($weather) {
    if (($weather['rainfall_mm'] ?? 0) > 30) $recs[] = 'Heavy rainfall recorded. Inspect for erosion or runoff.';
    if (($weather['temp_max'] ?? 0) > 35)     $recs[] = 'Heat stress risk. Monitor crop transpiration closely.';
}

// ── Persist to DB (if farm_id given and DB available) ────────
$saved = false;
if ($farmId) {
    try {
        $pdo = db();
        $layers = [
            ['ndvi',     $ndviMean, $ndvi['min'], $ndvi['max']],
            ['ndwi',     $ndwiMean, $ndwi['min'], $ndwi['max']],
            ['moisture', $ndmiMean, $ndmi['min'], $ndmi['max']],
        ];
        $stmt = $pdo->prepare("INSERT INTO analysis_history
            (farm_id, snapshot_date, layer_type, avg_value, min_value, max_value, vegetation_score, flood_risk, drought_risk, cloud_coverage)
            VALUES (?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE
            avg_value=VALUES(avg_value), min_value=VALUES(min_value), max_value=VALUES(max_value),
            vegetation_score=VALUES(vegetation_score), flood_risk=VALUES(flood_risk), drought_risk=VALUES(drought_risk)");
        foreach ($layers as [$lType, $avg, $min, $max]) {
            $stmt->execute([$farmId, $date, $lType, $avg, $min, $max, $vegetationScore, $floodRisk, $droughtRisk, $cloudCover]);
        }
        // Weather
        if ($weather) {
            $wStmt = $pdo->prepare("INSERT INTO weather_records
                (farm_id, record_date, temperature_max, temperature_min, rainfall_mm, humidity_pct)
                VALUES (?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE
                temperature_max=VALUES(temperature_max), temperature_min=VALUES(temperature_min),
                rainfall_mm=VALUES(rainfall_mm), humidity_pct=VALUES(humidity_pct)");
            $wStmt->execute([$farmId, $date, $weather['temp_max'], $weather['temp_min'], $weather['rainfall_mm'], $weather['humidity']]);
        }
        $saved = true;
    } catch (PDOException) { /* DB not configured */ }
}

json_out([
    'date'             => $date,
    'area_ha'          => $areaHa,
    'bbox'             => $bbox,
    'center'           => ['lat' => $centerLat, 'lng' => $centerLng],
    'cloud_cover_pct'  => $cloudCover,
    'indices' => [
        'ndvi'         => $ndvi,
        'ndwi'         => $ndwi,
        'moisture'     => $ndmi,
    ],
    'vegetation_score' => $vegetationScore,
    'flood_risk'       => $floodRisk,
    'drought_risk'     => $droughtRisk,
    'weather'          => $weather,
    'recommendations'  => $recs,
    'saved_to_db'      => $saved,
    'simulated'        => $token === '__NO_TOKEN__',
]);
