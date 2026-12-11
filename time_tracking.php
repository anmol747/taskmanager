<?php
$page_title = 'Time Tracking';
$active = 'time_tracking';
// Auth + POST handling run before layout_top.php (which echoes the page
// shell) so any header('Location: ...') redirect below can still be sent.
require_once __DIR__ . '/includes/auth.php';
require_permission('time_tracking');

$u = current_user();
ensure_time_entries_table();

$isAdmin = is_founder_or_hr($u);
$isLead = is_lead($u);

$ttError = '';
$ttSuccess = '';

// Local helper (same small pattern as attendance.php's format_hours()).
function tt_format_hours($seconds) {
    $seconds = max(0, (int) $seconds);
    $h = floor($seconds / 3600);
    $m = floor(($seconds % 3600) / 60);
    return $h . 'h ' . $m . 'm';
}

$ttStatusDot = ['draft' => '#999', 'submitted' => '#C98A3A', 'approved' => '#3FA05C'];
$ttStatusLabel = ['draft' => 'Draft', 'submitted' => 'Submitted', 'approved' => 'Approved'];

// ---- POST handlers ----------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['start_timer'])) {
    $running = $pdo->prepare('SELECT id FROM time_entries WHERE user_id = ? AND end_time IS NULL');
    $running->execute([$u['id']]);
    if ($running->fetch()) {
        $ttError = 'You already have a timer running. Stop it before starting a new one.';
    } else {
        $taskId = ($_POST['task_id'] ?? '') !== '' ? (int) $_POST['task_id'] : null;
        $projectId = ($_POST['project_id'] ?? '') !== '' ? (int) $_POST['project_id'] : null;
        $note = trim($_POST['note'] ?? '');
        $stmt = $pdo->prepare('INSERT INTO time_entries (user_id, task_id, project_id, start_time, note, status) VALUES (?,?,?,NOW(),?,"draft")');
        $stmt->execute([$u['id'], $taskId, $projectId, $note !== '' ? $note : null]);
        header('Location: /time_tracking.php');
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['stop_timer'])) {
    $stmt = $pdo->prepare('UPDATE time_entries SET end_time = NOW(), duration_seconds = TIMESTAMPDIFF(SECOND, start_time, NOW()), status = "draft" WHERE user_id = ? AND end_time IS NULL');
    $stmt->execute([$u['id']]);
    header('Location: /time_tracking.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['log_manual'])) {
    $date = $_POST['log_date'] ?? '';
    $startTimeIn = $_POST['log_start'] ?? '';
    $endTimeIn = $_POST['log_end'] ?? '';
    $taskId = ($_POST['log_task_id'] ?? '') !== '' ? (int) $_POST['log_task_id'] : null;
    $projectId = ($_POST['log_project_id'] ?? '') !== '' ? (int) $_POST['log_project_id'] : null;
    $note = trim($_POST['log_note'] ?? '');

    $startDateTime = $date && $startTimeIn ? strtotime($date . ' ' . $startTimeIn) : false;
    $endDateTime = $date && $endTimeIn ? strtotime($date . ' ' . $endTimeIn) : false;

    if (!$startDateTime || !$endDateTime) {
        $ttError = 'Please provide a valid date, start time and end time.';
    } elseif ($endDateTime <= $startDateTime) {
        $ttError = 'End time must be after the start time.';
    } else {
        $duration = $endDateTime - $startDateTime;
        $stmt = $pdo->prepare('INSERT INTO time_entries (user_id, task_id, project_id, start_time, end_time, duration_seconds, note, status) VALUES (?,?,?,?,?,?,?,"draft")');
        $stmt->execute([
            $u['id'], $taskId, $projectId,
            date('Y-m-d H:i:s', $startDateTime), date('Y-m-d H:i:s', $endDateTime), $duration,
            $note !== '' ? $note : null,
        ]);
        header('Location: /time_tracking.php?logged=1');
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_entries'])) {
    $ids = array_map('intval', $_POST['entry_ids'] ?? []);
    if ($ids) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("UPDATE time_entries SET status = 'submitted' WHERE user_id = ? AND status = 'draft' AND id IN ($placeholders)");
        $stmt->execute(array_merge([$u['id']], $ids));
    }
    header('Location: /time_tracking.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approve_entries']) && ($isAdmin || $isLead)) {
    $ids = array_map('intval', $_POST['approve_ids'] ?? []);
    if ($ids) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        if ($isAdmin) {
            $sql = "UPDATE time_entries SET status = 'approved' WHERE status = 'submitted' AND id IN ($placeholders)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($ids);
        } else {
            // Manager: only entries belonging to users in their own department.
            $sql = "UPDATE time_entries te
                JOIN users usr ON usr.id = te.user_id
                SET te.status = 'approved'
                WHERE te.status = 'submitted' AND usr.department_id = ? AND te.id IN ($placeholders)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array_merge([$u['department_id']], $ids));
        }
    }
    header('Location: /time_tracking.php');
    exit;
}

