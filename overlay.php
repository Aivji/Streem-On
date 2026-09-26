<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/lib/Overlay.php';
// Cache-busting: append each asset's modification time so OBS and any proxy
// must fetch a fresh copy after every upload.
if (!function_exists('obs_asset_v')) {
    function obs_asset_v(string $rel): string {
        $f = __DIR__ . '/' . $rel;
        return is_file($f) ? (string)filemtime($f) : '1';
    }
}

$u = require_login();
$uid = (int)$u['id'];

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$o = Overlay::find($id, $uid);
if (!$o) { http_response_code(404); page_head('Not found'); echo '<div class="note">Overlay not found.</div>'; page_foot(); exit; }

$msg = null; $err = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $pdo = db();
    $action = $_POST['action'] ?? '';
    // Actions that target a sibling instance carry their own overlay id; default to current.
    $targetId = (int)($_POST['overlay_id'] ?? $id);
    $target = Overlay::find($targetId, $uid);

    if ($action === 'save_source') {
        // The chat source is SHARED by every overlay of this key (one poll feeds all).
        require_once __DIR__ . '/lib/YouTube.php';
        require_once __DIR__ . '/lib/LivePoller.php';
        $type   = ($_POST['source_type'] ?? 'demo') === 'youtube' ? 'youtube' : 'demo';
        $ytMode = ($_POST['yt_mode'] ?? 'manual') === 'channel' ? 'channel' : 'manual';
        $apiKey = trim((string)($_POST['yt_api_key'] ?? '')) ?: null;
        $akid   = (int)$o['access_key_id'];
        $sid    = Overlay::ensureSource($pdo, $akid);

        if ($type === 'demo') {
            // Back to demo: clear temporary live state, keep any saved channel info.
            $pdo->prepare("UPDATE chat_sources SET source_type='demo', live_chat_id=NULL, next_page_token=NULL, live_status=NULL, last_poll_at=NULL, last_message_at=NULL WHERE id=?")->execute([$sid]);
            $pdo->prepare('DELETE FROM chat_messages WHERE source_id=?')->execute([$sid]);
            $pdo->prepare("UPDATE overlays SET source_type='demo', source_id=? WHERE access_key_id=? AND user_id=?")->execute([$sid, $akid, $uid]);
            $msg = 'Demo mode enabled for all overlays on this key.';
        } elseif ($ytMode === 'channel') {
            // AUTOMATIC channel mode — verify the channel via the official API first.
            $channelUrl = trim((string)($_POST['yt_channel_url'] ?? ''));
            if ($apiKey === null)          $err = 'Enter your YouTube Data API key first.';
            elseif ($channelUrl === '')    $err = 'Enter your YouTube channel URL or @handle.';
            else {
                try {
                    $ch = LivePoller::connectChannel($pdo, new YouTube($apiKey), $sid, $apiKey, $channelUrl);
                    // keep legacy per-overlay columns loosely in sync for old readers
                    $pdo->prepare("UPDATE overlays SET source_type='youtube', yt_api_key=?, yt_video_id=NULL, source_id=? WHERE access_key_id=? AND user_id=?")
                        ->execute([$apiKey, $sid, $akid, $uid]);
                    audit('yt_channel_connect', 'key #' . $akid . ' ' . $ch['id']);
                    $msg = 'Channel connected: ' . ($ch['title'] ?: $ch['id']) . '. Chat will connect automatically whenever this channel goes live.';
                } catch (Throwable $ex) {
                    $err = 'Could not connect channel: ' . LivePoller::friendlyError($ex->getMessage());
                }
            }
        } else {
            // MANUAL video mode — unchanged behaviour (kept as a fallback).
            $video = trim((string)($_POST['yt_video_id'] ?? ''));
            if ($video !== '' && preg_match('~(?:v=|youtu\.be/|/live/|/embed/)([A-Za-z0-9_-]{11})~', $video, $m)) $video = $m[1];
            $video = $video !== '' ? substr($video, 0, 40) : null;
            $pdo->prepare("UPDATE chat_sources SET source_type='youtube', yt_mode='manual', yt_api_key=?, yt_video_id=?, live_chat_id=NULL, next_page_token=NULL, live_status=NULL, last_checked_at=NULL, last_poll_at=NULL, last_message_at=NULL WHERE id=?")
                ->execute([$apiKey, $video, $sid]);
            // Switching the live video invalidates any buffered messages from the
            // previous stream — clear them so overlays start fresh.
            $pdo->prepare('DELETE FROM chat_messages WHERE source_id=?')->execute([$sid]);
            $pdo->prepare("UPDATE overlays SET source_type='youtube', yt_api_key=?, yt_video_id=?, source_id=? WHERE access_key_id=? AND user_id=?")
                ->execute([$apiKey, $video, $sid, $akid, $uid]);
            $msg = 'Chat source saved for all overlays on this key.';
        }
    } elseif ($action === 'regen' && $target) {
        $pdo->prepare('UPDATE overlays SET token=? WHERE id=? AND user_id=?')->execute([gen_token(), $targetId, $uid]);
        $msg = 'A new overlay URL was generated. Update OBS with the new URL.';
    } elseif ($action === 'add_overlay') {
        $mode = ($_POST['mode'] ?? 'vertical') === 'horizontal' ? 'horizontal' : 'vertical';
        $sid = Overlay::ensureSource($pdo, (int)$o['access_key_id']);
        $name = trim((string)($_POST['name'] ?? '')) ?: ($o['product_title'] . ' — ' . ucfirst($mode));
        $newId = Overlay::createInstance($pdo, (int)$o['access_key_id'], $uid, (int)$o['product_id'], $sid, $name, $mode);
        audit('overlay_add', 'key #' . $o['access_key_id'] . ' mode ' . $mode);
        redirect('overlay.php?id=' . $newId);
    } elseif ($action === 'duplicate' && $target) {
        $sid = Overlay::ensureSource($pdo, (int)$o['access_key_id']);
        $ins = $pdo->prepare('INSERT INTO overlays (access_key_id,user_id,product_id,name,enabled,source_id,token,source_type,settings)
                              VALUES (?,?,?,?,1,?,?,?,?)');
        $ins->execute([(int)$target['access_key_id'], $uid, (int)$target['product_id'],
                       mb_substr(((string)($target['name'] ?? $o['product_title'])) . ' copy', 0, 120),
                       $sid, gen_token(), 'demo', (string)($target['settings'] ?: Overlay::settingsForMode('vertical'))]);
        $newId = (int)$pdo->lastInsertId();
        redirect('overlay.php?id=' . $newId);
    } elseif ($action === 'rename' && $target) {
        $pdo->prepare('UPDATE overlays SET name=? WHERE id=? AND user_id=?')
            ->execute([mb_substr(trim((string)($_POST['name'] ?? '')), 0, 120) ?: null, $targetId, $uid]);
        $msg = 'Overlay renamed.';
    } elseif ($action === 'toggle_enabled' && $target) {
        $pdo->prepare('UPDATE overlays SET enabled=1-enabled WHERE id=? AND user_id=?')->execute([$targetId, $uid]);
        $msg = 'Overlay ' . (((int)$target['enabled']) ? 'disabled' : 'enabled') . '.';
    } elseif ($action === 'reset_overlay' && $target) {
        $pdo->prepare('UPDATE overlays SET settings=? WHERE id=? AND user_id=?')
            ->execute([Overlay::settingsForMode(Overlay::modeOf($target)), $targetId, $uid]);
        $msg = 'Overlay reset to defaults for its mode.';
    } elseif ($action === 'set_mode' && $target) {
        $mode = ($_POST['mode'] ?? 'vertical') === 'horizontal' ? 'horizontal' : 'vertical';
        $s = json_decode((string)($target['settings'] ?: '{}'), true) ?: [];
        if (!isset($s['layout']) || !is_array($s['layout'])) $s['layout'] = [];
        $s['layout']['mode'] = $mode;
        $pdo->prepare('UPDATE overlays SET settings=? WHERE id=? AND user_id=?')
            ->execute([json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $targetId, $uid]);
        $msg = 'Overlay switched to ' . $mode . ' mode.';
    } elseif ($action === 'delete_overlay' && $target) {
        $count = (int)($pdo->query('SELECT COUNT(*) c FROM overlays WHERE access_key_id=' . (int)$o['access_key_id'])->fetch()['c'] ?? 0);
        if ($count <= 1) { $err = 'You cannot delete the only overlay for this key. Duplicate one first if you want a fresh start.'; }
        else {
            $pdo->prepare('DELETE FROM overlays WHERE id=? AND user_id=?')->execute([$targetId, $uid]);
            audit('overlay_delete', 'overlay #' . $targetId);
            if ($targetId === $id) redirect('overlay.php?id=' . (int)$pdo->query('SELECT id FROM overlays WHERE access_key_id=' . (int)$o['access_key_id'] . ' ORDER BY id LIMIT 1')->fetch()['id']);
            $msg = 'Overlay deleted.';
        }
    }
    if ($id !== $targetId) $o = Overlay::find($id, $uid) ?: $o;
    else $o = Overlay::find($id, $uid);
}

