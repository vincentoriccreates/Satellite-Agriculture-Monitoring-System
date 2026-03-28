<?php
// ============================================================
// api/history.php
// Returns historical land/climate data for a farm or bbox.
//
// GET params:
//   farm_id = int (optional, looks up saved farm)
//   lat     = float, lng = float  (if no farm_id)
//   days    = 7|30|90|365 (default 30)
//   compare_date = YYYY-MM-DD  (for side-by-side diff)
// ============================================================
declare(strict_types=1);
require_once __DIR__ . '/../config.php';

$farmId      = isset($_GET['farm_id']) ? (int)$_GET['farm_id'] : null;
$lat         = (float)($_GET['lat']  ?? 41.595);
$lng         = (float)($_GET['lng']  ?? -93.610);
$days        = min(365, max(7, (int)($_GET['days'] ?? 30)));
$compareDate = $_GET['compare_date'] ?? null;

$endDate   = date('Y-m-d');
$startDate = date('Y-m-d', strtotime("-{$days} days"));

// ── Load farm from DB if given ────────────────────────────────
$farm = null;
if ($farmId) {
    try {
        $stmt = db()->prepare("SELECT * FROM farms WHERE id = ?");
        $stmt->execute([$farmId]);
        $farm = $stmt->fetch();
        if ($farm) {
            $lat = (float)$farm['centroid_lat'];
            $lng = (float)$farm['centroid_lng'];
        }
    } catch (PDOException) {}
}

// ── Fetch stored analysis history from DB ─────────────────────
$dbHistory = [];
if ($farmId) {
    try {
        $stmt = db()->prepare("SELECT snapshot_date, layer_type, avg_value, vegetation_score, flood_risk, drought_risk
            FROM analysis_history
            WHERE farm_id = ? AND snapshot_date BETWEEN ? AND ?
            ORDER BY snapshot_date ASC");
        $stmt->execute([$farmId, $startDate, $endDate]);
        $rows = $stmt->fetchAll();
        foreach ($rows as $row) {
            $d = $row['snapshot_date'];
            if (!isset($dbHistory[$d])) $dbHistory[$d] = ['date' => $d];
            $dbHistory[$d][$row['layer_type']] = (float)$row['avg_value'];
            $dbHistory[$d]['vegetation_score'] = (float)$row['vegetation_score'];
            $dbHistory[$d]['flood_risk']        = $row['flood_risk'];
            $dbHistory[$d]['drought_risk']      = $row['drought_risk'];
        }
    } catch (PDOException) {}
}

// ── Open-Meteo historical weather ────────────────────────────
$weatherUrl = OPEN_METEO_HIST
    . "?latitude={$lat}&longitude={$lng}"
    . "&start_date={$startDate}&end_date={$endDate}"
    . "&daily=temperature_2m_max,temperature_2m_min,precipitation_sum,et0_fao_evapotranspiration"
    . "&timezone=UTC";

$weatherSeries = [];
$res = curl_get($weatherUrl);
if ($res['code'] === 200) {
    $wd    = json_decode($res['body'], true);
    $daily = $wd['daily'] ?? [];
    $dates = $daily['time'] ?? [];
    foreach ($dates as $i => $d) {
        $weatherSeries[$d] = [
            'date'        => $d,
            'temp_max'    => $daily['temperature_2m_max'][$i]              ?? null,
            'temp_min'    => $daily['temperature_2m_min'][$i]              ?? null,
            'rainfall_mm' => $daily['precipitation_sum'][$i]               ?? null,
            'et0'         => $daily['et0_fao_evapotranspiration'][$i]      ?? null,
        ];
    }
}

// ── Generate simulated NDVI / NDWI time series ────────────────
// (used when no DB records exist or Sentinel not configured)
function simNdvi(string $date): float {
    $month = (int)date('n', strtotime($date));
    $base  = 0.3 + sin(($month - 1) / 12 * M_PI) * 0.45;
    $seed  = crc32($date) / PHP_INT_MAX;
    return round($base + $seed * 0.08, 4);
}
function simNdwi(string $date): float {
    $seed = crc32($date.'w') / PHP_INT_MAX;
    return round(-0.05 + $seed * 0.2, 4);
}
function simMoisture(string $date): float {
    $seed = crc32($date.'m') / PHP_INT_MAX;
    return round(0.05 + $seed * 0.25, 4);
}

// ── Merge everything into a unified time series ───────────────
$allDates = [];
$cursor = strtotime($startDate);
$endTs  = strtotime($endDate);
while ($cursor <= $endTs) {
    $allDates[] = date('Y-m-d', $cursor);
    $cursor += 86400;
}

$series = [];
foreach ($allDates as $d) {
    $db  = $dbHistory[$d]    ?? [];
    $wth = $weatherSeries[$d] ?? [];
    $series[] = [
        'date'             => $d,
        'ndvi'             => $db['ndvi']             ?? simNdvi($d),
        'ndwi'             => $db['ndwi']             ?? simNdwi($d),
        'moisture'         => $db['moisture']         ?? simMoisture($d),
        'vegetation_score' => $db['vegetation_score'] ?? round((simNdvi($d)+1)/2*100),
        'flood_risk'       => $db['flood_risk']       ?? 'none',
        'drought_risk'     => $db['drought_risk']     ?? 'none',
        'temp_max'         => $wth['temp_max']         ?? null,
        'rainfall_mm'      => $wth['rainfall_mm']      ?? null,
    ];
}

// ── Compare mode: pull stats for compare_date ─────────────────
$compareData = null;
if ($compareDate) {
    $cTs = strtotime($compareDate);
    if ($cTs) {
        $compareData = [
            'date'     => $compareDate,
            'ndvi'     => simNdvi($compareDate),
            'ndwi'     => simNdwi($compareDate),
            'moisture' => simMoisture($compareDate),
        ];
        // Overwrite with DB data if available
        foreach ($dbHistory as $row) {
            if (($row['date'] ?? '') === $compareDate) {
                $compareData['ndvi']     = $row['ndvi']     ?? $compareData['ndvi'];
                $compareData['ndwi']     = $row['ndwi']     ?? $compareData['ndwi'];
                $compareData['moisture'] = $row['moisture'] ?? $compareData['moisture'];
                break;
            }
        }
    }
}

// ── Summary stats ─────────────────────────────────────────────
$ndviValues = array_column($series, 'ndvi');
$summary = [
    'ndvi_avg'  => round(array_sum($ndviValues) / count($ndviValues), 4),
    'ndvi_max'  => round(max($ndviValues), 4),
    'ndvi_min'  => round(min($ndviValues), 4),
    'ndvi_trend'=> end($ndviValues) - reset($ndviValues) > 0 ? 'improving' : 'declining',
    'total_rainfall' => array_sum(array_column($series, 'rainfall_mm')),
    'days'      => $days,
];

json_out([
    'farm'         => $farm,
    'period'       => ['start' => $startDate, 'end' => $endDate, 'days' => $days],
    'series'       => $series,
    'summary'      => $summary,
    'compare'      => $compareData,
    'simulated'    => empty($dbHistory),
]);
