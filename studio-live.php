<?php
declare(strict_types=1);
/**
 * Browser Live Studio — publisher (studio owner).
 * Captures any camera/phone camera, edits it in-browser and mirrors the edited
 * output to OBS + viewers over WebRTC. No external media server required.
 */
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/lib/Camera.php';
require_once __DIR__ . '/inc/live-ui.php';

$u = require_login();
$uid = (int)$u['id'];
$studioId = (int)($_GET['id'] ?? 0);
$studio = $studioId ? Camera::find($studioId, $uid) : null;
if (!$studio) { http_response_code(404); page_head('Live Studio');
    echo '<div class="panel"><h2>Studio not found</h2><a class="btn" href="'.e(url('dashboard.php')).'">← Dashboard</a></div>';
    page_foot(); exit; }

$pubToken = Camera::ensurePublishToken($studioId, $uid);
$obsUrl   = url('obs.php?t='   . $studio['obs_token']);
$liveUrl  = url('live.php?t='  . $studio['obs_token']);
$phoneUrl = url('phone.php?p=' . $pubToken);
$signalUrl= url('camera-signal.php');
$cssV = @filemtime(__DIR__ . '/assets/live-studio.css') ?: '1';
$jsV  = @filemtime(__DIR__ . '/assets/live-studio.js') ?: '1';

page_head('Live Studio');
?>
<link rel="stylesheet" href="<?= e(url('assets/live-studio.css')) ?>?v=<?= $cssV ?>">

<div class="sec-h">
  <div><h2>🎥 <?= e($studio['name']) ?> — Live Studio</h2>
    <p class="sub">Any webcam or phone → edit here → mirrored to OBS. No extra software.</p></div>
  <div><a class="btn btn-ghost" href="<?= e(url('camera.php?id='.$studioId)) ?>">← Studio settings</a></div>
</div>

<div class="studio-wrap">
  <div>
    <?php live_studio_stage(); ?>
    <div class="card" style="margin-top:14px">
      <h4>OBS &amp; sharing links</h4>
      <div class="share">
        <label class="hint"><b>OBS Browser Source</b> — paste this URL in OBS (Sources → + → Browser). Set 1280×720.</label>
        <div class="u"><input readonly value="<?= e($obsUrl) ?>" onclick="this.select()"><button class="cp" data-copy="<?= e($obsUrl) ?>">Copy</button></div>
        <label class="hint" style="margin-top:8px"><b>Connect your phone</b> (DJI Mimo screen / any phone camera) — open this on the phone and press Go live:</label>
        <div class="u"><input readonly value="<?= e($phoneUrl) ?>" onclick="this.select()"><button class="cp" data-copy="<?= e($phoneUrl) ?>">Copy</button></div>
        <div class="qr" id="qr"></div>
        <label class="hint" style="margin-top:8px"><b>Public viewer</b> (share to watch):</label>
        <div class="u"><input readonly value="<?= e($liveUrl) ?>" onclick="this.select()"><button class="cp" data-copy="<?= e($liveUrl) ?>">Copy</button></div>
      </div>
    </div>
  </div>
  <?php live_studio_controls(); ?>
</div>

<script>
window.LIVE = {
  role: 'publish',
  token: <?= json_encode($pubToken) ?>,
  signalUrl: <?= json_encode($signalUrl) ?>,
  iceServers: <?= json_encode(ice_servers(), JSON_UNESCAPED_SLASHES) ?>,
  fps: 30, interval: 1000
};
</script>
<script src="<?= e(url('assets/live-studio.js')) ?>?v=<?= $jsV ?>"></script>
<script>
document.addEventListener('click', function(e){
  var b = e.target.closest('[data-copy]'); if(!b) return;
  navigator.clipboard.writeText(b.getAttribute('data-copy')).then(function(){
    var t=b.textContent; b.textContent='Copied'; setTimeout(function(){b.textContent=t;},1200);
  });
});
(function(){ // optional QR for the phone link (graceful if CDN blocked)
  var s=document.createElement('script');
  s.src='https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js';
  s.onload=function(){ try{ new QRCode(document.getElementById('qr'),{text:<?= json_encode($phoneUrl) ?>,width:150,height:150}); }catch(e){} };
  s.onerror=function(){ var q=document.getElementById('qr'); if(q) q.style.display='none'; };
  document.head.appendChild(s);
})();
</script>
<?php page_foot();
