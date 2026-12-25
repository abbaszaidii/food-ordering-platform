<?php
// customer/inline_auth.php — AJAX Login/Register on checkout page
require_once '../config/db.php';
require_once '../config/order_helper.php';

if (isset($_POST['payload'])) {
    $raw = $_POST['payload'];
} else {
    $raw = file_get_contents('php://input');
}
$body = json_decode($raw, true);
if (!is_array($body)) json_response(['error' => 'Invalid request'], 400);

$action = $body['action'] ?? '';

// ── LOGIN ─────────────────────────────────────────────────
if ($action === 'login') {
    $email = trim($body['email']    ?? '');
    $pass  = trim($body['password'] ?? '');
    if (!$email || !$pass) json_response(['error' => 'Fill in all fields'], 400);

    $s = db()->prepare('SELECT * FROM customers WHERE email = ?');
    $s->execute([$email]);
    $c = $s->fetch();

    if (loginLocked('customer', $email)) json_response(['error' => 'Too many wrong attempts. Please try again in 15 minutes.'], 429);

    if ($c && password_verify($pass, $c['password'])) {
        loginSucceeded('customer', $email);
        $_SESSION['customer_id']   = $c['id'];
        $_SESSION['customer_name'] = $c['first_name'];
        $_SESSION['customer_tier'] = $c['tier'];
        json_response(['success'=>true, 'name'=>$c['first_name'], 'address'=>$c['address'], 'tier'=>$c['tier'], 'email'=>$c['email'], 'phone'=>$c['phone']]);
    } else {
        loginFailed('customer', $email);
        json_response(['error' => 'Invalid email or password'], 401);
    }
}

// ── REGISTER ──────────────────────────────────────────────
if ($action === 'register') {
    $first = trim($body['first_name'] ?? '');
    $last  = trim($body['last_name']  ?? '');
    $email = trim($body['email']      ?? '');
    $phone = trim($body['phone']      ?? '') ?: '—';
    $pass  = trim($body['password']   ?? '');
    $addr  = trim($body['address']    ?? '') ?: '—';

    if (!$first || !$email || !$pass) json_response(['error' => 'Name, email & password required'], 400);
    if (strlen($pass) < 6)            json_response(['error' => 'Password min 6 characters'], 400);

    $check = db()->prepare('SELECT * FROM customers WHERE email = ?');
    $check->execute([$email]);
    $existing = $check->fetch();

    if ($existing) {
        // Account already exists for this email.
        // If the password they entered matches, sign them in automatically.
        if (loginLocked('customer', $email)) json_response(['error' => 'Too many wrong attempts. Please try again in 15 minutes.'], 429);
        if (password_verify($pass, $existing['password'])) {
            loginSucceeded('customer', $email);
            $_SESSION['customer_id']   = $existing['id'];
            $_SESSION['customer_name'] = $existing['first_name'];
            $_SESSION['customer_tier'] = $existing['tier'];
            json_response([
                'success'  => true,
                'existing' => true,
                'name'     => $existing['first_name'],
                'address'  => $existing['address'],
                'tier'     => $existing['tier'],
                'pts'      => 0,
            ]);
        } else {
            loginFailed('customer', $email);
            json_response(['error' => 'An account with this email already exists. Please sign in instead.'], 409);
        }
    }

    $newId  = nextCustomerId();
    $hash   = password_hash($pass, PASSWORD_DEFAULT);
    $joined = date('M Y');

    db()->prepare('INSERT INTO customers (id,first_name,last_name,email,phone,address,password,loyalty_pts,tier,joined_date) VALUES (?,?,?,?,?,?,?,200,"Bronze",?)')
       ->execute([$newId, $first, $last, $email, $phone, $addr, $hash, $joined]);

    db()->prepare('INSERT INTO loyalty_history (customer_id,type,icon,description,points) VALUES (?,?,?,?,?)')
       ->execute([$newId, 'bonus', '⭐', 'Welcome Bonus', 200]);

    session_regenerate_id(true);
    $_SESSION['customer_id']   = $newId;
    $_SESSION['customer_name'] = $first;
    $_SESSION['customer_tier'] = 'Bronze';

    json_response(['success'=>true, 'name'=>$first, 'address'=>$addr, 'tier'=>'Bronze', 'pts'=>200, 'email'=>$email, 'phone'=>$phone]);
}

json_response(['error' => 'Unknown action'], 400);
