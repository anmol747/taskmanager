<?php
$page_title = 'Home';
$active = 'dashboard';
require_once __DIR__ . '/includes/layout_top.php';

$u = current_user();

// Shared analytics fetcher - used for both the company-wide Analytics
// section (Founder/HR only) and every account's own "Your work" section,
// so the query/chart logic lives in exactly one place.
function fetch_analytics_data(PDO $pdo, string $fromDate, string $toDate, int $employeeId = 0): array {
    $rangeStart = $fromDate . ' 00:00:00';
    $rangeEnd = $toDate . ' 23:59:59';

    // 1. Completion trend - tasks marked Complete per day in range.
    $trendSql = "SELECT DATE(al.created_at) d, COUNT(*) c
        FROM activity_logs al JOIN tasks t ON t.id = al.task_id
        WHERE al.action = 'status_changed' AND al.new_value = 'done'
          AND al.created_at BETWEEN ? AND ?";
    $trendParams = [$rangeStart, $rangeEnd];
    if ($employeeId) { $trendSql .= ' AND t.assignee_id = ?'; $trendParams[] = $employeeId; }
    $trendSql .= ' GROUP BY DATE(al.created_at) ORDER BY d';
    $trendStmt = $pdo->prepare($trendSql);
    $trendStmt->execute($trendParams);
    $trendRows = $trendStmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $trendLabels = [];
    $trendData = [];
    $cursor = strtotime($fromDate);
    $endTs = strtotime($toDate);
    while ($cursor <= $endTs) {
        $key = date('Y-m-d', $cursor);
        $trendLabels[] = date('d M', $cursor);
        $trendData[] = (int)($trendRows[$key] ?? 0);
        $cursor = strtotime('+1 day', $cursor);
    }

    // 2. Workload per person - tasks due in range, by status. When scoped
    // to one employee this naturally comes back as that person's single bar.
    $workloadSql = "SELECT u.name, t.status
        FROM tasks t JOIN users u ON u.id = t.assignee_id
        WHERE u.active = 1 AND t.due_date BETWEEN ? AND ?";
    $workloadParams = [$rangeStart, $rangeEnd];
    if ($employeeId) { $workloadSql .= ' AND u.id = ?'; $workloadParams[] = $employeeId; }
    $workloadStmt = $pdo->prepare($workloadSql);
    $workloadStmt->execute($workloadParams);
    $workload = [];
    foreach ($workloadStmt->fetchAll() as $row) {
        $name = $row['name'];
        if (!isset($workload[$name])) $workload[$name] = ['Pending' => 0, 'Processing' => 0, 'Complete' => 0];
        $label = status_label($row['status']);
        if (isset($workload[$name][$label])) $workload[$name][$label]++;
    }
    uasort($workload, fn($a, $b) => array_sum($b) <=> array_sum($a));
    $workload = array_slice($workload, 0, 10, true);

    // 3. On-time completion rate per person - among tasks completed in range.
    $onTimeSql = "SELECT u.name,
        SUM(CASE WHEN t.due_date IS NULL OR completed.completed_at <= t.due_date THEN 1 ELSE 0 END) AS on_time,
        COUNT(*) AS total
        FROM tasks t
        JOIN users u ON u.id = t.assignee_id
        JOIN (SELECT task_id, MAX(created_at) completed_at FROM activity_logs
              WHERE action = 'status_changed' AND new_value = 'done' GROUP BY task_id) completed
          ON completed.task_id = t.id
        WHERE u.active = 1 AND completed.completed_at BETWEEN ? AND ?";
    $onTimeParams = [$rangeStart, $rangeEnd];
    if ($employeeId) { $onTimeSql .= ' AND u.id = ?'; $onTimeParams[] = $employeeId; }
    $onTimeSql .= ' GROUP BY u.id, u.name ORDER BY total DESC LIMIT 10';
    $onTimeStmt = $pdo->prepare($onTimeSql);
    $onTimeStmt->execute($onTimeParams);
    $onTimeRows = $onTimeStmt->fetchAll();

    // 4. Status breakdown - tasks due in range, by status (company-wide, or
    // just one employee's own tasks).
    $rangeStatusSql = "SELECT status, COUNT(*) c FROM tasks WHERE due_date BETWEEN ? AND ?";
    $rangeStatusParams = [$rangeStart, $rangeEnd];
    if ($employeeId) { $rangeStatusSql .= ' AND assignee_id = ?'; $rangeStatusParams[] = $employeeId; }
    $rangeStatusSql .= ' GROUP BY status';
    $rangeStatusStmt = $pdo->prepare($rangeStatusSql);
    $rangeStatusStmt->execute($rangeStatusParams);
    $rangeStatusCounts = ['Pending' => 0, 'Processing' => 0, 'Complete' => 0];
    foreach ($rangeStatusStmt->fetchAll() as $row) {
        $label = status_label($row['status']);
        if (isset($rangeStatusCounts[$label])) $rangeStatusCounts[$label] += (int)$row['c'];
    }

    return [
        'trendLabels' => $trendLabels,
        'trendData' => $trendData,
        'workload' => $workload,
        'onTimeRows' => $onTimeRows,
        'statusCounts' => $rangeStatusCounts,
    ];
}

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

