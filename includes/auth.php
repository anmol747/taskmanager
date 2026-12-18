<?php
// All dates/times in this app (attendance punch in/out, task due dates,
// time tracking) should be in India Standard Time, not the server's
// default (often UTC on shared hosting). Setting this here, before
// anything else runs, makes every date()/time() call and every MySQL
// NOW()/CURDATE() (via the SET time_zone below) agree with IST.
date_default_timezone_set('Asia/Kolkata');

session_start();
require_once __DIR__ . '/../config/db.php';
try { $pdo->exec("SET time_zone = '+05:30'"); } catch (PDOException $e) {}
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/push.php';
require_once __DIR__ . '/icons.php';

// One-time, self-healing: splits the old combined 'admin' role into
// 'founder' and 'hr' so they can be given different access. Cheap no-op
// once it's done (see the function for details).
ensure_founder_hr_role_split();
ensure_role_permissions_table();
ensure_user_avatar_column();

// Self-healing: create the notifications table the first time it's needed,
// so this feature doesn't require a manual schema.sql re-import on the live DB.
// Also self-heals an older install (from the previous toast-popup version)
// that already has this table but without the `tab` column.
function ensure_notifications_table() {
    global $pdo;
    $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        task_id INT DEFAULT NULL,
        actor_id INT DEFAULT NULL,
        tab VARCHAR(20) NOT NULL DEFAULT 'my_tasks',
        message VARCHAR(255) NOT NULL,
        is_read TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX (user_id, is_read, tab)
    )");
    try {
        $pdo->exec("ALTER TABLE notifications ADD COLUMN tab VARCHAR(20) NOT NULL DEFAULT 'my_tasks'");
    } catch (PDOException $e) {
        // Column already exists on a fresh install (or genuinely failed) - either way, ignore.
    }
}

// Self-healing: push_subscriptions holds each browser/device's Web Push
// subscription (one row per browser a user has clicked "Enable
// notifications" in), so a task assignment can pop up as a real OS-level
// notification even when the Task Manager tab isn't open.
function ensure_push_subscriptions_table() {
    global $pdo;
    $pdo->exec("CREATE TABLE IF NOT EXISTS push_subscriptions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        endpoint VARCHAR(500) NOT NULL,
        p256dh VARCHAR(255) NOT NULL,
        auth VARCHAR(255) NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_endpoint (endpoint(255)),
        INDEX (user_id)
    )");
}

// Queues a badge-count notification for a user on a given sidebar tab
// ('my_tasks' or 'tasks'). Never notifies someone about their own action,
// and silently no-ops if the recipient is unknown. Also emails the
// recipient (best-effort - see send_notification_email). Pass
// $ccManager = true for events where the recipient's manager/TL should
// also be copied on the email (e.g. task assignment).
function notify_user($userId, $taskId, $message, $actorId = null, $tab = 'my_tasks', $ccManager = false) {
    global $pdo;
    if (!$userId || (int)$userId === (int)$actorId) {
        return;
    }
    ensure_notifications_table();
    $stmt = $pdo->prepare('INSERT INTO notifications (user_id, task_id, actor_id, tab, message) VALUES (?,?,?,?,?)');
    $stmt->execute([$userId, $taskId, $actorId, $tab, $message]);

    send_notification_email($userId, $message, $ccManager);
    send_push_notification($userId, $message);
}

// Looks up the recipient's Team Lead email for CC'ing (users.reports_to
// with role = manager) - never Founder/HR (role=admin), even when that's
// who the recipient reports to. Returns [] if there's none to CC.
function team_lead_cc_for($userId) {
    global $pdo;
    $mgrStmt = $pdo->prepare(
        "SELECT m.email FROM users u JOIN users m ON m.id = u.reports_to
         WHERE u.id = ? AND m.role = 'manager' AND m.active = 1"
    );
    $mgrStmt->execute([$userId]);
    $mgrEmail = $mgrStmt->fetchColumn();
    return $mgrEmail ? [$mgrEmail] : [];
}

// Emails a user about a notification (best-effort - failures are logged and
// swallowed, never breaking the page that triggered it). When $ccManager is
// true, also copies the user's Team Lead - see team_lead_cc_for().
function send_notification_email($userId, $message, $ccManager = false) {
    global $pdo;
    if (!defined('MAIL_HOST')) {
        return;
    }
    $stmt = $pdo->prepare('SELECT name, email FROM users WHERE id = ? AND active = 1');
    $stmt->execute([$userId]);
    $recipient = $stmt->fetch();
    if (!$recipient || !$recipient['email']) {
        return;
    }

    $cc = $ccManager ? team_lead_cc_for($userId) : [];

    $subject = 'Task Manager: ' . mb_strimwidth($message, 0, 60, '...');
    $body = render_notification_email('New Notification', $message, 'https://taskmanager.oddtusk.com/dashboard.php');
    send_app_email($recipient['email'], $recipient['name'], $subject, $body, $cc);
}

