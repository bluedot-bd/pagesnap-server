/* Applies the saved theme before first paint so there is no light/dark flash. */
(function () {
  var KEY = 'pagesnap-theme';
  var pref = 'system';
  try {
    var stored = window.localStorage.getItem(KEY);
    if (stored === 'light' || stored === 'dark' || stored === 'system') pref = stored;
  } catch (e) {}
  var systemDark = false;
  try {
    systemDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
  } catch (e) {}
  var dark = pref === 'dark' || (pref === 'system' && systemDark);
  var root = document.documentElement;
  root.classList.toggle('dark', dark);
  root.style.colorScheme = dark ? 'dark' : 'light';
  window.__pagesnapTheme = { key: KEY, pref: pref };
})();
