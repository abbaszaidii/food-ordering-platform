<?php
// waiter/logout.php
require_once '../config/db.php';
unset($_SESSION['waiter_id'], $_SESSION['waiter_name'], $_SESSION['waiter_branch']);
header('Location: auth.php');
