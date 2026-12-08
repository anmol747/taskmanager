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
      <span class="brand-logo"><span class="brand-mark">O</span>Task Manager</span>
      <label for="nav-toggle" class="nav-toggle-btn nav-toggle-close" aria-label="Close menu">&times;</label>
    </div>
    <div class="sidebar-section-label">Plan</div>
    <a href="/dashboard.php" class="<?= ($active ?? '') === 'dashboard' ? 'active' : '' ?>">Home</a>
    <a href="/assign_task.php" class="<?= ($active ?? '') === 'assign_task' ? 'active' : '' ?>">Assign Task</a>
    <a href="/my_tasks.php" class="<?= ($active ?? '') === 'my_tasks' ? 'active' : '' ?>">My Tasks<?php if ($nav_badge_counts['my_tasks'] > 0): ?> <span class="nav-badge" id="nav-badge-my_tasks"><?= (int)$nav_badge_counts['my_tasks'] ?></span><?php endif; ?></a>
    <a href="/board.php" class="<?= ($active ?? '') === 'board' ? 'active' : '' ?>">Board</a>
    <a href="/projects.php" class="<?= ($active ?? '') === 'projects' ? 'active' : '' ?>">Projects</a>
    <?php if (in_array($u['role'], ['admin', 'manager'], true)): ?>
    <a href="/tasks.php" class="<?= ($active ?? '') === 'tasks' ? 'active' : '' ?>">Team Tasks<?php if ($nav_badge_counts['tasks'] > 0): ?> <span class="nav-badge" id="nav-badge-tasks"><?= (int)$nav_badge_counts['tasks'] ?></span><?php endif; ?></a>
    <?php endif; ?>
    <a href="/time_tracking.php" class="<?= ($active ?? '') === 'time_tracking' ? 'active' : '' ?>">Time Tracking</a>

    <div class="sidebar-section-label">Attendance</div>
    <a href="/attendance.php" class="<?= ($active ?? '') === 'attendance' ? 'active' : '' ?>">Attendance</a>
    <a href="/leave.php" class="<?= ($active ?? '') === 'leave' ? 'active' : '' ?>">Leave / WFH</a>
    <a href="/reports.php" class="<?= ($active ?? '') === 'reports' ? 'active' : '' ?>">Reports</a>

    <?php if ($u['role'] === 'admin'): ?>
    <div class="sidebar-section-label">Admin</div>
    <a href="/users.php" class="<?= ($active ?? '') === 'users' ? 'active' : '' ?>">Team Members</a>
    <a href="/departments.php" class="<?= ($active ?? '') === 'departments' ? 'active' : '' ?>">Departments</a>
    <?php endif; ?>

    <div class="sidebar-section-label">Account</div>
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
        <h2><span class="topbar-breadcrumb">Task Manager<span class="topbar-breadcrumb-sep">/</span></span><?= h($page_title ?? '') ?></h2>
      </div>
      <div class="topbar-search">
        <input type="text" id="global-search-input" placeholder="Search employees, projects, tasks…" autocomplete="off">
        <div id="global-search-results" class="global-search-results" style="display:none;"></div>
      </div>
      <div class="topbar-user">
        <button type="button" id="enable-push-btn" class="btn-enable-push" title="Enable notifications" style="display:none;">&#128276; Enable notifications</button>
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
    <script>
    (function () {
      var input = document.getElementById('global-search-input');
      var results = document.getElementById('global-search-results');
      if (!input || !results) { return; }
      var debounceTimer = null;
      var hideTimer = null;

      function escapeHtml(str) {
        var div = document.createElement('div');
        div.textContent = str == null ? '' : str;
        return div.innerHTML;
      }

      function renderSection(title, items, buildHref, labelKey, subKey) {
        if (!items || !items.length) { return ''; }
        var html = '<div class="global-search-section"><div class="global-search-section-title">' + title + '</div>';
        items.forEach(function (item) {
          var href = buildHref(item);
          var label = escapeHtml(item[labelKey]);
          var sub = subKey && item[subKey] ? '<span class="global-search-sub">' + escapeHtml(item[subKey]) + '</span>' : '';
          if (href) {
            html += '<a class="global-search-row" href="' + href + '">' + label + sub + '</a>';
          } else {
            html += '<div class="global-search-row global-search-row-plain">' + label + sub + '</div>';
          }
        });
        html += '</div>';
        return html;
      }

      function renderResults(data) {
        var html = '';
        html += renderSection('Employees', data.employees, function (e) { return '/employee.php?id=' + encodeURIComponent(e.id); }, 'name', 'designation');
        html += renderSection('Projects', data.projects, function () { return null; }, 'name');
        html += renderSection('Tasks', data.tasks, function (t) { return '/task_view.php?id=' + encodeURIComponent(t.id); }, 'title');
        if (!html) {
          html = '<div class="global-search-empty">No results</div>';
        }
        results.innerHTML = html;
        results.style.display = 'block';
      }

      function hideResults() {
        results.style.display = 'none';
      }

      input.addEventListener('input', function () {
        var q = input.value.trim();
        clearTimeout(debounceTimer);
        if (q.length < 2) {
          hideResults();
          return;
        }
        debounceTimer = setTimeout(function () {
          fetch('/search.php?q=' + encodeURIComponent(q))
            .then(function (res) { return res.json(); })
            .then(function (data) { renderResults(data); })
            .catch(function () { hideResults(); });
        }, 250);
      });

      input.addEventListener('focus', function () {
        if (input.value.trim().length >= 2 && results.innerHTML) {
          results.style.display = 'block';
        }
      });

      input.addEventListener('blur', function () {
        hideTimer = setTimeout(hideResults, 150);
      });

      results.addEventListener('mousedown', function () {
        clearTimeout(hideTimer);
      });

      input.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
          hideResults();
          input.blur();
        }
      });
    })();
    </script>

    <script>
    (function () {
      // Browser push notifications: register the service worker and show an
      // "Enable notifications" button when it's safe/useful to ask - never
      // auto-prompts the browser permission dialog without a click, since
      // that's often blocked and is a bad first impression anyway.
      var VAPID_PUBLIC_KEY = <?= json_encode(defined('VAPID_PUBLIC_KEY') ? VAPID_PUBLIC_KEY : '') ?>;
      var btn = document.getElementById('enable-push-btn');

      function urlBase64ToUint8Array(base64String) {
        var padding = '='.repeat((4 - (base64String.length % 4)) % 4);
        var base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        var rawData = window.atob(base64);
        var outputArray = new Uint8Array(rawData.length);
        for (var i = 0; i < rawData.length; i++) {
          outputArray[i] = rawData.charCodeAt(i);
        }
        return outputArray;
      }

      function subscribe(registration) {
        registration.pushManager.subscribe({
          userVisibleOnly: true,
          applicationServerKey: urlBase64ToUint8Array(VAPID_PUBLIC_KEY),
        }).then(function (subscription) {
          return fetch('/push_subscribe.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(subscription),
          });
        }).then(function () {
          if (btn) { btn.style.display = 'none'; }
        }).catch(function (err) {
          console.error('Push subscribe failed', err);
        });
      }

      if (!VAPID_PUBLIC_KEY || !('serviceWorker' in navigator) || !('PushManager' in window)) {
        return;
      }

      navigator.serviceWorker.register('/sw.js').then(function (registration) {
        if (Notification.permission === 'granted') {
          registration.pushManager.getSubscription().then(function (existing) {
            if (!existing) { subscribe(registration); }
          });
        } else if (Notification.permission === 'default' && btn) {
          btn.style.display = 'inline-flex';
          btn.addEventListener('click', function () {
            Notification.requestPermission().then(function (permission) {
              if (permission === 'granted') {
                subscribe(registration);
              } else {
                btn.style.display = 'none';
              }
            });
          });
        }
      }).catch(function (err) {
        console.error('Service worker registration failed', err);
      });
    })();
    </script>
