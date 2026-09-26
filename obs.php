<?php
declare(strict_types=1);
/**
 * Clean OBS output for a Live Camera Studio.
 * Usage: add /obs.php?t=OBS_TOKEN as a Browser Source in OBS.
 * The URL is permanent — scene switches happen live via camera-status.php.
 */
require_once __DIR__ . '/lib/Camera.php';

$token  = (string)($_GET['t'] ?? '');
$studio = Camera::findByObsToken($token);
if (!$studio) { http_response_code(404); header('Content-Type:text/plain'); exit('Camera output not found.'); }

$statusUrl = url('camera-status.php?t=' . urlencode($token));
$cssV = @filemtime(__DIR__ . '/assets/camera-obs.css') ?: '1';
$jsV  = @filemtime(__DIR__ . '/assets/camera-obs.js') ?: '1';
?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Camera output — <?= e(SITE_NAME) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/camera-obs.css')) ?>?v=<?= $cssV ?>">
</head>
<body class="cam-output">
<div id="cam-stage" class="cam-stage"></div>
<script>
window.CAMERA = { statusUrl: <?= json_encode($statusUrl) ?>, interval: 2500 };
</script>
<script src="<?= e(url('assets/camera-obs.js')) ?>?v=<?= $jsV ?>"></script>
</body></html>
