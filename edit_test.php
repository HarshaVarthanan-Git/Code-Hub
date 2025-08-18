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

$message = '';
$error = '';
$test = null;

// Get test ID
$test_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($test_id <= 0) {
    header('Location: admin_dashboard.php');
    exit();
}

// Fetch test details
try {
    $stmt = $pdo->prepare("SELECT * FROM tests WHERE id = ?");
    $stmt->execute([$test_id]);
    $test = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$test) {
        $error = "Test not found.";
    }
} catch (PDOException $e) {
    $error = "Error fetching test: " . $e->getMessage();
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $test) {
    $name = trim($_POST['name']);
    $description = trim($_POST['description']);
    $start_time = $_POST['start_time'];
    $end_time = $_POST['end_time'];
    
    // Validation
    if (empty($name)) {
        $error = "Test name is required.";
    } elseif (empty($start_time) || empty($end_time)) {
        $error = "Start time and end time are required.";
    } elseif (strtotime($start_time) >= strtotime($end_time)) {
        $error = "End time must be after start time.";
    } else {
        try {
            $stmt = $pdo->prepare("UPDATE tests SET name = ?, description = ?, start_time = ?, end_time = ? WHERE id = ?");
            
            if ($stmt->execute([$name, $description, $start_time, $end_time, $test_id])) {
                // Log the activity
                $logStmt = $pdo->prepare("INSERT INTO system_logs (user_id, action, details, ip_address) VALUES (?, ?, ?, ?)");
                $logStmt->execute([
                    $_SESSION['user_id'],
                    'Test Updated',
                    "Updated test: {$name} (ID: {$test_id})",
                    $_SERVER['REMOTE_ADDR']
                ]);
                
                $message = "Test updated successfully!";
                // Refresh test data
                $stmt = $pdo->prepare("SELECT * FROM tests WHERE id = ?");
                $stmt->execute([$test_id]);
                $test = $stmt->fetch(PDO::FETCH_ASSOC);
            } else {
                $error = "Failed to update test.";
            }
        } catch (PDOException $e) {
            $error = "Database error: " . $e->getMessage();
        }
    }
}

// Get test statistics
if ($test) {
    $statsQuery = "
        SELECT 
            COUNT(DISTINCT p.id) as problem_count,
            COUNT(DISTINCT s.user_id) as participant_count,
            COUNT(s.id) as total_submissions,
            COUNT(CASE WHEN s.status = 'Accepted' THEN 1 END) as accepted_submissions,
            AVG(CASE WHEN s.score > 0 THEN s.score END) as avg_score
        FROM tests t
        LEFT JOIN problems p ON t.id = p.test_id
        LEFT JOIN submissions s ON p.id = s.problem_id
        WHERE t.id = ?
    ";
    $statsStmt = $pdo->prepare($statsQuery);
    $statsStmt->execute([$test_id]);
    $stats = $statsStmt->fetch(PDO::FETCH_ASSOC);
}

