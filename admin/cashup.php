<?php
// admin/cashup.php — The owner's view of every drawer: open and closed shifts, shortages, and cash still with staff.
$activePage = 'cashup';
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/cash_helper.php';
require_once '../config/site_state.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

$msg = ''; $msgType = '';
$multi    = isMultiBranchEnabled();
$branches = getActiveBranches();
$names    = array_column($branches, 'name', 'id');
$filter   = $multi && isset($_GET['b']) && $_GET['b'] !== '' ? (int)$_GET['b'] : null;
$keep     = $filter !== null ? '?b=' . $filter : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (($_POST['action'] ?? '') === 'owner_receive') {
            [$type, $id] = array_pad(explode(':', (string)($_POST['person'] ?? '')), 2, 0);
            receiveCash((string)$type, (int)$id, round((float)($_POST['amount'] ?? 0), 2), 'owner', null, null, substr((string)($_POST['client_ref'] ?? ''), 0, 32), date('Y-m-d H:i:s'));
            header('Location: cashup.php' . $keep . ($keep ? '&' : '?') . 'got=1'); exit;
        }
        if (($_POST['action'] ?? '') === 'cash_settings') {
            $tolIn = (int)($_POST['cash_tolerance'] ?? 50);
            $hrsIn = (int)($_POST['cashup_overdue_hours'] ?? 16);
            if ($tolIn < 0 || $tolIn > 5000) throw new CashError('The OK range must be between Rs 0 and Rs 5,000.');
            if ($hrsIn < 1 || $hrsIn > 72) throw new CashError('Hours must be between 1 and 72.');
            saveSetting('cash_tolerance', (string)$tolIn);
            saveSetting('cashup_overdue_hours', (string)$hrsIn);
            header('Location: cashup.php' . $keep . ($keep ? '&' : '?') . 'set=1'); exit;
        }
        if (($_POST['action'] ?? '') === 'owner_note') {
            db()->prepare('UPDATE cash_shifts SET owner_note = ? WHERE id = ? AND closed_at IS NOT NULL')->execute([mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255) ?: null, (int)($_POST['shift_id'] ?? 0)]);
            header('Location: cashup.php?shift=' . (int)($_POST['shift_id'] ?? 0)); exit;
        }
    } catch (CashError $e) {
        $msg = $e->getMessage(); $msgType = 'err';
    }
}
if (isset($_GET['got'])) { $msg = 'Cash received by you. It does not change any drawer.'; $msgType = 'ok'; }
if (isset($_GET['set'])) { $msg = 'Cash-up settings saved.'; $msgType = 'ok'; }

$tol  = cashTolerance();
$rs   = fn($n) => 'Rs ' . number_format((float)$n);
$who  = [];
foreach (db()->query('SELECT id, name FROM cashiers') as $c) $who[(int)$c['id']] = $c['name'];
$branchName = fn($b) => (int)$b === 0 ? 'Shop' : ($names[(int)$b] ?? 'Branch #' . (int)$b);
$where = $filter !== null ? 'WHERE branch_id = ' . drawerOf($filter) : '';
$open   = db()->query("SELECT * FROM cash_shifts " . ($where ? $where . ' AND' : 'WHERE') . " closed_at IS NULL ORDER BY opened_at")->fetchAll();
$closed = db()->query("SELECT * FROM cash_shifts " . ($where ? $where . ' AND' : 'WHERE') . " closed_at IS NOT NULL ORDER BY closed_at DESC LIMIT 300")->fetchAll();
$holders = peopleHoldingCash($filter !== null ? drawerOf($filter) : null);

