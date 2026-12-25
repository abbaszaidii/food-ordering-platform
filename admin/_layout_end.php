    </div><!-- .adm-content -->
  </div><!-- .adm-main -->

</div><!-- .adm-app -->

<!-- ── ADMIN MOBILE BOTTOM NAV ──────────────────────────────── -->
<nav class="adm-mobile-nav" aria-label="Mobile navigation">
  <div class="adm-mobile-nav-inner">
    <a href="dashboard.php" class="adm-mn-item <?= $activePage === 'dashboard' ? 'active' : '' ?>">
      <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/></svg>
      Home
    </a>
    <a href="orders.php" class="adm-mn-item <?= $activePage === 'orders' ? 'active' : '' ?>" style="position:relative">
      <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M9 12h6M9 16h4"/></svg>
      Orders
      <?php if ($pendingCount > 0): ?>
        <span class="adm-mn-badge"><?= $pendingCount ?></span>
      <?php endif; ?>
    </a>
    <a href="menu.php" class="adm-mn-item <?= $activePage === 'menu' ? 'active' : '' ?>">
      <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path d="M12 2a5 5 0 015 5v1H7V7a5 5 0 015-5z"/><path d="M4 8h16l-1.5 11H5.5L4 8z"/></svg>
      Menu
    </a>
    <?php if (!$isCashier): ?>
    <a href="riders.php" class="adm-mn-item <?= $activePage === 'riders' ? 'active' : '' ?>">
      <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><circle cx="5.5" cy="17.5" r="2.5"/><circle cx="18.5" cy="17.5" r="2.5"/><path d="M15 6h-4l-3 8h10l-2-5-1-3z"/><path d="M9 14l1-3h5"/></svg>
      Riders
    </a>
    <?php endif; ?>
    <a href="settings.php" class="adm-mn-item <?= $activePage === 'settings' ? 'active' : '' ?>">
      <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 00.33 1.82l.06.06a2 2 0 010 2.83 2 2 0 01-2.83 0l-.06-.06a1.65 1.65 0 00-1.82-.33 1.65 1.65 0 00-1 1.51V21a2 2 0 01-4 0v-.09A1.65 1.65 0 009 19.4a1.65 1.65 0 00-1.82.33l-.06.06a2 2 0 01-2.83-2.83l.06-.06A1.65 1.65 0 004.68 15a1.65 1.65 0 00-1.51-1H3a2 2 0 010-4h.09A1.65 1.65 0 004.6 9a1.65 1.65 0 00-.33-1.82l-.06-.06a2 2 0 012.83-2.83l.06.06A1.65 1.65 0 009 4.68a1.65 1.65 0 001-1.51V3a2 2 0 014 0v.09a1.65 1.65 0 001 1.51 1.65 1.65 0 001.82-.33l.06-.06a2 2 0 012.83 2.83l-.06.06A1.65 1.65 0 0019.4 9a1.65 1.65 0 001.51 1H21a2 2 0 010 4h-.09a1.65 1.65 0 00-1.51 1z"/></svg>
      Settings
    </a>
  </div>
</nav>

<script>
(function(){
  const sidebar = document.getElementById('admSidebar');
  const overlay = document.getElementById('admSbOverlay');
  const toggle  = document.getElementById('admSbToggle');

  function openSb() {
    sidebar.classList.add('open');
    overlay.classList.add('show');
    document.body.style.overflow = 'hidden';
  }
  function closeSb() {
    sidebar.classList.remove('open');
    overlay.classList.remove('show');
    document.body.style.overflow = '';
  }

  if (toggle)  toggle.addEventListener('click',  () => sidebar.classList.contains('open') ? closeSb() : openSb());
  if (overlay) overlay.addEventListener('click', closeSb);

  // Live date in topbar
  const dateEl = document.getElementById('admTbDate');
  if (dateEl) {
    const d = new Date();
    dateEl.textContent = d.toLocaleDateString('en-PK', { weekday:'long', day:'numeric', month:'long' });
  }

  // Toast helper (global)
  window.showToast = function(msg, dur) {
    const t = document.getElementById('toast');
    if (!t) return;
    t.textContent = msg;
    t.classList.add('show');
    setTimeout(() => t.classList.remove('show'), dur || 2800);
  };
})();
</script>
<script src="../js/logo-plate.js?v=<?= filemtime(__DIR__ . '/../js/logo-plate.js') ?>" defer></script>
<script src="../js/pager.js?v=<?= filemtime(__DIR__ . '/../js/pager.js') ?>" defer></script>
