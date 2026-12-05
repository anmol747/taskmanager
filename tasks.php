<?php
$page_title = 'Tasks';
$active = 'tasks';
require_once __DIR__ . '/includes/layout_top.php';

$u = current_user();
$filterProject = isset($_GET['project_id']) ? (int)$_GET['project_id'] : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_task'])) {
    $countStmt = $pdo->prepare('SELECT COUNT(*) c FROM tasks WHERE project_id = ?');
    $countStmt->execute([(int)$_POST['project_id']]);
    $n = $countStmt->fetch()['c'] + 1;
    $codeStmt = $pdo->prepare('SELECT code FROM projects WHERE id = ?');
    $codeStmt->execute([(int)$_POST['project_id']]);
    $projectCode = $codeStmt->fetch()['code'] ?? 'GEN';
    $taskCode = $projectCode . '-' . (100 + $n);

    $stmt = $pdo->prepare('INSERT INTO tasks (task_code, project_id, title, description, assignee_id, priority, task_type, due_date, created_by) VALUES (?,?,?,?,?,?,?,?,?)');
    $stmt->execute([
        $taskCode,
        (int)$_POST['project_id'],
        trim($_POST['title']),
        trim($_POST['description']),
        $_POST['assignee_id'] ?: null,
        $_POST['priority'],
        $_POST['task_type'],
        $_POST['due_date'] ?: null,
        $u['id'],
    ]);
    header('Location: /tasks.php?project_id=' . (int)$_POST['project_id']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_status'])) {
    $stmt = $pdo->prepare('UPDATE tasks SET status = ? WHERE id = ?');
    $stmt->execute([$_POST['status'], (int)$_POST['task_id']]);
    $log = $pdo->prepare('INSERT INTO activity_logs (task_id, user_id, action, new_value) VALUES (?,?,?,?)');
    $log->execute([(int)$_POST['task_id'], $u['id'], 'status_changed', $_POST['status']]);
    header('Location: ' . $_SERVER['HTTP_REFERER']);
    exit;
}

$users = $pdo->query('SELECT id, name FROM users WHERE active = 1 ORDER BY name')->fetchAll();

$sql = 'SELECT t.*, p.name AS project_name
        FROM tasks t JOIN projects p ON p.id = t.project_id';
if ($filterProject) $sql .= ' WHERE t.project_id = ' . $filterProject;
$sql .= ' ORDER BY t.due_date IS NULL, t.due_date ASC';
$tasks = $pdo->query($sql)->fetchAll();
?>

<?php if ($filterProject): ?>
<div class="card">
  <h3>Add a task</h3>
  <form method="post">
    <input type="hidden" name="project_id" value="<?= $filterProject ?>">
    <div style="display:flex;gap:16px;flex-wrap:wrap;">
      <div style="flex:1;min-width:200px;"><label>Title</label><input type="text" name="title" required></div>
      <div style="width:150px;">
        <label>Assignee</label>
        <select name="assignee_id">
          <option value="">Unassigned</option>
          <?php foreach ($users as $usr): ?><option value="<?= (int)$usr['id'] ?>"><?= h($usr['name']) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div style="width:130px;">
        <label>Priority</label>
        <select name="priority"><option value="medium">Medium</option><option value="urgent">Urgent</option><option value="high">High</option><option value="low">Low</option></select>
      </div>
    </div>
    <div style="display:flex;gap:16px;flex-wrap:wrap;">
      <div style="width:170px;">
        <label>Type</label>
        <select name="task_type">
          <option value="design">Design</option><option value="copywriting">Copywriting</option>
          <option value="video">Video</option><option value="ad_campaign">Ad campaign</option>
          <option value="seo">SEO</option><option value="reporting">Reporting</option>
          <option value="meeting">Meeting</option><option value="other">Other</option>
        </select>
      </div>
      <div style="width:220px;"><label>Due date</label><input type="datetime-local" name="due_date"></div>
      <div style="flex:1;"><label>Description</label><textarea name="description" rows="1"></textarea></div>
    </div>
    <button class="btn" type="submit" name="add_task">Add task</button>
  </form>
</div>
<?php endif; ?>

<div class="card">
  <h3>Tasks<?= $filterProject ? '' : ' — all projects' ?></h3>
  <table>
    <tr><th>Code</th><th>Title</th><th>Project</th><th>Priority</th><th>Status</th><th>Due</th></tr>
    <?php foreach ($tasks as $t): ?>
      <tr>
        <td><?= h($t['task_code']) ?></td>
        <td><?= h($t['title']) ?></td>
        <td><?= h($t['project_name']) ?></td>
        <td><?= h(ucfirst($t['priority'])) ?></td>
        <td>
          <form method="post" style="display:inline">
            <input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>">
            <select name="status" onchange="this.form.submit()" class="badge badge-<?= h($t['status']) ?>" style="border:none;">
              <?php foreach (['todo','in_progress','in_review','approved','changes_requested','on_hold','cancelled','done'] as $s): ?>
                <option value="<?= $s ?>" <?= $s === $t['status'] ? 'selected' : '' ?>><?= h(str_replace('_',' ',$s)) ?></option>
              <?php endforeach; ?>
            </select>
            <input type="hidden" name="update_status" value="1">
          </form>
        </td>
        <td><?= $t['due_date'] ? h(date('d M, H:i', strtotime($t['due_date']))) : '—' ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
