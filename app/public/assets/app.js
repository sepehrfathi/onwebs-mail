/* OnWebs Mail — small progressive enhancements (no external libraries) */
(function () {
  'use strict';
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
  document.addEventListener('click', function (e) {
    const t = e.target.closest('[data-confirm]');
    if (t && !window.confirm(t.getAttribute('data-confirm'))) { e.preventDefault(); e.stopPropagation(); return; }
    const d = e.target.closest('[data-dismiss]');
    if (d) { d.parentElement.remove(); return; }
    const sb = e.target.closest('[data-toggle-sidebar]');
    if (sb) { document.body.classList.toggle('side-open'); return; }
    const cp = e.target.closest('[data-copy]');
    if (cp && navigator.clipboard) {
      navigator.clipboard.writeText(cp.textContent.trim()).then(function () { cp.classList.add('copied'); setTimeout(function () { cp.classList.remove('copied'); }, 900); });
    }
    const cc = e.target.closest('[data-show-cc]');
    if (cc) { cc.hidden = true; const box = document.querySelector('[data-cc]'); if (box) { box.hidden = false; box.querySelector('input').focus(); } }
  }, true);
  // close user menu when clicking elsewhere
  document.addEventListener('click', function (e) { $$('.user-menu details[open]').forEach(function (d) { if (!d.contains(e.target)) d.open = false; }); });
  // select all
  $$('[data-check-all]').forEach(function (all) {
    const form = all.closest('form');
    all.addEventListener('change', function () { $$('input[name="uids[]"]', form).forEach(function (c) { c.checked = all.checked; }); });
  });
  // iframe auto height (same-origin sandbox without scripts)
  $$('iframe[data-autoheight]').forEach(function (f) {
    f.addEventListener('load', function () {
      try { const h = f.contentDocument.documentElement.scrollHeight; f.style.height = Math.min(Math.max(h + 24, 200), 20000) + 'px'; } catch (_) {}
    });
  });
  // attachment list preview
  $$('[data-files]').forEach(function (inp) {
    inp.addEventListener('change', function () {
      const list = document.querySelector('[data-file-list]'); if (!list) return;
      list.textContent = '';
      Array.from(inp.files).forEach(function (f) { const li = document.createElement('li'); li.textContent = f.name + ' (' + Math.ceil(f.size / 1024) + ' KB)'; list.appendChild(li); });
    });
  });
  // warn before leaving a compose form with text
  const comp = document.querySelector('[data-compose]');
  if (comp) {
    let dirty = false, sending = false;
    comp.addEventListener('input', function () { dirty = true; });
    comp.addEventListener('submit', function (e) {
      sending = true;
      const btn = e.submitter; if (btn) setTimeout(function () { btn.disabled = true; }, 0);
    });
    window.addEventListener('beforeunload', function (e) { if (dirty && !sending) { e.preventDefault(); e.returnValue = ''; } });
  }
  // admin: domain select only for domain role
  const rs = document.querySelector('[data-role-select]');
  if (rs) { const df = document.querySelector('[data-domain-field]'); const up = function () { df.hidden = rs.value === 'super'; }; rs.addEventListener('change', up); up(); }
})();
