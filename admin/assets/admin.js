(function () {
  'use strict';
  var form = document.getElementById('editor');

  // Confirm dialogs (history restore)
  document.querySelectorAll('form[data-confirm]').forEach(function (f) {
    f.addEventListener('submit', function (e) { if (!confirm(f.getAttribute('data-confirm'))) e.preventDefault(); });
  });
  if (!form) return;

  var bar = form.querySelector('.savebar');
  var msg = form.querySelector('[data-dirty-msg]');
  var dirty = false, submitting = false;
  function markDirty() {
    if (dirty) return;
    dirty = true;
    bar.classList.add('is-dirty');
    msg.textContent = 'You have unsaved changes';
  }
  form.addEventListener('input', markDirty);
  form.addEventListener('change', markDirty);
  function showError(msg, fieldName) {
    var box = document.getElementById('save-error');
    if (!box) {
      box = document.createElement('div');
      box.id = 'save-error'; box.className = 'flash flash--error save-error'; box.setAttribute('role', 'alert');
      document.body.appendChild(box);
    }
    box.textContent = msg;
    box.hidden = false;
    document.querySelectorAll('.has-error').forEach(function (el) { el.classList.remove('has-error'); });
    var input = fieldName ? form.querySelector('[name="' + fieldName.replace(/"/g, '\\"') + '"]') : null;
    var target = input ? (input.closest('.item') || input.closest('.field')) : null;
    if (target) {
      target.classList.add('has-error');
      target.scrollIntoView({ block: 'center', behavior: 'smooth' });
    }
  }
  function hideError() { var b = document.getElementById('save-error'); if (b) b.hidden = true; }

  // A photo block can't be switched on without a photo: catch it before sending anything
  function precheck() {
    var items = form.querySelectorAll('[data-blocks] .list__items > .item');
    for (var i = 0; i < items.length; i++) {
      var it = items[i], on = it.querySelector('[data-block-on]');
      if (!on || !on.checked) continue;
      var imgs = it.querySelectorAll('.img');
      for (var j = 0; j < imgs.length; j++) {
        var src = imgs[j].querySelector('input[type=hidden][name$="[src]"]');
        var file = imgs[j].querySelector('input[type=file]');
        if (src && src.value.indexOf('data:') === 0 && !(file.files && file.files.length)) {
          var label = it.querySelector('.block__type');
          return { message: 'Please choose a photo for the "' + (label ? label.textContent : 'photo') + '" block, or switch that block off. Nothing has been saved yet, and your changes are still here.', field: file.name };
        }
      }
    }
    return null;
  }

  var btn = form.querySelector('.savebar .btn');
  form.addEventListener('submit', function (e) {
    if (!window.fetch || !window.FormData) { submitting = true; return; }   // old browsers: normal post
    e.preventDefault();
    var bad = precheck();
    if (bad) { showError(bad.message, bad.field); return; }
    hideError();
    btn.disabled = true; btn.textContent = 'Saving…';
    fetch(form.action, { method: 'POST', body: new FormData(form), headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { ok: false, message: 'The server sent an unexpected reply. Nothing was saved, and your changes are still here.' }; }); })
      .then(function (res) {
        if (res.ok) { submitting = true; dirty = false; window.location.href = './'; return; }
        btn.disabled = false; btn.textContent = 'Save & publish';
        showError(res.message || 'Nothing was saved.', res.field || '');
      })
      .catch(function () {
        btn.disabled = false; btn.textContent = 'Save & publish';
        showError('Couldn\'t reach the website. Check your internet connection and press Save again. Your changes are still here.');
      });
  });
  window.addEventListener('beforeunload', function (e) {
    if (dirty && !submitting) { e.preventDefault(); e.returnValue = ''; }
  });

  // Rich text editors
  function initRich(root) {
    root.querySelectorAll('.rich').forEach(function (r) {
      if (r.dataset.ready) return; r.dataset.ready = 1;
      var area = r.querySelector('.rich__area');
      var hidden = r.querySelector('input[type=hidden]');
      area.addEventListener('input', function () { hidden.value = area.innerHTML; });
      area.addEventListener('paste', function (e) {           // paste as plain text
        e.preventDefault();
        var t = (e.clipboardData || window.clipboardData).getData('text/plain');
        document.execCommand('insertText', false, t);
      });
      r.querySelectorAll('[data-cmd]').forEach(function (b) {
        b.addEventListener('mousedown', function (e) { e.preventDefault(); });
        b.addEventListener('click', function () {
          var cmd = b.getAttribute('data-cmd'), val = null;
          area.focus();
          if (cmd === 'createLink') {
            val = prompt('Link address (https://…, tel:…, or mailto:…)', 'https://');
            if (!val || val === 'https://') return;
          }
          document.execCommand(cmd, false, val);
          hidden.value = area.innerHTML; markDirty();
        });
      });
    });
  }

  // Image previews
  function initImages(root) {
    root.querySelectorAll('.img input[type=file]').forEach(function (inp) {
      if (inp.dataset.ready) return; inp.dataset.ready = 1;
      inp.addEventListener('change', function () {
        var f = inp.files && inp.files[0]; if (!f) return;
        var box = inp.closest('.img').querySelector('.img__preview');
        var url = URL.createObjectURL(f);
        box.innerHTML = '';
        var im = new Image(); im.alt = ''; im.src = url; box.appendChild(im);
        var ctl = inp.closest('.img__ctl'), n = ctl.querySelector('.file-name');
        if (!n) { n = document.createElement('span'); n.className = 'file-name'; ctl.insertBefore(n, inp.closest('label').nextSibling); }
        n.textContent = 'New: ' + f.name + ' (uploads when you save)';
      });
    });
  }

  // Repeatable lists
  var counter = 0;
  form.querySelectorAll('[data-list]').forEach(function (list) {
    var items = list.querySelector('.list__items');
    var tpl = list.querySelector('template');
    var add = list.querySelector('[data-add]');
    if (add && tpl) add.addEventListener('click', function () {
      var html = tpl.innerHTML.replace(/__i__/g, 'n' + Date.now().toString(36) + (counter++));
      var wrap = document.createElement('div'); wrap.innerHTML = html;
      var item = wrap.firstElementChild;
      items.appendChild(item);
      initRich(item); initImages(item);
      var first = item.querySelector('input:not([type=hidden]),textarea,[contenteditable]');
      if (first) first.focus();
      markDirty();
    });
    list.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b || !items.contains(b)) return;
      var item = b.closest('.item');
      if (b.hasAttribute('data-remove')) {
        if (confirm('Remove this item?')) { item.remove(); markDirty(); }
      } else if (b.hasAttribute('data-up') && item.previousElementSibling) {
        items.insertBefore(item, item.previousElementSibling); markDirty();
      } else if (b.hasAttribute('data-down') && item.nextElementSibling) {
        items.insertBefore(item.nextElementSibling, item); markDirty();
      }
    });
  });

  // Content blocks: pick a type, add it
  form.querySelectorAll('[data-blocks]').forEach(function (zone) {
    var items = zone.querySelector('.list__items');
    var btn = zone.querySelector('[data-add-block]');
    var sel = zone.querySelector('[data-block-type]');
    if (btn) btn.addEventListener('click', function () {
      var tpl = zone.querySelector('template[data-type="' + sel.value + '"]');
      if (!tpl) return;
      var wrap = document.createElement('div');
      wrap.innerHTML = tpl.innerHTML.replace(/__i__/g, 'n' + Date.now().toString(36) + (counter++));
      var item = wrap.firstElementChild;
      items.appendChild(item);
      initRich(item); initImages(item);
      item.scrollIntoView({ block: 'center', behavior: 'smooth' });
      var first = item.querySelector('input:not([type=hidden]):not([type=checkbox]),textarea,[contenteditable]');
      if (first) first.focus({ preventScroll: true });
      markDirty();
    });
    zone.addEventListener('change', function (e) {
      if (e.target.matches('[data-block-on]')) e.target.closest('.item').classList.toggle('is-off', !e.target.checked);
    });
  });

  initRich(form); initImages(form);
})();
