/* ============================================================================
 * StreamOverlay — Browser Live Studio engine (no external media server)
 * ----------------------------------------------------------------------------
 * One file, two roles (window.LIVE.role):
 *   'publish'  capture any camera/mic -> edit in-browser (blur, colour,
 *              overlays) -> WebRTC-publish the EDITED output to viewers.
 *   'view'     receive the edited output (OBS Browser Source / public viewer).
 *
 * Signalling is short-poll JSON via camera-signal.php (works on plain PHP+MySQL).
 * Track identities stay stable for the whole session (canvas.captureStream +
 * a WebAudio destination), so switching camera/mic or changing effects never
 * needs renegotiation — viewers just keep receiving.
 * ========================================================================== */
(function () {
  'use strict';
  var CFG = window.LIVE || {};
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var rid = function () { return Math.random().toString(36).slice(2, 10); };
  function log(){ if (CFG.debug) try{ console.log.apply(console, arguments); }catch(e){} }

  /* ------------------------------------------------------------- Signalling */
  function Signal(opts) {
    this.url = opts.url; this.token = opts.token; this.as = opts.as;
    this.peer = opts.peer; this.onmsg = opts.onmsg || function () {};
    this.onlive = opts.onlive || function () {};
    this.cursor = 0; this.stopped = false; this.iceServers = null;
  }
  Signal.prototype._post = function (body) {
    return fetch(this.url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(Object.assign({ token: this.token, as: this.as, peer: this.peer }, body)),
      cache: 'no-store', keepalive: body.action === 'bye'
    }).then(function (r) { return r.json(); });
  };
  Signal.prototype.join = function () {
    var self = this;
    return this._post({ action: 'join' }).then(function (r) {
      if (r && r.iceServers) self.iceServers = r.iceServers;
      if (r) self.onlive(!!r.live);
      return r;
    });
  };
  Signal.prototype.send = function (to, kind, body) {
    return this._post({ action: 'send', to: to, kind: kind, body: JSON.stringify(body || {}) });
  };
  Signal.prototype.bye = function (to) { try { this._post({ action: 'bye', to: to }); } catch (e) {} };
  Signal.prototype.loop = function () {
    var self = this;
    if (self.stopped) return;
    self._post({ action: 'poll', cursor: self.cursor }).then(function (r) {
      if (self.stopped || !r || !r.ok) { schedule(); return; }
      self.cursor = r.cursor || self.cursor;
      if (typeof r.live !== 'undefined') self.onlive(!!r.live);
      (r.messages || []).forEach(function (m) {
        var b = {}; try { b = m.body ? JSON.parse(m.body) : {}; } catch (e) {}
        self.onmsg(m.from, m.kind, b);
      });
      schedule();
    }).catch(function () { schedule(); });
    function schedule() { if (!self.stopped) setTimeout(function () { self.loop(); }, CFG.interval || 1000); }
  };
  Signal.prototype.stop = function () { this.stopped = true; };

  /* ================================================================ PUBLISH */
  function Publisher() {
    this.raw = null;          // raw camera MediaStream (video)
    this.micStream = null;    // raw mic MediaStream (audio)
    this.output = null;       // edited MediaStream sent to viewers
    this.pcs = {};            // subId -> RTCPeerConnection
    this.running = false;
    this.seg = null; this.segReady = false; this.segBusy = false;
    this.opts = {
      mirror: true, blur: 0, bg: 'none', bgColor: '#101014', bgImage: null,
      brightness: 100, contrast: 100, saturate: 100, zoom: 1,
      lowerThird: '', showLower: false, showClock: false, logo: null,
      muted: false, gain: 1
    };
  }

  Publisher.prototype.init = function () {
    var self = this;
    this.videoEl = document.createElement('video');
    this.videoEl.autoplay = true; this.videoEl.muted = true; this.videoEl.playsInline = true;
    this.base = document.createElement('canvas');   // colour/zoom/mirror baked here
    this.out = $('#studio-canvas');                 // visible + captured output
    this.bctx = this.base.getContext('2d');
    this.octx = this.out.getContext('2d');
    this._loadSegmentation();
    return this._enumerate();
  };

  Publisher.prototype._enumerate = function () {
    var self = this;
    return navigator.mediaDevices.enumerateDevices().then(function (list) {
      var cams = $('#sel-cam'), mics = $('#sel-mic');
      if (cams) cams.innerHTML = ''; if (mics) mics.innerHTML = '';
      list.forEach(function (d) {
        if (d.kind === 'videoinput' && cams) cams.add(new Option(d.label || 'Camera', d.deviceId));
        if (d.kind === 'audioinput' && mics) mics.add(new Option(d.label || 'Microphone', d.deviceId));
      });
    }).catch(function () {});
  };

  Publisher.prototype._loadSegmentation = function () {
    var self = this;
    var s = document.createElement('script');
    s.src = 'https://cdn.jsdelivr.net/npm/@mediapipe/selfie_segmentation/selfie_segmentation.js';
    s.crossOrigin = 'anonymous';
    s.onload = function () {
      try {
        if (!window.SelfieSegmentation) return;
        self.seg = new window.SelfieSegmentation({ locateFile: function (f) {
          return 'https://cdn.jsdelivr.net/npm/@mediapipe/selfie_segmentation/' + f;
        }});
        self.seg.setOptions({ modelSelection: 1 });
        self.seg.onResults(function (res) { self._composite(res); self.segBusy = false; });
        self.segReady = true;
        var badge = $('#seg-status'); if (badge) { badge.textContent = 'Background AI ready'; badge.className = 'seg ok'; }
      } catch (e) { log('seg init failed', e); }
    };
    s.onerror = function () {
      var badge = $('#seg-status');
      if (badge) { badge.textContent = 'Background AI offline (needs internet)'; badge.className = 'seg off'; }
    };
    document.head.appendChild(s);
  };

  Publisher.prototype.getCamConstraints = function () {
    var res = ($('#sel-res') && $('#sel-res').value) || '1280x720';
    var wh = res.split('x');
    var dev = $('#sel-cam') && $('#sel-cam').value;
    return {
      video: Object.assign({ width: { ideal: +wh[0] }, height: { ideal: +wh[1] }, frameRate: { ideal: CFG.fps || 30 } },
        dev ? { deviceId: { exact: dev } } : {}),
      audio: false
    };
  };

  Publisher.prototype.startCamera = function () {
    var self = this;
    return navigator.mediaDevices.getUserMedia(this.getCamConstraints()).then(function (st) {
      if (self.raw) self.raw.getTracks().forEach(function (t) { t.stop(); });
      self.raw = st; self.videoEl.srcObject = st;
      return self.videoEl.play().catch(function () {});
    }).then(function () { return self._enumerate(); });
  };

  Publisher.prototype.startMic = function () {
    var self = this;
    var dev = $('#sel-mic') && $('#sel-mic').value;
    return navigator.mediaDevices.getUserMedia({
      audio: Object.assign({ echoCancellation: true, noiseSuppression: true, autoGainControl: true },
        dev ? { deviceId: { exact: dev } } : {}), video: false
    }).then(function (st) {
      if (self.micStream) self.micStream.getTracks().forEach(function (t) { t.stop(); });
      self.micStream = st;
      self._wireAudio(st);
    }).catch(function () { /* mic optional */ });
  };

  Publisher.prototype._wireAudio = function (st) {
    if (!this.actx) {
      this.actx = new (window.AudioContext || window.webkitAudioContext)();
      this.gain = this.actx.createGain();
      this.dest = this.actx.createMediaStreamDestination();
      this.gain.connect(this.dest);
    }
    if (this.srcNode) try { this.srcNode.disconnect(); } catch (e) {}
    this.srcNode = this.actx.createMediaStreamSource(st);
    this.srcNode.connect(this.gain);
    this.gain.gain.value = this.opts.muted ? 0 : this.opts.gain;
  };

  Publisher.prototype.start = function () {
    var self = this;
    return this.startCamera().then(function () { return self.startMic(); }).then(function () {
      var w = self.videoEl.videoWidth || 1280, h = self.videoEl.videoHeight || 720;
      self.base.width = self.out.width = w; self.base.height = self.out.height = h;
      // Stable output tracks — created ONCE, reused for every viewer.
      var vTrack = self.out.captureStream(CFG.fps || 30).getVideoTracks()[0];
      var tracks = [vTrack];
      if (self.dest) self.dest.stream.getAudioTracks().forEach(function (t) { tracks.push(t); });
      self.output = new MediaStream(tracks);
      self.running = true;
      self._render();
      self._connect();
      return true;
    });
  };

  Publisher.prototype._connect = function () {
    var self = this;
    this.sig = new Signal({
      url: CFG.signalUrl, token: CFG.token, as: 'pub', peer: 'pub',
      onmsg: function (from, kind, body) { self._onSignal(from, kind, body); }
    });
    this.sig.join().then(function () { self.sig.loop(); self._status(); });
  };

  Publisher.prototype._onSignal = function (from, kind, body) {
    var self = this, pc = this.pcs[from];
    if (kind === 'hello') {
      if (pc) { try { pc.close(); } catch (e) {} }
      pc = new RTCPeerConnection({ iceServers: this.sig.iceServers || CFG.iceServers || [] });
      this.pcs[from] = pc;
      this.output.getTracks().forEach(function (t) { pc.addTrack(t, self.output); });
      pc.onicecandidate = function (e) { if (e.candidate) self.sig.send(from, 'ice', { candidate: e.candidate }); };
      pc.onconnectionstatechange = function () {
        if (['failed', 'closed', 'disconnected'].indexOf(pc.connectionState) >= 0) { self._drop(from); }
        self._status();
      };
      pc.createOffer().then(function (o) { return pc.setLocalDescription(o); })
        .then(function () { self.sig.send(from, 'offer', { sdp: pc.localDescription }); });
    } else if (kind === 'answer' && pc) {
      pc.setRemoteDescription(body.sdp).catch(function (e) { log('answer err', e); });
    } else if (kind === 'ice' && pc && body.candidate) {
      pc.addIceCandidate(body.candidate).catch(function () {});
    } else if (kind === 'bye') { this._drop(from); }
  };

  Publisher.prototype._drop = function (id) {
    if (this.pcs[id]) { try { this.pcs[id].close(); } catch (e) {} delete this.pcs[id]; this._status(); }
  };

  Publisher.prototype._status = function () {
    var n = 0, self = this;
    Object.keys(this.pcs).forEach(function (k) { if (self.pcs[k].connectionState === 'connected') n++; });
    var el = $('#viewer-count'); if (el) el.textContent = n;
    var dot = $('#live-dot'); if (dot) dot.classList.toggle('on', this.running);
  };

  /* ---- the editing pipeline ------------------------------------------- */
  Publisher.prototype._drawBase = function () {
    var v = this.videoEl, b = this.base, ctx = this.bctx, o = this.opts;
    if (!v.videoWidth) return false;
    if (b.width !== v.videoWidth || b.height !== v.videoHeight) {
      b.width = this.out.width = v.videoWidth; b.height = this.out.height = v.videoHeight;
    }
    var w = b.width, h = b.height;
    var z = o.zoom || 1, sw = w / z, sh = h / z, sx = (w - sw) / 2, sy = (h - sh) / 2;
    ctx.save();
    ctx.filter = 'brightness(' + o.brightness + '%) contrast(' + o.contrast + '%) saturate(' + o.saturate + '%)';
    if (o.mirror) { ctx.translate(w, 0); ctx.scale(-1, 1); }
    ctx.drawImage(v, sx, sy, sw, sh, 0, 0, w, h);
    ctx.restore();
    return true;
  };

  Publisher.prototype._composite = function (res) {
    // Person-vs-background compositing using the segmentation mask.
    var ctx = this.octx, w = this.out.width, h = this.out.height, o = this.opts;
    ctx.save();
    ctx.clearRect(0, 0, w, h);
    ctx.drawImage(res.segmentationMask, 0, 0, w, h);
    ctx.globalCompositeOperation = 'source-in';
    ctx.drawImage(this.base, 0, 0, w, h);              // keep the person (edited base)
    ctx.globalCompositeOperation = 'destination-over'; // put a background behind
    if (o.bg === 'image' && o.bgImage) {
      ctx.drawImage(o.bgImage, 0, 0, w, h);
    } else if (o.bg === 'color') {
      ctx.fillStyle = o.bgColor; ctx.fillRect(0, 0, w, h);
    } else { // blur
      ctx.filter = 'blur(' + (o.blur || 12) + 'px)';
      ctx.drawImage(this.base, 0, 0, w, h);
      ctx.filter = 'none';
    }
    ctx.restore();
    this._drawOverlays(ctx);
  };

  Publisher.prototype._drawOverlays = function (ctx) {
    var o = this.opts, w = this.out.width, h = this.out.height;
    if (o.logo) { var lw = Math.round(w * 0.12); var lh = lw * (o.logo.height / o.logo.width);
      ctx.globalAlpha = 0.95; ctx.drawImage(o.logo, w - lw - 24, 24, lw, lh); ctx.globalAlpha = 1; }
    if (o.showClock) {
      var t = new Date().toLocaleTimeString();
      ctx.font = '600 ' + Math.round(h * 0.03) + 'px Inter, Arial, sans-serif';
      ctx.textBaseline = 'top';
      var tw = ctx.measureText(t).width;
      ctx.fillStyle = 'rgba(13,12,17,.55)'; ctx.fillRect(24, 24, tw + 24, h * 0.05);
      ctx.fillStyle = '#fff'; ctx.fillText(t, 36, 24 + h * 0.008);
    }
    if (o.showLower && o.lowerThird) {
      var fs = Math.round(h * 0.045), pad = fs * 0.5, y = h - fs * 2.2;
      ctx.font = '700 ' + fs + 'px Inter, Arial, sans-serif';
      var tw2 = ctx.measureText(o.lowerThird).width;
      var grd = ctx.createLinearGradient(24, 0, 24 + tw2 + pad * 2, 0);
      grd.addColorStop(0, '#9147ff'); grd.addColorStop(1, '#ff3b30');
      ctx.fillStyle = grd; roundRect(ctx, 24, y, tw2 + pad * 2, fs * 1.6, 10); ctx.fill();
      ctx.fillStyle = '#fff'; ctx.textBaseline = 'middle';
      ctx.fillText(o.lowerThird, 24 + pad, y + fs * 0.85);
    }
  };

  Publisher.prototype._render = function () {
    var self = this;
    function frame() {
      if (!self.running) return;
      var ok = self._drawBase();
      if (ok) {
        if (self.opts.bg !== 'none' && self.segReady) {
          if (!self.segBusy) { self.segBusy = true; try { self.seg.send({ image: self.base }); } catch (e) { self.segBusy = false; } }
          // _composite() (via onResults) paints the output + overlays
        } else {
          self.octx.clearRect(0, 0, self.out.width, self.out.height);
          self.octx.drawImage(self.base, 0, 0);
          self._drawOverlays(self.octx);
        }
      }
      requestAnimationFrame(frame);
    }
    requestAnimationFrame(frame);
  };

  Publisher.prototype.stop = function () {
    this.running = false;
    var self = this;
    Object.keys(this.pcs).forEach(function (k) { self.sig && self.sig.bye(k); self._drop(k); });
    if (this.sig) this.sig.stop();
    if (this.raw) this.raw.getTracks().forEach(function (t) { t.stop(); });
    if (this.micStream) this.micStream.getTracks().forEach(function (t) { t.stop(); });
    this._status();
  };

  /* =================================================================== VIEW */
  function Viewer() { this.pc = null; this.connected = false; this.helloTimer = null; }
  Viewer.prototype.start = function () {
    var self = this;
    this.video = $('#view-video');
    this.peer = 'sub_' + rid();
    this.sig = new Signal({
      url: CFG.signalUrl, token: CFG.token, as: 'sub', peer: this.peer,
      onmsg: function (from, kind, body) { self._onSignal(from, kind, body); },
      onlive: function (live) { self._live(live); }
    });
    this.sig.join().then(function () { self.sig.loop(); self._hello(); });
  };
  Viewer.prototype._live = function (live) {
    var wait = $('#view-wait');
    if (wait) wait.textContent = live ? 'Connecting to studio…' : 'Waiting for the studio to go live…';
  };
  Viewer.prototype._newPC = function () {
    var self = this;
    if (this.pc) { try { this.pc.close(); } catch (e) {} }
    var pc = new RTCPeerConnection({ iceServers: this.sig.iceServers || CFG.iceServers || [] });
    pc.onicecandidate = function (e) { if (e.candidate) self.sig.send('pub', 'ice', { candidate: e.candidate }); };
    pc.ontrack = function (e) {
      self.video.srcObject = e.streams[0];
      self.video.play().catch(function () {});
      self.connected = true;
      var w = $('#view-wait'); if (w) w.style.display = 'none';
      document.body.classList.add('connected');
    };
    pc.onconnectionstatechange = function () {
      if (['failed', 'disconnected', 'closed'].indexOf(pc.connectionState) >= 0) {
        self.connected = false; document.body.classList.remove('connected');
        var w = $('#view-wait'); if (w) { w.style.display = ''; w.textContent = 'Reconnecting…'; }
      }
    };
    this.pc = pc; return pc;
  };
  Viewer.prototype._hello = function () {
    var self = this;
    if (!this.connected) this.sig.send('pub', 'hello', {});
    this.helloTimer = setTimeout(function () { self._hello(); }, 4000); // retry until a studio answers
  };
  Viewer.prototype._onSignal = function (from, kind, body) {
    var self = this;
    if (kind === 'offer') {
      var pc = this._newPC();
      pc.setRemoteDescription(body.sdp)
        .then(function () { return pc.createAnswer(); })
        .then(function (a) { return pc.setLocalDescription(a); })
        .then(function () { self.sig.send('pub', 'answer', { sdp: pc.localDescription }); })
        .catch(function (e) { log('offer handle err', e); });
    } else if (kind === 'ice' && this.pc && body.candidate) {
      this.pc.addIceCandidate(body.candidate).catch(function () {});
    } else if (kind === 'bye') {
      this.connected = false; if (this.pc) { try { this.pc.close(); } catch (e) {} }
      document.body.classList.remove('connected');
      var w = $('#view-wait'); if (w) { w.style.display = ''; w.textContent = 'Studio ended. Waiting…'; }
    }
  };

  /* ------------------------------------------------------------- utilities */
  function roundRect(ctx, x, y, w, h, r) {
    ctx.beginPath(); ctx.moveTo(x + r, y);
    ctx.arcTo(x + w, y, x + w, y + h, r); ctx.arcTo(x + w, y + h, x, y + h, r);
    ctx.arcTo(x, y + h, x, y, r); ctx.arcTo(x, y, x + w, y, r); ctx.closePath();
  }
  function imgFromFile(file, cb) {
    var img = new Image(); img.onload = function () { cb(img); };
    img.src = URL.createObjectURL(file);
  }

  /* ------------------------------------------------------- publisher wiring */
  function wirePublisher() {
    var P = new Publisher();
    window._studio = P;
    P.init();
    function bind(id, ev, fn) { var el = $(id); if (el) el.addEventListener(ev, fn); }
    bind('#btn-start', 'click', function () {
      var b = $('#btn-start'); b.disabled = true; b.textContent = 'Starting…';
      P.start().then(function () {
        b.textContent = 'Live'; b.classList.add('is-live');
        $('#btn-stop').disabled = false;
        var pre = $('#pre-start'); if (pre) pre.style.display = 'none';
      }).catch(function (e) {
        b.disabled = false; b.textContent = 'Go live';
        alert('Could not start the camera/mic: ' + (e && e.message ? e.message : e) +
          '\n\nAllow camera & microphone access, and use HTTPS.');
      });
    });
    bind('#btn-stop', 'click', function () { P.stop(); $('#btn-start').textContent = 'Go live';
      $('#btn-start').classList.remove('is-live'); $('#btn-start').disabled = false; $('#btn-stop').disabled = true; });
    bind('#sel-cam', 'change', function () { if (P.running) P.startCamera(); });
    bind('#sel-mic', 'change', function () { if (P.running) P.startMic(); });
    bind('#opt-mirror', 'change', function (e) { P.opts.mirror = e.target.checked; });
    bind('#opt-bg', 'change', function (e) {
      P.opts.bg = e.target.value;
      $('#blur-row').style.display = e.target.value === 'blur' ? '' : 'none';
      $('#bgcolor-row').style.display = e.target.value === 'color' ? '' : 'none';
      $('#bgimg-row').style.display = e.target.value === 'image' ? '' : 'none';
    });
    bind('#opt-blur', 'input', function (e) { P.opts.blur = +e.target.value; });
    bind('#opt-bgcolor', 'input', function (e) { P.opts.bgColor = e.target.value; });
    bind('#opt-bgimg', 'change', function (e) { if (e.target.files[0]) imgFromFile(e.target.files[0], function (im) { P.opts.bgImage = im; }); });
    bind('#opt-bright', 'input', function (e) { P.opts.brightness = +e.target.value; });
    bind('#opt-contrast', 'input', function (e) { P.opts.contrast = +e.target.value; });
    bind('#opt-sat', 'input', function (e) { P.opts.saturate = +e.target.value; });
    bind('#opt-zoom', 'input', function (e) { P.opts.zoom = +e.target.value; });
    bind('#opt-lower', 'input', function (e) { P.opts.lowerThird = e.target.value; });
    bind('#opt-showlower', 'change', function (e) { P.opts.showLower = e.target.checked; });
    bind('#opt-clock', 'change', function (e) { P.opts.showClock = e.target.checked; });
    bind('#opt-logo', 'change', function (e) { if (e.target.files[0]) imgFromFile(e.target.files[0], function (im) { P.opts.logo = im; }); });
    bind('#opt-mute', 'change', function (e) { P.opts.muted = e.target.checked; if (P.gain) P.gain.gain.value = e.target.checked ? 0 : P.opts.gain; });
    bind('#opt-gain', 'input', function (e) { P.opts.gain = +e.target.value / 100; if (P.gain && !P.opts.muted) P.gain.gain.value = P.opts.gain; });
    window.addEventListener('beforeunload', function () { P.stop(); });
  }

  /* ------------------------------------------------------------------ boot */
  document.addEventListener('DOMContentLoaded', function () {
    if (!navigator.mediaDevices && CFG.role === 'publish') {
      alert('This browser has no camera access. Use a modern browser over HTTPS.'); return;
    }
    if (CFG.role === 'publish') wirePublisher();
    else { var V = new Viewer(); window._viewer = V; V.start(); }
  });
})();
