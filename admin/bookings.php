<?php
// admin/bookings.php — Table bookings for a day or a week: find, accept, decline, change, cancel, send WhatsApp.
// The owner sees every branch; a cashier sees their till's branch. Actions go through floor_api.php (same rules as the floor plan).
$activePage = 'bookings';
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/floor_helper.php';
if (empty($_SESSION['admin_id']) && empty($_SESSION['cashier_id'])) { header('Location: auth.php'); exit; }

$isOwner  = !empty($_SESSION['admin_id']);
$multi    = isMultiBranchEnabled();
$branches = $multi ? getActiveBranches() : [];
$branch   = $isOwner ? (int)($_GET['branch'] ?? 0) : (int)($_SESSION['cashier_branch'] ?? 0);
$view     = ($_GET['view'] ?? 'day') === 'week' ? 'week' : 'day';
$date     = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date'] ?? '')) ? $_GET['date'] : date('Y-m-d');
$from     = $view === 'week' ? date('Y-m-d', strtotime('monday this week', strtotime($date))) : $date;
$to       = $view === 'week' ? date('Y-m-d', strtotime($from . ' +6 days')) : $date;
$filter   = array_filter(['status' => $_GET['status'] ?? '', 'source' => $_GET['source'] ?? '', 'q' => trim((string)($_GET['q'] ?? ''))]);
if (isset($filter['status']) && !in_array($filter['status'], ['requested', 'confirmed', 'seated', 'completed', 'declined', 'cancelled', 'no_show'], true)) unset($filter['status']);
if (isset($filter['source']) && !in_array($filter['source'], BOOKING_SOURCES, true)) unset($filter['source']);
$rows   = bookingsOn($branch ?: null, $from, $to, $filter);
$totals = bookingTotals($branch ?: null, $from, $to);
$tables = db()->query('SELECT id, name, seats FROM dine_tables WHERE active = 1' . atBranchSql($branch ?: null) . ' ORDER BY sort_order, name')->fetchAll();
$noShows = [];
foreach ($rows as $r) $noShows[$r['phone_key']] ??= noShowCount($r['phone_key']);

$STATUS = ['requested' => 'Request', 'confirmed' => 'Booked', 'seated' => 'Seated', 'completed' => 'Done', 'declined' => 'Declined', 'cancelled' => 'Cancelled', 'no_show' => 'No-show'];
$SOURCE = ['website' => 'Website', 'phone' => 'Phone', 'whatsapp' => 'WhatsApp', 'walk_in' => 'In person'];
$TAGS   = ['birthday' => 'Birthday', 'vip' => 'VIP', 'advance_paid' => 'Advance paid'];
$link = fn(array $over) => 'bookings.php?' . http_build_query(array_filter(array_merge(['view' => $view, 'date' => $date, 'branch' => $isOwner ? $branch : null] + $filter, $over), fn($v) => $v !== null && $v !== '' && $v !== 0));
$step = $view === 'week' ? '7 days' : '1 day';
require '_layout.php';
?>
<div class="bk-top">
  <div>
    <h2 class="pg-h">Bookings</h2>
    <p style="margin:0;color:var(--text2)">Table bookings from your website and the ones staff take by phone or WhatsApp.</p>
  </div>
  <div class="bk-top-acts">
    <button type="button" class="btn-p" id="bkNew">+ Booking</button>
    <?php if ($isOwner): ?><a class="btn-g" href="tables.php#floorPlan">Open the floor plan</a><?php else: ?><a class="btn-g" href="../cashier/pos.php">Floor plan on the till</a><?php endif; ?>
  </div>
</div>
<?php if (bookingsPaused()): ?>
  <div class="alert alert-err" role="status" style="margin-bottom:12px">Website bookings are off. Customers can't book online; staff can still add bookings.<?= $isOwner ? ' <a href="settings.php#orderSwitches">Turn them on in Settings</a>.' : '' ?></div>
<?php endif; ?>

<div class="own-stats" style="margin-bottom:14px">
  <div class="dash-stat hero"><span>Bookings</span><b><?= $totals['bookings'] ?></b><small><?= $view === 'week' ? 'This week' : htmlspecialchars(date('D j M', strtotime($date))) ?></small></div>
  <div class="dash-stat"><span>Guests</span><b><?= $totals['guests'] ?></b><small>Not counting declined or cancelled</small></div>
  <div class="dash-stat <?= $totals['no_show_rate'] >= 20 ? 'warn' : '' ?>"><span>No-shows</span><b><?= $totals['no_show_rate'] ?>%</b><small>Of bookings that were due</small></div>
