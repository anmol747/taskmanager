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
      <td><?= h($d['name']) ?></td>
      <td><?= (int) $d['member_count'] ?></td>
      <td><?= h(date('d M Y', strtotime($d['created_at']))) ?></td>
      <td>
        <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;">
          <a href="#" class="btn-edit-dept" data-id="<?= (int)$d['id'] ?>" data-name="<?= h($d['name']) ?>">Edit</a>
          <?php if ($d['member_count'] == 0): ?>
            <a href="?delete=<?= (int)$d['id'] ?>" onclick="return confirm('Delete this department?')">Delete</a>
          <?php else: ?>
            <span style="color:#999;">In use</span>
          <?php endif; ?>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$departments): ?>
    <tr><td colspan="4" style="color:#999;">No departments yet.</td></tr>
    <?php endif; ?>
  </table>
</div>

<div id="editDeptOverlay" class="edit-user-overlay">
  <div class="edit-user-modal">
    <h3 style="margin-top:0;">Edit Department</h3>
    <form method="post">
      <input type="hidden" name="edit_id" id="edit_dept_id">
      <label>Department Name</label>
      <input type="text" name="name" id="edit_dept_name" required>
      <div style="display:flex;gap:10px;margin-top:14px;">
        <button class="btn" type="submit">Save Changes</button>
        <button type="button" class="btn-cancel-edit">Cancel</button>
      </div>
    </form>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  var overlay = document.getElementById('editDeptOverlay');
  var idField = document.getElementById('edit_dept_id');
  var nameField = document.getElementById('edit_dept_name');

  function openModal(link) {
    idField.value = link.getAttribute('data-id');
    nameField.value = link.getAttribute('data-name') || '';
    overlay.classList.add('open');
  }
  function closeModal() {
    overlay.classList.remove('open');
  }

  document.querySelectorAll('.btn-edit-dept').forEach(function (link) {
    link.addEventListener('click', function (e) {
      e.preventDefault();
      openModal(link);
    });
  });
  overlay.querySelector('.btn-cancel-edit').addEventListener('click', closeModal);
  overlay.addEventListener('click', function (e) {
    if (e.target === overlay) closeModal();
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeModal();
  });
});
</script>

<?php require __DIR__ . '/includes/layout_bottom.php'; ?>
