(() => {
  'use strict';
  const hero = document.querySelector('.hero');
  const setHdr = () => { if (hero) document.documentElement.style.setProperty('--hdr', Math.round(hero.getBoundingClientRect().top + window.scrollY) + 'px'); };
  setHdr(); window.addEventListener('resize', setHdr); window.addEventListener('load', setHdr);
  const toggle = document.querySelector('.menu-toggle');
  const nav = document.getElementById('main-nav');
  function closeMenu() { nav.classList.remove('open'); toggle.setAttribute('aria-expanded', 'false'); toggle.setAttribute('aria-label', 'Open menu'); }
  toggle.addEventListener('click', () => { const open = toggle.getAttribute('aria-expanded') !== 'true'; nav.classList.toggle('open', open); toggle.setAttribute('aria-expanded', String(open)); toggle.setAttribute('aria-label', open ? 'Close menu' : 'Open menu'); });
  nav.querySelectorAll('a').forEach(a => a.addEventListener('click', closeMenu));
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && nav.classList.contains('open')) { closeMenu(); toggle.focus(); } });
  const preview = /(^|\.)github\.io$/i.test(location.hostname) || location.protocol === 'file:';
  const form = document.getElementById('contact-form');
  const status = document.getElementById('form-status');
  const submit = form.querySelector('button[type=submit]');
  document.getElementById('form-ts').value = String(Math.floor(Date.now() / 1000));
  document.getElementById('preview-notice').hidden = !preview;
  form.addEventListener('submit', async e => {
    e.preventDefault();
    if (!form.reportValidity()) return;
    status.classList.remove('error');
    if (preview) { status.textContent = 'This is the preview site, so the form cannot send yet. Please call (705) 259-2101 to contact the shop.'; return; }
    submit.disabled = true;
    status.textContent = 'Sending your contact request…';
    try {
      const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      const result = await response.json();
      if (!response.ok || !result.ok) throw new Error(result.message || 'The request could not be sent. Please call (705) 259-2101.');
      status.textContent = result.message || 'Your request has been submitted. Please call to confirm any appointment.';
      form.reset();
      document.getElementById('form-ts').value = String(Math.floor(Date.now() / 1000));
    } catch (error) {
      status.classList.add('error');
      status.textContent = error.message && error.message.length < 400 ? error.message : 'The form is unavailable. Your details are still here; please call (705) 259-2101.';
    } finally { submit.disabled = false; }
  });

  // Hide the floating call button while the hero's own call button is visible (it would cover the shop photo).
  const fab = document.querySelector('.floating-call'), heroCall = document.querySelector('.hero-actions .button');
  if (fab && heroCall && 'IntersectionObserver' in window) {
    new IntersectionObserver(([e]) => fab.classList.toggle('is-hidden', e.isIntersecting), { threshold: 0 }).observe(heroCall);
  }
  document.getElementById('year').textContent = String(new Date().getFullYear());
})();