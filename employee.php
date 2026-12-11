<?php
$page_title = 'Employee';
$active = '';
require_once __DIR__ . '/includes/layout_top.php';

$u = current_user();

$empId = (int)($_GET['id'] ?? 0);

$employee = null;
if ($empId) {
    $stmt = $pdo->prepare('SELECT u.*, d.name AS department_name FROM users u LEFT JOIN departments d ON d.id = u.department_id WHERE u.id = ? AND u.active = 1');
    $stmt->execute([$empId]);
    $employee = $stmt->fetch();
}
?>

<div class="sage-wrap">
<?php if (!$employee): ?>
  <p>Employee not found.</p>
<?php else: ?>

  <?php
  // Reports-to chain (only shown to admin/manager viewers).
  $reportsToChain = [];
  if (in_array($u['role'], ['founder', 'hr', 'manager'], true) && $employee['reports_to']) {
      $chainIds = [];
      $nextId = $employee['reports_to'];
      $guard = 0;
      while ($nextId && $guard < 10) {
          $guard++;
          if (in_array($nextId, $chainIds, true)) break; // avoid cycles
          $chainIds[] = $nextId;
          $mgrStmt = $pdo->prepare('SELECT id, name, reports_to FROM users WHERE id = ?');
          $mgrStmt->execute([$nextId]);
          $mgr = $mgrStmt->fetch();
          if (!$mgr) break;
          $reportsToChain[] = $mgr['name'];
          $nextId = $mgr['reports_to'];
      }
  }

  // Hours this week.
  ensure_time_entries_table();
  $weekStmt = $pdo->prepare("SELECT COALESCE(SUM(duration_seconds), 0) FROM time_entries WHERE user_id = ? AND YEARWEEK(start_time, 1) = YEARWEEK(CURDATE(), 1)");
  $weekStmt->execute([$empId]);
  $weekSeconds = (int) $weekStmt->fetchColumn();
  $weekHours = round($weekSeconds / 3600, 1);

  // Days present this month (same pattern as attendance.php's $monthStmt).
  ensure_attendance_table();
  $monthStmt = $pdo->prepare("SELECT COUNT(*) FROM attendance WHERE user_id = ? AND clock_in IS NOT NULL AND DATE_FORMAT(date, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')");
  $monthStmt->execute([$empId]);
  $daysPresentThisMonth = (int) $monthStmt->fetchColumn();

  // Open tasks (not done/approved).
  $openStmt = $pdo->prepare("SELECT COUNT(*) FROM tasks WHERE assignee_id = ? AND status NOT IN ('done','approved')");
  $openStmt->execute([$empId]);
  $openTasks = (int) $openStmt->fetchColumn();

  // Last 5 tasks assigned to this user.
  $recentStmt = $pdo->prepare('SELECT id, title, status FROM tasks WHERE assignee_id = ? ORDER BY created_at DESC LIMIT 5');
  $recentStmt->execute([$empId]);
  $recentTasks = $recentStmt->fetchAll();
  ?>

  <div class="icon-stat-row" style="margin-bottom:16px;">
    <div class="user-chip">
      <span class="user-avatar" style="width:52px;height:52px;font-size:20px;"><?= h(strtoupper(substr($employee['name'], 0, 1))) ?></span>
      <div class="user-info">
        <span class="user-name" style="font-size:18px;"><?= h($employee['name']) ?></span>
        <span class="user-role"><?= h($employee['designation'] ?: ucfirst($employee['role'])) ?></span>
      </div>
    </div>
  </div>

  <div class="chip-row">
    <span class="chip" style="background:var(--blush);color:var(--deep-maroon);"><?= h($employee['department_name'] ?: 'No department') ?></span>
    <span class="chip" style="background:var(--blush);color:var(--deep-maroon);"><?= h(ucfirst($employee['role'])) ?></span>
  </div>

  <?php if ($reportsToChain): ?>
  <p style="color:var(--charcoal);font-size:13px;margin:8px 0 16px;">Reports to: <?= h(implode(' &rarr; ', $reportsToChain)) ?></p>
  <?php endif; ?>

  <div class="icon-stat-row">
    <div class="icon-stat">
      <span class="icon-box">&#9201;</span>
      <div>
        <small>Hours this week</small>
        <strong><?= h($weekHours) ?>h</strong>
      </div>
    </div>
    <div class="icon-stat">
      <span class="icon-box">&#128197;</span>
      <div>
        <small>Days present this month</small>
        <strong><?= h($daysPresentThisMonth) ?></strong>
      </div>
    </div>
    <div class="icon-stat">
      <span class="icon-box">&#128203;</span>
      <div>
        <small>Open tasks</small>
        <strong><?= h($openTasks) ?></strong>
      </div>
    </div>
  </div>

  <h3 style="margin-top:20px;">Recent tasks</h3>
  <?php if (!$recentTasks): ?>
    <p style="color:var(--charcoal);">No tasks assigned yet.</p>
  <?php else: ?>
    <?php foreach ($recentTasks as $t): ?>
      <div class="board-card">
        <div class="board-card-top">
          <a href="/task_view.php?id=<?= (int)$t['id'] ?>" class="board-card-title"><?= h($t['title']) ?></a>
          <span class="status-dot-badge"><span class="dot" style="background:var(--maroon);"></span><?= h(function_exists('status_label') ? status_label($t['status']) : $t['status']) ?></span>
        </div>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>

<?php endif; ?>
</div>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
