<?php
// Self-service profile page: any logged-in user can get here by clicking
// their own name/avatar in the top-right corner, to edit their display
// name and upload a profile picture.
require_once __DIR__ . '/includes/auth.php';
require_login();
$u = current_user();

$error = '';
$success = '';

// Where to send the user back to after saving - set by the popup (so
// clicking your name/avatar edits in place instead of navigating away).
// Only ever a same-site path, never an external URL.
$returnTo = $_POST['return_to'] ?? '';
if (!preg_match('#^/[A-Za-z0-9_\-./]*$#', $returnTo)) {
    $returnTo = '/dashboard.php';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    if ($name === '') {
        $error = 'Name is required.';
    } else {
        $avatarResult = save_user_avatar($u['id'], 'avatar', $u['avatar'] ?? null);
        if ($avatarResult !== true) {
            $error = $avatarResult;
        } else {
            $pdo->prepare('UPDATE users SET name = ? WHERE id = ?')->execute([$name, $u['id']]);
            $success = 'Profile updated.';
        }
        // Refresh the session snapshot either way, so a successful avatar
        // upload shows immediately even if something else in the form failed,
        // and so the user never has to log out/in to see their own change.
        $fresh = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $fresh->execute([$u['id']]);
        $freshUser = $fresh->fetch();
        if ($freshUser) {
            unset($freshUser['password_hash']);
            $_SESSION['user'] = $freshUser;
            $u = $freshUser;
        }
        if (!$error) {
            $sep = strpos($returnTo, '?') !== false ? '&' : '?';
            header('Location: ' . $returnTo . $sep . 'profile_saved=1');
            exit;
        }
    }
}

$page_title = 'My Profile';
$active = '';
require __DIR__ . '/includes/layout_top.php';
?>

<div class="card" style="max-width:480px;">
  <h3 style="margin-top:0;">My Profile</h3>
  <?php if ($error): ?><div class="error"><?= h($error) ?></div><?php endif; ?>
  <?php if ($success): ?><div class="success"><?= h($success) ?></div><?php endif; ?>

  <div style="display:flex;align-items:center;gap:16px;margin-bottom:18px;">
    <?= user_avatar_html($u, 72) ?>
    <div style="color:#999;font-size:13px;">JPG, PNG, GIF or WEBP, up to 3 MB.</div>
  </div>

  <form method="post" enctype="multipart/form-data">
    <label>Name</label>
    <input type="text" name="name" value="<?= h($u['name']) ?>" required style="width:100%;padding:9px;margin-bottom:14px;">

    <label>Profile Picture</label>
    <input type="file" name="avatar" accept=".jpg,.jpeg,.png,.gif,.webp" style="margin-bottom:14px;">

    <button class="btn" type="submit">Save Changes</button>
  </form>
</div>

<?php require __DIR__ . '/includes/layout_bottom.php'; ?>
