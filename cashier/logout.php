<?php
require_once '../config/db.php';
unset($_SESSION['cashier_id'], $_SESSION['cashier_name']);
header('Location: auth.php'); exit;
