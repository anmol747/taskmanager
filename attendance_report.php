<?php
$page_title = 'Attendance Report';
$active = 'attendance_report';
require_once __DIR__ . '/includes/auth.php';
require_permission('attendance_report');
require_once __DIR__ . '/includes/layout_top.php';

$u = current_user();
ensure_leave_requests_table();
ensure_leave_type_limits_table();

$leaveTypeLabels = ['leave' => 'Leave', 'wfh' => 'WFH', 'sick' => 'Sick Leave', 'emergency' => 'Emergency Leave'];
$leaveTypeLimits = get_leave_type_limits(); // cl/sl/pl/wfh => full_name, annual_limit

// --- Year picker for the Leave Balance section below (separate from the
// month picker above - annual limits are a calendar-year concept) ---
$balanceYear = (int) ($_GET['balance_year'] ?? date('Y'));
if ($balanceYear < 2000 || $balanceYear > 2100) $balanceYear = (int) date('Y');

// --- Month picker (defaults to current month) - same pattern as attendance.php's calendar ---
$monthParam = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
    $monthParam = date('Y-m');
}
$repYear = (int) substr($monthParam, 0, 4);
$repMonth = (int) substr($monthParam, 5, 2);
$daysInRepMonth = (int) date('t', mktime(0, 0, 0, $repMonth, 1, $repYear));
$monthStart = sprintf('%04d-%02d-01', $repYear, $repMonth);
$monthEnd = sprintf('%04d-%02d-%02d', $repYear, $repMonth, $daysInRepMonth);
$monthLabel = date('F Y', strtotime($monthStart));
$prevMonthParam = date('Y-m', strtotime($monthStart . ' -1 month'));
$nextMonthParam = date('Y-m', strtotime($monthStart . ' +1 month'));

// --- Role-based scoping: same visibility rule as Reports / Attendance ---
$visibleUserIds = reports_visible_user_ids($pdo, $u);
if (!$visibleUserIds) {
    $visibleUserIds = [0];
}
$placeholders = implode(',', array_fill(0, count($visibleUserIds), '?'));

// Days of each approved request that fall inside this month, per user/type.
// A request spanning outside the month is clipped to the month's bounds
// before counting, so a leave that started last month and ends this month
// only counts the days that are actually in this month.
$sql = "SELECT user_id, type,
        SUM(DATEDIFF(
            LEAST(end_date, ?),
            GREATEST(start_date, ?)
        ) + 1) AS days
    FROM leave_requests
    WHERE status = 'approved'
      AND start_date <= ? AND end_date >= ?
      AND user_id IN ($placeholders)
    GROUP BY user_id, type";
$stmt = $pdo->prepare($sql);
$stmt->execute(array_merge([$monthEnd, $monthStart, $monthEnd, $monthStart], $visibleUserIds));

// counts[user_id][type] = days
$counts = [];
foreach ($stmt->fetchAll() as $r) {
    $counts[(int) $r['user_id']][$r['type']] = (int) $r['days'];
}

// --- One row per visible, active user ---
$usersSql = "SELECT u.id, u.name, d.name AS department_name
    FROM users u LEFT JOIN departments d ON d.id = u.department_id
    WHERE u.active = 1 AND u.id IN ($placeholders)
    ORDER BY u.name";
$usersStmt = $pdo->prepare($usersSql);
$usersStmt->execute($visibleUserIds);
$reportUsers = $usersStmt->fetchAll();

$rows = [];
$totals = ['leave' => 0, 'wfh' => 0, 'sick' => 0, 'emergency' => 0];
foreach ($reportUsers as $ru) {
    $c = $counts[(int) $ru['id']] ?? [];
    $row = [
        'name' => $ru['name'],
        'department_name' => $ru['department_name'],
        'leave' => $c['leave'] ?? 0,
        'wfh' => $c['wfh'] ?? 0,
        'sick' => $c['sick'] ?? 0,
        'emergency' => $c['emergency'] ?? 0,
    ];
    $row['total'] = $row['leave'] + $row['wfh'] + $row['sick'] + $row['emergency'];
    foreach (['leave', 'wfh', 'sick', 'emergency'] as $t) {
        $totals[$t] += $row[$t];
    }
    $rows[] = $row;
}
$grandTotal = array_sum($totals);

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="attendance_report_' . $monthParam . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Name', 'Department', 'Leave', 'WFH', 'Sick Leave', 'Emergency Leave', 'Total']);
    foreach ($rows as $r) {
        fputcsv($out, [$r['name'], $r['department_name'] ?: '—', $r['leave'], $r['wfh'], $r['sick'], $r['emergency'], $r['total']]);
    }
    fputcsv($out, ['Total', '', $totals['leave'], $totals['wfh'], $totals['sick'], $totals['emergency'], $grandTotal]);
    fclose($out);
    exit;
}

