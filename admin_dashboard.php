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

$current_time = date('Y-m-d H:i:s');

// Fetch admin statistics
$statsQuery = "
    SELECT 
        (SELECT COUNT(*) FROM users WHERE role = 'student') as total_students,
        (SELECT COUNT(*) FROM tests) as total_tests,
        (SELECT COUNT(*) FROM problems) as total_problems,
        (SELECT COUNT(*) FROM submissions) as total_submissions,
        (SELECT COUNT(*) FROM tests WHERE start_time <= ? AND end_time >= ?) as active_tests,
        (SELECT COUNT(*) FROM tests WHERE start_time > ?) as upcoming_tests,
        (SELECT COUNT(*) FROM submissions WHERE status = 'Accepted') as accepted_submissions,
        (SELECT AVG(score) FROM submissions WHERE score > 0) as avg_score
";
$statsStmt = $pdo->prepare($statsQuery);
$statsStmt->execute([$current_time, $current_time, $current_time]);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

// Fetch recent tests
$recentTestsQuery = "
    SELECT t.*, 
           COUNT(p.id) as problem_count,
           COUNT(DISTINCT s.user_id) as participants
    FROM tests t 
    LEFT JOIN problems p ON t.id = p.test_id
    LEFT JOIN submissions s ON p.id = s.problem_id
    GROUP BY t.id
    ORDER BY t.created_at DESC
    LIMIT 5
";
$recentTestsStmt = $pdo->prepare($recentTestsQuery);
$recentTestsStmt->execute();
$recentTests = $recentTestsStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch recent problems
$recentProblemsQuery = "
    SELECT p.*, t.name as test_name,
           COUNT(s.id) as submission_count,
           COUNT(CASE WHEN s.status = 'Accepted' THEN 1 END) as accepted_count
    FROM problems p
    LEFT JOIN tests t ON p.test_id = t.id
    LEFT JOIN submissions s ON p.id = s.problem_id
    GROUP BY p.id
    ORDER BY p.created_at DESC
    LIMIT 10
";
$recentProblemsStmt = $pdo->prepare($recentProblemsQuery);
$recentProblemsStmt->execute();
$recentProblems = $recentProblemsStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch recent submissions
$recentSubmissionsQuery = "
    SELECT s.*, u.name as user_name, u.roll_no, p.title as problem_title, t.name as test_name
    FROM submissions s
    JOIN users u ON s.user_id = u.id
    JOIN problems p ON s.problem_id = p.id
    LEFT JOIN tests t ON p.test_id = t.id
    ORDER BY s.created_at DESC
    LIMIT 15
";
$recentSubmissionsStmt = $pdo->prepare($recentSubmissionsQuery);
$recentSubmissionsStmt->execute();
$recentSubmissions = $recentSubmissionsStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch top performers
$topPerformersQuery = "
    SELECT u.name, u.roll_no,
           COUNT(DISTINCT s.problem_id) as problems_solved,
           COUNT(s.id) as total_submissions,
           AVG(s.score) as avg_score,
           COUNT(CASE WHEN s.status = 'Accepted' THEN 1 END) as accepted_submissions
    FROM users u
    JOIN submissions s ON u.id = s.user_id
    WHERE u.role = 'student'
    GROUP BY u.id
    ORDER BY accepted_submissions DESC, avg_score DESC
    LIMIT 10
";
$topPerformersStmt = $pdo->prepare($topPerformersQuery);
$topPerformersStmt->execute();
$topPerformers = $topPerformersStmt->fetchAll(PDO::FETCH_ASSOC);

function getStatusBadge($status) {
    $statusClasses = [
        'Accepted' => 'status-accepted',
        'Wrong Answer' => 'status-wrong',
        'Runtime Error' => 'status-error',
        'Compilation Error' => 'status-compile',
        'Time Limit' => 'status-tle',
        'Pending' => 'status-pending'
    ];
    
    $class = $statusClasses[$status] ?? 'status-pending';
    return "<span class='status-badge $class'>$status</span>";
}

