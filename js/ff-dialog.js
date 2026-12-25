/* js/ff-dialog.js — FoodFlow's own pop-ups in the staff look (in place of the browser's confirm, alert and prompt).
   ffConfirm(text, {title, ok, cancel, danger}) -> Promise<boolean>
   ffAlert(text, {title, ok})                   -> Promise<void>
   ffPrompt(text, {title, ok, placeholder})     -> Promise<string|null>  (null when cancelled; an answer is required)
   In HTML: data-confirm="Question?" on a form or button asks first (data-confirm-title, data-confirm-ok, data-danger). */
(function () {
  'use strict';
  let open = null;

  function esc(s) { return String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c])); }

  // A one-line question becomes the heading; a longer text keeps a short heading above it
  function split(text, title) {
    if (title) return [title, text];
    const m = String(text).match(/^([^?.!]{3,70}[?.!])\s+([\s\S]+)$/);
    return m ? [m[1], m[2]] : [String(text), ''];
  }

  function show(kind, text, o) {
    o = o || {};
    if (open) open.finish(kind === 'confirm' ? false : null);
    const [title, body] = split(text, o.title);
    const id = 'ffd' + Date.now();
    const wrap = document.createElement('div');
    wrap.className = 'ffd-wrap';
    wrap.innerHTML = `
      <div class="ffd ${o.danger ? 'ffd-danger' : ''}" role="${kind === 'alert' ? 'alertdialog' : 'dialog'}" aria-modal="true" aria-labelledby="${id}t" ${body ? `aria-describedby="${id}b"` : ''}>
        <h2 class="ffd-title" id="${id}t">${esc(title)}</h2>
        ${body ? `<p class="ffd-body" id="${id}b">${esc(body)}</p>` : ''}
        ${kind === 'prompt' ? `<label class="ffd-field"><span class="ffd-sr">${esc(title)}</span><input type="text" maxlength="160" autocomplete="off" placeholder="${esc(o.placeholder || 'Type here')}"></label>` : ''}
        <div class="ffd-actions">
          ${kind === 'alert' ? '' : `<button type="button" class="ffd-btn ffd-cancel">${esc(o.cancel || 'Cancel')}</button>`}
          <button type="button" class="ffd-btn ffd-ok">${esc(o.ok || 'OK')}</button>
        </div>
      </div>`;
    const before = document.activeElement;
    document.body.appendChild(wrap);
    const okBtn = wrap.querySelector('.ffd-ok');
    const cancelBtn = wrap.querySelector('.ffd-cancel');
    const input = wrap.querySelector('input');
    if (input) { okBtn.disabled = true; input.addEventListener('input', () => { okBtn.disabled = !input.value.trim(); }); }

    return new Promise(resolve => {
      const finish = value => {
        if (!open || open.wrap !== wrap) return;
        open = null;
        document.removeEventListener('keydown', onKey, true);
        wrap.classList.add('ffd-out');
        setTimeout(() => wrap.remove(), 140);
        if (before && before.focus) try { before.focus({ preventScroll: true }); } catch (e) {}
        resolve(value);
      };
      const yes = () => finish(kind === 'confirm' ? true : kind === 'prompt' ? input.value.trim() : undefined);
      const no  = () => finish(kind === 'confirm' ? false : kind === 'prompt' ? null : undefined);
      const onKey = e => {
        if (e.key === 'Escape') { e.preventDefault(); no(); }
        else if (e.key === 'Enter' && (e.target === input || e.target === okBtn || !wrap.contains(e.target))) { e.preventDefault(); if (!okBtn.disabled) yes(); }
        else if (e.key === 'Tab') {   // keep keyboard focus inside the pop-up
          const f = [...wrap.querySelectorAll('input,button:not([disabled])')];
          const i = f.indexOf(document.activeElement);
          e.preventDefault();
          f[(i + (e.shiftKey ? -1 : 1) + f.length) % f.length].focus();
        }
      };
      okBtn.addEventListener('click', yes);
      if (cancelBtn) cancelBtn.addEventListener('click', no);
      wrap.addEventListener('mousedown', e => { if (e.target === wrap) no(); });
      document.addEventListener('keydown', onKey, true);
      open = { wrap, finish: v => finish(v) };
      // Risky actions start on Cancel, so a stray Enter never deletes or closes anything
      requestAnimationFrame(() => (input || (o.danger && cancelBtn) || okBtn).focus());
    });
  }

  window.ffConfirm = (text, o) => show('confirm', text, o);
  window.ffAlert   = (text, o) => show('alert', text, o);
  window.ffPrompt  = (text, o) => show('prompt', text, o);

  // data-confirm on forms and buttons (pages that used onsubmit="return confirm(...)")
  document.addEventListener('submit', e => {
    const form = e.target;
    const sub = e.submitter;
    // A button's own data-confirm wins; data-confirm="" on a button means "no question for this button"
    const ask = sub && sub.hasAttribute('data-confirm') ? sub.dataset.confirm : form.dataset.confirm;
    if (!ask || form.dataset.ffdOk === '1') { delete form.dataset.ffdOk; return; }
    e.preventDefault();
    const src = sub && sub.dataset.confirm ? sub : form;
    ffConfirm(ask, { title: src.dataset.confirmTitle, ok: src.dataset.confirmOk, danger: 'danger' in src.dataset }).then(yes => {
      if (!yes) return;
      form.dataset.ffdOk = '1';
      if (form.requestSubmit) form.requestSubmit(sub || undefined); else form.submit();
    });
  }, true);
})();
