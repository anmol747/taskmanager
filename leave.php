<?php
$page_title = 'Leave / WFH';
$active = 'leave';
// Auth + POST handling run before layout_top.php (which echoes the page
// shell) so any header('Location: ...') redirect below can still be sent.
require_once __DIR__ . '/includes/auth.php';
require_login();

$u = current_user();
ensure_leave_requests_table();
ensure_holidays_table();
ensure_leave_type_limits_table();

$isAdmin = is_founder_or_hr($u);
$isLead = is_lead($u);

// 'leave'/'sick'/'emergency' are the original request types (kept as-is for
// history); 'cl'/'sl'/'pl' are the newer, limited types with an annual cap
// tracked in leave_type_limits (see Attendance Report for the yearly
// balance view). 'wfh' is shared between both - same type, now with a
// yearly limit too.
$leaveTypeLabels = [
    'leave' => 'Leave',
    'wfh' => 'WFH (Work From Home)',
    'sick' => 'Sick Leave',
    'emergency' => 'Emergency Leave',
    'cl' => 'CL (Casual Leave)',
    'sl' => 'SL (Sick Leave)',
    'pl' => 'PL (Paid Leave)',
];
$leaveTypeChip = [
    'leave' => ['bg' => '#F3DEDE', 'text' => '#8A2C2C'],
    'wfh' => ['bg' => '#E3E8F5', 'text' => '#30457A'],
    'sick' => ['bg' => '#FCEFD8', 'text' => '#8A5A1E'],
    'emergency' => ['bg' => '#F8D7DA', 'text' => '#7A1F27'],
    'cl' => ['bg' => '#E2EFE0', 'text' => '#2E6B3E'],
    'sl' => ['bg' => '#FCEFD8', 'text' => '#8A5A1E'],
    'pl' => ['bg' => '#E8E1F3', 'text' => '#5A3A8A'],
];
$leaveTypeLimits = get_leave_type_limits(); // cl/sl/pl/wfh => full_name, annual_limit
$currentYear = (int) date('Y');
$leaveStatusLabels = ['pending' => 'Pending', 'approved' => 'Approved', 'declined' => 'Declined'];
$leaveStatusDot = ['pending' => '#C98A3A', 'approved' => '#3FA05C', 'declined' => '#C9473F'];

