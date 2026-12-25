<?php
require_once '../config/db.php';
if (!empty($_SESSION['rider_id'])) {
    db()->prepare('UPDATE riders SET status="off_duty" WHERE id=?')->execute([$_SESSION['rider_id']]);
    unset($_SESSION['rider_id'], $_SESSION['rider_name'], $_SESSION['rider_branch']);
}
header('Location: auth.php'); exit;