$detail = null; $entries = [];
if (isset($_GET['shift'])) {
    $s = db()->prepare('SELECT * FROM cash_shifts WHERE id = ?');
    $s->execute([(int)$_GET['shift']]);
    if ($detail = $s->fetch()) {
        $s = db()->prepare('SELECT * FROM cash_entries WHERE shift_id = ? ORDER BY created_at, id');
        $s->execute([$detail['id']]);
        $entries = $s->fetchAll();
    }
}
$kindLabel = ['order' => 'Cash order', 'handover' => 'Handed in', 'paid_out' => 'Paid out', 'adjustment' => 'Adjustment'];
$statusOf = function (array $sh) use ($tol) {
    $d = (float)$sh['counted'] - (float)$sh['expected'];
    return [cashStatus($d, $tol), $d];
};
$tone = ['ok' => 'var(--st-good)', 'over' => 'var(--st-warn)', 'short' => 'var(--st-bad)'];
require '_layout.php';
?>
<div style="display:flex;align-items:flex-end;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:14px">
  <div>
    <h2 class="pg-h">Cash-up</h2>
    <p style="margin:0;color:var(--text2)">Every drawer counted at the end of each shift, and cash still held by riders and salesmen. Differences up to <?= $rs($tol) ?> count as OK.</p>
  </div>
  <?php if ($multi && $branches): ?>
    <form method="get"><label class="fl" for="cuBranch" style="display:block">Branch</label>
      <select class="fi" id="cuBranch" name="b" onchange="this.form.submit()"><option value="">All branches</option>
        <?php foreach ($branches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $filter === (int)$b['id'] ? 'selected' : '' ?>><?= htmlspecialchars($b['name']) ?></option><?php endforeach; ?>
      </select><noscript><button class="btn-g">Show</button></noscript></form>
  <?php endif; ?>
</div>
<?php if ($msg): ?><div class="alert <?= $msgType === 'ok' ? 'alert-ok' : 'alert-err' ?>" role="alert" style="margin-bottom:14px"><?= htmlspecialchars($msg) ?></div><?php endif; ?>

<?php if ($detail): [$st, $d] = $detail['closed_at'] ? $statusOf($detail) : [null, 0]; ?>
  <div class="set-card" style="margin-bottom:18px">
    <a href="cashup.php" style="font-weight:700">&larr; All shifts</a>
    <h3 style="margin:10px 0 4px">Shift #<?= (int)$detail['id'] ?> · <?= htmlspecialchars($branchName($detail['branch_id'])) ?></h3>
    <p style="margin:0 0 12px;color:var(--text2)">Opened <?= date('j M, g:i a', strtotime($detail['opened_at'])) ?> by <?= htmlspecialchars($who[(int)$detail['opened_by']] ?? 'cashier') ?> with <?= $rs($detail['opening_float']) ?><?= $detail['closed_at'] ? ' · closed ' . date('j M, g:i a', strtotime($detail['closed_at'])) . ' by ' . htmlspecialchars($who[(int)$detail['closed_by']] ?? 'cashier') : ' · still open' ?></p>
    <div style="overflow-x:auto"><table class="ot" style="min-width:520px">
      <thead><tr><th>Time</th><th>What</th><th>Details</th><th style="text-align:right">Amount</th></tr></thead>
      <tbody>
        <tr><td><?= date('g:i a', strtotime($detail['opened_at'])) ?></td><td>Opening cash</td><td></td><td style="text-align:right"><?= $rs($detail['opening_float']) ?></td></tr>
        <?php foreach ($entries as $e): ?>
          <tr><td><?= date('g:i a', strtotime($e['created_at'])) ?></td><td><?= $kindLabel[$e['kind']] ?></td><td><?= $e['order_id'] ? 'Order #' . htmlspecialchars($e['order_id']) . ' ' : '' ?><?= htmlspecialchars((string)$e['note']) ?></td><td style="text-align:right;color:<?= $e['amount'] < 0 ? 'var(--st-bad)' : 'inherit' ?>"><?= ($e['amount'] < 0 ? '−' : '') . $rs(abs((float)$e['amount'])) ?></td></tr>
        <?php endforeach; ?>
        <tr><td></td><td colspan="2"><b><?= $detail['closed_at'] ? 'Expected at closing' : 'Expected so far' ?></b></td><td style="text-align:right"><b><?= $rs($detail['closed_at'] ? $detail['expected'] : expectedCash((int)$detail['id'])) ?></b></td></tr>
        <?php if ($detail['closed_at']): ?>
          <tr><td></td><td colspan="2"><b>Counted</b></td><td style="text-align:right"><b><?= $rs($detail['counted']) ?></b></td></tr>
          <tr><td></td><td colspan="2"><b style="color:<?= $tone[$st] ?>"><?= ['ok' => 'OK', 'over' => 'Over', 'short' => 'Short'][$st] ?></b></td><td style="text-align:right"><b style="color:<?= $tone[$st] ?>"><?= ($d < 0 ? '−' : ($d > 0 ? '+' : '')) . $rs(abs($d)) ?></b></td></tr>
        <?php endif; ?>
      </tbody>
    </table></div>
    <?php if ($detail['closed_at']): ?>
      <form method="post" style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
        <input type="hidden" name="action" value="owner_note"><input type="hidden" name="shift_id" value="<?= (int)$detail['id'] ?>">
        <div class="fg" style="flex:1 1 280px;margin:0"><label class="fl" for="cuNote">Your note</label><input class="fi" id="cuNote" name="note" maxlength="255" value="<?= htmlspecialchars((string)$detail['owner_note']) ?>" placeholder="e.g. Rs 500 short, taken from salary"></div>
        <button class="btn-p" type="submit">Save note</button>
      </form>
    <?php endif; ?>
  </div>
<?php endif; ?>

<div class="cu-grid">
  <section>
    <h3 style="margin:0 0 10px">Open now</h3>
    <?php if (!$open): ?>
      <div class="set-card" style="color:var(--text2);margin-bottom:18px">No shift is open. The cashier screen asks for the opening cash before the first order.</div>
    <?php else: ?>
      <div class="cu-open">
        <?php foreach ($open as $sh): ?>
          <a class="set-card cu-card" href="?shift=<?= (int)$sh['id'] ?>">
            <span><?= htmlspecialchars($branchName($sh['branch_id'])) ?> · since <?= date('g:i a', strtotime($sh['opened_at'])) ?></span>
            <b><?= $rs(expectedCash((int)$sh['id'])) ?></b>
            <small>expected in the drawer now · <?= htmlspecialchars($who[(int)$sh['opened_by']] ?? 'cashier') ?></small>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <h3 style="margin:18px 0 10px">Closed shifts</h3>
    <?php if (!$closed): ?>
      <div class="set-card" style="color:var(--text2)">No shifts closed yet.</div>
    <?php else: ?>
      <div class="set-card" style="padding:0;overflow-x:auto">
        <table class="ot" style="min-width:640px">
          <thead><tr><th>Closed</th><?= $multi ? '<th>Branch</th>' : '' ?><th>By</th><th style="text-align:right">Expected</th><th style="text-align:right">Counted</th><th style="text-align:right">Difference</th></tr></thead>
          <tbody data-pager="20" data-pager-fit data-pager-label="Shift pages">
          <?php foreach ($closed as $sh): [$st, $d] = $statusOf($sh); ?>
            <tr style="cursor:pointer" onclick="location.href='?shift=<?= (int)$sh['id'] ?>'">
              <td><a href="?shift=<?= (int)$sh['id'] ?>"><?= date('j M, g:i a', strtotime($sh['closed_at'])) ?></a><?= $sh['owner_note'] ? '<br><small style="color:var(--text3)">' . htmlspecialchars($sh['owner_note']) . '</small>' : '' ?></td>
              <?= $multi ? '<td>' . htmlspecialchars($branchName($sh['branch_id'])) . '</td>' : '' ?>
              <td><?= htmlspecialchars($who[(int)$sh['closed_by']] ?? 'cashier') ?></td>
              <td style="text-align:right"><?= $rs($sh['expected']) ?></td>
              <td style="text-align:right"><?= $rs($sh['counted']) ?></td>
              <td style="text-align:right;font-weight:800;color:<?= $tone[$st] ?>"><?= abs($d) < 1 ? 'OK' : ($st === 'ok' ? 'OK · ' : '') . ($d < 0 ? ($st === 'ok' ? 'short ' : 'Short ') : ($st === 'ok' ? 'over ' : 'Over ')) . $rs(abs($d)) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <aside class="set-card">
    <h3 style="margin:0 0 6px">Cash with staff</h3>
    <p style="margin:0 0 12px;font-size:14px;color:var(--text2)">Riders' cash-on-delivery and salesmen's Car orders not yet handed in.</p>
    <?php if (!$holders): ?>
      <p style="margin:0;color:var(--st-good);font-weight:700">Everyone has handed in their cash.</p>
    <?php else: ?>
      <ul class="cu-holders">
        <?php foreach ($holders as $p): ?>
          <li>
            <div><b><?= htmlspecialchars($p['name']) ?></b> <small>(<?= $p['type'] ?>)</small><br><small style="color:var(--text3)"><?= $p['last_handover_at'] ? 'Last handed in ' . date('j M, g:i a', strtotime($p['last_handover_at'])) : 'Never handed in' ?></small></div>
            <b style="color:<?= $p['amount'] > 0 ? 'var(--st-warn)' : 'var(--st-bad)' ?>"><?= ($p['amount'] < 0 ? 'Owed ' : '') . $rs(abs($p['amount'])) ?></b>
            <?php if ($p['amount'] > 0): ?>
            <form method="post" class="cu-recv">
              <input type="hidden" name="action" value="owner_receive"><input type="hidden" name="person" value="<?= $p['type'] . ':' . $p['id'] ?>"><input type="hidden" name="client_ref" value="<?= bin2hex(random_bytes(12)) ?>">
              <label class="sr" for="amt<?= $p['type'] . $p['id'] ?>">Amount received</label>
              <input class="fi" id="amt<?= $p['type'] . $p['id'] ?>" name="amount" type="number" min="1" max="<?= (int)floor($p['amount']) ?>" step="1" value="<?= (int)round($p['amount']) ?>">
              <button class="btn-g" type="submit">Received by me</button>
            </form>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php $mine = ownerReceipts(date('Y-m-d 00:00:00', strtotime('-6 days')), date('Y-m-d 23:59:59')); $todayMine = array_sum(array_map(fn($h) => substr($h['created_at'], 0, 10) === date('Y-m-d') ? (float)$h['amount'] : 0, $mine)); ?>
    <h3 style="margin:18px 0 4px">Cash you received</h3>
    <p style="margin:0 0 8px;font-size:13.5px;color:var(--text2)">Money riders and salesmen handed to you directly. It is in your hand, not in a till drawer. Today: <b><?= $rs($todayMine) ?></b></p>
    <?php if (!$mine): ?><p style="margin:0;color:var(--text3);font-size:13.5px">Nothing in the last 7 days.</p>
    <?php else: ?><ul class="cu-mine"><?php foreach ($mine as $h): ?><li><span><?= htmlspecialchars($h['name']) ?> <small>(<?= $h['person_type'] ?>) · <?= date('j M, g:i a', strtotime($h['created_at'])) ?></small></span><b><?= $rs($h['amount']) ?></b></li><?php endforeach; ?></ul><?php endif; ?>
    <details style="margin-top:16px">
      <summary style="cursor:pointer;font-weight:700">Cash-up settings</summary>
      <form method="post" style="margin-top:10px">
        <input type="hidden" name="action" value="cash_settings">
        <div class="fg"><label class="fl" for="cuTol">Count as OK if within (Rs)</label><input class="fi" id="cuTol" name="cash_tolerance" type="number" min="0" max="5000" value="<?= (int)$tol ?>"></div>
        <div class="fg"><label class="fl" for="cuHrs">Warn if a shift stays open longer than (hours)</label><input class="fi" id="cuHrs" name="cashup_overdue_hours" type="number" min="1" max="72" value="<?= (int)(settings()['cashup_overdue_hours'] ?? 16) ?>"></div>
        <button class="btn-p" type="submit">Save</button>
      </form>
    </details>
  </aside>
</div>
<style>
.cu-grid{display:grid;grid-template-columns:minmax(0,1fr) 340px;gap:18px;align-items:start}
@media (max-width:980px){.cu-grid{grid-template-columns:minmax(0,1fr)}}
.cu-open{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:12px}
.cu-card{display:flex;flex-direction:column;gap:2px;text-decoration:none;color:inherit;margin:0}
.cu-card span{font-size:14px;color:var(--text2)}.cu-card b{font-size:28px;font-variant-numeric:tabular-nums}.cu-card small{color:var(--text3)}
.cu-holders{list-style:none;margin:0;padding:0;display:grid;gap:12px}
.cu-holders li{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:6px 10px;align-items:center;padding-bottom:12px;border-bottom:1px solid var(--border)}
.cu-recv{grid-column:1/-1;display:flex;gap:8px}.cu-recv .fi{max-width:130px}
.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}
</style>
<style>.cu-mine{list-style:none;margin:0;padding:0}.cu-mine li{display:flex;justify-content:space-between;gap:10px;padding:7px 0;border-top:1px solid var(--border);font-size:14px}.cu-mine small{color:var(--text3)}</style>
<?php require '_layout_end.php'; ?>
