<?php
$page_title = 'My Tasks';
$active = 'my_tasks';
// Auth + POST handling run before layout_top.php (which echoes the page
// shell) so any header('Location: ...') redirect below can still be sent.
require_once __DIR__ . '/includes/auth.php';
require_login();

$u = current_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_status'])) {
    $taskId = (int)$_POST['task_id'];
    $newStatus = $_POST['status'];
    $allowed = array_keys(simple_status_options());

    // Only the person currently holding the task can change its status (admins can override).
    $check = $pdo->prepare('SELECT assignee_id, created_by, title, status FROM tasks WHERE id = ?');
    $check->execute([$taskId]);
    $row = $check->fetch();
    $isHolder = $row && (int)$row['assignee_id'] === (int)$u['id'];

    if (($isHolder || is_founder_or_hr($u)) && in_array($newStatus, $allowed, true)) {
        $stmt = $pdo->prepare('UPDATE tasks SET status = ? WHERE id = ?');
        $stmt->execute([$newStatus, $taskId]);
        apply_task_status_timer($taskId, $row['status'], $newStatus);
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

require_once __DIR__ . '/includes/layout_top.php';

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
        $fileNote = $t['attachment_count'] > 0 ? ' <span title="File attached">' . icon('paperclip', 14) . '</span>' : '';
        $newNote = in_array((int)$t['id'], $newIds, true) ? ' <span class="task-new-dot" title="New comment or update"></span>' : '';
        $isOverdueProcessing = is_processing_status($t['status']) && $t['due_date'] && strtotime($t['due_date']) < time();
        $rowStyle = $isOverdueProcessing ? ' style="background:#FBE7E7;"' : '';
        echo '<tr' . $rowStyle . '><td><a href="/task_view.php?id=' . (int)$t['id'] . '">' . h($t['title']) . '</a>' . $fileNote . $newNote
            . ($isOverdueProcessing ? ' <span style="color:#C9473F;font-size:11px;font-weight:bold;">OVERDUE</span>' : '') . '</td>';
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

render_group('Overdue', $overdue, $newly_notified_task_ids);
render_group('Today', $today, $newly_notified_task_ids);
render_group('Later / no due date', $later, $newly_notified_task_ids);

// Completed tasks, tracked by the date they were actually marked Complete
// (not due date) - so "what did I finish a month ago / 6-7 days ago" is
// answerable, and tasks that have already dropped off the Board (Board
// only keeps a completed task through the day it was finished) can still
// be found here, by date or date range. Pulled from activity_logs (the
// status_changed -> done entry), since tasks has no separate completed_at
// column.
$completedFrom = trim($_GET['completed_from'] ?? '');
$completedTo = trim($_GET['completed_to'] ?? '');
$validDate = fn($d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
if (!$validDate($completedFrom)) $completedFrom = '';
if (!$validDate($completedTo)) $completedTo = '';
// A single date picked (From only, or From = To) is just a range of one day.
if ($completedFrom && !$completedTo) $completedTo = $completedFrom;

$completedRange = $_GET['completed_range'] ?? '30';
$allowedRanges = ['7', '30', '90', 'all'];
if (!in_array($completedRange, $allowedRanges, true)) $completedRange = '30';
$usingCustomDates = $completedFrom !== '';

$completedSql = "SELECT t.id, t.title, p.name AS project_name,
    (SELECT MAX(al.created_at) FROM activity_logs al WHERE al.task_id = t.id AND al.action = 'status_changed' AND al.new_value = 'done') AS completed_at
  FROM tasks t
  JOIN projects p ON p.id = t.project_id
  WHERE t.assignee_id = ? AND t.status = 'done'
  HAVING completed_at IS NOT NULL";
$completedParams = [$u['id']];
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
    <select name="completed_range" onchange="this.form.submit()" style="font-size:13px;">
      <?php foreach ($rangeLabels as $value => $label): ?>
        <option value="<?= h($value) ?>" <?= (!$usingCustomDates && $completedRange === $value) ? 'selected' : '' ?>><?= h($label) ?></option>
      <?php endforeach; ?>
    </select>
    <span style="color:#999;font-size:12px;">or pick a date / range:</span>
    <label style="margin:0;font-size:12px;">From <input type="date" name="completed_from" value="<?= h($completedFrom) ?>" style="font-size:13px;"></label>
    <label style="margin:0;font-size:12px;">To <input type="date" name="completed_to" value="<?= h($completedTo) ?>" style="font-size:13px;"></label>
    <button class="btn" type="submit" style="padding:4px 12px;font-size:12px;">Apply</button>
    <?php if ($usingCustomDates): ?><a href="/my_tasks.php" style="font-size:12px;">Clear</a><?php endif; ?>
  </form>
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