$leaveError = '';
$leaveSuccess = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_request'])) {
    $type = $_POST['type'] ?? '';
    $startDate = $_POST['start_date'] ?? '';
    $endDate = $_POST['end_date'] ?? '';
    $reason = trim($_POST['reason'] ?? '');

    if (!in_array($type, ['leave', 'wfh', 'sick', 'emergency', 'cl', 'sl', 'pl'], true)) {
        $leaveError = 'Please choose a valid request type.';
    } elseif (!$startDate || !$endDate || !strtotime($startDate) || !strtotime($endDate)) {
        $leaveError = 'Please provide valid start and end dates.';
    } elseif (strtotime($endDate) < strtotime($startDate)) {
        $leaveError = 'End date cannot be before the start date.';
    } elseif ($reason === '') {
        $leaveError = 'Please provide a reason.';
    } else {
        $stmt = $pdo->prepare('INSERT INTO leave_requests (user_id, type, start_date, end_date, reason, status) VALUES (?,?,?,?,?,"pending")');
        $stmt->execute([$u['id'], $type, $startDate, $endDate, $reason !== '' ? $reason : null]);
        $leaveSuccess = true;

        // Notify up the chain per the applicant's own role:
        //   Executive -> their Team Lead + every Hr + every Founder
        //   Team Lead -> every Hr + every Founder
        //   Hr        -> every Founder
        //   Founder   -> nobody (top of the chain)
        notify_leave_request($u['id'], $u['name'], $type, $startDate, $endDate, $reason !== '' ? $reason : null);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['decide_request'])) {
    $requestId = (int)($_POST['request_id'] ?? 0);
    $decision = $_POST['decision'] ?? '';

    if ($requestId && in_array($decision, ['approved', 'declined'], true)) {
        $check = $pdo->prepare('SELECT lr.id, lr.user_id, lr.type, req_user.reports_to
            FROM leave_requests lr
            JOIN users req_user ON req_user.id = lr.user_id
            WHERE lr.id = ? AND lr.status = "pending"');
        $check->execute([$requestId]);
        $row = $check->fetch();

        $canDecide = $row && ($isAdmin || ($isLead && (int)$row['reports_to'] === (int)$u['id']));

        if ($canDecide) {
            $stmt = $pdo->prepare('UPDATE leave_requests SET status = ?, decided_by = ?, decided_at = NOW() WHERE id = ? AND status = "pending"');
            $stmt->execute([$decision, $u['id'], $requestId]);

            $verb = $decision === 'approved' ? 'approved' : 'declined';
            $typeLabel = $leaveTypeLabels[$row['type']] ?? ucfirst($row['type']);
            $deciderLabel = user_role_label($u['role'], $u['designation'] ?? '');
            notify_user($row['user_id'], null, $u['name'] . ' (' . $deciderLabel . ') ' . $verb . ' your ' . $typeLabel . ' request.', $u['id'], 'leave');
        }
    }
}

// Admin/HR/Founder-only: permanently remove a leave/WFH request - for
// cleaning up test data or anything wrongly entered (there's no "edit
// dates" yet, so this + a fresh resubmission is the fix for wrong dates).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_request']) && $isAdmin) {
    $deleteId = (int) $_POST['delete_request_id'];
    if ($deleteId) {
        $pdo->prepare('DELETE FROM leave_requests WHERE id = ?')->execute([$deleteId]);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_holiday']) && $isAdmin) {
    $holidayName = trim($_POST['holiday_name'] ?? '');
    $holidayDate = $_POST['holiday_date'] ?? '';

    if ($holidayName !== '' && $holidayDate && strtotime($holidayDate)) {
        $stmt = $pdo->prepare('INSERT INTO holidays (name, date, created_by) VALUES (?,?,?) ON DUPLICATE KEY UPDATE name = VALUES(name)');
        $stmt->execute([$holidayName, $holidayDate, $u['id']]);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_holiday']) && $isAdmin) {
    $holidayId = (int) $_POST['delete_holiday'];
    if ($holidayId) {
        $stmt = $pdo->prepare('DELETE FROM holidays WHERE id = ?');
        $stmt->execute([$holidayId]);
    }
}

// Founder/Hr only: change a leave type's yearly entitlement (e.g. bump
// CL from 6 to 8 days/year). Team Leads can't touch this.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_leave_limit']) && $isAdmin) {
    $limitType = $_POST['limit_type'] ?? '';
    $newLimit = (int) ($_POST['annual_limit'] ?? -1);
    if (in_array($limitType, ['cl', 'sl', 'pl', 'wfh'], true) && $newLimit >= 0) {
        $stmt = $pdo->prepare('UPDATE leave_type_limits SET annual_limit = ?, updated_by = ? WHERE type = ?');
        $stmt->execute([$newLimit, $u['id'], $limitType]);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['create_request']) || isset($_POST['decide_request']) || isset($_POST['add_holiday']) || isset($_POST['delete_holiday']) || isset($_POST['delete_request']) || isset($_POST['update_leave_limit']))) {
    header('Location: /leave.php' . ($leaveSuccess ? '?submitted=1' : ''));
    exit;
}

require_once __DIR__ . '/includes/layout_top.php';

if (($_GET['submitted'] ?? '') === '1') {
    $leaveSuccess = true;
}

$myRequestsStmt = $pdo->prepare('SELECT * FROM leave_requests WHERE user_id = ? ORDER BY created_at DESC');
$myRequestsStmt->execute([$u['id']]);
$myRequests = $myRequestsStmt->fetchAll();

$pendingApprovals = [];
if ($isAdmin || $isLead) {
    $sql = 'SELECT lr.*, req_user.name AS requester_name, req_user.designation AS requester_designation
        FROM leave_requests lr
        JOIN users req_user ON req_user.id = lr.user_id
        WHERE lr.status = "pending"';
    $params = [];
    if (!$isAdmin && $isLead) {
        $sql .= ' AND req_user.reports_to = ?';
        $params[] = $u['id'];
    }
    $sql .= ' ORDER BY lr.created_at DESC';
    $approvalsStmt = $pdo->prepare($sql);
    $approvalsStmt->execute($params);
    $pendingApprovals = $approvalsStmt->fetchAll();
}

