<?php
declare(strict_types=1);
/**
 * Mobile publisher — connect a phone camera (or DJI Mimo screen mirroring) to a
 * studio via its publish_token. No login: the token in the link is the secret.
 * The edited output is mirrored to OBS exactly like the desktop studio.
 */
require_once __DIR__ . '/lib/Camera.php';
require_once __DIR__ . '/inc/live-ui.php';

$token  = (string)($_GET['p'] ?? '');
$studio = Camera::findByPublishToken($token);
if (!$studio) { http_response_code(404); header('Content-Type:text/plain'); exit('Invalid or expired studio link.'); }

$signalUrl = url('camera-signal.php');
$cssV = @filemtime(__DIR__ . '/assets/live-studio.css') ?: '1';
$jsV  = @filemtime(__DIR__ . '/assets/live-studio.js') ?: '1';
$appV = @filemtime(__DIR__ . '/assets/app.css') ?: '1';
?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#0d0c11">
<title>Phone Camera — <?= e($studio['name']) ?></title>
<link rel="icon" href="<?= site_favicon() ?>">
<link rel="stylesheet" href="<?= e(url('assets/app.css')) ?>?v=<?= $appV ?>">
<link rel="stylesheet" href="<?= e(url('assets/live-studio.css')) ?>?v=<?= $cssV ?>">
</head>
<body style="background:var(--bg,#0d0c11);color:#efeef4;margin:0;padding:14px;font-family:Inter,system-ui,Arial,sans-serif">
<h2 style="margin:4px 0 2px">📱 Phone Camera → <?= e($studio['name']) ?></h2>
<p style="margin:0 0 12px;color:#a29db4;font-size:14px">Press <b>Go live</b> and allow camera + mic. Your edited video mirrors straight to OBS.</p>
<div class="studio-wrap">
  <div><?php live_studio_stage(); ?></div>
  <?php live_studio_controls(); ?>
</div>
<script>
window.LIVE = {
  role: 'publish',
  token: <?= json_encode($token) ?>,
  signalUrl: <?= json_encode($signalUrl) ?>,
  iceServers: <?= json_encode(ice_servers(), JSON_UNESCAPED_SLASHES) ?>,
  fps: 30, interval: 1000
};
</script>
<script src="<?= e(url('assets/live-studio.js')) ?>?v=<?= $jsV ?>"></script>
</body></html>