// Notifies a user they've been assigned/reassigned a task: same in-app
// notification + push as notify_user(), but the email lays out the task's
// details (Project/Title/Department/Priority/Deadline/Description) instead
// of one sentence. $task needs: actor_name, project_name, title,
// department_name, priority, deadline (string or null), description (HTML
// or null). $ccManager behaves exactly as in notify_user().
//
// Self-assignment (actor === recipient) still gets the confirmation email -
// a person assigning a task to themselves wants that in their inbox too -
// but skips the in-app notification badge and push, since there's nothing
// to alert them to that they don't already know, and skips the manager CC
// (nothing to escalate when they assigned it to themselves).
function notify_task_assignment($userId, $taskId, $actorId, $task, $tab = 'my_tasks', $ccManager = false) {
    global $pdo;
    if (!$userId) {
        return;
    }
    $isSelfAssign = (int)$userId === (int)$actorId;

    if (!$isSelfAssign) {
        ensure_notifications_table();
        $message = ($task['actor_name'] ?? 'Someone') . ' assigned you "' . ($task['title'] ?? '') . '".';
        $stmt = $pdo->prepare('INSERT INTO notifications (user_id, task_id, actor_id, tab, message) VALUES (?,?,?,?,?)');
        $stmt->execute([$userId, $taskId, $actorId, $tab, $message]);
    }

    if (defined('MAIL_HOST')) {
        $recStmt = $pdo->prepare('SELECT name, email FROM users WHERE id = ? AND active = 1');
        $recStmt->execute([$userId]);
        $recipient = $recStmt->fetch();
        if ($recipient && $recipient['email']) {
            $cc = (!$isSelfAssign && $ccManager) ? team_lead_cc_for($userId) : [];
            $task['assignee_name'] = $recipient['name'];
            $subject = $isSelfAssign ? 'Task Manager: Task created and assigned to you' : 'Task Manager: New task assigned to you';
            $body = render_task_assignment_email($task, 'https://taskmanager.oddtusk.com/dashboard.php');
            send_app_email($recipient['email'], $recipient['name'], $subject, $body, $cc);
        }
    }

    if (!$isSelfAssign) {
        send_push_notification($userId, $message);
    }
}

// Returns the users (id, name, email) who should hear about a leave/WFH
// request, based on the applicant's place in the approval chain:
//   Executive  -> their Team Lead (reports_to, role=manager) + every Hr + every Founder
//   Team Lead  -> every Hr + every Founder
//   Hr         -> every Founder
//   Founder    -> nobody (top of the chain, nothing to notify)
// "Hr" vs "Founder" among role=admin users is decided by designation (same
// rule as users.php's role-label helper: designation starting with "hr" is
// Hr, anything else is Founder). Always excludes the applicant themself and
// inactive users, and never returns a duplicate.
function leave_request_recipients($pdo, $applicantId) {
    $appStmt = $pdo->prepare('SELECT id, role, reports_to FROM users WHERE id = ?');
    $appStmt->execute([$applicantId]);
    $applicant = $appStmt->fetch();
    if (!$applicant) {
        return [];
    }

    $recipients = [];
    $addUser = function ($row) use (&$recipients, $applicantId) {
        if ($row && $row['id'] && (int)$row['id'] !== (int)$applicantId) {
            $recipients[(int)$row['id']] = $row;
        }
    };

    $hrAdmins = $pdo->query("SELECT id, name, email FROM users WHERE role = 'hr' AND active = 1")->fetchAll();
    $founderAdmins = $pdo->query("SELECT id, name, email FROM users WHERE role = 'founder' AND active = 1")->fetchAll();

    if ($applicant['role'] === 'team') {
        if ($applicant['reports_to']) {
            $mgrStmt = $pdo->prepare("SELECT id, name, email FROM users WHERE id = ? AND role = 'manager' AND active = 1");
            $mgrStmt->execute([$applicant['reports_to']]);
            $addUser($mgrStmt->fetch());
        }
        foreach ($hrAdmins as $a) { $addUser($a); }
        foreach ($founderAdmins as $a) { $addUser($a); }
    } elseif ($applicant['role'] === 'manager') {
        foreach ($hrAdmins as $a) { $addUser($a); }
        foreach ($founderAdmins as $a) { $addUser($a); }
    } elseif ($applicant['role'] === 'hr') {
        foreach ($founderAdmins as $a) { $addUser($a); }
        // Founder applying: nobody above them - no recipients.
    }

    return array_values($recipients);
}

