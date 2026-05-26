<?php
/**
 * SmartTanod - Logout
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';

$_SESSION = [];
session_destroy();
header("Location: " . APP_URL . "/index.php");
exit;