$instances = Overlay::instancesForKey((int)$o['access_key_id'], $uid);
$obsUrl = Overlay::obsUrl($o);
$expired = $o['expires_at'] !== null && strtotime($o['expires_at']) < time();
$active = $o['key_status'] === 'active' && !$expired;
$isCustom = Overlay::isCustom($o);
$mode = Overlay::modeOf($o);
page_head('Manage overlay');
?>
<div class="sec-h">
  <div><h2><?= e($o['product_title']) ?></h2><p>Key <span class="mono"><?= e($o['key_code']) ?></span> · <?= $active ? '<span class="badge active">Active</span>' : '<span class="badge expired">Inactive</span>' ?></p></div>
  <a class="btn btn-ghost" href="<?= e(url('dashboard.php')) ?>">← Back</a>
</div>
<?php if ($msg): ?><div class="flash"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="err"><?= e($err) ?></div><?php endif; ?>
<?php if (!$active): ?><div class="err">This overlay's key is not active. It will not stream chat until the admin re-activates the key.</div><?php endif; ?>

<div class="panel">
  <div class="sec-h" style="margin-bottom:12px">
    <div><h2>Overlays for this key</h2><p class="sub" style="margin:0">Run several at once in OBS — each is independent, with its own URL and design. They share one chat source.</p></div>
    <div style="display:flex;gap:8px">
      <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="action" value="add_overlay"><input type="hidden" name="mode" value="vertical">
        <button class="btn btn-ghost btn-sm">+ Vertical</button></form>
      <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="action" value="add_overlay"><input type="hidden" name="mode" value="horizontal">
        <button class="btn btn-ghost btn-sm">+ Horizontal</button></form>
    </div>
  </div>
  <div class="table-wrap"><table>
    <thead><tr><th>Overlay</th><th>Mode</th><th>Status</th><th>Chat</th><th>OBS URL</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($instances as $it):
      $imode = Overlay::modeOf($it);
      $ienabled = (int)($it['enabled'] ?? 1) === 1;
      $iurl = Overlay::obsUrl($it);
      $current = (int)$it['id'] === (int)$o['id'];
      // source health comes from the shared source columns on $o (same key)
    ?>
      <tr<?= $current ? ' style="background:#ffffff08"' : '' ?>>
        <td>
          <strong><?= e($it['name'] ?: ($o['product_title'] . ' #' . $it['id'])) ?></strong>
          <?php if ($current): ?> <span class="badge">editing</span><?php endif; ?>
          <br>
          <form method="post" style="display:flex;gap:6px;margin-top:4px">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="action" value="rename"><input type="hidden" name="overlay_id" value="<?= (int)$it['id'] ?>">
            <input type="text" name="name" value="<?= e($it['name'] ?? '') ?>" placeholder="Name" style="font-size:12px;padding:3px 6px;width:150px">
            <button class="btn btn-ghost btn-sm">Rename</button>
          </form>
        </td>
        <td>
          <span class="tag"><?= e(ucfirst($imode)) ?></span>
          <?php if (!$isCustom): ?>
          <form method="post" style="margin-top:4px">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="action" value="set_mode"><input type="hidden" name="overlay_id" value="<?= (int)$it['id'] ?>">
            <select name="mode" onchange="this.form.submit()" style="font-size:12px;padding:2px 4px">
              <option value="vertical" <?= $imode==='vertical'?'selected':'' ?>>Vertical</option>
              <option value="horizontal" <?= $imode==='horizontal'?'selected':'' ?>>Horizontal</option>
            </select>
          </form>
          <?php endif; ?>
        </td>
        <td><span class="badge <?= $ienabled ? 'active' : 'expired' ?>"><?= $ienabled ? 'Enabled' : 'Disabled' ?></span></td>
        <td><?= $o['source_type']==='youtube' ? 'YouTube' : 'Demo' ?></td>
        <td style="max-width:220px">
          <div class="copybox" style="margin:0">
            <input type="text" readonly value="<?= e($iurl) ?>" style="font-size:11px" onclick="this.select()">
            <button type="button" class="btn btn-ghost btn-sm" onclick="navigator.clipboard.writeText('<?= e($iurl) ?>');this.textContent='Copied!'">Copy</button>
          </div>
        </td>
        <td style="text-align:right;white-space:nowrap">
          <?php if (!$current): ?><a class="btn btn-ghost btn-sm" href="<?= e(url('overlay.php?id=' . (int)$it['id'])) ?>">Customise</a><?php endif; ?>
          <a class="btn btn-ghost btn-sm" href="<?= e($iurl) ?>" target="_blank" rel="noopener">Preview</a>
          <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="overlay_id" value="<?= (int)$it['id'] ?>">
            <button class="btn btn-ghost btn-sm" name="action" value="toggle_enabled"><?= $ienabled ? 'Disable' : 'Enable' ?></button>
            <button class="btn btn-ghost btn-sm" name="action" value="duplicate">Duplicate</button>
            <button class="btn btn-ghost btn-sm" name="action" value="regen" onclick="return confirm('Generate a new URL? The old one stops working in OBS.')">Regen URL</button>
            <button class="btn btn-ghost btn-sm" name="action" value="reset_overlay" onclick="return confirm('Reset this overlay design to defaults?')">Reset</button>
            <button class="btn btn-danger btn-sm" name="action" value="delete_overlay" onclick="return confirm('Delete this overlay instance?')">Delete</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
