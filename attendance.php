<?php
$page_title = 'Attendance';
$active = 'attendance';
// Auth + POST handling run before layout_top.php (which echoes the page
// shell) so any header('Location: ...') redirect below can still be sent.
require_once __DIR__ . '/includes/auth.php';
require_login();

$u = current_user();
ensure_attendance_table();
ensure_holidays_table();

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

require_once __DIR__ . '/includes/layout_top.php';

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

// Monthly calendar view: ?month=YYYY-MM, defaults to the current month.
$monthParam = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
    $monthParam = date('Y-m');
}
$calYear = (int) substr($monthParam, 0, 4);
$calMonth = (int) substr($monthParam, 5, 2);
$calTimestamp = mktime(0, 0, 0, $calMonth, 1, $calYear);
$calMonthLabel = date('F Y', $calTimestamp);
$daysInMonth = (int) date('t', $calTimestamp);
$firstWeekday = (int) date('N', $calTimestamp); // 1 (Mon) .. 7 (Sun)
$prevMonthTs = mktime(0, 0, 0, $calMonth - 1, 1, $calYear);
$nextMonthTs = mktime(0, 0, 0, $calMonth + 1, 1, $calYear);
$prevMonthParam = date('Y-m', $prevMonthTs);
$nextMonthParam = date('Y-m', $nextMonthTs);

$monthStart = sprintf('%04d-%02d-01', $calYear, $calMonth);
$monthEnd = sprintf('%04d-%02d-%02d', $calYear, $calMonth, $daysInMonth);

$calAttendanceStmt = $pdo->prepare('SELECT * FROM attendance WHERE user_id = ? AND date BETWEEN ? AND ?');
$calAttendanceStmt->execute([$u['id'], $monthStart, $monthEnd]);
$calAttendanceByDate = [];
foreach ($calAttendanceStmt->fetchAll() as $r) {
    $calAttendanceByDate[$r['date']] = $r;
}

$calHolidaysStmt = $pdo->prepare('SELECT * FROM holidays WHERE date BETWEEN ? AND ?');
$calHolidaysStmt->execute([$monthStart, $monthEnd]);
$calHolidaysByDate = [];
foreach ($calHolidaysStmt->fetchAll() as $r) {
    $calHolidaysByDate[$r['date']] = $r;
}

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

// Team Attendance Calendar (Founder/HR/Team Lead only): pick any teammate
// and browse their attendance for any past month, same calendar UI as the
// personal one below. Admins/HR see everyone active; a Team Lead only sees
// active users in their own department (same scoping as the team table).
$viewableUsers = [];
if ($isAdmin) {
    $viewableUsers = $pdo->query('SELECT id, name FROM users WHERE active = 1 ORDER BY name')->fetchAll();
} elseif ($isLead) {
    $vuStmt = $pdo->prepare('SELECT id, name FROM users WHERE active = 1 AND department_id = ? ORDER BY name');
    $vuStmt->execute([$u['department_id']]);
    $viewableUsers = $vuStmt->fetchAll();
}

$viewUserId = null;
$viewUserName = null;
$viewCalAttendanceByDate = [];
if ($isAdmin || $isLead) {
    $viewableUserIds = array_column($viewableUsers, 'id');
    $viewUserId = isset($_GET['view_user']) ? (int) $_GET['view_user'] : $u['id'];
    if (!in_array($viewUserId, $viewableUserIds, true)) {
        $viewUserId = $viewableUserIds[0] ?? $u['id'];
    }
    foreach ($viewableUsers as $vUser) {
        if ((int) $vUser['id'] === (int) $viewUserId) {
            $viewUserName = $vUser['name'];
            break;
        }
    }

    $viewCalAttendanceStmt = $pdo->prepare('SELECT * FROM attendance WHERE user_id = ? AND date BETWEEN ? AND ?');
    $viewCalAttendanceStmt->execute([$viewUserId, $monthStart, $monthEnd]);
    foreach ($viewCalAttendanceStmt->fetchAll() as $r) {
        $viewCalAttendanceByDate[$r['date']] = $r;
    }
}
// Status dot colors — same palette language as the Board and the Horalo
// reference attendance view (green/amber/blue/gray dots, not maroon badges).
function attendance_status_dot($clockIn, $clockOut) {
    if ($clockIn && $clockOut) return ['Clocked out', '#999'];
    if ($clockIn) return ['Clocked in', '#3FA05C'];
    return ['Not clocked in', '#C9473F'];
}
?>

