<?php
$page_title = 'Time Tracking';
$active = 'time_tracking';
require_once __DIR__ . '/includes/auth.php';
require_permission('time_tracking');
ensure_task_time_columns();

$u = current_user();
$isAdmin = is_founder_or_hr($u);
$isLead = is_lead($u);

require_once __DIR__ . '/includes/layout_top.php';

function tt_format_hours($seconds) {
    $seconds = max(0, (int) $seconds);
    $h = floor($seconds / 3600);
    $m = floor(($seconds % 3600) / 60);
    return $h . 'h ' . $m . 'm';
}

// Time is now tracked automatically from task status (see
// apply_task_status_timer() in includes/auth.php): a task's clock starts
// the moment it enters "Processing" and stops the moment it leaves, with
// the elapsed time split into worked_seconds (before the task's due date)
// and overdue_seconds (after it). A task that's still Processing right now
// has time sitting un-banked in processing_since - that counts too, so it's
// added in live below rather than waiting for the status to change.
function tt_live_split($row, $now) {
    $worked = 0;
    $overdue = 0;
    if ($row['processing_since']) {
        $start = strtotime($row['processing_since']);
        $due = $row['due_date'] ? strtotime($row['due_date']) : null;
        if ($due === null || $due >= $now) {
            $worked = max(0, $now - $start);
        } elseif ($due <= $start) {
            $overdue = max(0, $now - $start);
        } else {
            $worked = max(0, $due - $start);
            $overdue = max(0, $now - $due);
        }
    }
    return [$worked, $overdue];
}

$now = time();

// My own tasks (anything ever assigned to me that has accrued or is
// accruing time).
$stmt = $pdo->prepare("SELECT t.id, t.title, t.status, t.due_date, t.processing_since, t.worked_seconds, t.overdue_seconds,
        p.name AS project_name
    FROM tasks t
    LEFT JOIN projects p ON p.id = t.project_id
    WHERE t.assignee_id = ? AND (t.worked_seconds > 0 OR t.overdue_seconds > 0 OR t.processing_since IS NOT NULL)
    ORDER BY (t.processing_since IS NOT NULL) DESC, (t.worked_seconds + t.overdue_seconds) DESC");
$stmt->execute([$u['id']]);
$myTaskRows = $stmt->fetchAll();

$myWorked = 0;
$myOverdue = 0;
$myLive = 0;
foreach ($myTaskRows as &$row) {
    list($liveWorked, $liveOverdue) = tt_live_split($row, $now);
    $row['live_worked'] = $liveWorked;
    $row['live_overdue'] = $liveOverdue;
    $myWorked += (int) $row['worked_seconds'] + $liveWorked;
    $myOverdue += (int) $row['overdue_seconds'] + $liveOverdue;
    if ($row['processing_since']) $myLive += $liveWorked + $liveOverdue;
}
unset($row);

// Hours punched in today (from the attendance switch / popup).
$todayStmt = $pdo->prepare('SELECT clock_in, clock_out FROM attendance WHERE user_id = ? AND date = CURDATE()');
$todayStmt->execute([$u['id']]);
$punchedSecondsToday = 0;
foreach ($todayStmt->fetchAll() as $s) {
    $end = $s['clock_out'] ? strtotime($s['clock_out']) : $now;
    $punchedSecondsToday += max(0, $end - strtotime($s['clock_in']));
}

// Day-by-day / month report: open to everyone, same pattern as the
// Attendance Calendar - pick any teammate (defaulting to yourself) and
// browse any month, backed by the task_time_log ledger that
// log_task_time_by_day() writes to whenever a task leaves "Processing".
ensure_task_time_log_table();

$viewableUsers = $pdo->query('SELECT id, name FROM users WHERE active = 1 ORDER BY name')->fetchAll();
$viewableUserIds = array_column($viewableUsers, 'id');
$viewUserId = isset($_GET['view_user']) ? (int) $_GET['view_user'] : $u['id'];
if (!in_array($viewUserId, $viewableUserIds, true)) {
    $viewUserId = $viewableUserIds[0] ?? $u['id'];
}
$viewUserName = null;
foreach ($viewableUsers as $vUser) {
    if ((int) $vUser['id'] === (int) $viewUserId) { $viewUserName = $vUser['name']; break; }
}

$monthParam = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
    $monthParam = date('Y-m');
}
$reportYear = (int) substr($monthParam, 0, 4);
$reportMonth = (int) substr($monthParam, 5, 2);
$daysInReportMonth = (int) date('t', mktime(0, 0, 0, $reportMonth, 1, $reportYear));
$reportMonthStart = sprintf('%04d-%02d-01', $reportYear, $reportMonth);
$reportMonthEnd = sprintf('%04d-%02d-%02d', $reportYear, $reportMonth, $daysInReportMonth);
$prevMonthParam = date('Y-m', strtotime($reportMonthStart . ' -1 month'));
$nextMonthParam = date('Y-m', strtotime($reportMonthStart . ' +1 month'));

