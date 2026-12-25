<?php
// partials/staff_login.php — The ticket-rail login shared by owner, cashier and rider.
// Needs $role ('owner', 'cashier' or 'rider') and $error. Optional: $extraHead.
$store = settings();
$loginRoles = [
    'owner' => [
        'title' => 'Your kitchen.<br><em>Your rules.</em>', 'sub' => "Orders, menu, riders and today's takings, all on one rail.",
        'hello' => 'your restaurant is waiting.', 'button' => 'Open the kitchen', 'stamp' => 'OPEN', 'help' => 'Forgot your password? Message FoodFlow support.',
        'fields' => [['email', 'Email', 'email', 'username', 'email'], ['password', 'Password', 'password', 'current-password', '']],
    ],
    'cashier' => [
        'title' => 'Next order,<br><em>please.</em>', 'sub' => 'Ring it up, send it to the kitchen, and keep the queue moving.',
        'hello' => 'ready for the next customer?', 'button' => 'Open the till', 'stamp' => 'OPEN', 'help' => 'Forgot your login? Ask the owner to reset it.',
        'fields' => [['username', 'Username', 'text', 'username', ''], ['password', 'Password', 'password', 'current-password', '']],
    ],
    'rider' => [
        'title' => 'Hot food.<br><em>Safe roads.</em>', 'sub' => 'See your next drop, call the customer, and mark it delivered.',
        'hello' => 'ride safe out there.', 'button' => 'Start my shift', 'stamp' => 'ON SHIFT', 'help' => 'Forgot your PIN? Ask the owner to reset it.',
        'fields' => [['phone', 'Phone', 'tel', 'tel', 'tel'], ['pin', 'PIN', 'password', 'current-password', 'numeric']],
    ],
    'waiter' => [
        'title' => 'Full tables.<br><em>Happy guests.</em>', 'sub' => 'See your tables, take orders, and confirm what guests scanned.',
        'hello' => 'the tables are waiting.', 'button' => 'Start my shift', 'stamp' => 'ON SHIFT', 'help' => 'Forgot your PIN? Ask the owner to reset it.',
        'fields' => [['phone', 'Phone', 'tel', 'tel', 'tel'], ['pin', 'PIN', 'password', 'current-password', 'numeric']],
    ],
];
$r = $loginRoles[$role];
$hour = (int)date('G');
$part = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$errorText = trim(str_replace('❌', '', (string)$error));
$name = $store['store_name'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="theme-color" content="<?= htmlspecialchars($store['primary_color'] ?? '#1ba4ac') ?>">
<title><?= ucfirst($role) ?> login — <?= htmlspecialchars($name) ?></title>
<?php if (!empty($store['store_logo'])): ?><link rel="icon" type="image/png" href="../<?= htmlspecialchars($store['store_logo']) ?>"><?php endif; ?>
<?= $extraHead ?? '' ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Anton&family=IBM+Plex+Mono:wght@400;500;700&family=Karla:wght@400;500;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../css/staff-login.css?v=<?= filemtime(__DIR__ . '/../css/staff-login.css') ?>">
<?= shopThemeCSS() ?>
</head>
<body>
<div class="scene">
  <div class="rail" aria-hidden="true"></div>
  <div class="drift" id="drift" aria-hidden="true"></div>
  <div class="stage">
    <div class="hero" aria-hidden="true"><h2><?= $r['title'] ?></h2><p><?= htmlspecialchars($r['sub']) ?></p></div>
    <div class="hang" id="hang">
      <div class="clip" aria-hidden="true"></div>
      <div class="printer">
        <main class="ticket" id="ticket">
          <div class="stamp" id="stamp" aria-hidden="true"></div>
          <div class="head">
            <?php if (!empty($store['store_logo'])): ?>
              <div class="plate"><img src="../<?= htmlspecialchars($store['store_logo']) ?>" alt=""></div>
            <?php else: ?>
              <div class="logo" aria-hidden="true"><?= htmlspecialchars(mb_strtoupper(mb_substr($name, 0, 1))) ?></div>
            <?php endif; ?>
            <h1><?= htmlspecialchars($name) ?></h1>
          </div>
          <p class="meta"><span><?= date('D j M') ?></span><span id="clock"><?= date('H:i') ?></span></p>
          <p class="greet"><?= $part ?>, <?= htmlspecialchars($r['hello']) ?></p>
          <form id="form" class="form" method="post" novalidate data-stamp="<?= htmlspecialchars($r['stamp']) ?>" data-role="<?= htmlspecialchars($role) ?>">
            <?php foreach ($r['fields'] as $i => [$fieldName, $label, $type, $auto, $mode]): ?>
              <div class="line" data-field="<?= $fieldName ?>">
                <span><label for="<?= $fieldName ?>"><?= $label ?></label><em class="tick">✓ got it</em></span>
                <span class="field">
                  <input id="<?= $fieldName ?>" name="<?= $fieldName ?>" type="<?= $type ?>" autocomplete="<?= $auto ?>" <?= $mode ? "inputmode=\"$mode\"" : '' ?> <?= $fieldName === 'pin' ? 'maxlength="4"' : '' ?> aria-describedby="err-<?= $fieldName ?>" required value="<?= $type !== 'password' ? htmlspecialchars($_POST[$fieldName] ?? '') : '' ?>">
                  <?php if ($type === 'password' && $fieldName !== 'pin'): ?><button type="button" class="eye" aria-label="Show password" aria-pressed="false"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button><?php endif; ?>
                </span>
                <p class="help" id="err-<?= $fieldName ?>" role="alert"></p>
              </div>
            <?php endforeach; ?>
            <p class="help" id="serverError" role="alert"><?= htmlspecialchars($errorText) ?></p>
            <div class="total"><span>TOTAL TO OPEN</span><i id="ready">0 of <?= count($r['fields']) ?></i></div>
            <button class="go" type="submit"><?= htmlspecialchars($r['button']) ?></button>
            <p class="foot"><?= htmlspecialchars($r['help']) ?></p>
          </form>
        </main>
      </div>
    </div>
  </div>
</div>
<script src="../js/logo-plate.js?v=<?= filemtime(__DIR__ . '/../js/logo-plate.js') ?>" defer></script>
<script src="../js/staff-login.js?v=<?= filemtime(__DIR__ . '/../js/staff-login.js') ?>" defer></script>
</body>
</html>
