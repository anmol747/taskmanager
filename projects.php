<?php
$page_title = 'Projects';
$active = 'projects';
require_once __DIR__ . '/includes/layout_top.php';
require_role(['admin', 'manager']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_project'])) {
    $stmt = $pdo->prepare('INSERT INTO projects (name, code, industry, contact_name, contact_email, contact_phone, type, start_date, end_date, owner_id) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([
        trim($_POST['name']),
        strtoupper(trim($_POST['code'])),
        trim($_POST['industry']),
        trim($_POST['contact_name']),
        trim($_POST['contact_email']),
        trim($_POST['contact_phone']),
        $_POST['type'],
        $_POST['start_date'] ?: null,
        $_POST['end_date'] ?: null,
        current_user()['id'],
    ]);
    header('Location: /projects.php');
    exit;
}

$projects = $pdo->query('SELECT p.*, u.name AS owner_name FROM projects p LEFT JOIN users u ON u.id = p.owner_id ORDER BY p.created_at DESC')->fetchAll();
?>

<div class="card">
  <h3>Add a project</h3>
  <form method="post">
    <div style="display:flex;gap:16px;flex-wrap:wrap;">
      <div style="flex:1;min-width:200px;"><label>Project / client name</label><input type="text" name="name" required></div>
      <div style="width:120px;"><label>Code</label><input type="text" name="code" maxlength="10" placeholder="e.g. CLT" required></div>
      <div style="flex:1;min-width:160px;"><label>Industry</label><input type="text" name="industry"></div>
      <div style="width:150px;">
        <label>Type</label>
        <select name="type"><option value="one_time">One-time</option><option value="recurring">Recurring</option></select>
      </div>
    </div>
    <div style="display:flex;gap:16px;flex-wrap:wrap;">
      <div style="flex:1;min-width:160px;"><label>Contact name</label><input type="text" name="contact_name"></div>
      <div style="flex:1;min-width:160px;"><label>Contact email</label><input type="email" name="contact_email"></div>
      <div style="flex:1;min-width:160px;"><label>Contact phone</label><input type="text" name="contact_phone"></div>
    </div>
    <div style="display:flex;gap:16px;">
      <div style="flex:1;"><label>Start date</label><input type="date" name="start_date"></div>
      <div style="flex:1;"><label>End date</label><input type="date" name="end_date"></div>
    </div>
    <button class="btn" type="submit" name="add_project">Add project</button>
  </form>
</div>

<div class="card">
  <h3>All projects</h3>
  <table>
    <tr><th>Code</th><th>Project</th><th>Industry</th><th>Owner</th><th>Status</th><th></th></tr>
    <?php foreach ($projects as $p): ?>
      <tr>
        <td><?= h($p['code']) ?></td>
        <td><?= h($p['name']) ?></td>
        <td><?= h($p['industry']) ?></td>
        <td><?= h($p['owner_name'] ?? '—') ?></td>
        <td><?= h($p['status']) ?></td>
        <td><a href="/tasks.php?project_id=<?= (int)$p['id'] ?>">View tasks</a></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