// Decision History — who approved/declined which request, and when. Admins
// see every decided request company-wide; Team Leads see decided requests
// for their own reports (even ones an admin ended up deciding for them),
// so "who approved/declined whom" has somewhere to be looked up after the
// fact instead of only while it's still pending.
$decisionHistory = [];
if ($isAdmin || $isLead) {
    $sql = "SELECT lr.*, req_user.name AS requester_name, req_user.designation AS requester_designation,
            decider.name AS decider_name
        FROM leave_requests lr
        JOIN users req_user ON req_user.id = lr.user_id
        LEFT JOIN users decider ON decider.id = lr.decided_by
        WHERE lr.status IN ('approved','declined')";
    $params = [];
    if (!$isAdmin && $isLead) {
        $sql .= ' AND req_user.reports_to = ?';
        $params[] = $u['id'];
    }
    $sql .= ' ORDER BY lr.decided_at DESC LIMIT 50';
    $historyStmt = $pdo->prepare($sql);
    $historyStmt->execute($params);
    $decisionHistory = $historyStmt->fetchAll();
}

$companyHolidays = [];
if ($isAdmin) {
    $holidaysStmt = $pdo->prepare('SELECT * FROM holidays WHERE date BETWEEN DATE_SUB(CURDATE(), INTERVAL 30 DAY) AND DATE_ADD(CURDATE(), INTERVAL 180 DAY) ORDER BY date ASC');
    $holidaysStmt->execute();
    $companyHolidays = $holidaysStmt->fetchAll();
}

// This year's used-vs-limit balance for the logged-in user, for the four
// types that carry an annual cap (CL/SL/PL/WFH) - shown above the request
// form so they know where they stand before applying. Submitting is never
// blocked here even if a type is already used up; the approver (Team
// Lead/Hr/Founder) is the one who decides whether to approve it anyway.
$myBalances = [];
foreach ($leaveTypeLimits as $type => $info) {
    $used = leave_days_used_in_year($pdo, $u['id'], $type, $currentYear);
    // Only CL carries forward unused days into the next year - SL, PL and
    // WFH don't, so their limit is just the plain annual number.
    $carry = $type === 'cl' ? leave_cl_carry_forward($pdo, $u['id'], $currentYear) : 0;
    $myBalances[$type] = [
        'used' => $used,
        'limit' => $info['annual_limit'],
        'carry' => $carry,
        'effective_limit' => $info['annual_limit'] + $carry,
        'full_name' => $info['full_name'],
    ];
}
?>
<div class="card">
  <h3 style="margin-top:0;">Your Leave Balance — <?= h((string) $currentYear) ?></h3>
  <p style="color:#777;font-size:13px;margin-top:-6px;">Includes pending requests, so this already reflects anything awaiting a decision. CL carries forward one year if unused; SL, PL and WFH don't.</p>
  <table>
    <tr><th>Type</th><th>Used</th><th>Limit / year</th><th>Carried from <?= h((string) ($currentYear - 1)) ?></th><th>Remaining</th></tr>
    <?php foreach ($myBalances as $type => $b): $overLimit = $b['used'] >= $b['effective_limit']; ?>
      <tr<?= $overLimit ? ' style="background:#F8D7DA;"' : '' ?>>
        <td><?= h(strtoupper($type)) ?> (<?= h($b['full_name']) ?>)</td>
        <td><?= (int) $b['used'] ?></td>
        <td><?= (int) $b['limit'] ?></td>
        <td><?= $type === 'cl' ? (int) $b['carry'] : '—' ?></td>
        <td><?= max(0, $b['effective_limit'] - $b['used']) ?><?= $overLimit ? ' <strong style="color:#7A1F27;">— limit reached</strong>' : '' ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>

<div class="card">
  <h3 style="margin-top:0;">Request Leave / WFH</h3>
  <?php if ($leaveSuccess): ?>
    <p style="background:#e6f7ec;color:#1a7a3f;padding:10px 14px;border-radius:8px;font-size:14px;">Request submitted.</p>
  <?php endif; ?>
  <?php if ($leaveError): ?>
    <p style="background:#fbdede;color:#a52a2a;padding:10px 14px;border-radius:8px;font-size:14px;"><?= h($leaveError) ?></p>
  <?php endif; ?>
  <form method="post">
    <div class="form-row">
      <div>
        <label>Type</label>
        <select name="type" required>
          <option value="cl">CL (Casual Leave)</option>
          <option value="sl">SL (Sick Leave)</option>
          <option value="pl">PL (Paid Leave)</option>
          <option value="wfh">WFH (Work From Home)</option>
          <option value="leave">Leave</option>
          <option value="sick">Sick Leave</option>
          <option value="emergency">Emergency Leave</option>
        </select>
      </div>
      <div>
        <label>Start date</label>
        <input type="date" name="start_date" required>
      </div>
      <div>
        <label>End date</label>
        <input type="date" name="end_date" required>
      </div>
    </div>
    <label>Reason</label>
    <textarea name="reason" rows="3" placeholder="Why do you need this?" required></textarea>
    <input type="hidden" name="create_request" value="1">
    <button class="btn" type="submit">Submit request</button>
  </form>