$exportUrl = '?month=' . urlencode($monthParam) . '&export=csv';

// --- Yearly CL/SL/PL/WFH balance: who's used how much of their annual
// entitlement, for the same people this report already shows. Counts
// approved + pending days (so a request awaiting a decision already shows
// up against the limit, the same way Leave / WFH's own balance box does). ---
$balanceYearStart = $balanceYear . '-01-01';
$balanceYearEnd = $balanceYear . '-12-31';
$limitedTypes = array_keys($leaveTypeLimits); // cl, sl, pl, wfh
$balanceSql = "SELECT user_id, type,
        SUM(DATEDIFF(LEAST(end_date, ?), GREATEST(start_date, ?)) + 1) AS days
    FROM leave_requests
    WHERE status IN ('approved','pending')
      AND type IN (" . implode(',', array_fill(0, count($limitedTypes), '?')) . ")
      AND start_date <= ? AND end_date >= ?
      AND user_id IN ($placeholders)
    GROUP BY user_id, type";
$balanceStmt = $pdo->prepare($balanceSql);
$balanceStmt->execute(array_merge([$balanceYearEnd, $balanceYearStart], $limitedTypes, [$balanceYearEnd, $balanceYearStart], $visibleUserIds));
$balanceCounts = [];
foreach ($balanceStmt->fetchAll() as $r) {
    $balanceCounts[(int) $r['user_id']][$r['type']] = (int) $r['days'];
}
$balanceRows = [];
foreach ($reportUsers as $ru) {
    $c = $balanceCounts[(int) $ru['id']] ?? [];
    $row = ['name' => $ru['name'], 'department_name' => $ru['department_name'], 'types' => []];
    foreach ($limitedTypes as $t) {
        $used = $c[$t] ?? 0;
        $limit = $leaveTypeLimits[$t]['annual_limit'];
        // CL carries forward one year of unused days; SL, PL and WFH don't.
        $carry = $t === 'cl' ? leave_cl_carry_forward($pdo, (int) $ru['id'], $balanceYear) : 0;
        $effLimit = $limit + $carry;
        $row['types'][$t] = ['used' => $used, 'limit' => $limit, 'carry' => $carry, 'effective_limit' => $effLimit, 'over' => $used > $effLimit];
    }
    $balanceRows[] = $row;
}
$balancePrevYear = $balanceYear - 1;
$balanceNextYear = $balanceYear + 1;
?>

<div class="sage-wrap" style="margin-bottom:20px;">
  <div class="chip-row" style="justify-content:space-between;align-items:center;flex-wrap:wrap;">
    <div class="pill-toggle">
      <a href="?month=<?= h($prevMonthParam) ?>">&laquo; Prev</a>
      <span style="padding:5px 12px;font-size:13px;font-weight:bold;color:var(--ink);"><?= h($monthLabel) ?></span>
      <a href="?month=<?= h($nextMonthParam) ?>">Next &raquo;</a>
    </div>
    <a class="btn reports-export-btn" href="<?= h($exportUrl) ?>">Export CSV</a>
  </div>
</div>

<div class="icon-stat-row">
  <div class="icon-stat"><span class="icon-box"><?= icon('sun') ?></span><div><small>Leave days</small><strong><?= $totals['leave'] ?></strong></div></div>
  <div class="icon-stat"><span class="icon-box"><?= icon('home') ?></span><div><small>WFH days</small><strong><?= $totals['wfh'] ?></strong></div></div>
  <div class="icon-stat"><span class="icon-box"><?= icon('medical') ?></span><div><small>Sick leave days</small><strong><?= $totals['sick'] ?></strong></div></div>
  <div class="icon-stat"><span class="icon-box"><?= icon('warning') ?></span><div><small>Emergency leave days</small><strong><?= $totals['emergency'] ?></strong></div></div>
