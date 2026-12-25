<script>
// ── Item variant data registry (used by + button in cart) ─
window._itemVariantData = window._itemVariantData || {};

// ── Variant Modal ─────────────────────────────────────────
let vItem = null, vQty = 1;

function openVariantModal(item) {
  window._itemVariantData[item.id] = item;
  vItem = item; vQty = 1;
  document.getElementById('vmodImg').innerHTML   = '<span style="font-size:70px">'+item.emoji+'</span>';
  document.getElementById('vmodName').textContent = item.name;
  document.getElementById('vmodDesc').textContent = item.desc || '';
  document.getElementById('vQtyDisp').textContent = 1;

  const grpsDiv = document.getElementById('vmodGroups');
  grpsDiv.innerHTML = '';

  if (!item.groups || item.groups.length === 0) {
    confirmAddToCart(); return;
  }

  const grpIcons = {
    'Extras': '✨', 'Add a Drink': '🥤', 'Drinks': '🥤',
    'Bread Type': '🍞', 'Make it a Meal': '🍱', 'Meal Deal': '🍱'
  };

  item.groups.forEach(g => {
    const div       = document.createElement('div');
    div.className   = 'vgrp';
    const icon      = grpIcons[g.name] || '🔧';
    const inputType = g.type === 'radio' ? 'radio' : 'checkbox';
    const isExtras  = g.name === 'Extras';
    const isDrinks  = g.name === 'Add a Drink' || g.name === 'Drinks';

    let headHtml = `<div class="vgrp-title">
      <span style="font-size:16px">${icon}</span>
      <span>${g.name}</span>
      ${g.required=='1' ? '<span class="vreq">Required</span>' : '<span style="font-size:10px;color:var(--text3);font-weight:400">Optional</span>'}
    </div>`;

    if (isExtras && item.desc) {
      headHtml += `<div style="background:var(--bg3);border-radius:7px;padding:9px 12px;margin-bottom:10px;font-size:12px;color:var(--text2);line-height:1.6">
        🧾 <b>Ingredients:</b> ${item.desc}
      </div>`;
    }
    if (isDrinks) {
      headHtml += `<div style="font-size:12px;color:var(--text3);margin-bottom:8px">Add a chilled drink to your order — PKR 99 each</div>`;
    }
    div.innerHTML = headHtml;

    g.options.forEach(opt => {
      const wrap      = document.createElement('div');
      const isDefault = opt.is_default == '1';
      wrap.className  = 'vopt' + (isDefault ? ' selected' : '');
      const drinkIcons = {'Gourmet Cola':'🥤','Gourmet Lemon Up':'🍋','Gourmet Twister':'🌀','No Drink':'🚫'};
      const optIcon    = isDrinks ? (drinkIcons[opt.name] || '🥤') : (isExtras ? (opt.name.includes('Cheese') ? '🧀' : opt.name.includes('Grain') ? '🌾' : '➕') : '');
      wrap.innerHTML = `
        <label style="display:flex;align-items:center;gap:9px;cursor:pointer;flex:1">
          <input type="${inputType}" name="vg_${g.id}" value="${opt.id}"
            data-price="${opt.price_add}" data-name="${esc(opt.name)}"
            ${isDefault ? 'checked' : ''}
            onchange="recalcModal()">
          ${optIcon ? `<span style="font-size:17px">${optIcon}</span>` : ''}
          <span class="vopt-name">${esc(opt.name)}</span>
        </label>
        <span class="vopt-price" style="font-weight:700;color:${parseFloat(opt.price_add)>0?'var(--primary)':'var(--text3)'}">
          ${parseFloat(opt.price_add)>0 ? '+Rs '+Number(opt.price_add).toLocaleString() : (opt.name==='No Drink'||opt.name==='No Meal'?'Free':'Included')}
        </span>`;
      wrap.addEventListener('click', function(e){
        if (e.target.tagName !== 'INPUT') {
          const inp = this.querySelector('input');
          if (inputType === 'radio') {
            document.querySelectorAll(`input[name="vg_${g.id}"]`).forEach(r => r.checked = false);
          }
          inp.checked = inputType === 'radio' ? true : !inp.checked;
          recalcModal();
        }
      });
      div.appendChild(wrap);
    });
    grpsDiv.appendChild(div);
  });

  document.querySelectorAll('#vmodGroups input').forEach(inp => {
    inp.addEventListener('change', () => {
      if (inp.type === 'radio') {
        document.querySelectorAll(`input[name="${inp.name}"]`).forEach(r => {
          r.closest('.vopt').classList.toggle('selected', r.checked);
        });
      } else {
        inp.closest('.vopt').classList.toggle('selected', inp.checked);
      }
    });
  });

  recalcModal();
  document.getElementById('vmodOv').classList.add('open');
  document.body.style.overflow = 'hidden';
}

