<?php
// partials/mobile_nav.php — Bottom nav + cart drawer for all customer pages
// Include just before </body> on every customer page
// Detect base path (customer/ pages need '../' prefix)
$_mnBase = (strpos($_SERVER['PHP_SELF'], '/customer/') !== false) ? '../' : '';
$_mnPage = basename($_SERVER['PHP_SELF'], '.php');
?>
<!-- ── BOTTOM NAVIGATION BAR ──────────────────────────────── -->
<nav class="bottom-nav" id="bottomNav">
  <a class="bn-item <?= in_array($_mnPage, ['index','home']) ? 'active' : '' ?>" href="<?= $_mnBase ?>index.php">
    <span class="bn-icon">🍔</span>
    <span>Menu</span>
  </a>
  <div class="bn-item" id="bnCart" onclick="openCartDrawer()">
    <span class="bn-icon">🛒</span>
    <span class="bn-badge" id="bnCartBadge" style="display:none">0</span>
    <span>Cart</span>
  </div>
  <a class="bn-item <?= $_mnPage === 'orders' ? 'active' : '' ?>" href="<?= $_mnBase ?>customer/orders.php">
    <span class="bn-icon">📋</span>
    <span>Orders</span>
  </a>
  <a class="bn-item <?= $_mnPage === 'account' ? 'active' : '' ?>" href="<?= $_mnBase ?>customer/account.php">
    <span class="bn-icon">👤</span>
    <span>Account</span>
  </a>
</nav>

<!-- ── CART SLIDE-UP DRAWER ───────────────────────────────── -->
<div class="cart-drawer-overlay" id="cartOverlay" onclick="closeCartDrawer()"></div>
<div class="cart-drawer" id="cartDrawer">
  <div class="cart-drawer-handle"></div>
  <div class="cart-drawer-header">
    <div class="cart-drawer-title">🛒 Your Cart</div>
    <button class="cart-drawer-close" onclick="closeCartDrawer()">✕</button>
  </div>
  <div class="cart-drawer-body" id="cartDrawerBody">
    <div style="text-align:center;padding:30px;color:var(--text3)">
      <div style="font-size:36px;margin-bottom:10px">🛒</div>
      <div style="font-size:14px;font-weight:600">Your cart is empty</div>
      <div style="font-size:12.5px;margin-top:4px">Go to menu to add items</div>
    </div>
  </div>
  <div class="cart-drawer-footer" id="cartDrawerFooter" style="display:none">
    <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:10px;color:var(--text2)">
      <span>Subtotal</span><span id="drawerSubtotal">Rs 0</span>
    </div>
    <button class="cart-drawer-checkout" onclick="window.location.href='<?= $_mnBase ?>customer/checkout.php'">
      <span>Proceed to Checkout</span>
      <span id="drawerTotal">Rs 0 →</span>
    </button>
  </div>
</div>

<!-- ── PWA + MOBILE JS (shared across all pages) ──────────── -->
<script>
// Service Worker
if ('serviceWorker' in navigator) {
  navigator.serviceWorker.register('/sw.js').catch(()=>{});
}

// Cart drawer
function openCartDrawer() {
  document.getElementById('cartOverlay').classList.add('open');
  setTimeout(()=>document.getElementById('cartDrawer').classList.add('open'),10);
  document.body.style.overflow='hidden';
  renderCartDrawer();
}
function closeCartDrawer() {
  document.getElementById('cartDrawer').classList.remove('open');
  document.getElementById('cartOverlay').classList.remove('open');
  document.body.style.overflow='';
}
function renderCartDrawer() {
  const body   = document.getElementById('cartDrawerBody');
  const footer = document.getElementById('cartDrawerFooter');
  // Use in-memory cart if available (same page as app.js), else sessionStorage
  const cartData = (typeof cart!=='undefined' && Array.isArray(cart))
    ? cart
    : (() => { try { return JSON.parse(sessionStorage.getItem('ff_cart')||'[]'); } catch(e){return[];} })();
  if (!cartData.length) {
    body.innerHTML='<div style="text-align:center;padding:30px;color:var(--text3)"><div style="font-size:36px;margin-bottom:10px">🛒</div><div style="font-size:14px;font-weight:600">Your cart is empty</div><div style="font-size:12.5px;margin-top:4px">Go to menu to add items</div></div>';
    if(footer) footer.style.display='none'; return;
  }
  let subtotal=0, html='';
  cartData.forEach((item,idx)=>{
    const lt=item.price*item.qty; subtotal+=lt;
    html+=`<div style="display:flex;align-items:center;gap:10px;padding:10px 0;border-bottom:1px solid var(--border)">
      <div style="font-size:26px;width:40px;text-align:center;flex-shrink:0">${item.emoji||'🍔'}</div>
      <div style="flex:1;min-width:0"><div style="font-size:13px;font-weight:600">${item.name}</div><div style="font-size:12px;color:var(--text3)">Rs ${item.price.toLocaleString()} each</div></div>
      <div style="font-size:14px;font-weight:700;color:var(--primary)">Rs ${lt.toLocaleString()}</div>
    </div>`;
  });
  body.innerHTML=html;
  if(footer){
    footer.style.display='block';
    document.getElementById('drawerSubtotal').textContent='Rs '+subtotal.toLocaleString();
    document.getElementById('drawerTotal').textContent='Rs '+subtotal.toLocaleString()+' →';
  }
}
function updateCartBadge() {
  const badge=document.getElementById('bnCartBadge');
  if(!badge)return;
  let count=0;
  // Prefer in-memory cart (app.js) if available, else read sessionStorage
  if(typeof cart!=='undefined' && Array.isArray(cart)) {
    count = cart.reduce((a,c)=>a+c.qty,0);
  } else {
    try{ const c=JSON.parse(sessionStorage.getItem('ff_cart')||'[]'); count=c.reduce((a,i)=>a+i.qty,0); }catch(e){}
  }
  badge.textContent=count;
  badge.style.display=count>0?'flex':'none';
}

