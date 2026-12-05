// Subtle GSAP entrance animation for the two app-shell boxes (sidebar + main)
// and a quick stagger on the sidebar nav links / topbar. No-ops gracefully if
// GSAP failed to load (e.g. offline).
document.addEventListener('DOMContentLoaded', function () {
  if (typeof gsap === 'undefined') return;

  var sidebar = document.querySelector('.app-shell .sidebar');
  var main = document.querySelector('.app-shell .main');
  var navLinks = document.querySelectorAll('.sidebar a');
  var topbar = document.querySelector('.topbar');

  var tl = gsap.timeline({ defaults: { ease: 'power3.out' } });

  if (sidebar) {
    tl.from(sidebar, { x: -36, opacity: 0, duration: 0.55 }, 0);
  }
  if (main) {
    tl.from(main, { x: 36, opacity: 0, duration: 0.55 }, 0);
  }
  if (navLinks.length) {
    tl.from(navLinks, { opacity: 0, x: -12, duration: 0.35, stagger: 0.05 }, 0.2);
  }
  if (topbar) {
    tl.from(topbar, { opacity: 0, y: -10, duration: 0.4 }, 0.25);
  }
});
