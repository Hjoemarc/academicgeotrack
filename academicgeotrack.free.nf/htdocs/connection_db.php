<?php

$servername = "sql305.infinityfree.com";
$dbname = "if0_40597687_studentportal";
$username = "if0_40597687";
$password = "Joeanmark1989"; 
$port = 3306;

// Create connection
$conn = new mysqli($servername, $username, $password, $dbname);

// Check connection
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

// --- ADD TIMEZONE SETTINGS HERE ---

// 1. Set PHP to use Manila Time
date_default_timezone_set('Asia/Manila');

// 2. Set MySQL Session to use Manila Time (+08:00)
// This ensures NOW() and CURRENT_TIMESTAMP use the correct time
$conn->query("SET time_zone = '+08:00'");

// ----------------------------------

// Set charset to utf8mb4
$conn->set_charset("utf8mb4");

// Start session safely
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
?>