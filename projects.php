<?php
$page_title = 'Projects';
$active = 'projects';
require_once __DIR__ . '/includes/layout_top.php';
require_role(['admin', 'manager']);

// Auto-generates a short unique code from the project name (e.g. "Gardenia Whispers" -> GAR),
// so the person adding a project never has to think one up.
function generate_project_code($pdo, $name) {
    $base = strtoupper(preg_replace('/[^A-Za-z]/', '', $name));
    $base = substr($base, 0, 3) ?: 'PRJ';
    $stmt = $pdo->prepare('SELECT COUNT(*) c FROM projects WHERE code = ?');
    $code = $base;
    $i = 1;
    while (true) {
        $stmt->execute([$code]);
        if ((int)$stmt->fetch()['c'] === 0) break;
        $i++;
        $code = $base . $i;
    }
    return $code;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_project'])) {
    $name = trim($_POST['name']);
    $code = generate_project_code($pdo, $name);
    $stmt = $pdo->prepare('INSERT INTO projects (name, code, industry, contact_name, contact_email, contact_phone, type, start_date, end_date, owner_id) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([
        $name,
        $code,
        trim($_POST['industry']),
        trim($_POST['contact_name']),
        trim($_POST['contact_email']),
        trim($_POST['contact_phone']),
        'one_time',
        null,
        null,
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
      <div style="flex:1;min-width:160px;"><label>Industry</label><input type="text" name="industry"></div>
    </div>
    <div style="display:flex;gap:16px;flex-wrap:wrap;">
      <div style="flex:1;min-width:160px;"><label>Contact name</label><input type="text" name="contact_name"></div>
      <div style="flex:1;min-width:160px;"><label>Contact email</label><input type="email" name="contact_email"></div>
      <div style="flex:1;min-width:160px;"><label>Contact phone</label><input type="text" name="contact_phone"></div>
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