<div class="card" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:16px;">
  <div>
    <h3 style="margin:0 0 4px;">Your day</h3>
    <?php if ($isClockedIn): ?>
      <p style="margin:0;color:var(--charcoal);">Clocked in since <strong><?= h(date('h:i A', strtotime($todayRow['clock_in']))) ?></strong> &middot; <?= h(ucfirst($todayRow['mode'])) ?></p>
    <?php elseif ($isDoneForToday): ?>
      <p style="margin:0;color:var(--charcoal);"><?= h(date('h:i A', strtotime($todayRow['clock_in']))) ?> &ndash; <?= h(date('h:i A', strtotime($todayRow['clock_out']))) ?> &middot; <?= h(ucfirst($todayRow['mode'])) ?> &middot; <?= h(format_hours(strtotime($todayRow['clock_out']) - strtotime($todayRow['clock_in']))) ?> worked</p>
    <?php else: ?>
      <p style="margin:0;color:var(--charcoal);">Not clocked in today.</p>
    <?php endif; ?>
  </div>
  <?php if ($isClockedIn): ?>
    <form method="post" style="margin:0;">
      <input type="hidden" name="clock_action" value="clock_out">
      <button class="btn attendance-clockout-btn" type="submit">Clock out</button>
    </form>
  <?php elseif (!$isDoneForToday): ?>
    <form method="post" style="margin:0;display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
      <input type="hidden" name="clock_action" value="clock_in">
      <span class="pill-toggle">
        <label style="padding:5px 12px;font-size:13px;cursor:pointer;"><input type="radio" name="mode" value="office" checked style="width:auto;margin-right:5px;">Office</label>
        <label style="padding:5px 12px;font-size:13px;cursor:pointer;"><input type="radio" name="mode" value="remote" style="width:auto;margin-right:5px;">Remote</label>
      </span>
      <button class="btn attendance-clockin-btn" type="submit" style="margin:0;">Clock in</button>
    </form>
  <?php endif; ?>
</div>

<div class="icon-stat-row">
  <div class="icon-stat"><span class="icon-box">&#9201;</span><div><small>Hours today</small><strong><?= h(format_hours($hoursTodaySeconds)) ?></strong></div></div>
  <div class="icon-stat"><span class="icon-box">&#128197;</span><div><small>Days present this month</small><strong><?= $daysPresentThisMonth ?></strong></div></div>
</div>

<?php if ($isAdmin || $isLead): ?>
<div class="card">
  <h3 style="margin-top:0;"><?= $isAdmin ? 'Team attendance — today (all)' : 'Team attendance — today (department)' ?></h3>
  <table>
    <tr><th>Name</th><th>Designation</th><th>Department</th><th>Status</th><th>Clock in</th><th>Clock out</th><th>Mode</th></tr>
    <?php if (!$teamRows): ?>
      <tr><td colspan="7">No team members found.</td></tr>
    <?php endif; ?>
    <?php foreach ($teamRows as $r): [$statusLabel, $statusColor] = attendance_status_dot($r['clock_in'], $r['clock_out']); ?>
      <tr>
        <td><?= h($r['name']) ?></td>
        <td><?= h($r['designation'] ?: '—') ?></td>
        <td><?= h($r['department_name'] ?: '—') ?></td>
        <td><span class="status-dot-badge"><span class="dot" style="background:<?= h($statusColor) ?>;"></span><?= h($statusLabel) ?></span></td>
        <td><?= $r['clock_in'] ? h(date('h:i A', strtotime($r['clock_in']))) : '—' ?></td>
        <td><?= $r['clock_out'] ? h(date('h:i A', strtotime($r['clock_out']))) : '—' ?></td>
        <td><?= $r['mode'] ? h(ucfirst($r['mode'])) : '—' ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>
<?php endif; ?>

