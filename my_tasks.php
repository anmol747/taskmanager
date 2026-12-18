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

// Completed tasks have their own "Task Completed" tab now (task_completed.php),
// not a section on this page.

require_once __DIR__ . '/includes/layout_bottom.php';
