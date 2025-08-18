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

// Handle result actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    switch ($_POST['action']) {
        case 'recalculate_scores':
            try {
                $pdo->beginTransaction();
                
                // Recalculate scores for all submissions
                $recalcQuery = "
                    UPDATE submissions s
                    SET score = (
                        SELECT COALESCE(
                            (COUNT(CASE WHEN s2.status = 'Accepted' THEN 1 END) * 100.0 / 
                             NULLIF(COUNT(tc.id), 0)), 
                            0
                        )
                        FROM submissions s2
                        INNER JOIN test_cases tc ON s2.problem_id = tc.problem_id
                        WHERE s2.id = s.id AND s2.status = 'Accepted'
                        GROUP BY s2.id
                    )
                    WHERE s.problem_id IN (
                        SELECT id FROM problems WHERE test_id = ?
                    )
                ";
                $pdo->prepare($recalcQuery)->execute([$test_id]);
                
                $pdo->commit();
                $message = "Scores recalculated successfully.";
            } catch (PDOException $e) {
                $pdo->rollback();
                $error = "Error recalculating scores: " . $e->getMessage();
            }
            break;
            
        case 'export_results':
            $format = $_POST['export_format'] ?? 'csv';
            exportResults($pdo, $test_id, $format);
            break;
    }
}

// Get leaderboard data
$leaderboard = [];
if ($test) {
    $leaderboardQuery = "
        SELECT 
            u.id,
            u.name,
            u.roll_no,
            u.email,
            COUNT(DISTINCT s.problem_id) as problems_attempted,
            COUNT(CASE WHEN s.status = 'Accepted' THEN 1 END) as problems_solved,
            SUM(CASE WHEN s.status = 'Accepted' THEN tc_points.total_points ELSE 0 END) as total_score,
            MAX(s.created_at) as last_submission,
            AVG(s.exec_time_ms) as avg_exec_time
        FROM users u
        INNER JOIN submissions s ON u.id = s.user_id
        INNER JOIN problems p ON s.problem_id = p.id
        LEFT JOIN (
            SELECT problem_id, SUM(points) as total_points
            FROM test_cases
            GROUP BY problem_id
        ) tc_points ON p.id = tc_points.problem_id
        WHERE p.test_id = ? AND u.role = 'student'
        GROUP BY u.id
        ORDER BY total_score DESC, problems_solved DESC, last_submission ASC
    ";
    
    $leaderboardStmt = $pdo->prepare($leaderboardQuery);
    $leaderboardStmt->execute([$test_id]);
    $leaderboard = $leaderboardStmt->fetchAll(PDO::FETCH_ASSOC);
}

// Get problem-wise statistics
$problemStats = [];
if ($test) {
    $problemStatsQuery = "
        SELECT 
            p.id,
            p.title,
            p.difficulty,
            COUNT(DISTINCT s.user_id) as attempted_by,
            COUNT(CASE WHEN s.status = 'Accepted' THEN 1 END) as solved_count,
            COUNT(s.id) as total_submissions,
            AVG(s.score) as avg_score,
            MIN(s.exec_time_ms) as best_time,
            MAX(s.exec_time_ms) as worst_time
        FROM problems p
        LEFT JOIN submissions s ON p.id = s.problem_id
        WHERE p.test_id = ?
        GROUP BY p.id
        ORDER BY p.id
    ";
    
    $problemStatsStmt = $pdo->prepare($problemStatsQuery);
    $problemStatsStmt->execute([$test_id]);
    $problemStats = $problemStatsStmt->fetchAll(PDO::FETCH_ASSOC);
}

