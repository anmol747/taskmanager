<?php
$page_title = 'Assign a Task';
$active = 'assign_task';
// Auth + POST handling run before layout_top.php (which echoes the page
// shell) so any header('Location: ...') redirect below can still be sent.
require_once __DIR__ . '/includes/auth.php';
require_permission('assign_task');

$u = current_user();

// Anyone - Executive, Team Lead, Hr, Founder - can assign a task to anyone
// else active in the company, with a deadline date & time.
$assignable = $pdo->query('
    SELECT u.id, u.name, u.department_id, d.name AS department_name
    FROM users u LEFT JOIN departments d ON d.id = u.department_id
    WHERE u.active = 1 ORDER BY u.name
')->fetchAll();
$projectsForAssign = $pdo->query('SELECT id, name, code FROM projects ORDER BY name')->fetchAll();
$departmentsForAssign = $pdo->query('SELECT id, name FROM departments ORDER BY name')->fetchAll();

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
        $projectName = '';
        foreach ($projectsForAssign as $p) {
            if ((int)$p['id'] === $projectId) { $projectName = $p['name']; break; }
        }
        $assigneeDept = '';
        foreach ($assignable as $usr) {
            if ((int)$usr['id'] === (int)$assigneeId) { $assigneeDept = $usr['department_name'] ?? ''; break; }
        }
        notify_task_assignment($assigneeId, $newTaskId, $u['id'], [
            'actor_name'       => $u['name'],
            'project_name'     => $projectName,
            'title'            => $title,
            'department_name'  => $assigneeDept,
            'priority'         => $_POST['priority'] ?? 'medium',
            'deadline'         => $dueDate ? date('d M Y, h:i A', strtotime($dueDate)) : null,
            'description'      => $description,
        ], 'my_tasks', true);
    }

    header('Location: /assign_task.php?assigned=1');
    exit;
}

require_once __DIR__ . '/includes/layout_top.php';

if (($_GET['assigned'] ?? '') === '1') {
    $assignSuccess = true;
}

// Anyone can browse every task in the company, filtered by a date range
// (matched against the deadline; a task with no deadline always shows when
// no range is set).
$fromDate = trim($_GET['from_date'] ?? '');
$toDate = trim($_GET['to_date'] ?? '');

$listSql = "SELECT t.*, p.name AS project_name, usr.name AS assignee_name, creator.name AS creator_name
    FROM tasks t
    JOIN projects p ON p.id = t.project_id
    LEFT JOIN users usr ON usr.id = t.assignee_id
    LEFT JOIN users creator ON creator.id = t.created_by";
$listWhere = [];
$listParams = [];
if ($fromDate !== '') {
    $listWhere[] = 't.due_date >= ?';
    $listParams[] = $fromDate . ' 00:00:00';
}
if ($toDate !== '') {
    $listWhere[] = 't.due_date <= ?';
    $listParams[] = $toDate . ' 23:59:59';
}
if ($listWhere) $listSql .= ' WHERE ' . implode(' AND ', $listWhere);
$listSql .= ' ORDER BY t.due_date IS NULL, t.due_date ASC';
$listStmt = $pdo->prepare($listSql);
$listStmt->execute($listParams);
$allTasks = $listStmt->fetchAll();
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
    </div>
    <div class="form-row">
      <div>
        <label>Department</label>
        <select id="assignDeptFilter">
          <option value="">All departments</option>
          <?php foreach ($departmentsForAssign as $d): ?>
            <option value="<?= (int)$d['id'] ?>"><?= h($d['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label>Assign to</label>
        <select name="assignee_id" id="assignAssigneeSelect">
          <option value="">Unassigned</option>
          <?php foreach ($assignable as $usr): ?><option value="<?= (int)$usr['id'] ?>" data-dept="<?= (int)($usr['department_id'] ?? 0) ?>"><?= h($usr['name']) ?><?= $usr['department_name'] ? ' (' . h($usr['department_name']) . ')' : '' ?></option><?php endforeach; ?>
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
    <button class="btn" type="submit" name="assign_task">Assign task</button>
  </form>
</div>

<script>
(function () {
  var deptFilter = document.getElementById('assignDeptFilter');
  var assigneeSelect = document.getElementById('assignAssigneeSelect');
  if (!deptFilter || !assigneeSelect) return;
  var options = Array.prototype.slice.call(assigneeSelect.options);

  deptFilter.addEventListener('change', function () {
    var deptId = deptFilter.value;
    var selectedStillVisible = false;
    options.forEach(function (opt) {
      if (opt.value === '') { return; } // keep "Unassigned" always visible
      var show = !deptId || opt.getAttribute('data-dept') === deptId;
      opt.hidden = !show;
      opt.disabled = !show;
      if (show && opt.selected) selectedStillVisible = true;
    });
    if (!selectedStillVisible) assigneeSelect.value = '';
  });
})();
</script>

<div class="card">
  <h3>All tasks</h3>
  <form method="get" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:16px;">
    <div style="display:flex;flex-direction:column;gap:4px;">
      <label style="font-size:12px;color:#777;">From</label>
      <input type="date" name="from_date" value="<?= h($fromDate) ?>" style="width:auto;margin-bottom:0;">
    </div>
    <div style="display:flex;flex-direction:column;gap:4px;">
      <label style="font-size:12px;color:#777;">To</label>
      <input type="date" name="to_date" value="<?= h($toDate) ?>" style="width:auto;margin-bottom:0;">
    </div>
    <button class="btn" type="submit" style="margin-top:20px;">Filter</button>
    <?php if ($fromDate !== '' || $toDate !== ''): ?>
      <a href="/assign_task.php" class="btn" style="background:#888;margin-top:20px;">Clear</a>
    <?php endif; ?>
  </form>
  <table>
    <tr><th>Title</th><th>Project</th><th>Assigned to</th><th>Assigned by</th><th>Status</th><th>Due</th></tr>
    <?php if (!$allTasks): ?><tr><td colspan="6">No tasks in this range.</td></tr><?php endif; ?>
    <?php foreach ($allTasks as $t): ?>
      <tr>
        <td><a href="/task_view.php?id=<?= (int)$t['id'] ?>"><?= h($t['title']) ?></a></td>
        <td><?= h($t['project_name']) ?></td>
        <td><?= h($t['assignee_name'] ?? 'Unassigned') ?></td>
        <td><?= h($t['creator_name'] ?? '—') ?></td>
        <td><span class="badge badge-<?= h(status_badge_class($t['status'])) ?>"><?= h(status_label($t['status'])) ?></span></td>
        <td><?= $t['due_date'] ? h(date('d M, H:i', strtotime($t['due_date']))) : '—' ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>
<?php

require_once __DIR__ . '/includes/layout_bottom.php';