// Notifies the right people (per leave_request_recipients()) that a
// leave/WFH/sick/emergency request was submitted - in-app notification +
// push + a direct email to each recipient (no CC chains - every recipient
// gets their own email).
function notify_leave_request($applicantId, $applicantName, $type, $startDate, $endDate, $reasonText) {
    global $pdo;
    $recipients = leave_request_recipients($pdo, $applicantId);
    if (!$recipients) {
        return;
    }

    $labels = ['leave' => 'Leave', 'wfh' => 'WFH', 'sick' => 'Sick Leave', 'emergency' => 'Emergency Leave'];
    $typeLabel = $labels[$type] ?? ucfirst($type);
    $message = $applicantName . ' requested ' . $typeLabel
        . ' (' . date('d M', strtotime($startDate)) . ' - ' . date('d M', strtotime($endDate)) . ').';
    if ($reasonText) {
        $message .= "\nReason: " . $reasonText;
    }

    ensure_notifications_table();
    foreach ($recipients as $r) {
        $stmt = $pdo->prepare('INSERT INTO notifications (user_id, task_id, actor_id, tab, message) VALUES (?,?,?,?,?)');
        $stmt->execute([$r['id'], null, $applicantId, 'leave', $message]);
        send_push_notification($r['id'], $message);

        if (defined('MAIL_HOST') && !empty($r['email'])) {
            $subject = 'Task Manager: ' . $typeLabel . ' request from ' . $applicantName;
            $body = render_notification_email($typeLabel . ' Request', $message, 'https://taskmanager.oddtusk.com/leave.php');
            send_app_email($r['email'], $r['name'], $subject, $body);
        }
    }
}

// Display label for a stored role (same rule users.php's own role_label()
// uses, kept separately there to avoid a name clash).
function user_role_label($role, $designation = '') {
    if ($role === 'founder') return 'Admin';
    if ($role === 'hr') return 'Hr';
    if ($role === 'manager') return 'Team Lead';
    if ($role === 'team' || $role === 'executive') return 'Executive';
    return ucfirst((string) $role);
}

// Returns unread notification counts for a user, split by sidebar tab, e.g.
// ['my_tasks' => 3, 'tasks' => 1, 'leave' => 2]. Used to render nav badges.
function get_unread_counts($userId) {
    global $pdo;
    ensure_notifications_table();
    $stmt = $pdo->prepare('SELECT tab, COUNT(*) AS c FROM notifications WHERE user_id = ? AND is_read = 0 GROUP BY tab');
    $stmt->execute([$userId]);
    $counts = ['my_tasks' => 0, 'tasks' => 0, 'leave' => 0];
    foreach ($stmt->fetchAll() as $row) {
        if (isset($counts[$row['tab']])) {
            $counts[$row['tab']] = (int) $row['c'];
        }
    }
    return $counts;
}

