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

// Date range for every chart on this page (personal + company-wide), shared
// by one Filter form. Defaults to the last 30 days.
$chartFrom = trim($_GET['chart_from'] ?? '');
$chartTo = trim($_GET['chart_to'] ?? '');
if ($chartFrom === '' && $chartTo === '') {
    $chartFrom = date('Y-m-d', strtotime('-29 days'));
    $chartTo = date('Y-m-d');
}
$rangeStart = ($chartFrom !== '' ? $chartFrom : '2000-01-01') . ' 00:00:00';
$rangeEnd = ($chartTo !== '' ? $chartTo : date('Y-m-d')) . ' 23:59:59';

// Everyone sees their own charts: their completion trend, on-time rate, and
// status breakdown, for the selected range.
$myTrendStmt = $pdo->prepare("SELECT DATE(al.created_at) d, COUNT(*) c
    FROM activity_logs al JOIN tasks t ON t.id = al.task_id
    WHERE al.action = 'status_changed' AND al.new_value = 'done'
      AND t.assignee_id = ? AND al.created_at BETWEEN ? AND ?
    GROUP BY DATE(al.created_at) ORDER BY d");
$myTrendStmt->execute([$u['id'], $rangeStart, $rangeEnd]);
$myTrendRows = $myTrendStmt->fetchAll(PDO::FETCH_KEY_PAIR);
$myTrendLabels = [];
$myTrendData = [];
$cursor = strtotime($chartFrom);
$endTs = strtotime($chartTo);
while ($cursor <= $endTs) {
    $key = date('Y-m-d', $cursor);
    $myTrendLabels[] = date('d M', $cursor);
    $myTrendData[] = (int)($myTrendRows[$key] ?? 0);
    $cursor = strtotime('+1 day', $cursor);
}

$myOnTimeStmt = $pdo->prepare("SELECT
    SUM(CASE WHEN t.due_date IS NULL OR completed.completed_at <= t.due_date THEN 1 ELSE 0 END) AS on_time,
    COUNT(*) AS total
    FROM tasks t
    JOIN (SELECT task_id, MAX(created_at) completed_at FROM activity_logs
          WHERE action = 'status_changed' AND new_value = 'done' GROUP BY task_id) completed
      ON completed.task_id = t.id
    WHERE t.assignee_id = ? AND completed.completed_at BETWEEN ? AND ?");
$myOnTimeStmt->execute([$u['id'], $rangeStart, $rangeEnd]);
$myOnTimeRow = $myOnTimeStmt->fetch();
$myOnTimePct = $myOnTimeRow && $myOnTimeRow['total'] > 0 ? round($myOnTimeRow['on_time'] / $myOnTimeRow['total'] * 100) : 0;

$myRangeStatusStmt = $pdo->prepare('SELECT status, COUNT(*) c FROM tasks WHERE assignee_id = ? AND due_date BETWEEN ? AND ? GROUP BY status');
$myRangeStatusStmt->execute([$u['id'], $rangeStart, $rangeEnd]);
$myRangeStatusCounts = ['Pending' => 0, 'Processing' => 0, 'Complete' => 0];
foreach ($myRangeStatusStmt->fetchAll() as $row) {
    $label = status_label($row['status']);
    if (isset($myRangeStatusCounts[$label])) $myRangeStatusCounts[$label] += (int)$row['c'];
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

    // Company-wide analytics charts (founder/HR only), using the same date
    // range as everyone's personal charts above.

    // 1. Completion trend - tasks marked Complete per day in range.
    $trendStmt = $pdo->prepare("SELECT DATE(al.created_at) d, COUNT(*) c
        FROM activity_logs al
        WHERE al.action = 'status_changed' AND al.new_value = 'done'
          AND al.created_at BETWEEN ? AND ?
        GROUP BY DATE(al.created_at) ORDER BY d");
    $trendStmt->execute([$rangeStart, $rangeEnd]);
    $trendRows = $trendStmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $trendLabels = [];
    $trendData = [];
    $cursor = strtotime($chartFrom !== '' ? $chartFrom : date('Y-m-d', strtotime($rangeStart)));
    $endTs = strtotime($chartTo !== '' ? $chartTo : date('Y-m-d', strtotime($rangeEnd)));
    while ($cursor <= $endTs) {
        $key = date('Y-m-d', $cursor);
        $trendLabels[] = date('d M', $cursor);
        $trendData[] = (int)($trendRows[$key] ?? 0);
        $cursor = strtotime('+1 day', $cursor);
    }

    // 2. Workload per person - tasks due in range, by status.
    $workloadStmt = $pdo->prepare("SELECT u.name, t.status
        FROM tasks t JOIN users u ON u.id = t.assignee_id
        WHERE u.active = 1 AND t.due_date BETWEEN ? AND ?");
    $workloadStmt->execute([$rangeStart, $rangeEnd]);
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
    $onTimeStmt = $pdo->prepare("SELECT u.name,
        SUM(CASE WHEN t.due_date IS NULL OR completed.completed_at <= t.due_date THEN 1 ELSE 0 END) AS on_time,
        COUNT(*) AS total
        FROM tasks t
        JOIN users u ON u.id = t.assignee_id
        JOIN (SELECT task_id, MAX(created_at) completed_at FROM activity_logs
              WHERE action = 'status_changed' AND new_value = 'done' GROUP BY task_id) completed
          ON completed.task_id = t.id
        WHERE u.active = 1 AND completed.completed_at BETWEEN ? AND ?
        GROUP BY u.id, u.name
        ORDER BY total DESC LIMIT 10");
    $onTimeStmt->execute([$rangeStart, $rangeEnd]);
    $onTimeRows = $onTimeStmt->fetchAll();

    // 4. Status breakdown - tasks due in range, by status, company-wide.
    $rangeStatusStmt = $pdo->prepare("SELECT status, COUNT(*) c FROM tasks WHERE due_date BETWEEN ? AND ? GROUP BY status");
    $rangeStatusStmt->execute([$rangeStart, $rangeEnd]);
    $rangeStatusCounts = ['Pending' => 0, 'Processing' => 0, 'Complete' => 0];
    foreach ($rangeStatusStmt->fetchAll() as $row) {
        $label = status_label($row['status']);
        if (isset($rangeStatusCounts[$label])) $rangeStatusCounts[$label] += (int)$row['c'];
    }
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
  <h3>Your activity</h3>
  <form method="get" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:16px;">
    <div style="display:flex;flex-direction:column;gap:4px;">
      <label style="font-size:12px;color:#777;">From</label>
      <input type="date" name="chart_from" value="<?= h($chartFrom) ?>" style="width:auto;margin-bottom:0;">
    </div>
    <div style="display:flex;flex-direction:column;gap:4px;">
      <label style="font-size:12px;color:#777;">To</label>
      <input type="date" name="chart_to" value="<?= h($chartTo) ?>" style="width:auto;margin-bottom:0;">
    </div>
    <button class="btn" type="submit" style="margin-top:20px;">Filter</button>
  </form>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px;margin-bottom:20px;">
  <div class="card" style="margin-bottom:0;">
    <h3 style="font-size:14px;margin:0 0 10px;">Your completion trend</h3>
    <div style="position:relative;width:100%;height:200px;">
      <canvas id="myTrendChart" role="img" aria-label="Line chart of your tasks completed per day in the selected range"></canvas>
    </div>
  </div>
  <div class="card" style="margin-bottom:0;">
    <h3 style="font-size:14px;margin:0 0 10px;">Your on-time rate</h3>
    <div style="position:relative;width:100%;height:200px;">
      <canvas id="myOnTimeChart" role="img" aria-label="Gauge showing the percentage of your tasks completed on or before the deadline"></canvas>
    </div>
  </div>
  <div class="card" style="margin-bottom:0;">
    <h3 style="font-size:14px;margin:0 0 10px;">Your status breakdown</h3>
    <div style="position:relative;width:100%;height:200px;">
      <canvas id="myStatusChart" role="img" aria-label="Donut chart of your pending, processing and complete tasks due in the range"></canvas>
    </div>
  </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.js" defer></script>
<script defer>
document.addEventListener('DOMContentLoaded', function () {
  new Chart(document.getElementById('myTrendChart'), {
    type: 'line',
    data: {
      labels: <?= json_encode($myTrendLabels) ?>,
      datasets: [{ data: <?= json_encode($myTrendData) ?>, borderColor: '#257de0', backgroundColor: 'rgba(37,125,224,0.1)', fill: true, tension: 0.3, pointRadius: 0, borderWidth: 2 }]
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } },
      scales: { x: { ticks: { maxTicksLimit: 8 }, grid: { display: false } }, y: { beginAtZero: true, ticks: { stepSize: 1 } } } }
  });

  new Chart(document.getElementById('myOnTimeChart'), {
    type: 'doughnut',
    data: {
      labels: ['On time', 'Rest'],
      datasets: [{ data: [<?= (int)$myOnTimePct ?>, <?= 100 - (int)$myOnTimePct ?>], backgroundColor: ['#00b894', '#e7e7e7'] }]
    },
    options: {
      responsive: true, maintainAspectRatio: false, cutout: '75%',
      plugins: { legend: { display: false }, tooltip: { enabled: false } }
    },
    plugins: [{
      id: 'centerText',
      afterDraw(chart) {
        const ctx = chart.ctx;
        const { x, y } = chart.getDatasetMeta(0).data[0];
        ctx.save();
        ctx.font = '500 20px sans-serif';
        ctx.fillStyle = '#1a1a1a';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText('<?= (int)$myOnTimePct ?>%', x, y);
        ctx.restore();
      }
    }]
  });

  new Chart(document.getElementById('myStatusChart'), {
    type: 'doughnut',
    data: {
      labels: ['Pending', 'Processing', 'Complete'],
      datasets: [{ data: <?= json_encode(array_values($myRangeStatusCounts)) ?>, backgroundColor: ['#f2a600', '#257de0', '#00b894'] }]
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom', labels: { boxWidth: 10, font: { size: 11 } } } } }
  });
});
</script>

<?php if (is_founder_or_hr($u)): ?>
<div class="stat-row">
  <div class="stat-box"><strong><?= $memberCount ?></strong><small>Active team members</small></div>
  <div class="stat-box"><strong><?= $statusCounts['Pending'] ?></strong><small>Pending company-wide</small></div>
  <div class="stat-box"><strong><?= $statusCounts['Processing'] ?></strong><small>Processing company-wide</small></div>
  <div class="stat-box"><strong><?= $statusCounts['Complete'] ?></strong><small>Complete company-wide</small></div>
</div>

<div class="card">
  <h3>Company-wide analytics</h3>
  <p style="font-size:13px;color:#777;margin-top:-6px;">Using the same date range selected above.</p>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px;">
  <div class="card" style="margin-bottom:0;">
    <h3 style="font-size:14px;margin:0 0 10px;">Completion trend</h3>
    <div style="position:relative;width:100%;height:220px;">
      <canvas id="trendChart" role="img" aria-label="Line chart of tasks completed per day in the selected range"></canvas>
    </div>
  </div>
  <div class="card" style="margin-bottom:0;">
    <h3 style="font-size:14px;margin:0 0 10px;">Workload by person (due in range)</h3>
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
    <h3 style="font-size:14px;margin:0 0 10px;">Status breakdown (due in range)</h3>
    <div style="position:relative;width:100%;height:220px;">
      <canvas id="statusChart" role="img" aria-label="Donut chart of pending, processing and complete tasks due in the range"></canvas>
    </div>
  </div>
</div>

<script defer>
document.addEventListener('DOMContentLoaded', function () {
  new Chart(document.getElementById('trendChart'), {
    type: 'line',
    data: {
      labels: <?= json_encode($trendLabels) ?>,
      datasets: [{ data: <?= json_encode($trendData) ?>, borderColor: '#257de0', backgroundColor: 'rgba(37,125,224,0.1)', fill: true, tension: 0.3, pointRadius: 0, borderWidth: 2 }]
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } },
      scales: { x: { ticks: { maxTicksLimit: 8 }, grid: { display: false } }, y: { beginAtZero: true, ticks: { stepSize: 1 } } } }
  });

  new Chart(document.getElementById('workloadChart'), {
    type: 'bar',
    data: {
      labels: <?= json_encode(array_keys($workload)) ?>,
      datasets: [
        { label: 'Active', data: <?= json_encode(array_column($workload, 'Pending')) ?>, backgroundColor: '#f2a600' },
        { label: 'Processing', data: <?= json_encode(array_column($workload, 'Processing')) ?>, backgroundColor: '#257de0' },
        { label: 'Complete', data: <?= json_encode(array_column($workload, 'Complete')) ?>, backgroundColor: '#00b894' }
      ]
    },
    options: { responsive: true, maintainAspectRatio: false,
      scales: { x: { stacked: true }, y: { stacked: true, beginAtZero: true, ticks: { stepSize: 1 } } },
      plugins: { legend: { position: 'bottom', labels: { boxWidth: 10, font: { size: 11 } } } } }
  });

  new Chart(document.getElementById('onTimeChart'), {
    type: 'bar',
    data: {
      labels: <?= json_encode(array_column($onTimeRows, 'name')) ?>,
      datasets: [{ data: <?= json_encode(array_map(fn($r) => $r['total'] > 0 ? round($r['on_time'] / $r['total'] * 100) : 0, $onTimeRows)) ?>, backgroundColor: '#f47230' }]
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false },
      tooltip: { callbacks: { label: (ctx) => ctx.parsed.y + '% on time' } } },
      scales: { y: { beginAtZero: true, max: 100, ticks: { callback: (v) => v + '%' } } } }
  });

  new Chart(document.getElementById('statusChart'), {
    type: 'doughnut',
    data: {
      labels: ['Pending', 'Processing', 'Complete'],
      datasets: [{ data: <?= json_encode(array_values($rangeStatusCounts)) ?>, backgroundColor: ['#f2a600', '#257de0', '#00b894'] }]
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom', labels: { boxWidth: 10, font: { size: 11 } } } } }
  });
});
</script>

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
