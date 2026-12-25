<?php
session_start();
require_once __DIR__ . '/lib/csrf.php';
requireCsrf();

// Check if user is logged in and is a student
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    header('Location: index.php');
    exit();
}

require_once __DIR__ . '/config.php';

$user_id = $_SESSION['user_id'];
$test_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$current_time = date('Y-m-d H:i:s');

// Handle malpractice warning tracking
if (!isset($_SESSION['warnings_' . $test_id])) {
    $_SESSION['warnings_' . $test_id] = 0;
}

// Handle AJAX requests for malpractice warnings
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_warning') {
    $_SESSION['warnings_' . $test_id]++;
    
    // Log malpractice attempt
    $logQuery = "INSERT INTO malpractice_logs (user_id, test_id, warning_type, timestamp) VALUES (?, ?, ?, NOW())";
    $logStmt = $pdo->prepare($logQuery);
    $logStmt->execute([$user_id, $test_id, $_POST['warning_type'] ?? 'unknown']);
    
    if ($_SESSION['warnings_' . $test_id] > 1) {
        // End test and calculate final score
        calculateFinalScore($pdo, $user_id, $test_id);
        
        $endTestQuery = "UPDATE user_tests SET status = 'terminated', end_reason = 'malpractice' WHERE user_id = ? AND test_id = ?";
        $endTestStmt = $pdo->prepare($endTestQuery);
        $endTestStmt->execute([$user_id, $test_id]);
        
        echo json_encode(['status' => 'terminated']);
        exit();
    }
    
    echo json_encode(['status' => 'warning', 'warnings' => $_SESSION['warnings_' . $test_id]]);
    exit();
}

// External API Services Configuration
class APIConfig {
    // Judge0 API Configuration
    const JUDGE0_URL = 'https://judge0-ce.p.rapidapi.com';
    public static function judge0Key(): string { return getenv('JUDGE0_API_KEY') ?: ''; }
    
    // HackerEarth API Configuration  
    const HACKEREARTH_URL = 'https://api.hackerearth.com/v4/partner/code-evaluation/submissions/';
    public static function hackerEarthSecret(): string { return getenv('HACKEREARTH_CLIENT_SECRET') ?: ''; }
    
    // Sphere Engine API Configuration
    const SPHERE_URL = 'https://sphere-engine.com/api/v4/compilers';
    const SPHERE_ACCESS_TOKEN = 'your-sphere-access-token';
}

// Judge0 API Service
class Judge0Service {
    private $apiUrl;
    private $apiKey;
    
    public function __construct() {
        $this->apiUrl = APIConfig::JUDGE0_URL;
        $this->apiKey = APIConfig::judge0Key();
    }
    
    private function getLanguageId($language) {
        $languageIds = [
            'python' => 71,     // Python 3.8.1
            'cpp' => 54,        // C++ (GCC 9.2.0)
            'java' => 62,       // Java (OpenJDK 13.0.1)
            'c' => 50,          // C (GCC 9.2.0)
            'javascript' => 63  // JavaScript (Node.js 12.14.0)
        ];
        
        return $languageIds[$language] ?? 71;
    }
    
    public function executeCode($code, $language, $input = '', $timeLimit = 5) {
        if ($this->apiKey === '') { throw new RuntimeException('Judge0 is not configured.'); }
        $submission = [
            'source_code' => base64_encode($code),
            'language_id' => $this->getLanguageId($language),
            'stdin' => base64_encode($input),
            'cpu_time_limit' => $timeLimit,
            'memory_limit' => 262144, // 256MB in KB
            'wall_time_limit' => $timeLimit + 2
        ];
        
        // Submit code for execution
        $token = $this->submitCode($submission);
        if (!$token) {
            throw new Exception("Failed to submit code to Judge0");
        }
        
        // Poll for results
        return $this->getResult($token);
    }
    
    private function submitCode($submission) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $this->apiUrl . '/submissions?base64_encoded=true',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($submission),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-RapidAPI-Key: ' . $this->apiKey,
                'X-RapidAPI-Host: judge0-ce.p.rapidapi.com'
            ],
            CURLOPT_TIMEOUT => 30
        ]);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($httpCode !== 201) {
            error_log("Judge0 submission failed: " . $response);
            return false;
        }
        
        $result = json_decode($response, true);
        return $result['token'] ?? false;
    }
    
    private function getResult($token) {
        $maxAttempts = 30; // Maximum 30 seconds wait
        $attempt = 0;
        
        do {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $this->apiUrl . '/submissions/' . rawurlencode($token) . '?base64_encoded=true',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => [
                    'X-RapidAPI-Key: ' . $this->apiKey,
                    'X-RapidAPI-Host: judge0-ce.p.rapidapi.com'
                ],
                CURLOPT_TIMEOUT => 10
            ]);
            
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            
            if ($httpCode !== 200) {
                throw new Exception("Failed to get result from Judge0");
            }
            
            $result = json_decode($response, true);
            
            // Status IDs: 1 = In Queue, 2 = Processing, 3 = Accepted, 4 = Wrong Answer, etc.
            if ($result['status']['id'] > 2) {
                return $result;
            }
            
            sleep(1);
            $attempt++;
            
        } while ($attempt < $maxAttempts);
        
        throw new Exception("Code execution timeout");
    }
}

// HackerEarth API Service (Fallback)
class HackerEarthService {
    private $apiUrl;
    private $clientSecret;
    
    public function __construct() {
        $this->apiUrl = APIConfig::HACKEREARTH_URL;
        $this->clientSecret = APIConfig::hackerEarthSecret();
    }
    
    private function mapLanguage($language) {
        $mapping = [
            'python' => 'PYTHON3',
            'cpp' => 'CPP17',
            'java' => 'JAVA8',
            'c' => 'C',
            'javascript' => 'JAVASCRIPT_NODE'
        ];
        
        return $mapping[$language] ?? 'PYTHON3';
    }
    
    public function executeCode($code, $language, $input = '') {
        if ($this->clientSecret === '') { throw new RuntimeException('HackerEarth is not configured.'); }
        $data = [
            'lang' => $this->mapLanguage($language),
            'source' => $code,
            'input' => $input,
            'time_limit' => 5,
            'memory_limit' => 262144
        ];
        
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $this->apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($data),
            CURLOPT_HTTPHEADER => [
                'client-secret: ' . $this->clientSecret
            ],
            CURLOPT_TIMEOUT => 30
        ]);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($httpCode !== 200) {
            throw new Exception("HackerEarth API request failed");
        }
        
        return json_decode($response, true);
    }
}

// Main Code Execution Service with Fallback Support
class CodeExecutionService {
    private $judge0;
    private $hackerearth;
    
    public function __construct() {
        $this->judge0 = new Judge0Service();
        $this->hackerearth = new HackerEarthService();
    }
    
    public function executeWithTestCases($code, $language, $testCases) {
        $result = [
            'status' => 'Pending',
            'score' => 0,
            'details' => [],
            'exec_time' => 0,
            'memory' => 0,
            'passed_cases' => 0,
            'total_cases' => count($testCases)
        ];
        
        try {
            $passed = 0;
            $total = count($testCases);
            $maxTime = 0;
            $maxMemory = 0;
            $allPassed = true;
            
            foreach ($testCases as $index => $testCase) {
                $caseResult = $this->runSingleTestCase($code, $language, $testCase, $index);
                
                $result['details'][] = $caseResult;
                $maxTime = max($maxTime, $caseResult['time']);
                $maxMemory = max($maxMemory, $caseResult['memory']);
                
                if ($caseResult['status'] === 'Passed') {
                    $passed++;
                } else {
                    $allPassed = false;
                }
            }
            
            $result['passed_cases'] = $passed;
            $result['score'] = $total > 0 ? round(($passed / $total) * 100) : 0;
            $result['exec_time'] = $maxTime;
            $result['memory'] = $maxMemory;
            
            if ($allPassed) {
                $result['status'] = 'Accepted';
            } else if ($passed > 0) {
                $result['status'] = 'Partially Accepted';
            } else {
                $result['status'] = 'Wrong Answer';
            }
            
        } catch (Exception $e) {
            $result['status'] = 'Runtime Error';
            $result['details'][] = [
                'type' => 'error',
                'error' => $e->getMessage(),
                'case_number' => 'N/A',
                'status' => 'Runtime Error'
            ];
        }
        
        return $result;
    }
    
