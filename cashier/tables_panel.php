<?php
// cashier/tables_panel.php — Markup for the cashier's Tables panel (included by pos.php; behaviour in tables.js).
// Two views: the floor plan (js/ff-floor.js: bookings, walk-ins, moving a party) and the list of table tiles.
?>
<div class="cash-ov" id="tbOv" role="dialog" aria-modal="true" aria-labelledby="tbTitle" hidden>
  <div class="cash-sheet tb-sheet">
    <div class="cash-head">
      <h2 id="tbTitle">Tables</h2>
      <div class="tb-views" role="group" aria-label="View">
        <button type="button" class="tb-view" data-view="floor" aria-pressed="true">Floor</button>
        <button type="button" class="tb-view" data-view="list" aria-pressed="false">List</button>
      </div>
      <button type="button" class="cash-x" id="tbClose" aria-label="Close">&times;</button>
    </div>
    <p class="cash-offline" id="tbOffline" hidden>Tables need internet. Dine-in orders you type still save on this device.</p>
    <p class="cash-err" id="tbErr" role="alert" hidden></p>
    <div id="tbFloor" class="tb-floor" hidden></div>
    <div id="tbGrid" aria-live="polite"></div>
    <div id="tbDetail" hidden></div>
  </div>
</div>
