<?php
declare(strict_types=1);
/**
 * OBS output for the browser Live Studio.
 * Add /obs.php?t=OBS_TOKEN as a Browser Source in OBS. It receives the studio's
 * EDITED video over WebRTC and renders it full-frame (transparent when idle).
 * The URL never changes.
 */
require_once __DIR__ . '/lib/Camera.php';

$token  = (string)($_GET['t'] ?? '');
$studio = Camera::findByObsToken($token);
if (!$studio) { http_response_code(404); header('Content-Type:text/plain'); exit('Camera output not found.'); }

$signalUrl = url('camera-signal.php');
$cssV = @filemtime(__DIR__ . '/assets/live-studio.css') ?: '1';
$jsV  = @filemtime(__DIR__ . '/assets/live-studio.js') ?: '1';
?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Camera output — <?= e(SITE_NAME) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/live-studio.css')) ?>?v=<?= $cssV ?>">
</head>
<body class="live-viewer transparent">
<div class="stage">
  <video id="view-video" autoplay playsinline muted></video>
  <div id="view-wait">Waiting for the studio to go live…</div>
</div>
<script>
window.LIVE = {
  role: 'view',
  token: <?= json_encode($token) ?>,
  signalUrl: <?= json_encode($signalUrl) ?>,
  iceServers: <?= json_encode(ice_servers(), JSON_UNESCAPED_SLASHES) ?>,
  interval: 1000
};
</script>
<script src="<?= e(url('assets/live-studio.js')) ?>?v=<?= $jsV ?>"></script>
</body></html>
