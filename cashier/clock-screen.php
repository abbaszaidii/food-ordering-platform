<?php
// cashier/clock-screen.php — A clock-in screen that stays open on a counter tablet or phone: staff photos and a PIN pad,
// nothing else, and nobody needs to be signed in to the till. The owner (or a cashier the owner allows) sets the device
// up once here; it then keeps a key in a cookie until the owner removes it in HR › Clock-in screens.
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/branches_helper.php';
require_once '../config/hr_helper.php';

$store  = settings();
$base   = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/cashier/clock-screen.php')), '/') . '/';
$device = clockDeviceFromKey($_COOKIE[CLOCK_COOKIE] ?? null);
$may    = canSetupClock($_SESSION);
$branches = isMultiBranchEnabled() ? getActiveBranches() : [];
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'setup') {
    try {
        $branch = $may === 0 ? (int)($_POST['branch'] ?? 0) : (int)$may;
        $key = setupClockDevice($_SESSION, $branch, (string)($_POST['name'] ?? ''));
        setcookie(CLOCK_COOKIE, $key, ['expires' => time() + 5 * 365 * 86400, 'path' => $base, 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'httponly' => true, 'samesite' => 'Lax']);
        header('Location: clock-screen.php');
        exit;
    } catch (HrError $e) {
        $msg = $e->getMessage();
    }
}
$setup = !$device && $may !== null;
$css = fn(string $f) => $f . '?v=' . filemtime(__DIR__ . '/' . $f);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex">
<title>Clock in · <?= htmlspecialchars($store['store_name'] ?? 'FoodFlow') ?></title>
<meta name="theme-color" content="#14282a">
<link rel="stylesheet" href="../css/style.css">
<?= settingsCSS() ?>
<link rel="stylesheet" href="<?= $css('../css/staff.css') ?>">
<link rel="stylesheet" href="<?= $css('cash.css') ?>">
<style>
body{margin:0;min-height:100vh;background:#14282a;color:#fff;font-family:'DM Sans',system-ui,sans-serif}
.cs-top{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:14px 20px}
.cs-top b{font-size:20px}.cs-top small{display:block;color:#bfe4e6;font-size:14px}
.cs-clock{font-size:40px;font-weight:800;font-variant-numeric:tabular-nums;letter-spacing:.02em;text-align:right;line-height:1}
.cs-main{padding:0 16px 24px}
.ck-screen .cash-ov{position:static;background:none;display:block;z-index:auto}
.ck-screen .cash-sheet{max-width:1100px;max-height:none;margin:0 auto;border-radius:18px;box-shadow:none}
.ck-screen #ckClose{display:none}
.ck-screen .ck-grid{max-height:none}
.cs-card{max-width:520px;margin:6vh auto;background:#fff;color:#1d1b16;border-radius:18px;padding:22px}
.cs-card h1{font-size:24px;margin:0 0 6px}.cs-card p{color:#5d584c;line-height:1.5}
.cs-card label{display:block;font-weight:800;margin:12px 0 4px}
.cs-card .fi{width:100%}
.cs-card .btn-p{margin-top:16px;width:100%}
.cs-err{background:#fbd3cf;color:#a3271c;border-radius:10px;padding:10px 12px;font-weight:800}
</style>
</head>
<body class="<?= $device ? 'ck-screen' : '' ?>">
<header class="cs-top">
  <div><b><?= htmlspecialchars($store['store_name'] ?? 'FoodFlow') ?></b><small><?= $device ? htmlspecialchars($device['name']) . ' · Clock in and out' : 'Clock-in screen' ?></small></div>
  <div class="cs-clock" id="csClock" aria-live="off"></div>
</header>
<main class="cs-main">
<?php if ($device): ?>
  <?php require __DIR__ . '/clock_panel.php'; ?>
  <script>window.FF_CLOCK_SCREEN = true;</script>
  <script src="<?= $css('clock.js') ?>"></script>
<?php elseif ($setup): ?>
  <form class="cs-card" method="post">
    <h1>Use this device for clock-in</h1>
    <p>This tablet or phone becomes a clock-in screen: staff tap their name and type their PIN, even when no cashier is signed in. It stays set up until you remove it in HR › Clock-in screens.</p>
    <?php if ($msg): ?><p class="cs-err" role="alert"><?= htmlspecialchars($msg) ?></p><?php endif; ?>
    <input type="hidden" name="action" value="setup">
    <label for="csName">Name for this screen</label>
    <input class="fi" id="csName" name="name" maxlength="60" placeholder="For example: Front counter" required>
    <?php if ($may === 0 && count($branches) > 1): ?>
      <label for="csBranch">Branch</label>
      <select class="fi" id="csBranch" name="branch"><?php foreach ($branches as $b): ?><option value="<?= (int)$b['id'] ?>"><?= htmlspecialchars($b['name']) ?></option><?php endforeach; ?></select>
    <?php endif; ?>
    <button class="btn-p" type="submit">Use this device for clock-in</button>
  </form>
<?php else: ?>
  <div class="cs-card" role="alert">
    <h1>This device is not set up for clock-in</h1>
    <p>Ask the owner to set it up. They sign in once on this device and open this page again.</p>
  </div>
<?php endif; ?>
</main>
<script>
(function () {
  const el = document.getElementById('csClock');
  const tick = () => { el.textContent = new Date().toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' }); };
  tick(); setInterval(tick, 10000);
})();
<?php if ($device): ?>
if ('serviceWorker' in navigator) navigator.serviceWorker.register('<?= htmlspecialchars($base) ?>sw-cashier.js', { scope: '<?= htmlspecialchars($base) ?>' }).catch(() => {});
<?php endif; ?>
</script>
</body>
</html>
