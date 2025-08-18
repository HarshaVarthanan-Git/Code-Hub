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

// Get filter parameters
$selected_test = $_GET['test_id'] ?? '';
$selected_status = $_GET['status'] ?? '';
$search_query = $_GET['search'] ?? '';

// Fetch all tests for filter dropdown
$testsQuery = "SELECT id, name FROM tests ORDER BY name";
$testsStmt = $pdo->prepare($testsQuery);
$testsStmt->execute();
$tests = $testsStmt->fetchAll(PDO::FETCH_ASSOC);

// Build main query with filters
$whereConditions = [];
$params = [];

if ($selected_test) {
    $whereConditions[] = "t.id = ?";
    $params[] = $selected_test;
}

if ($selected_status) {
    $whereConditions[] = "s.status = ?";
    $params[] = $selected_status;
}

if ($search_query) {
    $whereConditions[] = "(u.name LIKE ? OR u.roll_no LIKE ? OR p.title LIKE ?)";
    $searchTerm = "%{$search_query}%";
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
}

$whereClause = !empty($whereConditions) ? 'WHERE ' . implode(' AND ', $whereConditions) : '';

// Fetch results with filters
$resultsQuery = "
    SELECT s.*, u.name as user_name, u.roll_no, u.email, 
           p.title as problem_title, p.difficulty,
           t.name as test_name, t.start_time, t.end_time
    FROM submissions s
    JOIN users u ON s.user_id = u.id
    JOIN problems p ON s.problem_id = p.id
    LEFT JOIN tests t ON p.test_id = t.id
    {$whereClause}
    ORDER BY s.created_at DESC
    LIMIT 1000
";

$resultsStmt = $pdo->prepare($resultsQuery);
$resultsStmt->execute($params);
$results = $resultsStmt->fetchAll(PDO::FETCH_ASSOC);

// Get summary statistics
$statsQuery = "
    SELECT 
        COUNT(*) as total_submissions,
        COUNT(DISTINCT s.user_id) as unique_students,
        COUNT(DISTINCT s.problem_id) as unique_problems,
        COUNT(CASE WHEN s.status = 'Accepted' THEN 1 END) as accepted_submissions,
        AVG(s.score) as avg_score,
        MAX(s.score) as max_score,
        MIN(s.score) as min_score
    FROM submissions s
    JOIN users u ON s.user_id = u.id
    JOIN problems p ON s.problem_id = p.id
    LEFT JOIN tests t ON p.test_id = t.id
    {$whereClause}
";

$statsStmt = $pdo->prepare($statsQuery);
$statsStmt->execute($params);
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
    return "<span class='status-badge {$class}'>{$status}</span>";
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
    return "<span class='lang-badge' style='background-color: {$color}'>{$language}</span>";
}

