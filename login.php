<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/layout.php';
if (current_user()) redirect('dashboard.php');
$err = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $pass = (string)($_POST['password'] ?? '');
    $st = db()->prepare('SELECT * FROM users WHERE email=? LIMIT 1');
    $st->execute([$email]);
    $u = $st->fetch();
    if ($u && $u['status'] === 'active' && password_verify($pass, $u['password_hash'])) {
        login_user($u);
        audit('login', $email);
        redirect($u['role'] === 'admin' ? 'admin/index.php' : 'dashboard.php');
    }
    $err = 'Invalid email or password.';
}
page_head('Log in');
?>
<div class="auth">
  <div class="panel">
    <h1>Welcome back</h1>
    <p class="sub">Log in to manage your overlays.</p>
    <?php if ($err): ?><div class="err"><?= e($err) ?></div><?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <div class="field"><label>Email</label><input type="email" name="email" required value="<?= e($_POST['email'] ?? '') ?>"></div>
      <div class="field"><label>Password</label><input type="password" name="password" required></div>
      <button class="btn btn-primary btn-block">Log in</button>
    </form>
    <div class="alt">No account? <a href="<?= e(url('register.php')) ?>">Sign up</a></div>
  </div>
</div>
<?php page_foot();