</div>

<div class="panel">
  <h2>OBS Browser Source URL — <?= e($o['name'] ?: ('#' . $o['id'])) ?></h2>
  <p class="sub">In OBS: <b>Sources → + → Browser</b>, paste this URL, set size to 1920×1080. This URL is unique to this overlay.</p>
  <div class="copybox">
    <input type="text" id="obsUrl" readonly value="<?= e($obsUrl) ?>">
    <button class="btn btn-primary" onclick="navigator.clipboard.writeText(document.getElementById('obsUrl').value);this.textContent='Copied!'">Copy</button>
  </div>
</div>

<div class="panel">
  <h2>Overlay health</h2>
  <div class="table-wrap"><table>
    <tbody>
      <tr><td>Key / token</td><td><?= $active ? '<span class="badge active">Active</span>' : '<span class="badge expired">Inactive</span>' ?> · this instance <?= ((int)$o['enabled']===1)?'<span class="badge active">Enabled</span>':'<span class="badge expired">Disabled</span>' ?></td></tr>
      <tr><td>Chat source</td><td id="hbSource">
        <?php if ($o['source_type']!=='youtube'): ?>Demo mode
        <?php elseif (($o['yt_mode']??'manual')==='channel'): ?>YouTube · <b>Automatic</b> · channel <?= e($o['yt_channel_title'] ?: ($o['yt_channel_id'] ?: '—')) ?>
        <?php else: ?>YouTube · <b>Manual</b> · video <?= e($o['yt_video_id'] ?: '—') ?><?php endif; ?>
      </td></tr>
      <?php if ($o['source_type']==='youtube' && (($o['yt_mode']??'manual')==='channel')): ?>
      <tr><td>Live status</td><td id="hbLive" data-id="<?= (int)$o['id'] ?>"><?php
        $ls = (string)($o['live_status'] ?? '');
        if ($ls==='live') echo '🟢 <b>Connected</b> — streaming chat' . ($o['live_video_title'] ? ' · ' . e($o['live_video_title']) : '') . ' · video ' . e($o['yt_video_id'] ?: '—');
        elseif ($ls==='detecting') echo '🟡 Checking for a live stream…';
        elseif ($ls==='error') echo '🔴 Unable to connect' . ($o['last_reason'] ? ' · ' . e($o['last_reason']) : '');
        else echo '⚪ Channel connected — no active livestream. It will connect automatically when the channel goes live.';
      ?></td></tr>
      <?php endif; ?>
      <tr><td>Last poll</td><td id="hbPoll"><?= e($o['last_poll_at'] ?: 'never') ?> <?= $o['last_state'] ? ('· ' . e($o['last_state']) . ($o['last_reason'] ? ' (' . e($o['last_reason']) . ')' : '')) : '' ?></td></tr>
      <tr><td>Last message received</td><td id="hbMsg"><?= e($o['last_message_at'] ?: '—') ?></td></tr>
      <tr><td>Current mode</td><td><?= e(ucfirst($mode)) ?></td></tr>
      <tr><td>Settings saved</td><td><?= !empty($o['settings']) ? 'Yes' : 'Defaults' ?></td></tr>
    </tbody></table></div>
  <p class="hint">If chat is not appearing: confirm the key is Active, this instance is Enabled, the source is set to YouTube with a valid API key and a currently-live video, and OBS has refreshed the Browser Source.</p>
