<?php
// Expects $page_title and $active to be set before including this file.
require_once __DIR__ . '/auth.php';
require_login();
$u = current_user();

// Opening "My Tasks" or "Team Tasks": grab which tasks had new activity
// (so the page can highlight those rows), then clear that tab's badge.
$newly_notified_task_ids = [];
if (($active ?? '') === 'my_tasks') {
    $newly_notified_task_ids = get_unread_task_ids($u['id'], 'my_tasks');
    mark_tab_read($u['id'], 'my_tasks');
} elseif (($active ?? '') === 'tasks') {
    $newly_notified_task_ids = get_unread_task_ids($u['id'], 'tasks');
    mark_tab_read($u['id'], 'tasks');
}
$nav_badge_counts = get_unread_counts($u['id']);
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<title><?= h($page_title ?? 'Task Manager') ?> · Task Manager</title>
<link rel="stylesheet" href="/assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?: time() ?>">
<script src="/assets/js/rte.js?v=<?= @filemtime(__DIR__ . '/../assets/js/rte.js') ?: time() ?>" defer></script>
<script src="https://cdn.jsdelivr.net/npm/gsap@3.12.5/dist/gsap.min.js" defer></script>
<script src="/assets/js/shell-animate.js?v=<?= @filemtime(__DIR__ . '/../assets/js/shell-animate.js') ?: time() ?>" defer></script>
</head>
<body>
<input type="checkbox" id="nav-toggle" class="nav-toggle-checkbox">
<div class="app-shell">
  <div class="sidebar">
    <div class="brand">
      <span>Task Manager</span>
      <label for="nav-toggle" class="nav-toggle-btn nav-toggle-close" aria-label="Close menu">&times;</label>
    </div>
    <a href="/dashboard.php" class="<?= ($active ?? '') === 'dashboard' ? 'active' : '' ?>">Home</a>
    <a href="/assign_task.php" class="<?= ($active ?? '') === 'assign_task' ? 'active' : '' ?>">Assign Task</a>
    <a href="/my_tasks.php" class="<?= ($active ?? '') === 'my_tasks' ? 'active' : '' ?>">My Tasks<?php if ($nav_badge_counts['my_tasks'] > 0): ?> <span class="nav-badge" id="nav-badge-my_tasks"><?= (int)$nav_badge_counts['my_tasks'] ?></span><?php endif; ?></a>
    <a href="/board.php" class="<?= ($active ?? '') === 'board' ? 'active' : '' ?>">Board</a>
    <a href="/projects.php" class="<?= ($active ?? '') === 'projects' ? 'active' : '' ?>">Projects</a>
    <?php if (in_array($u['role'], ['admin', 'manager'], true)): ?>
    <a href="/tasks.php" class="<?= ($active ?? '') === 'tasks' ? 'active' : '' ?>">Team Tasks<?php if ($nav_badge_counts['tasks'] > 0): ?> <span class="nav-badge" id="nav-badge-tasks"><?= (int)$nav_badge_counts['tasks'] ?></span><?php endif; ?></a>
    <?php endif; ?>
    <a href="/attendance.php" class="<?= ($active ?? '') === 'attendance' ? 'active' : '' ?>">Attendance</a>
    <a href="/leave.php" class="<?= ($active ?? '') === 'leave' ? 'active' : '' ?>">Leave / WFH</a>
    <?php if ($u['role'] === 'admin'): ?>
    <a href="/users.php" class="<?= ($active ?? '') === 'users' ? 'active' : '' ?>">Team Members</a>
    <a href="/departments.php" class="<?= ($active ?? '') === 'departments' ? 'active' : '' ?>">Departments</a>
    <?php endif; ?>
    <a href="/account.php" class="<?= ($active ?? '') === 'account' ? 'active' : '' ?>">Change Password</a>
  </div>
  <label for="nav-toggle" class="nav-toggle-overlay"></label>
  <div class="main">
    <div class="page-blob page-blob-1"></div>
    <div class="page-blob page-blob-2"></div>
    <div class="page-blob page-blob-3"></div>
    <div class="topbar">
      <div class="topbar-left">
        <label for="nav-toggle" class="nav-toggle-btn" aria-label="Open menu">&#9776;</label>
        <h2><?= h($page_title ?? '') ?></h2>
      </div>
      <div class="topbar-user">
        <div class="user-chip">
          <span class="user-avatar"><?= h(strtoupper(substr($u['name'], 0, 1))) ?></span>
          <div class="user-info">
            <span class="user-name"><?= h($u['name']) ?></span>
            <span class="user-role"><?= h($u['designation'] ?: ucfirst($u['role'])) ?></span>
          </div>
        </div>
        <a href="/logout.php" class="btn-logout">Log out</a>
      </div>
    </div>
