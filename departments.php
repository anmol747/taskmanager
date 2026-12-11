<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('manage_departments');

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_id'])) {
    $editId = (int) $_POST['edit_id'];
    $name = trim($_POST['name'] ?? '');
    if ($name === '') {
        $error = 'Department name is required.';
    } else {
        $check = $pdo->prepare('SELECT id FROM departments WHERE name = ? AND id != ?');
        $check->execute([$name, $editId]);
        if ($check->fetch()) {
            $error = 'That department already exists.';
        } else {
            $stmt = $pdo->prepare('UPDATE departments SET name = ? WHERE id = ?');
            $stmt->execute([$name, $editId]);
            $success = "Department renamed to \"$name\".";
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    if ($name === '') {
        $error = 'Department name is required.';
    } else {
        $check = $pdo->prepare('SELECT id FROM departments WHERE name = ?');
        $check->execute([$name]);
        if ($check->fetch()) {
            $error = 'That department already exists.';
        } else {
            $stmt = $pdo->prepare('INSERT INTO departments (name) VALUES (?)');
            $stmt->execute([$name]);
            $success = "Department \"$name\" added.";
        }
    }
}

if (isset($_GET['delete'])) {
    $id = (int) $_GET['delete'];
    $inUse = $pdo->prepare('SELECT COUNT(*) FROM users WHERE department_id = ?');
    $inUse->execute([$id]);
    if ($inUse->fetchColumn() > 0) {
        $error = 'Cannot delete — team members are still assigned to this department.';
    } else {
        $stmt = $pdo->prepare('DELETE FROM departments WHERE id = ?');
        $stmt->execute([$id]);
        header('Location: /departments.php');
        exit;
    }
}

$departments = $pdo->query('
    SELECT d.id, d.name, d.created_at, COUNT(u.id) AS member_count
    FROM departments d
    LEFT JOIN users u ON u.department_id = d.id
    GROUP BY d.id, d.name, d.created_at
    ORDER BY d.name
')->fetchAll();

$page_title = 'Departments';
$active = 'departments';
require __DIR__ . '/includes/layout_top.php';
?>

<div class="card">
  <h3 style="margin-top:0;">Add Department</h3>
  <?php if ($error): ?><div class="error"><?= h($error) ?></div><?php endif; ?>
  <?php if ($success): ?><div class="success"><?= h($success) ?></div><?php endif; ?>
  <form method="post">
    <div class="form-row">
      <div style="flex:1;">
        <label>Department Name</label>
        <input type="text" name="name" placeholder="e.g. SEO, Development, Design" required>
      </div>
    </div>
    <button class="btn" type="submit">Add Department</button>
  </form>
</div>

<div class="card">
  <h3 style="margin-top:0;">All Departments</h3>
  <table>
    <tr><th>Name</th><th>Team Members</th><th>Created</th><th></th></tr>
    <?php foreach ($departments as $d): ?>
    <tr>
      <td>
        <form method="post" style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
          <input type="hidden" name="edit_id" value="<?= (int)$d['id'] ?>">
          <input type="text" name="name" value="<?= h($d['name']) ?>" required style="padding:6px 8px;">
          <button class="btn" type="submit" style="padding:6px 12px;font-size:13px;">Save</button>
        </form>
      </td>
      <td><?= (int) $d['member_count'] ?></td>
      <td><?= h(date('d M Y', strtotime($d['created_at']))) ?></td>
      <td>
        <?php if ($d['member_count'] == 0): ?>
          <a href="?delete=<?= (int)$d['id'] ?>" onclick="return confirm('Delete this department?')">Delete</a>
        <?php else: ?>
          <span style="color:#999;">In use</span>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$departments): ?>
    <tr><td colspan="4" style="color:#999;">No departments yet.</td></tr>
    <?php endif; ?>
  </table>
</div>

<?php require __DIR__ . '/includes/layout_bottom.php'; ?>
