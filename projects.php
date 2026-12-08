<?php
$page_title = 'Projects';
$active = 'projects';
// Auth + POST handling run before layout_top.php (which echoes the page
// shell) so any header('Location: ...') redirect below can still be sent.
require_once __DIR__ . '/includes/auth.php';
require_login();
require_role(['admin', 'manager']);

// Auto-generates a unique numeric project code (001, 002, ...), so the person
// adding a project never has to think one up.
function generate_project_code($pdo) {
    $n = (int)$pdo->query('SELECT COUNT(*) c FROM projects')->fetch()['c'] + 1;
    $stmt = $pdo->prepare('SELECT COUNT(*) c FROM projects WHERE code = ?');
    $code = str_pad($n, 3, '0', STR_PAD_LEFT);
    while (true) {
        $stmt->execute([$code]);
        if ((int)$stmt->fetch()['c'] === 0) break;
        $n++;
        $code = str_pad($n, 3, '0', STR_PAD_LEFT);
    }
    return $code;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_project'])) {
    $name = trim($_POST['name']);
    $code = generate_project_code($pdo);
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_project'])) {
    $stmt = $pdo->prepare('UPDATE projects SET name = ?, industry = ?, contact_name = ?, contact_email = ?, contact_phone = ? WHERE id = ?');
    $stmt->execute([
        trim($_POST['name']),
        trim($_POST['industry']),
        trim($_POST['contact_name']),
        trim($_POST['contact_email']),
        trim($_POST['contact_phone']),
        (int)$_POST['project_id'],
    ]);
    header('Location: /projects.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_project'])) {
    // Founder/HR only — deleting a project also deletes all its tasks, comments and attachments.
    if (!is_founder_or_hr($u = current_user())) {
        die('Only Founder/HR can delete a project.');
    }
    $stmt = $pdo->prepare('DELETE FROM projects WHERE id = ?');
    $stmt->execute([(int)$_POST['project_id']]);
    header('Location: /projects.php');
    exit;
}

require_once __DIR__ . '/includes/layout_top.php';

$editProject = null;
if (isset($_GET['edit'])) {
    $stmt = $pdo->prepare('SELECT * FROM projects WHERE id = ?');
    $stmt->execute([(int)$_GET['edit']]);
    $editProject = $stmt->fetch();
}

$projects = $pdo->query('SELECT p.*, u.name AS owner_name FROM projects p LEFT JOIN users u ON u.id = p.owner_id ORDER BY p.created_at DESC')->fetchAll();
?>

<div class="card">
  <h3><?= $editProject ? 'Edit project' : 'Add a project' ?></h3>
  <form method="post">
    <?php if ($editProject): ?><input type="hidden" name="project_id" value="<?= (int)$editProject['id'] ?>"><?php endif; ?>
    <div style="display:flex;gap:16px;flex-wrap:wrap;">
      <div style="flex:1;min-width:200px;"><label>Project / client name</label><input type="text" name="name" value="<?= h($editProject['name'] ?? '') ?>" required></div>
      <div style="flex:1;min-width:160px;"><label>Industry</label><input type="text" name="industry" value="<?= h($editProject['industry'] ?? '') ?>"></div>
    </div>
    <div style="display:flex;gap:16px;flex-wrap:wrap;">
      <div style="flex:1;min-width:160px;"><label>Contact name</label><input type="text" name="contact_name" value="<?= h($editProject['contact_name'] ?? '') ?>"></div>
      <div style="flex:1;min-width:160px;"><label>Contact email</label><input type="email" name="contact_email" value="<?= h($editProject['contact_email'] ?? '') ?>"></div>
      <div style="flex:1;min-width:160px;"><label>Contact phone</label><input type="text" name="contact_phone" value="<?= h($editProject['contact_phone'] ?? '') ?>"></div>
    </div>
    <?php if ($editProject): ?>
      <button class="btn" type="submit" name="update_project">Save changes</button>
      <a href="/projects.php" class="btn" style="background:#999;">Cancel</a>
    <?php else: ?>
      <button class="btn" type="submit" name="add_project">Add project</button>
    <?php endif; ?>
  </form>
</div>

<div class="card">
  <h3>All projects</h3>
  <table>
    <tr><th>Code</th><th>Project</th><th>Industry</th><th>Owner</th><th>Status</th><th></th><th></th><th></th></tr>
    <?php foreach ($projects as $p): ?>
      <tr>
        <td><?= h($p['code']) ?></td>
        <td><?= h($p['name']) ?></td>
        <td><?= h($p['industry']) ?></td>
        <td><?= h($p['contact_name'] ?: '—') ?></td>
        <td><?= h($p['status']) ?></td>
        <td><a href="/tasks.php?project_id=<?= (int)$p['id'] ?>">View tasks</a></td>
        <td><a href="/projects.php?edit=<?= (int)$p['id'] ?>">Edit</a></td>
        <td>
          <?php if (is_founder_or_hr(current_user())): ?>
          <form method="post" onsubmit="return confirm('Delete this project and ALL its tasks, comments and files? This cannot be undone.');" style="display:inline;">
            <input type="hidden" name="project_id" value="<?= (int)$p['id'] ?>">
            <button class="btn" type="submit" name="delete_project" style="background:#a52a2a;padding:4px 10px;font-size:12px;">Delete</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
