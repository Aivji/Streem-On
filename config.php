<?php
declare(strict_types=1);
/*
 |----------------------------------------------------------------------
 | StreamOverlay — configuration (12-factor / environment driven)
 |----------------------------------------------------------------------
 | On Railway (or any host) set the environment variables below. Nothing
 | secret is committed to Git. For local dev you can copy .env.example to
 | .env, or just edit the fallback defaults at the bottom of each line.
 |
 | Database resolution order:
 |   1) MYSQL_URL / DATABASE_URL  (mysql://user:pass@host:port/dbname)
 |   2) individual MYSQLHOST / MYSQLPORT / MYSQLDATABASE / MYSQLUSER / MYSQLPASSWORD
 |      (these are the names Railway's MySQL plugin exposes)
 |   3) individual DB_HOST / DB_PORT / DB_NAME / DB_USER / DB_PASS
 |   4) the local fallback defaults
 */

/* ---- tiny env helpers ---- */
function env_str(string $key, string $default = ''): string {
    $v = getenv($key);
    if ($v === false || $v === '') $v = $_ENV[$key] ?? $_SERVER[$key] ?? '';
    return $v !== '' ? (string)$v : $default;
}

/* ---- Load a local .env file if present (simple KEY=VALUE parser) ---- */
(function (): void {
    $f = __DIR__ . '/.env';
    if (!is_file($f)) return;
    foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k); $v = trim($v);
        if ((str_starts_with($v, '"') && str_ends_with($v, '"')) ||
            (str_starts_with($v, "'") && str_ends_with($v, "'"))) $v = substr($v, 1, -1);
        if (getenv($k) === false) { putenv("$k=$v"); $_ENV[$k] = $v; }
    }
})();

/* ---- Resolve database settings ---- */
(function (): void {
    $host = ''; $port = 3306; $name = ''; $user = ''; $pass = '';

    // 1) Connection URL (Railway exposes MYSQL_URL; many PaaS use DATABASE_URL)
    $urlRaw = env_str('MYSQL_URL', env_str('DATABASE_URL'));
    if ($urlRaw !== '') {
        $p = parse_url($urlRaw);
        if ($p !== false) {
            $host = $p['host'] ?? '';
            $port = (int)($p['port'] ?? 3306);
            $user = isset($p['user']) ? urldecode($p['user']) : '';
            $pass = isset($p['pass']) ? urldecode($p['pass']) : '';
            $name = isset($p['path']) ? ltrim($p['path'], '/') : '';
        }
    }

    // 2) Railway individual vars, then 3) generic DB_* vars, then 4) fallback.
    if ($host === '') $host = env_str('MYSQLHOST', env_str('DB_HOST', '127.0.0.1'));
    if ($port === 0)  $port = 3306;
    $port = (int)env_str('MYSQLPORT', env_str('DB_PORT', (string)$port));
    if ($name === '') $name = env_str('MYSQLDATABASE', env_str('DB_NAME', 'streamoverlay'));
    if ($user === '') $user = env_str('MYSQLUSER', env_str('DB_USER', 'root'));
    if ($pass === '') $pass = env_str('MYSQLPASSWORD', env_str('DB_PASS', ''));

    define('DB_HOST', $host);
    define('DB_PORT', $port);
    define('DB_NAME', $name);
    define('DB_USER', $user);
    define('DB_PASS', $pass);
})();

/* ---- Site ---- */
define('SITE_NAME',    env_str('SITE_NAME', 'StreamOverlay'));
define('SITE_TAGLINE', env_str('SITE_TAGLINE', 'Premium OBS Overlays for YouTube & Twitch'));
// Leave empty to auto-detect from the request. Example: 'https://yourapp.up.railway.app'
define('SITE_URL',     env_str('SITE_URL', ''));

/* ---- Security ---- */
define('APP_SECRET', env_str('APP_SECRET', 'change-this-to-a-long-random-secret-please'));

/* ---- First admin (created by the installer / boot migration if no admin exists) ---- */
define('SEED_ADMIN_EMAIL',    env_str('SEED_ADMIN_EMAIL', 'admin@streamoverlay.local'));
define('SEED_ADMIN_PASSWORD', env_str('SEED_ADMIN_PASSWORD', 'admin12345'));
define('SEED_ADMIN_NAME',     env_str('SEED_ADMIN_NAME', 'Administrator'));

/* ---- Live Camera Studio: media server (companion service, optional) ---- */
define('MEDIA_RTMP_INGEST',    env_str('MEDIA_RTMP_INGEST', 'rtmp://your-media-server:1935/live'));
define('MEDIA_SRT_INGEST',     env_str('MEDIA_SRT_INGEST', 'srt://your-media-server:8890'));
define('MEDIA_WHEP_BASE',      env_str('MEDIA_WHEP_BASE', 'https://your-media-server:8889'));
define('MEDIA_HLS_BASE',       env_str('MEDIA_HLS_BASE', 'https://your-media-server:8888'));
define('MEDIA_WEBHOOK_SECRET', env_str('MEDIA_WEBHOOK_SECRET', 'change-this-media-webhook-secret'));

/* ---- Live Studio (browser WebRTC) — works with NO external media server ----
 | The in-browser Live Studio captures any webcam/phone camera, edits it (blur,
 | color, overlays) and mirrors the edited output to OBS over WebRTC. Only STUN
 | is needed for same-machine / same-LAN OBS. Add a TURN server (optional) to
 | make it work across different networks / strict firewalls.
 */
define('STUN_URLS', env_str('STUN_URLS', 'stun:stun.l.google.com:19302,stun:stun1.l.google.com:19302'));
define('TURN_URLS', env_str('TURN_URLS', ''));           // e.g. turn:turn.example.com:3478
define('TURN_USERNAME', env_str('TURN_USERNAME', ''));
define('TURN_CREDENTIAL', env_str('TURN_CREDENTIAL', ''));

/** ICE server list for RTCPeerConnection, as a JSON-ready array. */
function ice_servers(): array {
    $out = [];
    foreach (array_filter(array_map('trim', explode(',', STUN_URLS))) as $u) {
        $out[] = ['urls' => $u];
    }
    if (TURN_URLS !== '') {
        $turn = ['urls' => array_values(array_filter(array_map('trim', explode(',', TURN_URLS))))];
        if (TURN_USERNAME !== '')   $turn['username']   = TURN_USERNAME;
        if (TURN_CREDENTIAL !== '') $turn['credential'] = TURN_CREDENTIAL;
        $out[] = $turn;
    }
    return $out;
}

date_default_timezone_set(env_str('APP_TZ', 'UTC'));
