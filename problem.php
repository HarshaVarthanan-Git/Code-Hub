<?php
session_start();
require_once __DIR__ . '/lib/csrf.php';
requireCsrf();
require_once 'config.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit();
}

$user_id = $_SESSION['user_id'];
$problem_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$problem_id) {
    header('Location: student_dashboard.php');
    exit();
}

// Fetch problem details with test information
try {
    $stmt = $pdo->prepare("SELECT p.*, t.name as test_name, t.description as test_description, 
                          t.start_time, t.end_time 
                          FROM problems p 
                          LEFT JOIN tests t ON p.test_id = t.id 
                          WHERE p.id = ?");
    $stmt->execute([$problem_id]);
    $problem = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$problem) {
        header('Location: student_dashboard.php');
        exit();
    }
    
    // Check if test is active (only if problem is part of a test)
    $test_active = true; // Default to true for practice problems
    if ($problem['test_id']) {
        $current_time = date('Y-m-d H:i:s');
        $test_active = ($current_time >= $problem['start_time'] && $current_time <= $problem['end_time']);
    }
    
} catch (PDOException $e) {
    die("Database error: " . $e->getMessage());
}

// Handle AJAX requests for code execution and submission
if ($_POST && isset($_POST['action'])) {
    header('Content-Type: application/json');
    
    $code = $_POST['code'] ?? '';
    $language = $_POST['language'] ?? 'python';
    $action = $_POST['action'];
    
    // Map language names to Judge0 IDs
    $language_map = [
        'python' => 71,
        'java' => 62,
        'cpp' => 54,
        'c' => 50,
        'javascript' => 63
    ];
    
    $language_id = $language_map[$language] ?? 71;
    
    if ($action === 'run') {
        // Run with sample input
        $input = $problem['sample_input'];
        $expected_output = trim($problem['sample_output']);
        
        $result = executeCode($code, $language_id, $input);
        
        echo json_encode([
            'success' => $result['success'],
            'output' => $result['output'],
            'expected' => $expected_output,
            'error' => $result['error'] ?? null,
            'time' => $result['time'] ?? null,
            'memory' => $result['memory'] ?? null
        ]);
        exit();
        
    } elseif ($action === 'submit') {
        // Check if submissions are allowed
        if ($problem['test_id'] && !$test_active) {
            echo json_encode(['success' => false, 'error' => 'Contest is not active']);
            exit();
        }
        
        // Submit and run against all test cases
        $total_score = 0;
        $total_points = 0;
        $status = 'Wrong Answer';
        $exec_time = 0;
        $memory_used = 0;
        
        try {
            // Get all test cases for this problem
            $stmt = $pdo->prepare("SELECT input_data, expected_output, points FROM test_cases WHERE problem_id = ? ORDER BY id");
            $stmt->execute([$problem_id]);
            $test_cases = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            if (empty($test_cases)) {
                // If no test cases, just run against sample
                $result = executeCode($code, $language_id, $problem['sample_input']);
                
                if ($result['success'] && trim($result['output']) === trim($problem['sample_output'])) {
                    $total_score = 100;
                    $status = 'Accepted';
                } else {
                    $total_score = 0;
                    $status = $result['success'] ? 'Wrong Answer' : 'Runtime Error';
                }
                
                $exec_time = $result['time'] ?? 0;
                $memory_used = $result['memory'] ?? 0;
                
            } else {
                // Run against all test cases
                $passed_cases = 0;
                
                foreach ($test_cases as $test_case) {
                    $result = executeCode($code, $language_id, $test_case['input_data']);
                    $total_points += $test_case['points'];
                    
                    if ($result['success'] && trim($result['output']) === trim($test_case['expected_output'])) {
                        $total_score += $test_case['points'];
                        $passed_cases++;
                    } elseif (!$result['success']) {
                        $status = $result['compilation_error'] ? 'Compilation Error' : 'Runtime Error';
                        break;
                    }
                    
                    // Track execution stats
                    $exec_time = max($exec_time, $result['time'] ?? 0);
                    $memory_used = max($memory_used, $result['memory'] ?? 0);
                }
                
                if ($passed_cases === count($test_cases)) {
                    $status = 'Accepted';
                } elseif ($passed_cases > 0 && $status === 'Wrong Answer') {
                    // Keep as Wrong Answer but with partial score
                }
                
                // Calculate percentage score
                $score_percentage = $total_points > 0 ? round(($total_score / $total_points) * 100) : 0;
            }
            
            // Save submission to database
            $stmt = $pdo->prepare("INSERT INTO submissions (user_id, problem_id, language, code, status, score, exec_time_ms, memory_kb, created_at) 
                                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())");
            $stmt->execute([
                $user_id, 
                $problem_id, 
                $language, 
                $code, 
                $status, 
                $score_percentage ?? $total_score, 
                $exec_time,
                $memory_used
            ]);
            
            echo json_encode([
                'success' => true,
                'score' => $score_percentage ?? $total_score,
                'status' => $status,
                'passed' => $passed_cases ?? ($status === 'Accepted' ? 1 : 0),
                'total' => count($test_cases) ?: 1,
                'time' => $exec_time,
                'memory' => $memory_used
            ]);
            
        } catch (PDOException $e) {
            echo json_encode(['success' => false, 'error' => 'Database error occurred']);
        }
        exit();
    }
}

