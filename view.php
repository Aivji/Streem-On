<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/helpers.php';
require_once __DIR__ . '/lib/Overlay.php';
// Cache-busting: append each asset's modification time so OBS and any proxy
// must fetch a fresh copy after every upload.
if (!function_exists('obs_asset_v')) {
    function obs_asset_v(string $rel): string {
        $f = __DIR__ . '/' . $rel;
        return is_file($f) ? (string)filemtime($f) : '1';
    }
}


// Transparent, cache-free page for OBS Browser Source.
header('X-Frame-Options: SAMEORIGIN');
header('Cache-Control: no-store');

$token = (string)($_GET['t'] ?? '');
$overlay = ($token !== '' && preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) ? Overlay::byToken($token) : null;

// Custom-kind products render their own uploaded HTML with an injected settings adapter.
// A custom product never falls through to the chat renderer: if its HTML is missing
// we show a clear, OBS-safe diagnostic instead of silently showing a chat overlay.
if ($overlay && Overlay::isCustom($overlay)) {
    if (!empty($overlay['product_html'])) { Overlay::renderCustomPage($overlay); exit; }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset=utf-8><title>Overlay</title>'
       . '<style>html,body{margin:0;height:100%;background:transparent;overflow:hidden;'
       . 'font:14px/1.5 system-ui,sans-serif;color:#f1edf8}#n{position:absolute;top:14px;right:14px;'
       . 'max-width:62%;padding:8px 12px;background:rgba(23,19,34,.82);border-radius:8px;text-align:right}</style>'
       . '<div id=n>This custom overlay has no HTML uploaded yet. Ask the admin to add the overlay HTML to this product.</div>';
    exit;
}

$ok = $overlay !== null;
$settings = $ok ? ($overlay['settings'] ?: json_encode(default_settings())) : json_encode(default_settings());
?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>OBS Chat Overlay</title>
<link rel="stylesheet" href="<?= e(url('assets/renderer.css')) ?>?v=<?= obs_asset_v('assets/renderer.css') ?>">
</head><body>
<div id="chat"></div>
<div id="status" role="status"></div>
<div id="overlay-config" hidden
     data-ok="<?= $ok ? '1' : '0' ?>"
     data-token="<?= e($token) ?>"
     data-poll="<?= e(url('chat.php')) ?>"
     data-settings="<?= e($settings) ?>"
     data-asset-v="<?= e(obs_asset_v('assets/renderer.js')) ?>"></div>
<script type="module" src="<?= e(url('assets/live.js')) ?>?v=<?= obs_asset_v('assets/live.js') ?>"></script>
</body></html>
