<?php
$page_title = 'Home';
$active = 'dashboard';
require_once __DIR__ . '/includes/layout_top.php';

$u = current_user();

$projectCount = $pdo->query('SELECT COUNT(*) c FROM projects WHERE status = "active"')->fetch()['c'];
$overdueCount = $pdo->query('SELECT COUNT(*) c FROM tasks WHERE due_date < NOW() AND status NOT IN ("done","cancelled")')->fetch()['c'];

$myTasksStmt = $pdo->prepare('SELECT t.*, p.name AS project_name
  FROM tasks t
  JOIN projects p ON p.id = t.project_id
  WHERE t.assignee_id = ? AND t.status NOT IN ("done","cancelled")
  ORDER BY t.due_date ASC LIMIT 8');
$myTasksStmt->execute([$u['id']]);
$myTasks = $myTasksStmt->fetchAll();
?>

<div class="card">
  <div style="display:flex;gap:20px;">
    <div><strong style="font-size:22px;color:var(--maroon)"><?= $projectCount ?></strong><br><small>Active projects</small></div>
    <div><strong style="font-size:22px;color:var(--maroon)"><?= $overdueCount ?></strong><br><small>Overdue tasks</small></div>
  </div>
</div>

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
        <td><span class="badge badge-<?= h($t['status']) ?>"><?= h(str_replace('_',' ',$t['status'])) ?></span></td>
        <td><?= $t['due_date'] ? h(date('d M, H:i', strtotime($t['due_date']))) : '—' ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