</div>

<?php if ($isAdmin): ?>
<div class="card">
  <h3 style="margin-top:0;">Company Holidays</h3>
  <form method="post" class="form-row" style="align-items:flex-end;">
    <div>
      <label>Holiday name</label>
      <input type="text" name="holiday_name" placeholder="e.g. Diwali" required>
    </div>
    <div>
      <label>Date</label>
      <input type="date" name="holiday_date" required>
    </div>
    <div>
      <label style="visibility:hidden;">Add</label>
      <input type="hidden" name="add_holiday" value="1">
      <button class="btn" type="submit" style="padding:9px 18px;border:1px solid transparent;margin-bottom:14px;">Add holiday</button>
    </div>
  </form>
  <table>
    <tr><th>Date</th><th>Holiday</th><th>Actions</th></tr>
    <?php if (!$companyHolidays): ?>
      <tr><td colspan="3">No holidays scheduled.</td></tr>
    <?php endif; ?>
    <?php foreach ($companyHolidays as $r): ?>
      <tr>
        <td><?= h(date('d M Y', strtotime($r['date']))) ?></td>
        <td><?= h($r['name']) ?></td>
        <td>
          <form method="post" style="display:inline" onsubmit="return confirm('Delete this holiday?');">
            <input type="hidden" name="delete_holiday" value="<?= (int)$r['id'] ?>">
            <button class="btn leave-decline-btn" type="submit">Delete</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>

<div class="card">
  <h3 style="margin-top:0;">Leave Type Limits</h3>
  <p style="color:#777;font-size:13px;margin-top:-6px;">Annual entitlement per person. Founder/Hr only - Team Leads can view balances but not change these.</p>
  <table>
    <tr><th>Type</th><th>Limit / year</th><th>Update</th></tr>
    <?php foreach ($leaveTypeLimits as $type => $info): ?>
      <tr>
        <td><?= h(strtoupper($type)) ?> (<?= h($info['full_name']) ?>)</td>
        <td><?= (int) $info['annual_limit'] ?></td>
        <td>
          <form method="post" style="display:flex;gap:6px;align-items:center;">
            <input type="hidden" name="limit_type" value="<?= h($type) ?>">
            <input type="number" name="annual_limit" min="0" value="<?= (int) $info['annual_limit'] ?>" style="width:70px;font-size:13px;">
            <input type="hidden" name="update_leave_limit" value="1">
            <button class="btn" type="submit" style="padding:4px 10px;font-size:12px;">Save</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>
<?php endif; ?>

<?php if ($isAdmin || $isLead): ?>
<div class="card">
  <h3 style="margin-top:0;"><?= $isAdmin ? 'Pending Approvals (All)' : 'Pending Approvals (Your Team)' ?></h3>
  <table>
    <tr><th>Requester</th><th>Type</th><th>Start</th><th>End</th><th>Reason</th><th>Actions</th></tr>
    <?php if (!$pendingApprovals): ?>
      <tr><td colspan="6">No pending requests.</td></tr>
    <?php endif; ?>
    <?php foreach ($pendingApprovals as $r):
        $tc = $leaveTypeChip[$r['type']] ?? ['bg' => '#eee', 'text' => '#555'];
        $limitInfo = $leaveTypeLimits[$r['type']] ?? null;
        $overLimit = false;
        if ($limitInfo) {
            $reqYear = (int) date('Y', strtotime($r['start_date']));
            // CL's effective limit includes any carry-forward from last year;
            // the other limited types never carry forward.
            $effLimit = $limitInfo['annual_limit'] + ($r['type'] === 'cl' ? leave_cl_carry_forward($pdo, (int) $r['user_id'], $reqYear) : 0);
            $overLimit = leave_days_used_in_year($pdo, (int) $r['user_id'], $r['type'], $reqYear) > $effLimit;
        }
    ?>
      <tr>
        <td><?= h($r['requester_name']) ?><?= $r['requester_designation'] ? ' (' . h($r['requester_designation']) . ')' : '' ?></td>
        <td>
          <span class="chip" style="background:<?= h($tc['bg']) ?>;color:<?= h($tc['text']) ?>;"><?= h($leaveTypeLabels[$r['type']] ?? $r['type']) ?></span>
          <?php if ($overLimit): ?><br><span style="color:#7A1F27;font-size:11px;font-weight:bold;">Over annual limit</span><?php endif; ?>
        </td>
        <td><?= h(date('d M Y', strtotime($r['start_date']))) ?></td>
        <td><?= h(date('d M Y', strtotime($r['end_date']))) ?></td>
        <td><?= h($r['reason'] ?: '—') ?></td>
        <td>
          <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
            <form method="post" style="display:inline">
              <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
              <input type="hidden" name="decision" value="approved">
              <input type="hidden" name="decide_request" value="1">
              <button class="btn" type="submit" style="padding:6px 12px;font-size:13px;">Approve</button>
            </form>
            <form method="post" style="display:inline">
              <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
              <input type="hidden" name="decision" value="declined">
              <input type="hidden" name="decide_request" value="1">
              <button class="btn leave-decline-btn" type="submit" style="padding:6px 12px;font-size:13px;">Decline</button>
            </form>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>
