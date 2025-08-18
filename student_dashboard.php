<?php
session_start();

// Check if user is logged in and is a student
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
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

$user_id = $_SESSION['user_id'];
$current_time = date('Y-m-d H:i:s');

// Fetch active tests for the student
$activeTestsQuery = "
    SELECT t.*, 
           COUNT(p.id) as problem_count,
           (SELECT COUNT(*) FROM submissions s 
            JOIN problems pr ON s.problem_id = pr.id 
            WHERE s.user_id = ? AND pr.test_id = t.id) as attempted_problems
    FROM tests t 
    LEFT JOIN problems p ON t.id = p.test_id
    WHERE t.start_time <= ? AND t.end_time >= ?
    GROUP BY t.id
    ORDER BY t.end_time ASC
";
$activeTestsStmt = $pdo->prepare($activeTestsQuery);
$activeTestsStmt->execute([$user_id, $current_time, $current_time]);
$activeTests = $activeTestsStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch upcoming tests
$upcomingTestsQuery = "
    SELECT t.*, COUNT(p.id) as problem_count
    FROM tests t 
    LEFT JOIN problems p ON t.id = p.test_id
    WHERE t.start_time > ?
    GROUP BY t.id
    ORDER BY t.start_time ASC
    LIMIT 5
";
$upcomingTestsStmt = $pdo->prepare($upcomingTestsQuery);
$upcomingTestsStmt->execute([$current_time]);
$upcomingTests = $upcomingTestsStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch completed tests
$completedTestsQuery = "
    SELECT t.*, 
           COUNT(p.id) as problem_count,
           COUNT(DISTINCT s.problem_id) as attempted_problems,
           AVG(s.score) as avg_score
    FROM tests t 
    LEFT JOIN problems p ON t.id = p.test_id
    LEFT JOIN submissions s ON p.id = s.problem_id AND s.user_id = ?
    WHERE t.end_time < ?
    GROUP BY t.id
    ORDER BY t.end_time DESC
    LIMIT 10
";
$completedTestsStmt = $pdo->prepare($completedTestsQuery);
$completedTestsStmt->execute([$user_id, $current_time]);
$completedTests = $completedTestsStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch recent submissions
$recentSubmissionsQuery = "
    SELECT s.*, p.title as problem_title, t.name as test_name
    FROM submissions s
    JOIN problems p ON s.problem_id = p.id
    JOIN tests t ON p.test_id = t.id
    WHERE s.user_id = ?
    ORDER BY s.created_at DESC
    LIMIT 10
";
$recentSubmissionsStmt = $pdo->prepare($recentSubmissionsQuery);
$recentSubmissionsStmt->execute([$user_id]);
$recentSubmissions = $recentSubmissionsStmt->fetchAll(PDO::FETCH_ASSOC);

// Get student statistics
$statsQuery = "
    SELECT 
        COUNT(DISTINCT s.problem_id) as problems_attempted,
        COUNT(*) as total_submissions,
        AVG(s.score) as avg_score,
        COUNT(CASE WHEN s.status = 'Accepted' THEN 1 END) as accepted_submissions
    FROM submissions s
    WHERE s.user_id = ?
