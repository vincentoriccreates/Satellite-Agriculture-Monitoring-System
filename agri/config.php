<?php
// ============================================================
// config.php  –  shared bootstrap for all API files
// ============================================================
declare(strict_types=1);

// ── Database ────────────────────────────────────────────────
define('DB_HOST', 'localhost');
define('DB_NAME', 'agri_monitor');
define('DB_USER', 'root');         // ← change to your DB user
define('DB_PASS', '');             // ← change to your DB password
define('DB_CHARSET', 'utf8mb4');

// ── Sentinel Hub (free trial / EO Browser token) ────────────
// Sign up free: https://www.sentinel-hub.com/
// Set your OAuth client_id and client_secret below.
define('SH_CLIENT_ID',     getenv('SH_CLIENT_ID')     ?: 'YOUR_SENTINEL_CLIENT_ID');
define('SH_CLIENT_SECRET', getenv('SH_CLIENT_SECRET') ?: 'YOUR_SENTINEL_CLIENT_SECRET');
define('SH_TOKEN_URL',     'https://services.sentinel-hub.com/oauth/token');
define('SH_PROCESS_URL',   'https://services.sentinel-hub.com/api/v1/process');
define('SH_CATALOG_URL',   'https://services.sentinel-hub.com/api/v1/catalog/1.0.0/search');

// NASA Earthdata / Open-Meteo (no key needed for Open-Meteo)
define('OPEN_METEO_URL',   'https://api.open-meteo.com/v1/forecast');
define('OPEN_METEO_HIST',  'https://archive-api.open-meteo.com/v1/archive');

// ── CORS ────────────────────────────────────────────────────
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

// ── JSON helper ─────────────────────────────────────────────
function json_out(mixed $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_err(string $msg, int $code = 400): void {
    json_out(['error' => $msg], $code);
}

// ── PDO singleton ────────────────────────────────────────────
function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset='.DB_CHARSET;
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

// ── cURL helper ──────────────────────────────────────────────
function curl_get(string $url, array $headers = []): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($err) return ['error' => $err, 'code' => 0, 'body' => null];
    return ['code' => $code, 'body' => $body, 'error' => null];
}

function curl_post_json(string $url, mixed $payload, array $headers = []): array {
    $ch = curl_init($url);
    $body_str = is_string($payload) ? $payload : json_encode($payload);
    $headers[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body_str,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($err) return ['error' => $err, 'code' => 0, 'body' => null];
    return ['code' => $code, 'body' => $body, 'error' => null];
}

// ── Sentinel Hub OAuth token (cached in /tmp) ────────────────
function sh_token(): string {
    $cache = sys_get_temp_dir() . '/sh_token.json';
    if (file_exists($cache)) {
        $data = json_decode(file_get_contents($cache), true);
        if ($data && $data['expires'] > time() + 60) return $data['token'];
    }
    $ch = curl_init(SH_TOKEN_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type'    => 'client_credentials',
            'client_id'     => SH_CLIENT_ID,
            'client_secret' => SH_CLIENT_SECRET,
        ]),
        CURLOPT_TIMEOUT => 20,
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);
    $data = json_decode($resp, true);
    if (empty($data['access_token'])) {
        // Return placeholder so the rest of the system still works
        return '__NO_TOKEN__';
    }
    file_put_contents($cache, json_encode([
        'token'   => $data['access_token'],
        'expires' => time() + (int)($data['expires_in'] ?? 3600),
    ]));
    return $data['access_token'];
}

// ── Bounding box from GeoJSON polygon ───────────────────────
function bbox_from_geojson(array $geojson): array {
    $coords = [];
    // Support FeatureCollection or Feature or Polygon
    $features = $geojson['features'] ?? [['geometry' => $geojson['geometry'] ?? $geojson]];
    foreach ($features as $f) {
        $rings = $f['geometry']['coordinates'] ?? [];
        foreach ($rings as $ring) {
            foreach (is_array($ring[0]) ? $ring : [$ring] as $pt) {
                $coords[] = $pt;
            }
        }
    }
    if (empty($coords)) return [0,0,0,0];
    $lngs = array_column($coords, 0);
    $lats = array_column($coords, 1);
    return [min($lngs), min($lats), max($lngs), max($lats)];
}
