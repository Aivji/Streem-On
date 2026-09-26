<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/helpers.php';
require_once __DIR__ . '/lib/Overlay.php';
header('Content-Type: application/json');
$u = current_user();
if (!$u) { http_response_code(401); exit(json_encode(['ok' => false, 'error' => 'auth'])); }

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in) || !hash_equals(csrf_token(), (string)($in['_csrf'] ?? ''))) {
    http_response_code(419); exit(json_encode(['ok' => false, 'error' => 'csrf']));
}
$token = (string)($in['token'] ?? '');
$settings = $in['settings'] ?? null;
if (!is_array($settings)) { http_response_code(400); exit(json_encode(['ok' => false, 'error' => 'bad'])); }

// validate ownership & clamp against the overlay's schema
$st = db()->prepare('SELECT o.id, p.kind AS product_kind, p.overlay_schema AS product_schema
                     FROM overlays o JOIN products p ON p.id=o.product_id
                     WHERE o.token=? AND o.user_id=? LIMIT 1');
$st->execute([$token, (int)$u['id']]);
$row = $st->fetch();
if (!$row) { http_response_code(404); exit(json_encode(['ok' => false, 'error' => 'notfound'])); }

// Custom overlays validate against their own embedded schema; chat overlays use the built-in one.
if (($row['product_kind'] ?? 'chat') === 'custom' && !empty($row['product_schema'])) {
    $schema = json_decode((string)$row['product_schema'], true) ?: [];
} else {
    $schema = json_decode(file_get_contents(__DIR__ . '/assets/settings.schema.json'), true) ?: [];
}
$clean = [];
foreach ($schema as $group => $fields) {
    $clean[$group] = [];
    foreach ($fields as $key => $f) {
        $v = $settings[$group][$key] ?? $f['default'] ?? null;
        switch ($f['type'] ?? 'text') {
            case 'number':  $v = max($f['min'] ?? -1e9, min($f['max'] ?? 1e9, (float)$v)); break;
            case 'boolean': $v = (bool)$v; break;
            case 'enum':    if (!in_array($v, $f['options'] ?? [], true)) $v = $f['default'] ?? null; break;
            case 'color':   if (!is_string($v) || !preg_match('/^#[0-9a-fA-F]{6}$/', $v)) $v = $f['default'] ?? '#ffffff'; break;
            default:        $v = is_string($v) ? mb_substr($v, 0, 2000) : (string)($f['default'] ?? '');
        }
        $clean[$group][$key] = $v;
    }
}
$json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
db()->prepare('UPDATE overlays SET settings=? WHERE id=?')->execute([$json, (int)$row['id']]);
echo json_encode(['ok' => true]);
