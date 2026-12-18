// Adds the browser's time zone to the address once, so the server can show the visitor's own time too, and keeps a
// focused time on screen. Optional: without this script, or with an unknown zone, the pages work as before.
(function () {
  // Keyboard focus in the swiped day row (narrow screens): the browser leaves a focused time outside the screen, so bring it in.
  document.addEventListener('focusin', function (e) {
    if (e.target.classList && e.target.classList.contains('slot')) e.target.scrollIntoView({ inline: 'nearest', block: 'nearest' });
  });
  var s = document.currentScript;
  if (!s || !s.dataset.ask) return;
  var zone;
  try { zone = Intl.DateTimeFormat().resolvedOptions().timeZone; } catch (e) { return; }
  if (!zone || zone === s.dataset.home) return;
  var url = new URL(location.href);
  if (url.searchParams.has('tz')) return;
  url.searchParams.set('tz', zone);
  location.replace(url.toString());
})();
