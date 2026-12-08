<?php
$page_title = 'Attendance';
$active = 'attendance';
require_once __DIR__ . '/includes/layout_top.php';

$u = current_user();
ensure_attendance_table();

$today = date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['clock_action'])) {
    $action = $_POST['clock_action'];

    if ($action === 'clock_in') {
        $mode = ($_POST['mode'] ?? 'office') === 'remote' ? 'remote' : 'office';
        $check = $pdo->prepare('SELECT id, clock_out FROM attendance WHERE user_id = ? AND date = ?');
        $check->execute([$u['id'], $today]);
        $row = $check->fetch();
        // Only clock in if there's no row yet for today, or today's row has
        // no clock_in recorded (defensive — normally this branch won't be
        // reachable from the UI once clocked in).
        if (!$row) {
            $stmt = $pdo->prepare('INSERT INTO attendance (user_id, date, clock_in, mode) VALUES (?,?,NOW(),?)');
            $stmt->execute([$u['id'], $today, $mode]);
        }
    } elseif ($action === 'clock_out') {
        $stmt = $pdo->prepare('UPDATE attendance SET clock_out = NOW() WHERE user_id = ? AND date = ? AND clock_in IS NOT NULL AND clock_out IS NULL');
        $stmt->execute([$u['id'], $today]);
    }

    header('Location: /attendance.php');
    exit;
}

// Today's row for the current user.
$todayStmt = $pdo->prepare('SELECT * FROM attendance WHERE user_id = ? AND date = ?');
$todayStmt->execute([$u['id'], $today]);
$todayRow = $todayStmt->fetch();

$isClockedIn = $todayRow && $todayRow['clock_in'] && !$todayRow['clock_out'];
$isDoneForToday = $todayRow && $todayRow['clock_in'] && $todayRow['clock_out'];

function format_hours($seconds) {
    $h = floor($seconds / 3600);
    $m = floor(($seconds % 3600) / 60);
    return $h . 'h ' . $m . 'm';
}

// Stat boxes: hours today + days present this month.
$hoursTodaySeconds = 0;
if ($todayRow && $todayRow['clock_in']) {
    $end = $todayRow['clock_out'] ? strtotime($todayRow['clock_out']) : time();
    $hoursTodaySeconds = max(0, $end - strtotime($todayRow['clock_in']));
}

$monthStmt = $pdo->prepare("SELECT COUNT(*) FROM attendance WHERE user_id = ? AND clock_in IS NOT NULL AND DATE_FORMAT(date, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')");
$monthStmt->execute([$u['id']]);
$daysPresentThisMonth = (int) $monthStmt->fetchColumn();

// Personal history: last 30 days, newest first.
$historyStmt = $pdo->prepare('SELECT * FROM attendance WHERE user_id = ? ORDER BY date DESC LIMIT 30');
$historyStmt->execute([$u['id']]);
$history = $historyStmt->fetchAll();

// Admin/manager team view: today's attendance, scoped by department for
// managers (own department), company-wide for admins.
$isAdmin = is_founder_or_hr($u);
$isLead = is_lead($u);
$teamRows = [];
if ($isAdmin || $isLead) {
    $sql = "SELECT usr.id AS user_id, usr.name, usr.designation, d.name AS department_name,
        a.clock_in, a.clock_out, a.mode
      FROM users usr
      LEFT JOIN departments d ON d.id = usr.department_id
      LEFT JOIN attendance a ON a.user_id = usr.id AND a.date = ?
      WHERE usr.active = 1";
    $params = [$today];
    if (!$isAdmin && $isLead) {
        $sql .= ' AND usr.department_id = ?';
        $params[] = $u['department_id'];
    }
    $sql .= ' ORDER BY usr.name';
    $teamStmt = $pdo->prepare($sql);
    $teamStmt->execute($params);
    $teamRows = $teamStmt->fetchAll();
}
?>

