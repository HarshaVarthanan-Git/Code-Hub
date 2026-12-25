<?php
session_start();
require_once __DIR__ . '/lib/csrf.php';
requireCsrf(); // Start the session

// Unset all session variables
session_unset();

// Destroy the session
session_destroy();

// Redirect to index.php
header("Location: index.php");
exit;
?>
