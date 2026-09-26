<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/layout.php';

$slug = (string)($_GET['slug'] ?? '');
$st = db()->prepare("SELECT * FROM products WHERE slug=? AND active=1 LIMIT 1");
$st->execute([$slug]);
$p = $st->fetch();
if (!$p) { http_response_code(404); page_head('Not found'); echo '<div class="note">Product not found.</div>'; page_foot(); exit; }

$emoji = ['overlay' => '💬', 'script' => '🧩', 'tool' => '🛠️'];
$features = array_filter(array_map('trim', preg_split('/\r?\n/', (string)$p['features'])));
page_head($p['title']);
?>
<div class="row" style="align-items:flex-start;gap:28px;margin-top:10px">
  <div style="flex:1.3">
    <div class="card" style="cursor:default">
      <div class="thumb" style="aspect-ratio:16/8">
        <?php if (!empty($p['image'])): ?><img src="<?= e($p['image']) ?>" alt="">
        <?php else: ?><span class="emoji" style="font-size:80px"><?= $emoji[$p['category']] ?? '💜' ?></span><?php endif; ?>
      </div>
    </div>
  </div>
  <div style="flex:1">
    <span class="tag <?= e($p['category']) ?>"><?= e($p['category']) ?></span>
    <h1 style="margin:12px 0 6px;font-size:34px"><?= e($p['title']) ?></h1>
    <p style="color:var(--mut);font-size:17px"><?= e($p['short_desc']) ?></p>
    <div class="price" style="font-size:22px;margin:14px 0"><?= e($p['price_label']) ?></div>
    <?php if ($p['is_activatable']): ?>
      <a class="btn btn-primary btn-block" href="<?= e(url(current_user() ? 'dashboard.php' : 'register.php')) ?>">Activate with your API key →</a>
      <p class="hint" style="margin-top:10px">No checkout here — your access key is issued to you by the admin, then activated in your dashboard.</p>
    <?php else: ?>
      <div class="note">Contact the admin to get access to this item.</div>
    <?php endif; ?>
  </div>
</div>

<?php if ($p['description']): ?>
<section class="panel" style="margin-top:28px">
  <h2>Details</h2>
  <div style="color:var(--mut);white-space:pre-wrap"><?= e($p['description']) ?></div>
</section>
<?php endif; ?>

<?php if ($features): ?>
<section class="panel">
  <h2>What's included</h2>
  <ul style="color:var(--mut);margin:8px 0 0;padding-left:20px">
    <?php foreach ($features as $f): ?><li style="margin:6px 0"><?= e($f) ?></li><?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
<?php page_foot();
