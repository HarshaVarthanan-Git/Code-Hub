<?php
session_start();

// Check if user is logged in and is an admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}

// Check if POST request with problem_id
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['problem_id'])) {
    header('Location: admin_dashboard.php');
    exit();
}

$problem_id = $_POST['problem_id'];

// Database connection
$host = 'localhost';
$dbname = 'codehub_db';
$username = 'root';
$password = '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Connection failed: " . $e->getMessage());
}

try {
    // Start transaction
    $pdo->beginTransaction();
    
    // Get problem details for logging
    $problemQuery = "SELECT title FROM problems WHERE id = ?";
    $problemStmt = $pdo->prepare($problemQuery);
    $problemStmt->execute([$problem_id]);
    $problem = $problemStmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$problem) {
        throw new Exception("Problem not found.");
    }
    
    // Delete submissions (will be automatically deleted due to foreign key constraint)
    // Delete test cases (will be automatically deleted due to foreign key constraint)
    
    // Delete the problem
    $deleteQuery = "DELETE FROM problems WHERE id = ?";
    $deleteStmt = $pdo->prepare($deleteQuery);
    $deleteStmt->execute([$problem_id]);
    
    $pdo->commit();
    
    // Redirect with success message
    $_SESSION['success_message'] = "Problem '" . $problem['title'] . "' has been deleted successfully.";
    header('Location: admin_dashboard.php');
    exit();
    
} catch (Exception $e) {
    $pdo->rollBack();
    
    // Redirect with error message
    $_SESSION['error_message'] = "Error deleting problem: " . $e->getMessage();
    header('Location: edit_problem.php?id=' . $problem_id);
    exit();
}
?>