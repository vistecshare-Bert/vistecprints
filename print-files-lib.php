<?php
// ============================================================
//  Print-ready design files (transparent PNGs for DTF printing)
//
//  The designer exports the customer's artwork at print resolution and
//  uploads it to print-files/tmp/ (upload-print-file.php) before checkout.
//  When the order is placed, vp_claim_print_files() moves the files the
//  order references into print-files/orders/ under readable names like
//  VGX-20261204-ABC123-1-front.png. Admins download them through
//  admin/print-file.php — the folder itself is never served directly.
// ============================================================

define('VP_PRINT_DIR',     __DIR__ . '/print-files/');
define('VP_PRINT_TMP',     VP_PRINT_DIR . 'tmp/');
define('VP_PRINT_ORDERS',  VP_PRINT_DIR . 'orders/');

function vp_print_dirs() {
    foreach ([VP_PRINT_DIR, VP_PRINT_TMP, VP_PRINT_ORDERS] as $d) {
        if (!is_dir($d)) @mkdir($d, 0755, true);
    }
    // Belt and braces: the root .htaccess also blocks /print-files/
    $ht = VP_PRINT_DIR . '.htaccess';
    if (!file_exists($ht)) {
        @file_put_contents($ht, "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
    }
}

function vp_is_print_file_name($name) {
    return is_string($name) && preg_match('/^[A-Za-z0-9\-]+-\d+-(front|back)\.png$/', $name);
}

// Stamp a PNG with 300 DPI (pHYs chunk) so RIP / Photoshop show the real print size.
function vp_png_set_dpi($png, $dpi = 300) {
    if (substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") return $png;
    $ppm   = (int)round($dpi / 0.0254);
    $data  = pack('NNC', $ppm, $ppm, 1);
    $chunk = pack('N', 9) . 'pHYs' . $data . pack('N', crc32('pHYs' . $data));
    // Drop any existing pHYs chunk, then insert ours right after IHDR
    $out = substr($png, 0, 8);
    $pos = 8;
    $len = strlen($png);
    while ($pos + 8 <= $len) {
        $clen = unpack('N', substr($png, $pos, 4))[1];
        $type = substr($png, $pos + 4, 4);
        $full = substr($png, $pos, 12 + $clen);
        if ($type !== 'pHYs') $out .= $full;
        if ($type === 'IHDR') $out .= $chunk;
        $pos += 12 + $clen;
        if ($type === 'IEND') break;
    }
    return $out;
}

// Move the print files referenced by an order's items out of tmp/ and give them
// order-based names. Rewrites each item's printFiles to [{file, side}] and returns
// the unique list [{file, side, item}] for the DTF pipeline record.
function vp_claim_print_files(array &$items, $orderId) {
    vp_print_dirs();
    $orderSafe = preg_replace('/[^A-Za-z0-9\-]/', '', (string)$orderId) ?: 'order';
    $claimed = [];
    $n = 0;
    foreach ($items as &$it) {
        if (!is_array($it)) continue;
        $out = [];
        foreach ((array)($it['printFiles'] ?? []) as $pf) {
            $id   = is_array($pf) ? ($pf['id'] ?? '') : '';
            $side = (is_array($pf) && ($pf['side'] ?? '') === 'back') ? 'back' : 'front';
            if (!preg_match('/^pf_[a-f0-9]{32}$/', $id)) continue;
            if (!isset($claimed[$id])) {
                $src = VP_PRINT_TMP . $id . '.png';
                if (!is_file($src)) continue;
                $n++;
                $final = "{$orderSafe}-{$n}-{$side}.png";
                if (!@rename($src, VP_PRINT_ORDERS . $final)) { $n--; continue; }
                $claimed[$id] = ['file' => $final, 'side' => $side, 'item' => (string)($it['name'] ?? '')];
            }
            $out[] = ['file' => $claimed[$id]['file'], 'side' => $side];
        }
        if ($out) $it['printFiles'] = $out; else unset($it['printFiles']);
    }
    unset($it);
    return array_values($claimed);
}

function vp_format_address($addr) {
    if (!is_array($addr)) return '';
    $cityLine = trim(implode(', ', array_filter([trim($addr['city'] ?? ''), trim(($addr['state'] ?? '') . ' ' . ($addr['zip'] ?? ''))])));
    return trim(implode("\n", array_filter([trim($addr['line1'] ?? ''), trim($addr['line2'] ?? ''), $cityLine])));
}
