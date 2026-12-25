<?php
// admin/reviews.php — The owner switches customer reviews on or off and approves each one before it shows.
$activePage = 'reviews';
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/shop_helper.php';
require_once '../config/review_helper.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);
    if ($action === 'toggle') {
        saveSetting('reviews_enabled', reviewsEnabled() ? '0' : '1');
    } elseif ($action === 'approve' || $action === 'hide') {
        db()->prepare('UPDATE reviews SET status = ? WHERE id = ?')->execute([$action === 'approve' ? 'approved' : 'hidden', $id]);
    } elseif ($action === 'delete') {
        db()->prepare('DELETE FROM reviews WHERE id = ?')->execute([$id]);
    }
    header('Location: reviews.php' . (isset($_GET['show']) ? '?show=' . urlencode((string)$_GET['show']) : '')); exit;
}

$show   = in_array($_GET['show'] ?? '', ['approved', 'hidden'], true) ? $_GET['show'] : 'pending';
$counts = ['pending' => 0, 'approved' => 0, 'hidden' => 0];
foreach (db()->query('SELECT status, COUNT(*) n FROM reviews GROUP BY status') as $r) $counts[$r['status']] = (int)$r['n'];
$avg  = (float)db()->query("SELECT AVG(rating) FROM reviews WHERE status = 'approved'")->fetchColumn();
$list = db()->prepare('SELECT * FROM reviews WHERE status = ? ORDER BY created_at DESC LIMIT 200');
$list->execute([$show]);
$list = $list->fetchAll();
$on   = reviewsEnabled();
$tabs = ['pending' => 'Waiting', 'approved' => 'Showing', 'hidden' => 'Hidden'];
require '_layout.php';
?>
<div style="display:flex;align-items:flex-end;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:16px">
  <div>
    <h2 class="pg-h">Customer Reviews</h2>
    <p>Customers rate their delivered orders. A review shows on your website only after you approve it.</p>
  </div>
  <form method="post" class="rv-switch">
    <input type="hidden" name="action" value="toggle">
    <span><b>Reviews are <?= $on ? 'on' : 'off' ?></b><?= $on ? 'Customers can rate orders and see approved reviews.' : 'Customers cannot rate orders and no reviews show.' ?></span>
    <button type="submit" role="switch" aria-checked="<?= $on ? 'true' : 'false' ?>" aria-label="Customer reviews" class="rv-toggle <?= $on ? 'on' : '' ?>"><i></i></button>
  </form>
</div>

<div class="stat-cards">
  <div class="sc"><div class="sc-label">Average rating</div><div class="sc-val"><?= $counts['approved'] ? number_format($avg, 1) : '—' ?></div></div>
  <div class="sc"><div class="sc-label">Waiting for you</div><div class="sc-val"><?= $counts['pending'] ?></div></div>
  <div class="sc"><div class="sc-label">Showing on website</div><div class="sc-val"><?= $counts['approved'] ?></div></div>
  <div class="sc"><div class="sc-label">Hidden</div><div class="sc-val"><?= $counts['hidden'] ?></div></div>
</div>

<div class="rv-tabs" role="tablist">
  <?php foreach ($tabs as $k => $label): ?>
    <a class="settings-tab <?= $show === $k ? 'active' : '' ?>" href="?show=<?= $k ?>" role="tab" aria-selected="<?= $show === $k ? 'true' : 'false' ?>"><?= $label ?> (<?= $counts[$k] ?>)</a>
  <?php endforeach; ?>
</div>

<?php if (!$list): ?>
  <div class="set-card rv-empty"><?= $show === 'pending' ? ($on ? 'No new reviews. When a customer rates a delivered order, it appears here.' : 'Reviews are off. Switch them on above to let customers rate their orders.') : 'Nothing here yet.' ?></div>
<?php else: ?>
  <div class="rv-list" data-pager="9" data-pager-label="Review pages">
  <?php foreach ($list as $r): ?>
    <article class="set-card rv">
      <header>
        <?= reviewStars((int)$r['rating'], 18) ?>
        <span><b><?= htmlspecialchars($r['customer_name'] ?: 'Customer') ?></b> · Order <?= htmlspecialchars($r['order_id']) ?> · <?= date('j M Y, g:i a', strtotime($r['created_at'])) ?></span>
      </header>
      <p><?= $r['comment'] !== '' ? htmlspecialchars($r['comment']) : '<i>No comment, stars only.</i>' ?></p>
      <form method="post" class="rv-acts">
        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <?php if ($r['status'] !== 'approved'): ?><button class="acc-btn" name="action" value="approve">Show on website</button><?php endif; ?>
        <?php if ($r['status'] !== 'hidden'): ?><button class="btn-g" name="action" value="hide">Hide</button><?php endif; ?>
        <button class="rej-btn" name="action" value="delete" data-confirm="This cannot be undone." data-confirm-title="Delete this review?" data-confirm-ok="Delete" data-danger>Delete</button>
      </form>
    </article>
  <?php endforeach; ?>
  </div>
<?php endif; ?>

<style>
.rv-switch{display:flex;align-items:center;gap:14px;background:var(--bg2);border:1px solid var(--border);border-radius:12px;padding:10px 14px;max-width:440px}
.rv-switch span{font-size:14px;color:var(--text2)}.rv-switch b{display:block;font-size:16px;color:var(--text)}
.rv-toggle{flex:none;position:relative;width:58px;height:34px;border-radius:99px;border:0;background:var(--bg4);cursor:pointer}
.rv-toggle i{position:absolute;top:4px;left:4px;width:26px;height:26px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.3);transition:transform .2s}
.rv-toggle.on{background:var(--brand-ink)}.rv-toggle.on i{transform:translateX(24px)}
.rv-tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px}
.rv-tabs .settings-tab{display:inline-flex;align-items:center;text-decoration:none}
.rv-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:12px}
.rv{display:flex;flex-direction:column;gap:8px;margin:0}
.rv header{display:flex;flex-wrap:wrap;align-items:center;gap:6px 10px;font-size:14px;color:var(--text2)}
.rv header b{color:var(--text)}
.rv p{margin:0;font-size:15.5px;line-height:1.5}
.rv-acts{display:flex;flex-wrap:wrap;gap:8px;margin-top:auto}
.rv-empty{font-size:15px;color:var(--text2)}
.c-stars{display:inline-flex;gap:1px}.c-stars span{display:inline-flex;color:var(--border)}.c-stars .on{color:#e8a317}.c-stars .ic{fill:currentColor}
@media (prefers-reduced-motion:reduce){.rv-toggle i{transition:none}}
</style>
<?php require '_layout_end.php'; ?>
