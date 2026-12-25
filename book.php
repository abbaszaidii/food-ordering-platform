<?php
// book.php — Book a table on the website. Guests, day and time, then name and phone; staff confirm on WhatsApp.
// js/book.js runs the page against customer/book.php.
require_once 'config/db.php';
require_once 'config/settings_helper.php';
require_once 'config/shop_helper.php';
require_once 'config/branches_helper.php';
require_once 'config/order_helper.php';

$base = ''; $activeTab = 'menu';
$pageTitle = settings()['store_name'] . ' — Book a table';
$open = websiteBookingsOpen();
$branches = isMultiBranchEnabled() ? getActiveBranches() : [];
$phone = trim((string)(settings()['store_phone'] ?? '')) ?: trim((string)(settings()['whatsapp_number'] ?? ''));
require 'partials/shop_head.php';
require 'partials/shop_header.php';
?>
<main>
<div class="c-page bk" id="bookPage" data-api="customer/book.php">
  <h2 class="bk-title">Book a table</h2>
  <?php if (!$open): ?>
    <div class="c-empty big">
      <?= shopIcon('clock', 40) ?>
      <b>Table bookings are closed right now.</b>
      <span>Please call us<?= $phone ? ' on <a href="tel:' . htmlspecialchars(preg_replace('/[^0-9+]/', '', $phone)) . '">' . htmlspecialchars($phone) . '</a>' : '' ?>.</span>
      <a class="c-cta auto" href="index.php">See the menu</a>
    </div>
  <?php else: ?>
  <form id="bookForm" novalidate>
    <?php if (count($branches) > 1): ?>
    <div class="c-field">
      <label for="bkBranch">Branch</label>
      <select id="bkBranch" class="ff-select bk-select">
        <?php foreach ($branches as $b): ?><option value="<?= (int)$b['id'] ?>"><?= htmlspecialchars($b['name']) ?></option><?php endforeach; ?>
      </select>
    </div>
    <?php endif; ?>

    <fieldset class="bk-step">
      <legend>How many guests?</legend>
      <div class="bk-chips" id="bkParty" role="group" aria-label="Guests">
        <?php for ($i = 1; $i <= 12; $i++): ?><button type="button" class="bk-chip" data-party="<?= $i ?>" aria-pressed="false"><?= $i ?></button><?php endfor; ?>
      </div>
      <small class="c-hint">More than 12? Please call us.</small>
    </fieldset>

    <fieldset class="bk-step">
      <legend>Which day?</legend>
      <div class="bk-chips bk-scroll" id="bkDays" role="group" aria-label="Day"><span class="c-hint">Loading days…</span></div>
    </fieldset>

    <fieldset class="bk-step">
      <legend>What time?</legend>
      <div class="bk-chips" id="bkTimes" role="group" aria-label="Time"><span class="c-hint">Pick the guests and a day first.</span></div>
    </fieldset>

    <fieldset class="bk-step">
      <legend>Your details</legend>
      <div class="c-field"><label for="bkName">Name</label><input id="bkName" autocomplete="name" maxlength="120" required></div>
      <div class="c-field"><label for="bkPhone">WhatsApp number</label><input id="bkPhone" type="tel" inputmode="tel" autocomplete="tel" placeholder="03xx xxxxxxx" maxlength="30" required>
        <small class="c-hint">We confirm your table on WhatsApp.</small></div>
      <div class="c-field"><label for="bkNote">Note (optional)</label><input id="bkNote" maxlength="300" placeholder="Birthday, high chair, window seat…"></div>
      <div class="bk-hp" aria-hidden="true"><label for="bkWebsite">Website</label><input id="bkWebsite" tabindex="-1" autocomplete="off"></div>
    </fieldset>

    <p class="c-err" id="bkErr" role="alert" hidden></p>
    <button class="c-cta" id="bkSend" type="submit"><span>Send booking request</span><?= shopIcon('arrow', 18) ?></button>
  </form>
  <div class="c-empty big" id="bkDone" hidden>
    <?= shopIcon('check', 40) ?>
    <b>Thank you!</b>
    <span id="bkDoneText">We will confirm on WhatsApp shortly.</span>
    <a class="c-cta auto" href="index.php">See the menu</a>
  </div>
  <?php endif; ?>
</div>
</main>
<?php require 'partials/shop_tabs.php'; ?>
<?php if ($open): ?><script src="js/book.js?v=<?= filemtime(__DIR__ . '/js/book.js') ?>"></script><?php endif; ?>
</body>
</html>
