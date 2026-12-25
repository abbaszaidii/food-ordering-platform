<?php
// tests/loyalty_test.php — Points at checkout: GST on the full price, owner-set rewards, picking the free item.
// Run: php -d extension=pdo_mysql tests/loyalty_test.php
require __DIR__ . '/bootstrap.php';

$migFile = __DIR__ . '/../install/migrations/005_rewards_and_home.sql';
$run = function (PDO $pdo) use ($migFile) {
    foreach (explode(";\n", str_replace("\r\n", "\n", (string)@file_get_contents($migFile))) as $sql) if (trim($sql) !== '') $pdo->exec($sql);
};
// The migration applies to a site built from the schema from before it, with its own menu categories
$mig = testServer();
$mig->exec('DROP DATABASE IF EXISTS ' . DB_NAME . '_mig');
$mig->exec('CREATE DATABASE ' . DB_NAME . '_mig CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$mig->exec('USE ' . DB_NAME . '_mig');
$mig->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (explode(";\n", str_replace("\r\n", "\n", schemaBefore('005'))) as $sql) if (trim($sql) !== '') $mig->exec($sql);   // a site from before rewards existed
$mig->exec("INSERT INTO menu_items (name, price, category) VALUES ('Cola', 100, 'Cold Drinks'), ('Fries', 250, 'Fries & Sides'), ('Zinger', 600, 'Burgers'), ('Club', 700, 'Sandwiches')");
try {
    $run($mig); $run($mig);
    $seed = array_map(fn($r) => array_map('strval', $r), $mig->query('SELECT name, points, categories, max_value FROM loyalty_rewards ORDER BY points')->fetchAll(PDO::FETCH_NUM));
    check('rewards migration applies twice to a live site and matches its categories', $seed, [
        ['Free Drink', '100', 'Cold Drinks', '150.00'], ['Free Side', '250', 'Fries & Sides', '300.00'], ['Free Sandwich/Burger', '500', 'Burgers,Sandwiches', '750.00']]);
} catch (PDOException $e) { check('rewards migration applies twice to a live site and matches its categories', $e->getMessage(), true); }
$mig->exec('DROP DATABASE ' . DB_NAME . '_mig');

db()->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('tax_enabled','1'),('store_province','Punjab'),('loyalty_enabled','1'),('loyalty_redemption_rate','1')");
require_once __DIR__ . '/../config/settings_helper.php';
require_once __DIR__ . '/../config/branches_helper.php';
require_once __DIR__ . '/../config/deals_helper.php';
require_once __DIR__ . '/../config/order_helper.php';
db()->exec("INSERT INTO menu_items (name, price, category) VALUES ('BBQ Sauce', 80, 'dips'), ('Tikka Sandwich', 750, 'sandwiches'), ('Mega Sandwich', 900, 'sandwiches'), ('Cola', 100, 'drinks')");
$id = fn($n) => (int)db()->query('SELECT id FROM menu_items WHERE name = ' . db()->quote($n))->fetchColumn();
db()->exec("INSERT INTO variant_groups (menu_item_id, name, required) VALUES ({$id('Tikka Sandwich')}, 'Extras', 0)");
$g = (int)db()->lastInsertId();
db()->exec("INSERT INTO variant_options (group_id, name, price_add) VALUES ($g, 'Extra cheese', 100)");
db()->exec("DELETE FROM loyalty_rewards");
db()->exec("INSERT INTO loyalty_rewards (name, points, categories, max_value, active, sort_order) VALUES
  ('Free Drink', 100, 'drinks', NULL, 1, 1), ('Free Sandwich', 500, 'sandwiches', 750, 1, 2), ('Old reward', 50, NULL, NULL, 0, 3)");
$sandwichReward = (int)db()->query("SELECT id FROM loyalty_rewards WHERE name = 'Free Sandwich'")->fetchColumn();
$oldReward = (int)db()->query("SELECT id FROM loyalty_rewards WHERE name = 'Old reward'")->fetchColumn();
$customer = ['id' => 'C1', 'loyalty_pts' => 1316, 'tier' => 'bronze'];
$sauce = ['id' => $id('BBQ Sauce'), 'qty' => 1];
$q = fn(array $extra) => quoteOrder(['cart' => [$sauce], 'payment_method' => 'cod', 'order_type' => 'pickup'] + $extra, $customer);

check('rewards come from the owner\'s list, active only', array_column(loyaltyRewardTiers(), 'label'), ['Free Drink', 'Free Sandwich']);

// GST on the full price before points
db()->exec("UPDATE menu_items SET price = 1000 WHERE name = 'BBQ Sauce'");
$off = $q(['redeem_mode' => 'discount', 'pts_redeemed' => 200]);
check('money off with points keeps GST on the full price', [$off['loyalty_discount'], $off['tax_amount'], $off['total']], [200.0, 160.0, 960.0]);
db()->exec("UPDATE menu_items SET price = 80 WHERE name = 'BBQ Sauce'");

// Picking the free item
$free = $q(['redeem_mode' => 'reward', 'reward_id' => $sandwichReward, 'reward_item' => ['id' => $id('Tikka Sandwich')]]);
$freeLine = array_values(array_filter($free['lines'], fn($l) => !empty($l['free'])))[0] ?? null;
check('the chosen free item is on the order', [$freeLine['id'] ?? 0, $freeLine['name'] ?? ''], [$id('Tikka Sandwich'), 'Tikka Sandwich — FREE (500 points)']);
check('the free item costs nothing, GST stays on the full price', [$free['subtotal'], $free['loyalty_discount'], $free['tax_amount'], $free['total'], $free['pts_redeemed']], [830.0, 750.0, 133.0, 213.0, 500]);
check('the reward name is kept for the receipt', $free['redeemed_reward'], 'Free Sandwich: Tikka Sandwich');
$pricey = $q(['redeem_mode' => 'reward', 'reward_id' => $sandwichReward, 'reward_item' => ['id' => $id('Mega Sandwich')]]);
check('above the limit the customer pays the difference', [$pricey['loyalty_discount'], $pricey['subtotal'] - $pricey['loyalty_discount']], [750.0, 230.0]);
$extra = $q(['redeem_mode' => 'reward', 'reward_id' => $sandwichReward, 'reward_item' => ['id' => $id('Tikka Sandwich'), 'variants' => [['name' => 'Extra cheese']]]]);
check('paid extras on the free item are charged', [$extra['loyalty_discount'], $extra['subtotal'] - $extra['loyalty_discount']], [750.0, 180.0]);
refused('an item from another category is refused', fn() => $q(['redeem_mode' => 'reward', 'reward_id' => $sandwichReward, 'reward_item' => ['id' => $id('Cola')]]));
refused('a reward needs an item picked', fn() => $q(['redeem_mode' => 'reward', 'reward_id' => $sandwichReward]));
refused('a switched-off reward is refused', fn() => $q(['redeem_mode' => 'reward', 'reward_id' => $oldReward, 'reward_item' => ['id' => $id('Cola')]]));
refused('not enough points is refused', fn() => quoteOrder(['cart' => [$sauce], 'payment_method' => 'cod', 'order_type' => 'pickup', 'redeem_mode' => 'reward', 'reward_id' => $sandwichReward, 'reward_item' => ['id' => $id('Tikka Sandwich')]], ['id' => 'C2', 'loyalty_pts' => 100, 'tier' => 'bronze']));
check('the free item does not trigger deals or promo on itself', $free['deal_saving'] + $free['promo_discount'], 0.0);
check('reward choices list the items a reward covers', array_column(rewardItems(loyaltyRewardTiers()[1]), 'name'), ['Mega Sandwich', 'Tikka Sandwich']);

// The free item reaches the kitchen ticket and receipt (order_items)
db()->exec("INSERT INTO orders (id, customer_name, subtotal, discount, total, status, order_source, order_type, payment_method, placed_at) VALUES ('TF1', 'T', 830, 750, 213, 'pending', 'online', 'pickup', 'cod', NOW())");
insertOrderItems('TF1', $free['lines']);
check('the free item is saved as an order line', (int)db()->query("SELECT COUNT(*) FROM order_items WHERE order_id = 'TF1' AND item_name LIKE '%FREE%'")->fetchColumn(), 1);

// The owner sets rewards up
refused('a reward needs a name', fn() => saveLoyaltyReward(['name' => ' ', 'points' => 100], null));
refused('a reward needs points', fn() => saveLoyaltyReward(['name' => 'Free Fries', 'points' => 0], null));
refused('a reward limit cannot be negative', fn() => saveLoyaltyReward(['name' => 'Free Fries', 'points' => 200, 'max_value' => -1], null));
$new = saveLoyaltyReward(['name' => 'Free Fries', 'points' => 200, 'categories' => ['sides', 'dips'], 'max_value' => '', 'active' => 1], null);
$row = db()->query("SELECT * FROM loyalty_rewards WHERE id = $new")->fetch();
check('owner adds a reward', [$row['name'], (int)$row['points'], $row['categories'], $row['max_value']], ['Free Fries', 200, 'sides,dips', null]);
saveLoyaltyReward(['name' => 'Free Fries', 'points' => 220, 'categories' => [], 'max_value' => 300, 'active' => 0], $new);
check('owner edits and switches off a reward', [in_array('Free Fries', array_column(loyaltyRewardTiers(), 'label'), true), (int)db()->query("SELECT points FROM loyalty_rewards WHERE id = $new")->fetchColumn()], [false, 220]);
check('every reward is listed for the owner, on or off', count(allLoyaltyRewards()) >= 4, true);

finish();
