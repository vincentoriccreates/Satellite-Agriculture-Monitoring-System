<?php
// ============================================================
// api/satellite.php
// Returns Sentinel-2 tile URLs and evalscript metadata for
// various layer types: rgb | ndvi | ndwi | moisture | temperature
//
// GET params:
//   layer   = rgb|ndvi|ndwi|moisture|temperature
//   date    = YYYY-MM-DD   (snapshot date, defaults to today)
//   bbox    = minLng,minLat,maxLng,maxLat   (optional, used for catalog check)
//   width   = image width in px (default 512)
//   height  = image height in px (default 512)
// ============================================================
declare(strict_types=1);
require_once __DIR__ . '/../config.php';

$layer  = $_GET['layer']  ?? 'rgb';
$date   = $_GET['date']   ?? date('Y-m-d');
$bboxRaw= $_GET['bbox']   ?? null;
$width  = (int)($_GET['width']  ?? 512);
$height = (int)($_GET['height'] ?? 512);

// ── Validate date ────────────────────────────────────────────
$ts = strtotime($date);
if (!$ts) json_err('Invalid date');
$dateFrom = date('Y-m-d', $ts) . 'T00:00:00Z';
$dateTo   = date('Y-m-d', $ts) . 'T23:59:59Z';

// ── Evalscripts per layer ────────────────────────────────────
$evalscripts = [
    'rgb' => <<<'JS'
//VERSION=3
function setup() { return { input:["B04","B03","B02","dataMask"], output:{bands:4} }; }
function evaluatePixel(s) {
  return [3.5*s.B04, 3.5*s.B03, 3.5*s.B02, s.dataMask];
}
JS,
    'ndvi' => <<<'JS'
//VERSION=3
function setup() { return { input:["B08","B04","dataMask"], output:{bands:4} }; }
var ramp = [
  [-0.5, 0x9b2226],
  [-0.1, 0xae2012],
  [0.0,  0xbb3e03],
  [0.1,  0xca6702],
  [0.2,  0xee9b00],
  [0.3,  0xe9d8a6],
  [0.5,  0x94d2bd],
  [0.7,  0x0a9396],
  [0.9,  0x005f73],
  [1.0,  0x001219],
];
var viz = new ColorRampVisualizer(ramp);
function evaluatePixel(s) {
  let ndvi = (s.B08 - s.B04) / (s.B08 + s.B04);
  let c = viz.process(ndvi);
  return [...c, s.dataMask];
}
JS,
    'ndwi' => <<<'JS'
//VERSION=3
function setup() { return { input:["B03","B08","dataMask"], output:{bands:4} }; }
var ramp = [
  [-1,  0x8B4513],
  [-0.3,0xDEB887],
  [0.0, 0xF5DEB3],
  [0.1, 0xADD8E6],
  [0.3, 0x4169E1],
  [0.6, 0x00008B],
  [1.0, 0x000033],
];
var viz = new ColorRampVisualizer(ramp);
function evaluatePixel(s) {
  let ndwi = (s.B03 - s.B08) / (s.B03 + s.B08);
  let c = viz.process(ndwi);
  return [...c, s.dataMask];
}
JS,
    'moisture' => <<<'JS'
//VERSION=3
function setup() { return { input:["B8A","B11","dataMask"], output:{bands:4} }; }
var ramp = [
  [-0.8, 0xD2691E],
  [-0.5, 0xF4A460],
  [-0.2, 0xF5DEB3],
  [0.0,  0xAFEEEE],
  [0.2,  0x4682B4],
  [0.6,  0x00008B],
  [0.8,  0x000080],
];
var viz = new ColorRampVisualizer(ramp);
function evaluatePixel(s) {
  let ndmi = (s.B8A - s.B11) / (s.B8A + s.B11);
  let c = viz.process(ndmi);
  return [...c, s.dataMask];
}
JS,
    'temperature' => <<<'JS'
//VERSION=3
// Landsat-8 Band 10 (thermal) approximated via Sentinel SWIR
function setup() { return { input:["B11","B12","dataMask"], output:{bands:4} }; }
var ramp = [
  [0.0,  0x313695],
  [0.2,  0x4575b4],
  [0.4,  0x74add1],
  [0.6,  0xfee090],
  [0.8,  0xf46d43],
  [1.0,  0xa50026],
];
var viz = new ColorRampVisualizer(ramp);
function evaluatePixel(s) {
  let heat = (s.B11 + s.B12) / 2;
  let c = viz.process(Math.min(heat / 0.6, 1));
  return [...c, s.dataMask];
}
JS,
];

if (!array_key_exists($layer, $evalscripts)) json_err('Unknown layer type');

// ── Build default bbox if none supplied ──────────────────────
$bbox = $bboxRaw ? array_map('floatval', explode(',', $bboxRaw))
                 : [-93.62, 41.59, -93.60, 41.60]; // demo Iowa farm

// ── Attempt Sentinel Hub catalog search ─────────────────────
$token = sh_token();
$catalogPayload = [
    'bbox'     => $bbox,
    'datetime' => date('Y-m-d', strtotime('-7 days')) . 'T00:00:00Z/' . $dateTo,
    'collections' => ['sentinel-2-l2a'],
    'limit'    => 5,
    'filter'   => 'eo:cloud_cover < 30',
    'filter-lang' => 'cql2-text',
];