// Every account gets its own "Your work" analytics - same chart types and
// layout as the company-wide Analytics section below, scoped to just this
// person's tasks.
$myChartFrom = trim($_GET['my_from'] ?? '');
$myChartTo = trim($_GET['my_to'] ?? '');
if ($myChartFrom === '' && $myChartTo === '') {
    $myChartFrom = date('Y-m-d', strtotime('-29 days'));
    $myChartTo = date('Y-m-d');
}
$myAnalytics = fetch_analytics_data($pdo, $myChartFrom ?: '2000-01-01', $myChartTo ?: date('Y-m-d'), (int)$u['id']);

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

    // Analytics charts - all scoped to this date range (default: last 30 days),
    // driven entirely by real task/activity data, not sample numbers.
    $chartFrom = trim($_GET['chart_from'] ?? '');
    $chartTo = trim($_GET['chart_to'] ?? '');
    if ($chartFrom === '' && $chartTo === '') {
        $chartFrom = date('Y-m-d', strtotime('-29 days'));
        $chartTo = date('Y-m-d');
    }

    // Optional: view one employee's own Analytics instead of the whole
    // company. Empty/"" means "All employees" (the default, unchanged
    // behaviour).
    $employees = $pdo->query('SELECT id, name FROM users WHERE active = 1 ORDER BY name')->fetchAll();
    $employeeId = (int)($_GET['employee_id'] ?? 0);
    if ($employeeId && !in_array($employeeId, array_column($employees, 'id'), true)) {
        $employeeId = 0;
    }

    $analytics = fetch_analytics_data($pdo, $chartFrom ?: '2000-01-01', $chartTo ?: date('Y-m-d'), $employeeId);
}
?>

<div class="stat-row">
  <div class="stat-box"><strong><?= $projectCount ?></strong><small>Active projects</small></div>
  <div class="stat-box"><strong><?= $overdueCount ?></strong><small>Overdue tasks</small></div>
  <div class="stat-box"><strong><?= $myStatusCounts['Pending'] ?></strong><small>Active</small></div>
  <div class="stat-box"><strong><?= $myStatusCounts['Processing'] ?></strong><small>Processing</small></div>
  <div class="stat-box"><strong><?= $myStatusCounts['Complete'] ?></strong><small>Complete</small></div>
</div>

<div class="card">
  <h3>Your work</h3>
  <form method="get" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:16px;">
    <div style="display:flex;flex-direction:column;gap:4px;">
      <label style="font-size:12px;color:#777;">From</label>
      <input type="date" name="my_from" value="<?= h($myChartFrom) ?>" style="width:auto;margin-bottom:0;">
    </div>
    <div style="display:flex;flex-direction:column;gap:4px;">
      <label style="font-size:12px;color:#777;">To</label>
      <input type="date" name="my_to" value="<?= h($myChartTo) ?>" style="width:auto;margin-bottom:0;">
    </div>
    <button class="btn" type="submit" style="margin-top:20px;">Filter</button>
  </form>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px;">
  <div class="card" style="margin-bottom:0;">
    <h3 style="font-size:14px;margin:0 0 10px;">Completion trend</h3>
    <div style="position:relative;width:100%;height:220px;">
      <canvas id="myTrendChart" role="img" aria-label="Line chart of your tasks completed per day in the selected range"></canvas>
    </div>
  </div>
  <div class="card" style="margin-bottom:0;">
    <h3 style="font-size:14px;margin:0 0 10px;">Workload (due in range)</h3>
    <div style="position:relative;width:100%;height:220px;">
      <canvas id="myWorkloadChart" role="img" aria-label="Stacked bar chart of your active, processing and complete tasks due in the range"></canvas>
    </div>
  </div>
  <div class="card" style="margin-bottom:0;">
    <h3 style="font-size:14px;margin:0 0 10px;">On-time completion rate</h3>
    <div style="position:relative;width:100%;height:220px;">
      <canvas id="myOnTimeChart" role="img" aria-label="Bar chart of your percentage of tasks completed on or before the deadline"></canvas>
    </div>
  </div>
  <div class="card" style="margin-bottom:0;">
    <h3 style="font-size:14px;margin:0 0 10px;">Status breakdown (due in range)</h3>
    <div style="position:relative;width:100%;height:220px;">
      <canvas id="myStatusChart" role="img" aria-label="Donut chart of your pending, processing and complete tasks due in the range"></canvas>
    </div>
  </div>
