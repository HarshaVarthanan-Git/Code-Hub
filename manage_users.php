<?php
session_start();

// Check if user is logged in and is an admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}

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

$success_message = '';
$error_message = '';

// Handle user actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        try {
            if ($_POST['action'] === 'add_user') {
                $name = trim($_POST['name']);
                $roll_no = trim($_POST['roll_no']);
                $email = trim($_POST['email']);
                $password = $_POST['password'];
                $role = $_POST['role'];
                
                // Validation
                if (empty($name) || empty($email) || empty($password)) {
                    throw new Exception("Name, email, and password are required.");
                }
                
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new Exception("Invalid email format.");
                }
                
                // Check if email already exists
                $checkQuery = "SELECT id FROM users WHERE email = ?";
                $checkStmt = $pdo->prepare($checkQuery);
                $checkStmt->execute([$email]);
                if ($checkStmt->fetch()) {
                    throw new Exception("Email already exists.");
                }
                
                // Hash password
                $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                
                // Insert user
                $insertQuery = "INSERT INTO users (name, roll_no, email, password, role) VALUES (?, ?, ?, ?, ?)";
                $insertStmt = $pdo->prepare($insertQuery);
                $insertStmt->execute([$name, $roll_no, $email, $hashed_password, $role]);
                
                $success_message = "User '{$name}' added successfully!";
                
            } elseif ($_POST['action'] === 'edit_user') {
                $user_id = $_POST['user_id'];
                $name = trim($_POST['name']);
                $roll_no = trim($_POST['roll_no']);
                $email = trim($_POST['email']);
                $role = $_POST['role'];
                
                // Validation
                if (empty($name) || empty($email)) {
                    throw new Exception("Name and email are required.");
                }
                
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new Exception("Invalid email format.");
                }
                
                // Check if email exists for other users
                $checkQuery = "SELECT id FROM users WHERE email = ? AND id != ?";
                $checkStmt = $pdo->prepare($checkQuery);
                $checkStmt->execute([$email, $user_id]);
                if ($checkStmt->fetch()) {
                    throw new Exception("Email already exists for another user.");
                }
                
                // Update user
                $updateQuery = "UPDATE users SET name = ?, roll_no = ?, email = ?, role = ? WHERE id = ?";
                $updateStmt = $pdo->prepare($updateQuery);
                $updateStmt->execute([$name, $roll_no, $email, $role, $user_id]);
                
                $success_message = "User updated successfully!";
                
            } elseif ($_POST['action'] === 'delete_user') {
                $user_id = $_POST['user_id'];
                
                // Don't allow deleting self
                if ($user_id == $_SESSION['user_id']) {
                    throw new Exception("You cannot delete your own account.");
                }
                
                // Delete user (submissions will be deleted due to foreign key constraint)
                $deleteQuery = "DELETE FROM users WHERE id = ?";
                $deleteStmt = $pdo->prepare($deleteQuery);
                $deleteStmt->execute([$user_id]);
                
                $success_message = "User deleted successfully!";
            }
            
        } catch (Exception $e) {
            $error_message = $e->getMessage();
        }
    }
}

// Get filter parameters
$role_filter = $_GET['role'] ?? '';
$search_query = $_GET['search'] ?? '';

// Build query with filters
$whereConditions = [];
$params = [];

if ($role_filter) {
    $whereConditions[] = "role = ?";
    $params[] = $role_filter;
}

if ($search_query) {
    $whereConditions[] = "(name LIKE ? OR email LIKE ? OR roll_no LIKE ?)";
    $searchTerm = "%{$search_query}%";
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
}

$whereClause = !empty($whereConditions) ? 'WHERE ' . implode(' AND ', $whereConditions) : '';

// Fetch users with stats
$usersQuery = "
    SELECT u.*, 
           COUNT(DISTINCT s.id) as total_submissions,
           COUNT(CASE WHEN s.status = 'Accepted' THEN 1 END) as accepted_submissions,
           AVG(s.score) as avg_score,
           MAX(s.created_at) as last_submission
    FROM users u
    LEFT JOIN submissions s ON u.id = s.user_id
    {$whereClause}
    GROUP BY u.id
    ORDER BY u.created_at DESC
";

$usersStmt = $pdo->prepare($usersQuery);
$usersStmt->execute($params);
$users = $usersStmt->fetchAll(PDO::FETCH_ASSOC);

