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

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $name = trim($_POST['name']);
        $description = trim($_POST['description']);
        $start_time = $_POST['start_time'];
        $end_time = $_POST['end_time'];
        
        // Validation
        if (empty($name) || empty($start_time) || empty($end_time)) {
            throw new Exception("Test name, start time, and end time are required.");
        }
        
        // Validate that end time is after start time
        if (strtotime($end_time) <= strtotime($start_time)) {
            throw new Exception("End time must be after start time.");
        }
        
        // Insert test
        $insertTestQuery = "INSERT INTO tests (name, description, start_time, end_time) VALUES (?, ?, ?, ?)";
        $insertTestStmt = $pdo->prepare($insertTestQuery);
        $insertTestStmt->execute([$name, $description, $start_time, $end_time]);
        
        $test_id = $pdo->lastInsertId();
        $success_message = "Test '{$name}' created successfully! Test ID: {$test_id}";
        
        // Clear form data
        $_POST = array();
        
    } catch (Exception $e) {
        $error_message = $e->getMessage();
    }
}

// Get current date and time for form defaults
$now = new DateTime();
$current_datetime = $now->format('Y-m-d\TH:i');
$future_datetime = $now->add(new DateInterval('PT2H'))->format('Y-m-d\TH:i');
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Test - CodeHub</title>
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
            max-width: 800px;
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

        .btn-warning {
            background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%);
            color: white;
        }

        .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(0,0,0,0.2);
        }

        .form-section {
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 20px;
            overflow: hidden;
        }

        .form-header {
            padding: 25px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.2);
        }

        .form-header h2 {
            color: white;
            font-size: 1.5rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .form-content {
            padding: 30px;
        }

        .form-group {
            margin-bottom: 25px;
        }

        .form-group label {
            color: white;
            font-weight: 600;
            margin-bottom: 8px;
            font-size: 0.95rem;
            display: block;
        }

        .form-control {
            width: 100%;
            padding: 15px;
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

        textarea.form-control {
            min-height: 120px;
            resize: vertical;
        }

        .datetime-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 25px;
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

        .form-actions {
            display: flex;
            gap: 15px;
            justify-content: flex-end;
            margin-top: 30px;
            padding-top: 30px;
            border-top: 1px solid rgba(255, 255, 255, 0.2);
        }

        .datetime-info {
            background: rgba(59, 130, 246, 0.2);
            border: 1px solid rgba(59, 130, 246, 0.3);
            border-radius: 12px;
            padding: 15px;
            margin-top: 20px;
        }

        .datetime-info h4 {
            color: #3b82f6;
            font-size: 1rem;
            font-weight: 600;
            margin-bottom: 10px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .datetime-info p {
            color: rgba(255, 255, 255, 0.8);
            font-size: 0.9rem;
            line-height: 1.5;
        }

        .test-preview {
            background: rgba(255, 255, 255, 0.1);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 15px;
            padding: 20px;
            margin-top: 20px;
        }

        .test-preview h4 {
            color: white;
            font-size: 1.1rem;
            font-weight: 600;
            margin-bottom: 15px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .preview-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 8px 0;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
        }

        .preview-item:last-child {
            border-bottom: none;
        }

        .preview-label {
            color: rgba(255, 255, 255, 0.7);
            font-size: 0.9rem;
        }

        .preview-value {
            color: white;
            font-weight: 500;
            font-size: 0.9rem;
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

            .datetime-grid {
                grid-template-columns: 1fr;
            }

            .form-actions {
                flex-direction: column;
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

        /* Custom datetime input styling */
        input[type="datetime-local"] {
            color-scheme: dark;
        }

        input[type="datetime-local"]::-webkit-calendar-picker-indicator {
            filter: invert(1);
            cursor: pointer;
        }
    </style>
</head>
<body>
    <div class="container">
        <!-- Header -->
        <div class="header">
            <h1><i class="fas fa-calendar-plus"></i> Create New Test</h1>
            <a href="admin_dashboard.php" class="btn btn-secondary">
                <i class="fas fa-arrow-left"></i>
                Back to Dashboard
            </a>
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

        <!-- Form -->
        <div class="form-section">
            <div class="form-header">
                <h2><i class="fas fa-clipboard-list"></i> Test Information</h2>
            </div>
            <div class="form-content">
                <form method="POST" id="testForm">
                    <div class="form-group">
                        <label for="name">Test Name *</label>
                        <input type="text" id="name" name="name" class="form-control" 
                               placeholder="Enter test name (e.g., 'Midterm Exam - Data Structures')" required
                               value="<?php echo htmlspecialchars($_POST['name'] ?? ''); ?>">
                    </div>

                    <div class="form-group">
                        <label for="description">Test Description</label>
                        <textarea id="description" name="description" class="form-control"
                                  placeholder="Provide details about the test, topics covered, instructions, etc."><?php echo htmlspecialchars($_POST['description'] ?? ''); ?></textarea>
                    </div>

                    <div class="datetime-grid">
                        <div class="form-group">
                            <label for="start_time">Start Date & Time *</label>
                            <input type="datetime-local" id="start_time" name="start_time" class="form-control" required
                                   value="<?php echo $_POST['start_time'] ?? $current_datetime; ?>">
                        </div>

                        <div class="form-group">
                            <label for="end_time">End Date & Time *</label>
                            <input type="datetime-local" id="end_time" name="end_time" class="form-control" required
                                   value="<?php echo $_POST['end_time'] ?? $future_datetime; ?>">
                        </div>
                    </div>

                    <div class="datetime-info">
                        <h4><i class="fas fa-info-circle"></i> Important Notes</h4>
                        <p><strong>• Test Duration:</strong> Students can access the test only between start and end times.</p>
                        <p><strong>• Time Zones:</strong> All times are in server timezone. Make sure to account for student locations.</p>
                        <p><strong>• Problems:</strong> After creating the test, you can add problems from the admin dashboard.</p>
                        <p><strong>• Access:</strong> Once created, the test will be visible to all students according to the schedule.</p>
                    </div>

                    <!-- Live Preview -->
                    <div class="test-preview" id="testPreview">
                        <h4><i class="fas fa-eye"></i> Test Preview</h4>
                        <div class="preview-item">
                            <span class="preview-label">Test Name:</span>
                            <span class="preview-value" id="previewName">-</span>
                        </div>
                        <div class="preview-item">
                            <span class="preview-label">Start Time:</span>
                            <span class="preview-value" id="previewStart">-</span>
                        </div>
                        <div class="preview-item">
                            <span class="preview-label">End Time:</span>
                            <span class="preview-value" id="previewEnd">-</span>
                        </div>
                        <div class="preview-item">
                            <span class="preview-label">Duration:</span>
                            <span class="preview-value" id="previewDuration">-</span>
                        </div>
                        <div class="preview-item">
                            <span class="preview-label">Status:</span>
                            <span class="preview-value" id="previewStatus">-</span>
                        </div>
                    </div>

                    <div class="form-actions">
                        <a href="admin_dashboard.php" class="btn btn-secondary">
                            <i class="fas fa-times"></i>
                            Cancel
                        </a>
                        <button type="submit" class="btn btn-success">
                            <i class="fas fa-calendar-plus"></i>
                            Create Test
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const form = document.getElementById('testForm');
            const nameInput = document.getElementById('name');
            const startInput = document.getElementById('start_time');
            const endInput = document.getElementById('end_time');

            // Update preview in real-time
            function updatePreview() {
                const name = nameInput.value || 'Untitled Test';
                const startTime = new Date(startInput.value);
                const endTime = new Date(endInput.value);

                document.getElementById('previewName').textContent = name;
                
                if (startInput.value) {
                    document.getElementById('previewStart').textContent = startTime.toLocaleString();
                } else {
                    document.getElementById('previewStart').textContent = '-';
                }

                if (endInput.value) {
                    document.getElementById('previewEnd').textContent = endTime.toLocaleString();
                } else {
                    document.getElementById('previewEnd').textContent = '-';
                }

                // Calculate duration
                if (startInput.value && endInput.value && endTime > startTime) {
                    const duration = (endTime - startTime) / 1000 / 60; // minutes
                    const hours = Math.floor(duration / 60);
                    const minutes = duration % 60;
                    document.getElementById('previewDuration').textContent = 
                        hours > 0 ? `${hours}h ${minutes}m` : `${minutes}m`;
                } else {
                    document.getElementById('previewDuration').textContent = '-';
                }

                // Determine status
                const now = new Date();
                let status = 'Draft';
                if (startInput.value && endInput.value) {
                    if (now < startTime) {
                        status = 'Upcoming';
                    } else if (now >= startTime && now <= endTime) {
                        status = 'Would be Active';
                    } else {
                        status = 'Would be Completed';
                    }
                }
                document.getElementById('previewStatus').textContent = status;
            }

            // Add event listeners for real-time preview
            nameInput.addEventListener('input', updatePreview);
            startInput.addEventListener('change', updatePreview);
            endInput.addEventListener('change', updatePreview);

            // Initial preview update
            updatePreview();

            // Form validation
            form.addEventListener('submit', function(e) {
                const name = nameInput.value.trim();
                const startTime = startInput.value;
                const endTime = endInput.value;

                if (!name) {
                    e.preventDefault();
                    alert('Please enter a test name.');
                    nameInput.focus();
                    return;
                }

                if (!startTime || !endTime) {
                    e.preventDefault();
                    alert('Please select both start and end times.');
                    return;
                }

                const start = new Date(startTime);
                const end = new Date(endTime);

                if (end <= start) {
                    e.preventDefault();
                    alert('End time must be after start time.');
                    endInput.focus();
                    return;
                }

                // Check if test duration is reasonable (at least 15 minutes)
                const duration = (end - start) / 1000 / 60;
                if (duration < 15) {
                    if (!confirm('Test duration is less than 15 minutes. Are you sure you want to continue?')) {
                        e.preventDefault();
                        return;
                    }
                }

                // Add loading state
                const submitBtn = form.querySelector('button[type="submit"]');
                const icon = submitBtn.querySelector('i');
                if (icon) {
                    icon.className = 'fas fa-spinner loading';
                }
                submitBtn.disabled = true;
            });

            // Auto-adjust end time when start time changes
            startInput.addEventListener('change', function() {
                const startTime = new Date(this.value);
                const endTime = new Date(endInput.value);

                // If end time is before or equal to start time, auto-adjust
                if (!endInput.value || endTime <= startTime) {
                    const newEndTime = new Date(startTime.getTime() + (2 * 60 * 60 * 1000)); // +2 hours
                    endInput.value = newEndTime.toISOString().slice(0, 16);
                }
                updatePreview();
            });
        });
    </script>
</body>
</html>