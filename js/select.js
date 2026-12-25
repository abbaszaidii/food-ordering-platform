/* js/select.js — Turns <select class="ff-select"> into the site's own dropdown.
   The real select stays underneath, so forms and other scripts keep working.
   An option's data-sub adds a second line. */
(function () {
  const TICK = '<svg class="ic" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 5 5 9-10"/></svg>';
  const CHEVRON = '<svg class="ic ff-chev" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
  let openOne = null, uid = 0;

  function enhance(sel) {
    const id = 'ffs' + (++uid);
    const wrap = document.createElement('div');
    wrap.className = 'ff-sel';
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'ff-btn';
    btn.id = id + 'b';
    btn.setAttribute('aria-haspopup', 'listbox');
    btn.setAttribute('aria-expanded', 'false');
    const list = document.createElement('ul');
    list.className = 'ff-list';
    list.id = id + 'l';
    list.setAttribute('role', 'listbox');
    list.tabIndex = -1;
    list.hidden = true;
    btn.setAttribute('aria-controls', list.id);

    const label = sel.id && document.querySelector(`label[for="${sel.id}"]`);
    if (label) { label.setAttribute('for', btn.id); list.setAttribute('aria-labelledby', label.id || (label.id = id + 't')); }
    else if (sel.getAttribute('aria-label')) list.setAttribute('aria-label', sel.getAttribute('aria-label'));

    sel.parentNode.insertBefore(wrap, sel);
    wrap.append(sel, btn, list);
    sel.classList.add('ff-native');
    sel.tabIndex = -1;
    sel.setAttribute('aria-hidden', 'true');

    let active = 0;
    const items = () => [...list.children];
    const real = () => [...sel.options].filter(o => o.value !== '');

    function line(o) {
      const sub = o.dataset.sub;
      return `<span class="ff-t"><b></b>${sub ? '<small></small>' : ''}</span>`;
    }

    function fill(el, o) {
      el.querySelector('b').textContent = o.textContent.trim();
      const s = el.querySelector('small');
      if (s) s.textContent = o.dataset.sub;
    }

    function draw() {
      list.innerHTML = '';
      real().forEach((o, i) => {
        const li = document.createElement('li');
        li.id = id + 'o' + i;
        li.setAttribute('role', 'option');
        li.innerHTML = line(o) + TICK;
        fill(li, o);
        li.addEventListener('click', () => choose(i));
        li.addEventListener('mousemove', () => mark(i));
        list.append(li);
      });
      sync();
    }

    function sync() {
      const cur = sel.selectedOptions[0];
      btn.innerHTML = (cur ? line(cur) : '<span class="ff-t"><b></b></span>') + CHEVRON;
      if (cur) fill(btn, cur);
      btn.classList.toggle('placeholder', !cur || cur.value === '');
      real().forEach((o, i) => {
        const on = o.value === sel.value;
        items()[i].setAttribute('aria-selected', on);
        if (on) active = i;
      });
    }

    function mark(i) {
      active = Math.max(0, Math.min(items().length - 1, i));
      items().forEach((li, n) => li.classList.toggle('active', n === active));
      list.setAttribute('aria-activedescendant', items()[active]?.id || '');
      items()[active]?.scrollIntoView({ block: 'nearest' });
    }

    function open() {
      if (openOne && openOne !== close) openOne();
      list.hidden = false;
      btn.setAttribute('aria-expanded', 'true');
      wrap.classList.add('open');
      const b = btn.getBoundingClientRect();
      wrap.classList.toggle('up', innerHeight - b.bottom < Math.min(list.offsetHeight + 12, 260) && b.top > innerHeight - b.bottom);
      openOne = close;
      mark(active);
      list.focus({ preventScroll: true });
    }

    function close(refocus) {
      list.hidden = true;
      btn.setAttribute('aria-expanded', 'false');
      wrap.classList.remove('open');
      if (openOne === close) openOne = null;
      if (refocus) btn.focus();
    }

    function choose(i) {
      const o = real()[i];
      if (!o) return;
      const changed = sel.value !== o.value;
      sel.value = o.value;
      sync();
      close(true);
      if (changed) sel.dispatchEvent(new Event('change', { bubbles: true }));
    }

    btn.addEventListener('click', () => (list.hidden ? open() : close(true)));
    btn.addEventListener('keydown', e => {
      if (['ArrowDown', 'ArrowUp'].includes(e.key)) { e.preventDefault(); open(); }
    });
    list.addEventListener('keydown', e => {
      if (e.key === 'ArrowDown') { e.preventDefault(); mark(active + 1); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); mark(active - 1); }
      else if (e.key === 'Home') { e.preventDefault(); mark(0); }
      else if (e.key === 'End') { e.preventDefault(); mark(items().length - 1); }
      else if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); choose(active); }
      else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(true); }
      else if (e.key === 'Tab') close(false);
    });

    // Other scripts can set the value and call this; a focus goes to the visible button
    sel.ffSync = sync;
    sel.focus = () => btn.focus();
    draw();
  }

  document.querySelectorAll('select.ff-select').forEach(enhance);
  document.addEventListener('click', e => {
    if (openOne && !e.target.closest('.ff-sel')) openOne(false);
  });
})();
