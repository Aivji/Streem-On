<?php
declare(strict_types=1);
/**
 * Public low-latency viewer for the browser Live Studio (read-only, by obs_token).
 */
require_once __DIR__ . '/lib/Camera.php';

$token  = (string)($_GET['t'] ?? '');
$studio = Camera::findByObsToken($token);
if (!$studio) { http_response_code(404); header('Content-Type:text/plain'); exit('Stream not found.'); }

$signalUrl = url('camera-signal.php');
$cssV = @filemtime(__DIR__ . '/assets/live-studio.css') ?: '1';
$jsV  = @filemtime(__DIR__ . '/assets/live-studio.js') ?: '1';
?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($studio['name']) ?> — Live</title>
<link rel="icon" href="<?= site_favicon() ?>">
<link rel="stylesheet" href="<?= e(url('assets/live-studio.css')) ?>?v=<?= $cssV ?>">
</head>
<body class="live-viewer" style="background:#0d0c11">
<div class="pubbar"><span class="live">LIVE</span> <strong><?= e($studio['name']) ?></strong></div>
<div class="stage" style="height:calc(100vh - 45px)">
  <video id="view-video" autoplay playsinline></video>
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