";
$statsStmt = $pdo->prepare($statsQuery);
$statsStmt->execute([$user_id]);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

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
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Dashboard - CodeHub</title>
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

        .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(0,0,0,0.2);
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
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
            grid-template-columns: 1fr 400px;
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
            justify-content: between;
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
        }

        .test-card {
            padding: 25px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
            transition: all 0.3s ease;
        }

        .test-card:last-child {
            border-bottom: none;
        }

        .test-card:hover {
            background: rgba(255, 255, 255, 0.1);
        }

        .test-title {
            color: white;
            font-size: 1.2rem;
            font-weight: 600;
            margin-bottom: 10px;
            display: flex;
            align-items: center;
            justify-content: between;
            gap: 15px;
        }

        .test-info {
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

        .test-description {
            color: rgba(255, 255, 255, 0.7);
            font-size: 0.9rem;
            margin: 10px 0;
            line-height: 1.5;
        }

        .test-actions {
            display: flex;
            gap: 10px;
            margin-top: 15px;
            flex-wrap: wrap;
        }

        .countdown-timer {
            background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);
            color: white;
            padding: 8px 16px;
            border-radius: 20px;
            font-weight: 600;
            font-size: 0.85rem;
            display: flex;
            align-items: center;
            gap: 5px;
            animation: pulse 2s infinite;
        }

        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.8; }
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

        .lang-badge {
            padding: 4px 8px;
            border-radius: 8px;
            font-size: 0.7rem;
            font-weight: 600;
            color: white;
            text-transform: uppercase;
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
            justify-content: between;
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

        .progress-bar {
            width: 100%;
            height: 8px;
            background: rgba(255, 255, 255, 0.2);
            border-radius: 4px;
            overflow: hidden;
            margin: 10px 0;
        }

        .progress-fill {
            height: 100%;
            background: linear-gradient(90deg, #10b981, #34d399);
            border-radius: 4px;
            transition: width 0.3s ease;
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

            .test-info {
                grid-template-columns: 1fr;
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
                <h1>Welcome back, <?php echo htmlspecialchars($_SESSION['name']); ?>! 👋</h1>
                <p>Ready to solve some challenging problems today?</p>
            </div>
            <div class="header-actions">
                <a href="profile.php" class="btn btn-secondary">
                    <i class="fas fa-user"></i>
                    Profile
                </a>
                <a href="logout.php" class="btn btn-primary">
                    <i class="fas fa-sign-out-alt"></i>
                    Logout
                </a>
            </div>
        </div>

        <!-- Statistics -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="icon"><i class="fas fa-code"></i></div>
                <div class="number"><?php echo $stats['problems_attempted'] ?: 0; ?></div>
                <div class="label">Problems Attempted</div>
            </div>
            <div class="stat-card">
                <div class="icon"><i class="fas fa-paper-plane"></i></div>
                <div class="number"><?php echo $stats['total_submissions'] ?: 0; ?></div>
                <div class="label">Total Submissions</div>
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
                <!-- Active Tests -->
                <?php if (!empty($activeTests)): ?>
                <div class="section">
                    <div class="section-header">
                        <h2><i class="fas fa-play-circle"></i> Active Tests</h2>
                    </div>
                    <div class="section-content">
                        <?php foreach ($activeTests as $test): ?>
                        <div class="test-card">
                            <div class="test-title">
                                <span><?php echo htmlspecialchars($test['name']); ?></span>
                                <div class="countdown-timer" data-endtime="<?php echo $test['end_time']; ?>">
                                    <i class="fas fa-clock"></i>
                                    <span class="countdown-text">Loading...</span>
                                </div>
                            </div>
                            <div class="test-description">
                                <?php echo htmlspecialchars($test['description']); ?>
                            </div>
                            <div class="test-info">
                                <div class="info-item">
                                    <i class="fas fa-list"></i>
                                    <span><?php echo $test['problem_count']; ?> Problems</span>
                                </div>
                                <div class="info-item">
                                    <i class="fas fa-check"></i>
                                    <span><?php echo $test['attempted_problems']; ?> Attempted</span>
                                </div>
                                <div class="info-item">
                                    <i class="fas fa-calendar"></i>
                                    <span>Ends: <?php echo date('M j, g:i A', strtotime($test['end_time'])); ?></span>
                                </div>
                            </div>
                            <div class="progress-bar">
                                <div class="progress-fill" style="width: <?php echo $test['problem_count'] > 0 ? ($test['attempted_problems'] / $test['problem_count']) * 100 : 0; ?>%"></div>
                            </div>
                            <div class="test-actions">
                                <a href="test.php?id=<?php echo $test['id']; ?>" class="btn btn-primary">
                                    <i class="fas fa-play"></i>
                                    Continue Test
                                </a>
                                <a href="problems.php?test_id=<?php echo $test['id']; ?>" class="btn btn-secondary">
                                    <i class="fas fa-list"></i>
                                    View Problems
                                </a>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Upcoming Tests -->
                <?php if (!empty($upcomingTests)): ?>
                <div class="section">
                    <div class="section-header">
                        <h2><i class="fas fa-calendar-alt"></i> Upcoming Tests</h2>
                    </div>
                    <div class="section-content">
                        <?php foreach ($upcomingTests as $test): ?>
                        <div class="test-card">
                            <div class="test-title">
                                <span><?php echo htmlspecialchars($test['name']); ?></span>
                                <span class="countdown-timer" style="background: linear-gradient(135deg, #3b82f6 0%, #1d4ed8 100%);">
                                    <i class="fas fa-hourglass-start"></i>
                                    Upcoming
                                </span>
                            </div>
                            <div class="test-description">
                                <?php echo htmlspecialchars($test['description']); ?>
                            </div>
                            <div class="test-info">
                                <div class="info-item">
                                    <i class="fas fa-list"></i>
                                    <span><?php echo $test['problem_count']; ?> Problems</span>
                                </div>
                                <div class="info-item">
                                    <i class="fas fa-calendar-plus"></i>
                                    <span>Starts: <?php echo date('M j, g:i A', strtotime($test['start_time'])); ?></span>
                                </div>
                                <div class="info-item">
                                    <i class="fas fa-calendar-check"></i>
                                    <span>Ends: <?php echo date('M j, g:i A', strtotime($test['end_time'])); ?></span>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Completed Tests -->
                <?php if (!empty($completedTests)): ?>
                <div class="section">
                    <div class="section-header">
                        <h2><i class="fas fa-history"></i> Completed Tests</h2>
                    </div>
                    <div class="section-content">
                        <?php foreach ($completedTests as $test): ?>
                        <div class="test-card">
                            <div class="test-title">
                                <span><?php echo htmlspecialchars($test['name']); ?></span>
                                <span class="countdown-timer" style="background: linear-gradient(135deg, #10b981 0%, #059669 100%); animation: none;">
                                    <i class="fas fa-check-circle"></i>
                                    Completed
                                </span>
                            </div>
                            <div class="test-info">
                                <div class="info-item">
                                    <i class="fas fa-list"></i>
                                    <span><?php echo $test['problem_count']; ?> Problems</span>
                                </div>
                                <div class="info-item">
                                    <i class="fas fa-check"></i>
                                    <span><?php echo $test['attempted_problems']; ?> Attempted</span>
                                </div>
                                <div class="info-item">
                                    <i class="fas fa-star"></i>
                                    <span>Score: <?php echo $test['avg_score'] ? round($test['avg_score'], 1) : 0; ?>%</span>
                                </div>
                            </div>
                            <div class="test-actions">
                                <a href="test_results.php?id=<?php echo $test['id']; ?>" class="btn btn-secondary">
                                    <i class="fas fa-chart-bar"></i>
                                    View Results
                                </a>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (empty($activeTests) && empty($upcomingTests) && empty($completedTests)): ?>
                <div class="section">
                    <div class="empty-state">
                        <i class="fas fa-code"></i>
                        <h3>No Tests Available</h3>
                        <p>Check back later for new coding challenges!</p>
                    </div>
                </div>
                <?php endif; ?>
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
                                    <?php echo getLanguageBadge($submission['language']); ?>
                                    <span><i class="fas fa-star"></i> <?php echo $submission['score']; ?>%</span>
                                    <span><i class="fas fa-clock"></i> <?php echo date('M j, g:i A', strtotime($submission['created_at'])); ?></span>
                                </div>
                            </div>
                            <?php endforeach; ?>
                            <div style="padding: 15px; text-align: center;">
                                <a href="submissions.php" class="btn btn-secondary" style="font-size: 0.9rem;">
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
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Initialize countdown timers
            const countdownElements = document.querySelectorAll('.countdown-timer[data-endtime]');
            
            countdownElements.forEach(element => {
                const endTime = new Date(element.dataset.endtime).getTime();
                const countdownText = element.querySelector('.countdown-text');
                
                function updateCountdown() {
                    const now = new Date().getTime();
                    const distance = endTime - now;
                    
                    if (distance > 0) {
                        const hours = Math.floor(distance / (1000 * 60 * 60));
                        const minutes = Math.floor((distance % (1000 * 60 * 60)) / (1000 * 60));
                        const seconds = Math.floor((distance % (1000 * 60)) / 1000);
                        
                        countdownText.textContent = `${hours}h ${minutes}m ${seconds}s`;
                    } else {
                        countdownText.textContent = 'Expired';
                        element.style.background = 'linear-gradient(135deg, #6b7280 0%, #4b5563 100%)';
                        element.style.animation = 'none';
                    }
                }
                
                updateCountdown();
                setInterval(updateCountdown, 1000);
            });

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

            // Auto-refresh every 30 seconds to keep data current
            setTimeout(() => {
                window.location.reload();
            }, 30000);
        });
    </script>
</body>
</html>