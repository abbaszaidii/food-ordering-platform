/* ==========================================================
   js/app.js  —  FoodFlow Shared Client-Side Logic
   ========================================================== */

let cart        = JSON.parse(sessionStorage.getItem('ff_cart') || '[]');
let promoApplied = sessionStorage.getItem('ff_promo') === '1';
let appliedPromo = JSON.parse(sessionStorage.getItem('ff_promo_data') || 'null');

function saveCart() {
  sessionStorage.setItem('ff_cart', JSON.stringify(cart));
  // Update bottom nav badge immediately
  if (typeof updateCartBadge === 'function') updateCartBadge();
  sessionStorage.setItem('ff_promo', promoApplied ? '1' : '0');
  sessionStorage.setItem('ff_promo_data', JSON.stringify(appliedPromo));
}

function toast(msg, dur = 2800) {
  const t = document.getElementById('toast');
  if (!t) return;
  t.innerHTML = msg;
  t.classList.add('show');
  setTimeout(() => t.classList.remove('show'), dur);
}

function esc(s) {
  return String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function priceFmt(n) { return 'Rs ' + Number(n).toLocaleString(); }

function getTier(pts) {
  if (pts >= 2500) return '💎 Platinum';
  if (pts >= 1000) return '🥇 Gold';
  if (pts >= 500)  return '🥈 Silver';
  return '🥉 Bronze';
}

function getStatusBadge(s) {
  const map    = { pending:'badge-wait', preparing:'badge-prep', on_the_way:'badge-way', delivered:'badge-done', rejected:'badge-rej' };
  const labels = { pending:'⏳ Pending', preparing:'👨‍🍳 Preparing', on_the_way:'🛵 On the Way', delivered:'✓ Delivered', rejected:'✕ Rejected' };
  return `<span class="badge ${map[s]||'badge-wait'}">${labels[s]||s}</span>`;
}

// ── Simple add (no variants) ──────────────────────────────
function addToCart(id, name, emoji, price) {
  const key = id + '_[]';
  const ex  = cart.find(c => c.key === key);
  if (ex) ex.qty++;
  else cart.push({ key, id, name, emoji, price: parseFloat(price), variants: [], qty: 1 });
  saveCart();
  updateCartUI();
  if (typeof updateFab === 'function') updateFab();
  toast('🛒 ' + esc(emoji) + ' ' + esc(name) + ' added!');
}

function toggleCart() {
  document.getElementById('cartOv')?.classList.toggle('open');
  document.getElementById('cartP')?.classList.toggle('open');
}

// ── Remove a cart line entirely ───────────────────────────
function removeCartItem(idx) {
  idx = parseInt(idx);
  if (idx < 0 || idx >= cart.length) return;
  cart.splice(idx, 1);
  saveCart();
  updateCartUI();
  if (typeof updateFab === 'function') updateFab();
  if (typeof renderSummary === 'function') renderSummary();
}

// ── Qty change: − removes / + opens variant modal again ──
function changeQty(idx, d) {
  idx = parseInt(idx);
  if (idx < 0 || idx >= cart.length) return;

  if (d < 0) {
    cart[idx].qty += d;
    if (cart[idx].qty <= 0) cart.splice(idx, 1);
    saveCart();
    updateCartUI();
    if (typeof updateFab === 'function') updateFab();
    if (typeof renderSummary === 'function') renderSummary();
  } else {
    // Increase: re-open variant modal so customer picks add-ons again
    const item = cart[idx];
    if (typeof openVariantModal === 'function' && window._itemVariantData && window._itemVariantData[item.id]) {
      openVariantModal(window._itemVariantData[item.id]);
    } else {
      cart[idx].qty++;
      saveCart();
      updateCartUI();
      if (typeof updateFab === 'function') updateFab();
      if (typeof renderSummary === 'function') renderSummary();
    }
  }
}

function applyPromo() {
  const input = document.getElementById('promoIn');
  const code  = input?.value.trim().toUpperCase();
  if (!code) { toast('⚠️ Please enter a promo code'); return; }

  fetch('/customer/validate_promo.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: 'payload=' + encodeURIComponent(JSON.stringify({ code }))
  })
  .then(r => r.json())
  .then(data => {
    if (data.valid) {
      promoApplied = true;
      appliedPromo = { code: data.code, type: data.type, value: data.value };
      saveCart();
      updateCartUI();
      const label = data.type === 'percent' ? `${data.value}% off` : `Rs ${data.value} off`;
      toast(`🎟 Promo applied! ${label}`);
    } else {
      promoApplied = false;
      appliedPromo = null;
      saveCart();
      toast('❌ ' + (data.error || 'Invalid promo code'));
    }
  })
  .catch(() => toast('❌ Could not verify promo code. Please try again.'));
}

