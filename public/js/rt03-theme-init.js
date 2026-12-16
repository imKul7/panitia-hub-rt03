(function () {
  var KEY = 'rt03.theme.preference';
  var pref = 'system';
  try {
    var saved = window.localStorage.getItem(KEY);
    if (saved === 'light' || saved === 'dark' || saved === 'system') {
      pref = saved;
    }
  } catch (e) {}

  var prefersDark = false;
  try {
    prefersDark = Boolean(window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
  } catch (e) {}

  var resolved = pref === 'system' ? (prefersDark ? 'dark' : 'light') : pref;
  var root = document.documentElement;
  root.dataset.themePreference = pref;
  root.dataset.theme = resolved;
  root.style.colorScheme = resolved;

  var meta = document.querySelector('meta[name="theme-color"]');
  if (meta) {
    meta.setAttribute('content', resolved === 'dark' ? '#0b1220' : '#f7f6f3');
  }
})();
