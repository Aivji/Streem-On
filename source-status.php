<?php
declare(strict_types=1);
// Live status of a chat source for the dashboard (owner-only, no secrets exposed).
// Reflects real backend/API state written by chat.php / LivePoller — never fakes it.
require_once __DIR__ . '/inc/helpers.php';
require_once __DIR__ . '/lib/Overlay.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$u = current_user();
if (!$u) { http_response_code(401); exit(json_encode(['error' => 'auth'])); }

$id = (int)($_GET['id'] ?? 0);
$o  = Overlay::find($id, (int)$u['id']);
if (!$o) { http_response_code(404); exit(json_encode(['error' => 'not_found'])); }

$mode = (($o['yt_mode'] ?? 'manual') === 'channel') ? 'channel' : 'manual';

echo json_encode([
    'source_type'     => (string)$o['source_type'],
    'mode'            => $mode,
    'channel_title'   => (string)($o['yt_channel_title'] ?? ''),
    'channel_id'      => (string)($o['yt_channel_id'] ?? ''),
    'video_id'        => (string)($o['yt_video_id'] ?? ''),
    'live_title'      => (string)($o['live_video_title'] ?? ''),
    'live_status'     => (string)($o['live_status'] ?? ''),
    'last_state'      => (string)($o['last_state'] ?? ''),
    'last_reason'     => (string)($o['last_reason'] ?? ''),
    'last_message_at' => (string)($o['last_message_at'] ?? ''),
    'last_checked_at' => (string)($o['last_checked_at'] ?? ''),
    'last_poll_at'    => (string)($o['last_poll_at'] ?? ''),
], JSON_UNESCAPED_UNICODE);
