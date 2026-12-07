<?php
$page_title = 'Assign a Task';
$active = 'assign_task';
require_once __DIR__ . '/includes/layout_top.php';

$u = current_user();

// Anyone - Executive, Team Lead, Hr, Founder - can assign a task to anyone
// else active in the company, with a deadline date & time.
$assignable = $pdo->query('
    SELECT u.id, u.name, d.name AS department_name
    FROM users u LEFT JOIN departments d ON d.id = u.department_id
    WHERE u.active = 1 ORDER BY u.name
')->fetchAll();
$projectsForAssign = $pdo->query('SELECT id, name, code FROM projects ORDER BY name')->fetchAll();

$assignSuccess = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_task'])) {
    $projectId = (int)($_POST['project_id'] ?? 0);
    $assigneeId = $_POST['assignee_id'] ?: null;
    $title = trim($_POST['title'] ?? '');
    $assignableIds = array_column($assignable, 'id');

    if (!$projectId || $title === '') {
        die('Please choose a project and enter a title.');
    }
    if ($assigneeId !== null && !in_array((int)$assigneeId, array_map('intval', $assignableIds), true)) {
        die('That person is not an active team member.');
    }

    $countStmt = $pdo->prepare('SELECT COUNT(*) c FROM tasks WHERE project_id = ?');
    $countStmt->execute([$projectId]);
    $n = $countStmt->fetch()['c'] + 1;
    $codeStmt = $pdo->prepare('SELECT code FROM projects WHERE id = ?');
    $codeStmt->execute([$projectId]);
    $taskCode = ($codeStmt->fetch()['code'] ?? 'GEN') . '-' . (100 + $n);

    $description = sanitize_rich_text($_POST['description'] ?? '');
    $dueDate = !empty($_POST['due_date']) ? date('Y-m-d H:i:s', strtotime($_POST['due_date'])) : null;

    $stmt = $pdo->prepare('INSERT INTO tasks (task_code, project_id, title, description, assignee_id, priority, task_type, due_date, created_by) VALUES (?,?,?,?,?,?,?,?,?)');
    $stmt->execute([$taskCode, $projectId, $title, $description, $assigneeId, $_POST['priority'] ?? 'medium', 'other', $dueDate, $u['id']]);
    $newTaskId = $pdo->lastInsertId();

    save_task_attachment($newTaskId, 'attachment', $u['id']);

    if ($assigneeId) {
        notify_user($assigneeId, $newTaskId, $u['name'] . ' assigned you "' . $title . '".', $u['id'], 'my_tasks');
    }

    header('Location: /assign_task.php?assigned=1');
    exit;
}

if (($_GET['assigned'] ?? '') === '1') {
    $assignSuccess = true;
}
?>
<div class="card">
  <h3>Assign a task</h3>
  <p style="color:#777;font-size:13px;margin-top:-6px;">Anyone can assign a task to anyone else - Executive, Team Lead, Hr or Founder.</p>
  <?php if ($assignSuccess): ?>
    <p style="background:#e6f7ec;color:#1a7a3f;padding:10px 14px;border-radius:8px;font-size:14px;">Task assigned successfully.</p>
  <?php endif; ?>
  <form method="post" enctype="multipart/form-data">
    <div class="form-row">
      <div>
        <label>Project</label>
        <select name="project_id" required>
          <option value="">Select project</option>
          <?php foreach ($projectsForAssign as $p): ?>
            <option value="<?= (int)$p['id'] ?>"><?= h($p['name']) ?> (<?= h($p['code']) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div><label>Title</label><input type="text" name="title" required></div>
      <div>
        <label>Assign to</label>
        <select name="assignee_id">
          <option value="">Unassigned</option>
          <?php foreach ($assignable as $usr): ?><option value="<?= (int)$usr['id'] ?>"><?= h($usr['name']) ?><?= $usr['department_name'] ? ' (' . h($usr['department_name']) . ')' : '' ?></option><?php endforeach; ?>
        </select>
      </div>
    </div>
    <div class="form-row">
      <div>
        <label>Priority</label>
        <select name="priority"><option value="medium">Medium</option><option value="urgent">Urgent</option><option value="high">High</option><option value="low">Low</option></select>
      </div>
      <div>
        <label>Deadline (date &amp; time)</label>
        <input type="datetime-local" name="due_date">
      </div>
    </div>
    <label>Description &mdash; what to do</label>
    <div class="rte">
      <div class="rte-toolbar">
        <button type="button" data-cmd="bold"><b>B</b></button>
        <button type="button" data-cmd="italic"><i>I</i></button>
        <button type="button" data-cmd="underline"><u>U</u></button>
        <button type="button" data-cmd="insertUnorderedList">&bull; List</button>
        <button type="button" data-cmd="insertOrderedList">1. List</button>
      </div>
      <div class="rte-editor" contenteditable="true" data-placeholder="Describe the task... paste a link here if needed"></div>
      <input type="hidden" name="description">
      <div class="rte-footer">
        <label style="margin:0;">📎 Attach a file (optional)</label>
        <input type="file" name="attachment">
      </div>
    </div>
    <button class="btn" type="submit" name="assign_task">Assign task</button>
  </form>
</div>
<?php

require_once __DIR__ . '/includes/layout_bottom.php';
