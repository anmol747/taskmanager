<?php
$page_title = 'Reports';
$active = 'reports';
require_once __DIR__ . '/includes/auth.php';
require_permission('reports');
require_once __DIR__ . '/includes/layout_top.php';

$u = current_user();
ensure_time_entries_table(); // idempotent — in case Attendance/Leave haven't run yet on a fresh DB
ensure_attendance_table();

// Local helper (same small pattern as attendance.php's format_hours() / time_tracking.php's tt_format_hours()).
function reports_format_hours($seconds) {
    $seconds = (int) $seconds;
    $h = floor($seconds / 3600);
    $m = floor(($seconds % 3600) / 60);
    return $h . 'h ' . $m . 'm';
}

// --- Date range (defaults to the last 30 days) ---
$from = trim($_GET['from'] ?? '');
$to = trim($_GET['to'] ?? '');
if ($from === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
    $from = date('Y-m-d', strtotime('-29 days'));
}
if ($to === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
    $to = date('Y-m-d');
}
$rangeStart = $from . ' 00:00:00';
$rangeEnd = $to . ' 23:59:59';

// --- Role-based scoping: which users this account is allowed to see ---
$visibleUserIds = reports_visible_user_ids($pdo, $u);
if (!$visibleUserIds) {
    $visibleUserIds = [0]; // never matches a real row, keeps the IN() clause valid
}
$placeholders = implode(',', array_fill(0, count($visibleUserIds), '?'));

// --- CSV export branch (must run before any HTML output) ---
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $sql = "SELECT u.id, u.name, d.name AS department_name,
            COALESCE(te.hours_seconds, 0) AS hours_seconds,
            COALESCE(tc.completed_count, 0) AS completed_count,
            COALESCE(att.days_present, 0) AS days_present
        FROM users u
        LEFT JOIN departments d ON d.id = u.department_id
        LEFT JOIN (
            SELECT user_id, SUM(duration_seconds) hours_seconds
            FROM time_entries
            WHERE start_time BETWEEN ? AND ? AND user_id IN ($placeholders)
            GROUP BY user_id
        ) te ON te.user_id = u.id
        LEFT JOIN (
            SELECT t.assignee_id, COUNT(*) completed_count
            FROM activity_logs al
            JOIN tasks t ON t.id = al.task_id
            WHERE al.action = 'status_changed' AND al.new_value IN ('done','approved')
              AND al.created_at BETWEEN ? AND ? AND t.assignee_id IN ($placeholders)
            GROUP BY t.assignee_id
        ) tc ON tc.assignee_id = u.id
        LEFT JOIN (
            SELECT user_id, COUNT(DISTINCT date) days_present
            FROM attendance
            WHERE clock_in IS NOT NULL AND date BETWEEN ? AND ? AND user_id IN ($placeholders)
            GROUP BY user_id
        ) att ON att.user_id = u.id
        WHERE u.active = 1 AND u.id IN ($placeholders)
        ORDER BY hours_seconds DESC, u.name";
    $params = array_merge([$rangeStart, $rangeEnd], $visibleUserIds,
        [$rangeStart, $rangeEnd], $visibleUserIds,
        [$from, $to], $visibleUserIds,
        $visibleUserIds);
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="report.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Name', 'Department', 'Hours Tracked', 'Completed Tasks', 'Attendance Days Present']);
    $totalSeconds = 0;
    $totalCompleted = 0;
    $totalDays = 0;
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['name'],
            $r['department_name'] ?: '—',
            reports_format_hours($r['hours_seconds']),
            (int) $r['completed_count'],
            (int) $r['days_present'],
        ]);
        $totalSeconds += (int) $r['hours_seconds'];
        $totalCompleted += (int) $r['completed_count'];
        $totalDays += (int) $r['days_present'];
    }
    fputcsv($out, ['Total', '', reports_format_hours($totalSeconds), $totalCompleted, $totalDays]);
    fclose($out);
    exit;
}

// --- Stat row ---

