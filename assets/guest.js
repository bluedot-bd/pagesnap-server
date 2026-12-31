/* Page Snap Server — small enhancements for the server-rendered public pages
   (share links and error pages): light/dark/system theme and dismissible
   messages. The admin app itself is the React bundle in assets/ui/. */
(function () {
  'use strict';
  var doc = document;
  var theme = window.__pagesnapTheme || { key: 'pagesnap-theme', pref: 'system' };
  var mq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

  function applyTheme(pref) {
    var dark = pref === 'dark' || (pref === 'system' && mq && mq.matches);
    doc.documentElement.classList.toggle('dark', dark);
    doc.documentElement.style.colorScheme = dark ? 'dark' : 'light';
    Array.prototype.forEach.call(doc.querySelectorAll('[data-theme-set]'), function (btn) {
      var active = btn.getAttribute('data-theme-set') === pref;
      btn.classList.toggle('is-active', active);
      btn.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
  }

  Array.prototype.forEach.call(doc.querySelectorAll('[data-theme-set]'), function (btn) {
    btn.addEventListener('click', function () {
      var pref = btn.getAttribute('data-theme-set');
      theme.pref = pref;
      try {
        window.localStorage.setItem(theme.key, pref);
      } catch (e) {}
      applyTheme(pref);
    });
  });
  applyTheme(theme.pref);
  if (mq && mq.addEventListener) {
    mq.addEventListener('change', function () {
      if (theme.pref === 'system') applyTheme('system');
    });
  }

  doc.addEventListener('click', function (event) {
    var btn = event.target.closest ? event.target.closest('[data-dismiss]') : null;
    if (!btn) return;
    var alert = btn.closest('.alert');
    if (alert && alert.parentNode) alert.parentNode.removeChild(alert);
  });

  Array.prototype.forEach.call(doc.querySelectorAll('time[datetime]'), function (el) {
    var date = new Date(el.getAttribute('datetime'));
    if (isNaN(date.getTime())) return;
    var absolute = date.toLocaleString(undefined, { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    el.title = absolute;
    if (el.getAttribute('data-format') === 'absolute') el.textContent = absolute;
  });
})();
