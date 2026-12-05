<?php
$page_title = 'Home';
$active = 'dashboard';
require_once __DIR__ . '/includes/layout_top.php';

$u = current_user();

$projectCount = $pdo->query('SELECT COUNT(*) c FROM projects WHERE status = "active"')->fetch()['c'];

if (is_founder_or_hr($u)) {
    $overdueCount = $pdo->query('SELECT COUNT(*) c FROM tasks WHERE due_date < NOW() AND status NOT IN ("done","cancelled")')->fetch()['c'];
} elseif (is_lead($u)) {
    $stmt = $pdo->prepare('SELECT COUNT(*) c FROM tasks t LEFT JOIN users usr ON usr.id = t.assignee_id
        WHERE t.due_date < NOW() AND t.status NOT IN ("done","cancelled") AND (usr.department_id = ? OR t.assignee_id = ?)');
    $stmt->execute([$u['department_id'], $u['id']]);
    $overdueCount = $stmt->fetch()['c'];
} else {
    $stmt = $pdo->prepare('SELECT COUNT(*) c FROM tasks WHERE due_date < NOW() AND status NOT IN ("done","cancelled") AND assignee_id = ?');
    $stmt->execute([$u['id']]);
    $overdueCount = $stmt->fetch()['c'];
}

$myTasksStmt = $pdo->prepare('SELECT t.*, p.name AS project_name
  FROM tasks t
  JOIN projects p ON p.id = t.project_id
  WHERE t.assignee_id = ? AND t.status NOT IN ("done","cancelled")
  ORDER BY t.due_date ASC LIMIT 8');
$myTasksStmt->execute([$u['id']]);
$myTasks = $myTasksStmt->fetchAll();

// Every account's own task counts: a task assigned to you counts as Active
// (Pending) until you move it to Processing, then Complete once done -
// scoped to this account only, not company-wide.
$myStatusCounts = ['Pending' => 0, 'Processing' => 0, 'Complete' => 0];
$myStatusStmt = $pdo->prepare('SELECT status, COUNT(*) c FROM tasks WHERE assignee_id = ? GROUP BY status');
$myStatusStmt->execute([$u['id']]);
foreach ($myStatusStmt->fetchAll() as $row) {
    $label = status_label($row['status']);
    $myStatusCounts[$label] = ($myStatusCounts[$label] ?? 0) + (int)$row['c'];
}

if (is_founder_or_hr($u)) {
    $memberCount = $pdo->query('SELECT COUNT(*) c FROM users WHERE active = 1')->fetch()['c'];

    $statusCounts = ['Pending' => 0, 'Processing' => 0, 'Complete' => 0];
    foreach ($pdo->query('SELECT status, COUNT(*) c FROM tasks GROUP BY status')->fetchAll() as $row) {
        $statusCounts[status_label($row['status'])] = ($statusCounts[status_label($row['status'])] ?? 0) + (int)$row['c'];
    }

    $deptRows = $pdo->query("SELECT d.id, d.name,
        (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id AND u.active = 1) AS member_count,
        (SELECT GROUP_CONCAT(name SEPARATOR ', ') FROM users u WHERE u.department_id = d.id AND u.role = 'manager' AND u.active = 1) AS leads,
        (SELECT COUNT(*) FROM tasks t JOIN users u2 ON u2.id = t.assignee_id WHERE u2.department_id = d.id AND t.status NOT IN ('done','cancelled')) AS open_tasks
        FROM departments d ORDER BY d.name")->fetchAll();

    $recentActivity = $pdo->query("SELECT al.*, u.name AS actor, t.title AS task_title
        FROM activity_logs al
        JOIN users u ON u.id = al.user_id
        JOIN tasks t ON t.id = al.task_id
        ORDER BY al.created_at DESC LIMIT 10")->fetchAll();
}
?>

<div class="card">
  <div class="stat-row">
    <div class="stat-box"><strong><?= $projectCount ?></strong><small>Active projects</small></div>
    <div class="stat-box"><strong><?= $overdueCount ?></strong><small>Overdue tasks</small></div>
    <div class="stat-box"><strong><?= $myStatusCounts['Pending'] ?></strong><small>Active</small></div>
    <div class="stat-box"><strong><?= $myStatusCounts['Processing'] ?></strong><small>Processing</small></div>
    <div class="stat-box"><strong><?= $myStatusCounts['Complete'] ?></strong><small>Complete</small></div>
  </div>
</div>

<?php if (is_founder_or_hr($u)): ?>
<div class="card">
  <div class="stat-row">
    <div class="stat-box"><strong><?= $memberCount ?></strong><small>Active team members</small></div>
    <div class="stat-box"><strong><?= $statusCounts['Pending'] ?></strong><small>Pending company-wide</small></div>
    <div class="stat-box"><strong><?= $statusCounts['Processing'] ?></strong><small>Processing company-wide</small></div>
    <div class="stat-box"><strong><?= $statusCounts['Complete'] ?></strong><small>Complete company-wide</small></div>
  </div>
</div>

<div class="card">
  <h3>Departments overview</h3>
  <table>
    <tr><th>Department</th><th>Team Lead</th><th>Members</th><th>Open tasks</th></tr>
    <?php foreach ($deptRows as $d): ?>
      <tr>
        <td><?= h($d['name']) ?></td>
        <td><?= h($d['leads'] ?: '—') ?></td>
        <td><?= (int)$d['member_count'] ?></td>
        <td><?= (int)$d['open_tasks'] ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$deptRows): ?><tr><td colspan="4">No departments yet.</td></tr><?php endif; ?>
  </table>
</div>

<div class="card">
  <h3>Recent activity</h3>
  <table>
    <tr><th>Who</th><th>What</th><th>Task</th><th>When</th></tr>
    <?php foreach ($recentActivity as $a): ?>
      <tr>
        <td><?= h($a['actor']) ?></td>
        <td><?= h(str_replace('_', ' ', $a['action'])) ?><?= $a['new_value'] ? ': ' . h($a['new_value']) : '' ?></td>
        <td><?= h($a['task_title']) ?></td>
        <td><?= h(date('d M, H:i', strtotime($a['created_at']))) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$recentActivity): ?><tr><td colspan="4">No activity yet.</td></tr><?php endif; ?>
  </table>
</div>
<?php endif; ?>

<div class="card">
  <h3>My tasks</h3>
  <table>
    <tr><th>Title</th><th>Project</th><th>Status</th><th>Due</th></tr>
    <?php if (!$myTasks): ?>
      <tr><td colspan="4">No tasks assigned to you right now.</td></tr>
    <?php endif; ?>
    <?php foreach ($myTasks as $t): ?>
      <tr>
        <td><?= h($t['title']) ?></td>
        <td><?= h($t['project_name']) ?></td>
        <td><span class="badge badge-<?= h(status_badge_class($t['status'])) ?>"><?= h(status_label($t['status'])) ?></span></td>
        <td><?= $t['due_date'] ? h(date('d M, H:i', strtotime($t['due_date']))) : '—' ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