// Function to execute code using Judge0 API
function executeCode($code, $language_id, $input) {
    $judge0_url = 'https://judge0-ce.p.rapidapi.com/submissions?wait=true&base64_encoded=true';
    $api_key = 'YOUR_RAPIDAPI_KEY'; // Replace with your actual RapidAPI key
    
    $data = [
        'source_code' => base64_encode($code),
        'language_id' => $language_id,
        'stdin' => base64_encode($input)
    ];
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $judge0_url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'X-RapidAPI-Key: ' . $api_key,
        'X-RapidAPI-Host: judge0-ce.p.rapidapi.com'
    ]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($http_code === 200 || $http_code === 201) {
        $result = json_decode($response, true);
        return formatExecutionResult($result);
    }
    
    return ['success' => false, 'output' => '', 'error' => 'Failed to execute code', 'compilation_error' => false];
}

function formatExecutionResult($result) {
    $status_id = $result['status']['id'];
    
    // Status ID meanings: 3=Accepted, 4=Wrong Answer, 5=Time Limit, 6=Compilation Error, etc.
    if ($status_id == 3) { // Accepted
        return [
            'success' => true,
            'output' => base64_decode($result['stdout'] ?? ''),
            'time' => floatval($result['time'] ?? 0) * 1000, // Convert to milliseconds
            'memory' => intval($result['memory'] ?? 0)
        ];
    } else {
        $error_msg = $result['status']['description'];
        if ($result['stderr']) {
            $error_msg .= "\n" . base64_decode($result['stderr']);
        }
        if ($result['compile_output']) {
            $error_msg .= "\n" . base64_decode($result['compile_output']);
        }
        
        return [
            'success' => false,
            'output' => '',
            'error' => $error_msg,
            'compilation_error' => $status_id == 6,
            'time' => floatval($result['time'] ?? 0) * 1000,
            'memory' => intval($result['memory'] ?? 0)
        ];
    }
}