$dailyStmt = $pdo->prepare('SELECT log_date, SUM(worked_seconds) AS worked_seconds, SUM(overdue_seconds) AS overdue_seconds
    FROM task_time_log WHERE user_id = ? AND log_date BETWEEN ? AND ? GROUP BY log_date ORDER BY log_date');
$dailyStmt->execute([$viewUserId, $reportMonthStart, $reportMonthEnd]);
$dailyByDate = [];
foreach ($dailyStmt->fetchAll() as $d) {
    $dailyByDate[$d['log_date']] = ['worked_seconds' => (int) $d['worked_seconds'], 'overdue_seconds' => (int) $d['overdue_seconds']];
}

// Fold in whatever's still mid-flight (a task the viewed user hasn't moved
// off "Processing" yet) onto today, so today's row isn't stuck at zero
// until the next status change banks it.
if ($reportMonthStart <= date('Y-m-d') && date('Y-m-d') <= $reportMonthEnd) {
    $liveStmt = $pdo->prepare('SELECT due_date, processing_since FROM tasks WHERE assignee_id = ? AND processing_since IS NOT NULL');
    $liveStmt->execute([$viewUserId]);
    foreach ($liveStmt->fetchAll() as $lt) {
        list($lw, $lo) = tt_live_split($lt, $now);
        $today = date('Y-m-d');
        if (!isset($dailyByDate[$today])) $dailyByDate[$today] = ['worked_seconds' => 0, 'overdue_seconds' => 0];
        $dailyByDate[$today]['worked_seconds'] += $lw;
        $dailyByDate[$today]['overdue_seconds'] += $lo;
    }
}
ksort($dailyByDate);
$monthWorkedTotal = array_sum(array_column($dailyByDate, 'worked_seconds'));
$monthOverdueTotal = array_sum(array_column($dailyByDate, 'overdue_seconds'));

// Team summary for Founder/Hr/Team Lead: per-user worked vs overdue totals.
$teamRows = [];
if ($isAdmin || $isLead) {
    $sql = "SELECT usr.id, usr.name, usr.designation,
            COALESCE(SUM(t.worked_seconds),0) AS worked_seconds,
            COALESCE(SUM(t.overdue_seconds),0) AS overdue_seconds
        FROM users usr
        LEFT JOIN tasks t ON t.assignee_id = usr.id
        WHERE usr.active = 1";
    $params = [];
    if (!$isAdmin && $isLead) {
        $sql .= ' AND usr.department_id = ?';
        $params[] = $u['department_id'];
    }
    $sql .= ' GROUP BY usr.id, usr.name, usr.designation HAVING worked_seconds > 0 OR overdue_seconds > 0 ORDER BY (worked_seconds + overdue_seconds) DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $teamRows = $stmt->fetchAll();
}
?>

<div class="sage-wrap">

<div class="icon-stat-row">
  <div class="icon-stat"><span class="icon-box"><?= icon('check-circle') ?></span><div><small>Working hours (all time)</small><strong><?= h(tt_format_hours($myWorked)) ?></strong></div></div>
  <div class="icon-stat"><span class="icon-box"><?= icon('warning') ?></span><div><small>Overdue hours (all time)</small><strong><?= h(tt_format_hours($myOverdue)) ?></strong></div></div>
  <div class="icon-stat"><span class="icon-box"><?= icon('calendar') ?></span><div><small>Punched in today</small><strong><?= h(tt_format_hours($punchedSecondsToday)) ?></strong></div></div>
</div>

<div class="card">
  <h3 style="margin-top:0;">Where your time went</h3>
  <p style="color:#999;margin-top:-6px;">Tracked automatically: the clock runs while a task is "Processing" and splits at its due date.</p>
  <?php if ($myWorked === 0 && $myOverdue === 0): ?>
    <p>No time tracked yet. Move a task to "Processing" and its clock starts automatically.</p>
  <?php else: ?>
    <div style="max-width:320px;margin:0 auto;">
      <canvas id="myTimeChart" role="img" aria-label="Pie chart of working hours vs overdue hours"></canvas>
    </div>
  <?php endif; ?>
</div>

<div class="card">
  <h3 style="margin-top:0;">My Tasks - Time Breakdown</h3>
  <?php if (!$myTaskRows): ?>
    <p>Nothing tracked yet.</p>
  <?php else: ?>
    <table>
      <tr><th>Task</th><th>Project</th><th>Status</th><th>Working</th><th>Overdue</th></tr>
      <?php foreach ($myTaskRows as $r):
        $worked = (int) $r['worked_seconds'] + $r['live_worked'];
        $overdue = (int) $r['overdue_seconds'] + $r['live_overdue'];
      ?>
        <tr<?= $r['processing_since'] ? ' style="background:#FFF8EA;"' : '' ?>>
          <td><a href="/task_view.php?id=<?= (int) $r['id'] ?>"><?= h($r['title']) ?></a><?= $r['processing_since'] ? ' <span style="color:#C98A3A;font-size:11px;font-weight:bold;">LIVE</span>' : '' ?></td>
          <td><?= h($r['project_name'] ?? '—') ?></td>
          <td><?= h(status_label($r['status'])) ?></td>
          <td><?= h(tt_format_hours($worked)) ?></td>
          <td style="<?= $overdue > 0 ? 'color:#C9473F;font-weight:bold;' : '' ?>"><?= h(tt_format_hours($overdue)) ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>

<div class="card">
  <h3 style="margin:0 0 4px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
    <span>Time by Date<?= $viewUserId !== (int) $u['id'] ? ' - ' . h($viewUserName) : '' ?></span>
    <form method="get" style="margin:0;display:flex;gap:8px;align-items:center;">
      <select name="view_user" onchange="this.form.submit()" style="width:auto;font-size:13px;">
        <?php foreach ($viewableUsers as $vUser): ?>
          <option value="<?= (int) $vUser['id'] ?>" <?= (int) $vUser['id'] === (int) $viewUserId ? 'selected' : '' ?>><?= (int) $vUser['id'] === (int) $u['id'] ? 'Me' : h($vUser['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <input type="hidden" name="month" value="<?= h($monthParam) ?>">
    </form>
  </h3>
  <p style="margin:0 0 10px;">
    <a href="?month=<?= h($prevMonthParam) ?>&view_user=<?= (int) $viewUserId ?>">&laquo; Prev</a>
    &nbsp;<strong><?= h(date('F Y', strtotime($reportMonthStart))) ?></strong>&nbsp;
    <a href="?month=<?= h($nextMonthParam) ?>&view_user=<?= (int) $viewUserId ?>">Next &raquo;</a>
  </p>
  <?php if (!$dailyByDate): ?>
    <p>No time tracked for this month.</p>
  <?php else: ?>
    <table>
      <tr><th>Date</th><th>Working</th><th>Overdue</th></tr>
      <?php foreach ($dailyByDate as $date => $d): ?>
        <tr>
          <td><?= h(date('d M Y (D)', strtotime($date))) ?></td>
          <td><?= h(tt_format_hours($d['worked_seconds'])) ?></td>
          <td style="<?= $d['overdue_seconds'] > 0 ? 'color:#C9473F;font-weight:bold;' : '' ?>"><?= h(tt_format_hours($d['overdue_seconds'])) ?></td>
        </tr>
      <?php endforeach; ?>
      <tr class="reports-table-totals">
        <td>Month total</td>
        <td><?= h(tt_format_hours($monthWorkedTotal)) ?></td>
        <td><?= h(tt_format_hours($monthOverdueTotal)) ?></td>
      </tr>
    </table>
  <?php endif; ?>
</div>

<?php if ($isAdmin || $isLead): ?>
<div class="card">
  <h3 style="margin-top:0;"><?= $isAdmin ? 'Team Time Summary (All)' : 'Team Time Summary (Your Department)' ?></h3>
  <?php if (!$teamRows): ?>
    <p>No time tracked yet.</p>
  <?php else: ?>
    <table>
      <tr><th>User</th><th>Working</th><th>Overdue</th></tr>
      <?php foreach ($teamRows as $r): ?>
        <tr>
          <td><?= h($r['name']) ?><?= $r['designation'] ? ' (' . h($r['designation']) . ')' : '' ?></td>
          <td><?= h(tt_format_hours($r['worked_seconds'])) ?></td>
          <td style="<?= $r['overdue_seconds'] > 0 ? 'color:#C9473F;font-weight:bold;' : '' ?>"><?= h(tt_format_hours($r['overdue_seconds'])) ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>
<?php endif; ?>

</div>

<?php if ($myWorked > 0 || $myOverdue > 0): ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.js" defer></script>
<script defer>
document.addEventListener('DOMContentLoaded', function () {
  new Chart(document.getElementById('myTimeChart'), {
    type: 'pie',
    data: {
      labels: ['Working hours', 'Overdue hours'],
      datasets: [{
        data: [<?= (int) $myWorked ?>, <?= (int) $myOverdue ?>],
        backgroundColor: ['#3FA05C', '#C9473F']
      }]
    },
    options: {
      responsive: true, maintainAspectRatio: false,
      plugins: {
        legend: { position: 'bottom', labels: { boxWidth: 10, font: { size: 11 } } },
        tooltip: { callbacks: { label: function(ctx) {
          var total = ctx.dataset.data.reduce(function(a,b){ return a+b; }, 0);
          var pct = total > 0 ? Math.round(ctx.parsed / total * 100) : 0;
          var h = Math.floor(ctx.parsed / 3600), m = Math.floor((ctx.parsed % 3600) / 60);
          return ctx.label + ': ' + h + 'h ' + m + 'm (' + pct + '%)';
        } } }
      }
    }
  });
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