function recalcModal(){
  if(!vItem) return;
  let extra = 0;
  document.querySelectorAll('#vmodGroups input:checked').forEach(inp => {
    extra += parseFloat(inp.dataset.price)||0;
  });
  const total = (parseFloat(vItem.price) + extra) * vQty;
  document.getElementById('vmodTotal').textContent = 'Rs ' + total.toLocaleString();
}
function changeVQty(d){ vQty=Math.max(1,vQty+d); document.getElementById('vQtyDisp').textContent=vQty; recalcModal(); }
function closeVariantModal(){ document.getElementById('vmodOv').classList.remove('open'); document.body.style.overflow=''; vItem=null; }
document.getElementById('vmodOv').addEventListener('click',function(e){ if(e.target===this)closeVariantModal(); });

function confirmAddToCart(){
  if(!vItem){ closeVariantModal(); return; }
  let extra=0;
  const selectedVariants=[];
  document.querySelectorAll('#vmodGroups input:checked').forEach(inp=>{
    extra+=parseFloat(inp.dataset.price)||0;
    selectedVariants.push({name:inp.dataset.name,price_add:parseFloat(inp.dataset.price)||0});
  });
  const unitPrice=parseFloat(vItem.price)+extra;
  addToCartWithVariants(vItem.id,vItem.name,vItem.emoji,unitPrice,selectedVariants,vQty,vItem.category||'');
  closeVariantModal();
}

function addToCartWithVariants(id,name,emoji,unitPrice,variants,qty,category){
  const key=id+'_'+JSON.stringify(variants);
  const ex=cart.find(c=>c.key===key);
  if(ex){ ex.qty+=qty; }
  else { cart.push({key,id,name,emoji,price:unitPrice,variants,qty,category:category||''}); }
  saveCart(); updateCartUI(); updateFab();
  toast('🛒 '+esc(emoji)+' '+esc(name)+' added!');
}

// ── Cart FAB ──────────────────────────────────────────────
function updateFab(){
  const count=cart.reduce((a,c)=>a+c.qty,0);
  const fab=document.getElementById('cartFab');
  const ct=document.getElementById('fabCt');
  if(fab){ fab.classList.toggle('cart-fab-hide',count===0); }
  if(ct){ ct.textContent=count; }
}

// FAB pin — centers at bottom normally, pins to bottom-right when footer is visible
(function(){
  const fab=document.getElementById('cartFab');
  const footer=document.querySelector('.site-footer');
  if(!fab||!footer) return;
  function checkPin(){
    const r=footer.getBoundingClientRect();
    fab.classList.toggle('pinned', r.top < window.innerHeight);
  }
  window.addEventListener('scroll',checkPin,{passive:true});
  checkPin();
})();

// ── Checkout redirect ─────────────────────────────────────
const SHOP_OPEN = <?= $shopStatus['open'] ? 'true' : 'false' ?>;
const SHOP_CLOSED_MSG = <?= json_encode($shopStatus['message'] ?? 'We are currently closed') ?>;
const CHECKOUT_URL = <?= json_encode($checkoutUrl ?? 'customer/checkout.php') ?>;

function goCheckout(){
  if(!cart.length){ toast('⚠️ Add items first'); return; }
  if(!SHOP_OPEN){ toast('🔒 '+SHOP_CLOSED_MSG); return; }
  sessionStorage.setItem('ff_cart',JSON.stringify(cart));
  sessionStorage.setItem('ff_promo',promoApplied?'1':'0');
  window.location.href=CHECKOUT_URL;
}

