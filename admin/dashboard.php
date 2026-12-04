<?php
session_start();
if (empty($_SESSION['vp_admin'])) {
    header('Location: index.php');
    exit;
}

$jsonFile = __DIR__ . '/../products.json';

function loadProducts($file) {
    if (!file_exists($file)) return [];
    $data = json_decode(file_get_contents($file), true);
    return is_array($data) ? $data : [];
}

// Every product needs a unique, non-empty id — the shop uses it for Add to Cart
// and for shareable links (products.html?id=...). Fills blanks and repeats.
function ensureProductIds(&$products) {
    $seen = [];
    $changed = false;
    foreach ($products as &$p) {
        $id = trim($p['id'] ?? '');
        if ($id === '' || isset($seen[$id])) {
            do { $id = uniqid('vp_'); } while (isset($seen[$id]));
            $p['id'] = $id;
            $changed = true;
        }
        $seen[$id] = true;
    }
    unset($p);
    return $changed;
}

function saveProducts($file, $products) {
    ensureProductIds($products);
    if (!is_writable($file) && !is_writable(dirname($file))) {
        die('Error: products.json is not writable. Go to File Manager, right-click products.json â†’ Permissions â†’ set to 666.');
    }
    file_put_contents($file, json_encode(array_values($products), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

// Builds the product's photo list from the form's photos_json: each entry is either an
// existing photo {src, color, style} or a new upload {new: <index into photo_files[]>, color, style}.
// Order is kept as sent — the first photo is the cover.
function handlePhotoUploads($cat, $json) {
    $list = json_decode($json, true);
    if (!is_array($list)) return [];

    $files   = $_FILES['photo_files'] ?? null;
    $extByMime = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    $uploadDir = __DIR__ . '/../images/' . $cat . '/';

    $photos = [];
    foreach ($list as $ph) {
        if (!is_array($ph)) continue;
        if (isset($ph['new'])) {
            $i = (int)$ph['new'];
            if (!$files || ($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
            $info = @getimagesize($files['tmp_name'][$i]);
            if (!$info || !isset($extByMime[$info['mime']])) continue;
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
            // img_ prefix keeps the file protected by deploy.php
            $filename = uniqid('img_') . bin2hex(random_bytes(3)) . '.' . $extByMime[$info['mime']];
            if (!move_uploaded_file($files['tmp_name'][$i], $uploadDir . $filename)) continue;
            $src = 'images/' . $cat . '/' . $filename;
        } else {
            $src = (string)($ph['src'] ?? '');
            if (!isSafeImgPath($src) && !preg_match('#^https?://[^\s"\'<>]+$#i', $src)) continue;
        }
        $photos[] = [
            'src'   => $src,
            'color' => trim((string)($ph['color'] ?? '')),
            'style' => trim((string)($ph['style'] ?? '')),
        ];
    }
    return $photos;
}

// "Red, Blue ,, Green" → ['Red','Blue','Green']
function splitList($str) {
    return array_values(array_filter(array_map('trim', explode(',', (string)$str)), 'strlen'));
}

$catFile = __DIR__ . '/categories.json';
$defaultCategories = [
    'fun'      => 'Fun Print',
    'anime'    => 'Anime',
    'boots'    => 'Boots on the Ground',
    'no_kings' => 'No Kings',
    'jesus'    => 'Jesus Christ',
];
if (file_exists($catFile)) {
    $loaded = json_decode(file_get_contents($catFile), true);
    // Fall back to defaults if the file is missing, invalid, or was emptied out —
    // an empty category list breaks the Category dropdown everywhere on this page.
    $categories = (is_array($loaded) && !empty($loaded)) ? $loaded : $defaultCategories;
} else {
    $categories = $defaultCategories;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ── Non-product actions: handle and exit before loading products ──
    if ($action === 'order_status') {
        $oFile = __DIR__ . '/../orders.json';
        $orders = file_exists($oFile) ? (json_decode(file_get_contents($oFile), true) ?: []) : [];
        $orderId = $_POST['order_id'] ?? ''; $newSt = $_POST['status'] ?? 'pending';
        foreach ($orders as &$o) { if ($o['id'] === $orderId) { $o['status'] = $newSt; break; } }
        unset($o);
        file_put_contents($oFile, json_encode($orders, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        header('Location: dashboard.php?tab=orders&msg=' . urlencode("Order {$orderId} marked {$newSt}.") . '&type=success'); exit;
    }
    if ($action === 'order_delete') {
        $oFile = __DIR__ . '/../orders.json';
        $orders = file_exists($oFile) ? (json_decode(file_get_contents($oFile), true) ?: []) : [];
        $orderId = $_POST['order_id'] ?? '';
        $orders = array_values(array_filter($orders, fn($o) => $o['id'] !== $orderId));
        file_put_contents($oFile, json_encode($orders, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        header('Location: dashboard.php?tab=orders&msg=Order+deleted.&type=warning'); exit;
    }
    if ($action === 'quote_status') {
        $qFile = __DIR__ . '/../quotes/' . basename($_POST['quote_id'] ?? '') . '.json';
        if (file_exists($qFile)) { $q = json_decode(file_get_contents($qFile), true) ?: []; $q['status'] = $_POST['status'] ?? 'new'; file_put_contents($qFile, json_encode($q, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)); }
        header('Location: dashboard.php?tab=quotes&msg=Quote+updated.&type=success'); exit;
    }
    if ($action === 'quote_delete') {
        $qFile = __DIR__ . '/../quotes/' . basename($_POST['quote_id'] ?? '') . '.json';
        if (file_exists($qFile)) unlink($qFile);
        header('Location: dashboard.php?tab=quotes&msg=Quote+deleted.&type=warning'); exit;
    }
    if ($action === 'contact_status') {
        $cFile = __DIR__ . '/../contacts/' . basename($_POST['contact_id'] ?? '') . '.json';
        if (file_exists($cFile)) { $c = json_decode(file_get_contents($cFile), true) ?: []; $c['status'] = $_POST['status'] ?? 'new'; file_put_contents($cFile, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)); }
        header('Location: dashboard.php?tab=contacts&msg=Contact+updated.&type=success'); exit;
    }
    if ($action === 'contact_delete') {
        $cFile = __DIR__ . '/../contacts/' . basename($_POST['contact_id'] ?? '') . '.json';
        if (file_exists($cFile)) unlink($cFile);
        header('Location: dashboard.php?tab=contacts&msg=Contact+deleted.&type=warning'); exit;
    }
    if ($action === 'dtf_status') {
        $dFile = __DIR__ . '/../orders/' . basename($_POST['order_id'] ?? '') . '.json';
        if (file_exists($dFile)) { $d = json_decode(file_get_contents($dFile), true) ?: []; $d['stage'] = $_POST['stage'] ?? 'new_order'; file_put_contents($dFile, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)); }
        header('Location: dashboard.php?tab=dtf&msg=Order+updated.&type=success'); exit;
    }
    if ($action === 'dtf_add') {
        $dDir = __DIR__ . '/../orders/';
        if (!is_dir($dDir)) mkdir($dDir, 0755, true);
        $oid = 'ORD-' . date('Ymd') . '-' . substr(uniqid(), -6);
        $rec = [
            'id'              => $oid,
            'customer_name'   => trim($_POST['customer_name']   ?? ''),
            'customer_email'  => trim($_POST['customer_email']  ?? ''),
            'customer_phone'  => trim($_POST['customer_phone']  ?? ''),
            'garment_type'    => trim($_POST['garment_type']    ?? ''),
            'qty'             => (int)($_POST['qty'] ?? 1),
            'print_location'  => trim($_POST['print_location']  ?? ''),
            'sizes_breakdown' => trim($_POST['sizes_breakdown'] ?? ''),
            'print_type'      => trim($_POST['print_type']      ?? ''),
            'price_charged'   => trim($_POST['price_charged']   ?? ''),
            'production_cost' => trim($_POST['production_cost'] ?? ''),
            'due_date'        => trim($_POST['due_date']        ?? ''),
            'notes'           => trim($_POST['notes']           ?? ''),
            'stage'           => 'new_order',
            'date'            => date('c'),
            'source'          => 'manual',
        ];
        if (!empty($_FILES['artwork']['name'])) {
            $artDir = __DIR__ . '/../orders/artwork/';
            if (!is_dir($artDir)) mkdir($artDir, 0755, true);
            $ext     = strtolower(pathinfo($_FILES['artwork']['name'], PATHINFO_EXTENSION));
            $artFile = $oid . '_artwork.' . $ext;
            if (move_uploaded_file($_FILES['artwork']['tmp_name'], $artDir . $artFile)) {
                $rec['artwork']      = 'orders/artwork/' . $artFile;
                $rec['artwork_name'] = basename($_FILES['artwork']['name']);
            }
        }
        file_put_contents($dDir . $oid . '.json', json_encode($rec, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        header('Location: dashboard.php?tab=dtf&msg=' . urlencode("Order {$oid} created.") . '&type=success'); exit;
    }
    if ($action === 'dtf_edit') {
        $dFile = __DIR__ . '/../orders/' . basename($_POST['order_id'] ?? '') . '.json';
        if (file_exists($dFile)) {
            $d = json_decode(file_get_contents($dFile), true) ?: [];
            foreach (['customer_name','customer_email','customer_phone','garment_type','print_location','sizes_breakdown','print_type','price_charged','production_cost','due_date','notes'] as $f) {
                $d[$f] = trim($_POST[$f] ?? $d[$f] ?? '');
            }
            $d['qty']   = (int)($_POST['qty']  ?? $d['qty']   ?? 1);
            $d['stage'] = trim($_POST['stage'] ?? $d['stage'] ?? 'new_order');
            if (!empty($_FILES['artwork']['name'])) {
                $artDir  = __DIR__ . '/../orders/artwork/';
                if (!is_dir($artDir)) mkdir($artDir, 0755, true);
                $ext     = strtolower(pathinfo($_FILES['artwork']['name'], PATHINFO_EXTENSION));
                $artFile = $d['id'] . '_artwork.' . $ext;
                if (move_uploaded_file($_FILES['artwork']['tmp_name'], $artDir . $artFile)) {
                    $d['artwork']      = 'orders/artwork/' . $artFile;
                    $d['artwork_name'] = basename($_FILES['artwork']['name']);
                }
            }
            file_put_contents($dFile, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
        header('Location: dashboard.php?tab=dtf&msg=Order+updated.&type=success'); exit;
    }
    if ($action === 'dtf_delete') {
        $dFile = __DIR__ . '/../orders/' . basename($_POST['order_id'] ?? '') . '.json';
        if (file_exists($dFile)) unlink($dFile);
        header('Location: dashboard.php?tab=dtf&msg=Order+deleted.&type=warning'); exit;
    }

    $products = loadProducts($jsonFile);

    // -- CATEGORY MANAGEMENT --
    if ($action === 'add_category') {
        $key   = preg_replace('/[^a-z0-9_]/', '_', strtolower(trim($_POST['cat_key'] ?? '')));
        $label = trim($_POST['cat_label'] ?? '');
        if ($key && $label) {
            $categories[$key] = $label;
            file_put_contents($catFile, json_encode($categories, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
        header('Location: dashboard.php?tab=decorated');
        exit;
    }
    if ($action === 'delete_category') {
        $key = trim($_POST['cat_key'] ?? '');
        if ($key && isset($categories[$key])) {
            unset($categories[$key]);
            file_put_contents($catFile, json_encode($categories, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
        header('Location: dashboard.php?tab=decorated');
        exit;
    }

    // â”€â”€ CREATE DECORATED PRODUCT â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    if ($action === 'add_decorated') {
        $cat     = trim($_POST['cat']     ?? 'fun');
        $name    = trim($_POST['name']    ?? '');
        $price   = trim($_POST['price']   ?? '');
        $badge   = trim($_POST['badge']   ?? '');
        $garment = trim($_POST['garment'] ?? '');
        $sizes   = array_values($_POST['sizes']  ?? []);
        $colors  = array_values($_POST['colors'] ?? []);
        $preview = $_POST['preview_data'] ?? '';
        $id      = uniqid('dec_');
        $imgPath = '';

        // Save canvas capture as product image
        if ($preview) {
            $raw = base64_decode(preg_replace('#^data:image/\w+;base64,#i', '', $preview));
            $decDir = __DIR__ . '/../images/decorated/';
            if (!is_dir($decDir)) mkdir($decDir, 0755, true);
            file_put_contents($decDir . $id . '.png', $raw);
            $imgPath = 'images/decorated/' . $id . '.png';
        }

        // Save uploaded design file
        $designPath = '';
        if (!empty($_FILES['design_file']['name'])) {
            $ext = strtolower(pathinfo($_FILES['design_file']['name'], PATHINFO_EXTENSION));
            $dDir = __DIR__ . '/../images/designs/';
            if (!is_dir($dDir)) mkdir($dDir, 0755, true);
            $df = $id . '_design.' . $ext;
            move_uploaded_file($_FILES['design_file']['tmp_name'], $dDir . $df);
            $designPath = 'images/designs/' . $df;
        }

        $products[] = [
            'id'         => $id,
            'name'       => $name,
            'cat'        => $cat,
            'badge'      => $badge,
            'img'        => $imgPath,
            'price'      => $price,
            'garment'    => $garment,
            'decorated'  => true,
            'sizes'      => $sizes,
            'colors'     => $colors,
            'design_img' => $designPath,
        ];
        saveProducts($jsonFile, $products);
        header('Location: dashboard.php?tab=decorated&msg=' . urlencode($name . ' saved!') . '&type=success');
        exit;
    }

    // ── EDIT DECORATED PRODUCT ──────────────────────────────────
    if ($action === 'edit_decorated') {
        $pid     = trim($_POST['pid']     ?? '');
        $name    = trim($_POST['name']    ?? '');
        $cat     = trim($_POST['cat']     ?? '');
        $price   = trim($_POST['price']   ?? '');
        $badge   = trim($_POST['badge']   ?? '');
        $garment = trim($_POST['garment'] ?? '');
        $sizes   = array_values($_POST['sizes']  ?? []);
        $colors  = array_values($_POST['colors'] ?? []);
        foreach ($products as &$p) {
            if ($p['id'] === $pid) {
                $p['name']    = $name;
                $p['cat']     = $cat;
                $p['price']   = $price;
                $p['badge']   = $badge;
                $p['garment'] = $garment;
                $p['sizes']   = $sizes;
                $p['colors']  = $colors;
                break;
            }
        }
        unset($p);
        saveProducts($jsonFile, $products);
        header('Location: dashboard.php?tab=decorated&msg=' . urlencode($name . ' updated!') . '&type=success');
        exit;
    }

    if ($action === 'add' || $action === 'edit') {
        $cat      = trim($_POST['cat'] ?? 'fun');
        $photos   = handlePhotoUploads($cat, $_POST['photos_json'] ?? '[]');
        $img      = $photos ? $photos[0]['src'] : trim($_POST['img'] ?? '');

        $product = [
            'id'      => trim($_POST['id'] ?? ''),
            'name'    => trim($_POST['name'] ?? ''),
            'cat'     => $cat,
            'badge'   => trim($_POST['badge'] ?? ''),
            'img'     => $img,
            'price'   => trim($_POST['price'] ?? ''),
            'garment' => trim($_POST['garment'] ?? ''),
            'description'   => trim($_POST['description'] ?? ''),
            'color_options' => splitList($_POST['color_options'] ?? ''),
            'print_styles'  => splitList($_POST['print_styles'] ?? ''),
            'photos'        => $photos,
        ];

        if ($action === 'add') {
            if ($product['id'] === '') $product['id'] = uniqid('vp_');
            $products[] = $product;
            $msg = 'Product added successfully!';
        } else {
            $idx = (int)($_POST['index'] ?? -1);
            if (isset($products[$idx])) {
                if (empty($product['img'])) $product['img'] = $products[$idx]['img'];
                // Blank ID on edit keeps the existing one so shared links keep working
                if ($product['id'] === '') $product['id'] = $products[$idx]['id'] ?? '';
                $products[$idx] = $product;
                $msg = 'Product updated successfully!';
            }
        }
        saveProducts($jsonFile, $products);
        $msgType = 'success';
    }

    if ($action === 'delete') {
        $idx = (int)($_POST['index'] ?? -1);
        if (isset($products[$idx])) {
            array_splice($products, $idx, 1);
            saveProducts($jsonFile, $products);
            $msg = 'Product deleted.';
            $msgType = 'warning';
        }
    }

    if ($action === 'bulk_delete') {
        $ids = $_POST['ids'] ?? [];
        if (is_array($ids) && !empty($ids)) {
            $count = 0;
            $products = array_values(array_filter($products, function($p) use ($ids, &$count) {
                if (in_array($p['id'] ?? '', $ids)) { $count++; return false; }
                return true;
            }));
            saveProducts($jsonFile, $products);
            $msg = $count . ' product(s) deleted.';
            $msgType = 'warning';
        }
    }

    header('Location: dashboard.php?msg=' . urlencode($msg ?? '') . '&type=' . ($msgType ?? 'success'));
    exit;
}

$products  = loadProducts($jsonFile);
// Backfill ids for any products saved without one
if (ensureProductIds($products)) saveProducts($jsonFile, $products);
$flashMsg  = $_GET['msg'] ?? '';
$flashType = $_GET['type'] ?? 'success';

$ordersFile = __DIR__ . '/../orders.json';
function loadOrders($file) {
    if (!file_exists($file)) return [];
    $data = json_decode(file_get_contents($file), true);
    return is_array($data) ? $data : [];
}
$orders = loadOrders($ordersFile);
// Load quotes
$quotesDir = __DIR__ . '/../quotes/';
$quotes = [];
if (is_dir($quotesDir)) {
    foreach (glob($quotesDir . '*.json') as $f) {
        $q = json_decode(file_get_contents($f), true);
        if (is_array($q)) $quotes[] = $q;
    }
    usort($quotes, fn($a,$b) => strcmp($b['date']??'', $a['date']??''));
}
// Load contacts
$contactsDir = __DIR__ . '/../contacts/';
$contacts = [];
if (is_dir($contactsDir)) {
    foreach (glob($contactsDir . '*.json') as $f) {
        $c = json_decode(file_get_contents($f), true);
        if (is_array($c)) $contacts[] = $c;
    }
    usort($contacts, fn($a,$b) => strcmp($b['date']??'', $a['date']??''));
}
// Load DTF orders
$dtfDir = __DIR__ . '/../orders/';
$dtfOrders = [];
if (is_dir($dtfDir)) {
    foreach (glob($dtfDir . '*.json') as $f) {
        $d = json_decode(file_get_contents($f), true);
        if (is_array($d)) $dtfOrders[] = $d;
    }
    usort($dtfOrders, fn($a,$b) => strcmp($b['date']??'', $a['date']??''));
}

// Product photo lookup so orders saved without an image (catalog items, or orders placed
// before checkout sent images) can still show a thumbnail of the product.
function isSafeImgPath($img) {
    return is_string($img) && preg_match('#^[\w\-/]+\.(png|jpe?g|gif|webp)$#i', $img) && strpos($img, '..') === false;
}
$productImgByName = [];
foreach ($products as $prod) {
    if (!empty($prod['name']) && isSafeImgPath($prod['img'] ?? '')) $productImgByName[$prod['name']] ??= $prod['img'];
}
function itemThumb($item, $productImgByName) {
    $img = $item['img'] ?? '';
    if (isSafeImgPath($img)) return $img;
    return $productImgByName[$item['name'] ?? ''] ?? '';
}
// Web order id → first item's product photo, for DTF cards without saved artwork
$orderThumbs = [];
foreach ($orders as $o) {
    foreach ($o['items'] ?? [] as $it) {
        if ($t = itemThumb($it, $productImgByName)) { $orderThumbs[$o['id'] ?? ''] = $t; break; }
    }
}
// ── Print files + order details for DTF cards ───────────────────────────────
require_once __DIR__ . '/../print-files-lib.php';
$ordersById = [];
foreach ($orders as $o) { if (!empty($o['id'])) $ordersById[$o['id']] = $o; }
// Shop products that carry a print-ready design file (decorated products)
$productDesignById = [];
foreach ($products as $prod) {
    if (!empty($prod['id']) && isSafeImgPath($prod['design_img'] ?? '')) $productDesignById[$prod['id']] = $prod['design_img'];
}
function cleanCustomerNote($n) {
    return trim(preg_replace('/\s*Paid via Stripe\.\s*$/', '', (string)$n));
}
// All print-ready PNGs for an order: designer exports (saved per order) plus the
// design file of any shop product ordered. Returns [[url, thumb, label, name]].
function orderPrintFiles(array $items, array $dtfFiles, array $productDesignById) {
    $out = []; $seen = [];
    $addFile = function ($file, $side, $itemName) use (&$out, &$seen) {
        if (!vp_is_print_file_name($file) || isset($seen[$file])) return;
        $seen[$file] = true;
        $out[] = [
            'url'   => 'print-file.php?f=' . rawurlencode($file),
            'thumb' => 'print-file.php?inline=1&f=' . rawurlencode($file),
            'label' => ucfirst($side === 'back' ? 'back' : 'front') . ($itemName !== '' ? ' — ' . $itemName : ''),
            'name'  => $file,
        ];
    };
    foreach ($dtfFiles as $pf) { if (is_array($pf)) $addFile($pf['file'] ?? '', $pf['side'] ?? '', (string)($pf['item'] ?? '')); }
    foreach ($items as $it) {
        if (!is_array($it)) continue;
        foreach ((array)($it['printFiles'] ?? []) as $pf) {
            if (is_array($pf)) $addFile($pf['file'] ?? '', $pf['side'] ?? '', (string)($it['name'] ?? ''));
        }
        $design = $productDesignById[$it['id'] ?? ''] ?? '';
        if ($design && !isset($seen[$design])) {
            $seen[$design] = true;
            $out[] = ['url' => '../' . $design, 'thumb' => '../' . $design, 'label' => 'Design — ' . ($it['name'] ?? ''), 'name' => basename($design)];
        }
    }
    return $out;
}

// Load cart-add events (current + previous month logs)
$cartEventsDir = __DIR__ . '/../cart_events/';
$cartEvents = [];
if (is_dir($cartEventsDir)) {
    foreach ([date('Y-m'), date('Y-m', strtotime('-1 month'))] as $ym) {
        $f = $cartEventsDir . $ym . '.jsonl';
        if (!file_exists($f)) continue;
        foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $e = json_decode($line, true);
            if (is_array($e)) $cartEvents[] = $e;
        }
    }
    usort($cartEvents, fn($a,$b) => strcmp($b['t']??'', $a['t']??''));
}
$cartEventsToday = count(array_filter($cartEvents, fn($e) => substr($e['t']??'', 0, 10) === date('Y-m-d')));
$cartUniqueVisitors = count(array_unique(array_column($cartEvents, 'ih')));
$cartTopProduct = '—';
if ($cartEvents) {
    $cartCounts = [];
    foreach ($cartEvents as $e) { $n = $e['nm'] ?? ''; if ($n !== '') $cartCounts[$n] = ($cartCounts[$n] ?? 0) + ($e['qty'] ?? 1); }
    if ($cartCounts) { arsort($cartCounts); $cartTopProduct = array_key_first($cartCounts); }
}

$newQuotes    = count(array_filter($quotes,    fn($q) => ($q['status']??'new') === 'new'));
$newContacts  = count(array_filter($contacts,  fn($c) => ($c['status']??'new') === 'new'));
$newDtfOrders = count(array_filter($dtfOrders, fn($d) => ($d['stage']??'')    === 'new_order'));
$activeTab = $_GET['tab'] ?? 'products';
$pendingCount = count(array_filter($orders, fn($o) => ($o['status'] ?? '') === 'pending'));
$carolinaMeta = [];
$carolinaMetaFile = __DIR__ . '/../carolina-sync-meta.json';
if (file_exists($carolinaMetaFile)) { $carolinaMeta = json_decode(file_get_contents($carolinaMetaFile), true) ?: []; }
$carolinaHasConfig = file_exists(__DIR__ . '/../carolina-config.php');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"/>
<meta name="viewport" content="width=device-width,initial-scale=1"/>
<title>VistecPrints &mdash; Product Manager</title>
<link href="https://fonts.googleapis.com/css2?family=Bebas+Neue&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet"/>
<script src="https://cdnjs.cloudflare.com/ajax/libs/fabric.js/5.3.1/fabric.min.js"></script>
<style>
*{margin:0;padding:0;box-sizing:border-box;}
:root{--gold:#D49848;--gold-l:#E8B96A;--black:#0a0a0a;--dark:#111;--white:#fff;--gray:#888;--red:#e05555;}
body{background:#f4f4f4;font-family:'DM Sans',sans-serif;font-size:14px;}

.sidebar{position:fixed;top:0;left:0;bottom:0;width:220px;background:var(--black);display:flex;flex-direction:column;z-index:50;}
.sb-logo{padding:24px 20px;border-bottom:1px solid #1a1a1a;font-family:'Bebas Neue',sans-serif;font-size:22px;letter-spacing:3px;color:var(--gold);}
.sb-logo span{color:var(--white);}
.sb-label{padding:20px 20px 8px;font-size:10px;letter-spacing:2px;text-transform:uppercase;color:#444;}
.sb-nav{list-style:none;padding:0 12px;}
.sb-nav li a{display:flex;align-items:center;gap:10px;padding:10px 12px;color:#888;text-decoration:none;font-size:13px;border-radius:3px;transition:all 0.15s;}
.sb-nav li a:hover,.sb-nav li a.active{background:rgba(212,152,72,0.1);color:var(--gold);}
.sb-nav li a svg{width:16px;height:16px;stroke:currentColor;fill:none;stroke-width:2;flex-shrink:0;}
.sb-footer{margin-top:auto;padding:16px 20px;border-top:1px solid #1a1a1a;}
.sb-footer a{color:#555;font-size:12px;text-decoration:none;display:flex;align-items:center;gap:8px;transition:color 0.15s;}
.sb-footer a:hover{color:var(--red);}
.sb-footer svg{width:14px;height:14px;stroke:currentColor;fill:none;stroke-width:2;}

.main{margin-left:220px;min-height:100vh;}
.topbar{background:#fff;border-bottom:1px solid #e8e8e8;padding:0 32px;height:60px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:40;}
.topbar h1{font-family:'Bebas Neue',sans-serif;font-size:22px;letter-spacing:1px;color:#111;}
.btn{display:inline-flex;align-items:center;gap:6px;padding:10px 20px;font-size:12px;font-weight:600;letter-spacing:1.5px;text-transform:uppercase;border:none;border-radius:2px;cursor:pointer;font-family:'DM Sans',sans-serif;transition:all 0.15s;}
.btn-gold{background:var(--gold);color:#000;}
.btn-gold:hover{background:var(--gold-l);}
.btn-outline{background:transparent;border:1px solid #ddd;color:#555;}
.btn-outline:hover{border-color:#aaa;color:#111;}
.btn-red{background:transparent;border:1px solid rgba(224,85,85,0.3);color:var(--red);}
.btn-red:hover{background:rgba(224,85,85,0.08);}
.btn-sm{padding:6px 14px;font-size:11px;}
.content{padding:28px 32px;}

.flash{padding:12px 18px;border-radius:3px;margin-bottom:24px;font-size:13px;font-weight:500;}
.flash-success{background:#f0faf4;border:1px solid #a3d9b5;color:#1e7e45;}
.flash-warning{background:#fff8f0;border:1px solid #f5c88a;color:#9a5c00;}

.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:28px;}
.stat-card{background:#fff;border:1px solid #e8e8e8;border-radius:3px;padding:20px 24px;}
.stat-card .num{font-family:'Bebas Neue',sans-serif;font-size:36px;color:var(--gold);line-height:1;}
.stat-card .lbl{font-size:12px;color:#888;letter-spacing:1px;text-transform:uppercase;margin-top:4px;}

.table-wrap{background:#fff;border:1px solid #e8e8e8;border-radius:3px;overflow:hidden;}
.table-header{padding:16px 24px;border-bottom:1px solid #f0f0f0;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;}
.table-header h2{font-size:15px;font-weight:600;color:#111;}
.filter-tabs{display:flex;gap:4px;flex-wrap:wrap;}
.ftab{background:transparent;border:1px solid #e0e0e0;color:#888;padding:6px 14px;font-size:11px;letter-spacing:1px;text-transform:uppercase;cursor:pointer;font-family:'DM Sans',sans-serif;border-radius:2px;transition:all 0.15s;}
.ftab.active,.ftab:hover{background:var(--gold);border-color:var(--gold);color:#000;}
.search-input{border:1px solid #e0e0e0;border-radius:2px;padding:7px 12px;font-size:13px;font-family:'DM Sans',sans-serif;color:#111;min-width:220px;}
.search-input:focus{outline:none;border-color:var(--gold);}
table{width:100%;border-collapse:collapse;}
thead tr{background:#fafafa;border-bottom:2px solid #f0f0f0;}
th{padding:12px 16px;text-align:left;font-size:11px;letter-spacing:1.5px;text-transform:uppercase;color:#888;font-weight:600;}
td{padding:12px 16px;border-bottom:1px solid #f5f5f5;vertical-align:middle;}
tr:last-child td{border-bottom:none;}
tr:hover td{background:#fafafa;}
.prod-img{width:56px;height:56px;object-fit:cover;border-radius:3px;background:#f0f0f0;display:block;border:1px solid #eee;}
.prod-img-placeholder{width:56px;height:56px;background:#f0f0f0;border-radius:3px;display:flex;align-items:center;justify-content:center;font-size:10px;color:#bbb;letter-spacing:1px;border:1px solid #eee;}
.prod-name{font-weight:500;color:#111;}
.prod-id{font-size:11px;color:#aaa;margin-top:2px;}
.cat-badge{display:inline-block;padding:3px 10px;border-radius:20px;font-size:11px;font-weight:500;}
.cat-fun{background:#fff3e0;color:#e65c00;}
.cat-anime{background:#e8f0ff;color:#1a56cc;}
.cat-boots{background:#f0ffe0;color:#2d6a00;}
.cat-jesus{background:#fff0f8;color:#a0006e;}
.cat-no_kings{background:#f5f0ff;color:#5c00c7;}
.badge-tag{display:inline-block;padding:2px 8px;background:var(--gold);color:#000;font-size:10px;font-weight:700;letter-spacing:1px;border-radius:2px;}
.actions{display:flex;gap:6px;}

/* MODAL */
.modal-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,0.55);z-index:200;align-items:center;justify-content:center;padding:20px;}
.modal-overlay.open{display:flex;}
.modal{background:#fff;width:100%;max-width:580px;border-radius:4px;overflow:hidden;box-shadow:0 20px 60px rgba(0,0,0,0.3);max-height:90vh;overflow-y:auto;}
.modal-head{background:var(--black);padding:20px 24px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:10;}
.modal-head h3{font-family:'Bebas Neue',sans-serif;font-size:20px;letter-spacing:1px;color:var(--white);}
.modal-close{background:none;border:none;color:#666;cursor:pointer;font-size:22px;line-height:1;padding:4px;}
.modal-close:hover{color:#fff;}
.modal-body{padding:24px;}
.form-row{display:grid;grid-template-columns:1fr 1fr;gap:16px;}
.form-group{margin-bottom:16px;}
.form-group label{display:block;font-size:11px;letter-spacing:1px;text-transform:uppercase;color:#888;margin-bottom:6px;font-weight:600;}
.form-group input,.form-group select{width:100%;border:1px solid #ddd;padding:10px 12px;font-size:13px;font-family:'DM Sans',sans-serif;border-radius:2px;outline:none;color:#111;}
.form-group input:focus,.form-group select:focus{border-color:var(--gold);}
.form-group .hint{font-size:11px;color:#aaa;margin-top:4px;}

/* IMAGE UPLOAD */
.img-upload-area{border:2px dashed #ddd;border-radius:4px;padding:20px;text-align:center;cursor:pointer;transition:all 0.2s;position:relative;background:#fafafa;}
.img-upload-area:hover{border-color:var(--gold);background:#fffbf5;}
.img-upload-area input[type=file]{position:absolute;inset:0;opacity:0;cursor:pointer;width:100%;height:100%;}
.img-upload-area svg{width:32px;height:32px;stroke:#ccc;fill:none;stroke-width:1.5;margin-bottom:8px;}
.img-upload-area p{font-size:13px;color:#aaa;margin:0;}
.img-upload-area span{font-size:11px;color:#bbb;}
.form-group textarea{width:100%;border:1px solid #ddd;padding:10px 12px;font-size:13px;font-family:'DM Sans',sans-serif;border-radius:2px;outline:none;color:#111;resize:vertical;min-height:90px;}
.form-group textarea:focus{border-color:var(--gold);}
.photo-grid{display:flex;flex-wrap:wrap;gap:10px;margin-bottom:10px;}
.photo-grid:empty{display:none;}
.photo-tile{width:104px;position:relative;cursor:grab;}
.photo-tile.dragging{opacity:0.4;}
.photo-tile img{width:104px;height:104px;object-fit:cover;border:1px solid #ddd;border-radius:3px;display:block;background:#f5f5f5;}
.photo-tile select{width:100%;margin-top:4px;padding:4px 5px;font-size:11px;border:1px solid #ddd;border-radius:2px;font-family:'DM Sans',sans-serif;color:#111;}
.photo-tile .cover-tag{position:absolute;top:5px;left:5px;background:var(--gold);color:#111;font-size:9px;font-weight:700;letter-spacing:1px;text-transform:uppercase;padding:2px 6px;border-radius:2px;}
.photo-tile .photo-del{position:absolute;top:-7px;right:-7px;width:20px;height:20px;border-radius:50%;border:none;background:var(--red);color:#fff;font-size:13px;line-height:1;cursor:pointer;}
.upload-preview-wrap{display:none;align-items:center;gap:12px;margin-top:12px;padding:10px;background:#f5f5f5;border-radius:3px;}
.upload-preview-wrap img{width:60px;height:60px;object-fit:cover;border-radius:3px;border:1px solid #eee;}
.upload-preview-wrap .preview-info{flex:1;}
.upload-preview-wrap .preview-name{font-size:12px;font-weight:500;color:#333;}
.upload-preview-wrap .preview-size{font-size:11px;color:#aaa;}
.upload-preview-wrap .remove-img{background:none;border:none;color:var(--red);cursor:pointer;font-size:18px;line-height:1;}
.current-img-wrap{display:flex;align-items:center;gap:10px;padding:10px;background:#f5f5f5;border-radius:3px;margin-bottom:10px;}
.current-img-wrap img{width:56px;height:56px;object-fit:cover;border-radius:3px;border:1px solid #eee;}
.current-img-wrap .cur-label{font-size:11px;color:#888;text-transform:uppercase;letter-spacing:1px;}
.current-img-wrap .cur-path{font-size:12px;color:#555;word-break:break-all;}
.divider{text-align:center;color:#ccc;font-size:11px;letter-spacing:2px;text-transform:uppercase;margin:12px 0;position:relative;}
.divider::before,.divider::after{content:'';position:absolute;top:50%;width:42%;height:1px;background:#eee;}
.divider::before{left:0;}.divider::after{right:0;}

.modal-foot{padding:16px 24px;border-top:1px solid #f0f0f0;display:flex;justify-content:flex-end;gap:10px;}
.empty-state{text-align:center;padding:60px 20px;color:#bbb;}

/* ORDERS */
.order-card{background:#fff;border:1px solid #e8e8e8;border-radius:3px;margin-bottom:16px;overflow:hidden;}
.order-card-head{padding:14px 20px;background:#fafafa;border-bottom:1px solid #f0f0f0;display:flex;align-items:center;gap:16px;flex-wrap:wrap;}
.order-id{font-family:'Bebas Neue',sans-serif;font-size:18px;letter-spacing:1px;color:#111;}
.order-date{font-size:12px;color:#aaa;}
.order-status{display:inline-block;padding:3px 10px;border-radius:20px;font-size:11px;font-weight:600;letter-spacing:0.5px;text-transform:uppercase;}
.status-pending{background:#fff3e0;color:#e65c00;border:1px solid #f5c88a;}
.status-fulfilled{background:#f0faf4;color:#1e7e45;border:1px solid #a3d9b5;}
.status-cancelled{background:#fff0f0;color:#c00;border:1px solid #f5a0a0;}
.order-total{font-weight:700;color:var(--gold);margin-left:auto;font-size:15px;}
.order-card-body{display:grid;grid-template-columns:1fr 1fr;gap:0;}
@media(max-width:700px){.order-card-body{grid-template-columns:1fr;}}
.order-section{padding:16px 20px;border-right:1px solid #f0f0f0;}
.order-section:last-child{border-right:none;}
.order-section h4{font-size:10px;letter-spacing:2px;text-transform:uppercase;color:#aaa;margin-bottom:10px;}
.order-section p{font-size:13px;color:#333;margin-bottom:4px;}
.order-items-list{list-style:none;}
.order-items-list li{font-size:13px;color:#333;padding:6px 0;border-bottom:1px solid #f5f5f5;display:flex;align-items:center;gap:8px;}
.order-items-list li:last-child{border-bottom:none;}
.item-design-thumb{width:52px;height:52px;object-fit:contain;border-radius:3px;background:#f5f5f5;border:1px solid #eee;flex-shrink:0;}
.item-name-col{flex:1;line-height:1.4;}
.item-price-tag{color:#888;white-space:nowrap;}
.btn-dl-design{display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;background:#f0f0f0;border:1px solid #ddd;border-radius:3px;color:#555;text-decoration:none;font-size:15px;flex-shrink:0;transition:all 0.15s;}
.btn-dl-design:hover{background:var(--gold);border-color:var(--gold);color:#fff;}
.order-card-foot{padding:12px 20px;border-top:1px solid #f0f0f0;display:flex;align-items:center;gap:8px;flex-wrap:wrap;}
.status-select{border:1px solid #ddd;padding:7px 10px;font-size:12px;font-family:'DM Sans',sans-serif;border-radius:2px;color:#555;background:#fff;cursor:pointer;}
.sb-badge{background:var(--red);color:#fff;font-size:9px;font-weight:700;padding:2px 6px;border-radius:10px;margin-left:auto;}

/* DECORATED CREATOR */
.dec-creator{display:grid;grid-template-columns:1fr 340px;gap:24px;align-items:start;margin-bottom:28px;}
@media(max-width:1100px){.dec-creator{grid-template-columns:1fr;}}
.dec-canvas-col{background:#1e1e1e;border:1px solid #333;border-radius:4px;padding:12px;}
.dec-form-col{background:#fff;border:1px solid #e8e8e8;border-radius:3px;padding:20px;}
.dec-section-title{font-size:10px;letter-spacing:2px;text-transform:uppercase;color:#888;font-weight:600;margin-bottom:10px;}
.dec-toolbar{display:flex;align-items:center;gap:4px;padding:6px 0 10px;flex-wrap:wrap;}
.dec-tb-btn{display:inline-flex;align-items:center;gap:4px;padding:5px 10px;background:#2a2a2a;border:1px solid #444;border-radius:3px;color:#ccc;font-size:11px;font-family:'DM Sans',sans-serif;cursor:pointer;transition:all 0.15s;white-space:nowrap;}
.dec-tb-btn:hover{background:#3a3a3a;border-color:#666;color:#fff;}
.dec-tb-btn.icon-only{padding:5px 8px;}
.dec-tb-sep{width:1px;height:24px;background:#444;margin:0 2px;}
.dec-canvas-area{position:relative;width:520px;height:520px;background:#111;border-radius:3px;overflow:hidden;margin:0 auto;}
.dec-mockup-img{position:absolute;inset:0;width:100%;height:100%;object-fit:contain;pointer-events:none;z-index:0;}
.dec-mockup-color{position:absolute;inset:0;z-index:1;mix-blend-mode:multiply;pointer-events:none;transition:background 0.2s;}
.dec-print-zone{position:absolute;pointer-events:none;border:2px dashed rgba(212,152,72,0.55);border-radius:2px;z-index:4;box-sizing:border-box;}
.dec-controls-row{display:flex;align-items:center;gap:16px;padding:10px 4px 6px;flex-wrap:wrap;}
.dec-ctrl-group{display:flex;align-items:center;gap:4px;}
.dec-ctrl-label{font-size:9px;letter-spacing:1.5px;text-transform:uppercase;color:#666;font-weight:600;margin-right:4px;}
.mockup-btn{padding:4px 10px;border:1px solid #444;border-radius:2px;background:#2a2a2a;font-size:11px;cursor:pointer;font-family:'DM Sans',sans-serif;letter-spacing:.5px;transition:all 0.15s;color:#ccc;}
.mockup-btn.active,.mockup-btn:hover{background:var(--gold);border-color:var(--gold);color:#000;}
.dec-swatches{display:flex;flex-wrap:wrap;gap:6px;}
.dec-swatch{width:22px;height:22px;border-radius:50%;cursor:pointer;border:2px solid transparent;transition:all 0.2s;position:relative;}
.dec-swatch.active{border-color:var(--gold);transform:scale(1.15);}
.dec-props-panel{background:#242424;border:1px solid #333;border-radius:3px;padding:10px 12px;margin-top:8px;display:none;}
.dec-props-panel.visible{display:block;}
.dec-prop-group{display:flex;align-items:center;gap:6px;margin-bottom:8px;flex-wrap:wrap;}
.dec-prop-group:last-child{margin-bottom:0;}
.dec-prop-label{font-size:9px;letter-spacing:1.5px;text-transform:uppercase;color:#666;font-weight:600;min-width:46px;}
.dec-prop-input{background:#1a1a1a;border:1px solid #444;border-radius:2px;color:#ddd;font-size:12px;padding:4px 7px;font-family:'DM Sans',sans-serif;}
.dec-prop-input[type="color"]{width:32px;height:26px;padding:1px 2px;cursor:pointer;}
.dec-prop-input[type="number"]{width:60px;}
.dec-prop-input[type="range"]{width:80px;cursor:pointer;}
.dec-style-btn{padding:4px 9px;background:#2a2a2a;border:1px solid #444;border-radius:2px;color:#ccc;font-size:12px;font-family:'DM Sans',sans-serif;cursor:pointer;transition:all 0.15s;}
.dec-style-btn.active,.dec-style-btn:hover{background:var(--gold);border-color:var(--gold);color:#000;}
.form-color-row{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:4px;}
.fcswatch{width:26px;height:26px;border-radius:50%;cursor:pointer;border:2px solid #ddd;transition:all 0.15s;flex-shrink:0;}
.fcswatch.on{border-color:var(--gold);box-shadow:0 0 0 2px #fff,0 0 0 4px var(--gold);}
.size-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:6px;margin-bottom:4px;}
.size-check{display:none;}
.size-check+.size-label{display:block;text-align:center;padding:7px 4px;border:1px solid #ddd;border-radius:2px;font-size:12px;font-weight:500;cursor:pointer;transition:all 0.15s;}
.size-check:checked+.size-label{background:var(--gold);border-color:var(--gold);color:#000;}
.dec-form-foot{display:flex;gap:10px;margin-top:20px;}

/* carolina made panels */
.cm-card{background:#fff;border:1px solid #e8e8e8;border-radius:3px;overflow:hidden;}
.cm-card-head{display:flex;align-items:center;gap:8px;padding:14px 20px;background:#f9f9f9;border-bottom:1px solid #e8e8e8;font-size:12px;font-weight:700;letter-spacing:1px;text-transform:uppercase;color:#444;}
.cm-card-head svg{stroke:#888;flex-shrink:0;}
.cm-card-body{padding:20px;}
.cm-card table th,.cm-card table td{padding:10px 14px;border-bottom:1px solid #f0f0f0;font-size:12px;text-align:left;vertical-align:middle;}
.cm-card table th{font-size:10px;letter-spacing:1px;text-transform:uppercase;color:#888;font-weight:600;background:#fafafa;}
.cm-card table tr:hover td{background:#fafafa;}

/* quotes / contacts status badges */
.q-status{display:inline-block;padding:3px 10px;border-radius:10px;font-size:11px;font-weight:600;letter-spacing:.5px;text-transform:uppercase;}
.q-new{background:#fff3cd;color:#856404;}
.q-contacted,.q-replied{background:#d1ecf1;color:#0c5460;}
.q-completed,.q-closed{background:#d4edda;color:#155724;}

/* notes row in tables */
.notes-row td{background:#fafafa;color:#888;font-size:12px;font-style:italic;padding:6px 16px !important;border-top:none !important;}

/* kanban board */
.kanban{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;align-items:start;}
@media(max-width:1100px){.kanban{grid-template-columns:repeat(2,1fr);}}
.kanban-col{background:#fff;border:1px solid #e8e8e8;border-radius:3px;overflow:hidden;}
.kanban-header{display:flex;align-items:center;justify-content:space-between;padding:12px 16px;background:#f9f9f9;border-bottom:1px solid #e8e8e8;font-size:11px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase;color:#444;}
.kanban-count{background:#e0e0e0;color:#555;font-size:10px;font-weight:700;padding:2px 7px;border-radius:10px;}
.kanban-cards{padding:10px;display:flex;flex-direction:column;gap:8px;min-height:80px;}
.kanban-empty{text-align:center;color:#ccc;font-size:12px;padding:16px 0;}
.kanban-card{background:#fff;border:1px solid #e8e8e8;border-radius:3px;padding:12px;transition:box-shadow 0.15s;}
.kanban-card:hover{box-shadow:0 2px 8px rgba(0,0,0,.07);}
.kanban-card-id{font-size:10px;color:#aaa;letter-spacing:.5px;margin-bottom:4px;}
.kanban-card-name{font-weight:600;font-size:13px;color:#111;margin-bottom:4px;}
.kanban-card-meta{font-size:11px;color:#888;margin-bottom:2px;}
.kanban-card-notes{font-size:11px;color:#aaa;font-style:italic;margin:6px 0;border-top:1px dashed #eee;padding-top:6px;}
.kanban-card-foot{display:flex;align-items:center;gap:6px;margin-top:10px;flex-wrap:wrap;}
.dtf-due{font-size:10px;font-weight:700;padding:2px 8px;border-radius:10px;display:inline-block;margin-bottom:4px;}
.dtf-due.overdue{background:#fff0f0;color:#c00;border:1px solid #f5a0a0;}
.dtf-due.due-soon{background:#fff8e0;color:#9a6000;border:1px solid #f5d06a;}
.dtf-due.on-track{background:#f0faf4;color:#1e7e45;border:1px solid #a3d9b5;}
.dtf-artwork-link{font-size:11px;color:var(--gold);text-decoration:none;display:inline-flex;align-items:center;gap:3px;font-weight:500;}
.dtf-artwork-link:hover{text-decoration:underline;}
.dtf-cust-note{font-size:12px;color:#7a4d10;background:#fff6e6;border:1px solid #f1d7a8;border-radius:3px;padding:6px 8px;margin:6px 0;white-space:pre-wrap;word-break:break-word;}
.dtf-shipto{font-size:11px;color:#444;margin:6px 0;white-space:pre-line;line-height:1.45;}
.dtf-label{display:block;font-size:9px;letter-spacing:.8px;text-transform:uppercase;color:#aaa;font-weight:700;margin-bottom:1px;}
.dtf-print-files{margin:8px 0;padding:8px;background:#fafafa;border:1px solid #eee;border-radius:3px;}
.dtf-pf{display:flex;align-items:center;gap:8px;text-decoration:none;color:#111;font-size:11px;padding:4px;border-radius:3px;}
.dtf-pf:hover{background:#fff3df;}
.dtf-pf img{width:44px;height:44px;object-fit:contain;flex-shrink:0;border:1px solid #ddd;border-radius:3px;background-color:#fff;background-image:linear-gradient(45deg,#e6e6e6 25%,transparent 25%,transparent 75%,#e6e6e6 75%),linear-gradient(45deg,#e6e6e6 25%,transparent 25%,transparent 75%,#e6e6e6 75%);background-size:10px 10px;background-position:0 0,5px 5px;}
.dtf-pf-dl{margin-left:auto;font-weight:600;color:var(--gold);white-space:nowrap;}
.dtf-pf-none{font-size:11px;color:#b06a00;}
.dtf-details{font-size:11px;color:#555;margin:6px 0;border-top:1px dashed #eee;padding-top:6px;}
.dtf-details summary{cursor:pointer;color:#888;font-weight:600;}
.dtf-details ul{margin:6px 0 6px 16px;padding:0;}
.dtf-details pre{white-space:pre-wrap;font-family:inherit;margin:6px 0 0;color:#888;}
.btn-dl-print{display:inline-flex;align-items:center;height:28px;padding:0 8px;background:#fff3df;border:1px solid #f1d7a8;border-radius:3px;color:#7a4d10;text-decoration:none;font-size:11px;font-weight:600;white-space:nowrap;flex-shrink:0;}
.btn-dl-print:hover{background:var(--gold);border-color:var(--gold);color:#fff;}
.source-badge{font-size:9px;padding:1px 6px;border-radius:3px;letter-spacing:.5px;text-transform:uppercase;font-weight:700;}
.source-order{background:#e8f0ff;color:#1a56cc;}
.source-manual{background:#f0f0f0;color:#888;}
</style>
</head>
<body>

<aside class="sidebar">
  <div class="sb-logo">VISTEC<span>PRINTS</span></div>
  <div class="sb-label">Manage</div>
  <ul class="sb-nav">
    <li>
      <a href="dashboard.php?tab=products" <?= $activeTab==='products' ? 'class="active"' : '' ?>>
        <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/></svg>
        Products
      </a>
    </li>
    <li>
      <a href="dashboard.php?tab=orders" <?= $activeTab==='orders' ? 'class="active"' : '' ?> style="justify-content:flex-start;">
        <svg viewBox="0 0 24 24"><path d="M6 2L3 6v14a2 2 0 002 2h14a2 2 0 002-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 01-8 0"/></svg>
        Orders
        <?php if ($pendingCount > 0): ?><span class="sb-badge"><?= $pendingCount ?></span><?php endif; ?>
      </a>
    </li>
    <li>
      <a href="dashboard.php?tab=decorated" <?= $activeTab==='decorated' ? 'class="active"' : '' ?>>
        <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="M8 12l2 2 4-4"/></svg>
        Decorated
      </a>
    </li>
    <li>
      <a href="dashboard.php?tab=quotes" <?= $activeTab==='quotes' ? 'class="active"' : '' ?>>
        <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
        Quotes
        <?php if ($newQuotes > 0): ?><span class="sb-badge"><?= $newQuotes ?></span><?php endif; ?>
      </a>
    </li>
    <li>
      <a href="dashboard.php?tab=contacts" <?= $activeTab==='contacts' ? 'class="active"' : '' ?>>
        <svg viewBox="0 0 24 24"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
        Contacts
        <?php if ($newContacts > 0): ?><span class="sb-badge"><?= $newContacts ?></span><?php endif; ?>
      </a>
    </li>
    <li>
      <a href="dashboard.php?tab=dtf" <?= $activeTab==='dtf' ? 'class="active"' : '' ?>>
        <svg viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="2"/><line x1="9" y1="3" x2="9" y2="21"/><line x1="15" y1="3" x2="15" y2="21"/></svg>
        DTF Pipeline
        <?php if ($newDtfOrders > 0): ?><span class="sb-badge"><?= $newDtfOrders ?></span><?php endif; ?>
      </a>
    </li>
    <li>
      <a href="dashboard.php?tab=slips" <?= $activeTab==='slips' ? 'class="active"' : '' ?>>
        <svg viewBox="0 0 24 24"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
        Packing Slips
      </a>
    </li>
    <li>
      <a href="dashboard.php?tab=cart" <?= $activeTab==='cart' ? 'class="active"' : '' ?>>
        <svg viewBox="0 0 24 24"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg>
        Cart Activity
      </a>
    </li>
  </ul>
  <div class="sb-label">Integrations</div>
  <ul class="sb-nav" style="padding-bottom:4px;">
    <li>
      <a href="dashboard.php?tab=carolina" <?= $activeTab==='carolina' ? 'class="active"' : '' ?>>
        <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 8 12 12 14 14"/></svg>
        Carolina Made
        <?php if (!$carolinaHasConfig): ?><span class="sb-badge" style="background:#888;">SET UP</span><?php endif; ?>
      </a>
    </li>
  </ul>
  <div class="sb-label">Tools</div>
  <ul class="sb-nav" style="padding-bottom:8px;">
    <?php $vpRole = $_SESSION['vp_user']['role'] ?? ''; if ($vpRole === 'admin' || $vpRole === ''): ?>
    <li>
      <a href="users.php">
        <svg viewBox="0 0 24 24"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg>
        Users
      </a>
    </li>
    <?php endif; ?>
    <li>
      <a href="products.html">
        <svg viewBox="0 0 24 24"><path d="M4 6h16M4 10h16M4 14h16M4 18h16"/></svg>
        Supplier Catalog
      </a>
    </li>
    <li>
      <a href="../index.html" target="_blank">
        <svg viewBox="0 0 24 24"><path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
        View Website
      </a>
    </li>
  </ul>
  <div class="sb-footer">
    <a href="logout.php">
      <svg viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
      Logout
    </a>
  </div>
</aside>

<div class="main">
  <div class="topbar">
    <h1><?php
      if ($activeTab === 'orders')   echo 'Orders';
      elseif ($activeTab === 'decorated') echo 'Decorated Products';
      elseif ($activeTab === 'quotes')   echo 'Quote Requests';
      elseif ($activeTab === 'contacts') echo 'Contact Submissions';
      elseif ($activeTab === 'dtf')      echo 'DTF Pipeline';
      elseif ($activeTab === 'slips')    echo 'Packing Slips';
      elseif ($activeTab === 'cart')     echo 'Cart Activity';
      elseif ($activeTab === 'carolina') echo 'Carolina Made Connector';
      else echo 'Products';
    ?></h1>
    <?php if ($activeTab === 'products'): ?>
    <button class="btn btn-gold" onclick="openModal()">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
      Add Product
    </button>
    <?php elseif ($activeTab === 'dtf'): ?>
    <button class="btn btn-gold" onclick="openDtfModal()">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
      New Order
    </button>
    <?php endif; ?>
  </div>

  <div class="content">
    <?php if ($flashMsg): ?>
    <div class="flash flash-<?= htmlspecialchars($flashType) ?>"><?= htmlspecialchars($flashMsg) ?></div>
    <?php endif; ?>

    <?php if ($activeTab === 'orders'): ?>
    <!-- ===== ORDERS TAB ===== -->
    <div class="stats">
      <div class="stat-card"><div class="num"><?= count($orders) ?></div><div class="lbl">Total Orders</div></div>
      <div class="stat-card"><div class="num"><?= $pendingCount ?></div><div class="lbl">Pending</div></div>
      <div class="stat-card"><div class="num"><?= count(array_filter($orders, fn($o) => ($o['status']??'') === 'fulfilled')) ?></div><div class="lbl">Fulfilled</div></div>
      <div class="stat-card"><div class="num">$<?= number_format(array_sum(array_map(fn($o) => $o['total']??0, $orders)), 2) ?></div><div class="lbl">Total Revenue</div></div>
    </div>

    <?php if (empty($orders)): ?>
    <div class="empty-state"><p>No orders yet. Orders placed on the website will appear here.</p></div>
    <?php else: ?>
    <?php foreach ($orders as $o):
      $status = $o['status'] ?? 'pending';
      $cust   = $o['customer'] ?? [];
      $addr   = $cust['address'] ?? [];
      $orderPfSeen = [];
    ?>
    <div class="order-card" id="order-<?= htmlspecialchars(rawurlencode($o['id'] ?? '')) ?>">
      <div class="order-card-head">
        <span class="order-id"><?= htmlspecialchars($o['id']) ?></span>
        <span class="order-date"><?= date('M j, Y g:i A', strtotime($o['date'] ?? 'now')) ?></span>
        <span class="order-status status-<?= htmlspecialchars($status) ?>"><?= ucfirst($status) ?></span>
        <span class="order-total">$<?= number_format($o['total'] ?? 0, 2) ?></span>
      </div>
      <div class="order-card-body">
        <div class="order-section">
          <h4>Customer</h4>
          <p><strong><?= htmlspecialchars($cust['name'] ?? 'â€”') ?></strong></p>
          <p><?= htmlspecialchars($cust['email'] ?? '') ?></p>
          <p><?= htmlspecialchars($cust['phone'] ?? '') ?></p>
          <p style="margin-top:8px;color:#888;"><?= htmlspecialchars(($addr['line1']??'') . ', ' . ($addr['city']??'') . ', ' . ($addr['state']??'') . ' ' . ($addr['zip']??'')) ?></p>
          <?php if (!empty($o['notes'])): ?><p style="margin-top:8px;font-style:italic;color:#888;font-size:12px;">"<?= htmlspecialchars($o['notes']) ?>"</p><?php endif; ?>
        </div>
        <div class="order-section">
          <h4>Items Â· Subtotal $<?= number_format($o['subtotal']??0,2) ?> + $<?= number_format($o['shipping']??4.99,2) ?> shipping</h4>
          <ul class="order-items-list">
          <?php foreach (($o['items'] ?? []) as $itIdx => $item):
            $hasImg   = !empty($item['img']) && substr($item['img'], 0, 5) === 'data:';
            // Catalog items carry a relative product photo path instead of a base64 design
            $photo    = $hasImg ? '' : itemThumb($item, $productImgByName);
          ?>
            <li>
              <?php if ($hasImg): ?>
              <img class="item-design-thumb" src="<?= htmlspecialchars($item['img']) ?>" alt="Design preview"/>
              <?php elseif ($photo): ?>
              <img class="item-design-thumb" src="../<?= htmlspecialchars($photo) ?>" alt="Product"/>
              <?php endif; ?>
              <span class="item-name-col"><?= htmlspecialchars($item['name'] ?? '') ?><?= !empty($item['color']) ? ' (' . htmlspecialchars($item['color']) . ')' : '' ?> &mdash; Size <?= htmlspecialchars($item['size'] ?? '') ?></span>
              <span class="item-price-tag"><?= htmlspecialchars($item['priceStr'] ?? '') ?> &times;<?= intval($item['qty'] ?? 1) ?></span>
              <?php if ($hasImg): ?>
              <a class="btn-dl-design" href="<?= htmlspecialchars($item['img']) ?>" download="design-<?= htmlspecialchars($o['id']) ?>-<?= $itIdx + 1 ?>.png" title="Download mockup preview (small, not for printing)">&darr;</a>
              <?php endif; ?>
              <?php foreach (orderPrintFiles([$item], [], $productDesignById) as $pf): if (isset($orderPfSeen[$pf['name']])) continue; $orderPfSeen[$pf['name']] = true; ?>
              <a class="btn-dl-print" href="<?= htmlspecialchars($pf['url']) ?>" download="<?= htmlspecialchars($pf['name']) ?>" title="Download print-ready PNG"><?= htmlspecialchars(strtok($pf['label'], ' ')) ?> PNG &darr;</a>
              <?php endforeach; ?>
            </li>
          <?php endforeach; ?>
          </ul>
        </div>
      </div>
      <div class="order-card-foot">
        <form method="POST" style="display:flex;align-items:center;gap:8px;">
          <input type="hidden" name="action" value="order_status"/>
          <input type="hidden" name="order_id" value="<?= htmlspecialchars($o['id']) ?>"/>
          <select name="status" class="status-select">
            <option value="pending"   <?= $status==='pending'   ?'selected':'' ?>>Pending</option>
            <option value="fulfilled" <?= $status==='fulfilled' ?'selected':'' ?>>Fulfilled</option>
            <option value="cancelled" <?= $status==='cancelled' ?'selected':'' ?>>Cancelled</option>
          </select>
          <button type="submit" class="btn btn-outline btn-sm">Update Status</button>
        </form>
        <form method="POST" onsubmit="return confirm('Delete this order?')" style="margin-left:auto;">
          <input type="hidden" name="action" value="order_delete"/>
          <input type="hidden" name="order_id" value="<?= htmlspecialchars($o['id']) ?>"/>
          <button type="submit" class="btn btn-red btn-sm">Delete</button>
        </form>
      </div>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>

    <?php elseif ($activeTab === 'decorated'): ?>
    <!-- ===== DECORATED TAB ===== -->
    <?php
      $decProducts = array_reverse(array_values(array_filter($products, fn($p) => !empty($p['decorated']))));
    ?>

    <form method="POST" id="decForm" enctype="multipart/form-data" onsubmit="captureAndSubmit(event)">
      <input type="hidden" name="action" value="add_decorated"/>
      <input type="hidden" name="preview_data" id="decPreviewData"/>

      <div class="dec-creator">
        <!-- LEFT: Full Canvas Column -->
        <div class="dec-canvas-col">

          <div class="dec-toolbar">
            <button type="button" class="dec-tb-btn icon-only" id="decBtnUndo" title="Undo">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 102.13-9.36L1 10"/></svg>
            </button>
            <button type="button" class="dec-tb-btn icon-only" id="decBtnRedo" title="Redo">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 11-2.13-9.36L23 10"/></svg>
            </button>
            <div class="dec-tb-sep"></div>
            <button type="button" class="dec-tb-btn" id="decBtnText">
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="4 7 4 4 20 4 20 7"/><line x1="9" y1="20" x2="15" y2="20"/><line x1="12" y1="4" x2="12" y2="20"/></svg>
              Add Text
            </button>
            <label class="dec-tb-btn" style="cursor:pointer;">
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
              Upload Art
              <input type="file" name="design_file" id="decDesignFile" accept="image/png,image/jpeg,image/webp" style="display:none" onchange="loadDesignToCanvas(this)"/>
            </label>
            <div class="dec-tb-sep"></div>
            <button type="button" class="dec-tb-btn icon-only" id="decBtnFwd" title="Bring Forward">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="8" y="8" width="14" height="14" rx="2"/><rect x="2" y="2" width="14" height="14" rx="2" fill="#2a2a2a"/></svg>
            </button>
            <button type="button" class="dec-tb-btn icon-only" id="decBtnBck" title="Send Backward">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="2" width="14" height="14" rx="2"/><rect x="8" y="8" width="14" height="14" rx="2" fill="#2a2a2a"/></svg>
            </button>
            <div class="dec-tb-sep"></div>
            <button type="button" class="dec-tb-btn icon-only" id="decBtnDelete" title="Delete Selected">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4h6v2"/></svg>
            </button>
            <button type="button" class="dec-tb-btn" id="decBtnClear" style="margin-left:auto;">Clear All</button>
          </div>

          <div class="dec-canvas-area" id="decMockupWrap">
            <img class="dec-mockup-img" id="decMockupImg" src="../mockups/tshirt-white-front.png" alt="mockup" crossorigin="anonymous" onerror="this.style.opacity='0.2'"/>
            <div class="dec-mockup-color" id="decMockupColor" style="background:#8c8c8c;"></div>
            <canvas id="decCanvas" width="520" height="520"></canvas>
            <div class="dec-print-zone" id="decPrintZone"></div>
          </div>

          <div class="dec-controls-row">
            <div class="dec-ctrl-group">
              <span class="dec-ctrl-label">Garment</span>
              <button type="button" class="mockup-btn active" data-garment="tshirt" onclick="setDecGarment('tshirt',this)">T-Shirt</button>
              <button type="button" class="mockup-btn" data-garment="tshirt-female" onclick="setDecGarment('tshirt-female',this)">Women's Tee</button>
              <button type="button" class="mockup-btn" data-garment="hoodie" onclick="setDecGarment('hoodie',this)">Hoodie</button>
              <button type="button" class="mockup-btn" data-garment="hoodie-female" onclick="setDecGarment('hoodie-female',this)">Women's Hoodie</button>
            </div>
            <div class="dec-ctrl-group">
              <span class="dec-ctrl-label">View</span>
              <button type="button" class="mockup-btn active" data-view="front" onclick="setDecView('front',this)">Front</button>
              <button type="button" class="mockup-btn" data-view="back" onclick="setDecView('back',this)">Back</button>
            </div>
            <div class="dec-ctrl-group">
              <div class="dec-swatches" id="decPreviewSwatches"></div>
            </div>
          </div>

          <div class="dec-props-panel" id="decPropsPanel">
            <div id="decTextProps">
              <div class="dec-prop-group">
                <span class="dec-prop-label">Font</span>
                <select class="dec-prop-input" id="decPropFont" style="width:120px;">
                  <option value="Arial">Arial</option>
                  <option value="Times New Roman">Times New Roman</option>
                  <option value="Georgia">Georgia</option>
                  <option value="Verdana">Verdana</option>
                  <option value="Impact">Impact</option>
                </select>
                <input type="number" class="dec-prop-input" id="decPropSize" value="40" min="8" max="200" title="Font Size"/>
                <input type="color" class="dec-prop-input" id="decPropColor" value="#ffffff" title="Text Color"/>
                <button type="button" class="dec-style-btn" id="decBtnBold"><strong>B</strong></button>
                <button type="button" class="dec-style-btn" id="decBtnItalic"><em>I</em></button>
              </div>
            </div>
            <div id="decImageProps" style="display:none;">
              <div class="dec-prop-group">
                <span class="dec-prop-label">Opacity</span>
                <input type="range" class="dec-prop-input" id="decPropOpacity" min="0" max="100" value="100"/>
                <span id="decOpacityVal" style="color:#aaa;font-size:11px;min-width:30px;">100%</span>
                <button type="button" class="dec-style-btn" id="decBtnFlipX">&#8596;</button>
                <button type="button" class="dec-style-btn" id="decBtnFlipY">&#8597;</button>
              </div>
            </div>
          </div>

        </div><!-- /.dec-canvas-col -->

        <div class="dec-form-col">
          <div class="dec-section-title">Product Details</div>

          <div class="form-group">
            <label>Product Name *</label>
            <input type="text" name="name" required placeholder="e.g. Anime Galaxy Tee"/>
          </div>

          <div class="form-row">
            <div class="form-group">
              <label>Category *</label>
              <select name="cat">
                <?php foreach ($categories as $key => $label): ?>
                <option value="<?= $key ?>"><?= $label ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <label>Price</label>
              <input type="text" name="price" placeholder="$25.00"/>
            </div>
          </div>

          <div class="form-row">
            <div class="form-group">
              <label>Badge <span style="font-weight:300;text-transform:none;">(optional)</span></label>
              <input type="text" name="badge" placeholder="New, Hot, Sale..."/>
            </div>
            <div class="form-group">
              <label>Garment</label>
              <select name="garment" id="decGarmentSelect" onchange="syncGarmentFromDropdown(this)">
                <option value="">— Select garment —</option>
                <option value="Gildan 5000 — Heavy Cotton 100%"        data-garment="tshirt"        data-price="25.00" data-code="5000">Gildan 5000 — Heavy Cotton 100% — $5.75/shirt</option>
                <option value="Gildan 6400 — SoftStyle 100%"           data-garment="tshirt"        data-price="27.00" data-code="64000">Gildan 6400 — SoftStyle 100% — $7.75/shirt</option>
                <option value="Gildan 75000 — Heavy Blend Crew"        data-garment="tshirt"        data-price="30.00" data-code="75000">Gildan 75000 — Heavy Blend Crew — $10.00/shirt</option>
                <option value="Augusta 790 — Nexgen Performance Tee"   data-garment="tshirt"        data-price="27.00" data-code="790">Augusta 790 — Nexgen Performance Tee (Unisex) — $7.75/shirt</option>
                <option value="Augusta 1790 — Ladies NexGen Wicking"   data-garment="tshirt-female" data-price="27.00" data-code="1790">Augusta 1790 — Ladies NexGen Wicking Tee — $7.75/shirt</option>
                <option value="Hoodie — Heavy Blend 50/50"             data-garment="hoodie"        data-price="57.00" data-code="12500">Hoodie — Heavy Blend 50/50 — $35.00/shirt</option>
              </select>
            </div>
          </div>

          <div class="form-group">
            <label>Available Sizes</label>
            <div class="size-grid">
              <?php foreach (['S','M','L','XL','2XL','3XL','4XL','5XL'] as $sz): ?>
              <div>
                <input type="checkbox" class="size-check" id="sz_<?= $sz ?>" name="sizes[]" value="<?= $sz ?>"/>
                <label class="size-label" for="sz_<?= $sz ?>"><?= $sz ?></label>
              </div>
              <?php endforeach; ?>
            </div>
          </div>

          <div class="form-group">
            <label>Available Colors</label>
            <div class="form-color-row" id="decFormColors"></div>
            <div id="decColorsHidden"></div>
          </div>

          <div class="dec-form-foot">
            <a href="dashboard.php?tab=products" class="btn btn-outline">Cancel</a>
            <button type="submit" class="btn btn-gold">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 21H5a2 2 0 01-2-2V5a2 2 0 012-2h11l5 5v11a2 2 0 01-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
              Save Product
            </button>
          </div>
        </div><!-- /.dec-form-col -->
      </div><!-- /.dec-creator -->
    </form>

    <!-- Manage Categories -->
    <div style="background:#fff;border:1px solid #e8e8e8;border-radius:3px;padding:20px;margin-bottom:24px;">
      <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;">
        <h3 style="font-size:13px;font-weight:600;letter-spacing:1px;text-transform:uppercase;color:#333;">Manage Categories</h3>
      </div>
      <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:16px;">
        <?php foreach ($categories as $k => $v): ?>
        <div style="display:inline-flex;align-items:center;gap:6px;background:#f5f5f5;border:1px solid #e0e0e0;border-radius:3px;padding:5px 10px;font-size:12px;">
          <span><?= htmlspecialchars($v) ?></span>
          <span style="color:#aaa;font-size:10px;"><?= htmlspecialchars($k) ?></span>
          <form method="POST" style="display:inline;" onsubmit="return confirm('Delete category \'<?= htmlspecialchars($v) ?>\'?')">
            <input type="hidden" name="action" value="delete_category"/>
            <input type="hidden" name="cat_key" value="<?= htmlspecialchars($k) ?>"/>
            <button type="submit" style="background:none;border:none;cursor:pointer;color:#c0392b;font-size:14px;line-height:1;padding:0 2px;" title="Delete">&times;</button>
          </form>
        </div>
        <?php endforeach; ?>
      </div>
      <form method="POST" style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;">
        <input type="hidden" name="action" value="add_category"/>
        <div>
          <label style="font-size:11px;color:#888;display:block;margin-bottom:4px;">Category Key (no spaces)</label>
          <input type="text" name="cat_key" required placeholder="e.g. sports" style="border:1px solid #ddd;padding:7px 10px;border-radius:2px;font-size:12px;width:150px;"/>
        </div>
        <div>
          <label style="font-size:11px;color:#888;display:block;margin-bottom:4px;">Display Name</label>
          <input type="text" name="cat_label" required placeholder="e.g. Sports &amp; Athletics" style="border:1px solid #ddd;padding:7px 10px;border-radius:2px;font-size:12px;width:200px;"/>
        </div>
        <button type="submit" class="btn btn-gold" style="align-self:flex-end;">+ Add Category</button>
      </form>
    </div>

    <!-- Existing decorated products -->
    <?php if (!empty($decProducts)): ?>
    <div class="table-wrap">
      <div class="table-header"><h2>Existing Decorated Products</h2></div>
      <table>
        <thead><tr><th>Image</th><th>Name</th><th>Category</th><th>Price</th><th>Sizes</th><th>Actions</th></tr></thead>
        <tbody>
          <?php
          // Show decorated products newest-first, while keeping $i as the original
          // products.json index so the existing edit/delete forms still work.
          $decDisplay = [];
          foreach ($products as $i => $p) {
              if (empty($p['decorated'])) continue;
              $decDisplay[] = [$i, $p];
          }
          $decDisplay = array_reverse($decDisplay);
          foreach ($decDisplay as [$i, $p]):
            $imgSrc = $p['img'] ?? '';
            $displaySrc = $imgSrc ? '../' . $imgSrc : '';
          ?>
          <tr>
            <td><?php if ($displaySrc): ?><img src="<?= htmlspecialchars($displaySrc) ?>" class="prod-img" alt="" onerror="this.style.display='none'"/><?php else: ?><div class="prod-img-placeholder">NO IMG</div><?php endif; ?></td>
            <td><div class="prod-name"><?= htmlspecialchars($p['name']) ?></div><div class="prod-id">ID: <?= htmlspecialchars($p['id']) ?></div></td>
            <td><span class="cat-badge cat-<?= htmlspecialchars($p['cat']) ?>"><?= htmlspecialchars($categories[$p['cat']] ?? $p['cat']) ?></span></td>
            <td><?= htmlspecialchars($p['price'] ?? 'â€”') ?></td>
            <td style="font-size:12px;color:#666;"><?= htmlspecialchars(implode(', ', $p['sizes'] ?? [])) ?></td>
            <td>
              <div class="actions">
                <button type="button" class="btn btn-outline btn-sm" onclick='openDecEditModal(<?= htmlspecialchars(json_encode($p), ENT_QUOTES) ?>)'>Edit</button>
                <form method="POST" onsubmit="return confirm('Delete this product?')" style="display:inline;">
                  <input type="hidden" name="action" value="delete"/>
                  <input type="hidden" name="index" value="<?= $i ?>"/>
                  <button type="submit" class="btn btn-red btn-sm">Delete</button>
                </form>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>

    <?php elseif ($activeTab === 'quotes'): ?>
    <!-- ===== QUOTES TAB ===== -->
    <div class="stats">
      <div class="stat-card"><div class="num"><?= count($quotes) ?></div><div class="lbl">Total Quotes</div></div>
      <div class="stat-card"><div class="num"><?= $newQuotes ?></div><div class="lbl">New</div></div>
      <div class="stat-card"><div class="num"><?= count(array_filter($quotes, fn($q) => ($q['status']??'') === 'contacted')) ?></div><div class="lbl">Contacted</div></div>
      <div class="stat-card"><div class="num"><?= count(array_filter($quotes, fn($q) => ($q['status']??'') === 'completed')) ?></div><div class="lbl">Completed</div></div>
    </div>
    <?php if (empty($quotes)): ?>
    <div class="empty-state"><p>No quote requests yet. Quotes submitted via the website will appear here.</p></div>
    <?php else: ?>
    <div class="table-wrap">
      <div class="table-header"><h2>Quote Requests</h2></div>
      <table>
        <thead><tr><th>Date</th><th>Name</th><th>Contact</th><th>Garment / Details</th><th>Qty</th><th>Estimate</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($quotes as $q):
          $qs = $q['status'] ?? 'new';
          $qid = $q['id'] ?? '';
        ?>
        <tr>
          <td style="color:#888;font-size:12px;white-space:nowrap;"><?= date('M j, Y', strtotime($q['date'] ?? 'now')) ?></td>
          <td><div class="prod-name"><?= htmlspecialchars($q['name'] ?? '—') ?></div><div class="prod-id"><?= htmlspecialchars($qid) ?></div></td>
          <td style="font-size:12px;color:#555;"><?= htmlspecialchars($q['email'] ?? '') ?><br><?= htmlspecialchars($q['phone'] ?? '') ?></td>
          <td style="font-size:12px;color:#555;">
            <?php if (!empty($q['garment_type'])): ?><strong><?= htmlspecialchars($q['garment_type']) ?></strong> — <?= htmlspecialchars($q['print_location'] ?? '') ?> / <?= htmlspecialchars($q['print_method'] ?? '') ?><?php else: ?><?= htmlspecialchars(substr($q['notes'] ?? '—', 0, 60)) ?><?php endif; ?>
          </td>
          <td style="text-align:center;"><?= htmlspecialchars($q['qty'] ?? '—') ?></td>
          <td style="text-align:right;font-weight:600;"><?= isset($q['estimated_price']) ? '$' . number_format((float)$q['estimated_price'], 2) : '—' ?></td>
          <td><span class="q-status q-<?= htmlspecialchars($qs) ?>"><?= ucfirst($qs) ?></span></td>
          <td>
            <form method="POST" style="display:inline-flex;align-items:center;gap:6px;">
              <input type="hidden" name="action" value="quote_status"/>
              <input type="hidden" name="quote_id" value="<?= htmlspecialchars($qid) ?>"/>
              <select name="status" class="status-select">
                <option value="new"       <?= $qs==='new'       ?'selected':'' ?>>New</option>
                <option value="contacted" <?= $qs==='contacted' ?'selected':'' ?>>Contacted</option>
                <option value="completed" <?= $qs==='completed' ?'selected':'' ?>>Completed</option>
              </select>
              <button type="submit" class="btn btn-outline btn-sm">Save</button>
            </form>
            <form method="POST" onsubmit="return confirm('Delete this quote?')" style="display:inline;margin-left:4px;">
              <input type="hidden" name="action" value="quote_delete"/>
              <input type="hidden" name="quote_id" value="<?= htmlspecialchars($qid) ?>"/>
              <button type="submit" class="btn btn-red btn-sm">Delete</button>
            </form>
          </td>
        </tr>
        <?php if (!empty($q['notes'])): ?>
        <tr class="notes-row"><td colspan="8"><em><?= htmlspecialchars($q['notes']) ?></em></td></tr>
        <?php endif; ?>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>

    <?php elseif ($activeTab === 'contacts'): ?>
    <!-- ===== CONTACTS TAB ===== -->
    <div class="stats">
      <div class="stat-card"><div class="num"><?= count($contacts) ?></div><div class="lbl">Total Contacts</div></div>
      <div class="stat-card"><div class="num"><?= $newContacts ?></div><div class="lbl">New</div></div>
      <div class="stat-card"><div class="num"><?= count(array_filter($contacts, fn($c) => ($c['status']??'') === 'replied')) ?></div><div class="lbl">Replied</div></div>
      <div class="stat-card"><div class="num"><?= count(array_filter($contacts, fn($c) => ($c['status']??'') === 'closed')) ?></div><div class="lbl">Closed</div></div>
    </div>
    <?php if (empty($contacts)): ?>
    <div class="empty-state"><p>No contact submissions yet. Messages sent via the Contact page will appear here.</p></div>
    <?php else: ?>
    <div class="table-wrap">
      <div class="table-header"><h2>Contact Submissions</h2></div>
      <table>
        <thead><tr><th>Date</th><th>Name</th><th>Contact</th><th>Type</th><th>Message</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($contacts as $c):
          $cs = $c['status'] ?? 'new';
          $cid = $c['id'] ?? '';
        ?>
        <tr>
          <td style="color:#888;font-size:12px;white-space:nowrap;"><?= date('M j, Y', strtotime($c['date'] ?? 'now')) ?></td>
          <td><div class="prod-name"><?= htmlspecialchars($c['name'] ?? '—') ?></div><div class="prod-id"><?= htmlspecialchars($cid) ?></div></td>
          <td style="font-size:12px;color:#555;"><?= htmlspecialchars($c['email'] ?? '') ?><br><?= htmlspecialchars($c['phone'] ?? '') ?></td>
          <td><span class="cat-badge" style="background:#f0f0f0;color:#555;"><?= htmlspecialchars(ucwords(str_replace('_', ' ', $c['type'] ?? 'general'))) ?></span></td>
          <td style="font-size:12px;color:#555;max-width:260px;"><?= htmlspecialchars(substr($c['message'] ?? '', 0, 100)) ?><?= strlen($c['message']??'') > 100 ? '…' : '' ?></td>
          <td><span class="q-status q-<?= htmlspecialchars($cs) ?>"><?= ucfirst($cs) ?></span></td>
          <td>
            <form method="POST" style="display:inline-flex;align-items:center;gap:6px;">
              <input type="hidden" name="action" value="contact_status"/>
              <input type="hidden" name="contact_id" value="<?= htmlspecialchars($cid) ?>"/>
              <select name="status" class="status-select">
                <option value="new"     <?= $cs==='new'     ?'selected':'' ?>>New</option>
                <option value="replied" <?= $cs==='replied' ?'selected':'' ?>>Replied</option>
                <option value="closed"  <?= $cs==='closed'  ?'selected':'' ?>>Closed</option>
              </select>
              <button type="submit" class="btn btn-outline btn-sm">Save</button>
            </form>
            <form method="POST" onsubmit="return confirm('Delete this contact?')" style="display:inline;margin-left:4px;">
              <input type="hidden" name="action" value="contact_delete"/>
              <input type="hidden" name="contact_id" value="<?= htmlspecialchars($cid) ?>"/>
              <button type="submit" class="btn btn-red btn-sm">Delete</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>

    <?php elseif ($activeTab === 'dtf'): ?>
    <!-- ===== DTF PIPELINE TAB ===== -->
    <?php
      $dtfOverdue = count(array_filter($dtfOrders, fn($d) =>
        !empty($d['due_date']) && ($d['stage']??'') !== 'shipped' && strtotime($d['due_date']) < time()
      ));
    ?>
    <div class="stats">
      <div class="stat-card"><div class="num"><?= count($dtfOrders) ?></div><div class="lbl">Total Orders</div></div>
      <div class="stat-card"><div class="num"><?= count(array_filter($dtfOrders, fn($d) => ($d['stage']??'') === 'new_order')) ?></div><div class="lbl">New</div></div>
      <div class="stat-card"><div class="num"><?= count(array_filter($dtfOrders, fn($d) => in_array($d['stage']??'', ['artwork_approval','ready_to_print']))) ?></div><div class="lbl">In Progress</div></div>
      <div class="stat-card"><div class="num" style="<?= $dtfOverdue > 0 ? 'color:var(--red)' : '' ?>"><?= $dtfOverdue ?></div><div class="lbl">Overdue</div></div>
    </div>

    <div class="kanban">
      <?php
      $stages = [
        'new_order'        => 'New Order',
        'artwork_approval' => 'Artwork Approval',
        'ready_to_print'   => 'Ready to Print',
        'shipped'          => 'Shipped',
      ];
      foreach ($stages as $stageKey => $stageLabel):
        $stageOrders = array_filter($dtfOrders, fn($d) => ($d['stage']??'new_order') === $stageKey);
      ?>
      <div class="kanban-col">
        <div class="kanban-header">
          <?= htmlspecialchars($stageLabel) ?>
          <span class="kanban-count"><?= count($stageOrders) ?></span>
        </div>
        <div class="kanban-cards">
          <?php if (empty($stageOrders)): ?>
          <div class="kanban-empty">No orders</div>
          <?php endif; ?>
          <?php foreach ($stageOrders as $d):
            $did = $d['id'] ?? '';
          ?>
          <?php
            $dueDate  = $d['due_date'] ?? '';
            $dueCls   = ''; $dueLabel = '';
            if ($dueDate && $stageKey !== 'shipped') {
                $ts   = strtotime($dueDate);
                $diff = $ts - time();
                if ($diff < 0)          { $dueCls = 'overdue';  $dueLabel = 'OVERDUE: ' . date('M j', $ts); }
                elseif ($diff < 172800) { $dueCls = 'due-soon'; $dueLabel = 'Due ' . date('M j', $ts); }
                else                    { $dueCls = 'on-track';  $dueLabel = 'Due ' . date('M j', $ts); }
            }
          ?>
          <div class="kanban-card">
            <div style="display:flex;align-items:center;gap:6px;margin-bottom:4px;">
              <div class="kanban-card-id" style="margin:0;"><?= htmlspecialchars($did) ?></div>
              <span class="source-badge <?= ($d['source']??'manual') !== 'manual' ? 'source-order' : 'source-manual' ?>">
                <?= ($d['source']??'manual') !== 'manual' ? 'Web' : 'Manual' ?>
              </span>
            </div>
            <?php if ($dueLabel): ?><div class="dtf-due <?= $dueCls ?>"><?= htmlspecialchars($dueLabel) ?></div><?php endif; ?>
            <div class="kanban-card-name"><?= htmlspecialchars($d['customer_name'] ?? '—') ?></div>
            <div class="kanban-card-meta">
              <?= htmlspecialchars($d['garment_type'] ?? '') ?>
              <?php if (!empty($d['print_type'])): ?> · <?= htmlspecialchars($d['print_type']) ?><?php endif; ?>
              &nbsp;·&nbsp; Qty <?= intval($d['qty'] ?? 0) ?>
            </div>
            <?php if (!empty($d['sizes_breakdown'])): ?>
            <div class="kanban-card-meta" style="font-size:11px;color:#aaa;"><?= htmlspecialchars($d['sizes_breakdown']) ?></div>
            <?php endif; ?>
            <?php if (!empty($d['print_location'])): ?>
            <div class="kanban-card-meta" style="font-size:11px;"><?= htmlspecialchars($d['print_location']) ?></div>
            <?php endif; ?>
            <?php if (!empty($d['customer_email'])): ?>
            <div class="kanban-card-meta"><?= htmlspecialchars($d['customer_email']) ?></div>
            <?php endif; ?>
            <?php if (!empty($d['price_charged'])): ?>
            <div class="kanban-card-meta" style="font-weight:600;color:var(--gold);">
              $<?= htmlspecialchars($d['price_charged']) ?>
              <?php if (!empty($d['production_cost'])): ?>
              <span style="font-weight:400;color:#aaa;font-size:11px;">&nbsp;(cost $<?= htmlspecialchars($d['production_cost']) ?>)</span>
              <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if (!empty($d['artwork'])):
              $artExt   = strtolower(pathinfo($d['artwork'], PATHINFO_EXTENSION));
              $isImgArt = in_array($artExt, ['png','jpg','jpeg','gif','webp']);
            ?>
            <div style="margin:6px 0;">
              <?php if ($isImgArt): ?>
              <a href="../<?= htmlspecialchars($d['artwork']) ?>" target="_blank" rel="noopener">
                <img src="../<?= htmlspecialchars($d['artwork']) ?>" alt="Design preview" style="max-width:100%;max-height:140px;border-radius:4px;border:1px solid #333;display:block;margin-bottom:4px;object-fit:contain;background:#111;"/>
              </a>
              <?php endif; ?>
              <a href="../<?= htmlspecialchars($d['artwork']) ?>" download class="dtf-artwork-link">
                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                <?= htmlspecialchars($d['artwork_name'] ?? 'Download Artwork') ?>
              </a>
            </div>
            <?php elseif ($cardThumb = (isSafeImgPath($d['thumb'] ?? '') ? $d['thumb'] : ($orderThumbs[$d['web_order_id'] ?? ''] ?? ''))): ?>
            <div style="margin:6px 0;">
              <img src="../<?= htmlspecialchars($cardThumb) ?>" alt="Product" style="max-width:100%;max-height:140px;border-radius:4px;border:1px solid #333;display:block;object-fit:contain;background:#111;"/>
            </div>
            <?php endif; ?>
            <?php
              $wo       = $ordersById[$d['web_order_id'] ?? ''] ?? null;
              $custNote = cleanCustomerNote(($d['customer_notes'] ?? '') !== '' ? $d['customer_notes'] : ($wo['notes'] ?? ''));
              $shipTo   = ($d['ship_to'] ?? '') !== '' ? $d['ship_to'] : vp_format_address($wo['customer']['address'] ?? []);
              $isWeb    = ($d['source'] ?? 'manual') !== 'manual';
              $pfs      = orderPrintFiles($wo['items'] ?? [], $d['print_files'] ?? [], $productDesignById);
            ?>
            <?php if ($custNote !== ''): ?>
            <div class="dtf-cust-note"><span class="dtf-label">Customer note</span><?= htmlspecialchars($custNote) ?></div>
            <?php endif; ?>
            <?php if ($shipTo !== ''): ?>
            <div class="dtf-shipto"><span class="dtf-label">Ship to</span><?= htmlspecialchars($shipTo) ?></div>
            <?php endif; ?>
            <?php if ($pfs || $isWeb): ?>
            <div class="dtf-print-files">
              <span class="dtf-label">Print files</span>
              <?php foreach ($pfs as $pf): ?>
              <a class="dtf-pf" href="<?= htmlspecialchars($pf['url']) ?>" download="<?= htmlspecialchars($pf['name']) ?>" title="Download <?= htmlspecialchars($pf['name']) ?>">
                <img src="<?= htmlspecialchars($pf['thumb']) ?>" alt="" loading="lazy"/>
                <span><?= htmlspecialchars($pf['label']) ?></span>
                <span class="dtf-pf-dl">&darr; PNG</span>
              </a>
              <?php endforeach; ?>
              <?php if (!$pfs): ?>
              <div class="dtf-pf-none">No print-ready file saved for this order<?= !empty($d['artwork']) ? ' — only the small mockup preview above' : '' ?>. Ask the customer for their artwork.</div>
              <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if (!empty($d['notes']) || $wo): ?>
            <details class="dtf-details">
              <summary>Order details</summary>
              <?php if ($wo): ?>
                <?php if (!empty($wo['customer']['phone'])): ?><div>Phone: <?= htmlspecialchars($wo['customer']['phone']) ?></div><?php endif; ?>
                <ul>
                <?php foreach (($wo['items'] ?? []) as $it): ?>
                  <li><?= htmlspecialchars($it['name'] ?? 'Item') ?><?= !empty($it['color']) ? ' (' . htmlspecialchars($it['color']) . ')' : '' ?>
                    — Size <?= htmlspecialchars($it['size'] ?? '?') ?> &times;<?= (int)($it['qty'] ?? 1) ?>
                    <?php if (!empty($it['garment'])): ?><br><span style="color:#999;"><?= htmlspecialchars($it['garment']) ?></span><?php endif; ?>
                  </li>
                <?php endforeach; ?>
                </ul>
                <div>Total: $<?= number_format((float)($wo['total'] ?? 0), 2) ?> · <a href="dashboard.php?tab=orders#order-<?= htmlspecialchars(rawurlencode($wo['id'])) ?>" style="color:var(--gold);">Open in Orders</a></div>
              <?php endif; ?>
              <?php if (!empty($d['notes'])): ?><pre><?= htmlspecialchars($d['notes']) ?></pre><?php endif; ?>
            </details>
            <?php endif; ?>
            <div class="kanban-card-foot">
              <form method="POST" style="display:inline-flex;align-items:center;gap:4px;">
                <input type="hidden" name="action" value="dtf_status"/>
                <input type="hidden" name="order_id" value="<?= htmlspecialchars($did) ?>"/>
                <select name="stage" class="status-select" style="font-size:11px;padding:3px 6px;">
                  <?php foreach ($stages as $sk => $sl): ?>
                  <option value="<?= $sk ?>" <?= $stageKey===$sk?'selected':'' ?>><?= htmlspecialchars($sl) ?></option>
                  <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-outline btn-sm">Move</button>
              </form>
              <button class="btn btn-outline btn-sm" onclick='openDtfEditModal(<?= htmlspecialchars(json_encode($d), ENT_QUOTES) ?>)'>Edit</button>
              <form method="POST" onsubmit="return confirm('Delete order?')" style="display:inline;">
                <input type="hidden" name="action" value="dtf_delete"/>
                <input type="hidden" name="order_id" value="<?= htmlspecialchars($did) ?>"/>
                <button type="submit" class="btn btn-red btn-sm">✕</button>
              </form>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>

    <!-- DTF Order Modal (new + edit) -->
    <div class="modal-overlay" id="dtfModalOverlay">
      <div class="modal" style="max-width:640px;">
        <div class="modal-head">
          <h3 id="dtfModalTitle">New DTF Order</h3>
          <button class="modal-close" onclick="closeDtfModal()">&times;</button>
        </div>
        <div class="modal-body">
          <form method="POST" id="dtfForm" enctype="multipart/form-data">
            <input type="hidden" name="action"   id="dtfFormAction" value="dtf_add"/>
            <input type="hidden" name="order_id" id="dtfOrderId"    value=""/>
            <div class="form-row">
              <div class="form-group">
                <label>Customer Name *</label>
                <input type="text" name="customer_name" id="dtfCustName" required placeholder="Full name"/>
              </div>
              <div class="form-group">
                <label>Phone</label>
                <input type="text" name="customer_phone" id="dtfCustPhone" placeholder="555-000-0000"/>
              </div>
            </div>
            <div class="form-row">
              <div class="form-group">
                <label>Email</label>
                <input type="email" name="customer_email" id="dtfCustEmail" placeholder="customer@email.com"/>
              </div>
              <div class="form-group">
                <label>Due Date</label>
                <input type="date" name="due_date" id="dtfDueDate"/>
              </div>
            </div>
            <div class="form-row">
              <div class="form-group">
                <label>Garment Type</label>
                <input type="text" name="garment_type" id="dtfGarment" placeholder="T-Shirt, Hoodie…"/>
              </div>
              <div class="form-group">
                <label>Print Type</label>
                <select name="print_type" id="dtfPrintType" style="width:100%;border:1px solid #ddd;padding:10px 12px;font-size:13px;font-family:'DM Sans',sans-serif;border-radius:2px;color:#111;">
                  <option value="">— Select —</option>
                  <option value="Full Color">Full Color</option>
                  <option value="White Ink">White Ink</option>
                  <option value="Specialty">Specialty</option>
                </select>
              </div>
            </div>
            <div class="form-row">
              <div class="form-group">
                <label>Total Quantity *</label>
                <input type="number" name="qty" id="dtfQty" required min="1" value="1"/>
              </div>
              <div class="form-group">
                <label>Print Location</label>
                <input type="text" name="print_location" id="dtfPrintLocation" placeholder="Full Front, Left Chest…"/>
              </div>
            </div>
            <div class="form-group">
              <label>Size Breakdown <span style="font-weight:300;text-transform:none;">(e.g. S:2, M:5, L:3)</span></label>
              <input type="text" name="sizes_breakdown" id="dtfSizes" placeholder="S:2, M:5, L:3, XL:2"/>
            </div>
            <div class="form-row">
              <div class="form-group">
                <label>Price Charged</label>
                <input type="text" name="price_charged" id="dtfPriceCharged" placeholder="150.00"/>
              </div>
              <div class="form-group">
                <label>Production Cost</label>
                <input type="text" name="production_cost" id="dtfProdCost" placeholder="45.00"/>
              </div>
            </div>
            <div class="form-group" id="dtfStageGroup" style="display:none;">
              <label>Stage</label>
              <select name="stage" id="dtfStage" style="width:100%;border:1px solid #ddd;padding:10px 12px;font-size:13px;font-family:'DM Sans',sans-serif;border-radius:2px;color:#111;">
                <option value="new_order">New Order</option>
                <option value="artwork_approval">Artwork Approval</option>
                <option value="ready_to_print">Ready to Print</option>
                <option value="shipped">Shipped</option>
              </select>
            </div>
            <div class="form-group">
              <label>Artwork File <span style="font-weight:300;text-transform:none;">(PNG, JPG, PDF, AI, EPS, SVG)</span></label>
              <div class="img-upload-area" style="padding:12px;">
                <input type="file" name="artwork" id="dtfArtworkFile" accept=".png,.jpg,.jpeg,.pdf,.ai,.eps,.svg" onchange="dtfPreviewArtwork(this)"/>
                <svg viewBox="0 0 24 24"><polyline points="16 16 12 12 8 16"/><line x1="12" y1="12" x2="12" y2="21"/><path d="M20.39 18.39A5 5 0 0018 9h-1.26A8 8 0 103 16.3"/></svg>
                <p style="margin:0;font-size:12px;color:#aaa;">Click to attach artwork file</p>
              </div>
              <div id="dtfArtworkPreview" style="display:none;margin-top:8px;padding:8px 12px;background:#f5f5f5;border-radius:3px;font-size:12px;color:#555;align-items:center;gap:8px;">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                <span id="dtfArtworkName"></span>
              </div>
              <div id="dtfExistingArtwork" style="display:none;margin-top:6px;font-size:12px;color:#888;">
                Current: <a id="dtfExistingArtworkLink" href="#" download class="dtf-artwork-link"></a>
                <span style="color:#aaa;">&nbsp;(upload new file to replace)</span>
              </div>
            </div>
            <div class="form-group">
              <label>Notes</label>
              <textarea name="notes" id="dtfNotes" rows="3" placeholder="Colors, special instructions, deadline details…" style="width:100%;border:1px solid #ddd;padding:8px;border-radius:2px;font-family:'DM Sans',sans-serif;font-size:13px;resize:vertical;"></textarea>
            </div>
            <div class="modal-foot" style="padding:0;margin-top:8px;">
              <button type="button" class="btn btn-outline" onclick="closeDtfModal()">Cancel</button>
              <button type="submit" class="btn btn-gold" id="dtfSubmitBtn">Create Order</button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <?php elseif ($activeTab === 'slips'): ?>
    <!-- ===== PACKING SLIPS TAB ===== -->
    <?php
      // Paid orders only — quote orders (process-order.php) are never paid online
      $slipOrders = array_slice(array_values(array_filter($orders, fn($o) =>
        !empty($o['id']) && (!empty($o['paid']) || strpos($o['notes'] ?? '', 'Paid via Stripe.') !== false)
      )), 0, 150);
      $slipStatus = [];
      $slipError  = '';
      try {
        require_once __DIR__ . '/../packing-slip/src/PackingSlip.php';
        $slipStatus = (new PackingSlip())->status();
      } catch (\Throwable $e) {
        $slipError = $e->getMessage();
      }
      $unprinted = count(array_filter($slipOrders, fn($o) => empty($slipStatus[$o['id']]['printed_at'])));
    ?>
    <?php if ($slipError): ?>
    <div class="flash flash-warning">Packing slip module could not load: <?= htmlspecialchars($slipError) ?></div>
    <?php endif; ?>
    <div class="stats">
      <div class="stat-card"><div class="num"><?= count($slipOrders) ?></div><div class="lbl">Paid Orders</div></div>
      <div class="stat-card"><div class="num"><?= $unprinted ?></div><div class="lbl">Not Printed</div></div>
      <div class="stat-card"><div class="num"><?= count($slipOrders) - $unprinted ?></div><div class="lbl">Printed</div></div>
    </div>
    <?php if (empty($slipOrders)): ?>
    <div class="empty-state"><p>No paid orders yet. A packing slip is created automatically when an order is paid.</p></div>
    <?php else: ?>
    <form method="POST" action="packing-slips.php" target="_blank" id="slipPrintForm">
      <input type="hidden" name="action" value="print"/>
      <div class="table-wrap">
        <div class="table-header" style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;">
          <h2>Recent Paid Orders</h2>
          <div style="display:flex;gap:8px;">
            <button type="submit" class="btn btn-outline btn-sm" onclick="setTimeout(()=>location.reload(),1500)">Print Selected</button>
            <button type="submit" name="all_unprinted" value="1" class="btn btn-gold btn-sm" <?= $unprinted ? '' : 'disabled' ?> onclick="setTimeout(()=>location.reload(),1500)">Print All Unprinted (<?= $unprinted ?>)</button>
          </div>
        </div>
        <table>
          <thead><tr>
            <th style="width:30px;"><input type="checkbox" onclick="document.querySelectorAll('.slip-cb').forEach(c=>c.checked=this.checked)"/></th>
            <th>Order</th><th>Date</th><th>Customer</th><th>Items</th><th>Slip</th><th>Printed</th><th>Actions</th>
          </tr></thead>
          <tbody>
          <?php foreach ($slipOrders as $o):
            $st = $slipStatus[$o['id']] ?? [];
            $itemCount = array_sum(array_map(fn($i) => (int)($i['qty'] ?? 1), $o['items'] ?? []));
          ?>
            <tr>
              <td><input type="checkbox" class="slip-cb" name="ids[]" value="<?= htmlspecialchars($o['id']) ?>"/></td>
              <td><strong><?= htmlspecialchars($o['id']) ?></strong></td>
              <td><?= !empty($o['date']) ? date('M j, g:i A', strtotime($o['date'])) : '' ?></td>
              <td><?= htmlspecialchars($o['customer']['name'] ?? '') ?></td>
              <td><?= $itemCount ?></td>
              <td><?= !empty($st['generated_at']) ? 'Created' : '<span style="color:#aaa;">Not yet</span>' ?></td>
              <td><?= !empty($st['printed_at'])
                    ? '<span style="color:#1e7e45;font-weight:600;">&#10003; ' . date('M j', strtotime($st['printed_at'])) . '</span>'
                    : '<span style="color:#9a5c00;font-weight:600;">No</span>' ?></td>
              <td style="white-space:nowrap;">
                <a class="btn btn-outline btn-sm" href="packing-slips.php?action=view&amp;id=<?= urlencode($o['id']) ?>" target="_blank">View / Print</a>
                <button type="submit" form="slipAct" class="btn btn-outline btn-sm" onclick="slipAct('regenerate','<?= htmlspecialchars($o['id']) ?>',0)">Regenerate</button>
                <button type="submit" form="slipAct" class="btn btn-outline btn-sm" onclick="slipAct('printed','<?= htmlspecialchars($o['id']) ?>',<?= empty($st['printed_at']) ? 1 : 0 ?>)"><?= empty($st['printed_at']) ? 'Mark Printed' : 'Mark Not Printed' ?></button>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </form>
    <!-- Separate form for per-row actions (forms can't nest) -->
    <form method="POST" action="packing-slips.php" id="slipAct">
      <input type="hidden" name="action" id="slipActAction"/>
      <input type="hidden" name="id" id="slipActId"/>
      <input type="hidden" name="printed" id="slipActPrinted"/>
    </form>
    <script>
    function slipAct(action, id, printed) {
      document.getElementById('slipActAction').value  = action;
      document.getElementById('slipActId').value      = id;
      document.getElementById('slipActPrinted').value = printed ? '1' : '';
    }
    </script>
    <?php endif; ?>

    <?php elseif ($activeTab === 'carolina'): ?>
    <!-- ===== CAROLINA MADE TAB ===== -->
    <div class="stats">
      <div class="stat-card"><div class="num"><?= number_format($carolinaMeta['product_count'] ?? 0) ?></div><div class="lbl">Products Synced</div></div>
      <div class="stat-card"><div class="num" style="font-size:20px;"><?= $carolinaMeta['last_full_sync'] ? date('M j', strtotime($carolinaMeta['last_full_sync'])) : '—' ?></div><div class="lbl">Last Full Sync</div></div>
      <div class="stat-card"><div class="num" style="font-size:20px;"><?= $carolinaMeta['last_price_sync'] ? date('M j', strtotime($carolinaMeta['last_price_sync'])) : '—' ?></div><div class="lbl">Last Price Sync</div></div>
      <div class="stat-card"><div class="num" style="font-size:20px;"><?= $carolinaMeta['last_inventory_sync'] ? date('M j', strtotime($carolinaMeta['last_inventory_sync'])) : '—' ?></div><div class="lbl">Last Inventory Sync</div></div>
    </div>

    <!-- Settings Panel -->
    <div class="cm-card" style="margin-bottom:20px;">
      <div class="cm-card-head">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 00.33 1.82l.06.06a2 2 0 010 2.83l-.06.06a2 2 0 01-2.83 0l-.06-.06a1.65 1.65 0 00-1.82-.33 1.65 1.65 0 00-1 1.51V21a2 2 0 01-4 0v-.09A1.65 1.65 0 009 19.4a1.65 1.65 0 00-1.82.33l-.06.06a2 2 0 01-2.83-2.83l.06-.06A1.65 1.65 0 004.68 15a1.65 1.65 0 00-1.51-1H3a2 2 0 010-4h.09A1.65 1.65 0 004.6 9a1.65 1.65 0 00-.33-1.82l-.06-.06a2 2 0 012.83-2.83l.06.06A1.65 1.65 0 009 4.68a1.65 1.65 0 001-1.51V3a2 2 0 014 0v.09a1.65 1.65 0 001 1.51 1.65 1.65 0 001.82-.33l.06-.06a2 2 0 012.83 2.83l-.06.06A1.65 1.65 0 0019.4 9a1.65 1.65 0 001.51 1H21a2 2 0 010 4h-.09a1.65 1.65 0 00-1.51 1z"/></svg>
        Connection Settings
      </div>
      <div class="cm-card-body">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:16px;">
          <div class="form-group" style="margin:0;">
            <label>Carolina Made Username</label>
            <input type="text" id="cmUsername" placeholder="PromoStandards username" style="width:100%;border:1px solid #ddd;padding:8px 10px;border-radius:2px;font-size:13px;"/>
          </div>
          <div class="form-group" style="margin:0;">
            <label>Password</label>
            <input type="password" id="cmPassword" placeholder="PromoStandards password" style="width:100%;border:1px solid #ddd;padding:8px 10px;border-radius:2px;font-size:13px;"/>
          </div>
        </div>
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
          <button class="btn btn-gold" onclick="cmSaveConfig()">Save Credentials</button>
          <button class="btn btn-outline" onclick="cmTestConnection()">Test Connection</button>
          <span id="cmTestResult" style="font-size:13px;color:#888;"></span>
        </div>
        <div style="margin-top:16px;background:#f9f9f9;border:1px solid #eee;border-radius:2px;padding:12px;">
          <div style="font-size:10px;letter-spacing:1.5px;text-transform:uppercase;color:#888;font-weight:700;margin-bottom:8px;">Live Endpoints</div>
          <?php foreach ([
            'productData.php' => 'Product Data',
            'pricing.php'     => 'Pricing',
            'mediaContent.php'=> 'Media Content',
            'inventory.php'   => 'Inventory',
          ] as $ep => $label): ?>
          <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px;">
            <span style="font-size:11px;color:#aaa;min-width:100px;"><?= $label ?></span>
            <code style="font-size:11px;color:#555;">https://promostandards.carolinamade.com/cgi-bin/ws/<?= $ep ?></code>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <!-- Sync Controls -->
    <div class="cm-card" style="margin-bottom:20px;">
      <div class="cm-card-head">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0114.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0020.49 15"/></svg>
        Sync Controls
      </div>
      <div class="cm-card-body">
        <div id="cmSyncStatus" style="font-size:13px;color:#888;margin-bottom:14px;">
          <?php if ($carolinaMeta['last_full_sync'] ?? false): ?>
          Last full sync: <strong><?= date('M j, Y g:i A', strtotime($carolinaMeta['last_full_sync'])) ?></strong> &nbsp;·&nbsp; <?= number_format($carolinaMeta['product_count'] ?? 0) ?> products
          <?php else: ?>
          No sync run yet. Click <strong>Full Sync</strong> to pull all Carolina Made products.
          <?php endif; ?>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
          <button class="btn btn-gold" onclick="cmSync('sync_full')">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="23 4 23 10 17 10"/><path d="M1 14l4.64 4.36A9 9 0 0020.49 15"/></svg>
            Full Sync
          </button>
          <button class="btn btn-outline" onclick="cmSync('sync_prices')">Update Prices</button>
          <button class="btn btn-outline" onclick="cmSync('sync_inventory')">Update Inventory</button>
          <span id="cmSyncResult" style="font-size:13px;color:#888;"></span>
        </div>
        <div id="cmProgress" style="display:none;margin-top:12px;">
          <div style="background:#f0f0f0;border-radius:2px;height:6px;overflow:hidden;">
            <div id="cmProgressBar" style="height:100%;background:var(--gold);width:0%;transition:width 0.3s;"></div>
          </div>
          <div id="cmProgressText" style="font-size:12px;color:#888;margin-top:6px;"></div>
        </div>
      </div>
    </div>

    <!-- Catalog Browser — on-demand, no full sync required -->
    <div class="cm-card">
      <div class="cm-card-head" style="justify-content:space-between;">
        <span style="display:flex;align-items:center;gap:8px;">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/></svg>
          Product Catalog
          <span style="font-size:10px;font-weight:400;color:#aaa;text-transform:none;letter-spacing:0;">— click any row to load details</span>
        </span>
        <div style="display:flex;gap:8px;align-items:center;">
          <input type="text" id="cmSearch" placeholder="Filter by product ID…" style="border:1px solid #ddd;padding:6px 10px;border-radius:2px;font-size:12px;width:180px;" oninput="cmSearchDebounce()"/>
          <button class="btn btn-outline btn-sm" onclick="cmLoadIds(1)">Load IDs</button>
        </div>
      </div>

      <!-- Detail drawer — shown when a product row is clicked -->
      <div id="cmDetailDrawer" style="display:none;border-bottom:1px solid #e8e8e8;background:#fafafa;padding:20px 24px;">
        <div id="cmDetailContent"></div>
      </div>

      <div id="cmCatalogWrap">
        <div class="empty-state" style="padding:40px;">
          <p>Click <strong>Load IDs</strong> to fetch the product list from Carolina Made.<br>
          <small style="color:#aaa;">This loads only the ID list (~2,689 items) — no bulk download.</small></p>
        </div>
      </div>
      <div id="cmPagination" style="display:flex;align-items:center;justify-content:space-between;padding:12px 20px;border-top:1px solid #eee;font-size:12px;color:#888;"></div>
    </div>

    <script>
    (function() {
      let cmPage = 1, cmQuery = '', cmDebounceTimer = null;

      window.cmSearchDebounce = function() {
        clearTimeout(cmDebounceTimer);
        cmDebounceTimer = setTimeout(() => { cmQuery = document.getElementById('cmSearch').value; cmPage = 1; cmLoadIds(1); }, 350);
      };

      window.cmLoadIds = function(page) {
        if (page) cmPage = page;
        const wrap = document.getElementById('cmCatalogWrap');
        wrap.innerHTML = '<div style="padding:24px;text-align:center;color:#aaa;font-size:13px;">Loading product IDs…</div>';
        document.getElementById('cmDetailDrawer').style.display = 'none';
        fetch('../carolina-sync.php?action=ids&page=' + cmPage + '&q=' + encodeURIComponent(cmQuery))
          .then(r => r.json()).then(data => {
            if (data.error) { wrap.innerHTML = `<div class="empty-state" style="padding:40px;"><p>Error: ${data.error}</p></div>`; return; }
            if (!data.ids || data.ids.length === 0) { wrap.innerHTML = '<div class="empty-state" style="padding:40px;"><p>No product IDs found.</p></div>'; return; }
            let html = '<table style="width:100%;"><thead><tr><th>Product ID</th><th>Name</th><th>Price</th><th>Colors</th><th>Sizes</th><th></th></tr></thead><tbody>';
            data.ids.forEach(id => {
              html += `<tr class="cm-id-row" style="cursor:pointer;" onclick="cmLoadProduct('${id}', this)">
                <td style="font-family:monospace;font-size:12px;color:#555;">${id}</td>
                <td id="cmName_${id}" style="color:#aaa;font-size:12px;">click to load</td>
                <td id="cmPrice_${id}" style="font-size:12px;color:#888;">—</td>
                <td id="cmColors_${id}" style="font-size:11px;color:#888;">—</td>
                <td id="cmSizes_${id}" style="font-size:11px;color:#888;">—</td>
                <td><button class="btn btn-outline btn-sm" onclick="event.stopPropagation();cmImportOne('${id}')">Import</button></td>
              </tr>`;
            });
            html += '</tbody></table>';
            wrap.innerHTML = html;
            // Pagination
            let phtml = `<span>${data.total.toLocaleString()} products</span><div style="display:flex;gap:4px;flex-wrap:wrap;">`;
            for (let i = 1; i <= data.pages; i++) {
              if (data.pages > 10 && Math.abs(i - cmPage) > 2 && i !== 1 && i !== data.pages) { if (i === 2 || i === data.pages - 1) phtml += '<span style="padding:4px;">…</span>'; continue; }
              phtml += `<button onclick="cmLoadIds(${i})" style="padding:4px 9px;border:1px solid ${i===cmPage?'var(--gold)':'#ddd'};background:${i===cmPage?'var(--gold)':'#fff'};color:${i===cmPage?'#000':'#555'};border-radius:2px;cursor:pointer;font-size:11px;">${i}</button>`;
            }
            phtml += '</div>';
            document.getElementById('cmPagination').innerHTML = phtml;
          }).catch(e => { wrap.innerHTML = `<div class="empty-state" style="padding:40px;"><p>Request failed: ${e.message}</p></div>`; });
      };

      window.cmLoadProduct = function(id, row) {
        const drawer = document.getElementById('cmDetailDrawer');
        const content = document.getElementById('cmDetailContent');
        // Toggle off if already showing this product
        if (drawer.dataset.id === id && drawer.style.display !== 'none') { drawer.style.display = 'none'; drawer.dataset.id = ''; return; }
        drawer.dataset.id = id;
        drawer.style.display = 'block';
        content.innerHTML = '<div style="color:#aaa;font-size:13px;">Fetching product ' + id + ' from Carolina Made…</div>';
        fetch('../carolina-sync.php?action=product&id=' + encodeURIComponent(id))
          .then(r => r.json()).then(data => {
            if (data.error) { content.innerHTML = `<span style="color:#e05555;">Error: ${data.error}</span>`; return; }
            const p = data.product;
            // Populate the row cells too
            const nameEl = document.getElementById('cmName_' + id);
            if (nameEl) { nameEl.textContent = p.name || id; nameEl.style.color = '#111'; nameEl.style.fontWeight = '600'; }
            const priceEl = document.getElementById('cmPrice_' + id);
            if (priceEl) { priceEl.textContent = p.price || '—'; priceEl.style.color = '#333'; priceEl.style.fontWeight = '600'; }
            const colorsEl = document.getElementById('cmColors_' + id);
            if (colorsEl) colorsEl.textContent = (p.colors||[]).slice(0,5).join(', ') + ((p.colors||[]).length>5?'…':'');
            const sizesEl = document.getElementById('cmSizes_' + id);
            if (sizesEl) sizesEl.textContent = (p.sizes||[]).join(', ');
            // Detail view
            const img = p.image ? `<img src="${p.image}" style="width:80px;height:80px;object-fit:cover;border-radius:3px;border:1px solid #eee;flex-shrink:0;" onerror="this.style.display='none'"/>` : '';
            content.innerHTML = `
              <div style="display:flex;gap:20px;align-items:flex-start;">
                ${img}
                <div style="flex:1;">
                  <div style="font-size:16px;font-weight:700;margin-bottom:4px;">${p.name||id}</div>
                  <div style="font-size:12px;color:#888;margin-bottom:10px;">${p.description||''}</div>
                  <div style="display:flex;gap:24px;flex-wrap:wrap;font-size:13px;">
                    <span><strong>Price:</strong> ${p.price||'—'}</span>
                    <span><strong>Colors:</strong> ${(p.colors||[]).join(', ')||'—'}</span>
                    <span><strong>Sizes:</strong> ${(p.sizes||[]).join(', ')||'—'}</span>
                  </div>
                </div>
                <button class="btn btn-gold btn-sm" onclick="cmImportOne('${id}')">Import to Shop</button>
              </div>`;
          }).catch(e => { content.innerHTML = `<span style="color:#e05555;">Request failed: ${e.message}</span>`; });
      };

      window.cmImportOne = function(id) {
        fetch('../carolina-sync.php?action=product&id=' + encodeURIComponent(id))
          .then(r => r.json()).then(data => {
            if (data.error || !data.product) { alert('Could not load product data: ' + (data.error||'unknown error')); return; }
            const fd = new FormData(); fd.append('action', 'import'); fd.append('ids[]', id);
            return fetch('../carolina-sync.php', { method:'POST', body:fd });
          }).then(r => r && r.json()).then(d => {
            if (!d) return;
            if (d.ok) alert(d.imported > 0 ? 'Product imported to your shop!' : 'Product is already in your shop.');
            else alert('Import error: ' + (d.error||'unknown'));
          }).catch(e => alert('Error: ' + e.message));
      };

      window.cmSaveConfig = function() {
        const u = document.getElementById('cmUsername').value.trim();
        const p = document.getElementById('cmPassword').value.trim();
        if (!u || !p) { alert('Enter username and password'); return; }
        const fd = new FormData();
        fd.append('action', 'save_config'); fd.append('username', u); fd.append('password', p);
        fetch('../carolina-sync.php', { method:'POST', body:fd })
          .then(r => r.json()).then(d => {
            document.getElementById('cmTestResult').textContent = d.ok ? '✓ Credentials saved' : '✗ ' + d.error;
            document.getElementById('cmTestResult').style.color = d.ok ? '#1e7e45' : '#e05555';
          });
      };

      window.cmTestConnection = function() {
        const el = document.getElementById('cmTestResult');
        el.textContent = 'Testing…'; el.style.color = '#888';
        fetch('../carolina-sync.php?action=test')
          .then(r => r.json()).then(d => {
            if (d.ok) { el.textContent = `✓ Connected — ${d.product_count.toLocaleString()} products available`; el.style.color = '#1e7e45'; }
            else { el.textContent = '✗ ' + (d.error || 'Connection failed'); el.style.color = '#e05555'; }
          }).catch(() => { el.textContent = '✗ Request failed'; el.style.color = '#e05555'; });
      };

      window.cmSync = function(action) {
        const labels = { sync_full:'Full Sync', sync_prices:'Price Update', sync_inventory:'Inventory Update' };
        const resultEl = document.getElementById('cmSyncResult');
        const progress = document.getElementById('cmProgress');
        resultEl.textContent = labels[action] + ' running…'; resultEl.style.color = '#888';
        progress.style.display = 'block';
        document.getElementById('cmProgressBar').style.width = '30%';
        document.getElementById('cmProgressText').textContent = 'Connecting to Carolina Made…';
        const fd = new FormData(); fd.append('action', action);
        fetch('../carolina-sync.php', { method:'POST', body:fd })
          .then(r => r.json()).then(d => {
            progress.style.display = 'none';
            if (d.ok) {
              const msg = action === 'sync_full' ? `✓ Synced ${d.synced.toLocaleString()} products (${d.errors} errors)` : `✓ Updated ${d.updated.toLocaleString()} products`;
              resultEl.textContent = msg; resultEl.style.color = '#1e7e45';
              if (action === 'sync_full') document.getElementById('cmSyncStatus').innerHTML = `Last full sync: <strong>just now</strong> &nbsp;·&nbsp; ${d.total.toLocaleString()} products`;
            } else { resultEl.textContent = '✗ ' + (d.error || 'Sync failed'); resultEl.style.color = '#e05555'; }
          }).catch(() => { progress.style.display = 'none'; resultEl.textContent = '✗ Request failed'; resultEl.style.color = '#e05555'; });
      };
    })();
    </script>

    <?php elseif ($activeTab === 'cart'): ?>
    <!-- ===== CART ACTIVITY TAB ===== -->
    <div class="stats">
      <div class="stat-card"><div class="num"><?= count($cartEvents) ?></div><div class="lbl">Cart Adds (60 Days)</div></div>
      <div class="stat-card"><div class="num"><?= $cartEventsToday ?></div><div class="lbl">Added Today</div></div>
      <div class="stat-card"><div class="num"><?= $cartUniqueVisitors ?></div><div class="lbl">Unique Visitors</div></div>
      <div class="stat-card"><div class="num" style="font-size:16px;"><?= htmlspecialchars($cartTopProduct) ?></div><div class="lbl">Most Added</div></div>
    </div>

    <div class="table-wrap">
      <div class="table-header">
        <h2>Recent Cart Adds</h2>
      </div>
      <?php if (empty($cartEvents)): ?>
      <div class="empty-state"><p>No cart activity yet. Items added to a cart on the website will appear here.</p></div>
      <?php else: ?>
      <table>
        <thead>
          <tr>
            <th>Time</th>
            <th>Product</th>
            <th>Size</th>
            <th>Qty</th>
            <th>Price</th>
            <th>Visitor</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach (array_slice($cartEvents, 0, 300) as $e): ?>
          <tr>
            <td><?= htmlspecialchars($e['t'] ?? '') ?></td>
            <td><?= htmlspecialchars($e['nm'] ?? '') ?></td>
            <td><?= htmlspecialchars($e['sz'] ?? '') ?></td>
            <td><?= (int)($e['qty'] ?? 1) ?></td>
            <td>$<?= number_format((float)($e['pr'] ?? 0), 2) ?></td>
            <td style="color:#aaa;font-size:12px;"><?= htmlspecialchars($e['ih'] ?? '') ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>

    <?php else: ?>
    <!-- ===== PRODUCTS TAB ===== -->
    <?php $regProducts = array_reverse(array_values(array_filter($products, fn($p) => empty($p['decorated'])))); ?>

    <div class="stats">
      <div class="stat-card"><div class="num"><?= count($regProducts) ?></div><div class="lbl">Total Products</div></div>
      <div class="stat-card"><div class="num"><?= count(array_filter($regProducts, fn($p) => $p['cat'] === 'anime')) ?></div><div class="lbl">Anime</div></div>
      <div class="stat-card"><div class="num"><?= count(array_filter($regProducts, fn($p) => $p['cat'] === 'fun')) ?></div><div class="lbl">Fun Print</div></div>
      <div class="stat-card"><div class="num"><?= count(array_filter($regProducts, fn($p) => !empty($p['badge']))) ?></div><div class="lbl">Featured</div></div>
    </div>

    <div class="table-wrap">
      <div class="table-header">
        <h2>All Products</h2>
        <div class="filter-tabs">
          <button class="ftab active" data-cat="all">All</button>
          <?php foreach ($categories as $key => $label): ?>
          <button class="ftab" data-cat="<?= $key ?>"><?= $label ?></button>
          <?php endforeach; ?>
        </div>
        <input type="text" id="productSearch" class="search-input" placeholder="Search by name or ID...">
      </div>

      <?php if (empty($products)): ?>
      <div class="empty-state"><p>No products yet. Click <strong>Add Product</strong> to get started.</p></div>
      <?php else: ?>

      <!-- Bulk action bar -->
      <div id="bulkBar" style="display:none;align-items:center;gap:12px;padding:10px 24px;background:#fff8ec;border-bottom:1px solid #f0e0b0;">
        <span id="bulkCount" style="font-size:13px;font-weight:600;color:#333;"></span>
        <button onclick="bulkDelete()" class="btn btn-red btn-sm">Delete Selected</button>
        <button onclick="clearBulkSelection()" class="btn btn-outline btn-sm">Clear</button>
      </div>
      <!-- Hidden form for bulk delete POST -->
      <form method="POST" id="bulkDeleteForm" style="display:none;">
        <input type="hidden" name="action" value="bulk_delete"/>
        <div id="bulkIds"></div>
      </form>

      <table id="productTable">
        <thead>
          <tr>
            <th style="width:36px;"><input type="checkbox" id="selectAllProds" title="Select all visible" style="width:16px;height:16px;cursor:pointer;accent-color:var(--gold);"></th>
            <th>Image</th>
            <th>Product Name</th>
            <th>Category</th>
            <th>Badge</th>
            <th>Price</th>
            <th>Blank Product</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php
          // Show blank (non-decorated) products newest-first, while keeping $i as the
          // original products.json index so the existing edit/delete forms still work.
          $blankProducts = [];
          foreach ($products as $i => $p) {
              if (!empty($p['decorated'])) continue;
              $blankProducts[] = [$i, $p];
          }
          $blankProducts = array_reverse($blankProducts);
          foreach ($blankProducts as [$i, $p]):
            $imgSrc = $p['img'] ?? '';
            $isLocal = $imgSrc && strpos($imgSrc, 'http') !== 0;
            $displaySrc = $isLocal ? '../' . $imgSrc : $imgSrc;
          ?>
          <tr data-cat="<?= htmlspecialchars($p['cat']) ?>">
            <td><input type="checkbox" class="prod-check" value="<?= htmlspecialchars($p['id'] ?? '') ?>" style="width:16px;height:16px;cursor:pointer;accent-color:var(--gold);"></td>
            <td>
              <?php if ($imgSrc): ?>
              <img src="<?= htmlspecialchars($displaySrc) ?>" alt="" class="prod-img" onerror="this.style.display='none'"/>
              <?php else: ?>
              <div class="prod-img-placeholder">NO IMG</div>
              <?php endif; ?>
            </td>
            <td>
              <div class="prod-name"><?= htmlspecialchars($p['name']) ?></div>
              <div class="prod-id">ID: <?= htmlspecialchars($p['id']) ?></div>
            </td>
            <td><span class="cat-badge cat-<?= htmlspecialchars($p['cat']) ?>"><?= htmlspecialchars($categories[$p['cat']] ?? $p['cat']) ?></span></td>
            <td><?php if (!empty($p['badge'])): ?><span class="badge-tag"><?= htmlspecialchars($p['badge']) ?></span><?php else: ?><span style="color:#ccc">â€”</span><?php endif; ?></td>
            <td><?= htmlspecialchars($p['price'] ?? 'â€”') ?></td>
            <td style="color:#666;max-width:160px;"><?= htmlspecialchars($p['garment'] ?? 'â€”') ?></td>
            <td>
              <div class="actions">
                <button class="btn btn-outline btn-sm" onclick="editProduct(<?= $i ?>, <?= htmlspecialchars(json_encode($p), ENT_QUOTES) ?>)">Edit</button>
                <form method="POST" onsubmit="return confirm('Delete this product?')" style="display:inline;">
                  <input type="hidden" name="action" value="delete"/>
                  <input type="hidden" name="index" value="<?= $i ?>"/>
                  <button type="submit" class="btn btn-red btn-sm">Delete</button>
                </form>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <div class="pagination-bar" id="paginationBar" style="display:none;align-items:center;justify-content:space-between;padding:14px 24px;border-top:1px solid #eee;flex-wrap:wrap;gap:10px;">
        <div id="paginationInfo" style="font-size:12px;color:#888;"></div>
        <div style="display:flex;align-items:center;gap:8px;">
          <button type="button" class="btn btn-outline btn-sm" id="prevPageBtn">&larr; Prev</button>
          <span id="pageIndicator" style="font-size:12px;color:#555;min-width:80px;text-align:center;"></span>
          <button type="button" class="btn btn-outline btn-sm" id="nextPageBtn">Next &rarr;</button>
          <button type="button" class="btn btn-outline btn-sm" id="viewAllBtn" style="margin-left:10px;">View All</button>
        </div>
      </div>
      <?php endif; ?>
    </div>

    <?php endif; // end products tab ?>
  </div>
</div>

<!-- Decorated Product Edit Modal -->
<div class="modal-overlay" id="decEditModalOverlay">
  <div class="modal" style="max-width:560px;">
    <div class="modal-head">
      <h3>Edit Decorated Product</h3>
      <button class="modal-close" onclick="closeDecEditModal()">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" id="decEditForm">
        <input type="hidden" name="action" value="edit_decorated"/>
        <input type="hidden" name="pid" id="decEditPid"/>
        <div class="form-group">
          <label>Product Name *</label>
          <input type="text" name="name" id="decEditName" required/>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Category *</label>
            <select name="cat" id="decEditCat">
              <?php foreach ($categories as $key => $label): ?>
              <option value="<?= $key ?>"><?= $label ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label>Price</label>
            <input type="text" name="price" id="decEditPrice" placeholder="$25.00"/>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Badge <span style="font-weight:300;text-transform:none;">(optional)</span></label>
            <input type="text" name="badge" id="decEditBadge" placeholder="New, Hot, Sale..."/>
          </div>
          <div class="form-group">
            <label>Garment</label>
            <select name="garment" id="decEditGarment" onchange="refreshDecEditColors()">
              <option value="">— Select garment —</option>
              <option value="Gildan 5000 — Heavy Cotton 100%" data-code="5000">Gildan 5000 — Heavy Cotton 100%</option>
              <option value="Gildan 6400 — SoftStyle 100%" data-code="64000">Gildan 6400 — SoftStyle 100%</option>
              <option value="Gildan 75000 — Heavy Blend Crew" data-code="75000">Gildan 75000 — Heavy Blend Crew</option>
              <option value="Augusta 790 — Nexgen Performance Tee" data-code="790">Augusta 790 — Nexgen Performance Tee</option>
              <option value="Augusta 1790 — Ladies NexGen Wicking" data-code="1790">Augusta 1790 — Ladies NexGen Wicking</option>
              <option value="Hoodie — Heavy Blend 50/50" data-code="12500">Hoodie — Heavy Blend 50/50</option>
            </select>
          </div>
        </div>
        <div class="form-group">
          <label>Available Sizes</label>
          <div class="size-grid" id="decEditSizes">
            <?php foreach (['S','M','L','XL','2XL','3XL','4XL','5XL'] as $sz): ?>
            <div>
              <input type="checkbox" class="size-check" id="edsz_<?= $sz ?>" name="sizes[]" value="<?= $sz ?>"/>
              <label class="size-label" for="edsz_<?= $sz ?>"><?= $sz ?></label>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="form-group">
          <label>Available Colors</label>
          <div class="form-color-row" id="decEditColors" style="max-height:160px;overflow-y:auto;flex-wrap:wrap;"></div>
          <div id="decEditColorsHidden"></div>
        </div>
        <div class="modal-foot" style="padding:0;margin-top:16px;">
          <button type="button" class="btn btn-outline" onclick="closeDecEditModal()">Cancel</button>
          <button type="submit" class="btn btn-gold">Save Changes</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- MODAL -->
<div class="modal-overlay" id="modalOverlay">
  <div class="modal">
    <div class="modal-head">
      <h3 id="modalTitle">Add Product</h3>
      <button class="modal-close" onclick="closeModal()">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" id="productForm" enctype="multipart/form-data">
        <input type="hidden" name="action" id="formAction" value="add"/>
        <input type="hidden" name="index" id="formIndex" value=""/>
        <input type="hidden" name="img" id="fImgExisting" value=""/>

        <div class="form-row">
          <div class="form-group">
            <label>Product Name *</label>
            <input type="text" name="name" id="fName" required placeholder="e.g. Anime V3-42"/>
          </div>
          <div class="form-group">
            <label>Category *</label>
            <select name="cat" id="fCat" onchange="updateUploadHint()">
              <?php foreach ($categories as $key => $label): ?>
              <option value="<?= $key ?>"><?= $label ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <div class="form-row">
          <div class="form-group">
            <label>Available Colors</label>
            <input type="text" name="color_options" id="fColorOptions" placeholder="e.g. Blue text - White Hoodie, Black &amp; Red text" oninput="renderPhotoGrid()"/>
            <div class="hint">Comma-separated. One color = shown as-is. Two or more = customers pick one before adding to cart. Tag each photo below with a color so the shop swaps photos when a shopper picks one.</div>
          </div>
          <div class="form-group">
            <label>Available Print Styles</label>
            <input type="text" name="print_styles" id="fPrintStyles" placeholder="e.g. Full cover front, Full cover back" oninput="renderPhotoGrid()"/>
            <div class="hint">Comma-separated. Works the same as colors — tag photos with a style so the shop swaps photos.</div>
          </div>
        </div>

        <div class="form-group">
          <label>Description</label>
          <textarea name="description" id="fDescription" placeholder="Shown on the product popup in the shop"></textarea>
        </div>

        <div class="form-group">
          <label>Product Photos</label>
          <input type="hidden" name="photos_json" id="fPhotosJson" value="[]"/>
          <input type="file" name="photo_files[]" id="fPhotoFiles" multiple style="display:none;"/>
          <div class="photo-grid" id="photoGrid"></div>
          <div class="img-upload-area" id="uploadArea">
            <input type="file" id="photoPicker" multiple accept="image/jpeg,image/png,image/webp,image/gif" onchange="addPhotos(this)"/>
            <svg viewBox="0 0 24 24"><polyline points="16 16 12 12 8 16"/><line x1="12" y1="12" x2="12" y2="21"/><path d="M20.39 18.39A5 5 0 0018 9h-1.26A8 8 0 103 16.3"/></svg>
            <p id="uploadHint">Click to upload photos — select several at once</p>
            <span id="uploadSub">Saves to <strong>images/<span id="catFolder">fun</span>/</strong> &nbsp;|&nbsp; JPG, PNG, WEBP</span>
          </div>
          <div class="hint">Drag photos to reorder. The one marked <strong>Cover</strong> is shown first on the shop page.</div>
        </div>

        <div class="form-group">
          <label>Product ID (DecoNetwork / VistecPrints ID)</label>
          <input type="text" name="id" id="fId" placeholder="e.g. 26858611"/>
          <div class="hint">Links to vistecprints.com/shop/view_product/{id}</div>
        </div>

        <div class="form-row">
          <div class="form-group">
            <label>Price</label>
            <input type="text" name="price" id="fPrice" placeholder="$20.00"/>
          </div>
          <div class="form-group">
            <label>Badge <span style="font-weight:300;text-transform:none;">(optional)</span></label>
            <input type="text" name="badge" id="fBadge" placeholder="New, Hot, Sale..."/>
          </div>
        </div>

        <div class="form-group">
          <label>Blank Product / Garment</label>
          <select id="fGarmentSelect" onchange="onGarmentSelectChange()">
            <option value="">— Select garment —</option>
            <option value="Gildan 5000 — Heavy Cotton 100%">Gildan 5000 — Heavy Cotton 100% — $5.75/shirt</option>
            <option value="Gildan 6400 — SoftStyle 100%">Gildan 6400 — SoftStyle 100% — $7.75/shirt</option>
            <option value="Gildan 75000 — Heavy Blend Crew">Gildan 75000 — Heavy Blend Crew — $10.00/shirt</option>
            <option value="Augusta 790 — Nexgen Performance Tee">Augusta 790 — Nexgen Performance Tee (Unisex) — $7.75/shirt</option>
            <option value="Augusta 1790 — Ladies NexGen Wicking">Augusta 1790 — Ladies NexGen Wicking Tee — $7.75/shirt</option>
            <option value="Hoodie — Heavy Blend 50/50">Hoodie — Heavy Blend 50/50 — $35.00/shirt</option>
            <option value="__custom__">Custom / Other…</option>
          </select>
          <input type="text" name="garment" id="fGarment" placeholder="e.g. Boots, Hat, Custom Print" style="margin-top:8px;display:none;"/>
        </div>

        <div class="modal-foot" style="padding:0;margin-top:8px;">
          <button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button>
          <button type="submit" class="btn btn-gold" id="submitBtn">Add Product</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
const GARMENT_PRESETS = [
  'Gildan 5000 — Heavy Cotton 100%',
  'Gildan 6400 — SoftStyle 100%',
  'Gildan 75000 — Heavy Blend Crew',
  'Augusta 790 — Nexgen Performance Tee',
  'Augusta 1790 — Ladies NexGen Wicking',
  'Hoodie — Heavy Blend 50/50'
];

function onGarmentSelectChange() {
  const sel = document.getElementById('fGarmentSelect');
  const input = document.getElementById('fGarment');
  if (sel.value === '__custom__') {
    input.style.display = '';
    input.value = '';
    input.focus();
  } else {
    input.style.display = 'none';
    input.value = sel.value;
  }
}

function setGarmentFields(value) {
  const sel = document.getElementById('fGarmentSelect');
  const input = document.getElementById('fGarment');
  if (value && GARMENT_PRESETS.includes(value)) {
    sel.value = value;
    input.value = value;
    input.style.display = 'none';
  } else if (value) {
    sel.value = '__custom__';
    input.value = value;
    input.style.display = '';
  } else {
    sel.value = '';
    input.value = '';
    input.style.display = 'none';
  }
}

function openModal(edit) {
  document.getElementById('modalOverlay').classList.add('open');
  if (!edit) {
    document.getElementById('modalTitle').textContent = 'Add Product';
    document.getElementById('formAction').value = 'add';
    document.getElementById('formIndex').value = '';
    document.getElementById('submitBtn').textContent = 'Add Product';
    document.getElementById('productForm').reset();
    document.getElementById('fImgExisting').value = '';
    photoList = [];
    renderPhotoGrid();
    setGarmentFields('');
    updateUploadHint();
  }
}

function closeModal() {
  document.getElementById('modalOverlay').classList.remove('open');
}

function editProduct(idx, data) {
  openModal(true);
  document.getElementById('modalTitle').textContent = 'Edit Product';
  document.getElementById('formAction').value = 'edit';
  document.getElementById('formIndex').value = idx;
  document.getElementById('submitBtn').textContent = 'Save Changes';
  document.getElementById('fName').value    = data.name    || '';
  document.getElementById('fCat').value     = data.cat     || 'fun';
  document.getElementById('fId').value      = data.id      || '';
  document.getElementById('fPrice').value   = data.price   || '';
  document.getElementById('fBadge').value   = data.badge   || '';
  setGarmentFields(data.garment || '');
  document.getElementById('fImgExisting').value = data.img || '';
  document.getElementById('fDescription').value   = data.description || '';
  document.getElementById('fColorOptions').value  = (data.color_options || []).join(', ');
  document.getElementById('fPrintStyles').value   = (data.print_styles || []).join(', ');

  // Products saved before multi-photo support only have a single img
  const photos = (data.photos && data.photos.length) ? data.photos : (data.img ? [{ src: data.img }] : []);
  photoList = photos.map(p => ({ src: p.src, url: p.src.startsWith('http') ? p.src : '../' + p.src, color: p.color || '', style: p.style || '' }));
  renderPhotoGrid();
  updateUploadHint();
}

// ── PRODUCT PHOTOS ──────────────────────────────────────
// Each entry: { src } for a saved photo or { file } for a new upload, plus url (preview), color, style
let photoList = [];
let dragFrom  = null;

function optionList(inputId) {
  return document.getElementById(inputId).value.split(',').map(s => s.trim()).filter(Boolean);
}

function escAttr(s) {
  return String(s).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;');
}

function renderPhotoGrid() {
  const colors = optionList('fColorOptions');
  const styles = optionList('fPrintStyles');
  const select = (i, field, opts, blank) => {
    const cur = photoList[i][field];
    const all = cur && !opts.includes(cur) ? [cur, ...opts] : opts;
    return `<select onchange="photoList[${i}].${field}=this.value">
      <option value="">${blank}</option>
      ${all.map(o => `<option value="${escAttr(o)}"${o === cur ? ' selected' : ''}>${escAttr(o)}</option>`).join('')}
    </select>`;
  };
  document.getElementById('photoGrid').innerHTML = photoList.map((p, i) => `
    <div class="photo-tile" draggable="true" data-i="${i}">
      ${i === 0 ? '<span class="cover-tag">Cover</span>' : ''}
      <button type="button" class="photo-del" onclick="removePhoto(${i})" title="Remove">&times;</button>
      <img src="${escAttr(p.url)}" alt=""/>
      ${colors.length ? select(i, 'color', colors, 'Any color') : ''}
      ${styles.length ? select(i, 'style', styles, 'Any style') : ''}
    </div>`).join('');

  document.querySelectorAll('#photoGrid .photo-tile').forEach(tile => {
    tile.addEventListener('dragstart', () => { dragFrom = +tile.dataset.i; tile.classList.add('dragging'); });
    tile.addEventListener('dragend',   () => tile.classList.remove('dragging'));
    tile.addEventListener('dragover',  e => e.preventDefault());
    tile.addEventListener('drop', e => {
      e.preventDefault();
      const to = +tile.dataset.i;
      if (dragFrom === null || dragFrom === to) return;
      photoList.splice(to, 0, photoList.splice(dragFrom, 1)[0]);
      dragFrom = null;
      renderPhotoGrid();
    });
  });
}

function removePhoto(i) {
  photoList.splice(i, 1);
  renderPhotoGrid();
}

// Phone photos are often 3–8MB; shrink large ones so a batch stays under the server's upload limit
function shrinkImage(file) {
  return new Promise(resolve => {
    if (file.size < 600 * 1024 || file.type === 'image/gif') return resolve(file);
    const img = new Image();
    img.onload = () => {
      const scale = Math.min(1, 1600 / Math.max(img.width, img.height));
      const c = document.createElement('canvas');
      c.width = Math.round(img.width * scale);
      c.height = Math.round(img.height * scale);
      const ctx = c.getContext('2d');
      ctx.fillStyle = '#fff';
      ctx.fillRect(0, 0, c.width, c.height);
      ctx.drawImage(img, 0, 0, c.width, c.height);
      URL.revokeObjectURL(img.src);
      c.toBlob(b => resolve(b ? new File([b], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : file), 'image/jpeg', 0.85);
    };
    img.onerror = () => resolve(file);
    img.src = URL.createObjectURL(file);
  });
}

async function addPhotos(input) {
  const files = Array.from(input.files || []);
  input.value = '';
  for (const f of files) {
    const file = await shrinkImage(f);
    photoList.push({ file, url: URL.createObjectURL(file), color: '', style: '' });
  }
  renderPhotoGrid();
}

// Pack photo order/tags into photos_json and the new files into photo_files[] right before submit
document.getElementById('productForm').addEventListener('submit', function() {
  const dt = new DataTransfer();
  const meta = photoList.map(p => {
    const tags = { color: p.color || '', style: p.style || '' };
    if (p.file) { dt.items.add(p.file); return { new: dt.files.length - 1, ...tags }; }
    return { src: p.src, ...tags };
  });
  document.getElementById('fPhotoFiles').files = dt.files;
  document.getElementById('fPhotosJson').value = JSON.stringify(meta);
});

function updateUploadHint() {
  const cat = document.getElementById('fCat').value;
  document.getElementById('catFolder').textContent = cat;
}

document.getElementById('modalOverlay').addEventListener('click', function(e) {
  if (e.target === this) closeModal();
});

document.querySelectorAll('.ftab').forEach(btn => {
  btn.addEventListener('click', function() {
    document.querySelectorAll('.ftab').forEach(b => b.classList.remove('active'));
    this.classList.add('active');
    // Re-filter and jump back to page 1 (also resets bulk selection)
    if (window.resetProductPage) window.resetProductPage();
  });
});

// ── BULK DELETE ─────────────────────────────────────────
(function() {
  const selectAll = document.getElementById('selectAllProds');
  const bar = document.getElementById('bulkBar');
  if (!selectAll || !bar) return;

  function updateBulkBar() {
    const checked = document.querySelectorAll('.prod-check:checked');
    bar.style.display = checked.length > 0 ? 'flex' : 'none';
    document.getElementById('bulkCount').textContent = checked.length + ' product' + (checked.length !== 1 ? 's' : '') + ' selected';
    // Sync select-all state
    const allVisible = [...document.querySelectorAll('#productTable tbody tr')]
      .filter(r => r.style.display !== 'none')
      .map(r => r.querySelector('.prod-check'))
      .filter(cb => cb);
    selectAll.checked = allVisible.length > 0 && allVisible.every(cb => cb.checked);
    selectAll.indeterminate = !selectAll.checked && allVisible.some(cb => cb.checked);
  }

  selectAll.addEventListener('change', function() {
    document.querySelectorAll('#productTable tbody tr').forEach(row => {
      const cb = row.querySelector('.prod-check');
      if (row.style.display !== 'none' && cb) cb.checked = this.checked;
    });
    updateBulkBar();
  });

  document.getElementById('productTable').addEventListener('change', function(e) {
    if (e.target.classList.contains('prod-check')) updateBulkBar();
  });

  window.clearBulkSelection = function() {
    document.querySelectorAll('.prod-check').forEach(cb => cb.checked = false);
    selectAll.checked = false;
    selectAll.indeterminate = false;
    bar.style.display = 'none';
  };

  window.bulkDelete = function() {
    const checked = [...document.querySelectorAll('.prod-check:checked')];
    if (!checked.length) return;
    if (!confirm('Delete ' + checked.length + ' product(s)? This cannot be undone.')) return;
    const container = document.getElementById('bulkIds');
    container.innerHTML = '';
    checked.forEach(cb => {
      const inp = document.createElement('input');
      inp.type = 'hidden'; inp.name = 'ids[]'; inp.value = cb.value;
      container.appendChild(inp);
    });
    document.getElementById('bulkDeleteForm').submit();
  };
})();

// ── PRODUCT LIST PAGINATION (10 per page, works together with the category filter) ──
(function() {
  const PAGE_SIZE = 10;
  let currentPage = 1;
  let viewingAll  = false;

  const table = document.getElementById('productTable');
  if (!table) return;
  const tbody     = table.querySelector('tbody');
  const bar       = document.getElementById('paginationBar');
  const info      = document.getElementById('paginationInfo');
  const indicator = document.getElementById('pageIndicator');
  const prevBtn   = document.getElementById('prevPageBtn');
  const nextBtn   = document.getElementById('nextPageBtn');
  const viewAllBtn = document.getElementById('viewAllBtn');
  const searchInput = document.getElementById('productSearch');

  function activeCat() {
    const active = document.querySelector('.ftab.active');
    return active ? active.dataset.cat : 'all';
  }

  function searchTerm() {
    return searchInput ? searchInput.value.trim().toLowerCase() : '';
  }

  function filteredRows() {
    const cat = activeCat();
    const term = searchTerm();
    return [...tbody.querySelectorAll('tr')].filter(r => {
      if (cat !== 'all' && r.dataset.cat !== cat) return false;
      if (term && !r.textContent.toLowerCase().includes(term)) return false;
      return true;
    });
  }

  function render() {
    const rows     = [...tbody.querySelectorAll('tr')].filter(r => r.id !== 'noResultsRow');
    const filtered = filteredRows();
    const totalPages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
    if (currentPage > totalPages) currentPage = totalPages;
    if (currentPage < 1) currentPage = 1;

    rows.forEach(r => r.style.display = 'none');

    if (viewingAll) {
      filtered.forEach(r => r.style.display = '');
    } else {
      const start = (currentPage - 1) * PAGE_SIZE;
      filtered.slice(start, start + PAGE_SIZE).forEach(r => r.style.display = '');
    }

    let noResultsRow = document.getElementById('noResultsRow');
    if (filtered.length === 0) {
      if (!noResultsRow) {
        noResultsRow = document.createElement('tr');
        noResultsRow.id = 'noResultsRow';
        const td = document.createElement('td');
        td.colSpan = rows[0] ? rows[0].children.length : 8;
        td.style.textAlign = 'center';
        td.style.color = '#999';
        td.style.padding = '24px';
        noResultsRow.appendChild(td);
        tbody.appendChild(noResultsRow);
      }
      noResultsRow.querySelector('td').textContent = searchTerm() ? 'No products match your search.' : 'No products in this category.';
      noResultsRow.style.display = '';
    } else if (noResultsRow) {
      noResultsRow.style.display = 'none';
    }

    if (filtered.length <= PAGE_SIZE) {
      bar.style.display = 'none';
    } else {
      bar.style.display = 'flex';
      if (viewingAll) {
        info.textContent = 'Showing all ' + filtered.length + ' products';
        indicator.textContent = '';
        prevBtn.disabled = true;
        nextBtn.disabled = true;
        viewAllBtn.textContent = 'Paginate';
      } else {
        const start = (currentPage - 1) * PAGE_SIZE + 1;
        const end   = Math.min(currentPage * PAGE_SIZE, filtered.length);
        info.textContent = filtered.length ? ('Showing ' + start + '–' + end + ' of ' + filtered.length + ' products') : (searchTerm() ? 'No products match your search.' : 'No products in this category.');
        indicator.textContent = 'Page ' + currentPage + ' of ' + totalPages;
        prevBtn.disabled = currentPage <= 1;
        nextBtn.disabled = currentPage >= totalPages;
        viewAllBtn.textContent = 'View All';
      }
    }

    if (window.clearBulkSelection) window.clearBulkSelection();
  }

  prevBtn.addEventListener('click', () => { currentPage--; render(); });
  nextBtn.addEventListener('click', () => { currentPage++; render(); });
  viewAllBtn.addEventListener('click', () => { viewingAll = !viewingAll; currentPage = 1; render(); });

  // Called by the category-filter tabs so filtering and pagination stay in sync
  window.resetProductPage = function() { currentPage = 1; render(); };

  if (searchInput) {
    searchInput.addEventListener('input', () => { currentPage = 1; viewingAll = false; render(); });
  }

  render();
})();

// â”€â”€ DECORATED CREATOR â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
(function() {
  if (!document.getElementById('decCanvas')) return;

  const SIZE = 520;

  const DEC_MOCKUPS = {
    tshirt: {
      gray:   { front:'../mockups/tshirt-gray-front.png',   back:'../mockups/tshirt-gray-back.png'   },
      white:  { front:'../mockups/tshirt-white-front.png',  back:'../mockups/tshirt-white-back.png'  },
      black:  { front:'../mockups/tshirt-black-front.png',  back:'../mockups/tshirt-black-back.png'  },
      navy:   { front:'../mockups/tshirt-navy-front.png',   back:'../mockups/tshirt-navy-back.png'   },
      red:    { front:'../mockups/tshirt-red-front.png',    back:'../mockups/tshirt-red-back.png'    },
      royal:  { front:'../mockups/tshirt-royal-front.png',  back:'../mockups/tshirt-royal-back.png'  },
      forest: { front:'../mockups/tshirt-forest-front.png', back:'../mockups/tshirt-forest-back.png' },
      maroon: { front:'../mockups/tshirt-maroon-front.png', back:'../mockups/tshirt-maroon-back.png' },
    },
    hoodie: {
      gray:   { front:'../mockups/hoodie-gray-front.png',   back:'../mockups/hoodie-gray-back.png'   },
      white:  { front:'../mockups/hoodie-white-front.png',  back:'../mockups/hoodie-white-back.png'  },
      black:  { front:'../mockups/hoodie-black-front.png',  back:'../mockups/hoodie-black-back.png'  },
      navy:   { front:'../mockups/hoodie-navy-front.png',   back:'../mockups/hoodie-navy-back.png'   },
      red:    { front:'../mockups/hoodie-red-front.png',    back:'../mockups/hoodie-red-back.png'    },
      royal:  { front:'../mockups/hoodie-royal-front.png',  back:'../mockups/hoodie-royal-back.png'  },
      forest: { front:'../mockups/hoodie-forest-front.png', back:'../mockups/hoodie-forest-back.png' },
      maroon: { front:'../mockups/hoodie-maroon-front.png', back:'../mockups/hoodie-maroon-back.png' },
    },
    'tshirt-female': {
      gray:   { front:'../mockups/tshirt-female-gray-front.png',   back:'../mockups/tshirt-female-gray-back.png'   },
      white:  { front:'../mockups/tshirt-female-white-front.png',  back:'../mockups/tshirt-female-white-back.png'  },
      black:  { front:'../mockups/tshirt-female-black-front.png',  back:'../mockups/tshirt-female-black-back.png'  },
      navy:   { front:'../mockups/tshirt-female-navy-front.png',   back:'../mockups/tshirt-female-navy-back.png'   },
      red:    { front:'../mockups/tshirt-female-red-front.png',    back:'../mockups/tshirt-female-red-back.png'    },
      royal:  { front:'../mockups/tshirt-female-royal-front.png',  back:'../mockups/tshirt-female-royal-back.png'  },
      forest: { front:'../mockups/tshirt-female-forest-front.png', back:'../mockups/tshirt-female-forest-back.png' },
      maroon: { front:'../mockups/tshirt-female-maroon-front.png', back:'../mockups/tshirt-female-maroon-back.png' },
    },
    'hoodie-female': {
      gray:   { front:'../mockups/hoodie-female-gray-front.png',   back:'../mockups/hoodie-female-gray-back.png'   },
      white:  { front:'../mockups/hoodie-female-white-front.png',  back:'../mockups/hoodie-female-white-back.png'  },
      black:  { front:'../mockups/hoodie-female-black-front.png',  back:'../mockups/hoodie-female-black-back.png'  },
      navy:   { front:'../mockups/hoodie-female-navy-front.png',   back:'../mockups/hoodie-female-navy-back.png'   },
      red:    { front:'../mockups/hoodie-female-red-front.png',    back:'../mockups/hoodie-female-red-back.png'    },
      royal:  { front:'../mockups/hoodie-female-royal-front.png',  back:'../mockups/hoodie-female-royal-back.png'  },
      forest: { front:'../mockups/hoodie-female-forest-front.png', back:'../mockups/hoodie-female-forest-back.png' },
      maroon: { front:'../mockups/hoodie-female-maroon-front.png', back:'../mockups/hoodie-female-maroon-back.png' },
    },
  };

  const DEC_COLOR_HEX = {
    gray:'#8c8c8c', white:null, black:'#1e1e1e', navy:'#1a2744',
    red:'#c0392b', royal:'#2850a0', forest:'#1e5e38', maroon:'#6b1a1a',
  };

  const PRINT_ZONES = {
    front:{ left:0.33, top:0.28, width:0.34, height:0.32 },
    back: { left:0.32, top:0.27, width:0.36, height:0.34 },
  };

  let fc = null;
  let decGarment = 'tshirt', decColor = 'Ash', decColorHex = '#CCCCCC', decView = 'front';
  let history = [], historyIndex = -1;

  function pushHistory() {
    const json = JSON.stringify(fc.toJSON());
    history = history.slice(0, historyIndex + 1);
    history.push(json);
    if (history.length > 40) history.shift();
    historyIndex = history.length - 1;
  }

  function undo() {
    if (historyIndex <= 0) return;
    historyIndex--;
    fc.loadFromJSON(history[historyIndex], () => { fc.renderAll(); updatePropsPanel(); });
  }

  function redo() {
    if (historyIndex >= history.length - 1) return;
    historyIndex++;
    fc.loadFromJSON(history[historyIndex], () => { fc.renderAll(); updatePropsPanel(); });
  }

  function updateDecPrintZone() {
    const z = PRINT_ZONES[decView];
    const el = document.getElementById('decPrintZone');
    if (!el) return;
    el.style.left   = (z.left   * SIZE) + 'px';
    el.style.top    = (z.top    * SIZE) + 'px';
    el.style.width  = (z.width  * SIZE) + 'px';
    el.style.height = (z.height * SIZE) + 'px';
  }

  const DEC_GARMENT_LABELS = {
    tshirt:'T-Shirt', 'tshirt-female':"Women's Tee",
    hoodie:'Hoodie',  'hoodie-female':"Women's Hoodie",
  };

  function updateDecMockup() {
    const map  = DEC_MOCKUPS[decGarment] || DEC_MOCKUPS.tshirt;
    const base = map.white || map.gray;
    const src  = base[decView] || base.front;
    const fallback = src.replace('-female-', '-');
    const img = document.getElementById('decMockupImg');
    img.onerror = () => { img.onerror = null; img.src = fallback; };
    img.src = src;
    document.getElementById('decMockupColor').style.background = decColorHex || 'transparent';
    updateDecPrintZone();
  }

  function updatePropsPanel() {
    const obj = fc.getActiveObject();
    const panel = document.getElementById('decPropsPanel');
    const textDiv = document.getElementById('decTextProps');
    const imgDiv  = document.getElementById('decImageProps');
    if (!obj) { panel.classList.remove('visible'); return; }
    panel.classList.add('visible');
    if (obj.type === 'i-text' || obj.type === 'text') {
      textDiv.style.display = '';
      imgDiv.style.display  = 'none';
      document.getElementById('decPropFont').value  = obj.fontFamily || 'Arial';
      document.getElementById('decPropSize').value  = Math.round(obj.fontSize || 40);
      document.getElementById('decPropColor').value = obj.fill || '#ffffff';
      document.getElementById('decBtnBold').classList.toggle('active', obj.fontWeight === 'bold');
      document.getElementById('decBtnItalic').classList.toggle('active', obj.fontStyle === 'italic');
    } else {
      textDiv.style.display = 'none';
      imgDiv.style.display  = '';
      const opVal = Math.round((obj.opacity || 1) * 100);
      document.getElementById('decPropOpacity').value = opVal;
      document.getElementById('decOpacityVal').textContent = opVal + '%';
    }
  }

  function initCanvas() {
    fc = new fabric.Canvas('decCanvas', {width: SIZE, height: SIZE});
    fc.wrapperEl.style.position = 'relative';
    fc.wrapperEl.style.zIndex   = '2';

    fabric.Object.prototype.set({
      cornerColor: '#D49848',
      cornerStrokeColor: '#9A6B2E',
      cornerStyle: 'circle',
      cornerSize: 10,
      transparentCorners: false,
      borderColor: '#D49848',
      borderDashArray: [5, 3],
      padding: 8,
    });

    updateDecMockup();
    pushHistory();

    fc.on('object:modified', pushHistory);
    fc.on('object:added',    pushHistory);
    fc.on('object:removed',  pushHistory);
    fc.on('selection:created',  updatePropsPanel);
    fc.on('selection:updated',  updatePropsPanel);
    fc.on('selection:cleared',  updatePropsPanel);
    fc.on('object:modified', updatePropsPanel);

    document.getElementById('decBtnUndo').addEventListener('click', undo);
    document.getElementById('decBtnRedo').addEventListener('click', redo);
    document.getElementById('decBtnDelete').addEventListener('click', () => {
      const obj = fc.getActiveObject();
      if (obj) { fc.remove(obj); fc.discardActiveObject(); fc.renderAll(); }
    });
    document.getElementById('decBtnClear').addEventListener('click', () => {
      if (!confirm('Clear all objects from canvas?')) return;
      fc.getObjects().slice().forEach(o => fc.remove(o));
      fc.renderAll(); pushHistory();
    });
    document.getElementById('decBtnFwd').addEventListener('click', () => {
      const obj = fc.getActiveObject();
      if (obj) { fc.bringForward(obj); fc.renderAll(); pushHistory(); }
    });
    document.getElementById('decBtnBck').addEventListener('click', () => {
      const obj = fc.getActiveObject();
      if (obj) { fc.sendBackwards(obj); fc.renderAll(); pushHistory(); }
    });
    document.getElementById('decBtnText').addEventListener('click', () => {
      const z = PRINT_ZONES[decView];
      const txt = new fabric.IText('Your Text', {
        left: (z.left + z.width / 2) * SIZE,
        top:  (z.top  + z.height/ 2) * SIZE,
        originX: 'center', originY: 'center',
        fontSize: 40, fill: '#ffffff', fontFamily: 'Arial',
        selectable: true, hasControls: true,
      });
      fc.add(txt); fc.setActiveObject(txt); fc.renderAll(); updatePropsPanel();
    });

    document.getElementById('decPropFont').addEventListener('change', e => {
      const obj = fc.getActiveObject();
      if (obj && (obj.type==='i-text'||obj.type==='text')) { obj.set('fontFamily', e.target.value); fc.renderAll(); }
    });
    document.getElementById('decPropSize').addEventListener('input', e => {
      const obj = fc.getActiveObject();
      if (obj && (obj.type==='i-text'||obj.type==='text')) { obj.set('fontSize', parseInt(e.target.value)||40); fc.renderAll(); }
    });
    document.getElementById('decPropColor').addEventListener('input', e => {
      const obj = fc.getActiveObject();
      if (obj && (obj.type==='i-text'||obj.type==='text')) { obj.set('fill', e.target.value); fc.renderAll(); }
    });
    document.getElementById('decBtnBold').addEventListener('click', function() {
      const obj = fc.getActiveObject(); if (!obj) return;
      const isBold = obj.fontWeight === 'bold';
      obj.set('fontWeight', isBold ? 'normal' : 'bold');
      this.classList.toggle('active', !isBold); fc.renderAll();
    });
    document.getElementById('decBtnItalic').addEventListener('click', function() {
      const obj = fc.getActiveObject(); if (!obj) return;
      const isItalic = obj.fontStyle === 'italic';
      obj.set('fontStyle', isItalic ? 'normal' : 'italic');
      this.classList.toggle('active', !isItalic); fc.renderAll();
    });
    document.getElementById('decPropOpacity').addEventListener('input', function() {
      const obj = fc.getActiveObject(); if (!obj) return;
      obj.set('opacity', parseInt(this.value) / 100);
      document.getElementById('decOpacityVal').textContent = this.value + '%';
      fc.renderAll();
    });
    document.getElementById('decBtnFlipX').addEventListener('click', () => {
      const obj = fc.getActiveObject();
      if (obj) { obj.set('flipX', !obj.flipX); fc.renderAll(); pushHistory(); }
    });
    document.getElementById('decBtnFlipY').addEventListener('click', () => {
      const obj = fc.getActiveObject();
      if (obj) { obj.set('flipY', !obj.flipY); fc.renderAll(); pushHistory(); }
    });

    document.addEventListener('keydown', e => {
      if (!document.getElementById('decCanvas')) return;
      if (e.target.tagName==='INPUT'||e.target.tagName==='TEXTAREA'||e.target.tagName==='SELECT') return;
      if ((e.ctrlKey||e.metaKey) && e.key==='z') { e.preventDefault(); undo(); }
      if ((e.ctrlKey||e.metaKey) && e.key==='y') { e.preventDefault(); redo(); }
      if ((e.key==='Delete'||e.key==='Backspace') && fc.getActiveObject()) {
        const obj = fc.getActiveObject();
        if (obj.type !== 'i-text') { fc.remove(obj); fc.renderAll(); }
      }
    });
  }

  window.setDecGarment = function(type, btn) {
    decGarment = type;
    document.querySelectorAll('[data-garment]').forEach(b => b.classList.remove('active'));
    btn.classList.add('active'); updateDecMockup();
  };

  // Full color catalog per product code — matches designer page exactly
  const GARMENT_COLOR_CATALOG = {
    '5000': [
      {name:'Ash',                    hex:'#CCCCCC'},{name:'Azalea',                hex:'#F47BA8'},
      {name:'Black',                  hex:'#25282A'},{name:'Cardinal Red',          hex:'#8E151E'},
      {name:'Carolina Blue',          hex:'#648EC8'},{name:'Charcoal',              hex:'#64605E'},
      {name:'Daisy',                  hex:'#F5C65E'},{name:'Dark Chocolate',        hex:'#412D30'},
      {name:'Dark Heather',           hex:'#51595C'},{name:'Forest',                hex:'#123B2D'},
      {name:'Gold',                   hex:'#FFB81C'},{name:'Graphite Heather',      hex:'#64686B'},
      {name:'Heather Military Green', hex:'#5D6A60'},{name:'Heather Navy',          hex:'#3A4155'},
      {name:'Heliconia',              hex:'#EE3086'},{name:'Irish Green',           hex:'#05A34C'},
      {name:'Light Blue',             hex:'#A2C6E9'},{name:'Light Pink',            hex:'#F7D2DA'},
      {name:'Lime',                   hex:'#78D64B'},{name:'Maroon',                hex:'#5C272F'},
      {name:'Military Green',         hex:'#71775E'},{name:'Natural',               hex:'#E5D8C8'},
      {name:'Navy',                   hex:'#2E324B'},{name:'Old Gold',              hex:'#C09466'},
      {name:'Orange',                 hex:'#F44B34'},{name:'Purple',                hex:'#57316E'},
      {name:'Red',                    hex:'#E02C43'},{name:'Royal',                 hex:'#1D4F91'},
      {name:'S Orange',               hex:'#F55721'},{name:'Safety Green',          hex:'#C5E53F'},
      {name:'Sand',                   hex:'#C6B9A7'},{name:'Sapphire',              hex:'#058EBA'},
      {name:'Sport Grey',             hex:'#A8A9A3'},{name:'Tennessee Orange',      hex:'#F89629'},
      {name:'White',                  hex:'#EAEEF2'},
    ],
    '790': [
      {name:'White',         hex:'#F5F5F5'},{name:'Black',        hex:'#1C1C1C'},
      {name:'Navy',          hex:'#1A2744'},{name:'Royal',         hex:'#2850A0'},
      {name:'Red',           hex:'#CC1100'},{name:'Scarlet',       hex:'#CC1A2A'},
      {name:'Cardinal',      hex:'#8C1A1A'},{name:'Maroon',        hex:'#6B0000'},
      {name:'Athletic Gold', hex:'#F0A500'},{name:'Vegas Gold',    hex:'#C9A84C'},
      {name:'Orange',        hex:'#E8560A'},{name:'Kelly Green',   hex:'#1E8A1E'},
      {name:'Dark Green',    hex:'#1B4332'},{name:'Purple',        hex:'#4B0082'},
      {name:'Pink',          hex:'#E87EA0'},{name:'Light Blue',    hex:'#9FC5D8'},
      {name:'Columbia Blue', hex:'#6BAED6'},{name:'Silver',        hex:'#B8B8B8'},
      {name:'Graphite',      hex:'#4A4A4A'},{name:'Slate',         hex:'#708090'},
    ],
    '1790': [
      {name:'White',         hex:'#F5F5F5'},{name:'Black',        hex:'#1C1C1C'},
      {name:'Navy',          hex:'#1A2744'},{name:'Royal',         hex:'#2850A0'},
      {name:'Red',           hex:'#CC1100'},{name:'Scarlet',       hex:'#CC1A2A'},
      {name:'Cardinal',      hex:'#8C1A1A'},{name:'Maroon',        hex:'#6B0000'},
      {name:'Athletic Gold', hex:'#F0A500'},{name:'Orange',        hex:'#E8560A'},
      {name:'Kelly Green',   hex:'#1E8A1E'},{name:'Dark Green',    hex:'#1B4332'},
      {name:'Purple',        hex:'#4B0082'},{name:'Pink',          hex:'#E87EA0'},
      {name:'Light Blue',    hex:'#9FC5D8'},{name:'Columbia Blue', hex:'#6BAED6'},
      {name:'Silver',        hex:'#B8B8B8'},{name:'Graphite',      hex:'#4A4A4A'},
    ],
    '12500': [
      {name:'Ash',          hex:'#CCCCCC'},{name:'Black',         hex:'#25282A'},
      {name:'Cardinal Red', hex:'#8E151E'},{name:'Carolina Blue', hex:'#648EC8'},
      {name:'Charcoal',     hex:'#64605E'},{name:'Dark Heather',  hex:'#51595C'},
      {name:'Forest',       hex:'#123B2D'},{name:'Gold',          hex:'#FFB81C'},
      {name:'Heliconia',    hex:'#EE3086'},{name:'Irish Green',   hex:'#05A34C'},
      {name:'Light Blue',   hex:'#A2C6E9'},{name:'Light Pink',    hex:'#F7D2DA'},
      {name:'Lime',         hex:'#78D64B'},{name:'Maroon',        hex:'#5C272F'},
      {name:'Military Green',hex:'#71775E'},{name:'Natural',      hex:'#E5D8C8'},
      {name:'Navy',         hex:'#2E324B'},{name:'Orange',        hex:'#F44B34'},
      {name:'Purple',       hex:'#57316E'},{name:'Red',           hex:'#E02C43'},
      {name:'Royal',        hex:'#1D4F91'},{name:'Sand',          hex:'#C6B9A7'},
      {name:'Sapphire',     hex:'#058EBA'},{name:'Sport Grey',    hex:'#A8A9A3'},
      {name:'White',        hex:'#EAEEF2'},
    ],
  };
  GARMENT_COLOR_CATALOG['64000'] = GARMENT_COLOR_CATALOG['5000'];
  GARMENT_COLOR_CATALOG['75000'] = GARMENT_COLOR_CATALOG['5000'];
  window.GARMENT_COLOR_CATALOG   = GARMENT_COLOR_CATALOG;

  function isLightHex(hex) {
    const r = parseInt(hex.slice(1,3),16), g = parseInt(hex.slice(3,5),16), b = parseInt(hex.slice(5,7),16);
    return (r * 0.299 + g * 0.587 + b * 0.114) > 180;
  }

  function renderGarmentColors(code) {
    const colors = GARMENT_COLOR_CATALOG[code] || GARMENT_COLOR_CATALOG['5000'];
    const previewWrap = document.getElementById('decPreviewSwatches');
    const formWrap    = document.getElementById('decFormColors');
    const hiddenWrap  = document.getElementById('decColorsHidden');
    if (!previewWrap || !formWrap) return;
    previewWrap.innerHTML = '';
    formWrap.innerHTML    = '';
    if (hiddenWrap) hiddenWrap.innerHTML = '';

    colors.forEach((color, i) => {
      const light = isLightHex(color.hex);
      const shadow = light ? 'inset 0 0 0 1px rgba(0,0,0,0.18)' : '';

      // Mockup preview swatch
      const sw = document.createElement('div');
      sw.className = 'dec-swatch' + (i === 0 ? ' active' : '');
      sw.title = color.name;
      sw.style.background = color.hex;
      if (shadow) sw.style.boxShadow = shadow;
      sw.addEventListener('click', function() { setDecColor(color.name, color.hex, this); });
      previewWrap.appendChild(sw);

      // Form "Available Colors" swatch (checkbox style)
      const fSw = document.createElement('div');
      fSw.className = 'fcswatch';
      fSw.setAttribute('data-color', color.name);
      fSw.setAttribute('data-name', color.name);
      fSw.title = color.name;
      fSw.style.background = color.hex;
      if (shadow) fSw.style.boxShadow = shadow;
      fSw.addEventListener('click', function() { toggleFormColor(this); });
      formWrap.appendChild(fSw);
    });

    // Auto-select first color in mockup
    if (colors.length > 0) setDecColor(colors[0].name, colors[0].hex, previewWrap.firstChild);
  }

  window.syncGarmentFromDropdown = function(sel) {
    const opt   = sel.options[sel.selectedIndex];
    const type  = opt.getAttribute('data-garment') || 'tshirt';
    const price = opt.getAttribute('data-price')   || '';
    const code  = opt.getAttribute('data-code')    || '';
    if (!code) return;

    // Sync garment mockup buttons
    const matchBtn = document.querySelector('.mockup-btn[data-garment="' + type + '"]');
    if (matchBtn) setDecGarment(type, matchBtn);

    // Auto-fill price if field is empty
    const priceField = document.querySelector('[name="price"]');
    if (priceField && (!priceField.value || priceField.value === '$')) priceField.value = '$' + price;

    // Rebuild color swatches for this product
    renderGarmentColors(code);
  };

  window.setDecView = function(view, btn) {
    decView = view;
    document.querySelectorAll('[data-view]').forEach(b => b.classList.remove('active'));
    btn.classList.add('active'); updateDecMockup();
  };

  window.setDecColor = function(name, hex, el) {
    decColor    = name;
    decColorHex = hex || null;
    document.querySelectorAll('.dec-swatch').forEach(s => s.classList.remove('active'));
    if (el) el.classList.add('active');
    updateDecMockup();
  };

  window.toggleFormColor = function(el) {
    el.classList.toggle('on');
    const name = el.dataset.name;
    const hidden = document.getElementById('decColorsHidden');
    const existing = hidden.querySelector(`input[value="${name}"]`);
    if (el.classList.contains('on')) {
      if (!existing) {
        const inp = document.createElement('input');
        inp.type = 'hidden'; inp.name = 'colors[]'; inp.value = name;
        hidden.appendChild(inp);
      }
    } else { if (existing) existing.remove(); }
  };

  window.loadDesignToCanvas = function(input) {
    if (!input.files || !input.files[0]) return;
    const reader = new FileReader();
    reader.onload = e => {
      fabric.Image.fromURL(e.target.result, img => {
        const z = PRINT_ZONES[decView];
        const zW = z.width * SIZE, zH = z.height * SIZE;
        const scale = Math.min(zW / img.width, zH / img.height, 1);
        img.set({
          left: (z.left + z.width / 2) * SIZE,
          top:  (z.top  + z.height/ 2) * SIZE,
          originX:'center', originY:'center',
          scaleX: scale, scaleY: scale,
          selectable: true, hasControls: true,
        });
        fc.add(img); fc.setActiveObject(img); fc.renderAll(); updatePropsPanel();
      });
    };
    reader.readAsDataURL(input.files[0]);
  };

  window.captureAndSubmit = function(e) {
    e.preventDefault();
    fc.discardActiveObject(); fc.renderAll();
    const mockImg = document.getElementById('decMockupImg');
    // Colorize shirt on a clean canvas (transparent bg) so multiply only
    // affects shirt pixels — not the white background we'll add later
    const shirtCanvas = document.createElement('canvas');
    shirtCanvas.width = shirtCanvas.height = SIZE;
    const sCtx = shirtCanvas.getContext('2d');
    try { sCtx.drawImage(mockImg, 0, 0, SIZE, SIZE); } catch(_) {}
    if (decColorHex) {
      sCtx.globalCompositeOperation = 'multiply';
      sCtx.fillStyle = decColorHex; sCtx.fillRect(0, 0, SIZE, SIZE);
      sCtx.globalCompositeOperation = 'source-over';
    }
    // Final composite: white bg + colorized shirt + design overlay
    const off = document.createElement('canvas');
    off.width = off.height = SIZE;
    const ctx = off.getContext('2d');
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, SIZE, SIZE);
    ctx.drawImage(shirtCanvas, 0, 0);
    const fabricImg = new Image();
    fabricImg.onload = () => {
      ctx.drawImage(fabricImg, 0, 0, SIZE, SIZE);
      document.getElementById('decPreviewData').value = off.toDataURL('image/png');
      e.target.submit();
    };
    fabricImg.src = fc.toDataURL({format:'png'});
  };

  initCanvas();
  renderGarmentColors('5000');
})();

// DTF modal
function openDtfModal() {
  document.getElementById('dtfModalTitle').textContent  = 'New DTF Order';
  document.getElementById('dtfFormAction').value        = 'dtf_add';
  document.getElementById('dtfOrderId').value           = '';
  document.getElementById('dtfSubmitBtn').textContent   = 'Create Order';
  document.getElementById('dtfStageGroup').style.display = 'none';
  document.getElementById('dtfForm').reset();
  document.getElementById('dtfArtworkPreview').style.display  = 'none';
  document.getElementById('dtfExistingArtwork').style.display = 'none';
  document.getElementById('dtfModalOverlay').classList.add('open');
}
function openDtfEditModal(data) {
  document.getElementById('dtfModalTitle').textContent   = 'Edit Order — ' + (data.id || '');
  document.getElementById('dtfFormAction').value         = 'dtf_edit';
  document.getElementById('dtfOrderId').value            = data.id            || '';
  document.getElementById('dtfSubmitBtn').textContent    = 'Save Changes';
  document.getElementById('dtfStageGroup').style.display = '';
  document.getElementById('dtfCustName').value           = data.customer_name   || '';
  document.getElementById('dtfCustPhone').value          = data.customer_phone  || '';
  document.getElementById('dtfCustEmail').value          = data.customer_email  || '';
  document.getElementById('dtfDueDate').value            = data.due_date        || '';
  document.getElementById('dtfGarment').value            = data.garment_type    || '';
  document.getElementById('dtfPrintType').value          = data.print_type      || '';
  document.getElementById('dtfQty').value                = data.qty             || 1;
  document.getElementById('dtfPrintLocation').value      = data.print_location  || '';
  document.getElementById('dtfSizes').value              = data.sizes_breakdown || '';
  document.getElementById('dtfPriceCharged').value       = data.price_charged   || '';
  document.getElementById('dtfProdCost').value           = data.production_cost || '';
  document.getElementById('dtfStage').value              = data.stage           || 'new_order';
  document.getElementById('dtfNotes').value              = data.notes           || '';
  document.getElementById('dtfArtworkPreview').style.display  = 'none';
  document.getElementById('dtfArtworkFile').value        = '';
  if (data.artwork) {
    const link = document.getElementById('dtfExistingArtworkLink');
    link.href        = '../' + data.artwork;
    link.textContent = data.artwork_name || 'Download current artwork';
    document.getElementById('dtfExistingArtwork').style.display = 'block';
  } else {
    document.getElementById('dtfExistingArtwork').style.display = 'none';
  }
  document.getElementById('dtfModalOverlay').classList.add('open');
}
function closeDtfModal() {
  document.getElementById('dtfModalOverlay').classList.remove('open');
}
function dtfPreviewArtwork(input) {
  if (!input.files || !input.files[0]) return;
  document.getElementById('dtfArtworkName').textContent       = input.files[0].name;
  document.getElementById('dtfArtworkPreview').style.display  = 'flex';
}
const dtfOverlay = document.getElementById('dtfModalOverlay');
if (dtfOverlay) dtfOverlay.addEventListener('click', function(e){ if(e.target===this) closeDtfModal(); });

// ── Decorated Product Edit Modal ─────────────────────────────
function openDecEditModal(p) {
  document.getElementById('decEditPid').value   = p.id      || '';
  document.getElementById('decEditName').value  = p.name    || '';
  document.getElementById('decEditPrice').value = p.price   || '';
  document.getElementById('decEditBadge').value = p.badge   || '';
  const catSel = document.getElementById('decEditCat');
  if (catSel) catSel.value = p.cat || '';
  const garSel = document.getElementById('decEditGarment');
  if (garSel) garSel.value = p.garment || '';
  document.querySelectorAll('#decEditSizes .size-check').forEach(cb => {
    cb.checked = (p.sizes || []).includes(cb.value);
  });
  const code = garSel && garSel.selectedIndex > 0
    ? (garSel.options[garSel.selectedIndex].dataset.code || '5000') : '5000';
  renderDecEditColors(code, p.colors || []);
  document.getElementById('decEditModalOverlay').classList.add('open');
}
function closeDecEditModal() {
  document.getElementById('decEditModalOverlay').classList.remove('open');
}
function refreshDecEditColors() {
  const garSel = document.getElementById('decEditGarment');
  const code = garSel && garSel.selectedIndex > 0
    ? (garSel.options[garSel.selectedIndex].dataset.code || '5000') : '5000';
  renderDecEditColors(code, []);
}
function renderDecEditColors(code, selectedColors) {
  const catalog = window.GARMENT_COLOR_CATALOG || {};
  const colors  = catalog[code] || catalog['5000'] || [];
  const wrap    = document.getElementById('decEditColors');
  const hidden  = document.getElementById('decEditColorsHidden');
  if (!wrap) return;
  wrap.innerHTML = ''; hidden.innerHTML = '';
  colors.forEach(({name, hex}) => {
    const r = parseInt(hex.slice(1,3),16), g = parseInt(hex.slice(3,5),16), b = parseInt(hex.slice(5,7),16);
    const light = (r*299 + g*587 + b*114)/1000 > 180;
    const sw = document.createElement('div');
    sw.className = 'fcswatch' + (selectedColors.includes(name) ? ' selected' : '');
    sw.dataset.color = name; sw.dataset.hex = hex;
    sw.style.cssText = `background:${hex};${light ? 'border:1px solid #ccc;' : ''}`;
    sw.title = name;
    sw.onclick = function() { this.classList.toggle('selected'); syncDecEditHiddenColors(); };
    wrap.appendChild(sw);
  });
  syncDecEditHiddenColors();
}
function syncDecEditHiddenColors() {
  const hidden = document.getElementById('decEditColorsHidden');
  hidden.innerHTML = '';
  document.querySelectorAll('#decEditColors .fcswatch.selected').forEach(sw => {
    const inp = document.createElement('input');
    inp.type = 'hidden'; inp.name = 'colors[]'; inp.value = sw.dataset.color;
    hidden.appendChild(inp);
  });
}
const decEditOverlay = document.getElementById('decEditModalOverlay');
if (decEditOverlay) decEditOverlay.addEventListener('click', function(e){ if(e.target===this) closeDecEditModal(); });
</script>
</body>
</html>
