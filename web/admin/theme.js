// Applies the saved light/dark choice before the page paints (loaded in <head>, not deferred).
// No saved choice = follow the operating system setting.
(function () {
  try {
    var t = localStorage.getItem('mailroom-theme');
    if (t === 'light' || t === 'dark') document.documentElement.setAttribute('data-theme', t);
  } catch (e) { /* storage unavailable: just follow the system */ }
})();
