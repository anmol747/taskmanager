<?php
// AJAX global search endpoint (topbar ⌘K-style search). Bare JSON endpoint,
// not a full page — so it requires auth.php directly, not layout_top.php.
require_once __DIR__ . '/includes/auth.php';

header('Content-Type: application/json');

$u = current_user();
if (!$u) {
    http_response_code(401);
    echo json_encode(['error' => 'Not authenticated']);
    exit;
}

$q = trim($_GET['q'] ?? '');

if (mb_strlen($q) < 2) {
    echo json_encode(['employees' => [], 'projects' => [], 'tasks' => []]);
    exit;
}

$like = '%' . $q . '%';

// Employees: active users whose name matches.
$empStmt = $pdo->prepare('SELECT id, name, designation FROM users WHERE active = 1 AND name LIKE ? ORDER BY name LIMIT 5');
$empStmt->execute([$like]);
$employees = $empStmt->fetchAll();

// Projects: name matches.
$projStmt = $pdo->prepare('SELECT id, name FROM projects WHERE name LIKE ? ORDER BY name LIMIT 5');
$projStmt->execute([$like]);
$projects = $projStmt->fetchAll();

// Tasks: scoped the same way board.php scopes the task list - admin sees
// everything, everyone else sees only tasks they're the assignee of. (Simpler
// fallback than replicating board.php's manager/department scoping exactly,
// per the build note for this endpoint.)
$taskParams = [$like];
$taskScopeSql = '';
if (!is_founder_or_hr($u)) {
    $taskScopeSql = ' AND assignee_id = ?';
    $taskParams[] = $u['id'];
}
$taskStmt = $pdo->prepare('SELECT id, title FROM tasks WHERE title LIKE ?' . $taskScopeSql . ' ORDER BY title LIMIT 5');
$taskStmt->execute($taskParams);
$tasks = $taskStmt->fetchAll();

echo json_encode([
    'employees' => $employees,
    'projects' => $projects,
    'tasks' => $tasks,
]);