// Swipe down to close drawer
let _ts=0;
document.getElementById('cartDrawer')?.addEventListener('touchstart',e=>{_ts=e.touches[0].clientY;},{passive:true});
document.getElementById('cartDrawer')?.addEventListener('touchmove',e=>{if(e.touches[0].clientY-_ts>60)closeCartDrawer();},{passive:true});

// Page transition on link clicks
document.addEventListener('click',e=>{
  const a=e.target.closest('a[href]');
  if(!a)return;
  const href=a.getAttribute('href');
  if(!href||href.startsWith('#')||href.startsWith('http')||href.startsWith('tel:')||href.startsWith('mailto:'))return;
  if(window.innerWidth>768)return;
  e.preventDefault();
  document.body.style.opacity='0';
  document.body.style.transition='opacity .18s';
  setTimeout(()=>window.location.href=href,180);
});

// Init
document.addEventListener('DOMContentLoaded',()=>{
  updateCartBadge();
  document.body.style.opacity='1';
  document.body.style.transition='opacity .2s';
  setInterval(updateCartBadge,800);
});
</script>

<script>
// ── PWA Install Prompt ─────────────────────────────────────
let _deferredInstall = null;

window.addEventListener('beforeinstallprompt', e => {
  e.preventDefault();
  _deferredInstall = e;
  // Show install banner after 3 seconds if not already installed
  setTimeout(showInstallBanner, 3000);
});

function showInstallBanner() {
  if (!_deferredInstall) return;
  if (localStorage.getItem('pwa_install_dismissed')) return;

  const banner = document.createElement('div');
  banner.id = 'pwaBanner';
  banner.style.cssText = `
    position:fixed;bottom:calc(var(--bottom-nav-h,60px) + var(--safe-bottom,0px) + 10px);
    left:12px;right:12px;background:#1a1a1a;color:#fff;
    border-radius:14px;padding:12px 14px;z-index:4999;
    display:flex;align-items:center;gap:10px;
    box-shadow:0 4px 20px rgba(0,0,0,.3);
    animation:slideUp .3s ease;
  `;

  // Get store name from page title or default
  const storeName = document.querySelector('meta[name="apple-mobile-web-app-title"]')?.content || 'This App';

  banner.innerHTML = `
    <div style="font-size:28px;flex-shrink:0">📲</div>
    <div style="flex:1;min-width:0">
      <div style="font-size:13px;font-weight:700;margin-bottom:2px">Install ${storeName}</div>
      <div style="font-size:11.5px;color:rgba(255,255,255,.7)">Add to home screen for the best experience</div>
    </div>
    <button onclick="triggerInstall()" style="background:var(--primary,#E8450A);color:#fff;border:none;border-radius:8px;padding:8px 14px;font-size:12px;font-weight:700;cursor:pointer;white-space:nowrap">Install</button>
    <button onclick="dismissInstall()" style="background:rgba(255,255,255,.15);color:#fff;border:none;border-radius:8px;padding:8px 10px;font-size:12px;cursor:pointer;flex-shrink:0">✕</button>
  `;

  const style = document.createElement('style');
  style.textContent = '@keyframes slideUp{from{transform:translateY(20px);opacity:0}to{transform:translateY(0);opacity:1}}';
  document.head.appendChild(style);
  document.body.appendChild(banner);
}

function triggerInstall() {
  if (!_deferredInstall) return;
  _deferredInstall.prompt();
  _deferredInstall.userChoice.then(r => {
    if (r.outcome === 'accepted') {
      document.getElementById('pwaBanner')?.remove();
      _deferredInstall = null;
    }
  });
}

function dismissInstall() {
  document.getElementById('pwaBanner')?.remove();
  localStorage.setItem('pwa_install_dismissed', '1');
}

// iOS Safari: no beforeinstallprompt — show manual instructions
const isIOS = /iphone|ipad|ipod/i.test(navigator.userAgent);
const isInStandaloneMode = window.navigator.standalone === true;
if (isIOS && !isInStandaloneMode && !localStorage.getItem('pwa_install_dismissed')) {
  setTimeout(() => {
    const banner = document.createElement('div');
    banner.id = 'pwaBanner';
    banner.style.cssText = `
      position:fixed;bottom:calc(var(--bottom-nav-h,60px) + var(--safe-bottom,0px) + 10px);
      left:12px;right:12px;background:#1a1a1a;color:#fff;
      border-radius:14px;padding:12px 14px;z-index:4999;
      display:flex;align-items:center;gap:10px;
      box-shadow:0 4px 20px rgba(0,0,0,.3);
    `;
    const storeName = document.querySelector('meta[name="apple-mobile-web-app-title"]')?.content || 'This App';
    banner.innerHTML = `
      <div style="font-size:24px;flex-shrink:0">📲</div>
      <div style="flex:1;min-width:0">
        <div style="font-size:13px;font-weight:700;margin-bottom:2px">Install ${storeName}</div>
        <div style="font-size:11px;color:rgba(255,255,255,.7)">Tap <b>Share ↑</b> then <b>"Add to Home Screen"</b></div>
      </div>
      <button onclick="dismissInstall()" style="background:rgba(255,255,255,.15);color:#fff;border:none;border-radius:8px;padding:8px 10px;font-size:12px;cursor:pointer">✕</button>
    `;
    document.body.appendChild(banner);
  }, 4000);
}

window.addEventListener('appinstalled', () => {
  document.getElementById('pwaBanner')?.remove();
  _deferredInstall = null;
});
</script>