function getLanguageBadge($language) {
    $langColors = [
        'python' => '#3776ab',
        'java' => '#f89820',
        'cpp' => '#00599c',
        'c' => '#a8b9cc',
        'javascript' => '#f7df1e'
    ];
    
    $color = $langColors[strtolower($language)] ?? '#6b7280';
    return "<span class='lang-badge' style='background-color: $color'>$language</span>";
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
        return ['status' => 'upcoming', 'class' => 'test-upcoming', 'text' => 'Upcoming'];
    } elseif ($now >= $start && $now <= $end) {
        return ['status' => 'active', 'class' => 'test-active', 'text' => 'Active'];
    } else {
        return ['status' => 'completed', 'class' => 'test-completed', 'text' => 'Completed'];
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - CodeHub</title>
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

        .dashboard-container {
            max-width: 1600px;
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

        .welcome-section h1 {
            color: white;
            font-size: 2.5rem;
            font-weight: 800;
            margin-bottom: 10px;
            text-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }

        .welcome-section p {
            color: rgba(255, 255, 255, 0.9);
            font-size: 1.1rem;
            font-weight: 500;
        }

        .header-actions {
            display: flex;
            gap: 15px;
            align-items: center;
            flex-wrap: wrap;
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

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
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

        .content-grid {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 30px;
            margin-bottom: 30px;
        }

        .main-content {
            display: flex;
            flex-direction: column;
            gap: 30px;
        }

        .sidebar {
            display: flex;
            flex-direction: column;
            gap: 30px;
        }

        .section {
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
            font-size: 1.5rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .section-content {
            padding: 0;
            max-height: 600px;
            overflow-y: auto;
        }

        .section-content::-webkit-scrollbar {
            width: 6px;
        }

        .section-content::-webkit-scrollbar-track {
            background: rgba(255, 255, 255, 0.1);
        }

        .section-content::-webkit-scrollbar-thumb {
            background: rgba(255, 255, 255, 0.3);
            border-radius: 3px;
        }

        .test-card, .problem-card {
            padding: 25px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
            transition: all 0.3s ease;
        }

        .test-card:last-child, .problem-card:last-child {
            border-bottom: none;
        }

        .test-card:hover, .problem-card:hover {
            background: rgba(255, 255, 255, 0.1);
        }

        .card-title {
            color: white;
            font-size: 1.2rem;
            font-weight: 600;
            margin-bottom: 10px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
        }

        .card-info {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
            gap: 15px;
            margin: 15px 0;
        }

        .info-item {
            display: flex;
            align-items: center;
            gap: 8px;
            color: rgba(255, 255, 255, 0.8);
            font-size: 0.9rem;
        }

        .card-description {
            color: rgba(255, 255, 255, 0.7);
            font-size: 0.9rem;
            margin: 10px 0;
            line-height: 1.5;
        }

        .card-actions {
            display: flex;
            gap: 10px;
            margin-top: 15px;
            flex-wrap: wrap;
        }

        .status-badge {
            padding: 4px 12px;
            border-radius: 12px;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
        }

        .status-accepted { background: #10b981; color: white; }
        .status-wrong { background: #ef4444; color: white; }
        .status-tle { background: #f59e0b; color: white; }
        .status-error { background: #8b5cf6; color: white; }
        .status-compile { background: #6b7280; color: white; }
        .status-pending { background: #3b82f6; color: white; }

        .lang-badge, .difficulty-badge {
            padding: 4px 8px;
            border-radius: 8px;
            font-size: 0.7rem;
            font-weight: 600;
            color: white;
            text-transform: uppercase;
        }

        .test-status {
            padding: 6px 14px;
            border-radius: 15px;
            font-size: 0.8rem;
            font-weight: 600;
            text-transform: uppercase;
        }

        .test-upcoming {
            background: linear-gradient(135deg, #3b82f6 0%, #1d4ed8 100%);
            color: white;
        }

        .test-active {
            background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);
            color: white;
            animation: pulse 2s infinite;
        }

        .test-completed {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            color: white;
        }

        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.8; }
        }

        .submission-item {
            padding: 20px 25px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
            transition: all 0.3s ease;
        }

        .submission-item:hover {
            background: rgba(255, 255, 255, 0.05);
        }

        .submission-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
            gap: 15px;
        }

        .submission-title {
            color: white;
            font-weight: 600;
            font-size: 1rem;
        }

        .submission-details {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
            color: rgba(255, 255, 255, 0.7);
            font-size: 0.85rem;
        }

        .performer-item {
            padding: 20px 25px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
            transition: all 0.3s ease;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .performer-item:hover {
            background: rgba(255, 255, 255, 0.05);
        }

        .performer-info h4 {
            color: white;
            font-weight: 600;
            margin-bottom: 5px;
        }

        .performer-info p {
            color: rgba(255, 255, 255, 0.7);
            font-size: 0.85rem;
        }

        .performer-stats {
            text-align: right;
        }

        .performer-stats .score {
            color: white;
            font-weight: 700;
            font-size: 1.2rem;
        }

        .performer-stats .details {
            color: rgba(255, 255, 255, 0.7);
            font-size: 0.8rem;
        }

        .empty-state {
            padding: 40px;
            text-align: center;
            color: rgba(255, 255, 255, 0.6);
        }

        .empty-state i {
            font-size: 3rem;
            margin-bottom: 15px;
            opacity: 0.5;
        }

        .quick-actions {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin-bottom: 30px;
        }

        .quick-action-card {
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 15px;
            padding: 20px;
            text-align: center;
            transition: all 0.3s ease;
            text-decoration: none;
            color: white;
        }

        .quick-action-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 15px 30px rgba(0,0,0,0.15);
            color: white;
            text-decoration: none;
        }

        .quick-action-card i {
            font-size: 2rem;
            margin-bottom: 10px;
        }

        .quick-action-card h3 {
            font-size: 1rem;
            font-weight: 600;
            margin-bottom: 5px;
        }

        .quick-action-card p {
            font-size: 0.8rem;
            opacity: 0.8;
        }

        @media (max-width: 1200px) {
            .content-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 768px) {
            .dashboard-container {
                padding: 15px;
            }

            .header {
                padding: 20px;
                text-align: center;
            }

            .welcome-section h1 {
                font-size: 2rem;
            }

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .card-info {
                grid-template-columns: 1fr;
            }

            .header-actions {
                width: 100%;
                justify-content: center;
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
    <div class="dashboard-container">
        <!-- Header -->
        <div class="header">
            <div class="welcome-section">
                <h1>Admin Dashboard 👋</h1>
                <p>Manage tests, problems, and monitor student progress</p>
            </div>
            <div class="header-actions">
                <a href="add_problem.php" class="btn btn-success">
                    <i class="fas fa-plus"></i>
                    Add Problem
                </a>
                <a href="create_test.php" class="btn btn-warning">
                    <i class="fas fa-calendar-plus"></i>
                    Create Test
                </a>
                <a href="view_results.php" class="btn btn-primary">
                    <i class="fas fa-chart-bar"></i>
                    View Results
                </a>
                <a href="logout.php" class="btn btn-secondary">
                    <i class="fas fa-sign-out-alt"></i>
                    Logout
                </a>
            </div>
        </div>

        <!-- Quick Actions -->
        <div class="quick-actions">
            <a href="add_problem.php" class="quick-action-card">
                <i class="fas fa-code"></i>
                <h3>Add Problem</h3>
                <p>Create new coding challenges</p>
            </a>
            <a href="create_test.php" class="quick-action-card">
                <i class="fas fa-calendar-plus"></i>
                <h3>Create Test</h3>
                <p>Set up new coding contests</p>
            </a>
            <a href="view_results.php" class="quick-action-card">
                <i class="fas fa-chart-line"></i>
                <h3>View Results</h3>
                <p>Analyze student performance</p>
            </a>
            <a href="manage_users.php" class="quick-action-card">
                <i class="fas fa-users"></i>
                <h3>Manage Users</h3>
                <p>Add/edit student accounts</p>
            </a>
        </div>

        <!-- Statistics -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="icon"><i class="fas fa-users"></i></div>
                <div class="number"><?php echo $stats['total_students'] ?: 0; ?></div>
                <div class="label">Total Students</div>
            </div>
            <div class="stat-card">
                <div class="icon"><i class="fas fa-clipboard-list"></i></div>
                <div class="number"><?php echo $stats['total_tests'] ?: 0; ?></div>
                <div class="label">Total Tests</div>
            </div>
            <div class="stat-card">
                <div class="icon"><i class="fas fa-code"></i></div>
                <div class="number"><?php echo $stats['total_problems'] ?: 0; ?></div>
                <div class="label">Total Problems</div>
            </div>
            <div class="stat-card">
                <div class="icon"><i class="fas fa-paper-plane"></i></div>
                <div class="number"><?php echo $stats['total_submissions'] ?: 0; ?></div>
                <div class="label">Total Submissions</div>
            </div>
            <div class="stat-card">
                <div class="icon"><i class="fas fa-play-circle"></i></div>
                <div class="number"><?php echo $stats['active_tests'] ?: 0; ?></div>
                <div class="label">Active Tests</div>
            </div>
            <div class="stat-card">
                <div class="icon"><i class="fas fa-hourglass-start"></i></div>
                <div class="number"><?php echo $stats['upcoming_tests'] ?: 0; ?></div>
                <div class="label">Upcoming Tests</div>
            </div>
            <div class="stat-card">
                <div class="icon"><i class="fas fa-check-circle"></i></div>
                <div class="number"><?php echo $stats['accepted_submissions'] ?: 0; ?></div>
                <div class="label">Accepted Solutions</div>
            </div>
            <div class="stat-card">
                <div class="icon"><i class="fas fa-chart-line"></i></div>
                <div class="number"><?php echo $stats['avg_score'] ? round($stats['avg_score'], 1) : 0; ?>%</div>
                <div class="label">Average Score</div>
            </div>
        </div>

        <div class="content-grid">
            <div class="main-content">
                <!-- Recent Tests -->
                <div class="section">
                    <div class="section-header">
                        <h2><i class="fas fa-clipboard-list"></i> Recent Tests</h2>
                        <a href="create_test.php" class="btn btn-primary" style="font-size: 0.9rem; padding: 8px 16px;">
                            <i class="fas fa-plus"></i>
                            New Test
                        </a>
                    </div>
                    <div class="section-content">
                        <?php if (!empty($recentTests)): ?>
                            <?php foreach ($recentTests as $test): ?>
                            <?php $testStatus = getTestStatus($test); ?>
                            <div class="test-card">
                                <div class="card-title">
                                    <span><?php echo htmlspecialchars($test['name']); ?></span>
                                    <span class="test-status <?php echo $testStatus['class']; ?>">
                                        <?php echo $testStatus['text']; ?>
                                    </span>
                                </div>
                                <div class="card-description">
                                    <?php echo htmlspecialchars($test['description']); ?>
                                </div>
                                <div class="card-info">
                                    <div class="info-item">
                                        <i class="fas fa-list"></i>
                                        <span><?php echo $test['problem_count'] ?: 0; ?> Problems</span>
                                    </div>
                                    <div class="info-item">
                                        <i class="fas fa-users"></i>
                                        <span><?php echo $test['participants'] ?: 0; ?> Participants</span>
                                    </div>
                                    <div class="info-item">
                                        <i class="fas fa-calendar"></i>
                                        <span><?php echo date('M j, Y', strtotime($test['start_time'])); ?></span>
                                    </div>
                                </div>
                                <div class="card-actions">
                                    <a href="edit_test.php?id=<?php echo $test['id']; ?>" class="btn btn-secondary" style="font-size: 0.8rem; padding: 6px 12px;">
                                        <i class="fas fa-edit"></i>
                                        Edit
                                    </a>
                                    <a href="test_problems.php?test_id=<?php echo $test['id']; ?>" class="btn btn-primary" style="font-size: 0.8rem; padding: 6px 12px;">
                                        <i class="fas fa-list"></i>
                                        Manage Problems
                                    </a>
                                    <a href="test_results.php?test_id=<?php echo $test['id']; ?>" class="btn btn-success" style="font-size: 0.8rem; padding: 6px 12px;">
                                        <i class="fas fa-chart-bar"></i>
                                        Results
                                    </a>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="fas fa-clipboard-list"></i>
                                <h3>No Tests Created</h3>
                                <p>Create your first test to get started!</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Recent Problems -->
                <div class="section">
                    <div class="section-header">
                        <h2><i class="fas fa-code"></i> Recent Problems</h2>
                        <a href="add_problem.php" class="btn btn-success" style="font-size: 0.9rem; padding: 8px 16px;">
                            <i class="fas fa-plus"></i>
                            New Problem
                        </a>
                    </div>
                    <div class="section-content">
                        <?php if (!empty($recentProblems)): ?>
                            <?php foreach ($recentProblems as $problem): ?>
                            <div class="problem-card">
                                <div class="card-title">
                                    <span><?php echo htmlspecialchars($problem['title']); ?></span>
                                    <?php echo getDifficultyBadge($problem['difficulty']); ?>
                                </div>
                                <div class="card-info">
                                    <div class="info-item">
                                        <i class="fas fa-clipboard-list"></i>
                                        <span><?php echo htmlspecialchars($problem['test_name']) ?: 'No Test'; ?></span>
                                    </div>
                                    <div class="info-item">
                                        <i class="fas fa-paper-plane"></i>
                                        <span><?php echo $problem['submission_count']; ?> Submissions</span>
                                    </div>
                                    <div class="info-item">
                                        <i class="fas fa-check-circle"></i>
                                        <span><?php echo $problem['accepted_count']; ?> Accepted</span>
                                    </div>
                                    <div class="info-item">
                                        <i class="fas fa-calendar"></i>
                                        <span><?php echo date('M j, Y', strtotime($problem['created_at'])); ?></span>
                                    </div>
                                </div>
                                <div class="card-actions">
                                    <a href="edit_problem.php?id=<?php echo $problem['id']; ?>" class="btn btn-secondary" style="font-size: 0.8rem; padding: 6px 12px;">
                                        <i class="fas fa-edit"></i>
                                        Edit
                                    </a>
                                    <a href="view_problem.php?id=<?php echo $problem['id']; ?>" class="btn btn-primary" style="font-size: 0.8rem; padding: 6px 12px;">
                                        <i class="fas fa-eye"></i>
                                        View
                                    </a>
                                    <a href="problem_submissions.php?problem_id=<?php echo $problem['id']; ?>" class="btn btn-success" style="font-size: 0.8rem; padding: 6px 12px;">
                                        <i class="fas fa-list"></i>
                                        Submissions
                                    </a>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="fas fa-code"></i>
                                <h3>No Problems Created</h3>
                                <p>Add your first coding problem!</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="sidebar">
                <!-- Recent Submissions -->
                <div class="section">
                    <div class="section-header">
                        <h2><i class="fas fa-paper-plane"></i> Recent Submissions</h2>
                    </div>
                    <div class="section-content">
                        <?php if (!empty($recentSubmissions)): ?>
                            <?php foreach ($recentSubmissions as $submission): ?>
                            <div class="submission-item">
                                <div class="submission-header">
                                    <div class="submission-title">
                                        <?php echo htmlspecialchars($submission['problem_title']); ?>
                                    </div>
                                    <?php echo getStatusBadge($submission['status']); ?>
                                </div>
                                <div class="submission-details">
                                    <span><i class="fas fa-user"></i> <?php echo htmlspecialchars($submission['user_name']); ?></span>
                                    <span><i class="fas fa-id-badge"></i> <?php echo htmlspecialchars($submission['roll_no']); ?></span>
                                    <?php echo getLanguageBadge($submission['language']); ?>
                                    <span><i class="fas fa-star"></i> <?php echo $submission['score']; ?>%</span>
                                    <span><i class="fas fa-clock"></i> <?php echo date('M j, g:i A', strtotime($submission['created_at'])); ?></span>
                                </div>
                            </div>
                            <?php endforeach; ?>
                            <div style="padding: 15px; text-align: center;">
                                <a href="all_submissions.php" class="btn btn-secondary" style="font-size: 0.9rem;">
                                    <i class="fas fa-list"></i>
                                    View All Submissions
                                </a>
                            </div>
                        <?php else: ?>
                            <div class="empty-state" style="padding: 30px;">
                                <i class="fas fa-paper-plane" style="font-size: 2rem;"></i>
                                <p>No submissions yet</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Top Performers -->
                <div class="section">
                    <div class="section-header">
                        <h2><i class="fas fa-trophy"></i> Top Performers</h2>
                    </div>
                    <div class="section-content">
                        <?php if (!empty($topPerformers)): ?>
                            <?php foreach ($topPerformers as $index => $performer): ?>
                            <div class="performer-item">
                                <div class="performer-info">
                                    <h4>
                                        <?php if ($index < 3): ?>
                                            <i class="fas fa-medal" style="color: <?php echo $index === 0 ? '#ffd700' : ($index === 1 ? '#c0c0c0' : '#cd7f32'); ?>"></i>
                                        <?php endif; ?>
                                        <?php echo htmlspecialchars($performer['name']); ?>
                                    </h4>
                                    <p>Roll No: <?php echo htmlspecialchars($performer['roll_no']); ?></p>
                                </div>
                                <div class="performer-stats">
                                    <div class="score"><?php echo $performer['accepted_submissions']; ?></div>
                                    <div class="details">
                                        <?php echo $performer['problems_solved']; ?> problems solved<br>
                                        <?php echo round($performer['avg_score'], 1); ?>% avg score
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                            <div style="padding: 15px; text-align: center;">
                                <a href="leaderboard.php" class="btn btn-secondary" style="font-size: 0.9rem;">
                                    <i class="fas fa-trophy"></i>
                                    Full Leaderboard
                                </a>
                            </div>
                        <?php else: ?>
                            <div class="empty-state" style="padding: 30px;">
                                <i class="fas fa-trophy" style="font-size: 2rem;"></i>
                                <p>No student data yet</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- System Status -->
        <div class="section" style="margin-bottom: 20px;">
            <div class="section-header">
                <h2><i class="fas fa-server"></i> System Overview</h2>
                <div style="display: flex; gap: 10px;">
                    <a href="backup_database.php" class="btn btn-secondary" style="font-size: 0.9rem; padding: 8px 16px;">
                        <i class="fas fa-download"></i>
                        Backup Data
                    </a>
                    <a href="system_logs.php" class="btn btn-primary" style="font-size: 0.9rem; padding: 8px 16px;">
                        <i class="fas fa-list-alt"></i>
                        System Logs
                    </a>
                </div>
            </div>
            <div style="padding: 25px;">
                <div class="stats-grid" style="margin-bottom: 0;">
                    <div class="stat-card" style="background: rgba(16, 185, 129, 0.2);">
                        <div class="icon"><i class="fas fa-database"></i></div>
                        <div class="number">Online</div>
                        <div class="label">Database Status</div>
                    </div>
                    <div class="stat-card" style="background: rgba(59, 130, 246, 0.2);">
                        <div class="icon"><i class="fas fa-memory"></i></div>
                        <div class="number"><?php echo round(memory_get_usage(true) / 1024 / 1024, 2); ?>MB</div>
                        <div class="label">Memory Usage</div>
                    </div>
                    <div class="stat-card" style="background: rgba(245, 158, 11, 0.2);">
                        <div class="icon"><i class="fas fa-clock"></i></div>
                        <div class="number"><?php echo date('H:i'); ?></div>
                        <div class="label">Server Time</div>
                    </div>
                    <div class="stat-card" style="background: rgba(139, 92, 246, 0.2);">
                        <div class="icon"><i class="fas fa-code"></i></div>
                        <div class="number">v2.1.0</div>
                        <div class="label">CodeHub Version</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Add loading states to buttons
            const buttons = document.querySelectorAll('.btn');
            buttons.forEach(button => {
                button.addEventListener('click', function(e) {
                    if (this.href && !this.href.includes('logout.php')) {
                        const icon = this.querySelector('i');
                        if (icon && !icon.classList.contains('fa-spinner')) {
                            icon.className = 'fas fa-spinner loading';
                        }
                    }
                });
            });

            // Real-time clock update
            function updateClock() {
                const now = new Date();
                const timeElement = document.querySelector('.stat-card .number:contains("' + now.getHours().toString().padStart(2, '0') + '")');
                if (timeElement) {
                    timeElement.textContent = now.getHours().toString().padStart(2, '0') + ':' + now.getMinutes().toString().padStart(2, '0');
                }
            }
            setInterval(updateClock, 60000);

            // Smooth scroll for anchor links
            document.querySelectorAll('a[href^="#"]').forEach(anchor => {
                anchor.addEventListener('click', function (e) {
                    e.preventDefault();
                    const target = document.querySelector(this.getAttribute('href'));
                    if (target) {
                        target.scrollIntoView({
                            behavior: 'smooth',
                            block: 'start'
                        });
                    }
                });
            });

            // Auto-refresh submissions every 30 seconds
            let refreshTimer = setTimeout(() => {
                // Only refresh if user is still active (not idle)
                if (document.visibilityState === 'visible') {
                    const submissionsSection = document.querySelector('.section-content');
                    if (submissionsSection) {
                        // Add a subtle loading indicator
                        const loadingIndicator = document.createElement('div');
                        loadingIndicator.innerHTML = '<i class="fas fa-spinner loading"></i>';
                        loadingIndicator.style.cssText = 'position: absolute; top: 10px; right: 10px; color: rgba(255,255,255,0.6);';
                        document.querySelector('.section').style.position = 'relative';
                        document.querySelector('.section').appendChild(loadingIndicator);
                        
                        // Refresh the page after a short delay
                        setTimeout(() => {
                            window.location.reload();
                        }, 1000);
                    }
                }
            }, 30000);

            // Clear refresh timer if user navigates away
            window.addEventListener('beforeunload', () => {
                clearTimeout(refreshTimer);
            });

            // Add click animations to cards
            const cards = document.querySelectorAll('.stat-card, .quick-action-card');
            cards.forEach(card => {
                card.addEventListener('click', function(e) {
                    this.style.transform = 'scale(0.95)';
                    setTimeout(() => {
                        this.style.transform = '';
                    }, 150);
                });
            });
        });
    </script>
</body>
</html>