<?php if ($isAdmin || $isLead): ?>
<div class="card">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
    <h3 style="margin:0;">Team Attendance Calendar</h3>
    <form method="get" style="margin:0;">
      <input type="hidden" name="month" value="<?= h($monthParam) ?>">
      <select name="view_user" onchange="this.form.submit()" style="padding:6px 10px;border-radius:8px;border:1px solid #ddd;font-size:13px;">
        <?php foreach ($viewableUsers as $vUser): ?>
          <option value="<?= (int) $vUser['id'] ?>"<?= (int) $vUser['id'] === (int) $viewUserId ? ' selected' : '' ?>><?= h($vUser['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </form>
    <div class="pill-toggle">
      <a href="?month=<?= h($prevMonthParam) ?>&view_user=<?= (int) $viewUserId ?>">&laquo; Prev</a>
      <span style="padding:5px 12px;font-size:13px;font-weight:bold;color:var(--ink);"><?= h($calMonthLabel) ?></span>
      <a href="?month=<?= h($nextMonthParam) ?>&view_user=<?= (int) $viewUserId ?>">Next &raquo;</a>
    </div>
  </div>
  <div class="calendar-grid">
    <?php foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $dayLabel): ?>
      <div class="calendar-weekday"><?= h($dayLabel) ?></div>
    <?php endforeach; ?>
    <?php for ($i = 1; $i < $firstWeekday; $i++): ?>
      <div class="calendar-cell is-outside"></div>
    <?php endfor; ?>
    <?php for ($day = 1; $day <= $daysInMonth; $day++):
      $cellDate = sprintf('%04d-%02d-%02d', $calYear, $calMonth, $day);
      $isToday = $cellDate === $today;
      $holiday = $calHolidaysByDate[$cellDate] ?? null;
      $viewAttendanceRow = $viewCalAttendanceByDate[$cellDate] ?? null;
      $cellClasses = 'calendar-cell';
      if ($isToday) $cellClasses .= ' is-today';
      if ($holiday) $cellClasses .= ' is-holiday';
    ?>
      <div class="<?= h($cellClasses) ?>">
        <span class="calendar-day-num"><?= $day ?></span>
        <?php if ($viewAttendanceRow && $viewAttendanceRow['clock_in']): [, $dotColor] = attendance_status_dot($viewAttendanceRow['clock_in'], $viewAttendanceRow['clock_out']); ?>
          <span class="status-dot-badge"><span class="dot" style="background:<?= h($dotColor) ?>;"></span></span>
          <div style="font-size:10px;color:#999;line-height:1.3;">
            <?= h(date('h:i A', strtotime($viewAttendanceRow['clock_in']))) ?><?= $viewAttendanceRow['clock_out'] ? ' – ' . h(date('h:i A', strtotime($viewAttendanceRow['clock_out']))) : '' ?>
          </div>
        <?php else: ?>
          <span class="status-dot-badge"><span class="dot" style="background:#ccc;"></span></span>
        <?php endif; ?>
        <?php if ($holiday): ?>
          <div class="calendar-holiday-name"><?= h($holiday['name']) ?></div>
        <?php endif; ?>
      </div>
    <?php endfor; ?>
    <?php
      $viewTrailing = (7 - (($firstWeekday - 1 + $daysInMonth) % 7)) % 7;
      for ($i = 0; $i < $viewTrailing; $i++): ?>
      <div class="calendar-cell is-outside"></div>
    <?php endfor; ?>
  </div>
</div>
<?php endif; ?>

<div class="card">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
    <h3 style="margin:0;">My Attendance Calendar</h3>
    <div class="pill-toggle">
      <a href="?month=<?= h($prevMonthParam) ?>">&laquo; Prev</a>
      <span style="padding:5px 12px;font-size:13px;font-weight:bold;color:var(--ink);"><?= h($calMonthLabel) ?></span>
      <a href="?month=<?= h($nextMonthParam) ?>">Next &raquo;</a>
    </div>
  </div>
  <div class="calendar-grid">
    <?php foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $dayLabel): ?>
      <div class="calendar-weekday"><?= h($dayLabel) ?></div>
    <?php endforeach; ?>
    <?php for ($i = 1; $i < $firstWeekday; $i++): ?>
      <div class="calendar-cell is-outside"></div>
    <?php endfor; ?>
    <?php for ($day = 1; $day <= $daysInMonth; $day++):
      $cellDate = sprintf('%04d-%02d-%02d', $calYear, $calMonth, $day);
      $isToday = $cellDate === $today;
      $holiday = $calHolidaysByDate[$cellDate] ?? null;
      $attendanceRow = $calAttendanceByDate[$cellDate] ?? null;
      $cellClasses = 'calendar-cell';
      if ($isToday) $cellClasses .= ' is-today';
      if ($holiday) $cellClasses .= ' is-holiday';
    ?>
      <div class="<?= h($cellClasses) ?>">
        <span class="calendar-day-num"><?= $day ?></span>
        <?php if ($attendanceRow && $attendanceRow['clock_in']): [, $dotColor] = attendance_status_dot($attendanceRow['clock_in'], $attendanceRow['clock_out']); ?>
          <span class="status-dot-badge"><span class="dot" style="background:<?= h($dotColor) ?>;"></span></span>
        <?php else: ?>
          <span class="status-dot-badge"><span class="dot" style="background:#ccc;"></span></span>
        <?php endif; ?>
        <?php if ($holiday): ?>
          <div class="calendar-holiday-name"><?= h($holiday['name']) ?></div>
        <?php endif; ?>
      </div>
    <?php endfor; ?>
    <?php
      $trailing = (7 - (($firstWeekday - 1 + $daysInMonth) % 7)) % 7;
      for ($i = 0; $i < $trailing; $i++): ?>
      <div class="calendar-cell is-outside"></div>
    <?php endfor; ?>
  </div>
</div>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
