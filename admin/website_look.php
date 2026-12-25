<?php
// admin/website_look.php — Website look (owner only): pick the homepage style. Preview any style first; customers keep
// seeing the saved one until "Use this style" is pressed. Headline, second line and photo stay in Settings.
$activePage = 'settings';
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/shop_helper.php';
require_once '../config/site_state.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $style = (string)($_POST['hero_style'] ?? '');
    if (isset(HERO_STYLES[$style])) saveSetting('hero_style', $style);
    if (isset($_POST['hero_sticker'])) saveSetting('hero_sticker', mb_substr(trim((string)$_POST['hero_sticker']), 0, 24));
    header('Location: website_look.php?saved=1'); exit;
}
$s = settings();
$current = isset(HERO_STYLES[$s['hero_style'] ?? '']) ? $s['hero_style'] : 'photo';
$about = [
    'classic' => 'The original look: headline and choices on the left, your photo on the right.',
    'ticket'  => 'Dark and bold. Your best dish hangs on the kitchen rail like an order ticket, with a deal stamp.',
    'photo'   => 'Your food fills the screen. One white bar holds Delivery, Pickup, Dine in and the branch, with 3 best sellers below.',
    'board'   => 'Light and friendly. Big headline, and 3 best sellers fanned out like menu cards customers can tap to add.',
];
require '_layout.php';
?>
<h2 class="pg-h">Website look</h2>
<p style="margin:4px 0 14px;color:var(--text2)">Choose how the top of your homepage looks. Preview any style first; customers only see a new style after you press <b>Use this style</b>. Change it whenever you like.</p>
<p><a class="btn-g" href="settings.php">← Settings</a></p>
<?php if (isset($_GET['saved'])): ?><div class="alert alert-ok" role="status" style="margin:0 0 14px">Saved. Your homepage now uses <?= HERO_STYLES[$current] ?>.</div><?php endif; ?>

<ul class="wl-grid">
  <?php foreach (HERO_STYLES as $key => $label): $on = $key === $current; ?>
  <li class="set-card wl-card <?= $on ? 'is-on' : '' ?>">
    <div class="wl-thumb wl-<?= $key ?>" aria-hidden="true"><i></i><b></b><b></b><span></span><em></em><em></em><em></em></div>
    <h3><?= $label ?><?= $on ? ' <span class="wl-now">In use</span>' : '' ?></h3>
    <p><?= $about[$key] ?></p>
    <div class="wl-act">
      <a class="btn-g" href="../index.php?hero=<?= $key ?>" target="_blank" rel="noopener">Preview</a>
      <?php if (!$on): ?><form method="post"><input type="hidden" name="hero_style" value="<?= $key ?>"><button class="btn-p" type="submit">Use this style</button></form><?php endif; ?>
    </div>
  </li>
  <?php endforeach; ?>
</ul>

<form method="post" class="set-card wl-more">
  <h3>Deal sticker</h3>
  <p>The round sticker or badge on the homepage. Leave it empty to show your first running deal (for example "25% off deals"), or nothing if there is none.</p>
  <div class="fg" style="max-width:320px"><label class="fl" for="wlSticker">Sticker text</label><input class="fi" id="wlSticker" name="hero_sticker" maxlength="24" placeholder="25% off deals" value="<?= htmlspecialchars($s['hero_sticker'] ?? '') ?>"></div>
  <button class="btn-p" type="submit">Save sticker</button>
  <p class="wl-note">Headline, second line and homepage photo are in <a href="settings.php">Settings › Website home page</a>. Best sellers are picked automatically from the last 30 days.</p>
</form>
<style>
.wl-grid{list-style:none;margin:0 0 16px;padding:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:14px}
.wl-card{display:flex;flex-direction:column;gap:6px}
.wl-card.is-on{outline:3px solid var(--brand-ink);outline-offset:-3px}
.wl-card h3{margin:6px 0 0;display:flex;align-items:center;gap:8px}
.wl-card p{margin:0;color:var(--text2);font-size:13.5px;flex:1}
.wl-now{font:700 11px var(--mono);text-transform:uppercase;background:var(--brand-ink);color:#fff;border-radius:99px;padding:3px 8px}
.wl-act{display:flex;gap:8px;margin-top:8px}
/* Little drawings of each style */
.wl-thumb{position:relative;height:130px;border-radius:12px;overflow:hidden;background:#f4f1e9}
.wl-thumb>*{position:absolute;display:block}
.wl-classic{background:linear-gradient(90deg,#e9f6f7 55%,#c9a46a 55%)}
.wl-classic b:nth-of-type(1){left:12px;top:22px;width:46%;height:16px;background:var(--brand-ink);border-radius:4px}
.wl-classic b:nth-of-type(2){left:12px;top:44px;width:36%;height:16px;background:var(--brand);border-radius:4px}
.wl-classic span{left:12px;top:78px;width:46%;height:22px;background:#fff;border-radius:6px}
.wl-ticket{background:linear-gradient(135deg,#13282a,#1e4547)}
.wl-ticket b:nth-of-type(1){left:12px;top:20px;width:44%;height:16px;background:#fff;border-radius:4px}
.wl-ticket b:nth-of-type(2){left:12px;top:42px;width:38%;height:16px;background:var(--accent);border-radius:4px}
.wl-ticket span{left:12px;top:80px;width:44%;height:22px;background:rgba(255,255,255,.15);border-radius:6px}
.wl-ticket i{right:22px;top:16px;width:34%;height:96px;background:#fffaf0;border-radius:4px;transform:rotate(4deg);box-shadow:0 8px 16px rgba(0,0,0,.4)}
.wl-ticket em:nth-of-type(1){right:12px;bottom:10px;width:30px;height:30px;border-radius:50%;background:var(--accent)}
.wl-photo{background:linear-gradient(180deg,#b58a52,#3a2a18)}
.wl-photo b:nth-of-type(1){left:12px;top:30px;width:52%;height:18px;background:#fff;border-radius:4px}
.wl-photo span{left:10px;right:10px;top:70px;height:24px;background:#fff;border-radius:8px}
.wl-photo em{bottom:8px;width:28%;height:20px;background:#fffaf0;border-radius:6px}
.wl-photo em:nth-of-type(1){left:10px}.wl-photo em:nth-of-type(2){left:36%}.wl-photo em:nth-of-type(3){right:10px}
.wl-board{background:radial-gradient(70% 90% at 90% 10%,#dff3f4,transparent 60%),#fffaf0}
.wl-board b:nth-of-type(1){left:12px;top:24px;width:40%;height:18px;background:#13282a;border-radius:4px}
.wl-board b:nth-of-type(2){left:12px;top:48px;width:32%;height:18px;background:#13282a;border-radius:4px}
.wl-board span{left:12px;top:84px;width:40%;height:22px;border:2px solid #13282a;border-radius:6px}
.wl-board em{top:30px;width:56px;height:72px;background:#fff;border-radius:8px;box-shadow:0 6px 12px rgba(0,0,0,.15)}
.wl-board em:nth-of-type(1){right:76px;transform:rotate(-9deg)}.wl-board em:nth-of-type(2){right:44px;top:22px;z-index:1}.wl-board em:nth-of-type(3){right:12px;transform:rotate(10deg)}
.wl-more h3{margin:0 0 4px}.wl-more p{color:var(--text2);font-size:13.5px}
.wl-note{margin-top:12px}
.wl-more .btn-p{width:auto}
</style>
<?php require '_layout_end.php'; ?>
