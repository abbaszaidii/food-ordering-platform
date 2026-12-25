// js/pager.js — Shows long owner lists a page at a time.
// Mark a list with data-pager="20" (items per page). Its items are its direct children,
// or the ones matching data-pager-item. Items a page's own search or filter hides
// (style display:none) are left out, and the page number is remembered after a reload.
// With data-pager-fit the page holds only as many items as fit on the screen, up to that number.
(function () {
  const lists = document.querySelectorAll('[data-pager]');
  if (!lists.length) return;

  lists.forEach((list, n) => {
    const most = Math.max(1, parseInt(list.dataset.pager, 10) || 20);
    let size = most, rowH = 0, screen = '';
    const pick = list.dataset.pagerItem || ':scope > *';
    const key  = 'pager:' + location.pathname + ':' + (list.id || n);
    const host = list.closest('table') || list;
    const nav  = document.createElement('nav');
    nav.className = 'pager';
    nav.setAttribute('aria-label', list.dataset.pagerLabel || 'Pages');
    host.after(nav);

    let page = 1;
    // data-pager-fresh: always open on page 1 (newest first lists, like Orders)
    if (!('pagerFresh' in list.dataset)) { try { page = parseInt(sessionStorage.getItem(key), 10) || 1; } catch (e) {} }

    const visible = () => Array.from(list.querySelectorAll(pick)).filter(el => el.style.display !== 'none');

    // Rows that fit between the top of the list and the bottom of the screen, leaving room for the page buttons
    function fit() {
      if (!('pagerFit' in list.dataset)) return;
      const now = innerWidth + 'x' + innerHeight;
      if (!rowH) {
        const heights = visible().filter(el => !el.classList.contains('pg-off')).slice(0, 10)
          .map(el => el.getBoundingClientRect().height).filter(h => h > 0);
        if (!heights.length) return;
        rowH = heights.reduce((a, b) => a + b) / heights.length;
      } else if (now === screen) return;
      screen = now;
      const top = list.getBoundingClientRect().top + scrollY;
      const room = innerHeight - top - 76 - (innerWidth <= 768 ? 84 : 20);
      const first = (page - 1) * size;
      size = Math.min(most, Math.max(4, Math.floor(room / rowH)));
      page = Math.floor(first / size) + 1;
    }

    function draw(scroll) {
      fit();
      const all = Array.from(list.querySelectorAll(pick));
      const items = visible();
      const pages = Math.max(1, Math.ceil(items.length / size));
      page = Math.min(Math.max(1, page), pages);
      try { sessionStorage.setItem(key, page); } catch (e) {}

      all.forEach(el => el.classList.add('pg-off'));
      items.slice((page - 1) * size, page * size).forEach(el => el.classList.remove('pg-off'));

      if (items.length <= size) { nav.hidden = true; nav.innerHTML = ''; return; }
      nav.hidden = false;
      const from = (page - 1) * size + 1, to = Math.min(page * size, items.length);
      const nums = [];
      for (let p = 1; p <= pages; p++) {
        if (p === 1 || p === pages || Math.abs(p - page) <= 1) nums.push(p);
        else if (nums[nums.length - 1] !== '…') nums.push('…');
      }
      nav.innerHTML = `<span class="pg-count">${from}–${to} of ${items.length}</span><div class="pg-btns">`
        + `<button type="button" data-go="${page - 1}" ${page === 1 ? 'disabled' : ''} aria-label="Previous page">Prev</button>`
        + nums.map(p => p === '…' ? '<span class="pg-gap" aria-hidden="true">…</span>'
            : `<button type="button" data-go="${p}" ${p === page ? 'aria-current="page" class="on"' : ''} aria-label="Page ${p}">${p}</button>`).join('')
        + `<button type="button" data-go="${page + 1}" ${page === pages ? 'disabled' : ''} aria-label="Next page">Next</button></div>`;

      if (scroll) {
        const top = host.getBoundingClientRect().top;
        if (top < 70) window.scrollBy({ top: top - 90, behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
      }
    }

    nav.addEventListener('click', e => {
      const b = e.target.closest('button[data-go]');
      if (!b || b.disabled) return;
      page = parseInt(b.dataset.go, 10);
      draw(true);
    });

    // A search or filter changes which items show: start again from page 1. A sort keeps the page.
    let queued = null;
    new MutationObserver(records => {
      const items = new Set(list.querySelectorAll(pick));
      const filtered = records.some(r => r.type === 'attributes' && items.has(r.target));
      if (filtered) page = 1;
      if (queued) return;
      queued = setTimeout(() => { queued = null; draw(false); }, 0);
    }).observe(list, { subtree: true, childList: true, attributes: true, attributeFilter: ['style'] });

    draw(false);

    // A list inside a hidden tab gets measured once it shows; a new window size refits every list
    new ResizeObserver(() => { if (!rowH) { fit(); if (rowH) draw(false); } }).observe(host);
    addEventListener('resize', () => draw(false));
  });
})();
