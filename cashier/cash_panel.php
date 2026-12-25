<?php
// cashier/cash_panel.php — Markup for the cashier's Cash panel (open shift, receive cash, paid out, close shift).
// Included by pos.php; behaviour is in cash.js, looks in cash.css.
$cashNotes = [5000, 1000, 500, 100, 50, 20, 10];
?>
<div class="cash-ov" id="cashOv" role="dialog" aria-modal="true" aria-labelledby="cashTitle" hidden>
  <div class="cash-sheet">
    <div class="cash-head">
      <h2 id="cashTitle">Cash</h2>
      <button type="button" class="cash-x" id="cashClose" aria-label="Close">&times;</button>
    </div>
    <p class="cash-offline" id="cashOffline" hidden>Cash actions need internet. Orders still save on this device.</p>
    <p class="cash-err" id="cashErr" role="alert" hidden></p>

    <!-- Opening a shift -->
    <form class="cash-pane" id="paneOpen" hidden>
      <p class="cash-lead">Count the cash in the drawer before taking orders.</p>
      <label class="cash-field" id="openBranchWrap" hidden>Branch you are working at
        <select class="pos-input" name="branch_id" id="openBranch"></select>
      </label>
      <label class="cash-field">Cash in the drawer now (Rs)
        <input class="pos-input" name="float" id="openFloat" type="number" min="0" step="1" inputmode="numeric" required>
      </label>
      <button class="pos-place" type="submit">Start shift</button>
    </form>

    <!-- Shift open: tabs -->
    <div id="paneShift" hidden>
      <p class="cash-meta" id="shiftMeta"></p>
      <div class="cash-tabs" role="tablist">
        <button type="button" role="tab" class="cash-tab on" data-tab="receive" aria-selected="true">Receive cash</button>
        <button type="button" role="tab" class="cash-tab" data-tab="paidout" aria-selected="false">Paid out</button>
        <button type="button" role="tab" class="cash-tab" data-tab="closeshift" aria-selected="false">Close shift</button>
      </div>

      <form class="cash-pane" data-pane="receive" id="formReceive">
        <label class="cash-field">From
          <select class="pos-input" name="person" id="recPerson" required></select>
        </label>
        <label class="cash-field">Amount (Rs)
          <input class="pos-input" name="amount" id="recAmount" type="number" min="1" step="1" inputmode="numeric" required>
        </label>
        <button class="pos-place" type="submit">Receive</button>
      </form>

      <form class="cash-pane" data-pane="paidout" id="formPaidOut" hidden>
        <label class="cash-field">Amount (Rs)
          <input class="pos-input" name="amount" type="number" min="1" step="1" inputmode="numeric" required>
        </label>
        <label class="cash-field">What for
          <input class="pos-input" name="reason" maxlength="120" placeholder="e.g. Ice, gas cylinder" required>
        </label>
        <button class="pos-place" type="submit">Record paid out</button>
      </form>

      <form class="cash-pane" data-pane="closeshift" id="formCloseShift" hidden>
        <p class="cash-lead">Count the drawer. You'll see what was expected after you submit.</p>
        <div class="cash-notes">
          <?php foreach ($cashNotes as $n): ?>
            <label><span>Rs <?= number_format($n) ?> ×</span><input class="pos-input" type="number" min="0" step="1" inputmode="numeric" data-note="<?= $n ?>" aria-label="Number of Rs <?= number_format($n) ?> notes"></label>
          <?php endforeach; ?>
          <label><span>Coins, Rs</span><input class="pos-input" type="number" min="0" step="1" inputmode="numeric" data-note="1" aria-label="Coins in rupees"></label>
        </div>
        <label class="cash-field">Total counted (Rs)
          <input class="pos-input" name="counted" id="closeCounted" type="number" min="0" step="1" inputmode="numeric" required>
        </label>
        <button class="pos-place" type="submit">Submit count and close shift</button>
      </form>
    </div>

    <!-- Result after closing -->
    <div class="cash-pane" id="paneResult" hidden>
      <div class="cash-result" id="resultBox">
        <div><span>Expected</span><b id="resExpected"></b></div>
        <div><span>Counted</span><b id="resCounted"></b></div>
        <div class="cash-diff"><span id="resLabel"></span><b id="resDiff"></b></div>
      </div>
      <button class="pos-place" type="button" id="startNext">Start the next shift</button>
    </div>
  </div>
</div>
