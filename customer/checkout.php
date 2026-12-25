<?php
// customer/checkout.php — Three-step checkout (Guest + Registered)
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/order_helper.php';
require_once '../config/shop_helper.php';

$customer = null;
if (!empty($_SESSION['customer_id'])) {
    $s = db()->prepare('SELECT * FROM customers WHERE id = ?');
    $s->execute([$_SESSION['customer_id']]);
    $customer = $s->fetch() ?: null;
}
$isLoggedIn = (bool)$customer;

$base      = '../';
$pageTitle = settings()['store_name'] . ' — Checkout';
$activeTab = 'menu';

$shopNow       = shopStatus();
$preOrderOn    = isPreOrderEnabled();
$isPreOrder    = !$shopNow['open'] && $preOrderOn;
$webPaused     = webOrdersPaused();
$cantOrder     = (!$shopNow['open'] && !$preOrderOn) || $webPaused;
$preOrderSlots = $isPreOrder ? getNextOpeningSlots((int)(settings()['preorder_slot_interval'] ?? 30)) : [];
$branches      = isMultiBranchEnabled() ? getActiveBranches() : [];
$points        = $isLoggedIn ? (int)$customer['loyalty_pts'] : 0;
$redeemRate    = max(1, (int)(settings()['loyalty_redemption_rate'] ?? 1));
$useLoyalty    = $isLoggedIn && loyaltyEnabled() && $points >= $redeemRate;
$rewards       = $useLoyalty ? array_values(array_filter(loyaltyRewardTiers(), fn($r) => $points >= $r['pts'])) : [];
$savedAddress  = $isLoggedIn && !in_array($customer['address'], ['', '—'], true) ? $customer['address'] : '';

