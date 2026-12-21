/* Boost CMS site helper: lets visitors close the announcement banner.
   It stays closed for the visit, and comes back if the message changes. */
(function () {
  var b = document.querySelector('.cms-banner');
  if (!b || b.hidden) return;
  var key = 'cmsBannerClosed', msg = (b.textContent || '').replace(/\s+/g, ' ').trim();
  try { if (sessionStorage.getItem(key) === msg) { b.hidden = true; return; } } catch (e) {}
  var c = b.querySelector('.cms-banner__close');
  if (c) c.addEventListener('click', function () {
    b.hidden = true;
    try { sessionStorage.setItem(key, msg); } catch (e) {}
  });
})();
