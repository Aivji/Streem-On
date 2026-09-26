<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/layout.php';
if (current_user()) redirect('dashboard.php');
$err = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $name = trim((string)($_POST['name'] ?? ''));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $pass = (string)($_POST['password'] ?? '');
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 8) {
        $err = 'Enter your name, a valid email, and a password of at least 8 characters.';
    } else {
        $chk = db()->prepare('SELECT id FROM users WHERE email=?');
        $chk->execute([$email]);
        if ($chk->fetch()) { $err = 'An account with that email already exists.'; }
        else {
            $st = db()->prepare('INSERT INTO users (name,email,password_hash,role) VALUES (?,?,?,?)');
            $st->execute([$name, $email, password_hash($pass, PASSWORD_DEFAULT), 'user']);
            $u = ['id' => db()->lastInsertId()];
            login_user($u);
            audit('register', $email);
            flash('Welcome! Activate your API key to get started.');
            redirect('dashboard.php');
        }
    }
}
page_head('Sign up');
?>
<div class="auth">
  <div class="panel">
    <h1>Create your account</h1>
    <p class="sub">Free — you only need an API key from the admin to go live.</p>
    <?php if ($err): ?><div class="err"><?= e($err) ?></div><?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <div class="field"><label>Name</label><input type="text" name="name" required value="<?= e($_POST['name'] ?? '') ?>"></div>
      <div class="field"><label>Email</label><input type="email" name="email" required value="<?= e($_POST['email'] ?? '') ?>"></div>
      <div class="field"><label>Password</label><input type="password" name="password" required minlength="8"></div>
      <button class="btn btn-primary btn-block">Create account</button>
    </form>
    <div class="alt">Already have an account? <a href="<?= e(url('login.php')) ?>">Log in</a></div>
  </div>
</div>
<?php page_foot();
