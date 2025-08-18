<?php
session_start();

// Check if user is logged in and is an admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}

// Get problem ID
$problem_id = $_GET['id'] ?? null;
if (!$problem_id) {
    header('Location: admin_dashboard.php');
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

// Fetch problem details
$problemQuery = "SELECT * FROM problems WHERE id = ?";
$problemStmt = $pdo->prepare($problemQuery);
$problemStmt->execute([$problem_id]);
$problem = $problemStmt->fetch(PDO::FETCH_ASSOC);

if (!$problem) {
    header('Location: admin_dashboard.php');
    exit();
}

// Fetch existing test cases
$testCasesQuery = "SELECT * FROM test_cases WHERE problem_id = ? ORDER BY id";
$testCasesStmt = $pdo->prepare($testCasesQuery);
$testCasesStmt->execute([$problem_id]);
$existingTestCases = $testCasesStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch all tests for the dropdown
$testsQuery = "SELECT id, name FROM tests ORDER BY name";
$testsStmt = $pdo->prepare($testsQuery);
$testsStmt->execute();
$tests = $testsStmt->fetchAll(PDO::FETCH_ASSOC);

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $title = trim($_POST['title']);
        $description = trim($_POST['description']);
        $constraints = trim($_POST['constraints']);
        $sample_input = trim($_POST['sample_input']);
        $sample_output = trim($_POST['sample_output']);
        $difficulty = $_POST['difficulty'];
        $tags = trim($_POST['tags']);
        $test_id = !empty($_POST['test_id']) ? $_POST['test_id'] : null;
        
        // Validation
        if (empty($title) || empty($description)) {
            throw new Exception("Title and description are required.");
        }
        
        // Start transaction
        $pdo->beginTransaction();
        
        // Update problem
        $updateProblemQuery = "
            UPDATE problems 
            SET test_id = ?, title = ?, description = ?, constraints = ?, 
                sample_input = ?, sample_output = ?, difficulty = ?, tags = ?
            WHERE id = ?
        ";
        $updateProblemStmt = $pdo->prepare($updateProblemQuery);
        $updateProblemStmt->execute([
            $test_id, $title, $description, $constraints, 
            $sample_input, $sample_output, $difficulty, $tags, $problem_id
        ]);
        
        // Delete existing test cases
        $deleteTestCasesQuery = "DELETE FROM test_cases WHERE problem_id = ?";
        $deleteTestCasesStmt = $pdo->prepare($deleteTestCasesQuery);
        $deleteTestCasesStmt->execute([$problem_id]);
        
        // Insert new test cases
        if (!empty($_POST['test_cases'])) {
            $insertTestCaseQuery = "INSERT INTO test_cases (problem_id, input_data, expected_output, points) VALUES (?, ?, ?, ?)";
            $insertTestCaseStmt = $pdo->prepare($insertTestCaseQuery);
            
            foreach ($_POST['test_cases'] as $test_case) {
                if (!empty($test_case['input']) && !empty($test_case['output'])) {
                    $points = !empty($test_case['points']) ? intval($test_case['points']) : 1;
                    $insertTestCaseStmt->execute([
                        $problem_id,
                        trim($test_case['input']),
                        trim($test_case['output']),
                        $points
                    ]);
                }
            }
        }
        
        $pdo->commit();
        $success_message = "Problem updated successfully!";
        
        // Refresh problem data
        $problemStmt->execute([$problem_id]);
        $problem = $problemStmt->fetch(PDO::FETCH_ASSOC);
        
        $testCasesStmt->execute([$problem_id]);
        $existingTestCases = $testCasesStmt->fetchAll(PDO::FETCH_ASSOC);
        
    } catch (Exception $e) {
        $pdo->rollBack();
        $error_message = $e->getMessage();
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Problem - CodeHub</title>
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
            max-width: 1000px;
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

        .header-actions {
            display: flex;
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

        .problem-info {
            background: rgba(255, 255, 255, 0.1);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 15px;
            padding: 20px;
            margin-bottom: 20px;
        }

        .problem-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 15px;
            color: rgba(255, 255, 255, 0.8);
            font-size: 0.9rem;
        }

        .stat-item {
            display: flex;
            align-items: center;
            gap: 8px;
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

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 25px;
            margin-bottom: 25px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
        }

        .form-group.full-width {
            grid-column: 1 / -1;
        }

        .form-group label {
            color: white;
            font-weight: 600;
            margin-bottom: 8px;
            font-size: 0.95rem;
        }

        .form-control {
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

        select.form-control {
            cursor: pointer;
        }

        select.form-control option {
            background: #1f2937;
            color: white;
        }

        .test-cases-section {
            margin-top: 30px;
            padding-top: 30px;
            border-top: 1px solid rgba(255, 255, 255, 0.2);
        }

        .test-cases-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }

        .test-cases-header h3 {
            color: white;
            font-size: 1.3rem;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .test-case-item {
            background: rgba(255, 255, 255, 0.1);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 15px;
            padding: 20px;
            margin-bottom: 20px;
            position: relative;
        }

        .test-case-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
        }

        .test-case-number {
            color: white;
            font-weight: 600;
            font-size: 1.1rem;
        }

        .remove-test-case {
            background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);
            color: white;
            border: none;
            border-radius: 8px;
            padding: 6px 12px;
            font-size: 12px;
            cursor: pointer;
            transition: all 0.3s ease;
        }

        .remove-test-case:hover {
            transform: scale(1.05);
        }

        .test-case-grid {
            display: grid;
            grid-template-columns: 1fr 1fr 150px;
            gap: 15px;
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

            .form-grid {
                grid-template-columns: 1fr;
            }

            .test-case-grid {
                grid-template-columns: 1fr;
            }

            .form-actions {
                flex-direction: column;
            }

            .header-actions {
                width: 100%;
                justify-content: center;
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
            <h1><i class="fas fa-edit"></i> Edit Problem</h1>
            <div class="header-actions">
                <a href="view_problem.php?id=<?php echo $problem_id; ?>" class="btn btn-secondary">
                    <i class="fas fa-eye"></i>
                    View Problem
                </a>
                <a href="admin_dashboard.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i>
                    Dashboard
                </a>
            </div>
        </div>

        <!-- Problem Info -->
        <div class="problem-info">
            <div class="problem-stats">
                <div class="stat-item">
                    <i class="fas fa-hashtag"></i>
                    <span>Problem ID: <?php echo $problem['id']; ?></span>
                </div>
                <div class="stat-item">
                    <i class="fas fa-calendar"></i>
                    <span>Created: <?php echo date('M j, Y', strtotime($problem['created_at'])); ?></span>
                </div>
                <div class="stat-item">
                    <i class="fas fa-vial"></i>
                    <span><?php echo count($existingTestCases); ?> Test Cases</span>
                </div>
                <?php
                // Get submission stats
                $statsQuery = "SELECT COUNT(*) as total, COUNT(CASE WHEN status = 'Accepted' THEN 1 END) as accepted FROM submissions WHERE problem_id = ?";
                $statsStmt = $pdo->prepare($statsQuery);
                $statsStmt->execute([$problem_id]);
                $stats = $statsStmt->fetch(PDO::FETCH_ASSOC);
                ?>
                <div class="stat-item">
                    <i class="fas fa-paper-plane"></i>
                    <span><?php echo $stats['total']; ?> Submissions</span>
                </div>
                <div class="stat-item">
                    <i class="fas fa-check-circle"></i>
                    <span><?php echo $stats['accepted']; ?> Accepted</span>
                </div>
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

        <!-- Form -->
        <div class="form-section">
            <div class="form-header">
                <h2><i class="fas fa-code"></i> Problem Details</h2>
            </div>
            <div class="form-content">
                <form method="POST" id="problemForm">
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="title">Problem Title *</label>
                            <input type="text" id="title" name="title" class="form-control" 
                                   placeholder="Enter problem title" required
                                   value="<?php echo htmlspecialchars($problem['title']); ?>">
                        </div>

                        <div class="form-group">
                            <label for="test_id">Assign to Test</label>
                            <select id="test_id" name="test_id" class="form-control">
                                <option value="">-- No Test (Practice Problem) --</option>
                                <?php foreach ($tests as $test): ?>
                                    <option value="<?php echo $test['id']; ?>" 
                                            <?php echo ($problem['test_id'] == $test['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($test['name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="difficulty">Difficulty Level</label>
                            <select id="difficulty" name="difficulty" class="form-control">
                                <option value="Easy" <?php echo ($problem['difficulty'] === 'Easy') ? 'selected' : ''; ?>>Easy</option>
                                <option value="Medium" <?php echo ($problem['difficulty'] === 'Medium') ? 'selected' : ''; ?>>Medium</option>
                                <option value="Hard" <?php echo ($problem['difficulty'] === 'Hard') ? 'selected' : ''; ?>>Hard</option>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="tags">Tags (comma separated)</label>
                            <input type="text" id="tags" name="tags" class="form-control" 
                                   placeholder="e.g., arrays, sorting, dynamic programming"
                                   value="<?php echo htmlspecialchars($problem['tags'] ?? ''); ?>">
                        </div>

                        <div class="form-group full-width">
                            <label for="description">Problem Description *</label>
                            <textarea id="description" name="description" class="form-control" required
                                      placeholder="Describe the problem in detail..."><?php echo htmlspecialchars($problem['description']); ?></textarea>
                        </div>

                        <div class="form-group full-width">
                            <label for="constraints">Constraints</label>
                            <textarea id="constraints" name="constraints" class="form-control"
                                      placeholder="e.g., 1 ≤ n ≤ 10^5, Time Limit: 2 seconds"><?php echo htmlspecialchars($problem['constraints'] ?? ''); ?></textarea>
                        </div>

                        <div class="form-group">
                            <label for="sample_input">Sample Input</label>
                            <textarea id="sample_input" name="sample_input" class="form-control"
                                      placeholder="Provide sample input"><?php echo htmlspecialchars($problem['sample_input'] ?? ''); ?></textarea>
                        </div>

                        <div class="form-group">
                            <label for="sample_output">Sample Output</label>
                            <textarea id="sample_output" name="sample_output" class="form-control"
                                      placeholder="Expected output for sample input"><?php echo htmlspecialchars($problem['sample_output'] ?? ''); ?></textarea>
                        </div>
                    </div>

                    <!-- Test Cases Section -->
                    <div class="test-cases-section">
                        <div class="test-cases-header">
                            <h3><i class="fas fa-vial"></i> Hidden Test Cases</h3>
                            <button type="button" class="btn btn-success" onclick="addTestCase()">
                                <i class="fas fa-plus"></i>
                                Add Test Case
                            </button>
                        </div>
                        
                        <div id="testCasesContainer">
                            <!-- Existing test cases will be loaded here -->
                        </div>
                    </div>

                    <div class="form-actions">
                        <button type="button" onclick="confirmDelete()" class="btn btn-danger">
                            <i class="fas fa-trash"></i>
                            Delete Problem
                        </button>
                        <a href="admin_dashboard.php" class="btn btn-secondary">
                            <i class="fas fa-times"></i>
                            Cancel
                        </a>
                        <button type="submit" class="btn btn-success">
                            <i class="fas fa-save"></i>
                            Update Problem
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Delete confirmation form -->
    <form id="deleteForm" method="POST" action="delete_problem.php" style="display: none;">
        <input type="hidden" name="problem_id" value="<?php echo $problem_id; ?>">
    </form>

    <script>
        let testCaseCounter = 0;
        const existingTestCases = <?php echo json_encode($existingTestCases); ?>;

        function addTestCase(inputData = '', outputData = '', points = 1) {
            testCaseCounter++;
            const container = document.getElementById('testCasesContainer');
            
            const testCaseHtml = `
                <div class="test-case-item" id="testCase${testCaseCounter}">
                    <div class="test-case-header">
                        <span class="test-case-number">Test Case ${testCaseCounter}</span>
                        <button type="button" class="remove-test-case" onclick="removeTestCase(${testCaseCounter})">
                            <i class="fas fa-trash"></i> Remove
                        </button>
                    </div>
                    <div class="test-case-grid">
                        <div class="form-group">
                            <label>Input Data</label>
                            <textarea name="test_cases[${testCaseCounter}][input]" class="form-control" 
                                      placeholder="Test case input" required>${inputData}</textarea>
                        </div>
                        <div class="form-group">
                            <label>Expected Output</label>
                            <textarea name="test_cases[${testCaseCounter}][output]" class="form-control" 
                                      placeholder="Expected output" required>${outputData}</textarea>
                        </div>
                        <div class="form-group">
                            <label>Points</label>
                            <input type="number" name="test_cases[${testCaseCounter}][points]" 
                                   class="form-control" value="${points}" min="1" max="100">
                        </div>
                    </div>
                </div>
            `;
            
            container.insertAdjacentHTML('beforeend', testCaseHtml);
        }

        function removeTestCase(id) {
            const element = document.getElementById(`testCase${id}`);
            if (element) {
                element.remove();
            }
        }

        function confirmDelete() {
            if (confirm('Are you sure you want to delete this problem?\n\nThis will also delete all test cases and submissions for this problem.\n\nThis action cannot be undone.')) {
                document.getElementById('deleteForm').submit();
            }
        }

        // Load existing test cases
        document.addEventListener('DOMContentLoaded', function() {
            // Add existing test cases
            existingTestCases.forEach(testCase => {
                addTestCase(testCase.input_data, testCase.expected_output, testCase.points);
            });

            // If no test cases exist, add one empty case
            if (existingTestCases.length === 0) {
                addTestCase();
            }
            
            // Form validation
            const form = document.getElementById('problemForm');
            form.addEventListener('submit', function(e) {
                const title = document.getElementById('title').value.trim();
                const description = document.getElementById('description').value.trim();
                
                if (!title || !description) {
                    e.preventDefault();
                    alert('Please fill in all required fields (Title and Description).');
                    return;
                }
                
                // Add loading state
                const submitBtn = form.querySelector('button[type="submit"]');
                const icon = submitBtn.querySelector('i');
                if (icon) {
                    icon.className = 'fas fa-spinner loading';
                }
                submitBtn.disabled = true;
            });
        });
    </script>
</body>
</html>