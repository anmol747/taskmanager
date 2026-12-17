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
        // Each punch is its own session now, so a new day can have more than
        // one clock_in/clock_out pair (e.g. an accidental punch-out, then
        // punching back in) - only block it if a session is already open.
        if (!current_open_attendance($u)) {
            $stmt = $pdo->prepare('INSERT INTO attendance (user_id, date, clock_in, mode) VALUES (?,?,NOW(),?)');
            $stmt->execute([$u['id'], $today, $mode]);
        }
    } elseif ($action === 'clock_out') {
        $stmt = $pdo->prepare('UPDATE attendance SET clock_out = NOW() WHERE user_id = ? AND clock_in IS NOT NULL AND clock_out IS NULL');
        $stmt->execute([$u['id']]);
    }

    header('Location: /attendance.php');
    exit;
}

require_once __DIR__ . '/includes/layout_top.php';

// Today's sessions for the current user - there can be more than one now
// (e.g. an accidental punch-out, then punching back in).
$todayStmt = $pdo->prepare('SELECT * FROM attendance WHERE user_id = ? AND date = ? ORDER BY clock_in ASC');
$todayStmt->execute([$u['id'], $today]);
$todaySessions = $todayStmt->fetchAll();
$todayRow = $todaySessions ? $todaySessions[0] : null; // earliest session, for "Clocked in since"
$openSession = current_open_attendance($u);

$isClockedIn = (bool) $openSession;
$isDoneForToday = !$openSession && count($todaySessions) > 0;

function format_hours($seconds) {
    $h = floor($seconds / 3600);
    $m = floor(($seconds % 3600) / 60);
    return $h . 'h ' . $m . 'm';
}

// Stat boxes: hours today (sum of every session today) + days present this month.
$hoursTodaySeconds = 0;
foreach ($todaySessions as $s) {
    if (!$s['clock_in']) continue;
    $end = $s['clock_out'] ? strtotime($s['clock_out']) : time();
    $hoursTodaySeconds += max(0, $end - strtotime($s['clock_in']));
}

$monthStmt = $pdo->prepare("SELECT COUNT(DISTINCT date) FROM attendance WHERE user_id = ? AND clock_in IS NOT NULL AND DATE_FORMAT(date, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')");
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

$calHolidaysStmt = $pdo->prepare('SELECT * FROM holidays WHERE date BETWEEN ? AND ?');
$calHolidaysStmt->execute([$monthStart, $monthEnd]);
$calHolidaysByDate = [];
foreach ($calHolidaysStmt->fetchAll() as $r) {
    $calHolidaysByDate[$r['date']] = $r;
}

// Team view: today's attendance, open to every logged-in user (company-wide).
$isAdmin = is_founder_or_hr($u);
$isLead = is_lead($u);
$teamRows = [];
// A user can have more than one session today now, so pick whichever one
// represents their current status: the open session if there is one,
// otherwise their most recent session today.
$sql = "SELECT usr.id AS user_id, usr.name, usr.designation, d.name AS department_name,
    a.clock_in, a.clock_out, a.mode
  FROM users usr
  LEFT JOIN departments d ON d.id = usr.department_id
  LEFT JOIN attendance a ON a.id = (
      SELECT a2.id FROM attendance a2 WHERE a2.user_id = usr.id AND a2.date = ?
      ORDER BY (a2.clock_out IS NULL) DESC, a2.clock_in DESC LIMIT 1
  )
  WHERE usr.active = 1
  ORDER BY usr.name";
$teamStmt = $pdo->prepare($sql);
$teamStmt->execute([$today]);
$teamRows = $teamStmt->fetchAll();

// Attendance Calendar: open to every logged-in user. Pick any teammate
// (everyone active, company-wide, defaulting to yourself) and browse their
// attendance for any past month — one shared calendar, not a separate
// "my attendance" view.
$viewableUsers = $pdo->query('SELECT id, name FROM users WHERE active = 1 ORDER BY name')->fetchAll();

$viewUserId = null;
$viewUserName = null;
$viewCalAttendanceByDate = [];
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

// A day can have more than one session now - fold them into one summary
// row per date: earliest clock_in, latest clock_out (null if any session
// that day is still open), and total seconds worked that day. Also keep
// every individual session per date (viewCalSessionsByDate) so a specific
// day's punch in/out history (and whether it was Office or Remote) can be
// looked up below the calendar.
$viewCalAttendanceStmt = $pdo->prepare('SELECT * FROM attendance WHERE user_id = ? AND date BETWEEN ? AND ? ORDER BY clock_in ASC');
$viewCalAttendanceStmt->execute([$viewUserId, $monthStart, $monthEnd]);
$viewCalSessionsByDate = [];
foreach ($viewCalAttendanceStmt->fetchAll() as $r) {
    $d = $r['date'];
    if (!isset($viewCalAttendanceByDate[$d])) {
        $viewCalAttendanceByDate[$d] = ['clock_in' => $r['clock_in'], 'clock_out' => $r['clock_out'], 'mode' => $r['mode'], 'total_seconds' => 0];
    }
    if (!$r['clock_out']) {
        $viewCalAttendanceByDate[$d]['clock_out'] = null;
    } elseif ($viewCalAttendanceByDate[$d]['clock_out']) {
        $viewCalAttendanceByDate[$d]['clock_out'] = max($viewCalAttendanceByDate[$d]['clock_out'], $r['clock_out']);
    }
    $end = $r['clock_out'] ? strtotime($r['clock_out']) : time();
    $viewCalAttendanceByDate[$d]['total_seconds'] += max(0, $end - strtotime($r['clock_in']));
    $viewCalSessionsByDate[$d][] = $r;
}

