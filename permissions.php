<?php
// Founder-only: controls what Hr, Team Lead and Executive roles can access.
// Founder itself is never restricted and isn't shown as a column here.
require_once __DIR__ . '/includes/auth.php';
require_login();
$u = current_user();
if ($u['role'] !== 'founder') {
    http_response_code(403);
    die('Only the Founder can access this page.');
}

ensure_role_permissions_table();

$success = '';
$roles = ['founder' => 'Founder', 'hr' => 'Hr', 'manager' => 'Team Lead', 'team' => 'Executive'];
$catalog = permission_catalog();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_permissions'])) {
    $stmt = $pdo->prepare('UPDATE role_permissions SET allowed = ? WHERE role = ? AND perm_key = ?');
    foreach ($roles as $roleKey => $roleLabel) {
        foreach ($catalog as $permKey => $permLabel) {
            $allowed = isset($_POST['perm'][$roleKey][$permKey]) ? 1 : 0;
            $stmt->execute([$allowed, $roleKey, $permKey]);
        }
    }
    $success = 'Permissions saved.';
}

// Current state as $current[role][perm_key] = 0/1
$current = [];
foreach ($pdo->query('SELECT role, perm_key, allowed FROM role_permissions')->fetchAll() as $row) {
    $current[$row['role']][$row['perm_key']] = (int) $row['allowed'];
}

$page_title = 'Permissions';
$active = 'permissions';
require __DIR__ . '/includes/layout_top.php';
?>

<div class="card">
  <h3 style="margin-top:0;">Role Permissions</h3>
  <p style="color:var(--charcoal);font-size:13px;margin-top:-6px;">
    Controls what Founder, Hr, Team Lead and Executive can access. Everything is currently allowed — uncheck anything you don't want a role to have. This page itself always stays open to the Founder, even if you uncheck something for Founder by mistake.
  </p>
  <?php if ($success): ?><div class="success"><?= h($success) ?></div><?php endif; ?>
  <form method="post">
    <table>
      <tr>
        <th>Page / Feature</th>
        <?php foreach ($roles as $roleLabel): ?>
          <th style="text-align:center;"><?= h($roleLabel) ?></th>
        <?php endforeach; ?>
      </tr>
      <?php foreach ($catalog as $permKey => $permLabel): ?>
      <tr>
        <td><?= h($permLabel) ?></td>
        <?php foreach ($roles as $roleKey => $roleLabel): ?>
        <td style="text-align:center;">
          <input type="checkbox" name="perm[<?= h($roleKey) ?>][<?= h($permKey) ?>]" value="1"
            <?= !empty($current[$roleKey][$permKey]) ? 'checked' : '' ?>>
        </td>
        <?php endforeach; ?>
      </tr>
      <?php endforeach; ?>
    </table>
    <input type="hidden" name="save_permissions" value="1">
    <button class="btn" type="submit" style="margin-top:14px;">Save Permissions</button>
  </form>
</div>

<?php require __DIR__ . '/includes/layout_bottom.php'; ?>