<?php endif; ?>

<?php if ($isAdmin || $isLead): ?>
<div class="card">
  <h3 style="margin-top:0;"><?= $isAdmin ? 'Decision History (All)' : 'Decision History (Your Team)' ?></h3>
  <table>
    <tr><th>Requester</th><th>Type</th><th>Start</th><th>End</th><th>Decision</th><th>Decided By</th><th>Decided At</th><?php if ($isAdmin): ?><th>Actions</th><?php endif; ?></tr>
    <?php if (!$decisionHistory): ?>
      <tr><td colspan="<?= $isAdmin ? 8 : 7 ?>">No decisions recorded yet.</td></tr>
    <?php endif; ?>
    <?php foreach ($decisionHistory as $r): $tc = $leaveTypeChip[$r['type']] ?? ['bg' => '#eee', 'text' => '#555']; ?>
      <tr>
        <td><?= h($r['requester_name']) ?><?= $r['requester_designation'] ? ' (' . h($r['requester_designation']) . ')' : '' ?></td>
        <td><span class="chip" style="background:<?= h($tc['bg']) ?>;color:<?= h($tc['text']) ?>;"><?= h($leaveTypeLabels[$r['type']] ?? $r['type']) ?></span></td>
        <td><?= h(date('d M Y', strtotime($r['start_date']))) ?></td>
        <td><?= h(date('d M Y', strtotime($r['end_date']))) ?></td>
        <td><span class="status-dot-badge"><span class="dot" style="background:<?= h($leaveStatusDot[$r['status']] ?? '#999') ?>;"></span><?= h($leaveStatusLabels[$r['status']] ?? $r['status']) ?></span></td>
        <td><?= $r['decider_name'] ? h($r['decider_name']) : '—' ?></td>
        <td><?= $r['decided_at'] ? h(date('d M Y, h:i A', strtotime($r['decided_at']))) : '—' ?></td>
        <?php if ($isAdmin): ?>
        <td>
          <form method="post" style="display:inline" onsubmit="return confirm('Permanently delete this request? This cannot be undone.');">
            <input type="hidden" name="delete_request_id" value="<?= (int)$r['id'] ?>">
            <input type="hidden" name="delete_request" value="1">
            <button class="btn leave-decline-btn" type="submit" style="padding:4px 8px;font-size:12px;">Delete</button>
          </form>
        </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
  </table>
</div>
<?php endif; ?>

<div class="card">
  <h3 style="margin-top:0;">My Requests</h3>
  <table>
    <tr><th>Type</th><th>Start</th><th>End</th><th>Reason</th><th>Status</th></tr>
    <?php if (!$myRequests): ?>
      <tr><td colspan="5">No requests yet.</td></tr>
    <?php endif; ?>
    <?php foreach ($myRequests as $r): $tc = $leaveTypeChip[$r['type']] ?? ['bg' => '#eee', 'text' => '#555']; ?>
      <tr>
        <td><span class="chip" style="background:<?= h($tc['bg']) ?>;color:<?= h($tc['text']) ?>;"><?= h($leaveTypeLabels[$r['type']] ?? $r['type']) ?></span></td>
        <td><?= h(date('d M Y', strtotime($r['start_date']))) ?></td>
        <td><?= h(date('d M Y', strtotime($r['end_date']))) ?></td>
        <td><?= h($r['reason'] ?: '—') ?></td>
        <td><span class="status-dot-badge"><span class="dot" style="background:<?= h($leaveStatusDot[$r['status']] ?? '#999') ?>;"></span><?= h($leaveStatusLabels[$r['status']] ?? $r['status']) ?></span></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