function updateCartUI() {
  const total = cart.reduce((a, c) => a + c.price * c.qty, 0);
  const count = cart.reduce((a, c) => a + c.qty, 0);

  document.querySelectorAll('.cart-ct').forEach(el => el.textContent = count);

  const itemsDiv = document.getElementById('cartItems');
  const footer   = document.getElementById('cartFooter');
  if (!itemsDiv) return;

  if (cart.length === 0) {
    itemsDiv.innerHTML = '<div class="empty-cart"><div style="font-size:40px;margin-bottom:10px">🛒</div>Cart is empty</div>';
    if (footer) footer.style.display = 'none';
    return;
  }
  if (footer) footer.style.display = 'block';

  itemsDiv.innerHTML = cart.map((c, idx) => {
    const variantStr = c.variants && c.variants.length
      ? `<div class="ci-vars">${c.variants.map(v => esc(v.name) + (v.price_add > 0 ? ' <span style="color:var(--primary)">+Rs '+v.price_add+'</span>' : '')).join(' · ')}</div>` : '';
    return `
    <div class="ci">
      <div class="ci-em">${esc(c.emoji)}</div>
      <div class="ci-info">
        <div class="ci-top">
          <div class="ci-name">${esc(c.name)}</div>
          <button class="ci-remove" onclick="removeCartItem(${idx})" title="Remove item">✕</button>
        </div>
        ${variantStr}
        <div class="ci-bottom">
          <div class="qty-ctrl">
            <div class="qb" onclick="changeQty(${idx},-1)">−</div>
            <div class="qv">${c.qty}</div>
            <div class="qb qb-add" onclick="changeQty(${idx},1)" title="Add another">+</div>
          </div>
          <div class="ci-price">${priceFmt(c.price * c.qty)}</div>
        </div>
      </div>
    </div>`;
  }).join('');

  let disc = 0;
  let discLabelText = 'Promo discount';
  if (promoApplied && appliedPromo) {
    if (appliedPromo.type === 'percent') {
      disc = Math.round(total * (appliedPromo.value / 100));
      discLabelText = `Promo (${appliedPromo.code}, ${appliedPromo.value}% off)`;
    } else {
      disc = Math.min(appliedPromo.value, total);
      discLabelText = `Promo (${appliedPromo.code}, Rs ${appliedPromo.value} off)`;
    }
  }
  const grand = total - disc;
  const pts   = Math.floor(total / 50);

  const sub = document.getElementById('cSub');
  const tot = document.getElementById('cTotal');
  const ep  = document.getElementById('earnPrev');
  const dr  = document.getElementById('discRow');
  const da  = document.getElementById('discAmt');
  const dl  = document.getElementById('discLabel');

  if (sub) sub.textContent = priceFmt(total);
  if (tot) tot.textContent = priceFmt(grand);
  if (ep)  ep.textContent  = pts;
  if (dr)  dr.style.display = (promoApplied && disc > 0) ? 'flex' : 'none';
  if (da)  da.textContent  = '-' + priceFmt(disc);
  if (dl)  dl.textContent  = discLabelText;
}

function closeModal() {
  document.getElementById('successMod')?.classList.remove('open');
}

document.addEventListener('DOMContentLoaded', updateCartUI);
