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
$test_id = isset($_GET['test_id']) ? (int)$_GET['test_id'] : 0;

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

// Handle problem actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    switch ($_POST['action']) {
        case 'delete_problem':
            $problem_id = (int)$_POST['problem_id'];
            try {
                // Delete test cases first (foreign key constraint)
                $pdo->prepare("DELETE FROM test_cases WHERE problem_id = ?")->execute([$problem_id]);
                
                // Delete submissions
                $pdo->prepare("DELETE FROM submissions WHERE problem_id = ?")->execute([$problem_id]);
                
                // Delete problem
                $stmt = $pdo->prepare("DELETE FROM problems WHERE id = ? AND test_id = ?");
                if ($stmt->execute([$problem_id, $test_id])) {
                    $message = "Problem deleted successfully.";
                    
                    // Log the activity (if system_logs table exists)
                    try {
                        $logStmt = $pdo->prepare("INSERT INTO system_logs (user_id, action, details, ip_address) VALUES (?, ?, ?, ?)");
                        $logStmt->execute([
                            $_SESSION['user_id'],
                            'Problem Deleted',
                            "Deleted problem ID: {$problem_id} from test: {$test['name']}",
                            $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
                        ]);
                    } catch (PDOException $e) {
                        // Ignore logging errors if table doesn't exist
                    }
                } else {
                    $error = "Failed to delete problem.";
                }
            } catch (PDOException $e) {
                $error = "Error deleting problem: " . $e->getMessage();
            }
            break;
            
        case 'update_order':
            $problem_orders = json_decode($_POST['problem_orders'], true);
            try {
                $pdo->beginTransaction();
                
                foreach ($problem_orders as $problem_id => $order) {
                    $stmt = $pdo->prepare("UPDATE problems SET display_order = ? WHERE id = ? AND test_id = ?");
                    $stmt->execute([$order, $problem_id, $test_id]);
                }
                
                $pdo->commit();
                $message = "Problem order updated successfully.";
            } catch (PDOException $e) {
                $pdo->rollback();
                $error = "Error updating problem order: " . $e->getMessage();
            }
            break;
            
        case 'bulk_delete':
            $problem_ids = json_decode($_POST['problem_ids'], true);
            if (!empty($problem_ids)) {
                try {
                    $pdo->beginTransaction();
                    
                    foreach ($problem_ids as $problem_id) {
                        // Delete test cases first
                        $pdo->prepare("DELETE FROM test_cases WHERE problem_id = ?")->execute([$problem_id]);
                        
                        // Delete submissions
                        $pdo->prepare("DELETE FROM submissions WHERE problem_id = ?")->execute([$problem_id]);
                        
                        // Delete problem
                        $pdo->prepare("DELETE FROM problems WHERE id = ? AND test_id = ?")->execute([$problem_id, $test_id]);
                    }
                    
                    $pdo->commit();
                    $message = count($problem_ids) . " problems deleted successfully.";
                } catch (PDOException $e) {
                    $pdo->rollback();
                    $error = "Error deleting problems: " . $e->getMessage();
                }
            }
            break;
    }
}