</div>

<?php if (!$isCustom): ?>
<div class="panel">
  <h2>Chat source <span class="hint" style="font-weight:400">· shared by all overlays on this key</span></h2>
  <p class="sub">Choose where messages come from. Demo mode shows sample messages so you can test the look instantly.</p>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="action" value="save_source">
    <div class="field">
      <label>Source</label>
      <select name="source_type" id="srcType">
        <option value="demo" <?= $o['source_type']==='demo'?'selected':'' ?>>Demo mode (sample messages)</option>
        <option value="youtube" <?= $o['source_type']==='youtube'?'selected':'' ?>>YouTube live chat</option>
      </select>
    </div>
<?php
      $curYtMode = (($o['yt_mode'] ?? 'manual') === 'channel') ? 'channel' : 'manual';
      $isYT      = $o['source_type'] === 'youtube';
      // Automatic is the recommended default for new setups; existing manual
      // sources (with a saved video id) keep Manual selected.
      $autoSel   = ($curYtMode === 'channel') ? true : (($isYT && !empty($o['yt_video_id'])) ? false : true);
    ?>
    <div id="ytFields" style="<?= $isYT?'':'display:none' ?>">
      <div class="field"><label>YouTube Data API key</label>
        <input type="text" name="yt_api_key" value="<?= e($o['yt_api_key']) ?>" placeholder="AIza...">
        <div class="hint">A free key from Google Cloud. No billing is needed to read a public live chat. Used for both modes below.</div>
        <details class="yt-help">
          <summary>How do I get my API key? (about 2 minutes)</summary>
          <ol class="yt-steps">
            <li>Open <b>Google Cloud Console</b> and create a project (or pick an existing one).</li>
            <li>Enable <b>“YouTube Data API v3”</b> for that project.</li>
            <li>Go to <b>Credentials → Create credentials → API key</b> and copy the <span class="mono">AIza…</span> key into the box above.</li>
            <li>Recommended: open <b>Edit API key → API restrictions</b> and restrict it to <b>YouTube Data API v3</b>.</li>
          </ol>
          <div class="yt-links">
            <a class="btn btn-ghost btn-sm" href="https://console.cloud.google.com/projectcreate" target="_blank" rel="noopener">1 · New project ↗</a>
            <a class="btn btn-ghost btn-sm" href="https://console.cloud.google.com/apis/library/youtube.googleapis.com" target="_blank" rel="noopener">2 · Enable API ↗</a>
            <a class="btn btn-primary btn-sm" href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener">3 · Get API key ↗</a>
          </div>
        </details>
      </div>

      <div class="field">
        <label>Chat connection</label>
        <div class="yt-mode-pick" style="display:flex;gap:18px;flex-wrap:wrap">
          <label style="display:flex;gap:7px;align-items:center;font-weight:400;cursor:pointer">
            <input type="radio" name="yt_mode" value="channel" <?= $autoSel?'checked':'' ?>> <span><b>Automatic</b> — YouTube channel <span class="badge active" style="font-size:10px">Recommended</span></span>
          </label>
          <label style="display:flex;gap:7px;align-items:center;font-weight:400;cursor:pointer">
            <input type="radio" name="yt_mode" value="manual" <?= $autoSel?'':'checked' ?>> <span><b>Manual</b> — single live video</span>
          </label>
        </div>
      </div>

      <div id="ytAuto" style="<?= $autoSel?'':'display:none' ?>">
        <div class="field"><label>YouTube channel URL or @handle</label>
          <input type="text" name="yt_channel_url" id="ytChannelUrl" value="<?= e($o['yt_channel_url'] ?? '') ?>" placeholder="https://www.youtube.com/@yourchannel">
          <div class="hint">Connect your channel <b>once</b>. The system automatically finds your current live stream and its chat, and reconnects by itself whenever you go live again — no need to update a video link each time.</div>
        </div>
      </div>

      <div id="ytManual" style="<?= $autoSel?'display:none':'' ?>">
        <div class="field"><label>Live video ID or URL</label>
          <input type="text" name="yt_video_id" id="ytVideoId" value="<?= e($o['yt_video_id']) ?>" placeholder="dQw4w9WgXcQ or full URL">
          <div class="hint">Paste your live stream link; we extract the ID automatically. You must update this for each new stream (or use Automatic mode).</div>
        </div>
        <div class="field yt-channel">
          <label>Quick open your channel <span class="hint" style="font-weight:400">· saved in this browser</span></label>
          <div class="copybox">
            <input type="url" id="ytChannel" placeholder="https://www.youtube.com/@yourchannel">
            <button type="button" class="btn btn-ghost" id="ytChannelSave">Save</button>
            <a class="btn btn-ghost" id="ytChannelLive" target="_blank" rel="noopener">Open Live</a>
            <a class="btn btn-primary" id="ytChannelOpen" target="_blank" rel="noopener">Open channel</a>
          </div>
          <div class="hint">Save your channel link once, then open it here to copy your current live-stream URL and paste it above. <b>Open Live</b> jumps straight to your live page.</div>
        </div>
      </div>
    </div>
    <button class="btn btn-primary" id="ytSaveBtn">Save source</button>
  </form>