</div>

<form class="set-card bk-filters" method="get" role="search">
  <div class="bk-days" role="group" aria-label="Day or week">
    <a class="btn-g" href="<?= htmlspecialchars($link(['date' => date('Y-m-d', strtotime("$date -$step"))])) ?>" aria-label="Earlier">&lsaquo;</a>
    <input class="fi" type="date" name="date" value="<?= htmlspecialchars($date) ?>" aria-label="Date" style="width:auto">
    <a class="btn-g" href="<?= htmlspecialchars($link(['date' => date('Y-m-d', strtotime("$date +$step"))])) ?>" aria-label="Later">&rsaquo;</a>
    <select class="fi" name="view" aria-label="Show" style="width:auto"><option value="day" <?= $view === 'day' ? 'selected' : '' ?>>Day</option><option value="week" <?= $view === 'week' ? 'selected' : '' ?>>Week</option></select>
  </div>
  <?php if ($isOwner && $multi && count($branches) > 1): ?>
  <select class="fi" name="branch" aria-label="Branch" style="width:auto"><option value="0">All branches</option><?php foreach ($branches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $branch === (int)$b['id'] ? 'selected' : '' ?>><?= htmlspecialchars($b['name']) ?></option><?php endforeach; ?></select>
  <?php endif; ?>
  <select class="fi" name="status" aria-label="Status" style="width:auto"><option value="">Any status</option><?php foreach ($STATUS as $k => $l): ?><option value="<?= $k ?>" <?= ($filter['status'] ?? '') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
  <select class="fi" name="source" aria-label="From" style="width:auto"><option value="">Any source</option><?php foreach ($SOURCE as $k => $l): ?><option value="<?= $k ?>" <?= ($filter['source'] ?? '') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
  <input class="fi" name="q" value="<?= htmlspecialchars($filter['q'] ?? '') ?>" placeholder="Name or phone" aria-label="Search name or phone" style="flex:1;min-width:160px">
  <button class="btn-p" type="submit">Show</button>
</form>

<p class="bk-err alert alert-err" id="bkErr" role="alert" hidden></p>
<?php if (!$rows): ?>
  <div class="set-card" style="color:var(--text2)">No bookings <?= $filter ? 'match these filters' : ($view === 'week' ? 'this week' : 'on this day') ?>.</div>
<?php else: ?>
<div class="bk-list">
  <?php $lastDay = ''; foreach ($rows as $r):
    $day = substr($r['starts_at'], 0, 10);
    if ($view === 'week' && $day !== $lastDay): $lastDay = $day; ?><h3 class="bk-day"><?= htmlspecialchars(date('l j M', strtotime($day))) ?></h3><?php endif;
    $future = in_array($r['status'], ['requested', 'confirmed'], true);
    $ns = ($noShows[$r['phone_key']] ?? 0) - ($r['status'] === 'no_show' ? 1 : 0);   // other no-shows, not this one ?>
  <article class="set-card bk-row st-<?= $r['status'] ?>" data-id="<?= (int)$r['id'] ?>" data-at="<?= htmlspecialchars($r['starts_at']) ?>" data-table="<?= (int)$r['table_id'] ?>" data-note="<?= htmlspecialchars((string)$r['note']) ?>">
    <div class="bk-when"><b><?= date('g:i', strtotime($r['starts_at'])) ?></b><span><?= date('a', strtotime($r['starts_at'])) ?></span></div>
    <div class="bk-who">
      <b><?= htmlspecialchars($r['name']) ?></b>
      <span><?= (int)$r['party_size'] ?> guest<?= (int)$r['party_size'] === 1 ? '' : 's' ?> · <?= $r['table_name'] ? htmlspecialchars($r['table_name']) : 'No table yet' ?> · <a href="tel:<?= htmlspecialchars(preg_replace('/[^0-9+]/', '', $r['phone'])) ?>"><?= htmlspecialchars($r['phone']) ?></a> · <?= $SOURCE[$r['source']] ?? '' ?></span>
      <span class="bk-tags">
        <?php foreach (array_filter(explode(',', (string)$r['tags'])) as $t): ?><em class="bk-tag"><?= htmlspecialchars($TAGS[$t] ?? $t) ?></em><?php endforeach; ?>
        <?php if ($r['note']): ?><em class="bk-tag note"><?= htmlspecialchars($r['note']) ?></em><?php endif; ?>
        <?php if ($ns): ?><em class="bk-tag warn"><?= $ns ?> no-show<?= $ns > 1 ? 's' : '' ?> before</em><?php endif; ?>
        <?php if ($r['decline_reason']): ?><em class="bk-tag">Declined: <?= htmlspecialchars($r['decline_reason']) ?></em><?php endif; ?>
      </span>
    </div>
    <span class="bk-chip st-<?= $r['status'] ?>"><?= $STATUS[$r['status']] ?? $r['status'] ?></span>
    <div class="bk-acts">
      <?php if ($r['status'] === 'requested'): ?>
        <button type="button" class="btn-p" data-act="accept">Accept</button>
        <button type="button" class="btn-g" data-act="decline">Decline</button>
      <?php endif; ?>
      <?php if ($future): ?>
        <button type="button" class="btn-g" data-act="edit">Change</button>
        <button type="button" class="btn-g" data-act="cancel">Cancel</button>
      <?php endif; ?>
      <?php if (in_array($r['status'], ['confirmed', 'declined'], true)): ?><button type="button" class="btn-g" data-act="whatsapp">WhatsApp</button><?php endif; ?>
    </div>
  </article>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<dialog class="bk-dlg" id="bkDlg" aria-labelledby="bkDlgH">
  <form method="dialog" id="bkForm">
    <h3 id="bkDlgH">Change booking</h3>
    <div class="bk-2"><label class="fg"><span class="fl">Date</span><input class="fi" type="date" name="date" required></label><label class="fg"><span class="fl">Time</span><input class="fi" type="time" name="time" step="900" required></label></div>
    <label class="fg" id="bkTableWrap"><span class="fl">Table</span><select class="fi" name="table"><?php foreach ($tables as $t): ?><option value="<?= (int)$t['id'] ?>"><?= htmlspecialchars($t['name']) ?> · <?= (int)$t['seats'] ?> seats</option><?php endforeach; ?></select></label>
    <label class="fg"><span class="fl">Note</span><input class="fi" name="note" maxlength="300"></label>
    <p class="bk-dlg-err" role="alert" hidden></p>
    <div class="bk-dlg-acts"><button class="btn-p" value="save">Save</button><button class="btn-g" value="cancel" formnovalidate>Close</button></div>
  </form>
</dialog>

<dialog class="bk-dlg" id="bkNewDlg" aria-labelledby="bkNewH">
  <form method="dialog" id="bkNewForm">
    <h3 id="bkNewH">New booking</h3>
    <p style="margin:0 0 8px;color:var(--text2);font-size:14px">For a phone or WhatsApp booking. It is confirmed straight away.</p>
    <label class="fg"><span class="fl">Name</span><input class="fi" name="name" maxlength="120" required autocomplete="off"></label>
    <label class="fg"><span class="fl">Phone (WhatsApp)</span><input class="fi" name="phone" type="tel" inputmode="tel" maxlength="30" required autocomplete="off"></label>
    <div class="bk-2"><label class="fg"><span class="fl">Guests</span><input class="fi" name="party_size" type="number" min="1" max="30" value="2" required></label>
      <label class="fg"><span class="fl">From</span><select class="fi" name="source"><option value="phone">Phone</option><option value="whatsapp">WhatsApp</option><option value="walk_in">In person</option></select></label></div>
    <div class="bk-2"><label class="fg"><span class="fl">Date</span><input class="fi" type="date" name="date" value="<?= htmlspecialchars($date) ?>" required></label><label class="fg"><span class="fl">Time</span><input class="fi" type="time" name="time" step="900" value="19:00" required></label></div>
    <label class="fg"><span class="fl">Table</span><select class="fi" name="table_id"><?php foreach ($tables as $t): ?><option value="<?= (int)$t['id'] ?>"><?= htmlspecialchars($t['name']) ?> · <?= (int)$t['seats'] ?> seats</option><?php endforeach; ?></select></label>
    <div class="bk-tagpick"><?php foreach ($TAGS as $k => $l): ?><label><input type="checkbox" name="tag" value="<?= $k ?>"> <?= $l ?></label><?php endforeach; ?></div>
    <label class="fg"><span class="fl">Note</span><input class="fi" name="note" maxlength="300"></label>
    <p class="bk-dlg-err" role="alert" hidden></p>
    <div class="bk-dlg-acts"><button class="btn-p" value="save">Save booking</button><button class="btn-g" value="cancel" formnovalidate>Close</button></div>
  </form>
</dialog>

<style>
.bk-top-acts{display:flex;gap:8px;flex-wrap:wrap}.bk-top-acts .btn-p,.bk-top-acts .btn-g{width:auto;flex:none}
.bk-tagpick{display:flex;flex-wrap:wrap;gap:10px;margin:4px 0 8px}.bk-tagpick label{display:flex;gap:6px;align-items:center;font-weight:700;font-size:14px}
.bk-top .btn-p,.bk-filters .btn-p,.bk-acts .btn-p,.bk-acts .btn-g,.bk-dlg-acts .btn-p,.bk-dlg-acts .btn-g{width:auto;flex:none}
.bk-top{display:flex;align-items:flex-end;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:14px}
.bk-filters{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:14px}
.bk-days{display:flex;gap:6px;align-items:center}
.bk-list{display:grid;gap:8px}
.bk-day{margin:12px 0 2px;font-size:16px}
.bk-row{display:grid;grid-template-columns:62px minmax(0,1fr) auto auto;gap:12px;align-items:center;margin:0;padding:12px 14px}
.bk-row.st-declined,.bk-row.st-cancelled{opacity:.6}
.bk-when{text-align:center;line-height:1}.bk-when b{font-size:22px;display:block}.bk-when span{font-size:12px;color:var(--text2);font-weight:700;text-transform:uppercase}
.bk-who b{font-size:17px;display:block}.bk-who>span{display:block;color:var(--text2);font-size:14px;margin-top:2px;overflow-wrap:anywhere}
.bk-tags{display:flex;flex-wrap:wrap;gap:4px;margin-top:4px}
.bk-tag{font-style:normal;font-size:12px;font-weight:800;border-radius:6px;padding:2px 7px;background:var(--bg3,#efe9dc)}.bk-tag.note{background:#fff1c2;color:#7a5a00}.bk-tag.warn{background:#fbd3cf;color:#a3271c}
.bk-chip{font-size:12px;font-weight:800;text-transform:uppercase;border-radius:8px;padding:5px 9px;background:#eee;white-space:nowrap}
.bk-chip.st-requested{background:#fbce0b;color:#1d1b16}.bk-chip.st-confirmed{background:#cfe3fb;color:#1a4f8a}.bk-chip.st-seated{background:#bfe9eb;color:#0b5d62}
.bk-chip.st-completed{background:#e3f4ea;color:#14724a}.bk-chip.st-no_show{background:#fbd3cf;color:#a3271c}
.bk-acts{display:flex;flex-wrap:wrap;gap:6px;justify-content:flex-end}
.bk-dlg{border:0;border-radius:16px;padding:18px;max-width:420px;width:calc(100% - 32px)}.bk-dlg::backdrop{background:rgba(0,0,0,.45)}
.bk-dlg h3{margin:0 0 12px}.bk-2{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.bk-dlg-err{color:#a3271c;font-weight:800}.bk-dlg-acts{display:flex;gap:8px;margin-top:10px}
@media (max-width:700px){.bk-row{grid-template-columns:52px minmax(0,1fr)}.bk-chip{grid-column:2;justify-self:start}.bk-acts{grid-column:1/-1;justify-content:flex-start}}
</style>
<script>
(function () {
  const err = document.getElementById('bkErr');
  const branch = <?= json_encode($isOwner ? $branch : 0) ?>;
  async function call(action, fields) {
    const fd = new FormData();
    fd.append('action', action);
    if (branch) fd.append('branch', branch);
    Object.entries(fields).forEach(([k, v]) => fd.append(k, v));
    const r = await fetch('floor_api.php', { method: 'POST', body: fd, credentials: 'same-origin' });
    const body = await r.json().catch(() => ({ error: 'The server did not answer. Try again.' }));
    if (!r.ok || body.error) throw new Error(body.error || 'Please try again.');
    return body;
  }
  const show = m => { err.textContent = m; err.hidden = !m; if (m) err.scrollIntoView({ block: 'center' }); };
  async function sendWa(url) {
    if (await ffConfirm('WhatsApp opens with the message filled in. Press send there.', { title: 'Send the customer a WhatsApp?', ok: 'Open WhatsApp', cancel: 'Not now' })) window.open(url, '_blank', 'noopener');
  }
  document.querySelector('.bk-list')?.addEventListener('click', async e => {
    const b = e.target.closest('[data-act]'); if (!b) return;
    const row = b.closest('.bk-row'), id = row.dataset.id;
    show('');
    try {
      if (b.dataset.act === 'accept') {
        const { tables } = await call('free_tables', { booking: id });
        if (!tables.length) return show('No table is free then for this party. Decline it, or change another booking first.');
        return openDialog(row, 'accept', tables);
      }
      if (b.dataset.act === 'decline') {
        const reason = await ffPrompt('The customer sees this in the WhatsApp message.', { title: 'Why can\'t you take this booking?', ok: 'Decline', placeholder: 'For example: fully booked that evening' });
        if (!reason || !reason.trim()) return;
        const out = await call('decline', { booking: id, reason });
        await sendWa(out.whatsapp); return location.reload();
      }
      if (b.dataset.act === 'cancel') {
        if (!(await ffConfirm('The table becomes free for that time.', { title: 'Cancel this booking?', ok: 'Cancel booking', cancel: 'Keep it', danger: true }))) return;
        await call('cancel', { booking: id }); return location.reload();
      }
      if (b.dataset.act === 'whatsapp') { const out = await call('whatsapp', { booking: id }); return window.open(out.whatsapp, '_blank', 'noopener'); }
      if (b.dataset.act === 'edit') return openDialog(row, 'edit', null);
    } catch (ex) { show(ex.message); }
  });

  // New phone / WhatsApp booking (confirmed straight away), then offer the WhatsApp confirmation
  document.getElementById('bkNew').addEventListener('click', () => {
    const dlg = document.getElementById('bkNewDlg'), f = document.getElementById('bkNewForm'), dErr = dlg.querySelector('.bk-dlg-err');
    if (!f.table_id.options.length) return ffAlert('Add your tables first on the Tables page.', { title: 'No tables yet' });
    dErr.hidden = true;
    f.onsubmit = async e => {
      if (e.submitter && e.submitter.value === 'cancel') return;
      e.preventDefault();
      try {
        const out = await call('book', { name: f.name.value, phone: f.phone.value, party_size: f.party_size.value, source: f.source.value, table_id: f.table_id.value,
          starts_at: `${f.date.value} ${f.time.value}:00`, note: f.note.value, tags: [...f.querySelectorAll('[name=tag]:checked')].map(x => x.value).join(',') });
        dlg.close();
        await sendWa((await call('whatsapp', { booking: out.id })).whatsapp);
        location.href = 'bookings.php?date=' + f.date.value;
      } catch (ex) { dErr.textContent = ex.message; dErr.hidden = false; }
    };
    dlg.showModal();
  });

  // One dialog for Accept (pick a free table) and Change (time, table, note)
  function openDialog(row, mode, freeTables) {
    const dlg = document.getElementById('bkDlg'), f = document.getElementById('bkForm'), dErr = dlg.querySelector('.bk-dlg-err');
    const at = row.dataset.at;
    dlg.querySelector('h3').textContent = mode === 'accept' ? 'Accept: pick a table' : 'Change booking';
    f.date.value = at.slice(0, 10); f.time.value = at.slice(11, 16); f.note.value = row.dataset.note || '';
    const req = row.classList.contains('st-requested');   // a request gets its table on Accept, not here
    f.date.closest('.bk-2').hidden = mode === 'accept'; f.note.closest('.fg').hidden = mode === 'accept';
    document.getElementById('bkTableWrap').hidden = mode === 'edit' && req;
    const sel = f.table;
    if (!sel.dataset.all) sel.dataset.all = sel.innerHTML;
    sel.innerHTML = freeTables ? freeTables.map(t => `<option value="${t.id}">${t.name.replace(/[<&]/g, '')} · ${t.seats} seats · ${t.area.replace(/[<&]/g, '')}</option>`).join('') : sel.dataset.all;
    if (!freeTables && +row.dataset.table) sel.value = row.dataset.table;
    dErr.hidden = true;
    f.onsubmit = async e => {
      if (e.submitter && e.submitter.value === 'cancel') return;
      e.preventDefault();
      try {
        if (mode === 'accept') { const out = await call('accept', { booking: row.dataset.id, table: sel.value }); dlg.close(); await sendWa(out.whatsapp); }
        else { await call('edit', { booking: row.dataset.id, table: req ? 0 : sel.value, starts_at: `${f.date.value} ${f.time.value}:00`, note: f.note.value }); dlg.close(); }
        location.reload();
      } catch (ex) { dErr.textContent = ex.message; dErr.hidden = false; }
    };
    dlg.showModal();
  }
})();
</script>
<?php require '_layout_end.php'; ?>
