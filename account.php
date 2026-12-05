<?php
$page_title = 'My Account';
$active = 'account';
require __DIR__ . '/includes/layout_top.php';

$u = current_user();
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $current = $_POST['current_password'] ?? '';
    $new = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
    $stmt->execute([$u['id']]);
    $row = $stmt->fetch();

    if (!$row || !password_verify($current, $row['password_hash'])) {
        $error = 'Current password is incorrect.';
    } elseif (strlen($new) < 6) {
        $error = 'New password must be at least 6 characters.';
    } elseif ($new !== $confirm) {
        $error = 'New password and confirmation do not match.';
    } else {
        $hash = password_hash($new, PASSWORD_DEFAULT);
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$hash, $u['id']]);
        $success = 'Password updated.';
    }
}
?>

<div class="account-page">
  <div class="account-blob account-blob-1"></div>
  <div class="account-blob account-blob-2"></div>
  <div class="account-blob account-blob-3"></div>

  <div class="card account-card" style="max-width:420px;text-align:center;">
    <h3 style="margin-top:0;">Change Password</h3>
    <?php if ($error): ?><div class="error"><?= h($error) ?></div><?php endif; ?>
    <?php if ($success): ?><div class="success"><?= h($success) ?></div><?php endif; ?>
    <p style="color:var(--charcoal);font-size:13px;margin-top:-6px;">
      Signed in as <strong><?= h($u['name']) ?></strong> (<?= h($u['email']) ?>).
      Forgot your current password? Ask Hr or Founder to reset it for you.
    </p>
    <form method="post" style="text-align:center;">
      <label style="display:block;text-align:center;">Current Password</label>
      <input type="password" name="current_password" required style="max-width:280px;margin:0 auto 12px;display:block;">
      <label style="display:block;text-align:center;">New Password</label>
      <input type="password" name="new_password" minlength="6" required style="max-width:280px;margin:0 auto 12px;display:block;">
      <label style="display:block;text-align:center;">Confirm New Password</label>
      <input type="password" name="confirm_password" minlength="6" required style="max-width:280px;margin:0 auto 12px;display:block;">
      <button class="btn" type="submit" name="change_password" style="margin-top:10px;">Update Password</button>
    </form>
  </div>
</div>

<?php require __DIR__ . '/includes/layout_bottom.php'; ?>
