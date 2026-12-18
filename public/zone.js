// Adds the browser's time zone to the address once, so the server can show the visitor's own time too.
// Optional: without this script, or with an unknown zone, the pages work as before.
(function () {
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