document.addEventListener('DOMContentLoaded',()=>{ updateCartUI(); updateFab(); });

// ── Search ────────────────────────────────────────────────
function filterSearch(q){
  q=q.toLowerCase();
  document.querySelectorAll('.fc').forEach(card=>{
    card.style.display=card.dataset.name.includes(q)?'':'none';
  });
  document.querySelectorAll('.cat-section,.msec').forEach(sec=>{
    const cards=sec.querySelectorAll('.fc');
    if(!cards.length) return;
    const anyVisible=Array.from(cards).some(c=>c.style.display!=='none');
    sec.style.display=anyVisible?'':'none';
  });
}

// ── Banner carousel auto-advance ─────────────────────────
let bannerIdx=0;
const bannerSlides=document.querySelectorAll('.banner-slide');
function goToBanner(i){
  bannerIdx=i;
  const track=document.getElementById('bannerTrack');
  if(track) track.style.transform='translateX(-'+(i*100)+'%)';
  document.querySelectorAll('.banner-dot').forEach((d,idx)=>d.classList.toggle('active',idx===i));
}
if(bannerSlides.length>1){
  setInterval(()=>{ bannerIdx=(bannerIdx+1)%bannerSlides.length; goToBanner(bannerIdx); },5000);
}

// ── Category scroll arrows ────────────────────────────────
const catsTrack=document.getElementById('catsTrack');
const arrowL=document.getElementById('catArrowLeft');
const arrowR=document.getElementById('catArrowRight');
function updateCatArrows(){
  if(!catsTrack) return;
  const ov=catsTrack.scrollWidth>catsTrack.clientWidth+2;
  arrowL.classList.toggle('show',ov&&catsTrack.scrollLeft>4);
  arrowR.classList.toggle('show',ov&&catsTrack.scrollLeft<(catsTrack.scrollWidth-catsTrack.clientWidth-4));
}
function scrollCats(dir){ catsTrack.scrollBy({left:dir*200,behavior:'smooth'}); }
if(catsTrack){
  catsTrack.addEventListener('scroll',updateCatArrows);
  window.addEventListener('resize',updateCatArrows);
  setTimeout(updateCatArrows,200);
}

// ── Sticky category bar shadow ────────────────────────────
const catsWrap=document.getElementById('catsWrap');
if(catsWrap){ window.addEventListener('scroll',()=>{ catsWrap.classList.toggle('stuck',window.scrollY>100); }); }

// ── Scroll-to-section navigation ─────────────────────────
function scrollToSection(slug, tabEl) {
  // Update active tab
  document.querySelectorAll('.cat-tab').forEach(t=>t.classList.remove('active'));
  if(tabEl){ tabEl.classList.add('active'); tabEl.scrollIntoView({behavior:'smooth',block:'nearest',inline:'center'}); }

  const sec=document.getElementById('cat-'+slug);
  if(!sec) return;
  const navH = (catsWrap ? catsWrap.offsetHeight : 58) + 56 + 4; // sticky bar + navbar + buffer
  const top=sec.getBoundingClientRect().top+window.scrollY-navH;
  window.scrollTo({top,behavior:'smooth'});
}

// ── IntersectionObserver: keep tab in sync on scroll ─────
(function(){
  const sections=document.querySelectorAll('.cat-section[id]');
  const tabs=document.querySelectorAll('.cat-tab');
  if(!sections.length||!tabs.length) return;

  const navH=(catsWrap?catsWrap.offsetHeight:58)+56+4;

  const obs=new IntersectionObserver(entries=>{
    entries.forEach(entry=>{
      if(entry.isIntersecting){
        const slug=entry.target.id.replace('cat-','');
        tabs.forEach(t=>{
          const active=t.dataset.slug===slug;
          t.classList.toggle('active',active);
          if(active) t.scrollIntoView({behavior:'smooth',block:'nearest',inline:'center'});
        });
      }
    });
  },{rootMargin:`-${navH}px 0px -50% 0px`});

  sections.forEach(s=>obs.observe(s));
})();
</script>
