<?php
require_once __DIR__ . '/includes/auth.php';

if (current_user()) {
    header('Location: /dashboard.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    if (attempt_login($email, $password)) {
        header('Location: /dashboard.php');
        exit;
    }
    $error = 'Incorrect email or password.';
}
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<title>Log in · Task Manager</title>
<link rel="icon" type="image/png" sizes="32x32" href="/assets/img/favicon-32.png">
<link rel="apple-touch-icon" href="/assets/img/favicon-180.png">
<link rel="stylesheet" href="/assets/css/style.css?v=<?= @filemtime(__DIR__ . '/assets/css/style.css') ?: time() ?>">
</head>
<body>
<div class="login-wrap">
  <div class="login-card">
    <div class="login-logo"><img src="/assets/img/logo.png" alt="Oddtusk"></div>
    <p class="login-tagline">Oddtusk &middot; Internal Task Manager</p>
    <div class="login-box">
      <h1>Log in</h1>
      <?php if ($error): ?><div class="error"><?= h($error) ?></div><?php endif; ?>
      <form method="post">
        <label>Email</label>
        <input type="email" name="email" required autofocus>
        <label>Password</label>
        <input type="password" name="password" required>
        <button class="btn" type="submit" style="width:100%">Log in</button>
      </form>
    </div>
    <p class="login-footer">&copy; <?= date('Y') ?> Oddtusk Private Limited</p>
  </div>
</div>
</body>
</html>
