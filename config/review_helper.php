<?php
// config/review_helper.php — Customer reviews. The owner switches them on and approves each one before it shows.

function reviewsEnabled(): bool {
    return (settings()['reviews_enabled'] ?? '0') === '1';
}

// Approved reviews for the shop page, newest first, with the average across all of them
function approvedReviews(int $limit = 6): array {
    try {
        $sum = db()->query("SELECT COUNT(*) n, AVG(rating) avg FROM reviews WHERE status = 'approved'")->fetch();
        $s = db()->prepare("SELECT customer_name, rating, comment, created_at FROM reviews WHERE status = 'approved' ORDER BY created_at DESC LIMIT ?");
        $s->bindValue(1, $limit, PDO::PARAM_INT);
        $s->execute();
        return ['count' => (int)$sum['n'], 'avg' => round((float)$sum['avg'], 1), 'list' => $s->fetchAll()];
    } catch (Exception $e) {
        return ['count' => 0, 'avg' => 0, 'list' => []];
    }
}

// This customer's reviews, keyed by order ID
function customerReviews(string $customerId): array {
    try {
        $s = db()->prepare('SELECT order_id, rating, comment, status FROM reviews WHERE customer_id = ?');
        $s->execute([$customerId]);
        return array_column($s->fetchAll(), null, 'order_id');
    } catch (Exception $e) {
        return [];
    }
}

// A customer rates one of their own delivered orders, once
function saveReview(string $customerId, string $orderId, int $rating, string $comment): bool {
    if ($rating < 1 || $rating > 5) return false;
    $o = db()->prepare("SELECT o.id, c.first_name, c.last_name FROM orders o JOIN customers c ON c.id = o.customer_id
        WHERE o.id = ? AND o.customer_id = ? AND o.status = 'delivered'");
    $o->execute([$orderId, $customerId]);
    $row = $o->fetch();
    if (!$row) return false;
    $name = trim($row['first_name'] . ' ' . mb_substr((string)$row['last_name'], 0, 1) . ($row['last_name'] !== '' ? '.' : ''));
    $comment = mb_substr(trim(preg_replace('/\s+/u', ' ', $comment)), 0, 500);
    $s = db()->prepare('INSERT IGNORE INTO reviews (order_id, customer_id, customer_name, rating, comment) VALUES (?,?,?,?,?)');
    $s->execute([$orderId, $customerId, $name, $rating, $comment]);
    return $s->rowCount() === 1;
}

function reviewStars(int $rating, int $size = 16): string {
    $out = '<span class="c-stars" role="img" aria-label="' . $rating . ' out of 5 stars">';
    for ($i = 1; $i <= 5; $i++) $out .= '<span class="' . ($i <= $rating ? 'on' : '') . '" aria-hidden="true">' . shopIcon('star', $size) . '</span>';
    return $out . '</span>';
}