require '../partials/shop_head.php';
require '../partials/shop_header.php';
?>
<main>
<div class="c-co" id="checkout">
  <a class="c-back" href="../index.php">Back to menu</a>
  <h2>Checkout</h2>

  <div class="c-empty big" id="emptyCart" hidden><?= shopIcon('bag', 38) ?><b>Your cart is empty</b><span>Pick something from the menu first.</span><a class="c-cta auto" href="../index.php">Browse the menu</a></div>

  <?php if ($cantOrder): ?>
    <p class="c-info"><?= shopIcon('clock', 18) ?><?= $webPaused ? 'Online orders are paused right now. You can still order at the restaurant.' : htmlspecialchars($shopNow['message'] ?: 'We are closed right now.') ?></p>
  <?php else: ?>
  <div id="coBody">
    <ol class="c-prog" aria-label="Checkout steps">
      <li data-prog="1"><i>1</i>Your details</li>
      <li data-prog="2"><i>2</i>Payment</li>
      <li data-prog="3"><i>3</i>Review</li>
    </ol>

    <div class="c-cogrid">
      <div class="c-costack">
        <section data-step="1" class="c-costack">
          <?php if (!$isLoggedIn): ?>
          <div class="c-card">
            <h3>Have an account?</h3>
            <p class="c-hint" style="margin-top:0">Sign in to save your details and earn points, or carry on as a guest.</p>
            <button class="c-mini ghost" id="showLogin" type="button">Sign in</button>
            <div id="loginBox" hidden>
              <div class="c-field"><label for="ilEmail">Email</label><input id="ilEmail" type="email" autocomplete="email"></div>
              <div class="c-field"><label for="ilPass">Password</label><input id="ilPass" type="password" autocomplete="current-password"></div>
              <span class="c-err" id="loginErr" hidden></span>
              <button class="c-cta auto" id="loginBtn" type="button" style="margin-top:10px">Sign in</button>
            </div>
          </div>
          <?php endif; ?>

          <div class="c-card">
            <h3>How do you want it?</h3>
            <div class="c-how" role="group" aria-label="Order type">
              <?php $howTypes = websiteOrderTypes(); ?>
              <?php if (in_array('delivery', $howTypes, true)): ?><button type="button" data-how="delivery"><?= shopIcon('bike', 18) ?>Delivery</button><?php endif; ?>
              <button type="button" data-how="pickup"><?= shopIcon('bag', 18) ?>Pickup</button>
              <?php if (in_array('dine_in', $howTypes, true)): ?><button type="button" data-how="dine_in"><?= shopIcon('store', 18) ?>Dine in</button><?php endif; ?>
            </div>
            <?php if (count($branches) > 1): ?>
              <div class="c-field"><label for="branchPick">Branch</label>
                <select id="branchPick" class="ff-select"><?php foreach ($branches as $b): ?><option value="<?= (int)$b['id'] ?>" data-sub="<?= htmlspecialchars($b['address'] ?? '') ?>"><?= htmlspecialchars($b['name']) ?></option><?php endforeach; ?></select>
              </div>
            <?php endif; ?>
          </div>

          <?php if ($isPreOrder): ?>
          <div class="c-card">
            <h3>When should we have it ready?</h3>
            <p class="c-hint" style="margin-top:0">We're closed now and open <?= htmlspecialchars(getNextOpeningLabel()) ?>.</p>
            <div class="c-field" id="slotField"><label for="slotPick">Time</label>
              <select id="slotPick" class="ff-select"><option value="">Choose a time</option>
                <?php foreach ($preOrderSlots as $slot): ?><option value="<?= htmlspecialchars($slot['value']) ?>"><?= htmlspecialchars($slot['label']) ?></option><?php endforeach; ?>
              </select>
              <span class="c-err" id="slotErr" hidden></span>
            </div>
          </div>
          <?php endif; ?>

          <div class="c-card">
            <h3 id="detailsTitle">Your details</h3>
            <div id="addrBox">
              <div class="c-field"><label for="fAddr">Delivery address</label><input id="fAddr" autocomplete="street-address" placeholder="House, street, area" value="<?= htmlspecialchars($savedAddress) ?>"><span class="c-err" id="eAddr" hidden></span></div>
              <div class="c-field"><label for="fNote">Delivery note (optional)</label><input id="fNote" placeholder="Landmark or gate number"></div>
            </div>
            <p class="c-info" id="pickupInfo" hidden><?= shopIcon('store', 18) ?><span>No address needed.</span></p>
            <?php if ($isLoggedIn): ?>
              <p class="c-hint">Ordering as <b><?= htmlspecialchars(trim($customer['first_name'] . ' ' . $customer['last_name'])) ?></b>, <?= htmlspecialchars($customer['phone']) ?></p>
            <?php else: ?>
              <div class="c-field"><label for="fName">Your name</label><input id="fName" autocomplete="name"><span class="c-err" id="eName" hidden></span></div>
              <div class="c-field"><label for="fPhone">Phone number</label><input id="fPhone" type="tel" inputmode="tel" autocomplete="tel" placeholder="03XX XXXXXXX"><span class="c-err" id="ePhone" hidden></span><span class="c-hint">We only call about this order.</span></div>
            <?php endif; ?>
          </div>
        </section>

        <section data-step="2" class="c-costack" hidden>
          <div class="c-card">
            <h3>How will you pay?</h3>
            <label class="c-opt big on"><input type="radio" name="pay" value="cod" checked><?= shopIcon('cash', 22) ?><span>Cash<small id="cashSub">Pay when it arrives</small></span></label>
            <label class="c-opt big"><input type="radio" name="pay" value="bank_transfer"><?= shopIcon('bank', 22) ?><span>Bank transfer<small>Send the amount, then share your receipt</small></span></label>
            <div class="c-info" id="bankBox" hidden style="display:block">
              <?php if (!empty($store['bank_account_number'])): ?>
                <?php if (!empty($store['bank_name'])): ?><div>Bank: <b><?= htmlspecialchars($store['bank_name']) ?></b></div><?php endif; ?>
                <?php if (!empty($store['bank_account_title'])): ?><div>Title: <b><?= htmlspecialchars($store['bank_account_title']) ?></b></div><?php endif; ?>
                <div>Account: <b><?= htmlspecialchars($store['bank_account_number']) ?></b></div>
                <?php if (!empty($store['bank_iban'])): ?><div>IBAN: <b><?= htmlspecialchars($store['bank_iban']) ?></b></div><?php endif; ?>
              <?php else: ?>
                We'll send our account details after you order.
              <?php endif; ?>
            </div>
          </div>
          <div class="c-card">
            <h3>Promo code</h3>
            <div class="c-promo"><input id="promoIn" aria-label="Promo code" placeholder="Enter code" autocomplete="off"><button class="c-mini" id="promoBtn" type="button">Apply</button></div>
            <span class="c-err" id="promoErr" hidden></span><span class="c-hint" id="promoOk" hidden></span>
          </div>
          <?php if ($useLoyalty): ?>
          <div class="c-card">
            <h3>Use your points <small class="c-pts"><?= number_format($points) ?> available</small></h3>
            <label class="c-opt on"><input type="radio" name="redeem" value="none" checked><span>Save my points</span></label>
            <label class="c-opt"><input type="radio" name="redeem" value="discount"><span>Take money off this order</span></label>
            <div id="discBox" hidden class="c-field"><label for="ptsRange" id="ptsLabel">Points to use</label><input type="range" id="ptsRange" min="<?= $redeemRate ?>" max="<?= $points ?>" step="<?= $redeemRate ?>" value="<?= min($points, $redeemRate * 100) ?>"></div>
            <?php if ($rewards): ?>
            <label class="c-opt"><input type="radio" name="redeem" value="reward"><span>Get a free item</span></label>
            <div id="rewardBox" hidden class="c-field"><label for="rewardPick">Choose your reward</label>
              <select id="rewardPick" class="ff-select"><?php foreach ($rewards as $r): ?><option value="<?= (int)$r['id'] ?>" data-sub="<?= (int)$r['pts'] ?> points<?= $r['max_value'] !== null ? ' · up to Rs ' . number_format($r['max_value']) : '' ?>"><?= htmlspecialchars($r['label']) ?></option><?php endforeach; ?></select>
              <p class="c-hint" id="rewardHint">Now pick your free item:</p>
              <div class="c-rwgrid" id="rewardItems" role="radiogroup" aria-labelledby="rewardHint"></div>
              <div id="rewardOpts"></div>
            </div>
            <?php endif; ?>
          </div>
          <?php endif; ?>
        </section>

        <section data-step="3" class="c-costack" hidden>
          <div class="c-card"><h3>Almost done</h3><div id="reviewRows"></div></div>
        </section>
      </div>

      <div class="c-costack c-cosum" id="sumCol"><div class="c-card"><h3>Order summary</h3><ul class="c-lines" id="sumLines"></ul><dl class="c-sum" id="sumRows"></dl></div></div>
    </div>
  </div>
  <?php endif; ?>