// Returns the distinct task IDs that have an unread notification for this
// user on the given tab - used to highlight which rows in the task list
// got a new comment/completion, right before that tab's badge is cleared.
function get_unread_task_ids($userId, $tab) {
    global $pdo;
    ensure_notifications_table();
    $stmt = $pdo->prepare('SELECT DISTINCT task_id FROM notifications WHERE user_id = ? AND tab = ? AND is_read = 0 AND task_id IS NOT NULL');
    $stmt->execute([$userId, $tab]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

// Marks all of a user's unread notifications on a given tab as read -
// called when that tab's page loads, so the badge clears.
function mark_tab_read($userId, $tab) {
    global $pdo;
    ensure_notifications_table();
    $stmt = $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND tab = ? AND is_read = 0');
    $stmt->execute([$userId, $tab]);
}

function current_user() {
    return $_SESSION['user'] ?? null;
}

function require_login() {
    if (!current_user()) {
        header('Location: /login.php');
        exit;
    }
}

function require_role($roles) {
    require_login();
    $roles = (array) $roles;
    if (!in_array(current_user()['role'], $roles, true)) {
        http_response_code(403);
        die('You do not have access to this page.');
    }
}

function attempt_login($email, $password) {
    global $pdo;
    $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? AND active = 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if ($user && password_verify($password, $user['password_hash'])) {
        unset($user['password_hash']);
        $_SESSION['user'] = $user;
        return true;
    }
    return false;
}

function logout() {
    $_SESSION = [];
    session_destroy();
}

function h($str) {
    return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
}

// Simplified status set shown to employees (Pending / Processing / Review / Complete).
// Maps onto the richer internal enum so nothing already in the database breaks.
function simple_status_options() {
    return ['todo' => 'Pending', 'in_progress' => 'Processing', 'in_review' => 'Review', 'done' => 'Complete'];
}

function status_label($status) {
    $map = [
        'todo' => 'Pending', 'on_hold' => 'Pending', 'cancelled' => 'Pending',
        'in_progress' => 'Processing', 'changes_requested' => 'Processing',
        'in_review' => 'Review',
        'approved' => 'Complete', 'done' => 'Complete',
    ];
    return $map[$status] ?? ucfirst(str_replace('_', ' ', $status));
}

function status_badge_class($status) {
    $map = [
        'todo' => 'todo', 'on_hold' => 'todo', 'cancelled' => 'todo',
        'in_progress' => 'in_progress', 'changes_requested' => 'in_progress',
        'in_review' => 'in_review',
        'approved' => 'done', 'done' => 'done',
    ];
    return $map[$status] ?? 'todo';
}

// Board view columns, in display order, mapped to the canonical DB status
// each column writes when a card is dropped into it.
function board_columns() {
    return [
        'Pending' => 'todo',
        'Processing' => 'in_progress',
        'Review' => 'in_review',
        'Complete' => 'done',
    ];
}

// A "Team Lead" is simply a user with the manager role, scoped to their own department.
function is_lead($user) {
    return $user['role'] === 'manager';
}

function is_founder_or_hr($user) {
    return in_array($user['role'], ['founder', 'hr'], true);
}

// Self-healing one-time migration: the old combined 'admin' role is split
// into 'founder' and 'hr' (Hr decided by the designation starting "Hr"/"HR" -
// same rule role_label()/user_role_label() already used to DISPLAY the two
// apart) so the Permissions page can give them different access. Cheap to
// call every request - the COUNT returns 0 and it no-ops once migrated.
function ensure_founder_hr_role_split() {
    global $pdo;
    $stillAdmin = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
    if (!$stillAdmin) {
        return;
    }
    try {
        $pdo->exec("ALTER TABLE users MODIFY COLUMN role ENUM('founder','hr','admin','manager','team','client','guest') NOT NULL DEFAULT 'team'");
    } catch (PDOException $e) {
        // Enum already widened (or a real failure) - either way, try the data move below.
    }
    $pdo->exec("UPDATE users SET role = IF(LOWER(LEFT(COALESCE(designation,''),2)) = 'hr', 'hr', 'founder') WHERE role = 'admin'");
}

// Self-healing: role_permissions holds, per role (hr/manager/team) and per
// permission key, whether that role can access a page/feature. Founder is
// never stored here and always has full access - only Hr/Team
// Lead/Executive can be restricted, and only the Founder's Permissions page
// edits this table. Seeds defaults that match the app's original
// behavior exactly, so adding this feature changes nothing until the
// Founder actually unchecks something.
function ensure_role_permissions_table() {
    global $pdo;
    $pdo->exec("CREATE TABLE IF NOT EXISTS role_permissions (
        role VARCHAR(20) NOT NULL,
        perm_key VARCHAR(50) NOT NULL,
        allowed TINYINT(1) NOT NULL DEFAULT 1,
        PRIMARY KEY (role, perm_key)
    )");
    $already = (int) $pdo->query('SELECT COUNT(*) FROM role_permissions')->fetchColumn();
    if (!$already) {
        // [role, perm_key, allowed] - matches what each role could already do
        // before this feature existed.
        $defaults = [
            ['hr', 'assign_task', 1], ['manager', 'assign_task', 1], ['team', 'assign_task', 1],
            ['hr', 'board', 1],       ['manager', 'board', 1],       ['team', 'board', 1],
            ['hr', 'projects', 1],    ['manager', 'projects', 1],    ['team', 'projects', 0],
            ['hr', 'team_tasks', 1],  ['manager', 'team_tasks', 1],  ['team', 'team_tasks', 0],
            ['hr', 'time_tracking', 1], ['manager', 'time_tracking', 1], ['team', 'time_tracking', 1],
            ['hr', 'reports', 1],     ['manager', 'reports', 1],     ['team', 'reports', 1],
            ['hr', 'notes', 1],       ['manager', 'notes', 1],       ['team', 'notes', 1],
            ['hr', 'attendance_report', 1], ['manager', 'attendance_report', 1], ['team', 'attendance_report', 1],
            ['hr', 'manage_users', 1], ['manager', 'manage_users', 0], ['team', 'manage_users', 0],
            ['hr', 'manage_departments', 1], ['manager', 'manage_departments', 0], ['team', 'manage_departments', 0],
        ];
        $stmt = $pdo->prepare('INSERT INTO role_permissions (role, perm_key, allowed) VALUES (?,?,?)');
        foreach ($defaults as $d) {
            $stmt->execute($d);
        }
    }

    // Founder rows added later (so Founder can be shown and controlled in
    // the Permissions page too) - backfill with "allowed" for every key
    // that doesn't already have a founder row, whether this is a brand new
    // table or one that already existed from before Founder was added here.
    $hasFounder = (int) $pdo->query("SELECT COUNT(*) FROM role_permissions WHERE role = 'founder'")->fetchColumn();
    if (!$hasFounder) {
        $insert = $pdo->prepare('INSERT IGNORE INTO role_permissions (role, perm_key, allowed) VALUES (?,?,1)');
        foreach (array_keys(permission_catalog()) as $permKey) {
            $insert->execute(['founder', $permKey]);
        }
    }
}

// The canonical list of controllable permissions: perm_key => display label.
// Shown as the rows of the Founder-only Permissions page.
function permission_catalog() {
    return [
        'assign_task' => 'Assign Task',
        'board' => 'Board',
        'projects' => 'Projects',
        'team_tasks' => 'Team Tasks',
        'time_tracking' => 'Time Tracking',
        'reports' => 'Reports',
        'notes' => 'Notes',
        'attendance_report' => 'Attendance Report',
        'manage_users' => 'Team Members (add/edit/delete)',
        'manage_departments' => 'Departments',
    ];
}

// Whether $user can access $permKey. Founder, Hr, Team Lead and Executive
// are all looked up in role_permissions, so the Founder can control their
// own access too (the Permissions page itself stays open to Founder no
// matter what, via a direct role check, so this can't lock them out of
// undoing a mistake). Missing row defaults to allowed (fails open rather
// than silently locking out a key that hasn't been seeded yet).
function user_can($user, $permKey) {
    global $pdo;
    ensure_role_permissions_table();
    $stmt = $pdo->prepare('SELECT allowed FROM role_permissions WHERE role = ? AND perm_key = ?');
    $stmt->execute([$user['role'] ?? '', $permKey]);
    $val = $stmt->fetchColumn();
    return $val === false ? true : (bool) $val;
}

// Like require_role(), but checks the Founder-controlled permission table
// instead of a fixed role list. Founder always passes.
function require_permission($permKey) {
    require_login();
    if (!user_can(current_user(), $permKey)) {
        http_response_code(403);
        die('You do not have access to this page.');
    }
}

// Keeps only a small set of formatting tags from the description rich-text editor
// (bold/italic/underline/lists), and strips every attribute from what's left, so a
// tampered form post can't smuggle in a script or an event handler.
function sanitize_rich_text($html) {
    $allowed = '<b><i><u><strong><em><ul><ol><li><br><p><div>';
    $html = strip_tags($html ?? '', $allowed);
    $html = preg_replace('/<([a-zA-Z0-9]+)[^>]*>/', '<$1>', $html);
    return trim($html);
}

// File extensions we never allow onto the server, since uploads/ is inside the web root.
function blocked_upload_extensions() {
    return ['php','phtml','php3','php4','php5','php7','pht','phar','cgi','pl','py','sh','exe','bat','cmd','dll','so','htaccess'];
}

// Saves an uploaded file (if any) against a task. Silently does nothing if no file
// was chosen. Returns false on a real error (bad extension, move failure).
function save_task_attachment($taskId, $fileField, $uploaderId) {
    global $pdo;
    if (empty($_FILES[$fileField]) || $_FILES[$fileField]['error'] === UPLOAD_ERR_NO_FILE) {
        return true;
    }
    $file = $_FILES[$fileField];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return false;
    }
    $origName = $file['name'];
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    if (in_array($ext, blocked_upload_extensions(), true)) {
        return false;
    }
    $uploadDir = __DIR__ . '/../uploads/tasks';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }
    $storedName = bin2hex(random_bytes(16)) . ($ext ? '.' . $ext : '');
    if (!move_uploaded_file($file['tmp_name'], $uploadDir . '/' . $storedName)) {
        return false;
    }
    $stmt = $pdo->prepare('INSERT INTO attachments (task_id, original_name, stored_name, uploaded_by) VALUES (?,?,?,?)');
    $stmt->execute([$taskId, $origName, $storedName, $uploaderId]);
    return true;
}

