<?php
// Expects $page_title and $active to be set before including this file.
require_once __DIR__ . '/auth.php';
require_login();
$u = current_user();

// Punch In popup: shown once a day, the first time this user loads any
// page, if they haven't punched in at all today yet.
$showPunchInPopup = !has_punched_in_today($u);
$openAttendance = current_open_attendance($u);

// Opening "My Tasks" or "Team Tasks": grab which tasks had new activity
// (so the page can highlight those rows), then clear that tab's badge.
$newly_notified_task_ids = [];
if (($active ?? '') === 'my_tasks') {
    $newly_notified_task_ids = get_unread_task_ids($u['id'], 'my_tasks');
    mark_tab_read($u['id'], 'my_tasks');
} elseif (($active ?? '') === 'tasks') {
    $newly_notified_task_ids = get_unread_task_ids($u['id'], 'tasks');
    mark_tab_read($u['id'], 'tasks');
} elseif (($active ?? '') === 'leave') {
    mark_tab_read($u['id'], 'leave');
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
<link rel="icon" type="image/png" sizes="32x32" href="/assets/img/favicon-32.png">
<link rel="apple-touch-icon" href="/assets/img/favicon-180.png">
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
      <span class="brand-logo"><img src="/assets/img/logo.png?v=2" alt="Task Manager">Task Manager</span>
      <label for="nav-toggle" class="nav-toggle-btn nav-toggle-close" aria-label="Close menu">&times;</label>
    </div>
    <div class="sidebar-section-label">Plan</div>
    <a href="/dashboard.php" class="<?= ($active ?? '') === 'dashboard' ? 'active' : '' ?>">Home</a>
    <?php if (user_can($u, 'assign_task')): ?>
    <a href="/assign_task.php" class="<?= ($active ?? '') === 'assign_task' ? 'active' : '' ?>">Assign Task</a>
    <?php endif; ?>
    <a href="/my_tasks.php" class="<?= ($active ?? '') === 'my_tasks' ? 'active' : '' ?>">My Tasks<?php if ($nav_badge_counts['my_tasks'] > 0): ?> <span class="nav-badge" id="nav-badge-my_tasks"><?= (int)$nav_badge_counts['my_tasks'] ?></span><?php endif; ?></a>
    <?php if (user_can($u, 'board')): ?>
    <a href="/board.php" class="<?= ($active ?? '') === 'board' ? 'active' : '' ?>">Board</a>
    <?php endif; ?>
    <?php if (user_can($u, 'projects')): ?>
    <a href="/projects.php" class="<?= ($active ?? '') === 'projects' ? 'active' : '' ?>">Projects</a>
    <?php endif; ?>
    <?php if (user_can($u, 'team_tasks')): ?>
    <a href="/tasks.php" class="<?= ($active ?? '') === 'tasks' ? 'active' : '' ?>">Team Tasks<?php if ($nav_badge_counts['tasks'] > 0): ?> <span class="nav-badge" id="nav-badge-tasks"><?= (int)$nav_badge_counts['tasks'] ?></span><?php endif; ?></a>
    <?php endif; ?>
    <a href="/task_completed.php" class="<?= ($active ?? '') === 'task_completed' ? 'active' : '' ?>">Task Completed</a>
    <?php if (user_can($u, 'time_tracking')): ?>
    <a href="/time_tracking.php" class="<?= ($active ?? '') === 'time_tracking' ? 'active' : '' ?>">Time Tracking</a>
    <?php endif; ?>
    <?php if (user_can($u, 'reports')): ?>
    <a href="/reports.php" class="<?= ($active ?? '') === 'reports' ? 'active' : '' ?>">Reports</a>
    <?php endif; ?>
    <?php if (user_can($u, 'notes')): ?>
    <a href="/notes.php" class="<?= ($active ?? '') === 'notes' ? 'active' : '' ?>">Notes</a>
    <?php endif; ?>

    <div class="sidebar-section-label">Attendance</div>
    <a href="/attendance.php" class="<?= ($active ?? '') === 'attendance' ? 'active' : '' ?>">Attendance</a>
    <a href="/leave.php" class="<?= ($active ?? '') === 'leave' ? 'active' : '' ?>">Leave / WFH<?php if ($nav_badge_counts['leave'] > 0): ?> <span class="nav-badge" id="nav-badge-leave"><?= (int)$nav_badge_counts['leave'] ?></span><?php endif; ?></a>
    <?php if (user_can($u, 'attendance_report')): ?>
    <a href="/attendance_report.php" class="<?= ($active ?? '') === 'attendance_report' ? 'active' : '' ?>">Attendance Report</a>
    <?php endif; ?>

    <?php if (is_founder_or_hr($u)): ?>
    <div class="sidebar-section-label">Admin Panel</div>
    <?php if (user_can($u, 'manage_users')): ?>
    <a href="/users.php" class="<?= ($active ?? '') === 'users' ? 'active' : '' ?>">Team Members</a>
    <?php endif; ?>
    <?php if (user_can($u, 'manage_departments')): ?>
    <a href="/departments.php" class="<?= ($active ?? '') === 'departments' ? 'active' : '' ?>">Departments</a>
    <?php endif; ?>
    <?php if ($u['role'] === 'founder'): ?>
    <a href="/permissions.php" class="<?= ($active ?? '') === 'permissions' ? 'active' : '' ?>">Permissions</a>
    <?php endif; ?>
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
        <label for="nav-toggle" class="nav-toggle-btn" aria-label="Open menu"><?= icon('menu') ?></label>
        <h2><span class="topbar-breadcrumb">Task Manager<span class="topbar-breadcrumb-sep">/</span></span><?= h($page_title ?? '') ?></h2>
      </div>
      <div class="topbar-search">
        <input type="text" id="global-search-input" placeholder="Search employees, projects, tasks…" autocomplete="off">
        <div id="global-search-results" class="global-search-results" style="display:none;"></div>
      </div>
      <div class="topbar-user">
        <label class="push-toggle" id="punch-toggle-wrap" title="Punch in / out">
          <span class="push-toggle-label" id="punch-toggle-label"><?= $openAttendance ? ('Punched in ' . h(date('h:i A', strtotime($openAttendance['clock_in'])))) : 'Punch In' ?></span>
          <span class="push-toggle-switch">
            <input type="checkbox" id="punch-toggle-input" <?= $openAttendance ? 'checked' : '' ?>>
            <span class="push-toggle-slider"></span>
          </span>
        </label>
        <label class="push-toggle" id="push-toggle-wrap" title="Browser notifications" style="display:none;">
          <span class="push-toggle-label"><?= icon('bell') ?> Notifications</span>
          <span class="push-toggle-switch">
            <input type="checkbox" id="push-toggle-input">
            <span class="push-toggle-slider"></span>
          </span>
        </label>
        <div id="push-toast" class="push-toast" style="display:none;"></div>
        <a href="/profile.php" id="profileChipTrigger" class="user-chip" style="text-decoration:none;color:inherit;cursor:pointer;">
          <?= user_avatar_html($u, 36) ?>
          <div class="user-info">
            <span class="user-name"><?= h($u['name']) ?></span>
            <span class="user-role"><?= h($u['designation'] ?: user_role_label($u['role'])) ?></span>
          </div>
        </a>
        <a href="/logout.php" class="btn-logout">Log out</a>
      </div>
    </div>

    <div id="profileOverlay" class="edit-user-overlay">
      <div class="edit-user-modal">
        <h3 style="margin-top:0;">My Profile</h3>
        <div style="display:flex;align-items:center;gap:16px;margin-bottom:10px;">
          <?= user_avatar_html($u, 60) ?>
          <div style="color:#999;font-size:12px;">JPG, PNG, GIF or WEBP, up to 3 MB.</div>
        </div>
        <form method="post" action="/profile.php" enctype="multipart/form-data">
          <input type="hidden" name="return_to" id="profile_return_to">
          <label>Name</label>
          <input type="text" name="name" value="<?= h($u['name']) ?>" required>
          <label>Profile Picture</label>
          <input type="file" name="avatar" accept=".jpg,.jpeg,.png,.gif,.webp">
          <div style="display:flex;gap:10px;margin-top:14px;">
            <button class="btn" type="submit">Save Changes</button>
            <button type="button" class="btn-cancel-edit">Cancel</button>
          </div>
        </form>
      </div>
    </div>
    <script>
    (function () {
      var trigger = document.getElementById('profileChipTrigger');
      var overlay = document.getElementById('profileOverlay');
      var returnTo = document.getElementById('profile_return_to');
      if (trigger && overlay) {
        trigger.addEventListener('click', function (e) {
          e.preventDefault();
          returnTo.value = window.location.pathname + window.location.search;
          overlay.classList.add('open');
        });
        overlay.querySelector('.btn-cancel-edit').addEventListener('click', function () {
          overlay.classList.remove('open');
        });
        overlay.addEventListener('click', function (e) {
          if (e.target === overlay) overlay.classList.remove('open');
        });
        document.addEventListener('keydown', function (e) {
          if (e.key === 'Escape') overlay.classList.remove('open');
        });
      }
    })();
    </script>

    <?php if ($showPunchInPopup && !$openAttendance): ?>
    <div id="punchInOverlay" class="edit-user-overlay open">
      <div class="edit-user-modal" style="text-align:center;position:relative;">
        <button type="button" id="punchInCloseBtn" aria-label="Close" style="position:absolute;top:8px;right:10px;background:none;border:none;font-size:20px;line-height:1;color:#999;cursor:pointer;padding:4px;">&times;</button>
        <h3 style="margin-top:0;">Good day, <?= h(explode(' ', $u['name'])[0]) ?>!</h3>
        <p id="punchInClock" style="font-size:28px;font-weight:bold;margin:10px 0 18px;color:var(--ink);"></p>
        <button class="btn" id="punchInNowBtn" type="button" style="padding:10px 28px;">Punch In</button>
      </div>
    </div>
    <?php endif; ?>

    <script>
    (function () {
      var clockEl = document.getElementById('punchInClock');
      if (clockEl) {
        function tick() {
          clockEl.textContent = new Date().toLocaleTimeString([], {hour:'2-digit', minute:'2-digit', second:'2-digit'});
        }
        tick();
        setInterval(tick, 1000);
      }
      var punchInNowBtn = document.getElementById('punchInNowBtn');
      var punchInOverlay = document.getElementById('punchInOverlay');
      var punchInCloseBtn = document.getElementById('punchInCloseBtn');
      var toggleInput = document.getElementById('punch-toggle-input');
      var toggleLabel = document.getElementById('punch-toggle-label');

      function setPunchedInUI(punchedIn, since) {
        if (toggleInput) toggleInput.checked = punchedIn;
        if (toggleLabel) toggleLabel.textContent = punchedIn ? ('Punched in ' + since) : 'Punch In';
      }

      function doPunch(action) {
        var body = new URLSearchParams({ action: action });
        return fetch('/attendance_punch.php', { method: 'POST', body: body })
          .then(function (r) { return r.json(); })
          .then(function (data) {
            if (data && data.ok) setPunchedInUI(data.punched_in, data.since);
            return data;
          });
      }

      if (punchInNowBtn) {
        punchInNowBtn.addEventListener('click', function () {
          doPunch('punch_in').then(function () {
            if (punchInOverlay) punchInOverlay.classList.remove('open');
          });
        });
      }
      if (punchInCloseBtn) {
        punchInCloseBtn.addEventListener('click', function () {
          if (punchInOverlay) punchInOverlay.classList.remove('open');
        });
      }
      if (toggleInput) {
        toggleInput.addEventListener('change', function () {
          doPunch(toggleInput.checked ? 'punch_in' : 'punch_out');
        });
      }
    })();
    </script>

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
      // Browser push notifications: register the service worker and drive
      // an on/off toggle. Every outcome (on, off, blocked, error) shows a
      // visible toast - this used to fail silently (console.error only),
      // which looked like nothing happened at all.
      var VAPID_PUBLIC_KEY = <?= json_encode(defined('VAPID_PUBLIC_KEY') ? VAPID_PUBLIC_KEY : '') ?>;
      var wrap = document.getElementById('push-toggle-wrap');
      var toggle = document.getElementById('push-toggle-input');
      var toast = document.getElementById('push-toast');
      var toastTimer = null;

      function showToast(message, isError) {
        if (!toast) { return; }
        toast.textContent = message;
        toast.style.background = isError ? '#C9473F' : '#3FA05C';
        toast.style.display = 'block';
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toast.style.display = 'none'; }, 4000);
      }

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

      if (!VAPID_PUBLIC_KEY) {
        // Push isn't configured on the server yet (config/push.php missing
        // or not deployed) - nothing to show, and no point registering a
        // service worker that can't actually subscribe to anything.
        return;
      }
      if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
        if (wrap) {
          wrap.style.display = 'inline-flex';
          wrap.title = 'This browser does not support push notifications';
          toggle.disabled = true;
        }
        return;
      }

      navigator.serviceWorker.register('/sw.js').then(function (registration) {
        if (!wrap) { return; }
        wrap.style.display = 'inline-flex';

        if (Notification.permission === 'denied') {
          toggle.checked = false;
          toggle.disabled = true;
          wrap.title = 'Notifications are blocked for this site in your browser settings';
          return;
        }

        if (Notification.permission === 'granted') {
          registration.pushManager.getSubscription().then(function (existing) {
            toggle.checked = !!existing;
            if (!existing) {
              // Permission was already granted (e.g. from a previous visit)
              // but this specific browser/device was never actually
              // subscribed - subscribe it silently so the toggle's state
              // matches reality.
              subscribeNow(registration, false);
            }
          });
        } else {
          toggle.checked = false;
        }

        toggle.addEventListener('change', function () {
          if (toggle.checked) {
            turnOn(registration);
          } else {
            turnOff(registration);
          }
        });
      }).catch(function (err) {
        showToast('Could not set up notifications: ' + err.message, true);
      });

      function subscribeNow(registration, announce) {
        return registration.pushManager.subscribe({
          userVisibleOnly: true,
          applicationServerKey: urlBase64ToUint8Array(VAPID_PUBLIC_KEY),
        }).then(function (subscription) {
          return fetch('/push_subscribe.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(subscription),
          }).then(function (res) {
            if (!res.ok) { throw new Error('Server rejected the subscription (HTTP ' + res.status + ')'); }
            toggle.checked = true;
            if (announce) { showToast('Notifications turned on.'); }
          });
        }).catch(function (err) {
          toggle.checked = false;
          if (announce) { showToast('Could not turn on notifications: ' + err.message, true); }
        });
      }

      function turnOn(registration) {
        if (Notification.permission === 'denied') {
          toggle.checked = false;
          showToast('Blocked by your browser. Enable notifications for this site in your browser\'s site settings, then try again.', true);
          return;
        }
        if (Notification.permission === 'granted') {
          subscribeNow(registration, true);
          return;
        }
        Notification.requestPermission().then(function (permission) {
          if (permission === 'granted') {
            subscribeNow(registration, true);
          } else {
            toggle.checked = false;
            showToast('Permission was not granted, so notifications stay off.', true);
          }
        });
      }

      function turnOff(registration) {
        registration.pushManager.getSubscription().then(function (subscription) {
          if (!subscription) {
            showToast('Notifications turned off.');
            return;
          }
          var endpoint = subscription.endpoint;
          subscription.unsubscribe().then(function () {
            return fetch('/push_unsubscribe.php', {
              method: 'POST',
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify({ endpoint: endpoint }),
            });
          }).then(function () {
            showToast('Notifications turned off.');
          }).catch(function (err) {
            showToast('Could not turn off notifications: ' + err.message, true);
          });
        });
      }
    })();
    </script>
