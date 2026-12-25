<?php
// customer/auth.php  —  Customer Login & Registration
require_once '../config/db.php';
require_once '../config/settings_helper.php';
require_once '../config/shop_helper.php';
require_once '../config/order_helper.php';

$error = '';
$success = '';

// ── Handle POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ── LOGIN ─────────────────────────────────────────────
    if ($action === 'login') {
        $email = trim($_POST['email'] ?? '');
        $pass  = trim($_POST['password'] ?? '');

        if (!$email || !$pass) {
            $error = '⚠️ Please fill in all fields.';
        } else {
            $stmt = db()->prepare('SELECT * FROM customers WHERE email = ?');
            $stmt->execute([$email]);
            $customer = $stmt->fetch();

            if (loginLocked('customer', $email)) {
                $error = '⚠️ Too many wrong attempts. Please try again in 15 minutes.';
            } elseif ($customer && password_verify($pass, $customer['password'])) {
                loginSucceeded('customer', $email);
                $_SESSION['customer_id']    = $customer['id'];
                $_SESSION['customer_name']  = $customer['first_name'];
                $_SESSION['customer_tier']  = $customer['tier'];
                header('Location: ../index.php');
                exit;
            } else {
                loginFailed('customer', $email);
                $error = '❌ Invalid email or password.';
            }
        }
    }

    // ── REGISTER ──────────────────────────────────────────
    if ($action === 'register') {
        $first = trim($_POST['first_name'] ?? '');
        $last  = trim($_POST['last_name']  ?? '');
        $email = trim($_POST['email']      ?? '');
        $phone = trim($_POST['phone']      ?? '') ?: '—';
        $pass  = trim($_POST['password']   ?? '');
        $addr  = trim($_POST['address']    ?? '') ?: '—';

        if (!$first || !$email || !$pass) {
            $error = '⚠️ First name, email & password are required.';
        } elseif (strlen($pass) < 6) {
            $error = '⚠️ Password must be at least 6 characters.';
        } else {
            // Check duplicate email
            $check = db()->prepare('SELECT id FROM customers WHERE email = ?');
            $check->execute([$email]);
            if ($check->fetch()) {
                $error = '❌ Email already registered.';
            } else {
                // Generate next customer ID
                $newId = nextCustomerId();
                $hash  = password_hash($pass, PASSWORD_DEFAULT);
                $joined = date('M Y');

                $ins = db()->prepare('INSERT INTO customers
                    (id, first_name, last_name, email, phone, address, password, loyalty_pts, tier, joined_date)
                    VALUES (?,?,?,?,?,?,?,200,"Bronze",?)');
                $ins->execute([$newId, $first, $last, $email, $phone, $addr, $hash, $joined]);

                // Add welcome bonus to loyalty history
                $lh = db()->prepare('INSERT INTO loyalty_history (customer_id,type,icon,description,points) VALUES (?,?,?,?,?)');
                $lh->execute([$newId, 'bonus', '⭐', 'Welcome Bonus', 200]);

                session_regenerate_id(true);
                $_SESSION['customer_id']   = $newId;
                $_SESSION['customer_name'] = $first;
                $_SESSION['customer_tier'] = 'Bronze';
                header('Location: ../index.php');
                exit;
            }
        }
    }
}

// Default tab
$tab = $_GET['tab'] ?? 'login';
$store = settings();
?>
<?php
$base = '../'; $activeTab = 'account';
$pageTitle = settings()['store_name'] . ' — Sign in';
$tab = ($_POST['action'] ?? ($_GET['tab'] ?? 'login')) === 'register' ? 'register' : 'login';
$errorText = trim(str_replace(['⚠️', '❌'], '', $error));
require '../partials/shop_head.php';
require '../partials/shop_header.php';
?>
<main>
<div class="c-authwrap">
  <section class="c-authside">
    <h2>Welcome to<br><em><?= htmlspecialchars($store['store_name']) ?></em></h2>
    <p>Save your address, reorder in one tap<?= loyaltyEnabled() ? ' and earn points on every order' : '' ?>.</p>
  </section>
  <section class="c-authform">
    <div class="c-how" role="tablist" aria-label="Sign in or create an account">
      <button type="button" role="tab" id="tabLogin" aria-selected="<?= $tab === 'login' ? 'true' : 'false' ?>" class="<?= $tab === 'login' ? 'on' : '' ?>">Sign in</button>
      <button type="button" role="tab" id="tabReg" aria-selected="<?= $tab === 'register' ? 'true' : 'false' ?>" class="<?= $tab === 'register' ? 'on' : '' ?>">Create account</button>
    </div>
    <?php if ($errorText): ?><p class="c-err" role="alert"><?= htmlspecialchars($errorText) ?></p><?php endif; ?>

    <form method="POST" id="formLogin" <?= $tab === 'login' ? '' : 'hidden' ?>>
      <input type="hidden" name="action" value="login">
      <div class="c-field"><label for="lEmail">Email</label><input id="lEmail" type="email" name="email" autocomplete="email" required value="<?= htmlspecialchars($_POST['email'] ?? '') ?>"></div>
      <div class="c-field"><label for="lPass">Password</label><input id="lPass" type="password" name="password" autocomplete="current-password" required></div>
      <button class="c-cta" style="margin-top:14px;justify-content:center">Sign in</button>
    </form>

    <form method="POST" id="formReg" <?= $tab === 'register' ? '' : 'hidden' ?>>
      <input type="hidden" name="action" value="register">
      <div class="c-field"><label for="rFirst">First name</label><input id="rFirst" name="first_name" autocomplete="given-name" required></div>
      <div class="c-field"><label for="rLast">Last name</label><input id="rLast" name="last_name" autocomplete="family-name"></div>
      <div class="c-field"><label for="rEmail">Email</label><input id="rEmail" type="email" name="email" autocomplete="email" required></div>
      <div class="c-field"><label for="rPhone">Phone number</label><input id="rPhone" name="phone" type="tel" inputmode="tel" autocomplete="tel" placeholder="03XX XXXXXXX"></div>
      <div class="c-field"><label for="rPass">Password</label><input id="rPass" type="password" name="password" autocomplete="new-password" minlength="6" required><span class="c-hint">At least 6 characters.</span></div>
      <div class="c-field"><label for="rAddr">Delivery address (optional)</label><input id="rAddr" name="address" autocomplete="street-address"></div>
      <button class="c-cta" style="margin-top:14px;justify-content:center">Create account</button>
    </form>
    <a class="c-ghost c-linkbtn" href="../index.php">Continue without an account</a>
  </section>
</div>
</main>
<?php require '../partials/shop_tabs.php'; ?>
<script>
const tabs = { tabLogin: 'formLogin', tabReg: 'formReg' };
Object.keys(tabs).forEach(id => document.getElementById(id).addEventListener('click', () => {
  Object.entries(tabs).forEach(([t, f]) => {
    const on = t === id;
    document.getElementById(t).classList.toggle('on', on);
    document.getElementById(t).setAttribute('aria-selected', on);
    document.getElementById(f).hidden = !on;
  });
}));
</script>
</body>
</html>