// Get overall test statistics
$testStats = [];
if ($test) {
    $testStatsQuery = "
        SELECT 
            COUNT(DISTINCT u.id) as total_participants,
            COUNT(DISTINCT p.id) as total_problems,
            COUNT(s.id) as total_submissions,
            COUNT(CASE WHEN s.status = 'Accepted' THEN 1 END) as accepted_submissions,
            AVG(s.score) as avg_score,
            MAX(s.score) as highest_score
        FROM problems p
        LEFT JOIN submissions s ON p.id = s.problem_id
        LEFT JOIN users u ON s.user_id = u.id AND u.role = 'student'
        WHERE p.test_id = ?
    ";
    
    $testStatsStmt = $pdo->prepare($testStatsQuery);
    $testStatsStmt->execute([$test_id]);
    $testStats = $testStatsStmt->fetch(PDO::FETCH_ASSOC);
}

function getTestStatus($test) {
    $now = new DateTime();
    $start = new DateTime($test['start_time']);
    $end = new DateTime($test['end_time']);
    
    if ($now < $start) {
        return ['status' => 'upcoming', 'class' => 'status-upcoming', 'text' => 'Upcoming'];
    } elseif ($now >= $start && $now <= $end) {
        return ['status' => 'active', 'class' => 'status-active', 'text' => 'Live'];
    } else {
        return ['status' => 'completed', 'class' => 'status-completed', 'text' => 'Completed'];
    }
}

function getDifficultyColor($difficulty) {
    switch ($difficulty) {
        case 'Easy': return '#10b981';
        case 'Medium': return '#f59e0b';
        case 'Hard': return '#ef4444';
        default: return '#6b7280';
    }
}