</div>
<?php endif; ?>

<div class="panel">
  <div class="sec-h" style="margin-bottom:14px">
    <div><h2>Customise the look <span class="hint" style="font-weight:400">· <?= e($o['name'] ?: ('#' . $o['id'])) ?> · <?= e(ucfirst($mode)) ?></span></h2><p class="sub" style="margin:0">Changes preview live and save to this overlay only.</p></div>
    <div style="display:flex;gap:8px">
      <?php if (!$isCustom): ?><button class="btn btn-ghost btn-sm" id="btnSample">Add sample</button><?php endif; ?>
      <button class="btn btn-ghost btn-sm" id="btnReset">Reset</button>
      <button class="btn btn-primary btn-sm" id="btnSave">Save design</button>
    </div>
  </div>
  <div class="editor-grid">
    <div class="editor-controls" id="controls"></div>
    <div class="editor-preview">
      <iframe id="preview" src="<?= $isCustom ? e(Overlay::obsUrl($o)) : (e(url('assets/preview.html')).'?v='.e(obs_asset_v('assets/preview.html') . '-' . obs_asset_v('assets/renderer.js'))) ?>" title="preview"></iframe>
    </div>
  </div>
</div>

<script>
  var _srcType = document.getElementById('srcType');
  if (_srcType) _srcType.addEventListener('change', e => {
    document.getElementById('ytFields').style.display = e.target.value === 'youtube' ? '' : 'none';
  });
  // Automatic (channel) vs Manual (single video) sub-panels + button label.
  (function(){
    var radios = document.querySelectorAll('input[name="yt_mode"]');
    var auto = document.getElementById('ytAuto'), man = document.getElementById('ytManual'), btn = document.getElementById('ytSaveBtn');
    if (!radios.length) return;
    function apply(){
      var v = (Array.prototype.find.call(radios, function(r){return r.checked;})||{}).value || 'channel';
      if (auto) auto.style.display = v === 'channel' ? '' : 'none';
      if (man)  man.style.display  = v === 'channel' ? 'none' : '';
      if (btn)  btn.textContent    = v === 'channel' ? 'Connect channel' : 'Save source';
    }
    Array.prototype.forEach.call(radios, function(r){ r.addEventListener('change', apply); });
    apply();
  })();
  (function(){
    var key = 'ythub_channel_<?= (int)$o['access_key_id'] ?>';
    var input = document.getElementById('ytChannel');
    var saveBtn = document.getElementById('ytChannelSave');
    var openA = document.getElementById('ytChannelOpen');
    var liveA = document.getElementById('ytChannelLive');
    if(!input) return;
    function norm(v){ v=(v||'').trim(); if(v && !/^https?:\/\//i.test(v)) v='https://'+v; return v; }
    function liveUrl(v){ try{ var u=new URL(v); return u.origin + u.pathname.replace(/\/+$/,'') + '/live'; }catch(e){ return ''; } }
    function apply(v){
      if(openA){ if(v){ openA.href=v; openA.style.opacity=''; } else { openA.removeAttribute('href'); openA.style.opacity='.45'; } }
      if(liveA){ var lu=v?liveUrl(v):''; if(lu){ liveA.href=lu; liveA.style.opacity=''; } else { liveA.removeAttribute('href'); liveA.style.opacity='.45'; } }
    }
    var saved=''; try{ saved=localStorage.getItem(key)||''; }catch(e){}
    input.value=saved; apply(saved);
    saveBtn.addEventListener('click', function(){
      var v=norm(input.value); input.value=v;
      try{ localStorage.setItem(key, v); }catch(e){}
      apply(v);
      var t=saveBtn.textContent; saveBtn.textContent='Saved \u2713'; setTimeout(function(){ saveBtn.textContent=t; }, 1200);
    });
    [openA, liveA].forEach(function(a){ if(a) a.addEventListener('click', function(e){ if(!a.getAttribute('href')){ e.preventDefault(); input.focus(); } }); });
  })();
  // Live status of the connected source (owner-only endpoint; reflects real
  // backend/API state, never a fake "Connected").
  (function(){
    var live = document.getElementById('hbLive'); var poll = document.getElementById('hbPoll'); var msg = document.getElementById('hbMsg');
    var id = live && live.getAttribute('data-id'); if (!id) return;
    var STATUS = <?= json_encode(url('source-status.php')) ?>;
    function ago(ts){ if(!ts) return '—'; var t=Date.parse(ts.replace(' ','T')+'Z'); if(isNaN(t)) return ts; var s=Math.max(0,Math.round((Date.now()-t)/1000)); if(s<60) return s+'s ago'; if(s<3600) return Math.round(s/60)+'m ago'; return Math.round(s/3600)+'h ago'; }
    function esc(x){ var d=document.createElement('div'); d.textContent=x==null?'':String(x); return d.innerHTML; }
    function render(j){
      if (live){ var h;
        if (j.live_status==='live') h='🟢 <b>Connected</b> — streaming chat'+(j.live_title?' · '+esc(j.live_title):'')+' · video '+esc(j.video_id||'—');
        else if (j.live_status==='detecting') h='🟡 Checking for a live stream…';
        else if (j.live_status==='error') h='🔴 Unable to connect'+(j.last_reason?' · '+esc(j.last_reason):'');
        else h='⚪ Channel connected — no active livestream. It will connect automatically when the channel goes live.';
        live.innerHTML=h;
      }
      if (poll) poll.textContent=(j.last_poll_at?ago(j.last_poll_at):'never')+(j.last_state?' · '+j.last_state+(j.last_reason?' ('+j.last_reason+')':''):'');
      if (msg)  msg.textContent=j.last_message_at?ago(j.last_message_at):'—';
    }
    function tick(){ fetch(STATUS+'?id='+encodeURIComponent(id),{cache:'no-store'}).then(function(r){return r.json();}).then(render).catch(function(){}); }
    setInterval(tick, 5000); tick();
  })();
  window.OVERLAY = {
    token: <?= json_encode($o['token']) ?>,
    settings: <?= $o['settings'] ?: 'null' ?>,
    schema: <?= $isCustom ? ($o['product_schema'] ? json_encode(json_decode((string)$o['product_schema'], true)) : '{}') : 'null' ?>,
    saveUrl: <?= json_encode(url('save-settings.php')) ?>,
    schemaUrl: <?= json_encode(url('assets/settings.schema.json').'?v='.obs_asset_v('assets/settings.schema.json')) ?>,
    csrf: <?= json_encode(csrf_token()) ?>
  };
</script>
<link rel="stylesheet" href="<?= e(url('assets/editor.css')) ?>?v=<?= obs_asset_v('assets/editor.css') ?>">
<script type="module" src="<?= e(url('assets/editor.js')) ?>?v=<?= obs_asset_v('assets/editor.js') ?>"></script>
<?php page_foot();