</div>

<?php if (is_founder_or_hr($u)): ?>
<div class="stat-row">
  <div class="stat-box"><strong><?= $memberCount ?></strong><small>Active team members</small></div>
  <div class="stat-box"><strong><?= $statusCounts['Pending'] ?></strong><small>Pending company-wide</small></div>
  <div class="stat-box"><strong><?= $statusCounts['Processing'] ?></strong><small>Processing company-wide</small></div>
  <div class="stat-box"><strong><?= $statusCounts['Complete'] ?></strong><small>Complete company-wide</small></div>
</div>

<div class="card">
  <h3>Analytics</h3>
  <form method="get" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:16px;">
    <div style="display:flex;flex-direction:column;gap:4px;">
      <label style="font-size:12px;color:#777;">From</label>
      <input type="date" name="chart_from" value="<?= h($chartFrom) ?>" style="width:auto;margin-bottom:0;">
    </div>
    <div style="display:flex;flex-direction:column;gap:4px;">
      <label style="font-size:12px;color:#777;">To</label>
      <input type="date" name="chart_to" value="<?= h($chartTo) ?>" style="width:auto;margin-bottom:0;">
    </div>
    <div style="display:flex;flex-direction:column;gap:4px;">
      <label style="font-size:12px;color:#777;">Employee</label>
      <select name="employee_id" style="width:auto;margin-bottom:0;">
        <option value="0">All employees</option>
        <?php foreach ($employees as $emp): ?>
          <option value="<?= $emp['id'] ?>" <?= $employeeId === (int)$emp['id'] ? 'selected' : '' ?>><?= h($emp['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button class="btn" type="submit" style="margin-top:20px;">Filter</button>
  </form>

</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px;">
  <div class="card" style="margin-bottom:0;">
    <h3 style="font-size:14px;margin:0 0 10px;">Completion trend<?= $employeeId ? ' - ' . h($employees[array_search($employeeId, array_column($employees, 'id'))]['name']) : '' ?></h3>
    <div style="position:relative;width:100%;height:220px;">
      <canvas id="trendChart" role="img" aria-label="Line chart of tasks completed per day in the selected range"></canvas>
    </div>
  </div>
  <div class="card" style="margin-bottom:0;">
    <h3 style="font-size:14px;margin:0 0 10px;"><?= $employeeId ? 'Workload (due in range)' : 'Workload by person (due in range)' ?></h3>
    <div style="position:relative;width:100%;height:220px;">
      <canvas id="workloadChart" role="img" aria-label="Stacked bar chart of each person's active, processing and complete tasks due in the range"></canvas>
    </div>
  </div>
  <div class="card" style="margin-bottom:0;">
    <h3 style="font-size:14px;margin:0 0 10px;">On-time completion rate</h3>
    <div style="position:relative;width:100%;height:220px;">
      <canvas id="onTimeChart" role="img" aria-label="Bar chart of each person's percentage of tasks completed on or before the deadline"></canvas>
    </div>
  </div>
  <div class="card" style="margin-bottom:0;">
    <h3 style="font-size:14px;margin:0 0 10px;">Status breakdown (due in range)<?= $employeeId ? ' - ' . h($employees[array_search($employeeId, array_column($employees, 'id'))]['name']) : '' ?></h3>
    <div style="position:relative;width:100%;height:220px;">
      <canvas id="statusChart" role="img" aria-label="Donut chart of pending, processing and complete tasks due in the range"></canvas>
    </div>
  </div>
</div>
<?php endif; ?>

<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.js" defer></script>
<script defer>
// Shared chart builders - reused for both the company-wide Analytics
// section and every account's own "Your work" section, so each chart
// type is configured in exactly one place.
function dashLineChart(canvasId, labels, data) {
  new Chart(document.getElementById(canvasId), {
    type: 'line',
    data: {
      labels: labels,
      datasets: [{ data: data, borderColor: '#257de0', backgroundColor: 'rgba(37,125,224,0.1)', fill: true, tension: 0.3, pointRadius: 0, borderWidth: 2 }]
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } },
      scales: { x: { ticks: { maxTicksLimit: 8 }, grid: { display: false } }, y: { beginAtZero: true, ticks: { stepSize: 1 } } } }
  });
}