// Total tracked hours in range, role-scoped.
$stmt = $pdo->prepare("SELECT COALESCE(SUM(duration_seconds),0) s FROM time_entries
    WHERE start_time BETWEEN ? AND ? AND user_id IN ($placeholders)");
$stmt->execute(array_merge([$rangeStart, $rangeEnd], $visibleUserIds));
$totalTrackedSeconds = (int) $stmt->fetch()['s'];

// Completed tasks in range, role-scoped (status moved to done/approved, i.e. the "Complete" bucket).
$stmt = $pdo->prepare("SELECT COUNT(*) c FROM activity_logs al
    JOIN tasks t ON t.id = al.task_id
    WHERE al.action = 'status_changed' AND al.new_value IN ('done','approved')
      AND al.created_at BETWEEN ? AND ? AND t.assignee_id IN ($placeholders)");
$stmt->execute(array_merge([$rangeStart, $rangeEnd], $visibleUserIds));
$completedTasksCount = (int) $stmt->fetch()['c'];

// Active people: distinct users with at least one time_entries or attendance row in range, role-scoped.
$stmt = $pdo->prepare("SELECT COUNT(DISTINCT user_id) c FROM (
        SELECT user_id FROM time_entries WHERE start_time BETWEEN ? AND ? AND user_id IN ($placeholders)
        UNION
        SELECT user_id FROM attendance WHERE date BETWEEN ? AND ? AND user_id IN ($placeholders)
    ) x");
$stmt->execute(array_merge([$rangeStart, $rangeEnd], $visibleUserIds, [$from, $to], $visibleUserIds));
$activePeopleCount = (int) $stmt->fetch()['c'];

// On-time attendance %: the schema has no "expected shift start" cutoff to compare clock_in
// against, so this is approximated as the % of (role-scoped, active) weekdays in the range
// that have a clock_in row at all, i.e. "showed up" rate — not a punctuality rate.
$weekdayCount = 0;
$cursor = strtotime($from);
$endTs = strtotime($to);
while ($cursor <= $endTs) {
    $dow = (int) date('N', $cursor);
    if ($dow <= 5) $weekdayCount++;
    $cursor = strtotime('+1 day', $cursor);
}
$expectedWorkdaySlots = $weekdayCount * count($visibleUserIds);
$stmt = $pdo->prepare("SELECT COUNT(DISTINCT CONCAT(user_id, '_', date)) c FROM attendance
    WHERE clock_in IS NOT NULL AND date BETWEEN ? AND ? AND user_id IN ($placeholders)");
$stmt->execute(array_merge([$from, $to], $visibleUserIds));
$daysWithClockIn = (int) $stmt->fetch()['c'];
$onTimePct = $expectedWorkdaySlots > 0 ? round(($daysWithClockIn / $expectedWorkdaySlots) * 100) : 0;

// --- Hours by project (for the doughnut chart) ---
$stmt = $pdo->prepare("SELECT COALESCE(p.name, 'No project') AS project_name, SUM(te.duration_seconds) s
    FROM time_entries te
    LEFT JOIN projects p ON p.id = te.project_id
    WHERE te.start_time BETWEEN ? AND ? AND te.user_id IN ($placeholders)
    GROUP BY COALESCE(p.name, 'No project')
    ORDER BY s DESC");
$stmt->execute(array_merge([$rangeStart, $rangeEnd], $visibleUserIds));
$projectRows = $stmt->fetchAll();
$projectLabels = array_column($projectRows, 'project_name');
$projectSeconds = array_map('intval', array_column($projectRows, 's'));
$projectTotalSeconds = array_sum($projectSeconds);

// --- Hours table: one row per user, role-scoped ---
$sql = "SELECT u.id, u.name, d.name AS department_name,
        COALESCE(te.hours_seconds, 0) AS hours_seconds,
        COALESCE(tc.completed_count, 0) AS completed_count,
        COALESCE(att.days_present, 0) AS days_present
    FROM users u
    LEFT JOIN departments d ON d.id = u.department_id
    LEFT JOIN (
        SELECT user_id, SUM(duration_seconds) hours_seconds
        FROM time_entries
        WHERE start_time BETWEEN ? AND ? AND user_id IN ($placeholders)
        GROUP BY user_id
    ) te ON te.user_id = u.id
    LEFT JOIN (
        SELECT t.assignee_id, COUNT(*) completed_count
        FROM activity_logs al
        JOIN tasks t ON t.id = al.task_id
        WHERE al.action = 'status_changed' AND al.new_value IN ('done','approved')
          AND al.created_at BETWEEN ? AND ? AND t.assignee_id IN ($placeholders)
        GROUP BY t.assignee_id
    ) tc ON tc.assignee_id = u.id
    LEFT JOIN (
        SELECT user_id, COUNT(DISTINCT date) days_present
        FROM attendance
        WHERE clock_in IS NOT NULL AND date BETWEEN ? AND ? AND user_id IN ($placeholders)
        GROUP BY user_id
    ) att ON att.user_id = u.id
    WHERE u.active = 1 AND u.id IN ($placeholders)
    ORDER BY hours_seconds DESC, u.name";
$params = array_merge([$rangeStart, $rangeEnd], $visibleUserIds,
    [$rangeStart, $rangeEnd], $visibleUserIds,
    [$from, $to], $visibleUserIds,
    $visibleUserIds);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$userRows = $stmt->fetchAll();

$totalRowSeconds = array_sum(array_column($userRows, 'hours_seconds'));
$totalRowCompleted = array_sum(array_column($userRows, 'completed_count'));
$totalRowDays = array_sum(array_column($userRows, 'days_present'));

$exportUrl = '?from=' . urlencode($from) . '&to=' . urlencode($to) . '&export=csv';
?>

<div class="sage-wrap" style="margin-bottom:20px;">
  <div class="chip-row" style="justify-content:space-between;">
    <form method="get" class="reports-filter-form">
      <div class="form-field">
        <label for="from">From</label>
        <input type="date" id="from" name="from" value="<?= h($from) ?>">
      </div>
      <div class="form-field">
        <label for="to">To</label>
        <input type="date" id="to" name="to" value="<?= h($to) ?>">
      </div>
      <button class="btn" type="submit">Filter</button>
    </form>
    <a class="btn reports-export-btn" href="<?= h($exportUrl) ?>">Export CSV</a>
  </div>
</div>

<div class="icon-stat-row">
  <div class="icon-stat"><span class="icon-box"><?= icon('clock') ?></span><div><small>Total tracked hours</small><strong><?= h(reports_format_hours($totalTrackedSeconds)) ?></strong></div></div>
  <div class="icon-stat"><span class="icon-box"><?= icon('check-circle') ?></span><div><small>Completed tasks</small><strong><?= $completedTasksCount ?></strong></div></div>
  <div class="icon-stat"><span class="icon-box"><?= icon('users') ?></span><div><small>Active people</small><strong><?= $activePeopleCount ?></strong></div></div>
  <div class="icon-stat"><span class="icon-box"><?= icon('calendar') ?></span><div><small>On-time attendance</small><strong><?= $onTimePct ?>%</strong></div></div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px;">
  <div class="card" style="margin-bottom:0;">
    <h3 style="font-size:14px;margin:0 0 10px;">Hours by project</h3>
    <div style="position:relative;width:100%;height:240px;">
      <canvas id="projectHoursChart" role="img" aria-label="Doughnut chart of tracked hours by project, as a percentage of total"></canvas>
    </div>
    <?php if (!$projectRows): ?><p style="color:var(--charcoal);font-size:13px;margin-top:10px;">No time entries in this range.</p><?php endif; ?>
  </div>
  <div class="card" style="margin-bottom:0;">
    <h3 style="font-size:14px;margin:0 0 10px;">Project breakdown</h3>
    <?php foreach ($projectRows as $i => $pr): $pct = $projectTotalSeconds > 0 ? round($pr['s'] / $projectTotalSeconds * 100) : 0; ?>
      <div class="status-dot-badge" style="margin-bottom:8px;">
        <span class="dot" style="background:hsl(<?= ($i * 47) % 360 ?>,55%,50%);"></span>
        <?= h($pr['project_name']) ?> &mdash; <?= h(reports_format_hours($pr['s'])) ?> (<?= $pct ?>%)
      </div>
    <?php endforeach; ?>
  </div>
</div>

<div class="card">
  <h3 style="margin-top:0;">Hours report</h3>
  <div class="reports-table-wrap">
    <table>
      <tr><th>Name</th><th>Department</th><th>Hours Tracked</th><th>Completed Tasks</th><th>Attendance Days Present</th></tr>
      <?php if (!$userRows): ?>
        <tr><td colspan="5">No data for this range.</td></tr>
      <?php endif; ?>
      <?php foreach ($userRows as $r): ?>
        <tr>
          <td><?= h($r['name']) ?></td>
          <td><?= h($r['department_name'] ?: '—') ?></td>
          <td><?= h(reports_format_hours($r['hours_seconds'])) ?></td>
          <td><?= (int) $r['completed_count'] ?></td>
          <td><?= (int) $r['days_present'] ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if ($userRows): ?>
        <tr class="reports-table-totals">
          <td>Total</td>
          <td></td>
          <td><?= h(reports_format_hours($totalRowSeconds)) ?></td>
          <td><?= $totalRowCompleted ?></td>
          <td><?= $totalRowDays ?></td>
        </tr>
      <?php endif; ?>
    </table>
  </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.js" defer></script>
<script defer>
document.addEventListener('DOMContentLoaded', function () {
  new Chart(document.getElementById('projectHoursChart'), {
    type: 'doughnut',
    data: {
      labels: <?= json_encode($projectLabels) ?>,
      datasets: [{
        data: <?= json_encode($projectSeconds) ?>,
        backgroundColor: <?= json_encode(array_map(fn($i) => "hsl(" . (($i * 47) % 360) . ",55%,50%)", array_keys($projectLabels))) ?>
      }]
    },
    options: {
      responsive: true, maintainAspectRatio: false,
      plugins: {
        legend: { position: 'bottom', labels: { boxWidth: 10, font: { size: 11 } } },
        tooltip: { callbacks: { label: function(ctx) {
          var total = ctx.dataset.data.reduce(function(a,b){ return a+b; }, 0);
          var pct = total > 0 ? Math.round(ctx.parsed / total * 100) : 0;
          return ctx.label + ': ' + pct + '%';
        } } }
      }
    }
  });
});
</script>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