function exportResults($pdo, $test_id, $format) {
    // Get test details
    $testStmt = $pdo->prepare("SELECT name FROM tests WHERE id = ?");
    $testStmt->execute([$test_id]);
    $testName = $testStmt->fetchColumn();
    
    // Get results data
    $exportQuery = "
        SELECT 
            ROW_NUMBER() OVER (ORDER BY total_score DESC, problems_solved DESC) as rank,
            u.name,
            u.roll_no,
            u.email,
            COUNT(DISTINCT s.problem_id) as problems_attempted,
            COUNT(CASE WHEN s.status = 'Accepted' THEN 1 END) as problems_solved,
            SUM(CASE WHEN s.status = 'Accepted' THEN tc_points.total_points ELSE 0 END) as total_score,
            MAX(s.created_at) as last_submission
        FROM users u
        INNER JOIN submissions s ON u.id = s.user_id
        INNER JOIN problems p ON s.problem_id = p.id
        LEFT JOIN (
            SELECT problem_id, SUM(points) as total_points
            FROM test_cases
            GROUP BY problem_id
        ) tc_points ON p.id = tc_points.problem_id
        WHERE p.test_id = ? AND u.role = 'student'
        GROUP BY u.id
        ORDER BY total_score DESC, problems_solved DESC, last_submission ASC
    ";
    
    $exportStmt = $pdo->prepare($exportQuery);
    $exportStmt->execute([$test_id]);
    $results = $exportStmt->fetchAll(PDO::FETCH_ASSOC);
    
    if ($format === 'csv') {
        $filename = "results_" . preg_replace('/[^A-Za-z0-9\-_]/', '_', $testName) . "_" . date('Y-m-d_H-i-s') . ".csv";
        
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        
        $output = fopen('php://output', 'w');
        fputcsv($output, ['Rank', 'Name', 'Roll No', 'Email', 'Problems Attempted', 'Problems Solved', 'Total Score', 'Last Submission']);
        
        foreach ($results as $row) {
            fputcsv($output, [
                $row['rank'],
                $row['name'],
                $row['roll_no'],
                $row['email'],
                $row['problems_attempted'],
                $row['problems_solved'],
                $row['total_score'],
                $row['last_submission']
            ]);
        }
        
        fclose($output);
        exit();
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Test Results - CodeHub Admin</title>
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
            max-width: 1600px;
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

        .btn-warning {
            background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%);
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
        }

        .stat-card .number {
            font-size: 2.2rem;
            font-weight: 700;
            color: white;
            margin-bottom: 8px;
        }

        .stat-card .label {
            color: rgba(255, 255, 255, 0.8);
            font-size: 0.9rem;
        }

        .section {
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 20px;
            margin-bottom: 30px;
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
            font-size: 1.4rem;
            font-weight: 600;
        }

        .section-content {
            padding: 0;
        }

        .table-container {
            overflow-x: auto;
        }

        .table {
            width: 100%;
            border-collapse: collapse;
        }

        .table th,
        .table td {
            padding: 15px 20px;
            text-align: left;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
        }

        .table th {
            background: rgba(255, 255, 255, 0.1);
            color: white;
            font-weight: 600;
            position: sticky;
            top: 0;
            z-index: 10;
        }

        .table td {
            color: rgba(255, 255, 255, 0.9);
        }

        .table tbody tr:hover {
            background: rgba(255, 255, 255, 0.1);
        }

        .rank-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 35px;
            height: 35px;
            border-radius: 50%;
            font-weight: 700;
            font-size: 0.9rem;
        }

        .rank-1 { background: linear-gradient(135deg, #ffd700, #ffed4e); color: #92400e; }
        .rank-2 { background: linear-gradient(135deg, #c0c0c0, #e5e7eb); color: #374151; }
        .rank-3 { background: linear-gradient(135deg, #cd7f32, #f59e0b); color: white; }
        .rank-other { background: rgba(255, 255, 255, 0.2); color: white; }

        .status-badge {
            padding: 6px 12px;
            border-radius: 12px;
            font-size: 0.8rem;
            font-weight: 600;
            text-transform: uppercase;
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

        .difficulty-badge {
            padding: 4px 12px;
            border-radius: 12px;
            font-size: 0.75rem;
            font-weight: 600;
            color: white;
            text-transform: uppercase;
        }

        .progress-bar {
            width: 100%;
            height: 8px;
            background: rgba(255, 255, 255, 0.2);
            border-radius: 4px;
            overflow: hidden;
            margin-top: 5px;
        }

        .progress-fill {
            height: 100%;
            background: linear-gradient(90deg, #10b981, #059669);
            border-radius: 4px;
            transition: width 0.3s ease;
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

        .tab-container {
            margin-bottom: 30px;
        }

        .tab-buttons {
            display: flex;
            gap: 5px;
            margin-bottom: 20px;
        }

        .tab-button {
            padding: 12px 24px;
            background: rgba(255, 255, 255, 0.1);
            color: rgba(255, 255, 255, 0.8);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 12px;
            cursor: pointer;
            transition: all 0.3s ease;
            font-weight: 500;
        }

        .tab-button.active {
            background: rgba(255, 255, 255, 0.2);
            color: white;
            border-color: rgba(255, 255, 255, 0.4);
        }

        .tab-content {
            display: none;
        }

        .tab-content.active {
            display: block;
        }

        .search-filter {
            display: flex;
            gap: 15px;
            align-items: center;
            margin-bottom: 20px;
            flex-wrap: wrap;
        }

        .search-input {
            padding: 10px 15px;
            border: 1px solid rgba(255, 255, 255, 0.3);
            border-radius: 10px;
            background: rgba(255, 255, 255, 0.1);
            color: white;
            font-size: 14px;
            min-width: 250px;
        }

        .search-input::placeholder {
            color: rgba(255, 255, 255, 0.6);
        }

        .filter-select {
            padding: 10px 15px;
            border: 1px solid rgba(255, 255, 255, 0.3);
            border-radius: 10px;
            background: rgba(255, 255, 255, 0.1);
            color: white;
            font-size: 14px;
        }

        .export-dropdown {
            position: relative;
            display: inline-block;
        }

        .dropdown-content {
            display: none;
            position: absolute;
            right: 0;
            background: rgba(255, 255, 255, 0.95);
            min-width: 200px;
            box-shadow: 0 8px 16px rgba(0,0,0,0.2);
            border-radius: 10px;
            z-index: 1000;
            overflow: hidden;
        }

        .dropdown-content.show {
            display: block;
        }

        .dropdown-item {
            color: #333;
            padding: 12px 16px;
            text-decoration: none;
            display: block;
            transition: background-color 0.3s;
        }

        .dropdown-item:hover {
            background-color: rgba(0,0,0,0.1);
        }

        @media (max-width: 768px) {
            .header {
                text-align: center;
                gap: 20px;
            }

            .stats-grid {
                grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            }

            .table-container {
                font-size: 0.85rem;
            }

            .search-filter {
                flex-direction: column;
                align-items: stretch;
            }

            .search-input {
                min-width: auto;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <?php if ($test): ?>
            <div class="header">
                <div class="header-info">
                    <h1><i class="fas fa-chart-bar"></i> <?php echo htmlspecialchars($test['name']); ?> - Results</h1>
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
                    <div class="export-dropdown">
                        <button class="btn btn-success" onclick="toggleDropdown()">
                            <i class="fas fa-download"></i>
                            Export Results
                        </button>
                        <div id="exportDropdown" class="dropdown-content">
                            <form method="POST" style="margin: 0;">
                                <input type="hidden" name="action" value="export_results">
                                <button type="submit" name="export_format" value="csv" class="dropdown-item">
                                    <i class="fas fa-file-csv"></i> Export as CSV
                                </button>
                            </form>
                        </div>
                    </div>
                    <form method="POST" style="display: inline;">
                        <input type="hidden" name="action" value="recalculate_scores">
                        <button type="submit" class="btn btn-warning" onclick="return confirm('Recalculate all scores? This may take a moment.')">
                            <i class="fas fa-calculator"></i>
                            Recalculate Scores
                        </button>
                    </form>
                    <a href="test_problems.php?test_id=<?php echo $test_id; ?>" class="btn btn-secondary">
                        <i class="fas fa-list"></i>
                        View Problems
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

            <!-- Test Statistics -->
            <div class="stats-grid">
                <div class="stat-card">
                    <div class="number"><?php echo $testStats['total_participants'] ?: 0; ?></div>
                    <div class="label">Participants</div>
                </div>
                <div class="stat-card">
                    <div class="number"><?php echo $testStats['total_problems'] ?: 0; ?></div>
                    <div class="label">Problems</div>
                </div>
                <div class="stat-card">
                    <div class="number"><?php echo $testStats['total_submissions'] ?: 0; ?></div>
                    <div class="label">Total Submissions</div>
                </div>
                <div class="stat-card">
                    <div class="number"><?php echo $testStats['accepted_submissions'] ?: 0; ?></div>
                    <div class="label">Accepted</div>
                </div>
                <div class="stat-card">
                    <div class="number"><?php echo $testStats['avg_score'] ? round($testStats['avg_score'], 1) . '%' : '0%'; ?></div>
                    <div class="label">Average Score</div>
                </div>
                <div class="stat-card">
                    <div class="number"><?php echo $testStats['highest_score'] ?: 0; ?></div>
                    <div class="label">Highest Score</div>
                </div>
            </div>

            <!-- Tabs -->
            <div class="tab-container">
                <div class="tab-buttons">
                    <button class="tab-button active" onclick="openTab(event, 'leaderboard')">
                        <i class="fas fa-trophy"></i> Leaderboard
                    </button>
                    <button class="tab-button" onclick="openTab(event, 'problem-stats')">
                        <i class="fas fa-chart-pie"></i> Problem Statistics
                    </button>
                </div>

                <!-- Leaderboard Tab -->
                <div id="leaderboard" class="tab-content active">
                    <div class="section">
                        <div class="section-header">
                            <h2>Leaderboard (<?php echo count($leaderboard); ?> participants)</h2>
                            <div class="search-filter">
                                <input type="text" id="leaderboardSearch" class="search-input" placeholder="Search by name, roll number, or email...">
                            </div>
                        </div>
                        <div class="section-content">
                            <?php if (!empty($leaderboard)): ?>
                                <div class="table-container">
                                    <table class="table" id="leaderboardTable">
                                        <thead>
                                            <tr>
                                                <th>Rank</th>
                                                <th>Name</th>
                                                <th>Roll No</th>
                                                <th>Email</th>
                                                <th>Problems Solved</th>
                                                <th>Total Score</th>
                                                <th>Last Submission</th>
                                                <th>Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($leaderboard as $index => $participant): ?>
                                                <tr>
                                                    <td>
                                                        <?php 
                                                        $rank = $index + 1;
                                                        $rankClass = $rank <= 3 ? "rank-{$rank}" : "rank-other";
                                                        ?>
                                                        <span class="rank-badge <?php echo $rankClass; ?>">
                                                            <?php echo $rank; ?>
                                                        </span>
                                                    </td>
                                                    <td><?php echo htmlspecialchars($participant['name']); ?></td>
                                                    <td><?php echo htmlspecialchars($participant['roll_no'] ?: 'N/A'); ?></td>
                                                    <td><?php echo htmlspecialchars($participant['email']); ?></td>
                                                    <td>
                                                        <?php echo $participant['problems_solved']; ?>/<?php echo $participant['problems_attempted']; ?>
                                                        <div class="progress-bar">
                                                            <div class="progress-fill" style="width: <?php echo $participant['problems_attempted'] > 0 ? ($participant['problems_solved'] / $participant['problems_attempted'] * 100) : 0; ?>%"></div>
                                                        </div>
                                                    </td>
                                                    <td><?php echo $participant['total_score'] ?: 0; ?></td>
                                                    <td><?php echo $participant['last_submission'] ? date('M j, Y g:i A', strtotime($participant['last_submission'])) : 'N/A'; ?></td>
                                                    <td>
                                                        <a href="user_submissions.php?user_id=<?php echo $participant['id']; ?>&test_id=<?php echo $test_id; ?>" class="btn btn-primary btn-small">
                                                            <i class="fas fa-eye"></i>
                                                            View Submissions
                                                        </a>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php else: ?>
                                <div style="padding: 60px 20px; text-align: center; color: rgba(255, 255, 255, 0.6);">
                                    <i class="fas fa-users" style="font-size: 4rem; margin-bottom: 20px; opacity: 0.5;"></i>
                                    <h3>No Participants Yet</h3>
                                    <p>No submissions have been made for this test.</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Problem Statistics Tab -->
                <div id="problem-stats" class="tab-content">
                    <div class="section">
                        <div class="section-header">
                            <h2>Problem Statistics</h2>
                        </div>
                        <div class="section-content">
                            <?php if (!empty($problemStats)): ?>
                                <div class="table-container">
                                    <table class="table">
                                        <thead>
                                            <tr>
                                                <th>Problem</th>
                                                <th>Difficulty</th>
                                                <th>Attempted By</th>
                                                <th>Solved</th>
                                                <th>Success Rate</th>
                                                <th>Total Submissions</th>
                                                <th>Average Score</th>
                                                <th>Best Time</th>
                                                <th>Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($problemStats as $problem): ?>
                                                <tr>
                                                    <td>
                                                        <strong><?php echo htmlspecialchars($problem['title']); ?></strong>
                                                        <br>
                                                        <small style="color: rgba(255, 255, 255, 0.6);">ID: <?php echo $problem['id']; ?></small>
                                                    </td>
                                                    <td>
                                                        <span class="difficulty-badge" style="background-color: <?php echo getDifficultyColor($problem['difficulty']); ?>">
                                                            <?php echo $problem['difficulty']; ?>
                                                        </span>
                                                    </td>
                                                    <td><?php echo $problem['attempted_by'] ?: 0; ?></td>
                                                    <td><?php echo $problem['solved_count'] ?: 0; ?></td>
                                                    <td>
                                                        <?php 
                                                        $successRate = $problem['attempted_by'] > 0 ? ($problem['solved_count'] / $problem['attempted_by'] * 100) : 0;
                                                        ?>
                                                        <?php echo round($successRate, 1); ?>%
                                                        <div class="progress-bar">
                                                            <div class="progress-fill" style="width: <?php echo $successRate; ?>%"></div>
                                                        </div>
                                                    </td>
                                                    <td><?php echo $problem['total_submissions'] ?: 0; ?></td>
                                                    <td><?php echo $problem['avg_score'] ? round($problem['avg_score'], 1) . '%' : '0%'; ?></td>
                                                    <td><?php echo $problem['best_time'] ? $problem['best_time'] . 'ms' : 'N/A'; ?></td>
                                                    <td>
                                                        <a href="problem_submissions.php?problem_id=<?php echo $problem['id']; ?>" class="btn btn-primary btn-small">
                                                            <i class="fas fa-list"></i>
                                                            View Submissions
                                                        </a>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php else: ?>
                                <div style="padding: 60px 20px; text-align: center; color: rgba(255, 255, 255, 0.6);">
                                    <i class="fas fa-code" style="font-size: 4rem; margin-bottom: 20px; opacity: 0.5;"></i>
                                    <h3>No Problems Found</h3>
                                    <p>Add problems to this test to see statistics.</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

        <?php else: ?>
            <div class="section">
                <div style="padding: 60px 20px; text-align: center; color: rgba(255, 255, 255, 0.6);">
                    <i class="fas fa-exclamation-triangle" style="font-size: 4rem; margin-bottom: 20px; opacity: 0.5;"></i>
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

    <script>
        // Tab functionality
        function openTab(evt, tabName) {
            var i, tabcontent, tablinks;
            tabcontent = document.getElementsByClassName("tab-content");
            for (i = 0; i < tabcontent.length; i++) {
                tabcontent[i].classList.remove("active");
            }
            tablinks = document.getElementsByClassName("tab-button");
            for (i = 0; i < tablinks.length; i++) {
                tablinks[i].classList.remove("active");
            }
            document.getElementById(tabName).classList.add("active");
            evt.currentTarget.classList.add("active");
        }

        // Dropdown functionality
        function toggleDropdown() {
            document.getElementById("exportDropdown").classList.toggle("show");
        }

        // Close dropdown when clicking outside
        window.onclick = function(event) {
            if (!event.target.matches('.btn')) {
                var dropdowns = document.getElementsByClassName("dropdown-content");
                for (var i = 0; i < dropdowns.length; i++) {
                    var openDropdown = dropdowns[i];
                    if (openDropdown.classList.contains('show')) {
                        openDropdown.classList.remove('show');
                    }
                }
            }
        }

        // Search functionality for leaderboard
        document.getElementById('leaderboardSearch')?.addEventListener('keyup', function() {
            var input, filter, table, tr, td, i, j, txtValue;
            input = document.getElementById('leaderboardSearch');
            filter = input.value.toUpperCase();
            table = document.getElementById('leaderboardTable');
            tr = table.getElementsByTagName('tr');

            for (i = 1; i < tr.length; i++) { // Start from 1 to skip header
                tr[i].style.display = 'none';
                td = tr[i].getElementsByTagName('td');
                
                for (j = 1; j < 4; j++) { // Search in name, roll no, and email columns
                    if (td[j]) {
                        txtValue = td[j].textContent || td[j].innerText;
                        if (txtValue.toUpperCase().indexOf(filter) > -1) {
                            tr[i].style.display = '';
                            break;
                        }
                    }
                }
            }
        });

        // Auto-refresh for active tests
        <?php if ($testStatus['status'] === 'active'): ?>
        setInterval(() => {
            if (document.visibilityState === 'visible') {
                // Refresh page to get latest results
                if (confirm('New submissions may be available. Refresh to see latest results?')) {
                    location.reload();
                }
            }
        }, 30000); // Check every 30 seconds during active test
        <?php endif; ?>

        // Keyboard shortcuts
        document.addEventListener('keydown', function(e) {
            // Ctrl/Cmd + E for export
            if ((e.ctrlKey || e.metaKey) && e.key === 'e') {
                e.preventDefault();
                toggleDropdown();
            }
            
            // Ctrl/Cmd + R for refresh/recalculate
            if ((e.ctrlKey || e.metaKey) && e.key === 'r' && e.shiftKey) {
                e.preventDefault();
                if (confirm('Recalculate all scores? This may take a moment.')) {
                    const form = document.createElement('form');
                    form.method = 'POST';
                    form.innerHTML = '<input type="hidden" name="action" value="recalculate_scores">';
                    document.body.appendChild(form);
                    form.submit();
                }
            }
            
            // Tab navigation
            if (e.key === '1' && (e.ctrlKey || e.metaKey)) {
                e.preventDefault();
                document.querySelector('[onclick="openTab(event, \'leaderboard\')"]').click();
            }
            if (e.key === '2' && (e.ctrlKey || e.metaKey)) {
                e.preventDefault();
                document.querySelector('[onclick="openTab(event, \'problem-stats\')"]').click();
            }
        });

        // Enhanced table sorting
        function sortTable(table, column, type = 'string') {
            const tbody = table.querySelector('tbody');
            const rows = Array.from(tbody.querySelectorAll('tr'));
            
            rows.sort((a, b) => {
                const aVal = a.cells[column].textContent.trim();
                const bVal = b.cells[column].textContent.trim();
                
                if (type === 'number') {
                    return parseFloat(bVal) - parseFloat(aVal);
                } else if (type === 'date') {
                    return new Date(bVal) - new Date(aVal);
                } else {
                    return aVal.localeCompare(bVal);
                }
            });
            
            rows.forEach(row => tbody.appendChild(row));
        }

        // Add click handlers to sortable columns
        document.querySelectorAll('th').forEach((th, index) => {
            if (['Total Score', 'Problems Solved', 'Last Submission'].includes(th.textContent.trim())) {
                th.style.cursor = 'pointer';
                th.title = 'Click to sort';
                th.addEventListener('click', () => {
                    const table = th.closest('table');
                    const type = th.textContent.includes('Score') || th.textContent.includes('Solved') ? 'number' : 
                               th.textContent.includes('Submission') ? 'date' : 'string';
                    sortTable(table, index, type);
                });
            }
        });

        // Highlight top performers
        document.querySelectorAll('.rank-1, .rank-2, .rank-3').forEach(badge => {
            const row = badge.closest('tr');
            row.style.background = 'linear-gradient(135deg, rgba(255, 255, 255, 0.15), rgba(255, 255, 255, 0.05))';
            row.style.border = '1px solid rgba(255, 255, 255, 0.2)';
        });

        // Add tooltips for progress bars
        document.querySelectorAll('.progress-bar').forEach(bar => {
            const fill = bar.querySelector('.progress-fill');
            const width = fill.style.width;
            bar.title = `Success rate: ${width}`;
        });

        // Print functionality
        function printResults() {
            const printWindow = window.open('', '_blank');
            const printContent = `
                <html>
                <head>
                    <title>Test Results - <?php echo htmlspecialchars($test['name'] ?? ''); ?></title>
                    <style>
                        body { font-family: Arial, sans-serif; margin: 20px; }
                        table { width: 100%; border-collapse: collapse; margin-bottom: 20px; }
                        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
                        th { background-color: #f2f2f2; }
                        .header { margin-bottom: 30px; }
                        @media print { body { margin: 0; } }
                    </style>
                </head>
                <body>
                    <div class="header">
                        <h1><?php echo htmlspecialchars($test['name'] ?? ''); ?> - Results</h1>
                        <p>Generated on: ${new Date().toLocaleString()}</p>
                    </div>
                    ${document.querySelector('#leaderboardTable')?.outerHTML || '<p>No data available</p>'}
                </body>
                </html>
            `;
            printWindow.document.write(printContent);
            printWindow.document.close();
            printWindow.print();
        }

        // Add print button dynamically
        const exportDropdown = document.querySelector('.dropdown-content');
        if (exportDropdown) {
            const printButton = document.createElement('button');
            printButton.className = 'dropdown-item';
            printButton.innerHTML = '<i class="fas fa-print"></i> Print Results';
            printButton.onclick = printResults;
            exportDropdown.appendChild(printButton);
        }
    </script>
</body>
</html>