function dashStackedBarChart(canvasId, labels, pending, processing, complete) {
  new Chart(document.getElementById(canvasId), {
    type: 'bar',
    data: {
      labels: labels,
      datasets: [
        { label: 'Active', data: pending, backgroundColor: '#f2a600' },
        { label: 'Processing', data: processing, backgroundColor: '#257de0' },
        { label: 'Complete', data: complete, backgroundColor: '#00b894' }
      ]
    },
    options: { responsive: true, maintainAspectRatio: false,
      scales: { x: { stacked: true }, y: { stacked: true, beginAtZero: true, ticks: { stepSize: 1 } } },
      plugins: { legend: { position: 'bottom', labels: { boxWidth: 10, font: { size: 11 } } } } }
  });
}

function dashOnTimeBarChart(canvasId, labels, percents) {
  new Chart(document.getElementById(canvasId), {
    type: 'bar',
    data: {
      labels: labels,
      datasets: [{ data: percents, backgroundColor: '#f47230' }]
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false },
      tooltip: { callbacks: { label: (ctx) => ctx.parsed.y + '% on time' } } },
      scales: { y: { beginAtZero: true, max: 100, ticks: { callback: (v) => v + '%' } } } }
  });
}

function dashDonutChart(canvasId, data) {
  new Chart(document.getElementById(canvasId), {
    type: 'doughnut',
    data: {
      labels: ['Pending', 'Processing', 'Complete'],
      datasets: [{ data: data, backgroundColor: ['#f2a600', '#257de0', '#00b894'] }]
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom', labels: { boxWidth: 10, font: { size: 11 } } } } }
  });
}

document.addEventListener('DOMContentLoaded', function () {
  dashLineChart('myTrendChart', <?= json_encode($myAnalytics['trendLabels']) ?>, <?= json_encode($myAnalytics['trendData']) ?>);
  dashStackedBarChart('myWorkloadChart',
    <?= json_encode(array_keys($myAnalytics['workload'])) ?>,
    <?= json_encode(array_column($myAnalytics['workload'], 'Pending')) ?>,
    <?= json_encode(array_column($myAnalytics['workload'], 'Processing')) ?>,
    <?= json_encode(array_column($myAnalytics['workload'], 'Complete')) ?>);
  dashOnTimeBarChart('myOnTimeChart',
    <?= json_encode(array_column($myAnalytics['onTimeRows'], 'name')) ?>,
    <?= json_encode(array_map(fn($r) => $r['total'] > 0 ? round($r['on_time'] / $r['total'] * 100) : 0, $myAnalytics['onTimeRows'])) ?>);
  dashDonutChart('myStatusChart', <?= json_encode(array_values($myAnalytics['statusCounts'])) ?>);

  <?php if (is_founder_or_hr($u)): ?>
  dashLineChart('trendChart', <?= json_encode($analytics['trendLabels']) ?>, <?= json_encode($analytics['trendData']) ?>);
  dashStackedBarChart('workloadChart',
    <?= json_encode(array_keys($analytics['workload'])) ?>,
    <?= json_encode(array_column($analytics['workload'], 'Pending')) ?>,
    <?= json_encode(array_column($analytics['workload'], 'Processing')) ?>,
    <?= json_encode(array_column($analytics['workload'], 'Complete')) ?>);
  dashOnTimeBarChart('onTimeChart',
    <?= json_encode(array_column($analytics['onTimeRows'], 'name')) ?>,
    <?= json_encode(array_map(fn($r) => $r['total'] > 0 ? round($r['on_time'] / $r['total'] * 100) : 0, $analytics['onTimeRows'])) ?>);
  dashDonutChart('statusChart', <?= json_encode(array_values($analytics['statusCounts'])) ?>);
  <?php endif; ?>
});
</script>

<?php if (is_founder_or_hr($u)): ?>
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
