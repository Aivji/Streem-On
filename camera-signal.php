<?php
declare(strict_types=1);
/**
 * WebRTC signaling relay for the browser Live Studio.
 *
 * No external media server: publishers (studio-live.php / phone.php) and viewers
 * (obs.php / live.php) exchange SDP offers/answers and ICE candidates through this
 * tiny MySQL-backed mailbox using short polling. Everything is scoped to one
 * studio "room" and gated by a token:
 *   - publishers authenticate with the studio publish_token (as=pub)
 *   - viewers authenticate with the read-only obs_token (as=sub)
 *
 * Actions (JSON or form; GET or POST):
 *   join  -> validate token, return {room, iceServers, live}
 *   poll  -> {messages:[{from,kind,body}], cursor, live}   (pub poll = heartbeat)
 *   send  -> relay {to,kind,body} to another peer
 *   bye   -> notify a peer we are leaving
 */
require_once __DIR__ . '/lib/Camera.php';
if (function_exists('session_write_close')) @session_write_close(); // release session lock for fast polling

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function j($x){ echo json_encode($x, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); exit; }
function fail(string $e, int $code = 400){ http_response_code($code); j(['ok'=>false,'error'=>$e]); }

/* ---- inputs (accept JSON body or normal form/query params) ---- */
$in = $_GET + $_POST;
$ct = $_SERVER['CONTENT_TYPE'] ?? '';
if (stripos($ct, 'application/json') !== false) {
    $raw = file_get_contents('php://input') ?: '';
    $j = json_decode($raw, true);
    if (is_array($j)) $in = $j + $in;
}

$action = (string)($in['action'] ?? '');
$token  = (string)($in['token'] ?? '');
$as     = (string)($in['as'] ?? 'sub');           // 'pub' | 'sub'
$peer   = (string)($in['peer'] ?? '');

$peerOk = fn(string $p): bool => $p !== '' && strlen($p) <= 48 && (bool)preg_match('/^[A-Za-z0-9_-]+$/', $p);
if (!$peerOk($peer)) fail('bad_peer');

/* ---- resolve the room + authorize the token for the claimed role ---- */
$studio = $as === 'pub' ? Camera::findByPublishToken($token) : Camera::findByObsToken($token);
if (!$studio) fail('bad_token', 403);
if ((int)$studio['enabled'] !== 1) j(['ok'=>true,'enabled'=>false]);
$room = (int)$studio['id'];

/* ---- opportunistic garbage collection of stale relay rows ---- */
try { db()->prepare("DELETE FROM camera_signals WHERE created_at < (NOW() - INTERVAL 120 SECOND)")->execute(); } catch (Throwable) {}

switch ($action) {
    case 'join':
        if ($as === 'pub') Camera::touchLive($room);
        j([
            'ok'         => true,
            'room'       => $room,
            'iceServers' => ice_servers(),
            'live'       => Camera::isLive($studio),
            'name'       => $studio['name'] ?? 'Live',
        ]);
        // no break (j exits)

    case 'poll':
        $cursor = (int)($in['cursor'] ?? 0);
        if ($as === 'pub') Camera::touchLive($room); // an actively-polling publisher IS live
        $st = db()->prepare("SELECT id, from_peer, kind, body FROM camera_signals
                             WHERE room_id=? AND to_peer=? AND id>? ORDER BY id ASC LIMIT 100");
        $st->execute([$room, $peer, $cursor]);
        $rows = $st->fetchAll();
        $max = $cursor;
        $msgs = [];
        foreach ($rows as $r) {
            $max = max($max, (int)$r['id']);
            $msgs[] = ['from'=>$r['from_peer'], 'kind'=>$r['kind'], 'body'=>$r['body']];
        }
        // Consume delivered messages so the mailbox stays tiny.
        if ($max > $cursor) {
            db()->prepare("DELETE FROM camera_signals WHERE room_id=? AND to_peer=? AND id<=?")
                ->execute([$room, $peer, $max]);
        }
        // Refresh studio row for accurate live flag when a viewer polls.
        $fresh = Camera::findByObsToken((string)$studio['obs_token']) ?: $studio;
        j(['ok'=>true, 'cursor'=>$max, 'messages'=>$msgs, 'live'=>Camera::isLive($fresh)]);

    case 'send':
        $to   = (string)($in['to'] ?? '');
        $kind = (string)($in['kind'] ?? '');
        $body = $in['body'] ?? '';
        if (!is_string($body)) $body = json_encode($body, JSON_UNESCAPED_SLASHES);
        if (!$peerOk($to)) fail('bad_to');
        if ($kind === '' || strlen($kind) > 24) fail('bad_kind');
        if (strlen((string)$body) > 200000) fail('too_big');
        if ($as === 'pub') Camera::touchLive($room);
        db()->prepare("INSERT INTO camera_signals (room_id,to_peer,from_peer,kind,body) VALUES (?,?,?,?,?)")
            ->execute([$room, $to, $peer, $kind, (string)$body]);
        j(['ok'=>true]);

    case 'bye':
        $to = (string)($in['to'] ?? '');
        if ($peerOk($to)) {
            db()->prepare("INSERT INTO camera_signals (room_id,to_peer,from_peer,kind,body) VALUES (?,?,?,?,?)")
                ->execute([$room, $to, $peer, 'bye', '']);
        }
        j(['ok'=>true]);

    default:
        fail('bad_action');
}