</div>

<div class="c-done" id="doneBox" hidden>
  <span class="c-doneicon"><?= shopIcon('check', 34) ?></span>
  <h2>Order placed</h2>
  <p>Order <b id="doneId"></b>. The restaurant will confirm it shortly.</p>
  <p id="donePts"></p>
  <a class="c-cta auto" href="<?= $isLoggedIn ? 'orders.php' : '../index.php' ?>"><?= $isLoggedIn ? 'Track your order' : 'Back to the menu' ?></a>
</div>
</main>

<?php if (!$cantOrder): ?>
<div class="c-paybar" id="payBar">
  <button class="c-ghost c-back2" id="backBtn" type="button" hidden>← Back</button>
  <div><span>Total</span><b id="barTotal">—</b></div>
  <button class="c-cta" id="nextBtn" type="button">Continue to payment<?= shopIcon('arrow', 18) ?></button>
</div>
<?php endif; ?>
<div id="toast" class="toast" role="status" hidden></div>
<script>
const FFC = <?= json_encode([
    'loggedIn' => $isLoggedIn, 'types' => websiteOrderTypes(), 'hasSavedAddress' => (bool)$savedAddress, 'preOrder' => $isPreOrder, 'rate' => $redeemRate,
    'branches' => array_map(fn($b) => ['id' => (int)$b['id'], 'name' => $b['name']], $branches),
    'rewards'  => array_map(fn($r) => ['id' => $r['id'], 'label' => $r['label'], 'pts' => $r['pts'], 'max' => $r['max_value'], 'items' => rewardItems($r)], $rewards),
    'icons' => ['arrow' => shopIcon('arrow', 18), 'check' => shopIcon('check', 14), 'trash' => shopIcon('trash', 18)],
], JSON_HEX_TAG | JSON_HEX_AMP) ?>;
</script>
<script src="../js/select.js?v=<?= filemtime(__DIR__ . '/../js/select.js') ?>"></script>
<script src="../js/checkout.js?v=<?= filemtime(__DIR__ . '/../js/checkout.js') ?>"></script>
</body>
</html>
