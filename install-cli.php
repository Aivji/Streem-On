<?php
declare(strict_types=1);
/*
 | CLI installer / migrator — run at container boot (see docker-entrypoint.sh).
 | Waits for the database to accept connections, then creates/verifies all
 | tables and seeds the first admin + sample products. Safe to run repeatedly.
 |
 | Usage:  php install-cli.php
 */
require_once __DIR__ . '/inc/helpers.php';

$maxTries = (int)(getenv('DB_WAIT_TRIES') ?: 30);
$delay    = (int)(getenv('DB_WAIT_DELAY') ?: 2); // seconds

fwrite(STDOUT, "[install] connecting to " . DB_HOST . ":" . DB_PORT . "...\n");
$pdo = null;
for ($i = 1; $i <= $maxTries; $i++) {
    try {
        $pdo = db();
        $pdo->query('SELECT 1');
        fwrite(STDOUT, "[install] database is up (try $i).\n");
        break;
    } catch (Throwable $e) {
        fwrite(STDOUT, "[install] db not ready (try $i/$maxTries): " . $e->getMessage() . "\n");
        if ($i === $maxTries) {
            fwrite(STDERR, "[install] giving up waiting for the database.\n");
            exit(1);
        }
        sleep($delay);
    }
}

try {
    migrate($pdo);
    fwrite(STDOUT, "[install] tables created / verified.\n");

    $n = (int)$pdo->query("SELECT COUNT(*) c FROM users WHERE role='admin'")->fetch()['c'];
    if ($n === 0) {
        $st = $pdo->prepare('INSERT INTO users (name,email,password_hash,role) VALUES (?,?,?,?)');
        $st->execute([SEED_ADMIN_NAME, SEED_ADMIN_EMAIL, password_hash(SEED_ADMIN_PASSWORD, PASSWORD_DEFAULT), 'admin']);
        fwrite(STDOUT, "[install] admin created: " . SEED_ADMIN_EMAIL . "\n");
    } else {
        fwrite(STDOUT, "[install] admin already exists (skipped).\n");
    }

    $hasSamples = (int)$pdo->query("SELECT COUNT(*) c FROM products WHERE slug='neon-chat'")->fetch()['c'];
    if ($hasSamples === 0) {
        $seed = [
            ['neon-chat','Neon Chat Overlay','overlay','Animated transparent live-chat overlay with a glowing moving border.',
             "A premium OBS chat overlay for YouTube & Twitch live streams. Transparent cards, animated shine border, Super Chat / member / sub highlights and full customisation.",
             "Transparent, stream-safe design\nAnimated glowing perimeter\nSuper Chat, membership & sub highlights\nHindi + emoji friendly\nFull colour, size and animation controls",'Included with your key',1,1,1],
            ['minimal-chat','Minimal Chat Overlay','overlay','Clean, distraction-free chat with subtle fade animations.',
             "A minimalist chat overlay that keeps the focus on your gameplay while showing recent messages cleanly.",
             "Ultra-light design\nFade / slide animations\nSpam & duplicate filtering\nAvatar + badge options",'Included with your key',1,1,2],
            ['follower-goal','Follower Goal Widget','tool','Animated goal bar for followers, subs or donations.',
             "A configurable goal-bar browser source you can point at your targets.",
             "Smooth animated progress\nCustom colours\nOBS browser source",'Contact for access',0,1,3],
            ['chat-mod-script','Chat Moderation Script','script','Auto-moderation helper script for keeping chat clean.',
             "A helper script that filters spam and blocked words before they hit your overlay.",
             "Blocked words & users\nSpam / duplicate limits\nLink hiding",'Contact for access',0,1,4],
        ];
        $ins = $pdo->prepare('INSERT INTO products (slug,title,category,short_desc,description,features,price_label,is_activatable,active,sort_order) VALUES (?,?,?,?,?,?,?,?,?,?)');
        foreach ($seed as $s) $ins->execute($s);
        fwrite(STDOUT, "[install] " . count($seed) . " sample products added.\n");
    } else {
        fwrite(STDOUT, "[install] products already present (skipped).\n");
    }
    fwrite(STDOUT, "[install] done.\n");
} catch (Throwable $e) {
    fwrite(STDERR, "[install] FAILED: " . $e->getMessage() . "\n");
    exit(1);
}
