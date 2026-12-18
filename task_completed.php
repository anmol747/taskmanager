<?php
$page_title = 'Task Completed';
$active = 'task_completed';
require_once __DIR__ . '/includes/auth.php';
require_login();
require_once __DIR__ . '/includes/layout_top.php';

$u = current_user();
$isAdmin = is_founder_or_hr($u);
$canFilterByPerson = $isAdmin || is_lead($u);

// Everyone sees their own completed tasks here, by date or date range.
// Founder/Hr/Team Lead additionally get a "person" filter, scoped the same
// way Team Tasks is: everything for Founder/Hr, just their own department
// for a Team Lead - so they can look up what a specific person finished.
// This is also where a task that has aged off the Board (the Board only
// keeps a completed task through the day it was finished) can still be
// found - nothing is ever deleted, it just moved here.
$completedFrom = trim($_GET['completed_from'] ?? '');
$completedTo = trim($_GET['completed_to'] ?? '');
$validDate = fn($d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
if (!$validDate($completedFrom)) $completedFrom = '';
if (!$validDate($completedTo)) $completedTo = '';
// A single date picked (From only, or From = To) is just a range of one day.
if ($completedFrom && !$completedTo) $completedTo = $completedFrom;
$usingCustomDates = $completedFrom !== '';

$completedRange = $_GET['completed_range'] ?? '30';
$allowedRanges = ['7', '30', '90', 'all'];
if (!in_array($completedRange, $allowedRanges, true)) $completedRange = '30';

$assignable = [];
if ($canFilterByPerson) {
    $peopleStmt = $pdo->query('SELECT id, name FROM users WHERE active = 1 ORDER BY name');
    $assignable = $peopleStmt->fetchAll();
}
$completedUserId = (int)($_GET['completed_user_id'] ?? 0);
if (!$canFilterByPerson) $completedUserId = $u['id']; // non-admins only ever see their own

$completedSql = "SELECT t.id, t.title, p.name AS project_name, usr.name AS assignee_name,
    (SELECT MAX(al.created_at) FROM activity_logs al WHERE al.task_id = t.id AND al.action = 'status_changed' AND al.new_value = 'done') AS completed_at
  FROM tasks t
  JOIN projects p ON p.id = t.project_id
  LEFT JOIN users usr ON usr.id = t.assignee_id
  WHERE t.status = 'done'";
$completedParams = [];
if ($canFilterByPerson && !$isAdmin) {
    // Team Lead: scope to their own department, whether "Everyone" or a
    // specific person within it is picked.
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
  <h3 style="margin-bottom:4px;">Task Completed</h3>
  <p style="color:#777;font-size:13px;margin-top:0;">
    A task marked Complete stays on the Board only through the day it was finished - find it here afterwards, by date, date range<?= $canFilterByPerson ? ', or person' : '' ?>.
  </p>
  <form method="get" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px;">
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
    <?php if ($usingCustomDates): ?><a href="/task_completed.php" style="font-size:12px;">Clear</a><?php endif; ?>
  </form>
  <table>
    <tr><th>Title</th><th>Project</th><?php if ($canFilterByPerson): ?><th>Assigned to</th><?php endif; ?><th>Completed on</th></tr>
    <?php if (!$completedTasks): ?><tr><td colspan="<?= $canFilterByPerson ? 4 : 3 ?>">Nothing completed in this range.</td></tr><?php endif; ?>
    <?php foreach ($completedTasks as $t): ?>
      <tr>
        <td><a href="/task_view.php?id=<?= (int)$t['id'] ?>"><?= h($t['title']) ?></a></td>
        <td><?= h($t['project_name']) ?></td>
        <?php if ($canFilterByPerson): ?><td><?= h($t['assignee_name'] ?? '—') ?></td><?php endif; ?>
        <td><?= h(date('d M Y, H:i', strtotime($t['completed_at']))) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