// Self-healing: add the avatar column (path under /uploads/avatars/,
// relative to site root) the first time it's needed.
function ensure_user_avatar_column() {
    global $pdo;
    try {
        $pdo->exec("ALTER TABLE users ADD COLUMN avatar VARCHAR(255) DEFAULT NULL");
    } catch (PDOException $e) {
        // Column already exists - fine.
    }
}

// Renders a user's avatar as an <img> if they've uploaded one, otherwise
// falls back to the existing initials-circle look. $sizePx controls both
// the circle's diameter and (for initials) its font size proportionally.
function user_avatar_html($user, $sizePx = 36) {
    $name = $user['name'] ?? '';
    $initial = $name !== '' ? strtoupper(substr($name, 0, 1)) : '?';
    if (!empty($user['avatar']) && is_file(__DIR__ . '/../uploads/avatars/' . basename($user['avatar']))) {
        $src = '/uploads/avatars/' . rawurlencode($user['avatar']);
        return '<img src="' . h($src) . '" alt="" class="user-avatar" '
            . 'style="width:' . (int)$sizePx . 'px;height:' . (int)$sizePx . 'px;object-fit:cover;padding:0;">';
    }
    $fontSize = max(12, (int) round($sizePx * 0.4));
    return '<span class="user-avatar" style="width:' . (int)$sizePx . 'px;height:' . (int)$sizePx
        . 'px;font-size:' . $fontSize . 'px;">' . h($initial) . '</span>';
}

// Allowed avatar image extensions and a generous but bounded size limit.
function avatar_upload_limits() {
    return ['extensions' => ['jpg', 'jpeg', 'png', 'gif', 'webp'], 'max_bytes' => 3 * 1024 * 1024];
}

// Saves an uploaded profile picture for $userId (if a file was actually
// chosen), deleting their previous one. Returns true on success/no-file,
// or a string error message to show the user.
function save_user_avatar($userId, $fileField, $oldAvatar) {
    global $pdo;
    if (empty($_FILES[$fileField]) || $_FILES[$fileField]['error'] === UPLOAD_ERR_NO_FILE) {
        return true;
    }
    $file = $_FILES[$fileField];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return 'Upload failed, please try again.';
    }
    $limits = avatar_upload_limits();
    if ($file['size'] > $limits['max_bytes']) {
        return 'Image is too large (max 3 MB).';
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $limits['extensions'], true) || @getimagesize($file['tmp_name']) === false) {
        return 'Please upload a JPG, PNG, GIF or WEBP image.';
    }
    $uploadDir = __DIR__ . '/../uploads/avatars';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }
    $storedName = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $uploadDir . '/' . $storedName)) {
        return 'Could not save the image, please try again.';
    }
    $pdo->prepare('UPDATE users SET avatar = ? WHERE id = ?')->execute([$storedName, $userId]);
    if ($oldAvatar) {
        @unlink($uploadDir . '/' . basename($oldAvatar));
    }
    return true;
}