<div class="card">
  <h3 style="margin-top:0;">Clock In / Out</h3>
  <?php if ($isClockedIn): ?>
    <p>Clocked in since <strong><?= h(date('h:i A', strtotime($todayRow['clock_in']))) ?></strong>
      (<?= h(ucfirst($todayRow['mode'])) ?>)</p>
    <form method="post">
      <input type="hidden" name="clock_action" value="clock_out">
      <button class="btn attendance-clockout-btn" type="submit">Clock Out</button>
    </form>
  <?php elseif ($isDoneForToday): ?>
    <p>Clocked in at <strong><?= h(date('h:i A', strtotime($todayRow['clock_in']))) ?></strong>
      and clocked out at <strong><?= h(date('h:i A', strtotime($todayRow['clock_out']))) ?></strong>
      (<?= h(ucfirst($todayRow['mode'])) ?>) — <?= h(format_hours(strtotime($todayRow['clock_out']) - strtotime($todayRow['clock_in']))) ?> worked today.</p>
  <?php else: ?>
    <p>Not clocked in today.</p>
    <form method="post">
      <input type="hidden" name="clock_action" value="clock_in">
      <div class="form-row" style="align-items:flex-end;">
        <div style="flex:none;">
          <label>Mode</label>
          <label style="display:inline;font-weight:normal;"><input type="radio" name="mode" value="office" checked> Office</label>
          &nbsp;&nbsp;
          <label style="display:inline;font-weight:normal;"><input type="radio" name="mode" value="remote"> Remote</label>
        </div>
      </div>
      <button class="btn attendance-clockin-btn" type="submit">Clock In</button>
    </form>
  <?php endif; ?>
</div>

<div class="stat-row">
  <div class="stat-box"><strong><?= h(format_hours($hoursTodaySeconds)) ?></strong><small>Hours today</small></div>
  <div class="stat-box"><strong><?= $daysPresentThisMonth ?></strong><small>Days present this month</small></div>
</div>

<?php if ($isAdmin || $isLead): ?>
<div class="card">
  <h3 style="margin-top:0;"><?= $isAdmin ? 'Team Attendance — Today (All)' : 'Team Attendance — Today (Department)' ?></h3>
  <table>
    <tr><th>Name</th><th>Designation</th><th>Department</th><th>Status</th><th>Clock In</th><th>Clock Out</th><th>Mode</th></tr>
    <?php if (!$teamRows): ?>
      <tr><td colspan="7">No team members found.</td></tr>
    <?php endif; ?>
    <?php foreach ($teamRows as $r): ?>
      <?php
        if ($r['clock_in'] && $r['clock_out']) { $statusLabel = 'Clocked out'; $statusClass = 'done'; }
        elseif ($r['clock_in']) { $statusLabel = 'Clocked in'; $statusClass = 'approved'; }
        else { $statusLabel = 'Not clocked in'; $statusClass = 'todo'; }
      ?>
      <tr>
        <td><?= h($r['name']) ?></td>
        <td><?= h($r['designation'] ?: '—') ?></td>
        <td><?= h($r['department_name'] ?: '—') ?></td>
        <td><span class="badge badge-<?= h($statusClass) ?>"><?= h($statusLabel) ?></span></td>
        <td><?= $r['clock_in'] ? h(date('h:i A', strtotime($r['clock_in']))) : '—' ?></td>
        <td><?= $r['clock_out'] ? h(date('h:i A', strtotime($r['clock_out']))) : '—' ?></td>
        <td><?= $r['mode'] ? h(ucfirst($r['mode'])) : '—' ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>
<?php endif; ?>

<div class="card">
  <h3 style="margin-top:0;">My Attendance History (Last 30 Days)</h3>
  <table>
    <tr><th>Date</th><th>Clock In</th><th>Clock Out</th><th>Hours</th><th>Mode</th></tr>
    <?php if (!$history): ?>
      <tr><td colspan="5">No attendance recorded yet.</td></tr>
    <?php endif; ?>
    <?php foreach ($history as $r): ?>
      <tr>
        <td><?= h(date('d M Y', strtotime($r['date']))) ?></td>
        <td><?= $r['clock_in'] ? h(date('h:i A', strtotime($r['clock_in']))) : '—' ?></td>
        <td><?= $r['clock_out'] ? h(date('h:i A', strtotime($r['clock_out']))) : '—' ?></td>
        <td><?= ($r['clock_in'] && $r['clock_out']) ? h(format_hours(strtotime($r['clock_out']) - strtotime($r['clock_in']))) : '—' ?></td>
        <td><?= h(ucfirst($r['mode'])) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