    private function runSingleTestCase($code, $language, $testCase, $index) {
        $caseResult = [
            'case_number' => $index + 1,
            'input' => $testCase['input_data'],
            'expected' => trim($testCase['expected_output']),
            'actual' => '',
            'status' => 'Pending',
            'time' => 0,
            'memory' => 0,
            'error' => '',
            'points' => $testCase['points'] ?? 1
        ];
        
        try {
            // Try Judge0 first
            $apiResult = $this->executeWithFallback($code, $language, $testCase['input_data']);
            
            $caseResult['time'] = round(($apiResult['time'] ?? 0) * 1000); // Convert to ms
            $caseResult['memory'] = $apiResult['memory'] ?? 0;
            
            // Map API status to our status
            $statusMapping = [
                3 => 'Passed',      // Accepted
                4 => 'Wrong Answer', // Wrong Answer
                5 => 'Time Limit Exceeded',
                6 => 'Compilation Error',
                7 => 'Runtime Error (SIGSEGV)',
                8 => 'Runtime Error (SIGXFSZ)',
                9 => 'Runtime Error (SIGFPE)',
                10 => 'Runtime Error (SIGABRT)',
                11 => 'Runtime Error (NZEC)',
                12 => 'Runtime Error (Other)',
                13 => 'Internal Error',
                14 => 'Exec Format Error'
            ];
            
            $statusId = $apiResult['status']['id'] ?? 0;
            
            if ($statusId === 6) { // Compilation Error
                $caseResult['status'] = 'Compilation Error';
                $caseResult['error'] = base64_decode($apiResult['compile_output'] ?? '');
                $caseResult['actual'] = $caseResult['error'];
            } else if ($statusId === 5) { // Time Limit Exceeded
                $caseResult['status'] = 'Time Limit Exceeded';
                $caseResult['error'] = 'Execution time exceeded limit';
            } else if ($statusId >= 7 && $statusId <= 12) { // Runtime Errors
                $caseResult['status'] = 'Runtime Error';
                $caseResult['error'] = base64_decode($apiResult['stderr'] ?? '');
                $caseResult['actual'] = $caseResult['error'];
            } else if ($statusId === 3) { // Accepted - need to check output
                $caseResult['actual'] = trim(base64_decode($apiResult['stdout'] ?? ''));
                
                $expectedNorm = $this->normalizeOutput($caseResult['expected']);
                $actualNorm = $this->normalizeOutput($caseResult['actual']);
                
                if ($expectedNorm === $actualNorm) {
                    $caseResult['status'] = 'Passed';
                } else {
                    $caseResult['status'] = 'Wrong Answer';
                }
            } else {
                $caseResult['status'] = $statusMapping[$statusId] ?? 'Runtime Error';
                $caseResult['actual'] = trim(base64_decode($apiResult['stdout'] ?? ''));
                if (!empty($apiResult['stderr'])) {
                    $caseResult['error'] = base64_decode($apiResult['stderr']);
                }
            }
            
        } catch (Exception $e) {
            $caseResult['status'] = 'Runtime Error';
            $caseResult['error'] = $e->getMessage();
        }
        
        return $caseResult;
    }
    
    private function executeWithFallback($code, $language, $input) {
        $services = ['judge0', 'hackerearth'];
        
        foreach ($services as $service) {
            try {
                if ($service === 'judge0') {
                    return $this->judge0->executeCode($code, $language, $input);
                } else if ($service === 'hackerearth') {
                    $result = $this->hackerearth->executeCode($code, $language, $input);
                    // Convert HackerEarth response to Judge0 format
                    return $this->convertHackerEarthResponse($result);
                }
            } catch (Exception $e) {
                error_log("Service $service failed: " . $e->getMessage());
                continue;
            }
        }
        
        throw new Exception("All execution services failed");
    }
    
    private function convertHackerEarthResponse($heResult) {
        // Convert HackerEarth response format to Judge0 format for consistency
        $statusMapping = [
            'AC' => 3,      // Accepted
            'WA' => 4,      // Wrong Answer
            'TLE' => 5,     // Time Limit Exceeded
            'CE' => 6,      // Compilation Error
            'RE' => 11      // Runtime Error
        ];
        
        return [
            'status' => [
                'id' => $statusMapping[$heResult['result']['run_status']['status'] ?? 'RE'] ?? 11
            ],
            'stdout' => base64_encode($heResult['result']['run_status']['output'] ?? ''),
            'stderr' => base64_encode($heResult['result']['run_status']['stderr'] ?? ''),
            'compile_output' => base64_encode($heResult['result']['compile_status']['output'] ?? ''),
            'time' => ($heResult['result']['run_status']['time_used'] ?? 0) / 1000, // Convert to seconds
            'memory' => $heResult['result']['run_status']['memory_used'] ?? 0
        ];
    }
    
    private function normalizeOutput($output) {
        $output = trim($output);
        $output = preg_replace('/\r\n|\r/', "\n", $output);
        $output = preg_replace('/[ \t]+/', ' ', $output);
        $output = preg_replace('/\n+/', "\n", $output);
        return $output;
    }
}

// Handle code submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_code'])) {
    $problem_id = (int)$_POST['problem_id'];
    $language = $_POST['language'];
    $code = $_POST['code'];
    
    try {
        // Validate the selected problem against this active contest on the server.
        $allowed = $pdo->prepare('SELECT p.id FROM problems p JOIN tests t ON t.id = p.test_id WHERE p.id = ? AND t.id = ? AND t.start_time <= NOW() AND t.end_time >= NOW()');
        $allowed->execute([$problem_id, $test_id]);
        if (!$allowed->fetchColumn() || ($_SESSION['warnings_' . $test_id] ?? 0) > 1) {
            throw new RuntimeException('Submission is not allowed for this contest.');
        }
        // Insert submission record
        $submitQuery = "INSERT INTO submissions (user_id, problem_id, language, code, status, created_at) 
                       VALUES (?, ?, ?, ?, 'Pending', NOW())";
        $submitStmt = $pdo->prepare($submitQuery);
        $submitStmt->execute([$user_id, $problem_id, $language, $code]);
        
        $submission_id = $pdo->lastInsertId();
        
        // Get test cases for this problem
        $testCasesQuery = "SELECT * FROM test_cases WHERE problem_id = ? ORDER BY id";
        $testCasesStmt = $pdo->prepare($testCasesQuery);
        $testCasesStmt->execute([$problem_id]);
        $testCases = $testCasesStmt->fetchAll(PDO::FETCH_ASSOC);
        
        if (empty($testCases)) {
            throw new Exception("No test cases found for this problem");
        }
        
        // Execute code using external API
        $executionService = new CodeExecutionService();
        $result = $executionService->executeWithTestCases($code, $language, $testCases);
        
        // Update submission with results
        $updateQuery = "UPDATE submissions SET status = ?, score = ?, exec_time_ms = ?, memory_kb = ?, output_details = ? WHERE id = ?";
        $updateStmt = $pdo->prepare($updateQuery);
        $updateStmt->execute([
            $result['status'], 
            $result['score'], 
            $result['exec_time'] ?? null,
            $result['memory'] ?? null,
            json_encode($result['details']),
            $submission_id
        ]);
        
        $result_message = $result;
        
    } catch (Exception $e) {
        $error_message = "Error: " . $e->getMessage();
        
        // Update submission status to error
        if (isset($submission_id)) {
            $updateQuery = "UPDATE submissions SET status = 'Runtime Error', output_details = ? WHERE id = ?";
            $updateStmt = $pdo->prepare($updateQuery);
            $updateStmt->execute([json_encode(['error' => $e->getMessage()]), $submission_id]);
        }
    }
}

// Function to calculate final score for a user
function calculateFinalScore($pdo, $user_id, $test_id) {
    // Get all problems for this test
    $problemsQuery = "SELECT id FROM problems WHERE test_id = ?";
    $problemsStmt = $pdo->prepare($problemsQuery);
    $problemsStmt->execute([$test_id]);
    $problems = $problemsStmt->fetchAll(PDO::FETCH_ASSOC);
    
    $totalScore = 0;
    $totalProblems = count($problems);
    
    foreach ($problems as $problem) {
        // Get the best score for this problem
        $scoreQuery = "SELECT MAX(score) as best_score FROM submissions WHERE user_id = ? AND problem_id = ?";
        $scoreStmt = $pdo->prepare($scoreQuery);
        $scoreStmt->execute([$user_id, $problem['id']]);
        $result = $scoreStmt->fetch(PDO::FETCH_ASSOC);
        
        if ($result && $result['best_score'] !== null) {
            $totalScore += $result['best_score'];
        }
    }
    
    $finalScore = $totalProblems > 0 ? round($totalScore / $totalProblems, 2) : 0;
    
    // Store the final score
    $scoreQuery = "INSERT INTO user_test_scores (user_id, test_id, final_score, completed_at) 
                   VALUES (?, ?, ?, NOW()) 
                   ON DUPLICATE KEY UPDATE final_score = ?, completed_at = NOW()";
    $scoreStmt = $pdo->prepare($scoreQuery);
    $scoreStmt->execute([$user_id, $test_id, $finalScore, $finalScore]);
    
    return $finalScore;
}

