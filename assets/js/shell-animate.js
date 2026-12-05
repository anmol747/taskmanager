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
