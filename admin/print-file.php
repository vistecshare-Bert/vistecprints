<?php
// Serves a print-ready design PNG to logged-in admins.
//   ?f=VGX-...-1-front.png            → download
//   ?f=VGX-...-1-front.png&inline=1   → show in browser (thumbnails)
session_start();
if (empty($_SESSION['vp_admin'])) { http_response_code(403); exit('Not logged in.'); }

require_once __DIR__ . '/../print-files-lib.php';

$f = (string)($_GET['f'] ?? '');
if (!vp_is_print_file_name($f)) { http_response_code(400); exit('Bad file name.'); }
$path = VP_PRINT_ORDERS . $f;
if (!is_file($path)) { http_response_code(404); exit('Print file not found.'); }

header('Content-Type: image/png');
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . (!empty($_GET['inline']) ? 'inline' : 'attachment') . '; filename="' . $f . '"');
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
readfile($path);