function getTestStatus($test) {
    $now = new DateTime();
    $start = new DateTime($test['start_time']);
    $end = new DateTime($test['end_time']);
    
    if ($now < $start) {
        return ['status' => 'upcoming', 'class' => 'status-upcoming', 'text' => 'Upcoming'];
    } elseif ($now >= $start && $now <= $end) {
        return ['status' => 'active', 'class' => 'status-active', 'text' => 'Active'];
    } else {
        return ['status' => 'completed', 'class' => 'status-completed', 'text' => 'Completed'];
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Test - CodeHub Admin</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap');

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
            max-width: 1200px;
            margin: 0 auto;
            padding: 20px;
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
        }

        .header h1 {
            color: white;
            font-size: 2rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .btn {
            padding: 10px 20px;
            border: none;
            border-radius: 12px;
            font-weight: 600;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.3s ease;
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
            box-shadow: 0 8px 20px rgba(0,0,0,0.2);
        }

        .content-grid {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 30px;
        }

        .main-section, .sidebar {
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 20px;
            overflow: hidden;
        }

        .section-header {
            padding: 25px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.2);
        }

        .section-header h2 {
            color: white;
            font-size: 1.3rem;
            font-weight: 600;
            margin-bottom: 10px;
        }

        .section-content {
            padding: 25px;
        }

        .form-group {
            margin-bottom: 20px;
        }

        .form-group label {
            display: block;
            color: white;
            font-weight: 500;
            margin-bottom: 8px;
        }

        .form-control {
            width: 100%;
            padding: 12px 15px;
            border: 1px solid rgba(255, 255, 255, 0.3);
            border-radius: 10px;
            background: rgba(255, 255, 255, 0.1);
            color: white;
            font-size: 14px;
            transition: all 0.3s ease;
        }

        .form-control:focus {
            outline: none;
            border-color: rgba(255, 255, 255, 0.5);
            background: rgba(255, 255, 255, 0.15);
        }

        .form-control::placeholder {
            color: rgba(255, 255, 255, 0.6);
        }

        textarea.form-control {
            resize: vertical;
            min-height: 100px;
        }

        .alert {
            padding: 15px;
            border-radius: 10px;
            margin-bottom: 20px;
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

        .stat-card {
            background: rgba(255, 255, 255, 0.1);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 15px;
            padding: 20px;
            text-align: center;
            margin-bottom: 20px;
        }

        .stat-card .number {
            font-size: 2rem;
            font-weight: 700;
            color: white;
            margin-bottom: 5px;
        }

        .stat-card .label {
            color: rgba(255, 255, 255, 0.8);
            font-size: 0.9rem;
        }

        .status-badge {
            padding: 6px 12px;
            border-radius: 12px;
            font-size: 0.8rem;
            font-weight: 600;
            text-transform: uppercase;
            margin-bottom: 15px;
            display: inline-block;
        }

        .status-upcoming {
            background: linear-gradient(135deg, #3b82f6 0%, #1d4ed8 100%);
            color: white;
        }

        .status-active {
            background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);
            color: white;
            animation: pulse 2s infinite;
        }

        .status-completed {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            color: white;
        }

        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.8; }
        }

        .action-buttons {
            display: flex;
            gap: 15px;
            flex-wrap: wrap;
            margin-top: 20px;
        }

        .datetime-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
        }

        .quick-actions {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .quick-action-btn {
            width: 100%;
            padding: 12px;
            font-size: 0.9rem;
            justify-content: center;
        }

        @media (max-width: 768px) {
            .content-grid {
                grid-template-columns: 1fr;
            }

            .datetime-grid {
                grid-template-columns: 1fr;
            }

            .header {
                text-align: center;
                gap: 15px;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1><i class="fas fa-edit"></i> Edit Test</h1>
            <div style="display: flex; gap: 15px; flex-wrap: wrap;">
                <a href="admin_dashboard.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i>
                    Back to Dashboard
                </a>
                <a href="test_problems.php?test_id=<?php echo $test_id; ?>" class="btn btn-primary">
                    <i class="fas fa-list"></i>
                    Manage Problems
                </a>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($message); ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger">
                <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <?php if ($test): ?>
            <div class="content-grid">
                <div class="main-section">
                    <div class="section-header">
                        <h2>Test Details</h2>
                        <?php $testStatus = getTestStatus($test); ?>
                        <span class="status-badge <?php echo $testStatus['class']; ?>">
                            <?php echo $testStatus['text']; ?>
                        </span>
                    </div>
                    <div class="section-content">
                        <form method="POST">
                            <div class="form-group">
                                <label for="name">Test Name *</label>
                                <input type="text" id="name" name="name" class="form-control" 
                                       value="<?php echo htmlspecialchars($test['name']); ?>" required>
                            </div>

                            <div class="form-group">
                                <label for="description">Description</label>
                                <textarea id="description" name="description" class="form-control" 
                                          placeholder="Enter test description..."><?php echo htmlspecialchars($test['description']); ?></textarea>
                            </div>

                            <div class="datetime-grid">
                                <div class="form-group">
                                    <label for="start_time">Start Time *</label>
                                    <input type="datetime-local" id="start_time" name="start_time" class="form-control" 
                                           value="<?php echo date('Y-m-d\TH:i', strtotime($test['start_time'])); ?>" required>
                                </div>

                                <div class="form-group">
                                    <label for="end_time">End Time *</label>
                                    <input type="datetime-local" id="end_time" name="end_time" class="form-control" 
                                           value="<?php echo date('Y-m-d\TH:i', strtotime($test['end_time'])); ?>" required>
                                </div>
                            </div>

                            <div class="action-buttons">
                                <button type="submit" class="btn btn-success">
                                    <i class="fas fa-save"></i>
                                    Update Test
                                </button>
                                <a href="test_problems.php?test_id=<?php echo $test_id; ?>" class="btn btn-primary">
                                    <i class="fas fa-list"></i>
                                    Manage Problems
                                </a>
                                <a href="test_results.php?test_id=<?php echo $test_id; ?>" class="btn btn-secondary">
                                    <i class="fas fa-chart-bar"></i>
                                    View Results
                                </a>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="sidebar">
                    <div class="section-header">
                        <h2>Test Statistics</h2>
                    </div>
                    <div class="section-content">
                        <div class="stat-card">
                            <div class="number"><?php echo $stats['problem_count'] ?: 0; ?></div>
                            <div class="label">Problems</div>
                        </div>
                        <div class="stat-card">
                            <div class="number"><?php echo $stats['participant_count'] ?: 0; ?></div>
                            <div class="label">Participants</div>
                        </div>
                        <div class="stat-card">
                            <div class="number"><?php echo $stats['total_submissions'] ?: 0; ?></div>
                            <div class="label">Total Submissions</div>
                        </div>
                        <div class="stat-card">
                            <div class="number"><?php echo $stats['accepted_submissions'] ?: 0; ?></div>
                            <div class="label">Accepted</div>
                        </div>
                        <div class="stat-card">
                            <div class="number"><?php echo $stats['avg_score'] ? round($stats['avg_score'], 1) : 0; ?>%</div>
                            <div class="label">Average Score</div>
                        </div>

                        <div class="quick-actions">
                            <a href="add_problem.php?test_id=<?php echo $test_id; ?>" class="btn btn-success quick-action-btn">
                                <i class="fas fa-plus"></i>
                                Add Problem
                            </a>
                            <a href="test_problems.php?test_id=<?php echo $test_id; ?>" class="btn btn-primary quick-action-btn">
                                <i class="fas fa-list"></i>
                                Manage Problems
                            </a>
                            <a href="test_results.php?test_id=<?php echo $test_id; ?>" class="btn btn-secondary quick-action-btn">
                                <i class="fas fa-chart-bar"></i>
                                View Results
                            </a>
                            <a href="export_test.php?test_id=<?php echo $test_id; ?>" class="btn btn-secondary quick-action-btn">
                                <i class="fas fa-download"></i>
                                Export Test
                            </a>
                        </div>

                        <?php if ($testStatus['status'] === 'upcoming' || $testStatus['status'] === 'completed'): ?>
                            <div style="margin-top: 20px; padding-top: 20px; border-top: 1px solid rgba(255,255,255,0.2);">
                                <button class="btn btn-danger quick-action-btn" 
                                        onclick="deleteTest(<?php echo $test_id; ?>)">
                                    <i class="fas fa-trash"></i>
                                    Delete Test
                                </button>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <script>
        // Form validation
        document.querySelector('form').addEventListener('submit', function(e) {
            const startTime = new Date(document.getElementById('start_time').value);
            const endTime = new Date(document.getElementById('end_time').value);
            
            if (startTime >= endTime) {
                e.preventDefault();
                alert('End time must be after start time.');
                return false;
            }
        });

        // Delete test function
        function deleteTest(testId) {
            if (confirm('Are you sure you want to delete this test? This action cannot be undone and will delete all associated problems and submissions.')) {
                // Create a form to submit delete request
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = 'delete_test.php';
                
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'test_id';
                input.value = testId;
                
                form.appendChild(input);
                document.body.appendChild(form);
                form.submit();
            }
        }

        // Auto-save draft functionality
        let autoSaveTimer;
        const formInputs = document.querySelectorAll('input, textarea');
        
        formInputs.forEach(input => {
            input.addEventListener('input', function() {
                clearTimeout(autoSaveTimer);
                autoSaveTimer = setTimeout(saveDraft, 2000);
            });
        });

        function saveDraft() {
            const formData = new FormData(document.querySelector('form'));
            formData.append('action', 'save_draft');
            
            fetch('save_test_draft.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    console.log('Draft saved');
                }
            })
            .catch(error => console.error('Error saving draft:', error));
        }

        // Real-time validation
        document.getElementById('name').addEventListener('input', function() {
            if (this.value.length > 120) {
                this.setCustomValidity('Test name cannot exceed 120 characters');
            } else {
                this.setCustomValidity('');
            }
        });

        // Date/time validation
        function validateDateTime() {
            const startTime = document.getElementById('start_time');
            const endTime = document.getElementById('end_time');
            
            const now = new Date();
            const start = new Date(startTime.value);
            const end = new Date(endTime.value);
            
            // Check if start time is in the past (only for upcoming tests)
            <?php if ($testStatus['status'] === 'upcoming'): ?>
            if (start < now) {
                startTime.setCustomValidity('Start time cannot be in the past');
            } else {
                startTime.setCustomValidity('');
            }
            <?php endif; ?>
            
            // Check if end time is after start time
            if (end <= start) {
                endTime.setCustomValidity('End time must be after start time');
            } else {
                endTime.setCustomValidity('');
            }
        }

        document.getElementById('start_time').addEventListener('change', validateDateTime);
        document.getElementById('end_time').addEventListener('change', validateDateTime);

        // Initial validation
        validateDateTime();
    </script>
</body>
</html>