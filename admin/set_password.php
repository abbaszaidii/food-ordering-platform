<?php
// admin/set_password.php — The owner replaces their one-time password with their own.
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/shop_helper.php';
if (empty($_SESSION['admin_id'])) { header('Location: auth.php'); exit; }

$next = 'dashboard.php';
if ((settings()['owner_must_set_password'] ?? '') !== '1') { header("Location: $next"); exit; }

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $new = (string)($_POST['password'] ?? '');
    $s = db()->prepare('SELECT password FROM admins WHERE id = ?');
    $s->execute([$_SESSION['admin_id']]);
    if (strlen($new) < 8) {
        $error = 'Use at least 8 characters.';
    } elseif ($new !== (string)($_POST['confirm'] ?? '')) {
        $error = 'The two passwords do not match.';
    } elseif (password_verify($new, (string)$s->fetchColumn())) {
        $error = 'Choose a different password from the one we sent you.';
    } else {
        db()->prepare('UPDATE admins SET password = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $_SESSION['admin_id']]);
        saveSetting('owner_must_set_password', '0');
        header("Location: $next"); exit;
    }
}
$store = settings();
$name  = $store['store_name'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex">
<title>Choose your password — <?= htmlspecialchars($name) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Anton&family=IBM+Plex+Mono:wght@400;500;700&family=Karla:wght@400;500;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../css/staff-login.css?v=<?= filemtime(__DIR__ . '/../css/staff-login.css') ?>">
<?= shopThemeCSS() ?>
</head>
<body>
<div class="scene">
  <div class="rail" aria-hidden="true"></div>
  <div class="stage">
    <div class="hero" aria-hidden="true"><h2>One last<br><em>step.</em></h2><p>Choose a password that only you know.</p></div>
    <div class="hang">
      <div class="clip" aria-hidden="true"></div>
      <div class="printer">
        <main class="ticket">
          <div class="head">
            <?php if (!empty($store['store_logo'])): ?>
              <div class="plate"><img src="../<?= htmlspecialchars($store['store_logo']) ?>" alt=""></div>
            <?php else: ?>
              <div class="logo" aria-hidden="true"><?= htmlspecialchars(mb_strtoupper(mb_substr($name, 0, 1))) ?></div>
            <?php endif; ?>
            <h1><?= htmlspecialchars($name) ?></h1>
          </div>
          <p class="meta"><span>Choose your password</span></p>
          <p class="greet">The password we sent you stops working after this.</p>
          <form class="form" method="post">
            <div class="line">
              <span><label for="password">New password</label></span>
              <span class="field"><input id="password" type="password" name="password" minlength="8" required autocomplete="new-password" aria-describedby="pwHint"></span>
              <p class="help" id="pwHint" style="color:var(--ink-2)">At least 8 characters</p>
            </div>
            <div class="line">
              <span><label for="confirm">Type it again</label></span>
              <span class="field"><input id="confirm" type="password" name="confirm" minlength="8" required autocomplete="new-password"></span>
              <p class="help" role="alert"><?= htmlspecialchars($error) ?></p>
            </div>
            <button class="go" type="submit">Save password</button>
          </form>
        </main>
      </div>
    </div>
  </div>
</div>
<script src="../js/logo-plate.js?v=<?= filemtime(__DIR__ . '/../js/logo-plate.js') ?>" defer></script>
</body>
</html>