// Which date's sessions to list below the calendar - whatever day the user
// clicked (?day=YYYY-MM-DD), defaulting to today if that's in the month
// being viewed, otherwise the 1st of the viewed month.
$dayParam = $_GET['day'] ?? '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dayParam) || substr($dayParam, 0, 7) !== $monthParam) {
    $dayParam = (substr($today, 0, 7) === $monthParam) ? $today : $monthStart;
}
$selectedDaySessions = $viewCalSessionsByDate[$dayParam] ?? [];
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
    <?php if (!$todaySessions): ?>
      <p style="margin:0;color:var(--charcoal);">Not clocked in today. Use the Punch In switch at the top of the page.</p>
    <?php else: ?>
      <p style="margin:0;color:var(--charcoal);">
        <?php foreach ($todaySessions as $i => $s): ?>
          <?= $i > 0 ? ' &middot; ' : '' ?><?= h(date('h:i A', strtotime($s['clock_in']))) ?><?= $s['clock_out'] ? ' – ' . h(date('h:i A', strtotime($s['clock_out']))) : ' (ongoing)' ?>
        <?php endforeach; ?>
      </p>
    <?php endif; ?>
  </div>
  <?php if ($isClockedIn): ?>
    <form method="post" style="margin:0;">
      <input type="hidden" name="clock_action" value="clock_out">
      <button class="btn attendance-clockout-btn" type="submit">Clock out</button>
    </form>
  <?php else: ?>
    <form method="post" style="margin:0;display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
      <input type="hidden" name="clock_action" value="clock_in">
      <span class="pill-toggle">
        <label style="padding:5px 12px;font-size:13px;cursor:pointer;"><input type="radio" name="mode" value="office" checked style="width:auto;margin-right:5px;">Office</label>
        <label style="padding:5px 12px;font-size:13px;cursor:pointer;"><input type="radio" name="mode" value="remote" style="width:auto;margin-right:5px;">Remote</label>
      </span>
      <button class="btn attendance-clockin-btn" type="submit" style="margin:0;"><?= $todaySessions ? 'Clock in again' : 'Clock in' ?></button>
    </form>
  <?php endif; ?>
</div>

<div class="icon-stat-row">
  <div class="icon-stat"><span class="icon-box"><?= icon('clock') ?></span><div><small>Hours today</small><strong><?= h(format_hours($hoursTodaySeconds)) ?></strong></div></div>
  <div class="icon-stat"><span class="icon-box"><?= icon('calendar') ?></span><div><small>Days present this month</small><strong><?= $daysPresentThisMonth ?></strong></div></div>
</div>

<div class="card">
  <h3 style="margin-top:0;">Team attendance — today (all)</h3>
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

<div class="card">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
    <h3 style="margin:0;">Attendance Calendar</h3>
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
      if ($cellDate === $dayParam) $cellClasses .= ' is-selected';
    ?>
      <a class="<?= h($cellClasses) ?>" href="?month=<?= h($monthParam) ?>&view_user=<?= (int) $viewUserId ?>&day=<?= h($cellDate) ?>">
        <span class="calendar-day-num"><?= $day ?></span>
        <?php if ($viewAttendanceRow && $viewAttendanceRow['clock_in']): [, $dotColor] = attendance_status_dot($viewAttendanceRow['clock_in'], $viewAttendanceRow['clock_out']); ?>
          <span class="status-dot-badge"><span class="dot" style="background:<?= h($dotColor) ?>;"></span></span>
          <div style="font-size:10px;color:#999;line-height:1.3;">
            <?= h(format_hours($viewAttendanceRow['total_seconds'])) ?>
            <?php if ($viewAttendanceRow['mode']): ?> &middot; <?= h(ucfirst($viewAttendanceRow['mode'])) ?><?php endif; ?>
          </div>
        <?php else: ?>
          <span class="status-dot-badge"><span class="dot" style="background:#ccc;"></span></span>
        <?php endif; ?>
        <?php if ($holiday): ?>
          <div class="calendar-holiday-name"><?= h($holiday['name']) ?></div>
        <?php endif; ?>
      </a>
    <?php endfor; ?>
    <?php
      $viewTrailing = (7 - (($firstWeekday - 1 + $daysInMonth) % 7)) % 7;
      for ($i = 0; $i < $viewTrailing; $i++): ?>
      <div class="calendar-cell is-outside"></div>
    <?php endfor; ?>
  </div>
</div>

<div class="card">
  <h3 style="margin-top:0;">
    Punch in / punch out on <?= h(date('d M Y', strtotime($dayParam))) ?>
    <?= $viewUserId !== (int) $u['id'] ? ' — ' . h($viewUserName) : '' ?>
  </h3>
  <?php if (!$selectedDaySessions): ?>
    <p style="margin:0;color:#999;">No punch in/out recorded for this date. Click any day in the calendar above to see its sessions.</p>
  <?php else: ?>
    <table>
      <tr><th>Clock in</th><th>Clock out</th><th>Mode</th></tr>
      <?php foreach ($selectedDaySessions as $s): ?>
        <tr>
          <td><?= $s['clock_in'] ? h(date('d M Y, h:i A', strtotime($s['clock_in']))) : '—' ?></td>
          <td><?= $s['clock_out'] ? h(date('d M Y, h:i A', strtotime($s['clock_out']))) : 'Still clocked in' ?></td>
          <td><?= $s['mode'] ? h(ucfirst($s['mode'])) : '—' ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