require_once __DIR__ . '/includes/layout_top.php';

if (($_GET['logged'] ?? '') === '1') {
    $ttSuccess = 'Time entry logged.';
}

// ---- Data for rendering -------------------------------------------------

$runningStmt = $pdo->prepare('SELECT te.*, p.name AS project_name, t.title AS task_title
    FROM time_entries te
    LEFT JOIN projects p ON p.id = te.project_id
    LEFT JOIN tasks t ON t.id = te.task_id
    WHERE te.user_id = ? AND te.end_time IS NULL LIMIT 1');
$runningStmt->execute([$u['id']]);
$runningEntry = $runningStmt->fetch();

$projects = $pdo->query('SELECT id, name FROM projects ORDER BY name')->fetchAll();
$tasksForSelect = $pdo->prepare('SELECT id, title FROM tasks WHERE assignee_id = ? ORDER BY title LIMIT 200');
$tasksForSelect->execute([$u['id']]);
$myTasks = $tasksForSelect->fetchAll();

// Hours this week (Mon-Sun) for the current user.
$weekStmt = $pdo->prepare("SELECT COALESCE(SUM(duration_seconds),0) FROM time_entries
    WHERE user_id = ? AND end_time IS NOT NULL AND YEARWEEK(start_time, 1) = YEARWEEK(CURDATE(), 1)");
$weekStmt->execute([$u['id']]);
$hoursThisWeekSeconds = (int) $weekStmt->fetchColumn();

// Second stat: pending-approval count for admin/manager, hours today for team.
$pendingCount = 0;
if ($isAdmin) {
    $pendingCount = (int) $pdo->query("SELECT COUNT(*) FROM time_entries WHERE status = 'submitted'")->fetchColumn();
} elseif ($isLead) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM time_entries te JOIN users usr ON usr.id = te.user_id WHERE te.status = 'submitted' AND usr.department_id = ?");
    $stmt->execute([$u['department_id']]);
    $pendingCount = (int) $stmt->fetchColumn();
} else {
    $todayStmt = $pdo->prepare("SELECT COALESCE(SUM(duration_seconds),0) FROM time_entries WHERE user_id = ? AND end_time IS NOT NULL AND DATE(start_time) = CURDATE()");
    $todayStmt->execute([$u['id']]);
    $hoursTodaySeconds = (int) $todayStmt->fetchColumn();
}

// Personal history: last 30 days, newest first.
$historyStmt = $pdo->prepare("SELECT te.*, p.name AS project_name, t.title AS task_title
    FROM time_entries te
    LEFT JOIN projects p ON p.id = te.project_id
    LEFT JOIN tasks t ON t.id = te.task_id
    WHERE te.user_id = ? AND te.start_time >= DATE_SUB(NOW(), INTERVAL 30 DAY)
    ORDER BY te.start_time DESC");
$historyStmt->execute([$u['id']]);
$history = $historyStmt->fetchAll();

// Pending approval queue for admin/manager.
$pendingRows = [];
if ($isAdmin || $isLead) {
    $sql = "SELECT te.*, p.name AS project_name, t.title AS task_title,
            usr.name AS user_name, usr.designation AS user_designation
        FROM time_entries te
        JOIN users usr ON usr.id = te.user_id
        LEFT JOIN projects p ON p.id = te.project_id
        LEFT JOIN tasks t ON t.id = te.task_id
        WHERE te.status = 'submitted'";
    $params = [];
    if (!$isAdmin && $isLead) {
        $sql .= ' AND usr.department_id = ?';
        $params[] = $u['department_id'];
    }
    $sql .= ' ORDER BY te.start_time ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $pendingRows = $stmt->fetchAll();
}
?>

<div class="sage-wrap">

<div class="card timer-widget">
  <div>
    <h3 style="margin:0 0 4px;">
      <?php if ($runningEntry): ?>
        <span class="timer-pulse-dot"></span>Tracking now
      <?php else: ?>
        Start a timer
      <?php endif; ?>
    </h3>
    <?php if ($runningEntry): ?>
      <div class="timer-display" id="tt-live-timer" data-start="<?= h(date('c', strtotime($runningEntry['start_time']))) ?>">00:00:00</div>
      <p class="timer-meta">
        <?php if ($runningEntry['project_name']): ?><span class="chip" style="background:var(--blush);color:var(--deep-maroon);"><?= h($runningEntry['project_name']) ?></span><?php endif; ?>
        <?php if ($runningEntry['task_title']): ?> <span class="chip" style="background:#E3E8F5;color:#30457A;"><?= h($runningEntry['task_title']) ?></span><?php endif; ?>
        <?php if ($runningEntry['note']): ?> &middot; <?= h($runningEntry['note']) ?><?php endif; ?>
      </p>
    <?php else: ?>
      <p class="timer-meta" style="margin:0;">No timer running. Pick a project/task (optional) and start one.</p>
    <?php endif; ?>
  </div>

  <?php if ($runningEntry): ?>
    <form method="post" style="margin:0;">
      <input type="hidden" name="stop_timer" value="1">
      <button class="btn timer-stop-btn" type="submit">Stop timer</button>
    </form>
  <?php else: ?>
    <form method="post" style="margin:0;display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
      <select name="project_id" style="width:auto;">
        <option value="">No project</option>
        <?php foreach ($projects as $p): ?>
          <option value="<?= (int) $p['id'] ?>"><?= h($p['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="task_id" style="width:auto;">
        <option value="">No task</option>
        <?php foreach ($myTasks as $t): ?>
          <option value="<?= (int) $t['id'] ?>"><?= h($t['title']) ?></option>
        <?php endforeach; ?>
      </select>
      <input type="text" name="note" placeholder="What are you working on?" style="width:220px;">
      <input type="hidden" name="start_timer" value="1">
      <button class="btn timer-start-btn" type="submit" style="margin:0;">Start timer</button>
    </form>
  <?php endif; ?>
</div>

<?php if ($ttError): ?>
  <p style="background:#fbdede;color:#a52a2a;padding:10px 14px;border-radius:8px;font-size:14px;"><?= h($ttError) ?></p>
<?php endif; ?>
<?php if ($ttSuccess): ?>
  <p style="background:#e6f7ec;color:#1a7a3f;padding:10px 14px;border-radius:8px;font-size:14px;"><?= h($ttSuccess) ?></p>
<?php endif; ?>

<div class="icon-stat-row">
  <div class="icon-stat"><span class="icon-box">&#9201;</span><div><small>Hours this week</small><strong><?= h(tt_format_hours($hoursThisWeekSeconds)) ?></strong></div></div>
  <?php if ($isAdmin || $isLead): ?>
    <div class="icon-stat"><span class="icon-box">&#128203;</span><div><small>Entries pending approval</small><strong><?= $pendingCount ?></strong></div></div>
  <?php else: ?>
    <div class="icon-stat"><span class="icon-box">&#128197;</span><div><small>Hours today</small><strong><?= h(tt_format_hours($hoursTodaySeconds)) ?></strong></div></div>
  <?php endif; ?>
</div>

<div class="card">
  <h3 style="margin-top:0;">Log past time</h3>
  <form method="post" class="tt-entry-form">
    <div class="form-row">
      <div>
        <label>Date</label>
        <input type="date" name="log_date" required>
      </div>
      <div>
        <label>Start time</label>
        <input type="time" name="log_start" required>
      </div>
      <div>
        <label>End time</label>
        <input type="time" name="log_end" required>
      </div>
    </div>
    <div class="form-row">
      <div>
        <label>Project</label>
        <select name="log_project_id">
          <option value="">No project</option>
          <?php foreach ($projects as $p): ?>
            <option value="<?= (int) $p['id'] ?>"><?= h($p['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label>Task</label>
        <select name="log_task_id">
          <option value="">No task</option>
          <?php foreach ($myTasks as $t): ?>
            <option value="<?= (int) $t['id'] ?>"><?= h($t['title']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <label>Note</label>
    <textarea name="log_note" rows="2" placeholder="Optional"></textarea>
    <input type="hidden" name="log_manual" value="1">
    <button class="btn" type="submit">Add entry</button>
  </form>
</div>

<?php if ($isAdmin || $isLead): ?>
<div class="card">
  <h3 style="margin-top:0;"><?= $isAdmin ? 'Pending Approval (All)' : 'Pending Approval (Your Department)' ?></h3>
  <?php if (!$pendingRows): ?>
    <p>No entries awaiting approval.</p>
  <?php else: ?>
    <form method="post">
      <table>
        <tr><th class="tt-checkbox-cell"></th><th>User</th><th>Date</th><th>Project / Task</th><th>Duration</th><th>Note</th></tr>
        <?php foreach ($pendingRows as $r): ?>
          <tr>
            <td class="tt-checkbox-cell"><input type="checkbox" name="approve_ids[]" value="<?= (int) $r['id'] ?>" style="width:auto;"></td>
            <td><?= h($r['user_name']) ?><?= $r['user_designation'] ? ' (' . h($r['user_designation']) . ')' : '' ?></td>
            <td><?= h(date('d M Y', strtotime($r['start_time']))) ?></td>
            <td>
              <?php if ($r['project_name']): ?><span class="chip" style="background:var(--blush);color:var(--deep-maroon);"><?= h($r['project_name']) ?></span><?php endif; ?>
              <?php if ($r['task_title']): ?> <span class="chip" style="background:#E3E8F5;color:#30457A;"><?= h($r['task_title']) ?></span><?php endif; ?>
              <?php if (!$r['project_name'] && !$r['task_title']): ?>&mdash;<?php endif; ?>
            </td>
            <td><?= h(tt_format_hours($r['duration_seconds'])) ?></td>
            <td><?= h($r['note'] ?: '—') ?></td>
          </tr>
        <?php endforeach; ?>
      </table>
      <input type="hidden" name="approve_entries" value="1">
      <button class="btn" type="submit" style="margin-top:10px;">Approve selected</button>
    </form>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
  <h3 style="margin-top:0;">My Time Entries (Last 30 Days)</h3>
  <?php if (!$history): ?>
    <p>No time entries yet.</p>
  <?php else: ?>
    <form method="post">
      <table>
        <tr><th class="tt-checkbox-cell"></th><th>Date</th><th>Start</th><th>End</th><th>Duration</th><th>Project / Task</th><th>Note</th><th>Status</th></tr>
        <?php foreach ($history as $r): ?>
          <tr>
            <td class="tt-checkbox-cell">
              <?php if ($r['status'] === 'draft' && $r['end_time']): ?>
                <input type="checkbox" name="entry_ids[]" value="<?= (int) $r['id'] ?>" style="width:auto;">
              <?php endif; ?>
            </td>
            <td><?= h(date('d M Y', strtotime($r['start_time']))) ?></td>
            <td><?= h(date('h:i A', strtotime($r['start_time']))) ?></td>
            <td><?= $r['end_time'] ? h(date('h:i A', strtotime($r['end_time']))) : '—' ?></td>
            <td><?= $r['duration_seconds'] !== null ? h(tt_format_hours($r['duration_seconds'])) : '—' ?></td>
            <td>
              <?php if ($r['project_name']): ?><span class="chip" style="background:var(--blush);color:var(--deep-maroon);"><?= h($r['project_name']) ?></span><?php endif; ?>
              <?php if ($r['task_title']): ?> <span class="chip" style="background:#E3E8F5;color:#30457A;"><?= h($r['task_title']) ?></span><?php endif; ?>
              <?php if (!$r['project_name'] && !$r['task_title']): ?>&mdash;<?php endif; ?>
            </td>
            <td><?= h($r['note'] ?: '—') ?></td>
            <td><span class="status-dot-badge"><span class="dot" style="background:<?= h($ttStatusDot[$r['status']] ?? '#999') ?>;"></span><?= h($ttStatusLabel[$r['status']] ?? $r['status']) ?></span></td>
          </tr>
        <?php endforeach; ?>
      </table>
      <input type="hidden" name="submit_entries" value="1">
      <button class="btn" type="submit" style="margin-top:10px;">Submit selected for approval</button>
    </form>
  <?php endif; ?>
</div>

</div>

<?php if ($runningEntry): ?>
<script>
(function () {
  var el = document.getElementById('tt-live-timer');
  if (!el) return;
  var start = new Date(el.getAttribute('data-start')).getTime();
  function tick() {
    var elapsed = Math.max(0, Math.floor((Date.now() - start) / 1000));
    var h = Math.floor(elapsed / 3600);
    var m = Math.floor((elapsed % 3600) / 60);
    var s = elapsed % 60;
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    el.textContent = pad(h) + ':' + pad(m) + ':' + pad(s);
  }
  tick();
  setInterval(tick, 1000);
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