// Get summary statistics
$statsQuery = "
    SELECT 
        COUNT(*) as total_users,
        COUNT(CASE WHEN role = 'student' THEN 1 END) as total_students,
        COUNT(CASE WHEN role = 'admin' THEN 1 END) as total_admins,
        COUNT(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN 1 END) as new_users_week
    FROM users
    {$whereClause}
";

$statsStmt = $pdo->prepare($statsQuery);
$statsStmt->execute($params);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Users - CodeHub</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap');

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 25%, #f093fb 50%, #f5576c 75%, #4facfe 100%);
            background-size: 400% 400%;
            animation: gradientShift 20s ease infinite;
            min-height: 100vh;
            color: #333;
        }

        @keyframes gradientShift {
            0% { background-position: 0% 50%; }
            50% { background-position: 100% 50%; }
            100% { background-position: 0% 50%; }
        }

        .container {
            max-width: 1400px;
            margin: 0 auto;
            padding: 20px;
            min-height: 100vh;
        }

        .header {
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 20px;
            padding: 30px;
            margin-bottom: 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 20px;
        }

        .header h1 {
            color: white;
            font-size: 2.5rem;
            font-weight: 800;
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .btn {
            padding: 12px 24px;
            border: none;
            border-radius: 12px;
            font-weight: 600;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            cursor: pointer;
            font-size: 14px;
        }

        .btn-primary {
            background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%);
            color: white;
        }

        .btn-secondary {
            background: rgba(255, 255, 255, 0.2);
            color: white;
            border: 1px solid rgba(255, 255, 255, 0.3);
        }

        .btn-success {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            color: white;
        }

        .btn-danger {
            background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);
            color: white;
        }

        .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(0,0,0,0.2);
        }

        .btn-sm {
            padding: 6px 12px;
            font-size: 12px;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }

        .stat-card {
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 20px;
            padding: 25px;
            text-align: center;
            transition: all 0.3s ease;
        }

        .stat-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 20px 40px rgba(0,0,0,0.1);
        }

        .stat-card .icon {
            font-size: 2.5rem;
            margin-bottom: 15px;
            color: white;
        }

        .stat-card .number {
            font-size: 2rem;
            font-weight: 800;
            color: white;
            margin-bottom: 5px;
        }

        .stat-card .label {
            color: rgba(255, 255, 255, 0.8);
            font-weight: 500;
            font-size: 0.9rem;
        }

        .section {
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 20px;
            overflow: hidden;
            margin-bottom: 30px;
        }

        .section-header {
            padding: 25px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.2);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .section-header h2 {
            color: white;
            font-size: 1.5rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .filters-section {
            padding: 25px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.2);
        }

        .filters-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
            margin-bottom: 20px;
        }

        .filter-group {
            display: flex;
            flex-direction: column;
        }

        .filter-group label {
            color: white;
            font-weight: 600;
            margin-bottom: 8px;
            font-size: 0.9rem;
        }

        .form-control {
            padding: 12px;
            border: 1px solid rgba(255, 255, 255, 0.3);
            border-radius: 12px;
            background: rgba(255, 255, 255, 0.1);
            color: white;
            font-size: 14px;
            transition: all 0.3s ease;
        }

        .form-control:focus {
            outline: none;
            border-color: rgba(255, 255, 255, 0.6);
            background: rgba(255, 255, 255, 0.15);
            box-shadow: 0 0 20px rgba(255, 255, 255, 0.1);
        }

        .form-control::placeholder {
            color: rgba(255, 255, 255, 0.6);
        }

        select.form-control option {
            background: #1f2937;
            color: white;
        }

        .users-table-container {
            overflow-x: auto;
        }

        .users-table {
            width: 100%;
            border-collapse: collapse;
        }

        .users-table th {
            background: rgba(255, 255, 255, 0.1);
            color: white;
            font-weight: 600;
            padding: 15px 20px;
            text-align: left;
            border-bottom: 1px solid rgba(255, 255, 255, 0.2);
            font-size: 0.9rem;
            white-space: nowrap;
        }

        .users-table td {
            padding: 15px 20px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
            color: rgba(255, 255, 255, 0.9);
            font-size: 0.9rem;
        }

        .users-table tr:hover {
            background: rgba(255, 255, 255, 0.05);
        }

        .role-badge {
            padding: 4px 12px;
            border-radius: 12px;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
        }

        .role-admin {
            background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);
            color: white;
        }

        .role-student {
            background: linear-gradient(135deg, #3b82f6 0%, #1d4ed8 100%);
            color: white;
        }

        .alert {
            padding: 15px 20px;
            border-radius: 12px;
            margin-bottom: 25px;
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .alert-success {
            background: rgba(16, 185, 129, 0.2);
            border: 1px solid rgba(16, 185, 129, 0.3);
            color: #10b981;
        }

        .alert-danger {
            background: rgba(239, 68, 68, 0.2);
            border: 1px solid rgba(239, 68, 68, 0.3);
            color: #ef4444;
        }

        .modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
            backdrop-filter: blur(5px);
        }

        .modal-content {
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 20px;
            margin: 5% auto;
            padding: 30px;
            width: 90%;
            max-width: 500px;
            position: relative;
        }

        .modal h3 {
            color: white;
            font-size: 1.5rem;
            font-weight: 700;
            margin-bottom: 20px;
        }

        .form-group {
            margin-bottom: 20px;
        }

        .form-group label {
            color: white;
            font-weight: 600;
            margin-bottom: 8px;
            display: block;
            font-size: 0.9rem;
        }

        .form-group input, .form-group select {
            width: 100%;
        }

        .modal-actions {
            display: flex;
            gap: 15px;
            justify-content: flex-end;
            margin-top: 30px;
        }

        .close {
            position: absolute;
            right: 20px;
            top: 20px;
            font-size: 28px;
            font-weight: bold;
            color: white;
            cursor: pointer;
        }

        .close:hover {
            opacity: 0.7;
        }

        .empty-state {
            padding: 60px;
            text-align: center;
            color: rgba(255, 255, 255, 0.6);
        }

        .empty-state i {
            font-size: 4rem;
            margin-bottom: 20px;
            opacity: 0.5;
        }

        @media (max-width: 768px) {
            .container {
                padding: 15px;
            }

            .header {
                padding: 20px;
                text-align: center;
            }

            .header h1 {
                font-size: 2rem;
            }

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .filters-grid {
                grid-template-columns: 1fr;
            }

            .modal-content {
                margin: 10% auto;
                padding: 20px;
            }
        }

        @media (max-width: 480px) {
            .stats-grid {
                grid-template-columns: 1fr;
            }
        }

        .loading {
            display: inline-block;
            animation: spin 1s linear infinite;
        }

        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
    </style>
</head>
<body>
    <div class="container">
        <!-- Header -->
        <div class="header">
            <h1><i class="fas fa-users"></i> Manage Users</h1>
            <div style="display: flex; gap: 15px;">
                <button onclick="openAddUserModal()" class="btn btn-success">
                    <i class="fas fa-user-plus"></i>
                    Add User
                </button>
                <a href="admin_dashboard.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i>
                    Dashboard
                </a>
            </div>
        </div>

        <!-- Success/Error Messages -->
        <?php if ($success_message): ?>
        <div class="alert alert-success">
            <i class="fas fa-check-circle"></i>
            <?php echo htmlspecialchars($success_message); ?>
        </div>
        <?php endif; ?>

        <?php if ($error_message): ?>
        <div class="alert alert-danger">
            <i class="fas fa-exclamation-circle"></i>
            <?php echo htmlspecialchars($error_message); ?>
        </div>
        <?php endif; ?>

        <!-- Statistics -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="icon"><i class="fas fa-users"></i></div>
                <div class="number"><?php echo number_format($stats['total_users']); ?></div>
                <div class="label">Total Users</div>
            </div>
            <div class="stat-card">
                <div class="icon"><i class="fas fa-user-graduate"></i></div>
                <div class="number"><?php echo number_format($stats['total_students']); ?></div>
                <div class="label">Students</div>
            </div>
            <div class="stat-card">
                <div class="icon"><i class="fas fa-user-shield"></i></div>
                <div class="number"><?php echo number_format($stats['total_admins']); ?></div>
                <div class="label">Admins</div>
            </div>
            <div class="stat-card">
                <div class="icon"><i class="fas fa-user-plus"></i></div>
                <div class="number"><?php echo number_format($stats['new_users_week']); ?></div>
                <div class="label">New This Week</div>
            </div>
        </div>

        <!-- Users Section -->
        <div class="section">
            <div class="section-header">
                <h2><i class="fas fa-list"></i> User Management</h2>
                <span style="color: rgba(255,255,255,0.8); font-size: 0.9rem;">
                    <?php echo number_format(count($users)); ?> users found
                </span>
            </div>

            <!-- Filters -->
            <div class="filters-section">
                <form method="GET" id="filterForm">
                    <div class="filters-grid">
                        <div class="filter-group">
                            <label for="role">Filter by Role</label>
                            <select id="role" name="role" class="form-control">
                                <option value="">-- All Roles --</option>
                                <option value="student" <?php echo ($role_filter === 'student') ? 'selected' : ''; ?>>Students</option>
                                <option value="admin" <?php echo ($role_filter === 'admin') ? 'selected' : ''; ?>>Admins</option>
                            </select>
                        </div>
                        <div class="filter-group">
                            <label for="search">Search Users</label>
                            <input type="text" id="search" name="search" class="form-control" 
                                   placeholder="Name, email, or roll number..."
                                   value="<?php echo htmlspecialchars($search_query); ?>">
                        </div>
                    </div>
                    <div style="display: flex; gap: 15px; justify-content: flex-end;">
                        <a href="manage_users.php" class="btn btn-secondary">
                            <i class="fas fa-times"></i>
                            Clear
                        </a>
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-search"></i>
                            Filter
                        </button>
                    </div>
                </form>
            </div>

            <!-- Users Table -->
            <?php if (!empty($users)): ?>
            <div class="users-table-container">
                <table class="users-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Roll No</th>
                            <th>Role</th>
                            <th>Submissions</th>
                            <th>Accepted</th>
                            <th>Avg Score</th>
                            <th>Last Activity</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $user): ?>
                        <tr>
                            <td>
                                <strong style="color: white;"><?php echo htmlspecialchars($user['name']); ?></strong>
                                <br>
                                <small style="color: rgba(255,255,255,0.6);">
                                    Joined <?php echo date('M j, Y', strtotime($user['created_at'])); ?>
                                </small>
                            </td>
                            <td><?php echo htmlspecialchars($user['email']); ?></td>
                            <td><?php echo htmlspecialchars($user['roll_no']) ?: '-'; ?></td>
                            <td>
                                <span class="role-badge role-<?php echo $user['role']; ?>">
                                    <?php echo ucfirst($user['role']); ?>
                                </span>
                            </td>
                            <td><?php echo number_format($user['total_submissions']); ?></td>
                            <td><?php echo number_format($user['accepted_submissions']); ?></td>
                            <td><?php echo $user['avg_score'] ? round($user['avg_score'], 1) . '%' : '-'; ?></td>
                            <td><?php echo $user['last_submission'] ? date('M j, g:i A', strtotime($user['last_submission'])) : 'Never'; ?></td>
                            <td>
                                <div style="display: flex; gap: 5px;">
                                    <button onclick="openEditUserModal(<?php echo htmlspecialchars(json_encode($user)); ?>)" 
                                            class="btn btn-primary btn-sm">
                                        <i class="fas fa-edit"></i>
                                    </button>
                                    <?php if ($user['id'] != $_SESSION['user_id']): ?>
                                    <button onclick="confirmDeleteUser(<?php echo $user['id']; ?>, '<?php echo htmlspecialchars($user['name']); ?>')" 
                                            class="btn btn-danger btn-sm">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="empty-state">
                <i class="fas fa-users"></i>
                <h3>No Users Found</h3>
                <p>No users match your current filters.</p>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Add User Modal -->
    <div id="addUserModal" class="modal">
        <div class="modal-content">
            <span class="close" onclick="closeModal('addUserModal')">&times;</span>
            <h3><i class="fas fa-user-plus"></i> Add New User</h3>
            <form method="POST">
                <input type="hidden" name="action" value="add_user">
                
                <div class="form-group">
                    <label for="add_name">Full Name *</label>
                    <input type="text" id="add_name" name="name" class="form-control" required>
                </div>
                
                <div class="form-group">
                    <label for="add_email">Email Address *</label>
                    <input type="email" id="add_email" name="email" class="form-control" required>
                </div>
                
                <div class="form-group">
                    <label for="add_roll_no">Roll Number</label>
                    <input type="text" id="add_roll_no" name="roll_no" class="form-control">
                </div>
                
                <div class="form-group">
                    <label for="add_password">Password *</label>
                    <input type="password" id="add_password" name="password" class="form-control" required>
                </div>
                
                <div class="form-group">
                    <label for="add_role">Role *</label>
                    <select id="add_role" name="role" class="form-control" required>
                        <option value="student">Student</option>
                        <option value="admin">Admin</option>
                    </select>
                </div>
                
                <div class="modal-actions">
                    <button type="button" onclick="closeModal('addUserModal')" class="btn btn-secondary">Cancel</button>
                    <button type="submit" class="btn btn-success">
                        <i class="fas fa-user-plus"></i>
                        Add User
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit User Modal -->
    <div id="editUserModal" class="modal">
        <div class="modal-content">
            <span class="close" onclick="closeModal('editUserModal')">&times;</span>
            <h3><i class="fas fa-user-edit"></i> Edit User</h3>
            <form method="POST">
                <input type="hidden" name="action" value="edit_user">
                <input type="hidden" id="edit_user_id" name="user_id">
                
                <div class="form-group">
                    <label for="edit_name">Full Name *</label>
                    <input type="text" id="edit_name" name="name" class="form-control" required>
                </div>
                
                <div class="form-group">
                    <label for="edit_email">Email Address *</label>
                    <input type="email" id="edit_email" name="email" class="form-control" required>
                </div>
                
                <div class="form-group">
                    <label for="edit_roll_no">Roll Number</label>
                    <input type="text" id="edit_roll_no" name="roll_no" class="form-control">
                </div>
                
                <div class="form-group">
                    <label for="edit_role">Role *</label>
                    <select id="edit_role" name="role" class="form-control" required>
                        <option value="student">Student</option>
                        <option value="admin">Admin</option>
                    </select>
                </div>
                
                <div class="modal-actions">
                    <button type="button" onclick="closeModal('editUserModal')" class="btn btn-secondary">Cancel</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save"></i>
                        Update User
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Delete confirmation form (hidden) -->
    <form id="deleteForm" method="POST" style="display: none;">
        <input type="hidden" name="action" value="delete_user">
        <input type="hidden" id="delete_user_id" name="user_id">
    </form>

    <script>
        function openAddUserModal() {
            document.getElementById('addUserModal').style.display = 'block';
            document.getElementById('add_name').focus();
        }

        function openEditUserModal(user) {
            document.getElementById('edit_user_id').value = user.id;
            document.getElementById('edit_name').value = user.name;
            document.getElementById('edit_email').value = user.email;
            document.getElementById('edit_roll_no').value = user.roll_no || '';
            document.getElementById('edit_role').value = user.role;
            document.getElementById('editUserModal').style.display = 'block';
            document.getElementById('edit_name').focus();
        }

        function closeModal(modalId) {
            document.getElementById(modalId).style.display = 'none';
        }

        function confirmDeleteUser(userId, userName) {
            if (confirm(`Are you sure you want to delete user "${userName}"?\n\nThis will also delete all their submissions and cannot be undone.`)) {
                document.getElementById('delete_user_id').value = userId;
                document.getElementById('deleteForm').submit();
            }
        }

        // Close modal when clicking outside
        window.onclick = function(event) {
            const modals = document.querySelectorAll('.modal');
            modals.forEach(modal => {
                if (event.target === modal) {
                    modal.style.display = 'none';
                }
            });
        }

        // Auto-submit filters on change
        document.getElementById('role').addEventListener('change', function() {
            document.getElementById('filterForm').submit();
        });

        // Search with debounce
        let searchTimeout;
        document.getElementById('search').addEventListener('input', function() {
            clearTimeout(searchTimeout);
            searchTimeout = setTimeout(() => {
                if (this.value.length >= 3 || this.value.length === 0) {
                    document.getElementById('filterForm').submit();
                }
            }, 500);
        });

        // Form validation
        document.querySelectorAll('form').forEach(form => {
            form.addEventListener('submit', function(e) {
                const submitBtn = this.querySelector('button[type="submit"]');
                if (submitBtn) {
                    const icon = submitBtn.querySelector('i');
                    if (icon && !icon.classList.contains('fa-spinner')) {
                        icon.className = 'fas fa-spinner loading';
                    }
                    submitBtn.disabled = true;
                }
            });
        });
    </script>
</body>
</html>