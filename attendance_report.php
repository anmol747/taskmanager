<?php
$page_title = 'Attendance Report';
$active = 'attendance_report';
require_once __DIR__ . '/includes/auth.php';
require_permission('attendance_report');
require_once __DIR__ . '/includes/layout_top.php';

$u = current_user();
ensure_leave_requests_table();

$leaveTypeLabels = ['leave' => 'Leave', 'wfh' => 'WFH', 'sick' => 'Sick Leave', 'emergency' => 'Emergency Leave'];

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

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
