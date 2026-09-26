<?php
declare(strict_types=1);
/**
 * Shared markup for the browser Live Studio publisher (studio-live.php + phone.php).
 * Emits the video stage + the editing control panel. All behaviour is driven by
 * assets/live-studio.js reading window.LIVE.
 */
function live_studio_stage(): void { ?>
  <div class="stage">
    <canvas id="studio-canvas"></canvas>
    <div class="badge-live"><span id="live-dot" class="live-dot"></span> Live Studio</div>
    <div class="viewers">👁 <b id="viewer-count">0</b> in OBS/viewers</div>
    <div class="pre-start" id="pre-start">
      <h3>🎥 Start your camera</h3>
      <p>Allow camera &amp; microphone, then press <b>Go live</b>. Your edited video appears here and is mirrored to OBS through your output link — no extra software.</p>
    </div>
  </div>
<?php }

function live_studio_controls(): void { ?>
  <div class="ctrls">
    <div class="card">
      <button id="btn-start" class="btn-live">Go live</button>
      <div style="height:8px"></div>
      <button id="btn-stop" class="btn-stop" disabled>Stop</button>
      <p style="margin:10px 0 0"><span id="seg-status" class="seg">Loading background AI…</span></p>
    </div>

    <div class="card">
      <h4>Source</h4>
      <div class="field"><label>Camera</label><select id="sel-cam"></select></div>
      <div class="field"><label>Microphone</label><select id="sel-mic"></select></div>
      <div class="row2">
        <div class="field"><label>Quality</label>
          <select id="sel-res">
            <option value="1280x720">720p (recommended)</option>
            <option value="1920x1080">1080p</option>
            <option value="640x360">360p (low bandwidth)</option>
          </select></div>
      </div>
      <label class="chk"><input type="checkbox" id="opt-mirror" checked> Mirror me</label>
    </div>

    <div class="card">
      <h4>Background</h4>
      <div class="field"><label>Effect</label>
        <select id="opt-bg">
          <option value="none">None</option>
          <option value="blur">Blur background</option>
          <option value="image">Replace with image</option>
          <option value="color">Solid colour</option>
        </select></div>
      <div class="field" id="blur-row" style="display:none"><label>Blur strength</label>
        <input type="range" id="opt-blur" min="2" max="30" value="12"></div>
      <div class="field" id="bgcolor-row" style="display:none"><label>Colour</label>
        <input type="color" id="opt-bgcolor" value="#101014" style="width:100%;height:38px;background:none;border:1px solid var(--line);border-radius:9px"></div>
      <div class="field" id="bgimg-row" style="display:none"><label>Background image</label>
        <input type="file" id="opt-bgimg" accept="image/*"></div>
    </div>

    <div class="card">
      <h4>Picture</h4>
      <div class="field"><label>Brightness</label><input type="range" id="opt-bright" min="50" max="150" value="100"></div>
      <div class="field"><label>Contrast</label><input type="range" id="opt-contrast" min="50" max="150" value="100"></div>
      <div class="field"><label>Saturation</label><input type="range" id="opt-sat" min="0" max="200" value="100"></div>
      <div class="field"><label>Zoom</label><input type="range" id="opt-zoom" min="1" max="2.5" step="0.05" value="1"></div>
    </div>

    <div class="card">
      <h4>Overlays</h4>
      <label class="chk" style="margin-bottom:8px"><input type="checkbox" id="opt-showlower"> Show name banner</label>
      <div class="field"><input type="text" id="opt-lower" placeholder="Your name / title"></div>
      <label class="chk" style="margin-bottom:8px"><input type="checkbox" id="opt-clock"> Show clock</label>
      <div class="field"><label>Logo (top-right)</label><input type="file" id="opt-logo" accept="image/*"></div>
    </div>

    <div class="card">
      <h4>Audio</h4>
      <label class="chk" style="margin-bottom:8px"><input type="checkbox" id="opt-mute"> Mute microphone</label>
      <div class="field"><label>Mic volume</label><input type="range" id="opt-gain" min="0" max="200" value="100"></div>
    </div>
  </div>
<?php }
