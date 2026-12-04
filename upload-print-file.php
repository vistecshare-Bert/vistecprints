<?php
// Receives a print-ready PNG from the designer (raw request body, image/png) and
// parks it in print-files/tmp/ until the order is placed. Returns {ok, id}.
header('Content-Type: application/json');
header('Cache-Control: no-store');
require_once __DIR__ . '/print-files-lib.php';

function fail($code, $err) { http_response_code($code); echo json_encode(['ok' => false, 'error' => $err]); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail(405, 'method');

$maxBytes = 30 * 1024 * 1024;
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $maxBytes) fail(413, 'too_large');
$png = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
if ($png === false || $png === '') fail(413, 'empty');          // body dropped (post_max_size) — client retries smaller
if (strlen($png) > $maxBytes) fail(413, 'too_large');
if (substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") fail(400, 'not_png');
$info = @getimagesizefromstring($png);
if (!$info || $info[2] !== IMAGETYPE_PNG || $info[0] < 1 || $info[1] < 1 || $info[0] > 8000 || $info[1] > 8000) fail(400, 'bad_image');

vp_print_dirs();

// Light per-visitor rate limit: 40 uploads per hour
$rlDir = VP_PRINT_TMP . 'rl/';
if (!is_dir($rlDir)) @mkdir($rlDir, 0755, true);
$rlFile = $rlDir . substr(hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . 'vp-print'), 0, 24) . '.json';
$now    = time();
$hits   = array_filter(json_decode((string)@file_get_contents($rlFile), true) ?: [], fn($t) => $t > $now - 3600);
if (count($hits) >= 40) fail(429, 'rate_limited');
$hits[] = $now;
@file_put_contents($rlFile, json_encode(array_values($hits)));

// Prune uploads never attached to an order (abandoned carts) after 14 days
if (mt_rand(1, 20) === 1) {
    foreach (glob(VP_PRINT_TMP . 'pf_*.png') ?: [] as $f) {
        if (filemtime($f) < $now - 14 * 86400) @unlink($f);
    }
    foreach (glob($rlDir . '*.json') ?: [] as $f) {
        if (filemtime($f) < $now - 86400) @unlink($f);
    }
}

$id = 'pf_' . bin2hex(random_bytes(16));
if (file_put_contents(VP_PRINT_TMP . $id . '.png', vp_png_set_dpi($png, 300)) === false) fail(500, 'save_failed');

echo json_encode(['ok' => true, 'id' => $id, 'width' => $info[0], 'height' => $info[1]]);