// Rest of your existing code for fetching test, problems, etc.
$testQuery = "SELECT * FROM tests WHERE id = ? AND start_time <= ? AND end_time >= ?";
$testStmt = $pdo->prepare($testQuery);
$testStmt->execute([$test_id, $current_time, $current_time]);
$test = $testStmt->fetch(PDO::FETCH_ASSOC);

if (!$test) {
    header('Location: student_dashboard.php?error=test_not_available');
    exit();
}

// Fetch problems for this test
$problemsQuery = "SELECT * FROM problems WHERE test_id = ? ORDER BY id ASC";
$problemsStmt = $pdo->prepare($problemsQuery);
$problemsStmt->execute([$test_id]);
$problems = $problemsStmt->fetchAll(PDO::FETCH_ASSOC);

// Get current problem
$current_problem_index = isset($_GET['problem']) ? (int)$_GET['problem'] : 0;
$current_problem = isset($problems[$current_problem_index]) ? $problems[$current_problem_index] : null;

// Fetch test cases for current problem
$testCasesForDisplay = [];
if ($current_problem) {
    $testCasesQuery = "SELECT id, input_data, expected_output, points FROM test_cases WHERE problem_id = ? ORDER BY id";
    $testCasesStmt = $pdo->prepare($testCasesQuery);
    $testCasesStmt->execute([$current_problem['id']]);
    $testCasesForDisplay = $testCasesStmt->fetchAll(PDO::FETCH_ASSOC);
}

// Fetch user's submissions for this test
$submissionsQuery = "
    SELECT s.*, p.title as problem_title 
    FROM submissions s 
    JOIN problems p ON s.problem_id = p.id 
    WHERE s.user_id = ? AND p.test_id = ? 
    ORDER BY s.created_at DESC
";
$submissionsStmt = $pdo->prepare($submissionsQuery);
$submissionsStmt->execute([$user_id, $test_id]);
$user_submissions = $submissionsStmt->fetchAll(PDO::FETCH_ASSOC);

// Get submission status for each problem
$submission_status = [];
foreach ($problems as $problem) {
    $statusQuery = "
        SELECT status, score, MAX(created_at) as latest_submission 
        FROM submissions 
        WHERE user_id = ? AND problem_id = ? 
        GROUP BY problem_id
        ORDER BY created_at DESC 
        LIMIT 1
    ";
    $statusStmt = $pdo->prepare($statusQuery);
    $statusStmt->execute([$user_id, $problem['id']]);
    $status = $statusStmt->fetch(PDO::FETCH_ASSOC);
    $submission_status[$problem['id']] = $status;
}