$catalogResult = ['items' => [], 'cloud' => null];
if ($token !== '__NO_TOKEN__') {
    $res = curl_post_json(SH_CATALOG_URL, $catalogPayload, [
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json',
    ]);
    if ($res['code'] === 200) {
        $cat = json_decode($res['body'], true);
        $items = $cat['features'] ?? [];
        $catalogResult['items'] = array_map(fn($f) => [
            'id'          => $f['id'] ?? '',
            'date'        => substr($f['properties']['datetime'] ?? '', 0, 10),
            'cloud_cover' => round($f['properties']['eo:cloud_cover'] ?? 0, 1),
        ], $items);
        if (!empty($items)) {
            $catalogResult['cloud'] = round($items[0]['properties']['eo:cloud_cover'] ?? 0, 1);
        }
    }
}

// ── Build Sentinel Hub WMS-style tile URL template ──────────
// This works as a Leaflet tile layer URL via the Sentinel Hub OGC endpoint.
// Format: https://services.sentinel-hub.com/ogc/wms/{INSTANCE_ID}
// For users without an instance, we fall back to a simulated NDVI tile overlay.

$instanceId = ''; // Set your Sentinel Hub WMS Instance ID here

// Build a direct process API request for a preview PNG
$processPayload = [
    'input' => [
        'bounds' => [
            'bbox'             => $bbox,
            'properties'       => ['crs' => 'http://www.opengis.net/def/crs/EPSG/0/4326'],
        ],
        'data' => [[
            'type'             => 'sentinel-2-l2a',
            'dataFilter'       => [
                'timeRange'    => ['from' => $dateFrom, 'to' => $dateTo],
                'maxCloudCoverage' => 50,
                'mosaickingOrder' => 'leastCC',
            ],
        ]],
    ],
    'output' => [
        'width'  => $width,
        'height' => $height,
        'responses' => [['identifier' => 'default', 'format' => ['type' => 'image/png']]],
    ],
    'evalscript' => $evalscripts[$layer],
];

$imageBase64 = null;
$imageMimeType = 'image/png';

if ($token !== '__NO_TOKEN__') {
    $res = curl_post_json(SH_PROCESS_URL, $processPayload, [
        'Authorization: Bearer ' . $token,
        'Accept: image/png',
        'Content-Type: application/json',
    ]);
    if ($res['code'] === 200 && $res['body']) {
        $imageBase64 = base64_encode($res['body']);
    }
}

// ── Fallback: Use free NASA GIBS WMS tiles ──────────────────
// NASA GIBS provides free Landsat/MODIS tiles – no key required
$gibsLayer = match($layer) {
    'ndvi'        => 'MODIS_Terra_Land_Surface_Temp_Day',  // closest free analog
    'rgb'         => 'Landsat_WELD_CorrectedReflectance_TrueColor_Global_Annual',
    default       => 'Landsat_WELD_CorrectedReflectance_TrueColor_Global_Annual',
};

$gibsTileUrl = "https://gibs.earthdata.nasa.gov/wms/epsg4326/best/wms.cgi"
    . "?SERVICE=WMS&VERSION=1.3.0&REQUEST=GetMap"
    . "&LAYERS={$gibsLayer}"
    . "&CRS=CRS:84"
    . "&BBOX={$bbox[0]},{$bbox[1]},{$bbox[2]},{$bbox[3]}"
    . "&WIDTH={$width}&HEIGHT={$height}"
    . "&FORMAT=image/png"
    . "&TIME=" . date('Y-m-d', $ts);

// Open-Meteo fallback colour palette description per layer
$palettes = [
    'ndvi'        => ['min' => -1, 'max' => 1, 'colors' => ['#9b2226','#bb3e03','#ee9b00','#e9d8a6','#94d2bd','#0a9396','#005f73']],
    'ndwi'        => ['min' => -1, 'max' => 1, 'colors' => ['#8B4513','#DEB887','#ADD8E6','#4169E1','#00008B']],
    'moisture'    => ['min' => -1, 'max' => 1, 'colors' => ['#D2691E','#F4A460','#AFEEEE','#4682B4','#000080']],
    'temperature' => ['min' => 0,  'max' => 1, 'colors' => ['#313695','#74add1','#fee090','#f46d43','#a50026']],
    'rgb'         => [],
];

json_out([
    'layer'        => $layer,
    'date'         => $date,
    'bbox'         => $bbox,
    'catalog'      => $catalogResult,
    'image_base64' => $imageBase64,
    'image_mime'   => $imageMimeType,
    'gibs_wms_url' => $gibsTileUrl,
    'palette'      => $palettes[$layer] ?? [],
    'tile_url_template' => $instanceId
        ? "https://services.sentinel-hub.com/ogc/wms/{$instanceId}?SERVICE=WMS&REQUEST=GetMap&LAYERS={$layer}&WIDTH=256&HEIGHT=256&FORMAT=image/png&TIME={$date}&BBOX={bbox}"
        : null,
    'has_sentinel_token' => $token !== '__NO_TOKEN__',
    'evalscript'   => $evalscripts[$layer],
    'process_payload' => $processPayload,
]);