function getDifficultyBadge($difficulty) {
    $colors = [
        'Easy' => '#10b981',
        'Medium' => '#f59e0b',
        'Hard' => '#ef4444'
    ];
    
    $color = $colors[$difficulty] ?? '#6b7280';
    return "<span class='difficulty-badge' style='background-color: {$color}'>{$difficulty}</span>";
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View Results - CodeHub</title>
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

        .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(0,0,0,0.2);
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

        .filters-section {
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 20px;
            padding: 25px;
            margin-bottom: 30px;
        }

        .filters-header {
            color: white;
            font-size: 1.3rem;
            font-weight: 700;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 10px;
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

        .filter-actions {
            display: flex;
            gap: 15px;
            justify-content: flex-end;
        }

        .results-section {
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 20px;
            overflow: hidden;
        }

        .results-header {
            padding: 25px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.2);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .results-header h2 {
            color: white;
            font-size: 1.5rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .results-table-container {
            overflow-x: auto;
        }

        .results-table {
            width: 100%;
            border-collapse: collapse;
        }

        .results-table th {
            background: rgba(255, 255, 255, 0.1);
            color: white;
            font-weight: 600;
            padding: 15px 20px;
            text-align: left;
            border-bottom: 1px solid rgba(255, 255, 255, 0.2);
            font-size: 0.9rem;
            white-space: nowrap;
        }

        .results-table td {
            padding: 15px 20px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
            color: rgba(255, 255, 255, 0.9);
            font-size: 0.9rem;
        }

        .results-table tr:hover {
            background: rgba(255, 255, 255, 0.05);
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

        .score-badge {
            padding: 4px 8px;
            border-radius: 8px;
            font-size: 0.8rem;
            font-weight: 600;
            color: white;
        }

        .score-high { background: #10b981; }
        .score-medium { background: #f59e0b; }
        .score-low { background: #ef4444; }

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

        .empty-state h3 {
            color: white;
            font-size: 1.5rem;
            margin-bottom: 10px;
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

            .filter-actions {
                flex-direction: column;
            }

            .results-table-container {
                font-size: 0.8rem;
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
            <h1><i class="fas fa-chart-bar"></i> Results & Analytics</h1>
            <div style="display: flex; gap: 15px;">
                <a href="export_results.php<?php echo !empty($_GET) ? '?' . http_build_query($_GET) : ''; ?>" 
                   class="btn btn-success">
                    <i class="fas fa-download"></i>
                    Export Excel
                </a>
                <a href="admin_dashboard.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i>
                    Dashboard
                </a>
            </div>
        </div>

        <!-- Statistics -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="icon"><i class="fas fa-paper-plane"></i></div>
                <div class="number"><?php echo number_format($stats['total_submissions'] ?? 0); ?></div>
                <div class="label">Total Submissions</div>
            </div>
            <div class="stat-card">
                <div class="icon"><i class="fas fa-users"></i></div>
                <div class="number"><?php echo number_format($stats['unique_students'] ?? 0); ?></div>
                <div class="label">Students Participated</div>
            </div>
            <div class="stat-card">
                <div class="icon"><i class="fas fa-code"></i></div>
                <div class="number"><?php echo number_format($stats['unique_problems'] ?? 0); ?></div>
                <div class="label">Problems Attempted</div>
            </div>
            <div class="stat-card">
                <div class="icon"><i class="fas fa-check-circle"></i></div>
                <div class="number"><?php echo number_format($stats['accepted_submissions'] ?? 0); ?></div>
                <div class="label">Accepted Solutions</div>
            </div>
            <div class="stat-card">
                <div class="icon"><i class="fas fa-percentage"></i></div>
                <div class="number"><?php echo $stats['total_submissions'] > 0 ? round(($stats['accepted_submissions'] / $stats['total_submissions']) * 100, 1) : 0; ?>%</div>
                <div class="label">Success Rate</div>
            </div>
            <div class="stat-card">
                <div class="icon"><i class="fas fa-chart-line"></i></div>
                <div class="number"><?php echo $stats['avg_score'] ? round($stats['avg_score'], 1) : 0; ?>%</div>
                <div class="label">Average Score</div>
            </div>
        </div>

        <!-- Filters -->
        <div class="filters-section">
            <div class="filters-header">
                <i class="fas fa-filter"></i> Filter Results
            </div>
            <form method="GET" id="filterForm">
                <div class="filters-grid">
                    <div class="filter-group">
                        <label for="test_id">Test</label>
                        <select id="test_id" name="test_id" class="form-control">
                            <option value="">-- All Tests --</option>
                            <?php foreach ($tests as $test): ?>
                                <option value="<?php echo $test['id']; ?>" 
                                        <?php echo ($selected_test == $test['id']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($test['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label for="status">Status</label>
                        <select id="status" name="status" class="form-control">
                            <option value="">-- All Statuses --</option>
                            <option value="Accepted" <?php echo ($selected_status === 'Accepted') ? 'selected' : ''; ?>>Accepted</option>
                            <option value="Wrong Answer" <?php echo ($selected_status === 'Wrong Answer') ? 'selected' : ''; ?>>Wrong Answer</option>
                            <option value="Runtime Error" <?php echo ($selected_status === 'Runtime Error') ? 'selected' : ''; ?>>Runtime Error</option>
                            <option value="Compilation Error" <?php echo ($selected_status === 'Compilation Error') ? 'selected' : ''; ?>>Compilation Error</option>
                            <option value="Time Limit" <?php echo ($selected_status === 'Time Limit') ? 'selected' : ''; ?>>Time Limit</option>
                            <option value="Pending" <?php echo ($selected_status === 'Pending') ? 'selected' : ''; ?>>Pending</option>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label for="search">Search</label>
                        <input type="text" id="search" name="search" class="form-control" 
                               placeholder="Student name, roll no, or problem title"
                               value="<?php echo htmlspecialchars($search_query); ?>">
                    </div>
                </div>

                <div class="filter-actions">
                    <a href="view_results.php" class="btn btn-secondary">
                        <i class="fas fa-times"></i>
                        Clear Filters
                    </a>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-search"></i>
                        Apply Filters
                    </button>
                </div>
            </form>
        </div>

        <!-- Results Table -->
        <div class="results-section">
            <div class="results-header">
                <h2><i class="fas fa-list"></i> Submission Results</h2>
                <span style="color: rgba(255,255,255,0.8); font-size: 0.9rem;">
                    Showing <?php echo number_format(count($results)); ?> results
                </span>
            </div>

            <?php if (!empty($results)): ?>
            <div class="results-table-container">
                <table class="results-table">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Roll No</th>
                            <th>Problem</th>
                            <th>Test</th>
                            <th>Language</th>
                            <th>Status</th>
                            <th>Score</th>
                            <th>Time</th>
                            <th>Memory</th>
                            <th>Submitted</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($results as $result): ?>
                        <tr>
                            <td>
                                <strong style="color: white;"><?php echo htmlspecialchars($result['user_name']); ?></strong>
                            </td>
                            <td><?php echo htmlspecialchars($result['roll_no']); ?></td>
                            <td>
                                <div style="display: flex; align-items: center; gap: 8px;">
                                    <?php echo htmlspecialchars($result['problem_title']); ?>
                                    <?php echo getDifficultyBadge($result['difficulty']); ?>
                                </div>
                            </td>
                            <td><?php echo $result['test_name'] ? htmlspecialchars($result['test_name']) : '<em>Practice</em>'; ?></td>
                            <td><?php echo getLanguageBadge($result['language']); ?></td>
                            <td><?php echo getStatusBadge($result['status']); ?></td>
                            <td>
                                <?php
                                $score = $result['score'];
                                $scoreClass = $score >= 80 ? 'score-high' : ($score >= 50 ? 'score-medium' : 'score-low');
                                echo "<span class='score-badge {$scoreClass}'>{$score}%</span>";
                                ?>
                            </td>
                            <td><?php echo $result['exec_time_ms'] ? $result['exec_time_ms'] . 'ms' : '-'; ?></td>
                            <td><?php echo $result['memory_kb'] ? round($result['memory_kb']/1024, 1) . 'MB' : '-'; ?></td>
                            <td><?php echo date('M j, g:i A', strtotime($result['created_at'])); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="empty-state">
                <i class="fas fa-search"></i>
                <h3>No Results Found</h3>
                <p>No submissions match your current filters. Try adjusting your search criteria.</p>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const form = document.getElementById('filterForm');
            
            // Auto-submit on filter change
            const filterElements = form.querySelectorAll('select');
            filterElements.forEach(element => {
                element.addEventListener('change', function() {
                    // Add loading state
                    const submitBtn = form.querySelector('button[type="submit"]');
                    const icon = submitBtn.querySelector('i');
                    if (icon) {
                        icon.className = 'fas fa-spinner loading';
                    }
                    submitBtn.disabled = true;
                    
                    // Submit form
                    form.submit();
                });
            });

            // Handle search input with debounce
            const searchInput = document.getElementById('search');
            let searchTimeout;
            
            searchInput.addEventListener('input', function() {
                clearTimeout(searchTimeout);
                searchTimeout = setTimeout(() => {
                    if (this.value.length >= 3 || this.value.length === 0) {
                        form.submit();
                    }
                }, 500);
            });

            // Export button loading state
            const exportBtn = document.querySelector('a[href*="export_results"]');
            if (exportBtn) {
                exportBtn.addEventListener('click', function() {
                    const icon = this.querySelector('i');
                    if (icon) {
                        icon.className = 'fas fa-spinner loading';
                    }
                    
                    // Reset after 3 seconds
                    setTimeout(() => {
                        if (icon) {
                            icon.className = 'fas fa-download';
                        }
                    }, 3000);
                });
            }

            // Table row click to view details (future enhancement)
            const tableRows = document.querySelectorAll('.results-table tbody tr');
            tableRows.forEach(row => {
                row.style.cursor = 'pointer';
                row.addEventListener('click', function() {
                    // Future: Navigate to submission details
                    console.log('Row clicked - could navigate to submission details');
                });
            });

            // Real-time stats update every 30 seconds
            setInterval(() => {
                if (document.visibilityState === 'visible') {
                    // Could implement AJAX refresh for stats
                    console.log('Stats refresh interval (implement if needed)');
                }
            }, 30000);
        });
    </script>
</body>
</html>