function getStatusBadge($status) {
    if (!$status) return '<span class="status-badge status-not-attempted">Not Attempted</span>';
    
    $statusClasses = [
        'Accepted' => 'status-accepted',
        'Partially Accepted' => 'status-partial',
        'Wrong Answer' => 'status-wrong',
        'Runtime Error' => 'status-error',
        'Compilation Error' => 'status-compile',
        'Time Limit Exceeded' => 'status-tle',
        'Pending' => 'status-pending'
    ];
    
    $class = $statusClasses[$status['status']] ?? 'status-pending';
    return "<span class='status-badge $class'>{$status['status']} ({$status['score']}%)</span>";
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

function truncateText($text, $length = 50) {
    return strlen($text) > $length ? substr($text, 0, $length) . '...' : $text;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($test['name']); ?> - CodeHub</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/theme/monokai.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/theme/material-darker.min.css" rel="stylesheet">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/clike/clike.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/python/python.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/javascript/javascript.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/addon/edit/matchbrackets.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/addon/edit/closebrackets.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/addon/fold/foldcode.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/addon/fold/foldgutter.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/addon/fold/brace-fold.min.js"></script>
    
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap');
        @import url('https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600&display=swap');

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', sans-serif;
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 25%, #334155 50%, #475569 75%, #64748b 100%);
            background-attachment: fixed;
            color: #e2e8f0;
            min-height: 100vh;
            overflow: hidden;
        }

        /* API Status Indicator */
        .api-status {
            position: fixed;
            top: 60px;
            right: 20px;
            background: rgba(16, 185, 129, 0.9);
            color: white;
            padding: 8px 12px;
            border-radius: 6px;
            font-size: 0.8rem;
            font-weight: 600;
            z-index: 1000;
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .api-status.error {
            background: rgba(239, 68, 68, 0.9);
        }

        .api-status.warning {
            background: rgba(245, 158, 11, 0.9);
        }

        .api-status i {
            animation: spin 2s linear infinite;
        }

        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }

        /* Enhanced submit button with API status */
        .submit-btn {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            color: white;
            border: none;
            padding: 12px 24px;
            border-radius: 8px;
            font-weight: 600;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 8px;
            transition: all 0.3s ease;
            font-size: 0.9rem;
            position: relative;
            overflow: hidden;
        }

        .submit-btn:hover:not(:disabled) {
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(16, 185, 129, 0.4);
        }

        .submit-btn:disabled {
            background: #6b7280;
            cursor: not-allowed;
        }

        .submit-btn.processing {
            background: linear-gradient(135deg, #3b82f6 0%, #1d4ed8 100%);
        }

        .submit-btn.processing::after {
            content: '';
            position: absolute;
            top: 0;
            left: -100%;
            width: 100%;
            height: 100%;
            background: linear-gradient(90deg, transparent, rgba(255,255,255,0.2), transparent);
            animation: shimmer 2s infinite;
        }

        @keyframes shimmer {
            0% { left: -100%; }
            100% { left: 100%; }
        }

        /* Enhanced Code Editor Styles */
        .CodeMirror {
            height: 100% !important;
            font-family: 'JetBrains Mono', 'Fira Code', 'SF Mono', 'Monaco', 'Consolas', 'Liberation Mono', monospace !important;
            font-size: 14px !important;
            line-height: 1.6 !important;
            background: #1a1a1a !important;
            color: #e6e6e6 !important;
            border-radius: 0 !important;
            font-weight: 400 !important;
            letter-spacing: 0.5px !important;
        }

        .CodeMirror-wrap {
            border-radius: 0 !important;
        }

        .CodeMirror-scroll {
            padding: 20px !important;
            background: #1a1a1a !important;
        }

        .CodeMirror-focused .CodeMirror-cursor {
            border-left: 2px solid #00d4ff !important;
            animation: blink 1s infinite;
        }

        @keyframes blink {
            0%, 50% { opacity: 1; }
            51%, 100% { opacity: 0; }
        }

        .CodeMirror-selected {
            background: rgba(0, 212, 255, 0.15) !important;
        }

        .CodeMirror-line::selection, .CodeMirror-line > span::selection, .CodeMirror-line > span > span::selection {
            background: rgba(0, 212, 255, 0.15) !important;
        }

        .CodeMirror-gutters {
            background: #0d1117 !important;
            border-right: 1px solid #30363d !important;
            padding-right: 10px !important;
            box-shadow: inset -1px 0 0 rgba(255, 255, 255, 0.1) !important;
        }

        .CodeMirror-linenumber {
            color: #7d8590 !important;
            padding: 0 16px 0 8px !important;
            font-size: 13px !important;
            text-align: right !important;
            min-width: 40px !important;
        }

        .CodeMirror-activeline-background {
            background: rgba(255, 255, 255, 0.02) !important;
        }

        .CodeMirror-activeline .CodeMirror-linenumber {
            background: transparent !important;
            color: #f0f6fc !important;
            font-weight: 600 !important;
        }

        /* VS Code Dark+ theme colors */
        .cm-keyword { color: #569cd6 !important; font-weight: 500 !important; }
        .cm-string { color: #ce9178 !important; }
        .cm-string-2 { color: #ce9178 !important; }
        .cm-comment { color: #6a9955 !important; font-style: italic !important; opacity: 0.8 !important; }
        .cm-number { color: #b5cea8 !important; }
        .cm-operator { color: #d4d4d4 !important; }
        .cm-variable { color: #9cdcfe !important; }
        .cm-variable-2 { color: #4fc1ff !important; }
        .cm-variable-3 { color: #4ec9b0 !important; }
        .cm-type { color: #4ec9b0 !important; font-weight: 500 !important; }
        .cm-builtin { color: #dcdcaa !important; }
        .cm-def { color: #dcdcaa !important; font-weight: 600 !important; }
        .cm-property { color: #9cdcfe !important; }
        .cm-attribute { color: #92c5f7 !important; }
        .cm-meta { color: #569cd6 !important; }
        .cm-atom { color: #569cd6 !important; }
        .cm-tag { color: #569cd6 !important; }
        .cm-bracket { color: #ffd700 !important; }
        .cm-error { 
            background: rgba(255, 0, 0, 0.2) !important; 
            color: #ff6b6b !important; 
            text-decoration: underline wavy red !important;
        }

        /* Enhanced bracket matching */
        .CodeMirror-matchingbracket {
            background: rgba(255, 255, 255, 0.1) !important;
            color: #ffd700 !important;
            font-weight: bold !important;
            border-radius: 2px !important;
            outline: 1px solid rgba(255, 215, 0, 0.3) !important;
        }

        .CodeMirror-nonmatchingbracket {
            background: rgba(255, 0, 0, 0.2) !important;
            color: #ff6b6b !important;
            border-radius: 2px !important;
        }

        /* Fullscreen and Anti-Malpractice Styles */
        .fullscreen-mode {
            position: fixed !important;
            top: 0 !important;
            left: 0 !important;
            width: 100vw !important;
            height: 100vh !important;
            z-index: 9999 !important;
            background: #0f172a !important;
        }

        .malpractice-warning {
            position: fixed;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            background: rgba(239, 68, 68, 0.95);
            color: white;
            padding: 40px;
            border-radius: 20px;
            text-align: center;
            font-size: 1.3rem;
            font-weight: 700;
            z-index: 10000;
            box-shadow: 0 25px 50px rgba(239, 68, 68, 0.4);
            border: 3px solid #ef4444;
            display: none;
            backdrop-filter: blur(10px);
        }

        .warning-counter {
            position: fixed;
            top: 20px;
            right: 20px;
            background: rgba(239, 68, 68, 0.9);
            color: white;
            padding: 12px 18px;
            border-radius: 12px;
            font-weight: 700;
            z-index: 1000;
            font-size: 1rem;
            border: 2px solid #ef4444;
            animation: warningPulse 2s infinite;
        }

        @keyframes warningPulse {
            0%, 100% { transform: scale(1); }
            50% { transform: scale(1.05); }
        }

        .test-container {
            display: flex;
            height: 100vh;
            overflow: hidden;
        }

        /* Sidebar */
        .sidebar {
            width: 380px;
            background: rgba(15, 23, 42, 0.95);
            backdrop-filter: blur(20px);
            border-right: 1px solid rgba(148, 163, 184, 0.1);
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        .test-header {
            padding: 20px;
            border-bottom: 1px solid rgba(148, 163, 184, 0.1);
        }

        .test-title {
            font-size: 1.5rem;
            font-weight: 700;
            color: white;
            margin-bottom: 8px;
        }

        .test-timer {
            display: flex;
            align-items: center;
            gap: 8px;
            color: #f59e0b;
            font-weight: 600;
            font-size: 1rem;
            padding: 12px 16px;
            background: rgba(245, 158, 11, 0.1);
            border: 1px solid rgba(245, 158, 11, 0.3);
            border-radius: 12px;
            animation: pulse 2s infinite;
        }

        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.8; }
        }

        .sidebar-content {
            flex: 1;
            overflow-y: auto;
            padding: 0;
        }

        .sidebar-section {
            border-bottom: 1px solid rgba(148, 163, 184, 0.1);
        }

        .section-header {
            padding: 15px 20px;
            background: rgba(30, 41, 59, 0.5);
            font-weight: 600;
            color: white;
            display: flex;
            justify-content: space-between;
            align-items: center;
            cursor: pointer;
            transition: background 0.3s ease;
        }

        .section-header:hover {
            background: rgba(51, 65, 85, 0.6);
        }

        .section-header i {
            transition: transform 0.3s ease;
        }

        .section-header.collapsed i {
            transform: rotate(-90deg);
        }

        .section-content {
            max-height: 300px;
            overflow-y: auto;
            transition: max-height 0.3s ease;
        }

        .section-content.collapsed {
            max-height: 0;
            overflow: hidden;
        }

        .problems-list {
            padding: 0;
        }

        .problem-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 15px 20px;
            border-bottom: 1px solid rgba(148, 163, 184, 0.05);
            cursor: pointer;
            transition: all 0.3s ease;
            text-decoration: none;
            color: inherit;
        }

        .problem-item:hover {
            background: rgba(51, 65, 85, 0.6);
        }

        .problem-item.active {
            background: rgba(59, 130, 246, 0.2);
            border-left: 4px solid #3b82f6;
        }

        .problem-info h3 {
            font-size: 0.95rem;
            font-weight: 600;
            color: white;
            margin-bottom: 5px;
        }

        .problem-meta {
            display: flex;
            gap: 8px;
            align-items: center;
            flex-wrap: wrap;
        }

        .difficulty-badge, .status-badge {
            padding: 4px 8px;
            border-radius: 6px;
            font-size: 0.7rem;
            font-weight: 600;
            text-transform: uppercase;
            color: white;
        }

        .status-accepted { background: #10b981; }
        .status-partial { background: #f59e0b; }
        .status-wrong { background: #ef4444; }
        .status-tle { background: #f59e0b; }
        .status-error { background: #8b5cf6; }
        .status-compile { background: #6b7280; }
        .status-pending { background: #3b82f6; }
        .status-not-attempted { background: #64748b; }

        /* Test Cases Display */
        .test-cases-list {
            padding: 0;
        }

        .test-case-item {
            padding: 12px 20px;
            border-bottom: 1px solid rgba(148, 163, 184, 0.05);
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.8rem;
        }

        .test-case-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 8px;
        }

        .test-case-number {
            font-weight: 600;
            color: #3b82f6;
        }

        .test-case-points {
            background: rgba(59, 130, 246, 0.2);
            color: #3b82f6;
            padding: 2px 6px;
            border-radius: 4px;
            font-size: 0.7rem;
        }

        .test-case-io {
            margin: 6px 0;
        }

        .test-case-io h5 {
            color: #94a3b8;
            margin-bottom: 4px;
            font-size: 0.7rem;
        }

        .test-case-io pre {
            background: rgba(15, 23, 42, 0.6);
            padding: 6px 8px;
            border-radius: 4px;
            color: #cbd5e1;
            font-size: 0.75rem;
            line-height: 1.3;
            white-space: pre-wrap;
            word-break: break-all;
            max-height: 60px;
            overflow-y: auto;
        }

        /* Main Content */
        .main-content {
            flex: 1;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        .content-header {
            padding: 20px;
            border-bottom: 1px solid rgba(148, 163, 184, 0.1);
            background: rgba(15, 23, 42, 0.95);
            backdrop-filter: blur(20px);
        }

        .content-header h2 {
            font-size: 1.8rem;
            font-weight: 700;
            color: white;
            margin-bottom: 10px;
        }

        .problem-header-meta {
            display: flex;
            gap: 15px;
            align-items: center;
            flex-wrap: wrap;
        }

        .content-body {
            flex: 1;
            display: flex;
            overflow: hidden;
        }

        .problem-description {
            width: 50%;
            padding: 20px;
            overflow-y: auto;
            background: rgba(30, 41, 59, 0.3);
        }

        .description-content {
            line-height: 1.6;
            color: #cbd5e1;
        }

        .description-content h3 {
            color: white;
            margin: 20px 0 10px 0;
            font-size: 1.1rem;
        }

        .description-content h4 {
            color: #e2e8f0;
            margin: 15px 0 8px 0;
            font-size: 1rem;
        }

        .sample-io {
            background: rgba(15, 23, 42, 0.8);
            padding: 15px;
            border-radius: 8px;
            margin: 10px 0;
            font-family: 'JetBrains Mono', monospace;
            border: 1px solid rgba(148, 163, 184, 0.2);
            font-size: 0.9rem;
        }

        .code-editor-section {
            width: 50%;
            display: flex;
            flex-direction: column;
            background: rgba(15, 23, 42, 0.95);
        }

        .editor-header {
            padding: 15px 20px;
            border-bottom: 1px solid rgba(148, 163, 184, 0.1);
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            background: rgba(37, 37, 38, 0.9);
        }

        .editor-controls {
            display: flex;
            gap: 15px;
            align-items: center;
        }

        .language-selector select {
            background: rgba(30, 41, 59, 0.8);
            border: 1px solid rgba(148, 163, 184, 0.3);
            border-radius: 6px;
            padding: 8px 12px;
            color: white;
            font-size: 0.9rem;
            min-width: 120px;
        }

        .font-size-control {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .font-size-control button {
            background: rgba(59, 130, 246, 0.2);
            border: 1px solid rgba(59, 130, 246, 0.3);
            color: #3b82f6;
            padding: 4px 8px;
            border-radius: 4px;
            cursor: pointer;
            font-size: 0.8rem;
        }

        .font-size-control button:hover {
            background: rgba(59, 130, 246, 0.3);
        }

        .code-editor {
            flex: 1;
            overflow: hidden;
            position: relative;
        }

        .editor-toolbar {
            position: absolute;
            top: 10px;
            right: 10px;
            z-index: 100;
            display: flex;
            gap: 5px;
        }

        .toolbar-btn {
            background: rgba(37, 37, 38, 0.9);
            border: 1px solid rgba(148, 163, 184, 0.2);
            color: #cbd5e1;
            padding: 5px 8px;
            border-radius: 4px;
            cursor: pointer;
            font-size: 0.8rem;
            transition: all 0.2s ease;
        }

        .toolbar-btn:hover {
            background: rgba(59, 130, 246, 0.2);
            border-color: rgba(59, 130, 246, 0.3);
            color: #3b82f6;
        }

        .result-panel {
            background: rgba(15, 23, 42, 0.95);
            border-top: 1px solid rgba(148, 163, 184, 0.1);
            max-height: 300px;
            overflow-y: auto;
            padding: 15px 20px;
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.85rem;
        }

        .result-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
            font-weight: 700;
            color: white;
        }

        .result-summary {
            display: flex;
            gap: 20px;
            margin-bottom: 15px;
            flex-wrap: wrap;
        }

        .result-stat {
            background: rgba(30, 41, 59, 0.8);
            padding: 8px 12px;
            border-radius: 6px;
            font-size: 0.8rem;
        }

        .test-case-result {
            background: rgba(30, 41, 59, 0.6);
            border: 1px solid rgba(148, 163, 184, 0.2);
            border-radius: 8px;
            padding: 12px;
            margin-bottom: 10px;
        }

        .test-case-result-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 8px;
            font-weight: 600;
        }

        .test-case-status {
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 0.7rem;
            font-weight: 600;
            text-transform: uppercase;
        }

        .status-passed { background: #10b981; color: white; }
        .status-failed { background: #ef4444; color: white; }
        .status-wrong { background: #ef4444; color: white; }
        .status-runtimeerror { background: #8b5cf6; color: white; }
        .status-timelimitexceeded { background: #f59e0b; color: white; }
        .status-compilationerror { background: #6b7280; color: white; }

        .test-case-details {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            margin-top: 8px;
        }

        .test-case-io-result {
            background: rgba(15, 23, 42, 0.8);
            padding: 8px;
            border-radius: 4px;
            font-size: 0.8rem;
        }

        .test-case-io-result h5 {
            color: #94a3b8;
            margin-bottom: 4px;
            font-size: 0.75rem;
        }

        .test-case-error {
            background: rgba(239, 68, 68, 0.1);
            border: 1px solid rgba(239, 68, 68, 0.3);
            color: #ef4444;
            padding: 8px;
            border-radius: 4px;
            margin-top: 8px;
            font-size: 0.8rem;
            grid-column: 1 / -1;
        }

        .alert {
            padding: 15px;
            margin: 15px 20px;
            border-radius: 8px;
            font-weight: 500;
        }

        .alert-success {
            background: rgba(16, 185, 129, 0.1);
            border: 1px solid rgba(16, 185, 129, 0.3);
            color: #10b981;
        }

        .alert-error {
            background: rgba(239, 68, 68, 0.1);
            border: 1px solid rgba(239, 68, 68, 0.3);
            color: #ef4444;
        }

        .alert-warning {
            background: rgba(245, 158, 11, 0.1);
            border: 1px solid rgba(245, 158, 11, 0.3);
            color: #f59e0b;
        }

        .navigation-buttons {
            padding: 20px;
            border-top: 1px solid rgba(148, 163, 184, 0.1);
            display: flex;
            gap: 10px;
            justify-content: space-between;
        }

        .nav-btn {
            background: rgba(59, 130, 246, 0.2);
            border: 1px solid rgba(59, 130, 246, 0.5);
            color: #3b82f6;
            padding: 10px 16px;
            border-radius: 8px;
            font-weight: 500;
            cursor: pointer;
            transition: all 0.3s ease;
            text-decoration: none;
            font-size: 0.9rem;
        }

        .nav-btn:hover:not(.nav-btn-disabled) {
            background: rgba(59, 130, 246, 0.3);
            transform: translateY(-1px);
        }

        .nav-btn-disabled {
            background: rgba(100, 116, 139, 0.2);
            border-color: rgba(100, 116, 139, 0.3);
            color: #64748b;
            cursor: not-allowed;
        }

        .save-indicator {
            position: fixed;
            top: 80px;
            right: 20px;
            background: rgba(16, 185, 129, 0.9);
            color: white;
            padding: 10px 15px;
            border-radius: 6px;
            font-weight: 500;
            z-index: 1000;
            animation: fadeInOut 2s ease-in-out;
        }

        @keyframes fadeInOut {
            0% { opacity: 0; transform: translateY(-10px); }
            20%, 80% { opacity: 1; transform: translateY(0); }
            100% { opacity: 0; transform: translateY(-10px); }
        }

        /* Enhanced scrollbar */
        ::-webkit-scrollbar {
            width: 8px;
            height: 8px;
        }

        ::-webkit-scrollbar-track {
            background: rgba(30, 41, 59, 0.3);
        }

        ::-webkit-scrollbar-thumb {
            background: rgba(148, 163, 184, 0.3);
            border-radius: 4px;
        }

        ::-webkit-scrollbar-thumb:hover {
            background: rgba(148, 163, 184, 0.5);
        }

        /* Responsive Design */
        @media (max-width: 1024px) {
            .test-container {
                flex-direction: column;
                height: auto;
            }

            .sidebar {
                width: 100%;
                height: auto;
                max-height: 50vh;
            }

            .content-body {
                flex-direction: column;
            }

            .problem-description,
            .code-editor-section {
                width: 100%;
                height: 40vh;
            }

            .result-panel {
                max-height: 200px;
            }
        }
    </style>
</head>
<body>
    <!-- API Status Indicator -->
    <div id="apiStatus" class="api-status" style="display: none;">
        <i class="fas fa-sync-alt"></i>
        <span>Connecting to execution service...</span>
    </div>

    <!-- Malpractice Warning Modal -->
    <div id="malpracticeWarning" class="malpractice-warning">
        <i class="fas fa-exclamation-triangle" style="font-size: 3rem; margin-bottom: 20px;"></i>
        <div>⚠️ MALPRACTICE DETECTED ⚠️</div>
        <div style="font-size: 1rem; margin-top: 15px; font-weight: 500;">
            You have attempted to leave fullscreen or switch applications.<br>
            <strong>Warning <span id="warningCount">1</span>/1</strong><br>
            Next violation will terminate your test!
        </div>
        <button onclick="dismissWarning()" style="margin-top: 20px; padding: 10px 20px; background: white; color: #ef4444; border: none; border-radius: 8px; font-weight: 600; cursor: pointer;">
            I Understand
        </button>
    </div>

    <!-- Warning Counter -->
    <div id="warningCounter" class="warning-counter" style="display: none;">
        ⚠️ Warnings: <span id="warningDisplay">0</span>/1
    </div>

    <div id="testContainer" class="test-container">
        <!-- Sidebar -->
        <div class="sidebar">
            <div class="test-header">
                <h1 class="test-title"><?php echo htmlspecialchars($test['name']); ?></h1>
                <div class="test-timer" data-endtime="<?php echo $test['end_time']; ?>">
                    <i class="fas fa-clock"></i>
                    <span id="countdown">Loading...</span>
                </div>
            </div>

            <div class="sidebar-content">
                <!-- Problems Section -->
                <div class="sidebar-section">
                    <div class="section-header" onclick="toggleSection('problems')">
                        <span><i class="fas fa-list"></i> Problems (<?php echo count($problems); ?>)</span>
                        <i class="fas fa-chevron-down" id="problems-icon"></i>
                    </div>
                    <div class="section-content" id="problems-content">
                        <div class="problems-list">
                            <?php foreach ($problems as $index => $problem): ?>
                            <a href="?id=<?php echo $test_id; ?>&problem=<?php echo $index; ?>" 
                               class="problem-item <?php echo $index === $current_problem_index ? 'active' : ''; ?>">
                                <div class="problem-info">
                                    <h3><?php echo ($index + 1) . '. ' . htmlspecialchars($problem['title']); ?></h3>
                                    <div class="problem-meta">
                                        <?php echo getDifficultyBadge($problem['difficulty']); ?>
                                        <?php echo getStatusBadge($submission_status[$problem['id']] ?? null); ?>
                                    </div>
                                </div>
                            </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- Test Cases Section -->
                <?php if (!empty($testCasesForDisplay)): ?>
                <div class="sidebar-section">
                    <div class="section-header" onclick="toggleSection('testcases')">
                        <span><i class="fas fa-vial"></i> Test Cases (<?php echo count($testCasesForDisplay); ?>)</span>
                        <i class="fas fa-chevron-down" id="testcases-icon"></i>
                    </div>
                    <div class="section-content" id="testcases-content">
                        <div class="test-cases-list">
                            <?php foreach ($testCasesForDisplay as $index => $testCase): ?>
                            <div class="test-case-item">
                                <div class="test-case-header">
                                    <span class="test-case-number">Case <?php echo $index + 1; ?></span>
                                    <span class="test-case-points"><?php echo $testCase['points'] ?? 1; ?> pts</span>
                                </div>
                                <div class="test-case-io">
                                    <h5>Input:</h5>
                                    <pre><?php echo htmlspecialchars(truncateText($testCase['input_data'], 100)); ?></pre>
                                </div>
                                <div class="test-case-io">
                                    <h5>Expected Output:</h5>
                                    <pre><?php echo htmlspecialchars(truncateText($testCase['expected_output'], 100)); ?></pre>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Recent Submissions Section -->
                <?php if (!empty($user_submissions)): ?>
                <div class="sidebar-section">
                    <div class="section-header" onclick="toggleSection('submissions')">
                        <span><i class="fas fa-history"></i> Recent Submissions</span>
                        <i class="fas fa-chevron-down" id="submissions-icon"></i>
                    </div>
                    <div class="section-content collapsed" id="submissions-content">
                        <div class="submissions-list">
                            <?php foreach (array_slice($user_submissions, 0, 10) as $submission): ?>
                            <div class="submission-item">
                                <div class="submission-info">
                                    <strong><?php echo htmlspecialchars($submission['problem_title']); ?></strong>
                                    <div class="submission-meta">
                                        <?php echo getStatusBadge(['status' => $submission['status'], 'score' => $submission['score']]); ?>
                                        <span style="font-size: 0.7rem; color: #94a3b8;">
                                            <?php echo date('M j, H:i', strtotime($submission['created_at'])); ?>
                                        </span>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Main Content -->
        <div class="main-content">
            <?php if ($current_problem): ?>
            <!-- Content Header -->
            <div class="content-header">
                <h2><?php echo htmlspecialchars($current_problem['title']); ?></h2>
                <div class="problem-header-meta">
                    <?php echo getDifficultyBadge($current_problem['difficulty']); ?>
                    <span style="color: #94a3b8;">
                        <i class="fas fa-clock"></i> 
                        <?php echo $current_problem['time_limit'] ?? '5'; ?>s time limit
                    </span>
                    <span style="color: #94a3b8;">
                        <i class="fas fa-memory"></i> 
                        256MB memory limit
                    </span>
                    <?php if (isset($submission_status[$current_problem['id']])): ?>
                        <?php echo getStatusBadge($submission_status[$current_problem['id']]); ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Content Body -->
            <div class="content-body">
                <!-- Problem Description -->
                <div class="problem-description">
                    <div class="description-content">
                        <?php echo nl2br(htmlspecialchars($current_problem['description'])); ?>
                        
                        <?php if (!empty($current_problem['input_format'])): ?>
                        <h3>Input Format</h3>
                        <p><?php echo nl2br(htmlspecialchars($current_problem['input_format'])); ?></p>
                        <?php endif; ?>
                        
                        <?php if (!empty($current_problem['output_format'])): ?>
                        <h3>Output Format</h3>
                        <p><?php echo nl2br(htmlspecialchars($current_problem['output_format'])); ?></p>
                        <?php endif; ?>
                        
                        <?php if (!empty($current_problem['constraints'])): ?>
                        <h3>Constraints</h3>
                        <p><?php echo nl2br(htmlspecialchars($current_problem['constraints'])); ?></p>
                        <?php endif; ?>
                        
                        <?php if (!empty($current_problem['sample_input']) && !empty($current_problem['sample_output'])): ?>
                        <h3>Sample</h3>
                        <h4>Sample Input</h4>
                        <div class="sample-io">
                            <pre><?php echo htmlspecialchars($current_problem['sample_input']); ?></pre>
                        </div>
                        <h4>Sample Output</h4>
                        <div class="sample-io">
                            <pre><?php echo htmlspecialchars($current_problem['sample_output']); ?></pre>
                        </div>
                        <?php endif; ?>
                        
                        <?php if (!empty($current_problem['explanation'])): ?>
                        <h3>Explanation</h3>
                        <p><?php echo nl2br(htmlspecialchars($current_problem['explanation'])); ?></p>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Code Editor Section -->
                <div class="code-editor-section">
                    <form method="POST" id="codeForm">
<?php echo csrfField(); ?>
                        <input type="hidden" name="submit_code" value="1">
                        <input type="hidden" name="problem_id" value="<?php echo $current_problem['id']; ?>">
                        
                        <!-- Editor Header -->
                        <div class="editor-header">
                            <div class="editor-controls">
                                <div class="language-selector">
                                    <select name="language" id="languageSelect" onchange="changeLanguage()">
                                        <option value="python">Python 3</option>
                                        <option value="cpp">C++ (GCC)</option>
                                        <option value="java">Java 8</option>
                                        <option value="c">C (GCC)</option>
                                        <option value="javascript">JavaScript (Node.js)</option>
                                    </select>
                                </div>
                                <div class="font-size-control">
                                    <button type="button" onclick="changeFontSize(-1)">A-</button>
                                    <span id="fontSizeDisplay">14px</span>
                                    <button type="button" onclick="changeFontSize(1)">A+</button>
                                </div>
                            </div>
                            <div class="editor-actions">
                                <button type="button" class="nav-btn" onclick="runCode()" id="runBtn">
                                    <i class="fas fa-play"></i> Run
                                </button>
                                <button type="submit" class="submit-btn" id="submitBtn">
                                    <i class="fas fa-paper-plane"></i>
                                    <span>Submit Solution</span>
                                </button>
                            </div>
                        </div>

                        <!-- Code Editor -->
                        <div class="code-editor">
                            <div class="editor-toolbar">
                                <button type="button" class="toolbar-btn" onclick="toggleFullscreen()" id="fullscreenBtn">
                                    <i class="fas fa-expand"></i>
                                </button>
                                <button type="button" class="toolbar-btn" onclick="resetCode()">
                                    <i class="fas fa-undo"></i>
                                </button>
                                <button type="button" class="toolbar-btn" onclick="copyCode()">
                                    <i class="fas fa-copy"></i>
                                </button>
                            </div>
                            <textarea id="codeEditor" name="code" style="display: none;"></textarea>
                        </div>
                    </form>

                    <!-- Results Panel -->
                    <?php if (isset($result_message)): ?>
                    <div class="result-panel">
                        <div class="result-header">
                            <span>Execution Results</span>
                            <span class="result-score">Score: <?php echo $result_message['score']; ?>%</span>
                        </div>
                        
                        <div class="result-summary">
                            <div class="result-stat">
                                <strong>Status:</strong> 
                                <span class="status-<?php echo strtolower(str_replace(' ', '', $result_message['status'])); ?>">
                                    <?php echo $result_message['status']; ?>
                                </span>
                            </div>
                            <div class="result-stat">
                                <strong>Test Cases:</strong> 
                                <?php echo $result_message['passed_cases']; ?>/<?php echo $result_message['total_cases']; ?>
                            </div>
                            <?php if (isset($result_message['exec_time'])): ?>
                            <div class="result-stat">
                                <strong>Time:</strong> <?php echo $result_message['exec_time']; ?>ms
                            </div>
                            <?php endif; ?>
                            <?php if (isset($result_message['memory'])): ?>
                            <div class="result-stat">
                                <strong>Memory:</strong> <?php echo round($result_message['memory'] / 1024, 2); ?>MB
                            </div>
                            <?php endif; ?>
                        </div>

                        <!-- Test Case Results -->
                        <?php foreach ($result_message['details'] as $detail): ?>
                        <div class="test-case-result">
                            <div class="test-case-result-header">
                                <span>Test Case <?php echo $detail['case_number']; ?></span>
                                <span class="test-case-status status-<?php echo strtolower(str_replace(' ', '', $detail['status'])); ?>">
                                    <?php echo $detail['status']; ?>
                                </span>
                            </div>
                            
                            <?php if ($detail['status'] !== 'Compilation Error' && $detail['status'] !== 'Runtime Error'): ?>
                            <div class="test-case-details">
                                <div class="test-case-io-result">
                                    <h5>Input:</h5>
                                    <pre><?php echo htmlspecialchars($detail['input']); ?></pre>
                                </div>
                                <div class="test-case-io-result">
                                    <h5>Expected:</h5>
                                    <pre><?php echo htmlspecialchars($detail['expected']); ?></pre>
                                </div>
                                <div class="test-case-io-result">
                                    <h5>Your Output:</h5>
                                    <pre><?php echo htmlspecialchars($detail['actual']); ?></pre>
                                </div>
                                <div class="test-case-io-result">
                                    <h5>Performance:</h5>
                                    <pre>Time: <?php echo $detail['time']; ?>ms | Memory: <?php echo round($detail['memory'] / 1024, 2); ?>MB</pre>
                                </div>
                            </div>
                            <?php endif; ?>
                            
                            <?php if (!empty($detail['error'])): ?>
                            <div class="test-case-error">
                                <strong>Error:</strong><br>
                                <?php echo htmlspecialchars($detail['error']); ?>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <?php if (isset($error_message)): ?>
                    <div class="alert alert-error">
                        <?php echo htmlspecialchars($error_message); ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Navigation -->
            <div class="navigation-buttons">
                <div>
                    <?php if ($current_problem_index > 0): ?>
                    <a href="?id=<?php echo $test_id; ?>&problem=<?php echo $current_problem_index - 1; ?>" class="nav-btn">
                        <i class="fas fa-chevron-left"></i> Previous
                    </a>
                    <?php else: ?>
                    <button class="nav-btn nav-btn-disabled">
                        <i class="fas fa-chevron-left"></i> Previous
                    </button>
                    <?php endif; ?>
                </div>
                
                <div style="display: flex; gap: 10px;">
                    <a href="student_dashboard.php" class="nav-btn" style="background: rgba(239, 68, 68, 0.2); border-color: rgba(239, 68, 68, 0.5); color: #ef4444;">
                        <i class="fas fa-sign-out-alt"></i> End Test
                    </a>
                    <?php if ($current_problem_index < count($problems) - 1): ?>
                    <a href="?id=<?php echo $test_id; ?>&problem=<?php echo $current_problem_index + 1; ?>" class="nav-btn">
                        Next <i class="fas fa-chevron-right"></i>
                    </a>
                    <?php else: ?>
                    <button class="nav-btn nav-btn-disabled">
                        Next <i class="fas fa-chevron-right"></i>
                    </button>
                    <?php endif; ?>
                </div>
            </div>
            <?php else: ?>
            <div style="padding: 40px; text-align: center;">
                <h2>No problems available for this test</h2>
                <p>Please contact your instructor.</p>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <script>
        let codeEditor;
        let currentLanguage = 'python';
        let fontSize = 14;
        let isFullscreen = false;
        let warningCount = <?php echo $_SESSION['warnings_' . $test_id] ?? 0; ?>;
        let autoSaveInterval;

        // Language templates
        const languageTemplates = {
            python: `# Write your solution here
def solve():
    # Your code here
    pass

if __name__ == "__main__":
    solve()`,
            cpp: `#include <iostream>
#include <vector>
#include <string>
#include <algorithm>
using namespace std;

int main() {
    // Your code here
    return 0;
}`,
            java: `import java.util.*;
import java.io.*;

public class Solution {
    public static void main(String[] args) {
        Scanner sc = new Scanner(System.in);
        // Your code here
        sc.close();
    }
}`,
            c: `#include <stdio.h>
#include <stdlib.h>
#include <string.h>

int main() {
    // Your code here
    return 0;
}`,
            javascript: `// Write your solution here
const readline = require('readline');
const rl = readline.createInterface({
    input: process.stdin,
    output: process.stdout
});

rl.on('line', (input) => {
    // Your code here
});`
        };

        // Language modes for CodeMirror
        const languageModes = {
            python: 'python',
            cpp: 'text/x-c++src',
            java: 'text/x-java',
            c: 'text/x-csrc',
            javascript: 'javascript'
        };

        // Initialize CodeMirror
        document.addEventListener('DOMContentLoaded', function() {
            const textarea = document.getElementById('codeEditor');
            
            codeEditor = CodeMirror.fromTextArea(textarea, {
                mode: languageModes[currentLanguage],
                theme: 'material-darker',
                lineNumbers: true,
                lineWrapping: true,
                autoCloseBrackets: true,
                matchBrackets: true,
                indentUnit: 4,
                tabSize: 4,
                indentWithTabs: false,
                styleActiveLine: true,
                foldGutter: true,
                gutters: ["CodeMirror-linenumbers", "CodeMirror-foldgutter"],
                extraKeys: {
                    "Ctrl-Space": "autocomplete",
                    "F11": function(cm) { toggleFullscreen(); },
                    "Esc": function(cm) { exitFullscreen(); },
                    "Ctrl-S": function(cm) { saveCode(); },
                    "Ctrl-R": function(cm) { runCode(); },
                    "Ctrl-Enter": function(cm) { document.getElementById('codeForm').submit(); }
                }
            });

            // Load saved code or set template
            const savedCode = localStorage.getItem(`code_${<?php echo $current_problem['id'] ?? 0; ?>}_${currentLanguage}`);
            if (savedCode) {
                codeEditor.setValue(savedCode);
            } else {
                codeEditor.setValue(languageTemplates[currentLanguage]);
            }

            // Auto-save functionality
            startAutoSave();
            
            // Initialize timer
            initializeTimer();
            
            // Initialize anti-malpractice
            initializeAntiMalpractice();

            // Update warning display
            updateWarningDisplay();
        });

        // Timer functionality
        function initializeTimer() {
            const timerElement = document.getElementById('countdown');
            const endTime = new Date(timerElement.closest('.test-timer').dataset.endtime).getTime();
            
            function updateTimer() {
                const now = new Date().getTime();
                const timeLeft = endTime - now;
                
                if (timeLeft > 0) {
                    const hours = Math.floor(timeLeft / (1000 * 60 * 60));
                    const minutes = Math.floor((timeLeft % (1000 * 60 * 60)) / (1000 * 60));
                    const seconds = Math.floor((timeLeft % (1000 * 60)) / 1000);
                    
                    timerElement.textContent = `${hours.toString().padStart(2, '0')}:${minutes.toString().padStart(2, '0')}:${seconds.toString().padStart(2, '0')}`;
                    
                    // Change color when time is running out
                    if (timeLeft < 300000) { // 5 minutes
                        timerElement.closest('.test-timer').style.color = '#ef4444';
                        timerElement.closest('.test-timer').style.animation = 'pulse 1s infinite';
                    } else if (timeLeft < 900000) { // 15 minutes
                        timerElement.closest('.test-timer').style.color = '#f59e0b';
                    }
                } else {
                    timerElement.textContent = 'Time\'s Up!';
                    timerElement.closest('.test-timer').style.color = '#ef4444';
                    // Auto-submit or redirect to results
                    setTimeout(() => {
                        alert('Time is up! Your test will be submitted automatically.');
                        window.location.href = 'student_dashboard.php';
                    }, 1000);
                }
            }
            
            updateTimer();
            setInterval(updateTimer, 1000);
        }

        // Anti-malpractice system
        function initializeAntiMalpractice() {
            // Enter fullscreen
            enterFullscreen();
            
            // Detect visibility change
            document.addEventListener('visibilitychange', function() {
                if (document.hidden && isFullscreen) {
                    triggerMalpracticeWarning('tab_switch');
                }
            });
            
            // Detect fullscreen exit
            document.addEventListener('fullscreenchange', function() {
                if (!document.fullscreenElement && isFullscreen) {
                    isFullscreen = false;
                    triggerMalpracticeWarning('fullscreen_exit');
                }
            });
            
            // Prevent right-click
            document.addEventListener('contextmenu', function(e) {
                e.preventDefault();
            });
            
            // Prevent certain keyboard shortcuts
            document.addEventListener('keydown', function(e) {
                // Prevent F12, Ctrl+Shift+I, Ctrl+Shift+J, Ctrl+U
                if (e.key === 'F12' || 
                    (e.ctrlKey && e.shiftKey && (e.key === 'I' || e.key === 'J')) ||
                    (e.ctrlKey && e.key === 'u')) {
                    e.preventDefault();
                    triggerMalpracticeWarning('devtools_attempt');
                }
                
                // Prevent Alt+Tab
                if (e.altKey && e.key === 'Tab') {
                    e.preventDefault();
                    triggerMalpracticeWarning('alt_tab');
                }
            });
        }

        function enterFullscreen() {
            const container = document.getElementById('testContainer');
            if (container.requestFullscreen) {
                container.requestFullscreen().then(() => {
                    isFullscreen = true;
                    container.classList.add('fullscreen-mode');
                });
            }
        }

        function exitFullscreen() {
            if (document.fullscreenElement) {
                document.exitFullscreen();
            }
            document.getElementById('testContainer').classList.remove('fullscreen-mode');
            isFullscreen = false;
        }

        function toggleFullscreen() {
            if (isFullscreen) {
                exitFullscreen();
            } else {
                enterFullscreen();
            }
        }

        function triggerMalpracticeWarning(type) {
            // Send AJAX request to log malpractice
            fetch(window.location.href, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-CSRF-Token': <?php echo json_encode(csrfToken()); ?>,
                },
                body: `action=add_warning&warning_type=${type}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.status === 'warning') {
                    warningCount = data.warnings;
                    showMalpracticeWarning();
                    updateWarningDisplay();
                } else if (data.status === 'terminated') {
                    alert('Your test has been terminated due to malpractice. You will be redirected to the dashboard.');
                    window.location.href = 'student_dashboard.php';
                }
            })
            .catch(error => {
                console.error('Error:', error);
            });
        }

        function showMalpracticeWarning() {
            const warning = document.getElementById('malpracticeWarning');
            const countSpan = document.getElementById('warningCount');
            countSpan.textContent = warningCount;
            warning.style.display = 'block';
        }

        function dismissWarning() {
            document.getElementById('malpracticeWarning').style.display = 'none';
            // Re-enter fullscreen
            setTimeout(() => {
                enterFullscreen();
            }, 500);
        }

        function updateWarningDisplay() {
            const counter = document.getElementById('warningCounter');
            const display = document.getElementById('warningDisplay');
            
            if (warningCount > 0) {
                counter.style.display = 'block';
                display.textContent = warningCount;
            } else {
                counter.style.display = 'none';
            }
        }

        // Language change functionality
        function changeLanguage() {
            const select = document.getElementById('languageSelect');
            const newLanguage = select.value;
            
            // Save current code
            if (codeEditor) {
                const problemId = <?php echo $current_problem['id'] ?? 0; ?>;
                localStorage.setItem(`code_${problemId}_${currentLanguage}`, codeEditor.getValue());
            }
            
            currentLanguage = newLanguage;
            
            // Update CodeMirror mode
            if (codeEditor) {
                codeEditor.setOption('mode', languageModes[currentLanguage]);
                
                // Load saved code for new language or set template
                const problemId = <?php echo $current_problem['id'] ?? 0; ?>;
                const savedCode = localStorage.getItem(`code_${problemId}_${currentLanguage}`);
                if (savedCode) {
                    codeEditor.setValue(savedCode);
                } else {
                    codeEditor.setValue(languageTemplates[currentLanguage]);
                }
            }
            
            showSaveIndicator('Language changed');
        }

        // Font size functionality
        function changeFontSize(delta) {
            fontSize += delta;
            fontSize = Math.max(10, Math.min(24, fontSize));
            
            if (codeEditor) {
                const wrapper = codeEditor.getWrapperElement();
                wrapper.style.fontSize = fontSize + 'px';
                codeEditor.refresh();
            }
            
            document.getElementById('fontSizeDisplay').textContent = fontSize + 'px';
        }

        // Auto-save functionality
        function startAutoSave() {
            autoSaveInterval = setInterval(() => {
                saveCode();
            }, 30000); // Auto-save every 30 seconds
        }

        function saveCode() {
            if (codeEditor) {
                const problemId = <?php echo $current_problem['id'] ?? 0; ?>;
                const code = codeEditor.getValue();
                localStorage.setItem(`code_${problemId}_${currentLanguage}`, code);
                showSaveIndicator('Code auto-saved');
            }
        }

        function showSaveIndicator(message) {
            const indicator = document.createElement('div');
            indicator.className = 'save-indicator';
            indicator.textContent = message;
            document.body.appendChild(indicator);
            
            setTimeout(() => {
                indicator.remove();
            }, 2000);
        }

        // Code actions
        function resetCode() {
            if (confirm('Are you sure you want to reset your code? This action cannot be undone.')) {
                codeEditor.setValue(languageTemplates[currentLanguage]);
            }
        }

        function copyCode() {
            const code = codeEditor.getValue();
            navigator.clipboard.writeText(code).then(() => {
                showSaveIndicator('Code copied to clipboard');
            }).catch(err => {
                console.error('Failed to copy code:', err);
            });
        }

        // Run code functionality (for testing without submitting)
        function runCode() {
            showSaveIndicator('Preview execution is not implemented. Submit to evaluate with the configured provider.');
        }

        // Form submission with loading state
        document.getElementById('codeForm').addEventListener('submit', function() {
            const submitBtn = document.getElementById('submitBtn');
            const apiStatus = document.getElementById('apiStatus');
            
            submitBtn.disabled = true;
            submitBtn.classList.add('processing');
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span>Submitting...</span>';
            
            // Show API status
            apiStatus.style.display = 'flex';
            apiStatus.innerHTML = '<i class="fas fa-sync-alt"></i> <span>Processing submission...</span>';
            
            // Save code before submitting
            saveCode();
        });

        // Sidebar toggle functionality
        function toggleSection(sectionName) {
            const content = document.getElementById(sectionName + '-content');
            const icon = document.getElementById(sectionName + '-icon');
            const header = icon.closest('.section-header');
            
            if (content.classList.contains('collapsed')) {
                content.classList.remove('collapsed');
                header.classList.remove('collapsed');
            } else {
                content.classList.add('collapsed');
                header.classList.add('collapsed');
            }
        }

        // Keyboard shortcuts help
        document.addEventListener('keydown', function(e) {
            if (e.ctrlKey && e.key === '/') {
                e.preventDefault();
                showKeyboardShortcuts();
            }
        });

        function showKeyboardShortcuts() {
            alert(`Keyboard Shortcuts:
            
Ctrl + S: Save code
Ctrl + R: Run code
Ctrl + Enter: Submit solution
F11: Toggle fullscreen
Esc: Exit fullscreen
Ctrl + /: Show this help

Editor Shortcuts:
Ctrl + Space: Autocomplete
Ctrl + D: Select next occurrence
Ctrl + Shift + L: Select all occurrences
Alt + Up/Down: Move line up/down
Ctrl + /: Toggle comment`);
        }

        // Handle page unload
        window.addEventListener('beforeunload', function(e) {
            saveCode();
            // Don't show confirmation in fullscreen mode (test environment)
            if (!isFullscreen) {
                e.preventDefault();
                e.returnValue = '';
            }
        });

        // Performance monitoring
        function monitorPerformance() {
            // Monitor memory usage
            if (performance.memory) {
                const memUsage = (performance.memory.usedJSHeapSize / 1024 / 1024).toFixed(2);
                console.log(`Memory usage: ${memUsage} MB`);
            }
            
            // Monitor editor performance
            if (codeEditor) {
                const lineCount = codeEditor.lineCount();
                if (lineCount > 1000) {
                    console.warn('Large file detected, editor performance may be affected');
                }
            }
        }

        // Run performance monitoring every 30 seconds
        setInterval(monitorPerformance, 30000);

        // Initialize everything when DOM is ready
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', function() {
                console.log('CodeHub Test Platform initialized');
            });
        }
    </script>
</body>
</html>