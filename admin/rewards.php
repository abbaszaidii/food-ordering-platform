<?php
// admin/rewards.php — Loyalty rewards (owner only): what customers can get for their points. The customer picks the
// actual free item at checkout from the menu categories chosen here; above the limit they pay the difference.
$activePage = 'settings';
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/deals_helper.php';
require_once '../config/order_helper.php';
require_once '../config/site_state.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

$msg = ''; $msgType = ''; $form = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $id = (int)($_POST['id'] ?? 0) ?: null;
        if (($_POST['action'] ?? '') === 'toggle') {
            db()->prepare('UPDATE loyalty_rewards SET active = NOT active WHERE id = ?')->execute([$id]);
        } else {
            $form = $_POST;
            saveLoyaltyReward(['name' => $_POST['name'] ?? '', 'points' => $_POST['points'] ?? 0, 'categories' => $_POST['categories'] ?? [],
                               'max_value' => $_POST['max_value'] ?? '', 'active' => !empty($_POST['active'])], $id);
        }
        header('Location: rewards.php?saved=1'); exit;
    } catch (OrderError $e) { $msg = $e->getMessage(); $msgType = 'err'; }
}
if (isset($_GET['saved'])) { $msg = 'Saved.'; $msgType = 'ok'; }

$rewards = allLoyaltyRewards();
$cats = db()->query("SELECT DISTINCT category FROM menu_items WHERE deleted_at IS NULL AND category <> '' ORDER BY category")->fetchAll(PDO::FETCH_COLUMN);
$edit = null;
foreach ($rewards as $r) if ((int)$r['id'] === (int)($_GET['edit'] ?? 0)) $edit = $r;
$sel = $form ? (array)($form['categories'] ?? []) : ($edit && $edit['categories'] ? explode(',', $edit['categories']) : []);
$rate = max(1, (int)(settings()['loyalty_redemption_rate'] ?? 1));
require '_layout.php';
?>
<h2 class="pg-h">Loyalty rewards</h2>
<p style="margin:4px 0 16px;color:var(--text2)">What customers can get for their points. At checkout they pick the actual item from the menu categories you choose; if it costs more than the limit, they pay the difference. GST is always charged on the full price.</p>
<p><a class="btn-g" href="settings.php">← Settings</a></p>
<?php if ($msg): ?><div class="alert <?= $msgType === 'ok' ? 'alert-ok' : 'alert-err' ?>" role="alert" style="margin:0 0 14px"><?= htmlspecialchars($msg) ?></div><?php endif; ?>

<div class="rw-grid">
  <section>
    <?php if (!$rewards): ?><div class="set-card" style="color:var(--text2)">No rewards yet. Add one with the form.</div><?php endif; ?>
    <ul class="rw-list">
      <?php foreach ($rewards as $r): $c = $r['categories'] ? str_replace(',', ', ', $r['categories']) : 'Any item'; ?>
        <li class="set-card <?= $r['active'] ? '' : 'is-off' ?>">
          <div><b><?= htmlspecialchars($r['name']) ?></b>
            <small><?= number_format($r['points']) ?> points · <?= htmlspecialchars($c) ?> · <?= $r['max_value'] !== null ? 'up to Rs ' . number_format($r['max_value']) : 'no limit' ?><?= $r['active'] ? '' : ' · Off' ?></small></div>
          <div class="rw-act">
            <a class="btn-g" href="?edit=<?= (int)$r['id'] ?>">Edit</a>
            <form method="post"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn-g" type="submit"><?= $r['active'] ? 'Switch off' : 'Switch on' ?></button></form>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
    <p style="color:var(--text3);font-size:13px">Money off with points: <?= $rate ?> point<?= $rate > 1 ? 's' : '' ?> = Rs 1 (change it in Settings › Loyalty Program).</p>
  </section>

  <form method="post" class="set-card" aria-labelledby="rwH">
    <h3 id="rwH"><?= $edit ? 'Edit ' . htmlspecialchars($edit['name']) : 'Add a reward' ?></h3>
    <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
    <div class="fg"><label class="fl" for="rwName">Name *</label><input class="fi" id="rwName" name="name" required maxlength="80" placeholder="Free Sandwich" value="<?= htmlspecialchars((string)($form['name'] ?? $edit['name'] ?? '')) ?>"></div>
    <div class="fg"><label class="fl" for="rwPts">Points needed *</label><input class="fi" id="rwPts" name="points" type="number" min="1" required value="<?= htmlspecialchars((string)($form['points'] ?? $edit['points'] ?? '')) ?>"></div>
    <fieldset class="fg rw-cats"><legend class="fl">The free item can come from</legend>
      <?php foreach ($cats as $c): ?><label><input type="checkbox" name="categories[]" value="<?= htmlspecialchars($c) ?>" <?= in_array($c, $sel, true) ? 'checked' : '' ?>> <?= htmlspecialchars(ucfirst($c)) ?></label><?php endforeach; ?>
      <small style="display:block;color:var(--text3)">Tick none for any item on the menu.</small>
    </fieldset>
    <div class="fg"><label class="fl" for="rwMax">Most the reward pays (Rs)</label><input class="fi" id="rwMax" name="max_value" type="number" min="0" step="10" placeholder="No limit" value="<?= htmlspecialchars((string)($form['max_value'] ?? ($edit && $edit['max_value'] !== null ? (float)$edit['max_value'] : ''))) ?>"><small style="color:var(--text3)">Above this, the customer pays the difference. Paid extras are always charged.</small></div>
    <label class="fg" style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="active" value="1" <?= !$edit || $edit['active'] || !empty($form['active']) ? 'checked' : '' ?>> Customers can choose it</label>
    <button class="btn-p" type="submit"><?= $edit ? 'Save changes' : 'Add reward' ?></button>
    <?php if ($edit): ?><a class="btn-g" href="rewards.php" style="margin-left:8px">Cancel</a><?php endif; ?>
  </form>
</div>
<style>
.rw-grid{display:grid;grid-template-columns:minmax(0,1fr) 360px;gap:18px;align-items:start}
@media (max-width:980px){.rw-grid{grid-template-columns:minmax(0,1fr)}}
.rw-list{list-style:none;margin:0 0 10px;padding:0;display:grid;gap:10px}
.rw-list li{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.rw-list li.is-off{opacity:.6}
.rw-list b{display:block;font-size:16px}.rw-list small{color:var(--text2)}
.rw-act{display:flex;gap:6px}
.rw-cats{border:0;padding:0;margin:0 0 12px;display:flex;flex-wrap:wrap;gap:6px 14px}
.rw-cats label{display:flex;gap:6px;align-items:center;min-height:36px}
</style>
<?php require '_layout_end.php'; ?>
