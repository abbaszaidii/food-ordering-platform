<?php
// cashier/clock_panel.php — Markup for Clock in / out at the till (included by pos.php; behaviour in clock.js).
?>
<div class="cash-ov" id="ckOv" role="dialog" aria-modal="true" aria-labelledby="ckTitle" hidden>
  <div class="cash-sheet ck-sheet">
    <div class="cash-head">
      <h2 id="ckTitle">Clock in / out</h2>
      <button type="button" class="cash-x" id="ckClose" aria-label="Close">&times;</button>
    </div>
    <p class="cash-offline" id="ckOffline" hidden>No internet. Punches are saved on this till and sent when it is back.</p>
    <div class="ck-problems" id="ckProblems" role="alert" hidden></div>
    <div id="ckPick">
      <p class="ck-lead">Tap your name, then type your PIN.</p>
      <input class="fi ck-search" id="ckSearch" type="search" placeholder="Find your name" aria-label="Find your name" hidden>
      <ul class="ck-grid" id="ckGrid" aria-live="polite"></ul>
    </div>
    <div id="ckPad" class="ck-pad" hidden>
      <div class="ck-who" id="ckWho"></div>
      <div class="ck-dots" id="ckDots" aria-live="polite" aria-label="PIN digits entered"><i></i><i></i><i></i><i></i></div>
      <p class="cash-err" id="ckErr" role="alert" hidden></p>
      <div class="ck-keys" role="group" aria-label="PIN keypad">
        <?php foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9] as $k): ?><button type="button" data-key="<?= $k ?>"><?= $k ?></button><?php endforeach; ?>
        <button type="button" data-key="back" aria-label="Back to names">Back</button>
        <button type="button" data-key="0">0</button>
        <button type="button" data-key="del" aria-label="Delete last digit">&#9003;</button>
      </div>
    </div>
    <div id="ckDone" class="ck-done" role="status" hidden></div>
    <?php if (!empty($showClockSetup)): ?><p class="ck-setup"><a href="clock-screen.php">Use this device as a clock-in screen</a> (stays open for staff, no cashier sign-in needed)</p><?php endif; ?>
  </div>
</div>