// Get user's latest submission for this problem
$previous_submission = null;
try {
    $stmt = $pdo->prepare("SELECT code, language, status, score, created_at FROM submissions 
                          WHERE user_id = ? AND problem_id = ? 
                          ORDER BY created_at DESC LIMIT 1");
    $stmt->execute([$user_id, $problem_id]);
    $previous_submission = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // Continue without previous submission
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($problem['title']); ?> - Coding Platform</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/6.65.7/codemirror.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/6.65.7/theme/monokai.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        .problem-container {
            height: 100vh;
            overflow: hidden;
        }
        
        .problem-panel {
            height: 100vh;
            overflow-y: auto;
            background-color: #f8f9fa;
            border-right: 1px solid #dee2e6;
        }
        
        .code-panel {
            height: 100vh;
            display: flex;
            flex-direction: column;
        }
        
        .code-editor {
            flex: 1;
            min-height: 400px;
        }
        
        .CodeMirror {
            height: 100% !important;
            font-family: 'Monaco', 'Consolas', 'SF Mono', monospace;
            font-size: 14px;
        }
        
        .output-panel {
            height: 220px;
            overflow-y: auto;
            background-color: #1e1e1e;
            color: #ffffff;
            font-family: 'Monaco', 'Consolas', monospace;
            font-size: 13px;
            padding: 15px;
            border-top: 1px solid #dee2e6;
        }
        
        .toolbar {
            background-color: #ffffff;
            border-bottom: 1px solid #dee2e6;
            padding: 12px 20px;
        }
        
        .status-badge {
            font-size: 12px;
            font-weight: 600;
            padding: 4px 8px;
            border-radius: 12px;
        }
        
        .status-active { background-color: #d4edda; color: #155724; }
        .status-inactive { background-color: #f8d7da; color: #721c24; }
        
        .difficulty-easy { color: #28a745; }
        .difficulty-medium { color: #ffc107; }
        .difficulty-hard { color: #dc3545; }
        
        pre {
            background-color: #f8f9fa;
            padding: 15px;
            border-radius: 6px;
            border: 1px solid #e9ecef;
            font-size: 14px;
        }
        
        .problem-header {
            border-bottom: 1px solid #e9ecef;
            padding-bottom: 15px;
            margin-bottom: 20px;
        }
        
        .back-btn {
            position: absolute;
            top: 15px;
            left: 15px;
            z-index: 1000;
        }
        
        .submission-info {
            background-color: #e9ecef;
            padding: 10px;
            border-radius: 6px;
            font-size: 13px;
            margin-bottom: 15px;
        }
    </style>
</head>
<body>
    <!-- Back to Dashboard Button -->
    <a href="student_dashboard.php" class="btn btn-outline-primary back-btn">
        <i class="fas fa-arrow-left"></i> Back to Dashboard
    </a>

    <div class="container-fluid problem-container">
        <div class="row h-100">
            <!-- Problem Description Panel -->
            <div class="col-md-6 problem-panel p-4" style="padding-top: 60px !important;">
                <div class="problem-header">
                    <h2><?php echo htmlspecialchars($problem['title']); ?></h2>
                    <div class="d-flex align-items-center gap-2 mt-2">
                        <?php if ($problem['test_id']): ?>
                            <span class="badge bg-info"><?php echo htmlspecialchars($problem['test_name']); ?></span>
                        <?php endif; ?>
                        
                        <span class="badge difficulty-<?php echo strtolower($problem['difficulty']); ?>">
                            <?php echo $problem['difficulty']; ?>
                        </span>
                        
                        <?php if ($problem['test_id']): ?>
                            <span class="status-badge <?php echo $test_active ? 'status-active' : 'status-inactive'; ?>">
                                <?php echo $test_active ? 'Contest Active' : 'Contest Ended'; ?>
                            </span>
                        <?php endif; ?>
                        
                        <?php if ($problem['tags']): ?>
                            <?php foreach (explode(',', $problem['tags']) as $tag): ?>
                                <span class="badge bg-secondary"><?php echo trim($tag); ?></span>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($previous_submission): ?>
                <div class="submission-info">
                    <strong>Previous Submission:</strong>
                    <span class="badge bg-<?php echo $previous_submission['status'] === 'Accepted' ? 'success' : 'warning'; ?>">
                        <?php echo $previous_submission['status']; ?>
                    </span>
                    Score: <?php echo $previous_submission['score']; ?>% | 
                    Language: <?php echo strtoupper($previous_submission['language']); ?> | 
                    <?php echo date('M j, H:i', strtotime($previous_submission['created_at'])); ?>
                </div>
                <?php endif; ?>
                
                <div class="mb-4">
                    <h4>Problem Description</h4>
                    <div><?php echo $problem['description']; ?></div>
                </div>
                
                <?php if (!empty($problem['constraints'])): ?>
                <div class="mb-4">
                    <h4>Constraints</h4>
                    <div><?php echo nl2br(htmlspecialchars($problem['constraints'])); ?></div>
                </div>
                <?php endif; ?>
                
                <div class="mb-4">
                    <h4>Sample Input</h4>
                    <pre><?php echo htmlspecialchars($problem['sample_input']); ?></pre>
                </div>
                
                <div class="mb-4">
                    <h4>Sample Output</h4>
                    <pre><?php echo htmlspecialchars($problem['sample_output']); ?></pre>
                </div>
            </div>
            
            <!-- Code Editor Panel -->
            <div class="col-md-6 code-panel">
                <div class="toolbar">
                    <div class="row align-items-center">
                        <div class="col-md-3">
                            <select id="languageSelect" class="form-select">
                                <option value="python" <?php echo ($previous_submission && $previous_submission['language'] === 'python') ? 'selected' : ''; ?>>Python 3</option>
                                <option value="java" <?php echo ($previous_submission && $previous_submission['language'] === 'java') ? 'selected' : ''; ?>>Java</option>
                                <option value="cpp" <?php echo ($previous_submission && $previous_submission['language'] === 'cpp') ? 'selected' : ''; ?>>C++</option>
                                <option value="c" <?php echo ($previous_submission && $previous_submission['language'] === 'c') ? 'selected' : ''; ?>>C</option>
                                <option value="javascript" <?php echo ($previous_submission && $previous_submission['language'] === 'javascript') ? 'selected' : ''; ?>>JavaScript</option>
                            </select>
                        </div>
                        <div class="col-md-9 text-end">
                            <button id="runBtn" class="btn btn-outline-primary me-2">
                                <i class="fas fa-play"></i> Run Code
                            </button>
                            <button id="submitBtn" class="btn btn-success" <?php echo ($problem['test_id'] && !$test_active) ? 'disabled' : ''; ?>>
                                <i class="fas fa-upload"></i> Submit Solution
                            </button>
                        </div>
                    </div>
                </div>
                
                <div class="code-editor">
                    <textarea id="codeEditor"><?php echo $previous_submission ? htmlspecialchars($previous_submission['code']) : ''; ?></textarea>
                </div>
                
                <div class="output-panel" id="output">
                    <div class="text-muted"><i class="fas fa-terminal"></i> Output will appear here...</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Loading Modal -->
    <div class="modal fade" id="loadingModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
        <div class="modal-dialog modal-sm">
            <div class="modal-content">
                <div class="modal-body text-center py-4">
                    <div class="spinner-border text-primary" role="status">
                        <span class="visually-hidden">Loading...</span>
                    </div>
                    <p class="mt-3 mb-0">Executing code...</p>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/6.65.7/codemirror.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/6.65.7/mode/python/python.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/6.65.7/mode/clike/clike.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/6.65.7/mode/javascript/javascript.min.js"></script>

    <script>
        // Initialize CodeMirror
        const editor = CodeMirror.fromTextArea(document.getElementById('codeEditor'), {
            lineNumbers: true,
            mode: '<?php echo $previous_submission ? getEditorMode($previous_submission['language']) : 'python'; ?>',
            theme: 'monokai',
            autoCloseBrackets: true,
            matchBrackets: true,
            indentUnit: 4,
            tabSize: 4,
            indentWithTabs: false,
            lineWrapping: false
        });

        const languageSelect = document.getElementById('languageSelect');
        const runBtn = document.getElementById('runBtn');
        const submitBtn = document.getElementById('submitBtn');
        const output = document.getElementById('output');
        const loadingModal = new bootstrap.Modal(document.getElementById('loadingModal'));

        // Language mode mapping
        const languageModes = {
            'python': 'python',
            'java': 'text/x-java',
            'cpp': 'text/x-c++src',
            'c': 'text/x-csrc',
            'javascript': 'javascript'
        };

        // Change editor mode when language is changed
        languageSelect.addEventListener('change', function() {
            const mode = languageModes[this.value] || 'python';
            editor.setOption('mode', mode);
        });

        // Run Code
        runBtn.addEventListener('click', function() {
            const code = editor.getValue().trim();
            const language = languageSelect.value;
            
            if (!code) {
                output.innerHTML = '<div class="text-warning"><i class="fas fa-exclamation-triangle"></i> Please write some code first!</div>';
                return;
            }
            
            runBtn.disabled = true;
            loadingModal.show();
            
            fetch('problem.php?id=<?php echo $problem_id; ?>', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-CSRF-Token': <?php echo json_encode(csrfToken()); ?>,
                },
                body: `action=run&code=${encodeURIComponent(code)}&language=${language}`
            })
            .then(response => response.json())
            .then(data => {
                loadingModal.hide();
                runBtn.disabled = false;
                
                if (data.success) {
                    const isCorrect = data.output.trim() === data.expected.trim();
                    output.innerHTML = `
                        <div class="mb-3">
                            <span class="badge ${isCorrect ? 'bg-success' : 'bg-warning'}">
                                <i class="fas ${isCorrect ? 'fa-check' : 'fa-times'}"></i> 
                                ${isCorrect ? 'Sample Test Passed' : 'Sample Test Failed'}
                            </span>
                            ${data.time ? `<span class="badge bg-info ms-2">${data.time}ms</span>` : ''}
                            ${data.memory ? `<span class="badge bg-info ms-1">${data.memory}KB</span>` : ''}
                        </div>
                        <div><strong>Your Output:</strong></div>
                        <pre class="bg-dark text-light p-2 mb-2" style="font-size: 12px;">${data.output || '(no output)'}</pre>
                        <div><strong>Expected Output:</strong></div>
                        <pre class="bg-dark text-light p-2" style="font-size: 12px;">${data.expected}</pre>
                    `;
                } else {
                    output.innerHTML = `
                        <div class="mb-2">
                            <span class="badge bg-danger"><i class="fas fa-times"></i> Execution Error</span>
                        </div>
                        <pre class="bg-danger text-white p-2" style="font-size: 12px;">${data.error}</pre>
                    `;
                }
            })
            .catch(error => {
                loadingModal.hide();
                runBtn.disabled = false;
                output.innerHTML = `<div class="text-danger"><i class="fas fa-exclamation-triangle"></i> Network error: ${error.message}</div>`;
            });
        });

        // Submit Code
        submitBtn.addEventListener('click', function() {
            const code = editor.getValue().trim();
            const language = languageSelect.value;
            
            if (!code) {
                output.innerHTML = '<div class="text-warning"><i class="fas fa-exclamation-triangle"></i> Please write some code first!</div>';
                return;
            }
            
            if (!confirm('Are you sure you want to submit this solution? This will be recorded as your official submission.')) {
                return;
            }
            
            submitBtn.disabled = true;
            loadingModal.show();
            
            fetch('problem.php?id=<?php echo $problem_id; ?>', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-CSRF-Token': <?php echo json_encode(csrfToken()); ?>,
                },
                body: `action=submit&code=${encodeURIComponent(code)}&language=${language}`
            })
            .then(response => response.json())
            .then(data => {
                loadingModal.hide();
                submitBtn.disabled = false;
                
                if (data.success) {
                    const statusClass = data.status === 'Accepted' ? 'bg-success' : 
                                      data.status === 'Wrong Answer' ? 'bg-warning' : 'bg-danger';
                    
                    output.innerHTML = `
                        <div class="mb-3">
                            <span class="badge ${statusClass}">
                                <i class="fas ${data.status === 'Accepted' ? 'fa-check' : 'fa-times'}"></i> 
                                ${data.status}
                            </span>
                            <span class="badge bg-info ms-2">Score: ${data.score}%</span>
                            ${data.time ? `<span class="badge bg-secondary ms-1">${data.time}ms</span>` : ''}
                            ${data.memory ? `<span class="badge bg-secondary ms-1">${data.memory}KB</span>` : ''}
                        </div>
                        <div class="text-light">Test Cases: ${data.passed}/${data.total} passed</div>
                        <div class="mt-2 text-success">
                            <i class="fas fa-check-circle"></i> Submission recorded successfully!
                        </div>
                        <div class="mt-2">
                            <a href="student_dashboard.php" class="btn btn-sm btn-outline-light">
                                <i class="fas fa-arrow-left"></i> Back to Dashboard
                            </a>
                        </div>
                    `;
                } else {
                    output.innerHTML = `<div class="text-danger"><i class="fas fa-exclamation-triangle"></i> Submission failed: ${data.error}</div>`;
                }
            })
            .catch(error => {
                loadingModal.hide();
                submitBtn.disabled = false;
                output.innerHTML = `<div class="text-danger"><i class="fas fa-exclamation-triangle"></i> Network error: ${error.message}</div>`;
            });
        });

        // Auto-resize editor
        function resizeEditor() {
            const container = document.querySelector('.code-editor');
            if (container) {
                const height = container.offsetHeight;
                editor.setSize(null, height);
            }
        }

        window.addEventListener('resize', resizeEditor);
        setTimeout(resizeEditor, 100);

        // Auto-save code to localStorage every 30 seconds
        setInterval(() => {
            const code = editor.getValue();
            if (code.trim()) {
                localStorage.setItem('problem_<?php echo $problem_id; ?>_code', code);
                localStorage.setItem('problem_<?php echo $problem_id; ?>_lang', languageSelect.value);
            }
        }, 30000);

        // Load auto-saved code if no previous submission
        <?php if (!$previous_submission): ?>
        const savedCode = localStorage.getItem('problem_<?php echo $problem_id; ?>_code');
        const savedLang = localStorage.getItem('problem_<?php echo $problem_id; ?>_lang');
        if (savedCode) {
            editor.setValue(savedCode);
        }
        if (savedLang) {
            languageSelect.value = savedLang;
            const mode = languageModes[savedLang] || 'python';
            editor.setOption('mode', mode);
        }
        <?php endif; ?>
    </script>
</body>
</html>

<?php
function getEditorMode($language) {
    $modes = [
        'python' => 'python',
        'java' => 'text/x-java', 
        'cpp' => 'text/x-c++src',
        'c' => 'text/x-csrc',
        'javascript' => 'javascript'
    ];
    return $modes[$language] ?? 'python';
}
?>