// Fetch problems for this test
$problems = [];
$stats = [];
if ($test) {
    // Add display_order column if it doesn't exist
    try {
        $pdo->exec("ALTER TABLE problems ADD COLUMN display_order INT DEFAULT 0");
    } catch (PDOException $e) {
        // Column probably already exists
    }
    
    $problemsQuery = "
        SELECT p.*,
               COUNT(tc.id) as test_case_count,
               COUNT(s.id) as submission_count,
               COUNT(CASE WHEN s.status = 'Accepted' THEN 1 END) as accepted_count,
               AVG(CASE WHEN s.score > 0 THEN s.score END) as avg_score
        FROM problems p
        LEFT JOIN test_cases tc ON p.id = tc.problem_id
        LEFT JOIN submissions s ON p.id = s.problem_id
        WHERE p.test_id = ?
        GROUP BY p.id
        ORDER BY COALESCE(p.display_order, 0) ASC, p.created_at ASC
    ";
    $problemsStmt = $pdo->prepare($problemsQuery);
    $problemsStmt->execute([$test_id]);
    $problems = $problemsStmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get test statistics
    $statsQuery = "
        SELECT 
            COUNT(DISTINCT p.id) as problem_count,
            COUNT(DISTINCT s.user_id) as participant_count,
            COUNT(s.id) as total_submissions,
            COUNT(CASE WHEN s.status = 'Accepted' THEN 1 END) as accepted_submissions,
            SUM(tc.points) as total_points
        FROM problems p
        LEFT JOIN submissions s ON p.id = s.problem_id
        LEFT JOIN test_cases tc ON p.id = tc.problem_id
        WHERE p.test_id = ?
    ";
    $statsStmt = $pdo->prepare($statsQuery);
    $statsStmt->execute([$test_id]);
    $stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

function getDifficultyBadge($difficulty) {
    $colors = [
        'Easy' => '#10b981',
        'Medium' => '#f59e0b',
        'Hard' => '#ef4444'
    ];
    
    $color = $colors[$difficulty] ?? '#6b7280';
    return "<span class='difficulty-badge' style='background-color: $color'>$difficulty</span>";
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
    <title>Test Problems - CodeHub Admin</title>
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
            max-width: 1400px;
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

        .header-info h1 {
            color: white;
            font-size: 2rem;
            font-weight: 700;
            margin-bottom: 10px;
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .test-meta {
            display: flex;
            gap: 20px;
            align-items: center;
            flex-wrap: wrap;
        }

        .test-meta span {
            color: rgba(255, 255, 255, 0.8);
            font-size: 0.9rem;
            display: flex;
            align-items: center;
            gap: 5px;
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

        .btn-small {
            padding: 6px 12px;
            font-size: 0.8rem;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }

        .stat-card {
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 20px;
            padding: 20px;
            text-align: center;
        }

        .stat-card .number {
            font-size: 1.8rem;
            font-weight: 700;
            color: white;
            margin-bottom: 5px;
        }

        .stat-card .label {
            color: rgba(255, 255, 255, 0.8);
            font-size: 0.85rem;
        }

        .problems-section {
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 20px;
            overflow: hidden;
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
            font-size: 1.3rem;
            font-weight: 600;
        }

        .problems-container {
            padding: 0;
        }

        .problem-item {
            padding: 25px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
            transition: all 0.3s ease;
            cursor: move;
            position: relative;
        }

        .problem-item:hover {
            background: rgba(255, 255, 255, 0.1);
        }

        .problem-item:last-child {
            border-bottom: none;
        }

        .problem-item.selected {
            background: rgba(79, 70, 229, 0.2);
            border: 1px solid rgba(79, 70, 229, 0.4);
        }

        .problem-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 15px;
            gap: 20px;
        }

        .problem-title {
            display: flex;
            align-items: center;
            gap: 15px;
            flex: 1;
        }

        .problem-checkbox {
            margin-right: 10px;
            transform: scale(1.2);
        }

        .drag-handle {
            color: rgba(255, 255, 255, 0.5);
            cursor: move;
            font-size: 1.2rem;
        }

        .problem-title h3 {
            color: white;
            font-size: 1.2rem;
            font-weight: 600;
            margin: 0;
        }

        .problem-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
            gap: 15px;
            margin-bottom: 15px;
        }

        .stat-item {
            display: flex;
            align-items: center;
            gap: 8px;
            color: rgba(255, 255, 255, 0.8);
            font-size: 0.9rem;
        }

        .problem-actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .difficulty-badge {
            padding: 4px 12px;
            border-radius: 12px;
            font-size: 0.75rem;
            font-weight: 600;
            color: white;
            text-transform: uppercase;
        }

        .status-badge {
            padding: 6px 12px;
            border-radius: 12px;
            font-size: 0.8rem;
            font-weight: 600;
            text-transform: uppercase;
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

        .empty-state {
            padding: 60px 20px;
            text-align: center;
            color: rgba(255, 255, 255, 0.6);
        }

        .empty-state i {
            font-size: 4rem;
            margin-bottom: 20px;
            opacity: 0.5;
        }

        .sortable-ghost {
            opacity: 0.5;
        }

        .sortable-drag {
            transform: rotate(5deg);
        }

        .bulk-actions {
            padding: 15px 25px;
            background: rgba(79, 70, 229, 0.2);
            border-bottom: 1px solid rgba(255, 255, 255, 0.2);
            display: none;
            align-items: center;
            gap: 15px;
        }

        .bulk-actions.show {
            display: flex;
        }

        .search-container {
            padding: 25px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.2);
        }

        .search-input {
            width: 100%;
            padding: 12px 20px;
            border: 1px solid rgba(255, 255, 255, 0.3);
            border-radius: 10px;
            background: rgba(255, 255, 255, 0.1);
            color: white;
            font-size: 16px;
        }

        .search-input::placeholder {
            color: rgba(255, 255, 255, 0.6);
        }

        @media (max-width: 768px) {
            .header {
                text-align: center;
                gap: 20px;
            }

            .problem-header {
                flex-direction: column;
                gap: 15px;
            }

            .problem-actions {
                width: 100%;
                justify-content: center;
            }

            .problem-stats {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <?php if ($test): ?>
            <div class="header">
                <div class="header-info">
                    <h1><i class="fas fa-list"></i> <?php echo htmlspecialchars($test['name']); ?> - Problems</h1>
                    <div class="test-meta">
                        <?php $testStatus = getTestStatus($test); ?>
                        <span class="status-badge <?php echo $testStatus['class']; ?>">
                            <?php echo $testStatus['text']; ?>
                        </span>
                        <span><i class="fas fa-calendar"></i> <?php echo date('M j, Y', strtotime($test['start_time'])); ?></span>
                        <span><i class="fas fa-clock"></i> <?php echo date('g:i A', strtotime($test['start_time'])); ?> - <?php echo date('g:i A', strtotime($test['end_time'])); ?></span>
                    </div>
                </div>
                <div style="display: flex; gap: 15px; flex-wrap: wrap;">
                    <a href="add_problem.php?test_id=<?php echo $test_id; ?>" class="btn btn-success">
                        <i class="fas fa-plus"></i>
                        Add Problem
                    </a>
                    <a href="test_results.php?test_id=<?php echo $test_id; ?>" class="btn btn-primary">
                        <i class="fas fa-chart-bar"></i>
                        View Results
                    </a>
                    <a href="edit_test.php?id=<?php echo $test_id; ?>" class="btn btn-secondary">
                        <i class="fas fa-edit"></i>
                        Edit Test
                    </a>
                    <a href="admin_dashboard.php" class="btn btn-secondary">
                        <i class="fas fa-arrow-left"></i>
                        Dashboard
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

            <!-- Statistics -->
            <div class="stats-grid">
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
                    <div class="label">Submissions</div>
                </div>
                <div class="stat-card">
                    <div class="number"><?php echo $stats['accepted_submissions'] ?: 0; ?></div>
                    <div class="label">Accepted</div>
                </div>
                <div class="stat-card">
                    <div class="number"><?php echo $stats['total_points'] ?: 0; ?></div>
                    <div class="label">Total Points</div>
                </div>
            </div>

            <!-- Problems -->
            <div class="problems-section">
                <div class="section-header">
                    <h2>Problems (<?php echo count($problems); ?>)</h2>
                    <div style="display: flex; gap: 10px;">
                        <button id="saveOrder" class="btn btn-primary btn-small" style="display: none;">
                            <i class="fas fa-save"></i>
                            Save Order
                        </button>
                        <a href="add_problem.php?test_id=<?php echo $test_id; ?>" class="btn btn-success btn-small">
                            <i class="fas fa-plus"></i>
                            Add Problem
                        </a>
                    </div>
                </div>

                <!-- Search -->
                <?php if (!empty($problems)): ?>
                <div class="search-container">
                    <input type="text" id="searchProblems" class="search-input" placeholder="Search problems by title, difficulty, or tags...">
                </div>
                <?php endif; ?>

                <!-- Bulk Actions -->
                <div class="bulk-actions" id="bulkActions">
                    <span id="selectedCount">0 problems selected</span>
                    <button onclick="bulkDelete()" class="btn btn-danger btn-small">
                        <i class="fas fa-trash"></i>
                        Delete Selected
                    </button>
                    <button onclick="clearSelection()" class="btn btn-secondary btn-small">
                        Clear Selection
                    </button>
                </div>
                
                <div class="problems-container">
                    <?php if (!empty($problems)): ?>
                        <div id="problemsList">
                            <?php foreach ($problems as $index => $problem): ?>
                                <div class="problem-item" data-problem-id="<?php echo $problem['id']; ?>">
                                    <div class="problem-header">
                                        <div class="problem-title">
                                            <input type="checkbox" class="problem-checkbox" value="<?php echo $problem['id']; ?>" onchange="toggleSelection(this)">
                                            <i class="fas fa-grip-vertical drag-handle"></i>
                                            <h3>#<?php echo $index + 1; ?>. <?php echo htmlspecialchars($problem['title']); ?></h3>
                                            <?php echo getDifficultyBadge($problem['difficulty']); ?>
                                        </div>
                                        <div class="problem-actions">
                                            <a href="edit_problem.php?id=<?php echo $problem['id']; ?>" class="btn btn-secondary btn-small">
                                                <i class="fas fa-edit"></i>
                                                Edit
                                            </a>
                                            <a href="view_problem.php?id=<?php echo $problem['id']; ?>" class="btn btn-primary btn-small">
                                                <i class="fas fa-eye"></i>
                                                View
                                            </a>
                                            <a href="problem_submissions.php?problem_id=<?php echo $problem['id']; ?>" class="btn btn-success btn-small">
                                                <i class="fas fa-list"></i>
                                                Submissions
                                            </a>
                                            <button onclick="deleteProblem(<?php echo $problem['id']; ?>)" class="btn btn-danger btn-small">
                                                <i class="fas fa-trash"></i>
                                                Delete
                                            </button>
                                        </div>
                                    </div>
                                    
                                    <div class="problem-stats">
                                        <div class="stat-item">
                                            <i class="fas fa-vial"></i>
                                            <span><?php echo $problem['test_case_count']; ?> Test Cases</span>
                                        </div>
                                        <div class="stat-item">
                                            <i class="fas fa-paper-plane"></i>
                                            <span><?php echo $problem['submission_count']; ?> Submissions</span>
                                        </div>
                                        <div class="stat-item">
                                            <i class="fas fa-check-circle"></i>
                                            <span><?php echo $problem['accepted_count']; ?> Accepted</span>
                                        </div>
                                        <div class="stat-item">
                                            <i class="fas fa-percentage"></i>
                                            <span><?php echo $problem['avg_score'] ? round($problem['avg_score'], 1) : 0; ?>% Avg Score</span>
                                        </div>
                                        <div class="stat-item">
                                            <i class="fas fa-calendar"></i>
                                            <span><?php echo date('M j, Y', strtotime($problem['created_at'])); ?></span>
                                        </div>
                                        <?php if ($problem['tags']): ?>
                                            <div class="stat-item">
                                                <i class="fas fa-tags"></i>
                                                <span><?php echo htmlspecialchars($problem['tags']); ?></span>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="empty-state">
                            <i class="fas fa-code"></i>
                            <h3>No Problems Yet</h3>
                            <p>Add problems to this test to get started.</p>
                            <a href="add_problem.php?test_id=<?php echo $test_id; ?>" class="btn btn-success" style="margin-top: 20px;">
                                <i class="fas fa-plus"></i>
                                Add Your First Problem
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

        <?php else: ?>
            <div class="problems-section">
                <div class="empty-state">
                    <i class="fas fa-exclamation-triangle"></i>
                    <h3>Test Not Found</h3>
                    <p>The requested test could not be found.</p>
                    <a href="admin_dashboard.php" class="btn btn-primary" style="margin-top: 20px;">
                        <i class="fas fa-arrow-left"></i>
                        Back to Dashboard
                    </a>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- Hidden forms -->
    <form id="deleteForm" method="POST" style="display: none;">
        <input type="hidden" name="action" value="delete_problem">
        <input type="hidden" name="problem_id" id="deleteProblemId">
    </form>

    <form id="orderForm" method="POST" style="display: none;">
        <input type="hidden" name="action" value="update_order">
        <input type="hidden" name="problem_orders" id="problemOrders">
    </form>

    <form id="bulkDeleteForm" method="POST" style="display: none;">
        <input type="hidden" name="action" value="bulk_delete">
        <input type="hidden" name="problem_ids" id="bulkProblemIds">
    </form>

    <script src="https://cdnjs.cloudflare.com/ajax/libs/Sortable/1.15.0/Sortable.min.js"></script>
    <script>
        let selectedProblems = new Set();
        
        // Initialize sortable
        let sortable = null;
        const problemsList = document.getElementById('problemsList');
        
        if (problemsList) {
            sortable = Sortable.create(problemsList, {
                handle: '.drag-handle',
                ghostClass: 'sortable-ghost',
                dragClass: 'sortable-drag',
                onEnd: function() {
                    document.getElementById('saveOrder').style.display = 'inline-flex';
                    updateProblemNumbers();
                }
            });
        }

        // Update problem numbers after sorting
        function updateProblemNumbers() {
            const problemItems = document.querySelectorAll('.problem-item:not([style*="display: none"])');
            problemItems.forEach((item, index) => {
                const title = item.querySelector('h3');
                const titleText = title.textContent.replace(/^#\d+\./, `#${index + 1}.`);
                title.textContent = titleText;
            });
        }

        // Save problem order
        document.getElementById('saveOrder')?.addEventListener('click', function() {
            const problemItems = document.querySelectorAll('.problem-item');
            const orders = {};
            
            problemItems.forEach((item, index) => {
                const problemId = item.getAttribute('data-problem-id');
                orders[problemId] = index + 1;
            });
            
            document.getElementById('problemOrders').value = JSON.stringify(orders);
            document.getElementById('orderForm').submit();
        });

        // Delete single problem
        function deleteProblem(problemId) {
            if (confirm('Are you sure you want to delete this problem? This will also delete all associated test cases and submissions.')) {
                document.getElementById('deleteProblemId').value = problemId;
                document.getElementById('deleteForm').submit();
            }
        }

        // Selection functions
        function toggleSelection(checkbox) {
            const problemId = checkbox.value;
            const problemItem = checkbox.closest('.problem-item');
            
            if (checkbox.checked) {
                selectedProblems.add(problemId);
                problemItem.classList.add('selected');
            } else {
                selectedProblems.delete(problemId);
                problemItem.classList.remove('selected');
            }
            
            updateBulkActions();
        }

        function updateBulkActions() {
            const bulkActions = document.getElementById('bulkActions');
            const selectedCount = document.getElementById('selectedCount');
            
            if (selectedProblems.size > 0) {
                bulkActions.classList.add('show');
                selectedCount.textContent = `${selectedProblems.size} problem${selectedProblems.size > 1 ? 's' : ''} selected`;
            } else {
                bulkActions.classList.remove('show');
            }
        }

        function clearSelection() {
            selectedProblems.clear();
            document.querySelectorAll('.problem-checkbox').forEach(checkbox => {
                checkbox.checked = false;
            });
            document.querySelectorAll('.problem-item').forEach(item => {
                item.classList.remove('selected');
            });
            updateBulkActions();
        }

        function bulkDelete() {
            if (selectedProblems.size === 0) return;
            
            if (confirm(`Are you sure you want to delete ${selectedProblems.size} problem${selectedProblems.size > 1 ? 's' : ''}? This will also delete all associated test cases and submissions.`)) {
                document.getElementById('bulkProblemIds').value = JSON.stringify([...selectedProblems]);
                document.getElementById('bulkDeleteForm').submit();
            }
        }

        // Search functionality
        document.getElementById('searchProblems')?.addEventListener('keyup', function() {
            const searchTerm = this.value.toLowerCase();
            const problemItems = document.querySelectorAll('.problem-item');
            let visibleCount = 0;
            
            problemItems.forEach(item => {
                const title = item.querySelector('h3').textContent.toLowerCase();
                const difficultyBadge = item.querySelector('.difficulty-badge');
                const difficulty = difficultyBadge ? difficultyBadge.textContent.toLowerCase() : '';
                const tagsElement = item.querySelector('.stat-item:last-child span');
                const tags = tagsElement && tagsElement.textContent.includes('tags') ? 
                           tagsElement.textContent.toLowerCase() : '';
                
                if (title.includes(searchTerm) || difficulty.includes(searchTerm) || tags.includes(searchTerm)) {
                    item.style.display = '';
                    visibleCount++;
                } else {
                    item.style.display = 'none';
                }
            });
            
            // Update problem numbers for visible items
            updateProblemNumbers();
            
            // Update section header count
            const sectionHeader = document.querySelector('.section-header h2');
            sectionHeader.textContent = `Problems (${visibleCount})`;
        });

        // Keyboard shortcuts
        document.addEventListener('keydown', function(e) {
            // Ctrl/Cmd + N for new problem
            if ((e.ctrlKey || e.metaKey) && e.key === 'n') {
                e.preventDefault();
                window.location.href = 'add_problem.php?test_id=<?php echo $test_id; ?>';
            }
            
            // Ctrl/Cmd + S to save order (if visible)
            if ((e.ctrlKey || e.metaKey) && e.key === 's') {
                const saveButton = document.getElementById('saveOrder');
                if (saveButton && saveButton.style.display !== 'none') {
                    e.preventDefault();
                    saveButton.click();
                }
            }
            
            // Ctrl/Cmd + A to select all visible problems
            if ((e.ctrlKey || e.metaKey) && e.key === 'a') {
                const visibleCheckboxes = document.querySelectorAll('.problem-item:not([style*="display: none"]) .problem-checkbox');
                if (visibleCheckboxes.length > 0) {
                    e.preventDefault();
                    visibleCheckboxes.forEach(checkbox => {
                        if (!checkbox.checked) {
                            checkbox.checked = true;
                            toggleSelection(checkbox);
                        }
                    });
                }
            }
            
            // Escape to clear selection
            if (e.key === 'Escape') {
                clearSelection();
                document.getElementById('searchProblems')?.blur();
            }
            
            // Delete key to bulk delete selected
            if (e.key === 'Delete' && selectedProblems.size > 0) {
                e.preventDefault();
                bulkDelete();
            }
        });

        // Auto-save order after 5 seconds of inactivity
        let orderTimer;
        if (sortable) {
            sortable.option('onEnd', function() {
                document.getElementById('saveOrder').style.display = 'inline-flex';
                updateProblemNumbers();
                
                clearTimeout(orderTimer);
                orderTimer = setTimeout(() => {
                    const saveButton = document.getElementById('saveOrder');
                    if (saveButton && saveButton.style.display !== 'none') {
                        saveButton.click();
                    }
                }, 5000);
            });
        }

        // Add tooltips to drag handles
        document.querySelectorAll('.drag-handle').forEach(handle => {
            handle.title = 'Drag to reorder problems';
        });

        // Enhanced problem statistics with click handlers
        document.querySelectorAll('.stat-item').forEach(statItem => {
            const text = statItem.textContent.toLowerCase();
            if (text.includes('submissions') && !text.includes('0 submissions')) {
                statItem.style.cursor = 'pointer';
                statItem.title = 'Click to view submissions';
                statItem.addEventListener('click', function() {
                    const problemId = this.closest('.problem-item').getAttribute('data-problem-id');
                    window.location.href = `problem_submissions.php?problem_id=${problemId}`;
                });
            }
        });

        // Real-time updates for active tests
        <?php if (isset($testStatus) && $testStatus['status'] === 'active'): ?>
        setInterval(() => {
            if (document.visibilityState === 'visible') {
                // Refresh submission counts
                fetch(`get_problem_stats.php?test_id=<?php echo $test_id; ?>`)
                    .then(response => response.json())
                    .then(data => {
                        data.forEach(problem => {
                            const problemElement = document.querySelector(`[data-problem-id="${problem.id}"]`);
                            if (problemElement) {
                                const submissionStat = problemElement.querySelector('.stat-item:nth-child(2) span');
                                const acceptedStat = problemElement.querySelector('.stat-item:nth-child(3) span');
                                const avgScoreStat = problemElement.querySelector('.stat-item:nth-child(4) span');
                                
                                if (submissionStat) submissionStat.textContent = `${problem.submission_count} Submissions`;
                                if (acceptedStat) acceptedStat.textContent = `${problem.accepted_count} Accepted`;
                                if (avgScoreStat) avgScoreStat.textContent = `${Math.round(problem.avg_score || 0)}% Avg Score`;
                            }
                        });
                    })
                    .catch(error => console.error('Error fetching stats:', error));
            }
        }, 10000); // Update every 10 seconds during active test
        <?php endif; ?>

        // Context menu for problems
        document.addEventListener('contextmenu', function(e) {
            const problemItem = e.target.closest('.problem-item');
            if (problemItem) {
                e.preventDefault();
                const problemId = problemItem.getAttribute('data-problem-id');
                showContextMenu(e.pageX, e.pageY, problemId);
            }
        });

        function showContextMenu(x, y, problemId) {
            // Remove existing context menu
            const existingMenu = document.getElementById('contextMenu');
            if (existingMenu) {
                existingMenu.remove();
            }

            // Create context menu
            const contextMenu = document.createElement('div');
            contextMenu.id = 'contextMenu';
            contextMenu.style.cssText = `
                position: absolute;
                top: ${y}px;
                left: ${x}px;
                background: rgba(255, 255, 255, 0.95);
                border: 1px solid rgba(0, 0, 0, 0.2);
                border-radius: 8px;
                padding: 8px 0;
                box-shadow: 0 4px 12px rgba(0, 0, 0, 0.3);
                z-index: 1000;
                min-width: 150px;
            `;

            const menuItems = [
                { text: 'Edit Problem', icon: 'fas fa-edit', action: () => window.location.href = `edit_problem.php?id=${problemId}` },
                { text: 'View Problem', icon: 'fas fa-eye', action: () => window.location.href = `view_problem.php?id=${problemId}` },
                { text: 'View Submissions', icon: 'fas fa-list', action: () => window.location.href = `problem_submissions.php?problem_id=${problemId}` },
                { text: 'Duplicate Problem', icon: 'fas fa-copy', action: () => duplicateProblem(problemId) },
                { text: 'Delete Problem', icon: 'fas fa-trash', action: () => deleteProblem(problemId), class: 'danger' }
            ];

            menuItems.forEach(item => {
                const menuItem = document.createElement('div');
                menuItem.style.cssText = `
                    padding: 8px 16px;
                    cursor: pointer;
                    display: flex;
                    align-items: center;
                    gap: 8px;
                    color: ${item.class === 'danger' ? '#ef4444' : '#333'};
                    font-size: 14px;
                `;
                menuItem.innerHTML = `<i class="${item.icon}"></i> ${item.text}`;
                menuItem.addEventListener('click', item.action);
                menuItem.addEventListener('mouseover', () => menuItem.style.backgroundColor = 'rgba(0,0,0,0.1)');
                menuItem.addEventListener('mouseout', () => menuItem.style.backgroundColor = 'transparent');
                contextMenu.appendChild(menuItem);
            });

            document.body.appendChild(contextMenu);

            // Close context menu on click elsewhere
            setTimeout(() => {
                document.addEventListener('click', function closeMenu() {
                    contextMenu.remove();
                    document.removeEventListener('click', closeMenu);
                });
            }, 100);
        }

        function duplicateProblem(problemId) {
            if (confirm('Create a duplicate of this problem?')) {
                window.location.href = `add_problem.php?test_id=<?php echo $test_id; ?>&duplicate_from=${problemId}`;
            }
        }

        // Progress indicators for test cases and submissions
        document.querySelectorAll('.stat-item').forEach(item => {
            const text = item.textContent;
            if (text.includes('Test Cases') || text.includes('Submissions')) {
                const number = parseInt(text.match(/\d+/)?.[0] || '0');
                if (number > 0) {
                    item.style.fontWeight = '600';
                    item.style.color = 'rgba(255, 255, 255, 1)';
                }
            }
        });

        // Export functionality
        function exportProblems() {
            const testId = <?php echo $test_id; ?>;
            window.open(`export_problems.php?test_id=${testId}`, '_blank');
        }

        // Add export button to header if problems exist
        <?php if (!empty($problems)): ?>
        const headerActions = document.querySelector('.header > div:last-child');
        const exportBtn = document.createElement('a');
        exportBtn.className = 'btn btn-secondary';
        exportBtn.innerHTML = '<i class="fas fa-download"></i> Export Problems';
        exportBtn.onclick = exportProblems;
        headerActions.insertBefore(exportBtn, headerActions.lastElementChild);
        <?php endif; ?>

        // Initialize tooltips and animations
        document.addEventListener('DOMContentLoaded', function() {
            // Add loading animation to stat cards
            document.querySelectorAll('.stat-card').forEach((card, index) => {
                card.style.animationDelay = `${index * 0.1}s`;
                card.style.animation = 'fadeInUp 0.5s ease forwards';
            });

            // Add stagger animation to problem items
            document.querySelectorAll('.problem-item').forEach((item, index) => {
                item.style.animationDelay = `${index * 0.05}s`;
                item.style.animation = 'fadeInUp 0.3s ease forwards';
            });
        });

        // Add CSS animations
        const style = document.createElement('style');
        style.textContent = `
            @keyframes fadeInUp {
                from {
                    opacity: 0;
                    transform: translateY(20px);
                }
                to {
                    opacity: 1;
                    transform: translateY(0);
                }
            }
            
            .problem-item {
                opacity: 0;
            }
            
            .stat-card {
                opacity: 0;
            }
        `;
        document.head.appendChild(style);

        // Performance optimization: Lazy load problem statistics
        const observer = new IntersectionObserver((entries) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    const problemItem = entry.target;
                    const problemId = problemItem.getAttribute('data-problem-id');
                    
                    // Load detailed statistics only when problem comes into view
                    loadProblemDetails(problemId, problemItem);
                    observer.unobserve(problemItem);
                }
            });
        });

        document.querySelectorAll('.problem-item').forEach(item => {
            observer.observe(item);
        });

        function loadProblemDetails(problemId, element) {
            // This could fetch additional details like difficulty distribution, 
            // recent submissions, etc. For now, just add a loaded class
            element.classList.add('details-loaded');
        }

        // Add print stylesheet
        const printStyle = document.createElement('style');
        printStyle.media = 'print';
        printStyle.textContent = `
            @media print {
                body { background: white !important; }
                .header, .btn { display: none !important; }
                .problem-item { break-inside: avoid; }
                .stat-card { border: 1px solid #ccc; }
            }
        `;
        document.head.appendChild(printStyle);
    </script>
</body>
</html>