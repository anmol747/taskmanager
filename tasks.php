<?php
$page_title = 'Team Tasks';
$active = 'tasks';
// Auth + POST handling run before layout_top.php (which echoes the page
// shell) so any header('Location: ...') redirect below can still be sent.
require_once __DIR__ . '/includes/auth.php';
require_login();
require_permission('team_tasks');

$u = current_user();
$isAdmin = is_founder_or_hr($u);
$filterProject = isset($_GET['project_id']) ? (int)$_GET['project_id'] : null;

// Who this user is allowed to assign/reassign tasks to. Team Leads can assign
// across departments (e.g. a Developer needing an image from a Designer),
// same as Founder/Hr.
$assignable = $pdo->query('
    SELECT u.id, u.name, u.department_id, d.name AS department_name
    FROM users u LEFT JOIN departments d ON d.id = u.department_id
    WHERE u.active = 1 ORDER BY u.name
')->fetchAll();
$assignableIds = array_column($assignable, 'id');
$projects = $pdo->query('SELECT id, name, code FROM projects ORDER BY name')->fetchAll();

function can_assign_to($userId, $assignableIds) {
    return in_array((int)$userId, array_map('intval', $assignableIds), true);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_task'])) {
    $projectId = (int)($_POST['project_id'] ?? 0);
    if (!$projectId) {
        die('Please choose a project.');
    }
    $newAssignee = $_POST['assignee_id'] ?: null;
    if ($newAssignee !== null && !can_assign_to($newAssignee, $assignableIds)) {
        die('That person is not an active team member.');
    }
    $countStmt = $pdo->prepare('SELECT COUNT(*) c FROM tasks WHERE project_id = ?');
    $countStmt->execute([$projectId]);
    $n = $countStmt->fetch()['c'] + 1;
    $codeStmt = $pdo->prepare('SELECT code FROM projects WHERE id = ?');
    $codeStmt->execute([$projectId]);
    $projectCode = $codeStmt->fetch()['code'] ?? 'GEN';
    $taskCode = $projectCode . '-' . (100 + $n);

    $description = sanitize_rich_text($_POST['description'] ?? '');
    $dueDate = !empty($_POST['due_date']) ? date('Y-m-d H:i:s', strtotime($_POST['due_date'])) : null;

    $stmt = $pdo->prepare('INSERT INTO tasks (task_code, project_id, title, description, assignee_id, priority, task_type, due_date, created_by) VALUES (?,?,?,?,?,?,?,?,?)');
    $stmt->execute([
        $taskCode,
        $projectId,
        trim($_POST['title']),
        $description,
        $newAssignee,
        $_POST['priority'],
        'other',
        $dueDate,
        $u['id'],
    ]);
    $newTaskId = $pdo->lastInsertId();

    save_task_attachment($newTaskId, 'attachment', $u['id']);

    if ($newAssignee) {
        $projectName = '';
        foreach ($projects as $p) {
            if ((int)$p['id'] === $projectId) { $projectName = $p['name']; break; }
        }
        $assigneeDept = '';
        foreach ($assignable as $usr) {
            if ((int)$usr['id'] === (int)$newAssignee) { $assigneeDept = $usr['department_name'] ?? ''; break; }
        }
        notify_task_assignment($newAssignee, $newTaskId, $u['id'], [
            'actor_name'      => $u['name'],
            'project_name'    => $projectName,
            'title'           => trim($_POST['title']),
            'department_name' => $assigneeDept,
            'priority'        => $_POST['priority'] ?? 'medium',
            'deadline'        => $dueDate ? date('d M Y, h:i A', strtotime($dueDate)) : null,
            'description'     => $description,
        ], 'my_tasks', true);
    }

    header('Location: /tasks.php?project_id=' . $projectId);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reassign_task'])) {
    $taskId = (int)$_POST['task_id'];
    $newAssignee = (int)$_POST['new_assignee_id'];
    if (!can_assign_to($newAssignee, $assignableIds)) {
        die('That person is not an active team member.');
    }
    $old = $pdo->prepare('SELECT assignee_id, title, priority, due_date, description, project_id,
            (SELECT name FROM users WHERE id = tasks.assignee_id) AS old_name
        FROM tasks WHERE id = ?');
    $old->execute([$taskId]);
    $oldRow = $old->fetch();

    // Reassigning sends the task back to Pending, so it shows up as active again
    // for whoever now holds it (e.g. sending it back for rework).
    $stmt = $pdo->prepare('UPDATE tasks SET assignee_id = ?, status = ? WHERE id = ?');
    $stmt->execute([$newAssignee, 'todo', $taskId]);

    $newName = $pdo->prepare('SELECT name FROM users WHERE id = ?');
    $newName->execute([$newAssignee]);
    $newNameVal = $newName->fetch()['name'] ?? '';

    $log = $pdo->prepare('INSERT INTO activity_logs (task_id, user_id, action, old_value, new_value) VALUES (?,?,?,?,?)');
    $log->execute([$taskId, $u['id'], 'reassigned', $oldRow['old_name'] ?? 'Unassigned', $newNameVal]);

    $reassignProjectName = '';
    foreach ($projects as $p) {
        if ((int)$p['id'] === (int)$oldRow['project_id']) { $reassignProjectName = $p['name']; break; }
    }
    $reassignDept = '';
    foreach ($assignable as $usr) {
        if ((int)$usr['id'] === (int)$newAssignee) { $reassignDept = $usr['department_name'] ?? ''; break; }
    }
    notify_task_assignment($newAssignee, $taskId, $u['id'], [
        'actor_name'      => $u['name'],
        'project_name'    => $reassignProjectName,
        'title'           => $oldRow['title'] ?? '',
        'department_name' => $reassignDept,
        'priority'        => $oldRow['priority'] ?? 'medium',
        'deadline'        => $oldRow['due_date'] ? date('d M Y, h:i A', strtotime($oldRow['due_date'])) : null,
        'description'     => $oldRow['description'] ?? null,
    ], 'my_tasks', true);

    $note = trim($_POST['reassign_comment'] ?? '');
    if ($note !== '') {
        $cstmt = $pdo->prepare('INSERT INTO comments (task_id, user_id, body) VALUES (?,?,?)');
        $cstmt->execute([$taskId, $u['id'], $note]);
    }

    header('Location: ' . $_SERVER['HTTP_REFERER']);
    exit;
}

require_once __DIR__ . '/includes/layout_top.php';

$sql = "SELECT t.*, p.name AS project_name, usr.name AS assignee_name, usr.department_id AS assignee_dept,
        creator.name AS creator_name
        FROM tasks t
        JOIN projects p ON p.id = t.project_id
        LEFT JOIN users usr ON usr.id = t.assignee_id
        LEFT JOIN users creator ON creator.id = t.created_by";
$where = [];
if ($filterProject) $where[] = 't.project_id = ' . $filterProject;
if (!$isAdmin) {
    $where[] = '(usr.department_id = ' . (int)$u['department_id'] . ' OR t.assignee_id = ' . (int)$u['id'] . ')';
}
if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
$sql .= ' ORDER BY t.due_date IS NULL, t.due_date ASC';
$tasks = $pdo->query($sql)->fetchAll();
?>

<div class="card">
  <h3>Add a task</h3>
  <form method="post" enctype="multipart/form-data">
    <div class="form-row">
      <div>
        <label>Project</label>
        <select name="project_id" required>
          <option value="">Select project</option>
          <?php foreach ($projects as $p): ?>
            <option value="<?= (int)$p['id'] ?>" <?= $filterProject === (int)$p['id'] ? 'selected' : '' ?>><?= h($p['name']) ?> (<?= h($p['code']) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div><label>Title</label><input type="text" name="title" required></div>
      <div>
        <label>Assignee</label>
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
        <label style="margin:0;"><?= icon('paperclip', 14) ?> Attach a file (optional)</label>
        <input type="file" name="attachment">
      </div>
    </div>
    <button class="btn" type="submit" name="add_task">Add task</button>
  </form>
</div>

<div class="card">
  <h3><?= $isAdmin ? 'All tasks — every department' : 'Your department\'s tasks' ?></h3>
  <p style="color:#777;font-size:13px;margin-top:-6px;">
    Status is updated by whoever currently holds the task (see their My Tasks page). You can check status here and reassign who holds it.
  </p>
  <table>
    <tr><th>Code</th><th>Title</th><th>Project</th><th>Assigned to</th><th>Assigned by</th><th>Priority</th><th>Status</th><th>Due</th><th>Reassign</th></tr>
    <?php foreach ($tasks as $t): ?>
      <tr>
        <td><a href="/task_view.php?id=<?= (int)$t['id'] ?>"><?= h($t['task_code']) ?></a></td>
        <td><a href="/task_view.php?id=<?= (int)$t['id'] ?>"><?= h($t['title']) ?></a><?php if (in_array((int)$t['id'], $newly_notified_task_ids, true)): ?> <span class="task-new-dot" title="New comment or update"></span><?php endif; ?></td>
        <td><?= h($t['project_name']) ?></td>
        <td><?= h($t['assignee_name'] ?? 'Unassigned') ?></td>
        <td><?= h($t['creator_name'] ?? '—') ?></td>
        <td><?= h(ucfirst($t['priority'])) ?></td>
        <td><span class="badge badge-<?= h(status_badge_class($t['status'])) ?>"><?= h(status_label($t['status'])) ?></span></td>
        <td><?= $t['due_date'] ? h(date('d M, H:i', strtotime($t['due_date']))) : '—' ?></td>
        <td>
          <form method="post" style="display:flex;flex-direction:column;gap:4px;min-width:150px;">
            <input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>">
            <select name="new_assignee_id" style="font-size:12px;">
              <?php foreach ($assignable as $usr): ?>
                <option value="<?= (int)$usr['id'] ?>" <?= (int)$usr['id'] === (int)$t['assignee_id'] ? 'selected' : '' ?>><?= h($usr['name']) ?><?= $usr['department_name'] ? ' (' . h($usr['department_name']) . ')' : '' ?></option>
              <?php endforeach; ?>
            </select>
            <input type="text" name="reassign_comment" placeholder="Note (e.g. why it's sent back)" style="font-size:12px;padding:4px 6px;margin:0;">
            <button class="btn" type="submit" name="reassign_task" style="padding:4px 10px;font-size:12px;">Go</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$tasks): ?><tr><td colspan="9">No tasks yet.</td></tr><?php endif; ?>
  </table>
</div>

<?php
// Completed tasks, tracked by the date they were actually marked Complete
// (not due date) - scoped the same way the list above is: everything for
// Founder/Hr, just this department for a Team Lead. This is also where a
// task that has dropped off the Board (Board only keeps a completed task
// through the day it was finished) can still be found, by person and/or
// by date / date range - Founder/Hr/Team Lead get the "who" filter, since
// they're the ones who'd ask "what did Priya finish last week".
$canFilterByPerson = $isAdmin || is_lead($u);

$completedFrom = trim($_GET['completed_from'] ?? '');
$completedTo = trim($_GET['completed_to'] ?? '');
$validDate = fn($d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
if (!$validDate($completedFrom)) $completedFrom = '';
if (!$validDate($completedTo)) $completedTo = '';
if ($completedFrom && !$completedTo) $completedTo = $completedFrom;
$usingCustomDates = $completedFrom !== '';

$completedRange = $_GET['completed_range'] ?? '30';
$allowedRanges = ['7', '30', '90', 'all'];
if (!in_array($completedRange, $allowedRanges, true)) $completedRange = '30';

$completedUserId = (int)($_GET['completed_user_id'] ?? 0);
if (!$canFilterByPerson) $completedUserId = 0;

$completedSql = "SELECT t.id, t.title, p.name AS project_name, usr.name AS assignee_name,
    (SELECT MAX(al.created_at) FROM activity_logs al WHERE al.task_id = t.id AND al.action = 'status_changed' AND al.new_value = 'done') AS completed_at
  FROM tasks t
  JOIN projects p ON p.id = t.project_id
  LEFT JOIN users usr ON usr.id = t.assignee_id
  WHERE t.status = 'done'";
$completedParams = [];
if (!$isAdmin) {
    $completedSql .= ' AND usr.department_id = ' . (int)$u['department_id'];
}
if ($completedUserId) {
    $completedSql .= ' AND t.assignee_id = ?';
    $completedParams[] = $completedUserId;
}
$completedSql .= " HAVING completed_at IS NOT NULL";
if ($usingCustomDates) {
    $completedSql .= ' AND completed_at >= ? AND completed_at < DATE_ADD(?, INTERVAL 1 DAY)';
    $completedParams[] = $completedFrom . ' 00:00:00';
    $completedParams[] = $completedTo;
} elseif ($completedRange !== 'all') {
    $completedSql .= ' AND completed_at >= DATE_SUB(NOW(), INTERVAL ' . (int)$completedRange . ' DAY)';
}
$completedSql .= ' ORDER BY completed_at DESC';
$completedStmt = $pdo->prepare($completedSql);
$completedStmt->execute($completedParams);
$completedTasks = $completedStmt->fetchAll();

$rangeLabels = ['7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days', 'all' => 'All time'];
?>
<div class="card">
  <h3 style="margin-bottom:10px;">Completed</h3>
  <form method="get" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px;">
    <?php if ($filterProject): ?><input type="hidden" name="project_id" value="<?= (int)$filterProject ?>"><?php endif; ?>
    <?php if ($canFilterByPerson): ?>
      <select name="completed_user_id" onchange="this.form.submit()" style="font-size:13px;">
        <option value="0">Everyone</option>
        <?php foreach ($assignable as $usr): ?>
          <option value="<?= (int)$usr['id'] ?>" <?= $completedUserId === (int)$usr['id'] ? 'selected' : '' ?>><?= h($usr['name']) ?></option>
        <?php endforeach; ?>
      </select>
    <?php endif; ?>
    <select name="completed_range" onchange="this.form.submit()" style="font-size:13px;">
      <?php foreach ($rangeLabels as $value => $label): ?>
        <option value="<?= h($value) ?>" <?= (!$usingCustomDates && $completedRange === $value) ? 'selected' : '' ?>><?= h($label) ?></option>
      <?php endforeach; ?>
    </select>
    <span style="color:#999;font-size:12px;">or pick a date / range:</span>
    <label style="margin:0;font-size:12px;">From <input type="date" name="completed_from" value="<?= h($completedFrom) ?>" style="font-size:13px;"></label>
    <label style="margin:0;font-size:12px;">To <input type="date" name="completed_to" value="<?= h($completedTo) ?>" style="font-size:13px;"></label>
    <button class="btn" type="submit" style="padding:4px 12px;font-size:12px;">Apply</button>
    <?php if ($usingCustomDates): ?><a href="/tasks.php<?= $filterProject ? '?project_id=' . (int)$filterProject : '' ?>" style="font-size:12px;">Clear</a><?php endif; ?>
  </form>
  <table>
    <tr><th>Title</th><th>Project</th><th>Assigned to</th><th>Completed on</th></tr>
    <?php if (!$completedTasks): ?><tr><td colspan="4">Nothing completed in this range.</td></tr><?php endif; ?>
    <?php foreach ($completedTasks as $t): ?>
      <tr>
        <td><a href="/task_view.php?id=<?= (int)$t['id'] ?>"><?= h($t['title']) ?></a></td>
        <td><?= h($t['project_name']) ?></td>
        <td><?= h($t['assignee_name'] ?? '—') ?></td>
        <td><?= h(date('d M Y, H:i', strtotime($t['completed_at']))) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