</div>

<div class="card">
  <h3 style="margin-top:0;">Attendance Report — <?= h($monthLabel) ?></h3>
  <p style="color:var(--charcoal);font-size:13px;margin-top:-6px;">Approved leave/WFH days this month, per person. Pending and declined requests aren't counted.</p>
  <table>
    <thead>
      <tr>
        <th>Name</th>
        <th>Department</th>
        <th>Leave</th>
        <th>WFH</th>
        <th>Sick Leave</th>
        <th>Emergency Leave</th>
        <th>Total</th>
      </tr>
    </thead>
    <tbody>
      <?php if (!$rows): ?>
        <tr><td colspan="7" style="text-align:center;color:var(--charcoal);">No team members to show.</td></tr>
      <?php endif; ?>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td><?= h($r['name']) ?></td>
          <td><?= h($r['department_name'] ?: '—') ?></td>
          <td><?= $r['leave'] ?: '—' ?></td>
          <td><?= $r['wfh'] ?: '—' ?></td>
          <td><?= $r['sick'] ?: '—' ?></td>
          <td><?= $r['emergency'] ?: '—' ?></td>
          <td><strong><?= $r['total'] ?: '—' ?></strong></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
    <?php if ($rows): ?>
    <tfoot>
      <tr style="font-weight:bold;">
        <td>Total</td>
        <td></td>
        <td><?= $totals['leave'] ?></td>
        <td><?= $totals['wfh'] ?></td>
        <td><?= $totals['sick'] ?></td>
        <td><?= $totals['emergency'] ?></td>
        <td><?= $grandTotal ?></td>
      </tr>
    </tfoot>
    <?php endif; ?>
  </table>
</div>

<div class="sage-wrap" style="margin-bottom:20px;">
  <div class="chip-row" style="justify-content:space-between;align-items:center;flex-wrap:wrap;">
    <div class="pill-toggle">
      <a href="?month=<?= h($monthParam) ?>&balance_year=<?= $balancePrevYear ?>">&laquo; <?= $balancePrevYear ?></a>
      <span style="padding:5px 12px;font-size:13px;font-weight:bold;color:var(--ink);"><?= $balanceYear ?> Leave Balance</span>
      <a href="?month=<?= h($monthParam) ?>&balance_year=<?= $balanceNextYear ?>"><?= $balanceNextYear ?> &raquo;</a>
    </div>
  </div>
</div>

<div class="card">
  <h3 style="margin-top:0;">CL / SL / PL / WFH Balance — <?= $balanceYear ?></h3>
  <p style="color:var(--charcoal);font-size:13px;margin-top:-6px;">
    Days used this calendar year against each person's annual limit (includes pending requests). Rows highlighted where a limit has been exceeded. Limits are set on the Leave / WFH page.
  </p>
  <table>
    <thead>
      <tr>
        <th>Name</th>
        <th>Department</th>
        <?php foreach ($limitedTypes as $t): ?>
          <th><?= h(strtoupper($t)) ?> (<?= (int) $leaveTypeLimits[$t]['annual_limit'] ?>/yr)</th>
        <?php endforeach; ?>
      </tr>
    </thead>
    <tbody>
      <?php if (!$balanceRows): ?>
        <tr><td colspan="<?= 2 + count($limitedTypes) ?>" style="text-align:center;color:var(--charcoal);">No team members to show.</td></tr>
      <?php endif; ?>
      <?php foreach ($balanceRows as $r): ?>
        <tr>
          <td><?= h($r['name']) ?></td>
          <td><?= h($r['department_name'] ?: '—') ?></td>
          <?php foreach ($limitedTypes as $t): $b = $r['types'][$t]; ?>
            <td<?= $b['over'] ? ' style="background:#F8D7DA;color:#7A1F27;font-weight:bold;"' : '' ?>><?= $b['used'] ?: '—' ?><?= $b['carry'] > 0 ? ' <small style="color:#777;">(of ' . (int) $b['effective_limit'] . ', +' . (int) $b['carry'] . ' carried)</small>' : '' ?></td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
