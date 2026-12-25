<!-- Cart Overlay & Panel -->
<div class="cart-overlay" id="cartOv" onclick="toggleCart()"></div>
<div class="cart-panel" id="cartP">
  <div class="cphead"><h3>Your Cart</h3><button class="cc-btn" onclick="toggleCart()">✕</button></div>
  <div class="citems" id="cartItems"></div>
  <div class="cfooter" id="cartFooter" style="display:none">
    <div class="promo-row"><input id="promoIn" placeholder="Promo code"/><button onclick="applyPromo()">Apply</button></div>
    <?php if (empty($_SESSION['customer_id']) && loyaltyEnabled()): ?>
      <?php if (empty($_SESSION['customer_id'])): ?>
      <div class="pts-hint">⭐ Register to earn loyalty points on this order!</div>
      <?php endif; ?>
    <?php endif; ?>
    <div class="crow"><span>Subtotal</span><span id="cSub">Rs 0</span></div>
    <div class="crow" id="discRow" style="display:none;color:var(--green)"><span id="discLabel">Promo discount</span><span id="discAmt"></span></div>
    <div class="crow"><span>Delivery</span><span>At checkout</span></div>
    <div class="crow tot"><span>Total</span><span id="cTotal">Rs 0</span></div>
    <button class="chk-btn" onclick="goCheckout()">Proceed to Checkout →</button>
  </div>
</div>

<!-- Variant Modal -->
<div class="vmod-ov" id="vmodOv">
  <div class="vmod" id="vmod">
    <div class="vmod-img" id="vmodImg"></div>
    <div class="vmod-body">
      <div class="vmod-name" id="vmodName"></div>
      <div class="vmod-desc" id="vmodDesc"></div>
      <div id="vmodGroups"></div>
    </div>
    <div class="vmod-footer">
      <div class="qty-row">
        <div class="qbig" onclick="changeVQty(-1)">−</div>
        <div style="font-size:17px;font-weight:700;min-width:24px;text-align:center" id="vQtyDisp">1</div>
        <div class="qbig" onclick="changeVQty(1)">+</div>
        <button class="add-cart-btn" onclick="confirmAddToCart()">
          <span>Add to Cart</span>
          <span id="vmodTotal">Rs 0</span>
        </button>
      </div>
    </div>
  </div>
</div>
