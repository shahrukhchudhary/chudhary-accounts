<?php
require_once __DIR__ . '/inc/bootstrap.php';
if (current_user()) redirect('index.php');
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $s = db()->prepare("SELECT * FROM ca_users WHERE username = ? AND active = 1");
    $s->execute([post('username')]);
    $u = $s->fetch();
    if ($u && password_verify($_POST['password'] ?? '', $u['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['user'] = ['id' => $u['id'], 'name' => $u['name'], 'username' => $u['username'], 'role' => $u['role']];
        audit('login', "{$u['name']} logged in");
        redirect('index.php');
    }
    $err = 'Wrong username or password.';
}
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Login · Chudhary Accounts</title>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/style.css?v=1"></head>
<body><div class="bg-blobs"></div>
<div class="login"><form method="post" class="card">
  <div style="text-align:center;margin-bottom:18px">
    <div class="floaty" style="display:inline-block"><?= bot_svg(64) ?></div>
    <h1 style="font-size:22px;margin-top:8px">Chudhary Accounts</h1>
    <small>Your AI accountant</small>
  </div>
  <?php if ($err): ?><div class="flash err"><?= e($err) ?></div><?php endif; ?>
  <?= csrf_field() ?>
  <div class="f"><label>Username</label><input name="username" autocomplete="username" required autofocus></div>
  <div class="f"><label>Password</label><input type="password" name="password" autocomplete="current-password" required></div>
  <button class="btn" style="width:100%">Login</button>
  <p class="foot" style="padding-top:18px">Software developed by <a href="https://wa.me/923236709920" target="_blank">Shahrukh Chudhary</a></p>
</form></div>
</body></html>