// Statuses the UI shows to the user as "Processing".
function is_processing_status($status) {
    return in_array($status, ['in_progress', 'changes_requested'], true);
}

// Self-healing: give tasks the columns needed to auto-track time spent
// "Processing", split into time spent before vs after the due date.
function ensure_task_time_columns() {
    global $pdo;
    try {
        $pdo->exec("ALTER TABLE tasks ADD COLUMN processing_since DATETIME DEFAULT NULL");
    } catch (PDOException $e) {
    }
    try {
        $pdo->exec("ALTER TABLE tasks ADD COLUMN worked_seconds INT NOT NULL DEFAULT 0");
    } catch (PDOException $e) {
    }
    try {
        $pdo->exec("ALTER TABLE tasks ADD COLUMN overdue_seconds INT NOT NULL DEFAULT 0");
    } catch (PDOException $e) {
    }
    // Backfill: a task that was already "Processing" before this feature
    // existed never got its clock started (apply_task_status_timer() only
    // fires on a status change), so it would otherwise sit at 0 worked/
    // overdue seconds forever. Start its clock now - from this point on its
    // overdue time (if it's already past due) will show up correctly.
    $pdo->exec("UPDATE tasks SET processing_since = NOW()
        WHERE status IN ('in_progress', 'changes_requested') AND processing_since IS NULL");
}

// Self-healing: a day-by-day ledger of tracked time, so anyone can look up
// "how many working hours / overdue hours on this date" or "in this month" -
// not just the lifetime total sitting on the tasks row.
function ensure_task_time_log_table() {
    global $pdo;
    $pdo->exec("CREATE TABLE IF NOT EXISTS task_time_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        task_id INT NOT NULL,
        user_id INT NOT NULL,
        log_date DATE NOT NULL,
        worked_seconds INT NOT NULL DEFAULT 0,
        overdue_seconds INT NOT NULL DEFAULT 0,
        UNIQUE KEY uniq_task_user_date (task_id, user_id, log_date)
    )");
}

// Splits the interval [$start, $end) (unix timestamps) into one chunk per
// calendar day, splits each day's chunk into worked vs overdue seconds at
// $due (same rule as the lifetime split: before due = worked, after =
// overdue), and adds each day's portion onto task_time_log - so a task left
// "Processing" across midnight (or across its due date) banks correctly
// under every day and bucket it actually spans.
function log_task_time_by_day($taskId, $userId, $start, $end, $due) {
    global $pdo;
    ensure_task_time_log_table();
    if ($end <= $start) return;
    $stmt = $pdo->prepare('INSERT INTO task_time_log (task_id, user_id, log_date, worked_seconds, overdue_seconds) VALUES (?,?,?,?,?)
        ON DUPLICATE KEY UPDATE worked_seconds = worked_seconds + VALUES(worked_seconds), overdue_seconds = overdue_seconds + VALUES(overdue_seconds)');

    $cursor = $start;
    while ($cursor < $end) {
        $dayEnd = strtotime('+1 day', strtotime(date('Y-m-d 00:00:00', $cursor)));
        $chunkEnd = min($end, $dayEnd);
        $worked = 0;
        $overdue = 0;
        if ($due === null || $due >= $chunkEnd) {
            $worked = $chunkEnd - $cursor;
        } elseif ($due <= $cursor) {
            $overdue = $chunkEnd - $cursor;
        } else {
            $worked = $due - $cursor;
            $overdue = $chunkEnd - $due;
        }
        if ($worked > 0 || $overdue > 0) {
            $stmt->execute([$taskId, $userId, date('Y-m-d', $cursor), $worked, $overdue]);
        }
        $cursor = $chunkEnd;
    }
}

// Call this right after any UPDATE tasks SET status = ?. Starts the task's
// processing clock when it enters a "Processing" status, and when it
// leaves one - whether because it moved on, or someone switched to working
// a different task instead - banks the elapsed time, split at the task's
// due_date so time spent before the deadline counts as worked_seconds and
// time spent after it counts as overdue_seconds (both the lifetime total on
// the task, and the day-by-day log used for date/month reports).
function apply_task_status_timer($taskId, $oldStatus, $newStatus) {
    global $pdo;
    ensure_task_time_columns();
    $wasProcessing = is_processing_status($oldStatus);
    $isProcessing = is_processing_status($newStatus);
    if ($wasProcessing === $isProcessing) {
        return; // no edge: still processing, or still not processing
    }
    if ($isProcessing) {
        $pdo->prepare('UPDATE tasks SET processing_since = NOW() WHERE id = ?')->execute([$taskId]);
        return;
    }
    // Leaving a processing status - bank the elapsed time.
    $stmt = $pdo->prepare('SELECT processing_since, due_date, assignee_id FROM tasks WHERE id = ?');
    $stmt->execute([$taskId]);
    $row = $stmt->fetch();
    if (!$row || !$row['processing_since']) {
        return;
    }
    $start = strtotime($row['processing_since']);
    $now = time();
    $due = $row['due_date'] ? strtotime($row['due_date']) : null;
    if ($due === null || $due >= $now) {
        $worked = max(0, $now - $start);
        $overdue = 0;
    } elseif ($due <= $start) {
        $worked = 0;
        $overdue = max(0, $now - $start);
    } else {
        $worked = max(0, $due - $start);
        $overdue = max(0, $now - $due);
    }
    $pdo->prepare('UPDATE tasks SET processing_since = NULL, worked_seconds = worked_seconds + ?, overdue_seconds = overdue_seconds + ? WHERE id = ?')
        ->execute([$worked, $overdue, $taskId]);
    if ($row['assignee_id']) {
        log_task_time_by_day($taskId, (int) $row['assignee_id'], $start, $now, $due);
    }
}

// Self-healing: create the attendance table the first time it's needed,
// so this feature doesn't require a manual schema.sql re-import on the live DB.
function ensure_attendance_table() {
    global $pdo;
    $pdo->exec("CREATE TABLE IF NOT EXISTS attendance (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        date DATE NOT NULL,
        clock_in DATETIME DEFAULT NULL,
        clock_out DATETIME DEFAULT NULL,
        mode ENUM('office','remote') NOT NULL DEFAULT 'office',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_user_date (user_id, date)
    )");
    // Self-heal: allow more than one punch in/out session per day (e.g. an
    // accidental punch-out followed by punching back in) - drop the old
    // one-row-per-day constraint.
    try {
        $pdo->exec("ALTER TABLE attendance DROP INDEX uniq_user_date");
    } catch (PDOException $e) {
        // Already dropped (or never existed on a fresh install) - ignore.
    }
}

// Is $user currently on an open punch-in session (clocked in, not yet out)?
// Returns the open attendance row, or null.
function current_open_attendance($user) {
    global $pdo;
    ensure_attendance_table();
    $stmt = $pdo->prepare('SELECT * FROM attendance WHERE user_id = ? AND clock_in IS NOT NULL AND clock_out IS NULL ORDER BY clock_in DESC LIMIT 1');
    $stmt->execute([$user['id']]);
    return $stmt->fetch() ?: null;
}

// Whether $user has punched in at all today (used to decide whether to show
// the once-a-day Punch In popup).
function has_punched_in_today($user) {
    global $pdo;
    ensure_attendance_table();
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM attendance WHERE user_id = ? AND date = CURDATE() AND clock_in IS NOT NULL');
    $stmt->execute([$user['id']]);
    return (int) $stmt->fetchColumn() > 0;
}

// Self-healing: create the leave_requests table the first time it's needed,
// so this feature doesn't require a manual schema.sql re-import on the live DB.
function ensure_leave_requests_table() {
    global $pdo;
    $pdo->exec("CREATE TABLE IF NOT EXISTS leave_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        type ENUM('leave','wfh','sick','emergency','cl','sl','pl') NOT NULL,
        start_date DATE NOT NULL,
        end_date DATE NOT NULL,
        reason TEXT DEFAULT NULL,
        status ENUM('pending','approved','declined') NOT NULL DEFAULT 'pending',
        decided_by INT DEFAULT NULL,
        decided_at DATETIME DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX (user_id, status),
        INDEX (status)
    )");
    // Self-heal an older install whose `type` column is missing newer
    // request types - widen it to the current full set.
    try {
        $pdo->exec("ALTER TABLE leave_requests MODIFY COLUMN type ENUM('leave','wfh','sick','emergency','cl','sl','pl') NOT NULL");
    } catch (PDOException $e) {
        // Already up to date (or column doesn't support widening right now) - ignore.
    }
}

// Self-healing: create the leave_type_limits table the first time it's
// needed, and seed it with the standard annual entitlements (CL 6, SL 6,
// PL 12, WFH 24 per year) if it's empty. Founder/Hr can change these numbers
// later (see leave.php's "Leave Type Limits" card) without a code change.
function ensure_leave_type_limits_table() {
    global $pdo;
    $pdo->exec("CREATE TABLE IF NOT EXISTS leave_type_limits (
        type VARCHAR(20) PRIMARY KEY,
        full_name VARCHAR(100) NOT NULL,
        annual_limit INT NOT NULL,
        updated_by INT DEFAULT NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");
    $count = (int) $pdo->query('SELECT COUNT(*) c FROM leave_type_limits')->fetch()['c'];
    if ($count === 0) {
        $seed = $pdo->prepare('INSERT INTO leave_type_limits (type, full_name, annual_limit) VALUES (?,?,?)');
        $seed->execute(['cl', 'Casual Leave', 6]);
        $seed->execute(['sl', 'Sick Leave', 6]);
        $seed->execute(['pl', 'Paid Leave', 12]);
        $seed->execute(['wfh', 'Work From Home', 24]);
    }
}

// Returns [type => ['full_name' => ..., 'annual_limit' => ...]] for every
// leave type that has a yearly limit set (currently CL/SL/PL/WFH).
function get_leave_type_limits() {
    global $pdo;
    ensure_leave_type_limits_table();
    $rows = $pdo->query('SELECT type, full_name, annual_limit FROM leave_type_limits ORDER BY FIELD(type, "cl","sl","pl","wfh")')->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $out[$r['type']] = ['full_name' => $r['full_name'], 'annual_limit' => (int) $r['annual_limit']];
    }
    return $out;
}

// CL only: any CL a person didn't use in $year-1 carries forward and tops
// up their CL limit for $year - it's a one-year carry (it lapses after
// that, it doesn't keep stacking across multiple years). SL, PL and WFH
// never carry forward - unused days in those just expire at year end.
// Uses the CL limit as it stands today for the prior year's entitlement,
// since there's no historical record of what the limit was back then.
function leave_cl_carry_forward($pdo, $userId, $year) {
    $limits = get_leave_type_limits();
    if (!isset($limits['cl'])) {
        return 0;
    }
    $prevYearLimit = (int) $limits['cl']['annual_limit'];
    $usedPrevYear = leave_days_used_in_year($pdo, $userId, 'cl', $year - 1);
    return max(0, $prevYearLimit - $usedPrevYear);
}

// Approved + pending days of $type a user has taken within the given
// calendar year, clipped to the year's bounds - used to show "used X of Y"
// against a leave type's annual limit. Pending is included (not just
// approved) so the balance already reflects what's awaiting a decision,
// which is what the approver needs to see to judge an over-limit request.
function leave_days_used_in_year($pdo, $userId, $type, $year, $excludeRequestId = null) {
    $yearStart = $year . '-01-01';
    $yearEnd = $year . '-12-31';
    $sql = "SELECT COALESCE(SUM(DATEDIFF(LEAST(end_date, ?), GREATEST(start_date, ?)) + 1), 0) AS days
        FROM leave_requests
        WHERE user_id = ? AND type = ? AND status IN ('approved','pending')
          AND start_date <= ? AND end_date >= ?";
    $params = [$yearEnd, $yearStart, $userId, $type, $yearEnd, $yearStart];
    if ($excludeRequestId) {
        $sql .= ' AND id != ?';
        $params[] = $excludeRequestId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetch()['days'];
}

// Self-healing: create the notes table the first time it's needed, so this
// feature doesn't require a manual schema.sql re-import on the live DB.
// Each user's notes are private to them - a personal space for reminders,
// important points, or tasks to self.
// Also self-heals an older install (from before project_id/is_complete
// existed) by adding those columns if they're missing.
function ensure_notes_table() {
    global $pdo;
    $pdo->exec("CREATE TABLE IF NOT EXISTS notes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        project_id INT DEFAULT NULL,
        title VARCHAR(255) DEFAULT NULL,
        content TEXT NOT NULL,
        is_important TINYINT(1) NOT NULL DEFAULT 0,
        is_complete TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX (user_id, is_important)
    )");
    try {
        $pdo->exec("ALTER TABLE notes ADD COLUMN project_id INT DEFAULT NULL");
    } catch (PDOException $e) {
        // Column already exists on a fresh install (or genuinely failed) - either way, ignore.
    }
    try {
        $pdo->exec("ALTER TABLE notes ADD COLUMN is_complete TINYINT(1) NOT NULL DEFAULT 0");
    } catch (PDOException $e) {
        // Column already exists on a fresh install (or genuinely failed) - either way, ignore.
    }
}

// Self-healing: create the time_entries table the first time it's needed,
// so this feature doesn't require a manual schema.sql re-import on the live DB.
function ensure_time_entries_table() {
    global $pdo;
    $pdo->exec("CREATE TABLE IF NOT EXISTS time_entries (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        task_id INT DEFAULT NULL,
        project_id INT DEFAULT NULL,
        start_time DATETIME NOT NULL,
        end_time DATETIME DEFAULT NULL,
        duration_seconds INT DEFAULT NULL,
        note VARCHAR(255) DEFAULT NULL,
        status ENUM('draft','submitted','approved') NOT NULL DEFAULT 'draft',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE SET NULL,
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL,
        INDEX (user_id, status),
        INDEX (status)
    )");
}

// Returns the list of user ids (as a flat array) that the given account is
// allowed to see report data for: everyone (admin/founder-HR), just their
// own department (manager/team lead), or just themselves (everyone else).
// Used by reports.php to scope every query by role without repeating the
// same admin/lead/self branching in each query.
function reports_visible_user_ids($pdo, $user) {
    if (is_founder_or_hr($user)) {
        $stmt = $pdo->query('SELECT id FROM users WHERE active = 1');
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
    if (is_lead($user)) {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE active = 1 AND department_id = ?');
        $stmt->execute([$user['department_id']]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
    return [(int) $user['id']];
}

// Self-healing: create the holidays table the first time it's needed,
// so this feature doesn't require a manual schema.sql re-import on the live DB.
function ensure_holidays_table() {
    global $pdo;
    $pdo->exec("CREATE TABLE IF NOT EXISTS holidays (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        date DATE NOT NULL,
        created_by INT DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_date (date),
        FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    )");
}
