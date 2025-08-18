<?php
session_start();

// Redirect if already logged in
if (isset($_SESSION['user_id'])) {
    if ($_SESSION['role'] === 'admin') {
        header('Location: admin_dashboard.php');
    } else {
        header('Location: student_dashboard.php');
    }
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

$error_message = '';
$success_message = '';

// Handle login form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? ''); // Email for both roles
    $roll_no = trim($_POST['roll_no'] ?? ''); // Roll number (for students)
    $password = $_POST['password'] ?? '';
    $role = $_POST['role'] ?? '';
    
    // Validate inputs
    if (empty($username) || empty($password) || empty($role)) {
        $error_message = "Please fill in all required fields.";
    } elseif ($role === 'student' && empty($roll_no)) {
        $error_message = "Roll number is required for students.";
    } else {
        try {
            // DEBUG: Add some debugging info (remove this in production)
            error_log("Login attempt - Email: $username, Roll: $roll_no, Role: $role");
            
            // Prepare query based on role
            if ($role === 'student') {
                // For students, check email (username) and roll_no
                $stmt = $pdo->prepare("
                    SELECT id, name, email, roll_no, password, role 
                    FROM users 
                    WHERE email = ? AND roll_no = ? AND role = 'student'
                ");
                $stmt->execute([$username, $roll_no]);
            } else {
                // For admins, only check email (username)
                $stmt = $pdo->prepare("
                    SELECT id, name, email, password, role 
                    FROM users 
                    WHERE email = ? AND role = 'admin'
                ");
                $stmt->execute([$username]);
            }
            
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            
            // DEBUG: Log what we found
            if ($user) {
                error_log("User found: " . json_encode($user));
            } else {
                error_log("No user found with these credentials");
            }
            
            if ($user) {
                // Check if password is hashed or plain text
                $password_match = false;
                
                // DEBUG: Log password comparison
                error_log("Comparing passwords - Input: '$password', DB: '{$user['password']}'");
                
                if (password_get_info($user['password'])['algo']) {
                    // Password is hashed, use password_verify
                    $password_match = password_verify($password, $user['password']);
                    error_log("Using password_verify: " . ($password_match ? 'MATCH' : 'NO MATCH'));
                } else {
                    // Password is plain text, do direct comparison
                    $password_match = ($password === $user['password']);
                    error_log("Using direct comparison: " . ($password_match ? 'MATCH' : 'NO MATCH'));
                }
                
                if ($password_match) {
                if ($password_match) {
                    // Login successful
                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['email'] = $user['email'];
                    $_SESSION['role'] = $user['role'];
                    $_SESSION['name'] = $user['name'];
                    
                    if ($role === 'student') {
                        $_SESSION['roll_no'] = $user['roll_no'];
                    }
                    
                    // Update last login time (if column exists)
                    try {
                        $updateStmt = $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?");
                        $updateStmt->execute([$user['id']]);
                    } catch (PDOException $e) {
                        // Ignore if last_login column doesn't exist
                    }
                    
                    // Redirect to appropriate dashboard
                    if ($user['role'] === 'admin') {
                        header('Location: admin_dashboard.php');
                    } else {
                        header('Location: student_dashboard.php');
                    }
                    exit();
                }
                } else {
                    $error_message = "Invalid credentials. Please check your details and try again.";
                }
            } else {
                $error_message = "Invalid credentials. Please check your details and try again.";
            }
        } catch (PDOException $e) {
            error_log("Database error: " . $e->getMessage());
            $error_message = "Login failed. Please try again later.";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - CodeHub</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap');

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Poppins', sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 25%, #f093fb 50%, #f5576c 75%, #4facfe 100%);
            background-size: 400% 400%;
            animation: gradientShift 15s ease infinite;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            position: relative;
            overflow: hidden;
        }

        @keyframes gradientShift {
            0% { background-position: 0% 50%; }
            50% { background-position: 100% 50%; }
            100% { background-position: 0% 50%; }
        }

        /* Floating elements */
        .floating-shapes {
            position: absolute;
            width: 100%;
            height: 100%;
            overflow: hidden;
            z-index: 1;
        }

        .shape {
            position: absolute;
            background: rgba(255, 255, 255, 0.1);
            border-radius: 50%;
            animation: float 20s infinite linear;
        }

        .shape:nth-child(1) {
            width: 80px;
            height: 80px;
            left: 10%;
            animation-duration: 25s;
        }

        .shape:nth-child(2) {
            width: 120px;
            height: 120px;
            left: 80%;
            animation-duration: 30s;
            animation-delay: -5s;
        }

        .shape:nth-child(3) {
            width: 60px;
            height: 60px;
            left: 50%;
            animation-duration: 20s;
            animation-delay: -10s;
        }

        .shape:nth-child(4) {
            width: 100px;
            height: 100px;
            left: 20%;
            animation-duration: 35s;
            animation-delay: -15s;
        }

        .shape:nth-child(5) {
            width: 150px;
            height: 150px;
            left: 70%;
            animation-duration: 28s;
            animation-delay: -20s;
        }

        @keyframes float {
            0% {
                transform: translateY(100vh) rotate(0deg);
            }
            100% {
                transform: translateY(-100px) rotate(360deg);
            }
        }

        .login-container {
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 25px;
            box-shadow: 0 25px 50px rgba(0, 0, 0, 0.2);
            overflow: hidden;
            width: 100%;
            max-width: 450px;
            animation: slideUp 0.8s ease-out;
            position: relative;
            z-index: 10;
        }

        @keyframes slideUp {
            from {
                opacity: 0;
                transform: translateY(50px) scale(0.9);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        .login-header {
            background: linear-gradient(135deg, rgba(79, 70, 229, 0.9) 0%, rgba(124, 58, 237, 0.9) 100%);
            color: white;
            padding: 40px 30px;
            text-align: center;
            position: relative;
            overflow: hidden;
        }

        .login-header::before {
            content: '';
            position: absolute;
            top: -50%;
            left: -50%;
            width: 200%;
            height: 200%;
            background: radial-gradient(circle, rgba(255,255,255,0.1) 0%, transparent 70%);
            animation: pulse 4s ease-in-out infinite;
        }

        @keyframes pulse {
            0%, 100% { opacity: 0.3; transform: scale(1); }
            50% { opacity: 0.6; transform: scale(1.1); }
        }

        .login-header .logo {
            font-size: 48px;
            margin-bottom: 10px;
            display: inline-block;
            animation: logoSpin 20s linear infinite;
        }

        @keyframes logoSpin {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }

        .login-header h1 {
            font-size: 32px;
            margin-bottom: 10px;
            font-weight: 700;
            position: relative;
            z-index: 2;
        }

        .login-header p {
            opacity: 0.95;
            font-size: 16px;
            font-weight: 300;
            position: relative;
            z-index: 2;
        }

        .login-form {
            padding: 40px 30px;
            background: rgba(255, 255, 255, 0.05);
        }

        .role-toggle {
            display: flex;
            background: rgba(255, 255, 255, 0.1);
            border-radius: 15px;
            padding: 6px;
            margin-bottom: 30px;
            position: relative;
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        .role-option {
            flex: 1;
            padding: 15px;
            text-align: center;
            cursor: pointer;
            border-radius: 10px;
            transition: all 0.4s cubic-bezier(0.4, 0, 0.2, 1);
            font-weight: 600;
            font-size: 15px;
            position: relative;
            z-index: 2;
            color: rgba(255, 255, 255, 0.8);
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }

        .role-option.active {
            background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%);
            color: white;
            box-shadow: 0 8px 25px rgba(79, 70, 229, 0.4);
            transform: translateY(-2px);
        }

        .form-group {
            margin-bottom: 25px;
            position: relative;
        }

        .form-group label {
            display: block;
            margin-bottom: 10px;
            font-weight: 500;
            color: rgba(255, 255, 255, 0.9);
            font-size: 15px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .input-container {
            position: relative;
        }

        .input-icon {
            position: absolute;
            left: 16px;
            top: 50%;
            transform: translateY(-50%);
            color: rgba(255, 255, 255, 0.6);
            font-size: 18px;
            transition: all 0.3s ease;
            z-index: 2;
        }

        .form-group input {
            width: 100%;
            padding: 18px 20px 18px 50px;
            border: 2px solid rgba(255, 255, 255, 0.2);
            border-radius: 12px;
            font-size: 16px;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            background: rgba(255, 255, 255, 0.1);
            color: white;
            backdrop-filter: blur(10px);
        }

        .form-group input::placeholder {
            color: rgba(255, 255, 255, 0.5);
        }

        .form-group input:focus {
            outline: none;
            border-color: #4f46e5;
            background: rgba(255, 255, 255, 0.15);
            box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.2);
            transform: translateY(-2px);
        }

        .form-group input:focus + .input-icon {
            color: #4f46e5;
            transform: translateY(-50%) scale(1.1);
        }

        .login-btn {
            width: 100%;
            background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 50%, #ec4899 100%);
            background-size: 200% 100%;
            color: white;
            border: none;
            padding: 20px;
            border-radius: 12px;
            font-size: 17px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.4s cubic-bezier(0.4, 0, 0.2, 1);
            text-transform: uppercase;
            letter-spacing: 1px;
            position: relative;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
        }

        .login-btn::before {
            content: '';
            position: absolute;
            top: 0;
            left: -100%;
            width: 100%;
            height: 100%;
            background: linear-gradient(90deg, transparent, rgba(255,255,255,0.3), transparent);
            transition: all 0.5s;
        }

        .login-btn:hover {
            background-position: 100% 0;
            transform: translateY(-3px);
            box-shadow: 0 15px 35px rgba(79, 70, 229, 0.4);
        }

        .login-btn:hover::before {
            left: 100%;
        }

        .login-btn:active {
            transform: translateY(-1px);
        }

        .alert {
            padding: 16px 20px;
            border-radius: 12px;
            margin-bottom: 25px;
            font-size: 14px;
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 10px;
            animation: slideIn 0.5s ease-out;
        }

        @keyframes slideIn {
            from {
                opacity: 0;
                transform: translateX(-20px);
            }
            to {
                opacity: 1;
                transform: translateX(0);
            }
        }

        .alert-error {
            background: rgba(239, 68, 68, 0.2);
            color: #fca5a5;
            border: 1px solid rgba(239, 68, 68, 0.3);
            backdrop-filter: blur(10px);
        }

        .alert-success {
            background: rgba(34, 197, 94, 0.2);
            color: #86efac;
            border: 1px solid rgba(34, 197, 94, 0.3);
            backdrop-filter: blur(10px);
        }

        .forgot-password {
            text-align: center;
            margin-top: 25px;
        }

        .forgot-password a {
            color: rgba(255, 255, 255, 0.8);
            text-decoration: none;
            font-size: 14px;
            font-weight: 500;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }

        .forgot-password a:hover {
            color: white;
            text-decoration: underline;
            transform: translateY(-1px);
        }

        .register-hint {
            font-size: 12px;
            color: rgba(255, 255, 255, 0.6);
            margin-top: 8px;
            display: flex;
            align-items: center;
            gap: 5px;
        }

        .student-fields {
            max-height: 0;
            overflow: hidden;
            transition: all 0.4s cubic-bezier(0.4, 0, 0.2, 1);
            opacity: 0;
        }

        .student-fields.show {
            max-height: 200px;
            opacity: 1;
        }

        @media (max-width: 480px) {
            .login-container {
                margin: 10px;
                max-width: none;
            }
            
            .login-header {
                padding: 30px 20px;
            }
            
            .login-header h1 {
                font-size: 28px;
            }
            
            .login-form {
                padding: 30px 20px;
            }

            .shape {
                display: none;
            }
        }

        .loading {
            display: none;
        }

        .login-btn.loading {
            pointer-events: none;
            opacity: 0.7;
        }

        .login-btn.loading .loading {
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
    <div class="floating-shapes">
        <div class="shape"></div>
        <div class="shape"></div>
        <div class="shape"></div>
        <div class="shape"></div>
        <div class="shape"></div>
    </div>

    <div class="login-container">
        <div class="login-header">
            <div class="logo">💻</div>
            <h1>CodeHub</h1>
            <p>Welcome back! Please sign in to your account</p>
        </div>
        
        <div class="login-form">
            <?php if ($error_message): ?>
                <div class="alert alert-error">
                    <i class="fas fa-exclamation-circle"></i>
                    <?php echo htmlspecialchars($error_message); ?>
                </div>
            <?php endif; ?>
            
            <?php if ($success_message): ?>
                <div class="alert alert-success">
                    <i class="fas fa-check-circle"></i>
                    <?php echo htmlspecialchars($success_message); ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="" id="loginForm">
                <div class="role-toggle">
                    <div class="role-option active" data-role="student">
                        <i class="fas fa-user-graduate"></i>
                        Student
                    </div>
                    <div class="role-option" data-role="admin">
                        <i class="fas fa-user-shield"></i>
                        Admin
                    </div>
                </div>
                
                <input type="hidden" name="role" id="selectedRole" value="student">
                
                <div class="form-group">
                    <label for="username">
                        <i class="fas fa-envelope"></i>
                        Email Address
                    </label>
                    <div class="input-container">
                        <input 
                            type="email" 
                            id="username" 
                            name="username" 
                            placeholder="Enter your email address"
                            value="<?php echo isset($_POST['username']) ? htmlspecialchars($_POST['username']) : ''; ?>"
                            required
                        >
                        <i class="input-icon fas fa-envelope"></i>
                    </div>
                </div>

                <div class="student-fields show" id="studentFields">
                    <div class="form-group">
                        <label for="roll_no">
                            <i class="fas fa-id-card"></i>
                            Roll Number
                        </label>
                        <div class="input-container">
                            <input 
                                type="text" 
                                id="roll_no" 
                                name="roll_no" 
                                placeholder="Enter your roll number"
                                value="<?php echo isset($_POST['roll_no']) ? htmlspecialchars($_POST['roll_no']) : ''; ?>"
                                required
                            >
                            <i class="input-icon fas fa-id-card"></i>
                        </div>
                        <div class="register-hint">
                            <i class="fas fa-info-circle"></i>
                            Your unique student roll number
                        </div>
                    </div>
                </div>
                
                <div class="form-group">
                    <label for="password">
                        <i class="fas fa-lock"></i>
                        Password
                    </label>
                    <div class="input-container">
                        <input 
                            type="password" 
                            id="password" 
                            name="password" 
                            placeholder="Enter your password"
                            required
                        >
                        <i class="input-icon fas fa-lock"></i>
                    </div>
                </div>
                
                <button type="submit" class="login-btn" id="loginButton">
                    <i class="fas fa-sign-in-alt"></i>
                    <span class="btn-text">Sign In</span>
                    <i class="fas fa-spinner loading"></i>
                </button>
            </form>
            
            <div class="forgot-password">
                <a href="forgot_password.php">
                    <i class="fas fa-key"></i>
                    Forgot your password?
                </a>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const roleOptions = document.querySelectorAll('.role-option');
            const selectedRoleInput = document.getElementById('selectedRole');
            const studentFields = document.getElementById('studentFields');
            const rollNoInput = document.getElementById('roll_no');
            const loginForm = document.getElementById('loginForm');
            const loginButton = document.getElementById('loginButton');
            
            roleOptions.forEach(option => {
                option.addEventListener('click', function() {
                    // Remove active class from all options
                    roleOptions.forEach(opt => opt.classList.remove('active'));
                    
                    // Add active class to clicked option
                    this.classList.add('active');
                    
                    // Update hidden input value
                    const role = this.dataset.role;
                    selectedRoleInput.value = role;
                    
                    // Show/hide student fields based on role
                    if (role === 'admin') {
                        studentFields.classList.remove('show');
                        rollNoInput.removeAttribute('required');
                    } else {
                        studentFields.classList.add('show');
                        rollNoInput.setAttribute('required', 'required');
                    }
                    
                    // Clear form fields when switching roles
                    document.getElementById('username').value = '';
                    document.getElementById('roll_no').value = '';
                    document.getElementById('password').value = '';
                });
            });
            
            // Form submission with loading animation
            loginForm.addEventListener('submit', function(e) {
                const username = document.getElementById('username').value.trim();
                const password = document.getElementById('password').value;
                const role = selectedRoleInput.value;
                const rollNo = rollNoInput.value.trim();
                
                // Validate inputs
                if (!username || !password) {
                    e.preventDefault();
                    showAlert('Please fill in all required fields.', 'error');
                    return;
                }
                
                if (role === 'student' && !rollNo) {
                    e.preventDefault();
                    showAlert('Roll number is required for students.', 'error');
                    return;
                }
                
                // Show loading state
                loginButton.classList.add('loading');
                loginButton.querySelector('.btn-text').textContent = 'Signing In...';
            });
            
            // Input focus animations
            const inputs = document.querySelectorAll('input');
            inputs.forEach(input => {
                input.addEventListener('focus', function() {
                    this.parentElement.classList.add('focused');
                });
                
                input.addEventListener('blur', function() {
                    this.parentElement.classList.remove('focused');
                });
            });
            
            function showAlert(message, type) {
                // Remove existing alerts
                const existingAlerts = document.querySelectorAll('.alert');
                existingAlerts.forEach(alert => alert.remove());
                
                // Create new alert
                const alert = document.createElement('div');
                alert.className = `alert alert-${type}`;
                alert.innerHTML = `
                    <i class="fas fa-${type === 'error' ? 'exclamation-circle' : 'check-circle'}"></i>
                    ${message}
                `;
                
                // Insert alert at the beginning of the form
                const form = document.querySelector('.login-form');
                form.insertBefore(alert, form.firstChild);
                
                // Auto-hide alert after 5 seconds
                setTimeout(() => {
                    if (alert.parentElement) {
                        alert.remove();
                    }
                }, 5000);
            }
        });
    </script>
</body>
</html>