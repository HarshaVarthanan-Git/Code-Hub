<?php
// Database configuration
$host = "localhost";      // Database host
$username = "root";       // Database username (default for XAMPP is "root")
$password = "";           // Database password (default for XAMPP is "")
$dbname = "codehub_db"; // Your database name

// Create a connection
$conn = new mysqli($host, $username, $password, $dbname);

// Check connection
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

// Optional: set charset to avoid encoding issues
$conn->set_charset("utf8");
?>
