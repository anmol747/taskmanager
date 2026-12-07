<?php
$page_title = 'My Tasks';
$active = 'my_tasks';
require_once __DIR__ . '/includes/layout_top.php';

$u = current_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_status'])) {
    $taskId = (int)$_POST['task_id'];
    $newStatus = $_POST['status'];
    $allowed = array_keys(simple_status_options());

    // Only the person currently holding the task can change its status (admins can override).
    $check = $pdo->prepare('SELECT assignee_id, created_by, title FROM tasks WHERE id = ?');
    $check->execute([$taskId]);
    $row = $check->fetch();
    $isHolder = $row && (int)$row['assignee_id'] === (int)$u['id'];

    if (($isHolder || is_founder_or_hr($u)) && in_array($newStatus, $allowed, true)) {
        $stmt = $pdo->prepare('UPDATE tasks SET status = ? WHERE id = ?');
        $stmt->execute([$newStatus, $taskId]);
        $log = $pdo->prepare('INSERT INTO activity_logs (task_id, user_id, action, new_value) VALUES (?,?,?,?)');
        $log->execute([$taskId, $u['id'], 'status_changed', $newStatus]);

        if ($newStatus === 'done' && $row) {
            // The creator/assigner views this via the Team Tasks tab.
            notify_user($row['created_by'], $taskId, $u['name'] . ' marked "' . $row['title'] . '" as Complete.', $u['id'], 'tasks');
        }
    }
    header('Location: /my_tasks.php');
    exit;
}

// Anyone - Executive, Team Lead, Hr, Founder - can assign a task to anyone
// else active in the company, with a deadline date & time.
$assignable = $pdo->query('
    SELECT u.id, u.name, d.name AS department_name
    FROM users u LEFT JOIN departments d ON d.id = u.department_id
    WHERE u.active = 1 ORDER BY u.name
')->fetchAll();
$projectsForAssign = $pdo->query('SELECT id, name, code FROM projects ORDER BY name')->fetchAll();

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

    header('Location: /my_tasks.php');
    exit;
}

$stmt = $pdo->prepare('SELECT t.*, p.name AS project_name, creator.name AS creator_name,
    (SELECT COUNT(*) FROM attachments a WHERE a.task_id = t.id) AS attachment_count
  FROM tasks t
  JOIN projects p ON p.id = t.project_id
  LEFT JOIN users creator ON creator.id = t.created_by
  WHERE t.assignee_id = ? ORDER BY t.due_date IS NULL, t.due_date ASC');
$stmt->execute([$u['id']]);
$tasks = $stmt->fetchAll();

$now = time();
$overdue = $today = $later = [];
foreach ($tasks as $t) {
    if (in_array($t['status'], ['done', 'cancelled'])) continue;
    if (!$t['due_date']) { $later[] = $t; continue; }
    $due = strtotime($t['due_date']);
    if ($due < $now) $overdue[] = $t;
    elseif (date('Y-m-d', $due) === date('Y-m-d')) $today[] = $t;
    else $later[] = $t;
}

function render_group($title, $rows, $newIds = []) {
    $options = simple_status_options();
    echo '<div class="card"><h3>' . h($title) . '</h3><table><tr><th>Title</th><th>Assigned by</th><th>Project</th><th>Status</th><th>Due</th></tr>';
    if (!$rows) echo '<tr><td colspan="5">Nothing here.</td></tr>';
    foreach ($rows as $t) {
        $fileNote = $t['attachment_count'] > 0 ? ' <span title="File attached">&#128206;</span>' : '';
        $newNote = in_array((int)$t['id'], $newIds, true) ? ' <span class="task-new-dot" title="New comment or update"></span>' : '';
        echo '<tr><td><a href="/task_view.php?id=' . (int)$t['id'] . '">' . h($t['title']) . '</a>' . $fileNote . $newNote . '</td>';
        echo '<td>' . h($t['creator_name'] ?? '—') . '</td><td>' . h($t['project_name']) . '</td>';
        echo '<td><form method="post" style="display:inline">';
        echo '<input type="hidden" name="task_id" value="' . (int)$t['id'] . '">';
        echo '<select name="status" onchange="this.form.submit()" class="badge badge-' . h(status_badge_class($t['status'])) . '" style="border:none;">';
        foreach ($options as $value => $label) {
            $selected = $value === $t['status'] ? 'selected' : '';
            echo '<option value="' . h($value) . '" ' . $selected . '>' . h($label) . '</option>';
        }
        echo '</select><input type="hidden" name="update_status" value="1"></form></td>';
        echo '<td>' . ($t['due_date'] ? h(date('d M, H:i', strtotime($t['due_date']))) : '—') . '</td></tr>';
    }
    echo '</table></div>';
}

?>
<div class="card">
  <h3>Assign a task</h3>
  <p style="color:#777;font-size:13px;margin-top:-6px;">Anyone can assign a task to anyone else - Executive, Team Lead, Hr or Founder.</p>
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

render_group('Overdue', $overdue, $newly_notified_task_ids);
render_group('Today', $today, $newly_notified_task_ids);
render_group('Later / no due date', $later, $newly_notified_task_ids);

// Completed tasks, tracked by the date they were actually marked Complete
// (not due date) - so "what did I finish a month ago / 6-7 days ago" is
// answerable. Pulled from activity_logs (the status_changed -> done entry),
// since tasks has no separate completed_at column.
$completedRange = $_GET['completed_range'] ?? '30';
$allowedRanges = ['7', '30', '90', 'all'];
if (!in_array($completedRange, $allowedRanges, true)) $completedRange = '30';

$completedSql = "SELECT t.id, t.title, p.name AS project_name,
    (SELECT MAX(al.created_at) FROM activity_logs al WHERE al.task_id = t.id AND al.action = 'status_changed' AND al.new_value = 'done') AS completed_at
  FROM tasks t
  JOIN projects p ON p.id = t.project_id
  WHERE t.assignee_id = ? AND t.status = 'done'
  HAVING completed_at IS NOT NULL";
if ($completedRange !== 'all') {
    $completedSql .= ' AND completed_at >= DATE_SUB(NOW(), INTERVAL ' . (int)$completedRange . ' DAY)';
}
$completedSql .= ' ORDER BY completed_at DESC';
$completedStmt = $pdo->prepare($completedSql);
$completedStmt->execute([$u['id']]);
$completedTasks = $completedStmt->fetchAll();

$rangeLabels = ['7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days', 'all' => 'All time'];
?>
<div class="card">
  <h3 style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
    <span>Completed</span>
    <form method="get" style="margin:0;">
      <select name="completed_range" onchange="this.form.submit()" style="font-size:13px;">
        <?php foreach ($rangeLabels as $value => $label): ?>
          <option value="<?= h($value) ?>" <?= $completedRange === $value ? 'selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
      </select>
    </form>
  </h3>
  <table>
    <tr><th>Title</th><th>Project</th><th>Completed on</th></tr>
    <?php if (!$completedTasks): ?><tr><td colspan="3">Nothing completed in this range.</td></tr><?php endif; ?>
    <?php foreach ($completedTasks as $t): ?>
      <tr>
        <td><a href="/task_view.php?id=<?= (int)$t['id'] ?>"><?= h($t['title']) ?></a></td>
        <td><?= h($t['project_name']) ?></td>
        <td><?= h(date('d M Y, H:i', strtotime($t['completed_at']))) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>
<?php

require_once __DIR__ . '/includes/layout_bottom.php';
