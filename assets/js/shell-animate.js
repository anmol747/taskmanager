// Subtle entrance animation for the two app-shell boxes (sidebar + main).
// Safety-first: never animates opacity to 0 on the nav links/text (a stuck
// GSAP tween used to leave the whole sidebar menu invisible), wraps
// everything in try/catch, and force-clears any inline styles shortly after
// so nothing can stay hidden if something goes wrong.
document.addEventListener('DOMContentLoaded', function () {
  try {
    if (typeof gsap === 'undefined') return;

    var sidebar = document.querySelector('.app-shell .sidebar');
    var main = document.querySelector('.app-shell .main');
    var topbar = document.querySelector('.topbar');

    var tl = gsap.timeline({ defaults: { ease: 'power3.out' } });

    if (sidebar) {
      tl.from(sidebar, { x: -36, opacity: 0, duration: 0.55, clearProps: 'all' }, 0);
    }
    if (main) {
      tl.from(main, { x: 36, opacity: 0, duration: 0.55, clearProps: 'all' }, 0);
    }
    if (topbar) {
      tl.from(topbar, { opacity: 0, y: -10, duration: 0.4, clearProps: 'all' }, 0.2);
    }

    // Belt-and-braces: whatever happens with the tween above, make sure
    // nothing is left invisible after a second.
    window.setTimeout(function () {
      [sidebar, main, topbar].forEach(function (el) {
        if (el) gsap.set(el, { clearProps: 'all' });
      });
    }, 1200);
  } catch (e) {
    // Never let an animation failure hide page content.
    var all = document.querySelectorAll('.app-shell .sidebar, .app-shell .main, .topbar, .sidebar a');
    all.forEach(function (el) { el.style.opacity = ''; el.style.transform = ''; });
  }
});

// Sidebar badge counts (task completed / commented on) — polls quietly on
// every page, whatever tab the user is on, and updates the small number
// next to "My Tasks" / "Team Tasks" in place. No popups: the badge itself,
// and opening that tab, is the whole notification.
(function () {
  var TAB_HREFS = { my_tasks: 'my_tasks', tasks: 'tasks', leave: 'leave' };

  function applyCount(tab, count) {
    var link = document.querySelector('.sidebar a[href="/' + (TAB_HREFS[tab] || tab) + '.php"]');
    if (!link) return;
    var badge = document.getElementById('nav-badge-' + tab);
    if (count > 0) {
      if (!badge) {
        badge = document.createElement('span');
        badge.className = 'nav-badge';
        badge.id = 'nav-badge-' + tab;
        link.appendChild(document.createTextNode(' '));
        link.appendChild(badge);
      }
      badge.textContent = count;
    } else if (badge) {
      badge.remove();
    }
  }

  function poll() {
    fetch('/notifications_poll.php', { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (counts) {
        if (!counts) return;
        applyCount('my_tasks', counts.my_tasks || 0);
        applyCount('tasks', counts.tasks || 0);
        applyCount('leave', counts.leave || 0);
      })
      .catch(function () { /* silent — never break the page over a poll failure */ });
  }

  document.addEventListener('DOMContentLoaded', function () {
    setInterval(poll, 15000);
  });
})();
