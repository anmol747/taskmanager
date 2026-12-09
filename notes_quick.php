<?php
// AJAX JSON endpoint backing the floating sticky-note button (visible on
// every page) so notes can be viewed/added/pinned/deleted without leaving
// whatever page the user is on. Mirrors notes.php's logic but as JSON,
// still scoped to the logged-in user's own notes only.
require_once __DIR__ . '/includes/auth.php';
header('Content-Type: application/json');

$u = current_user();
if (!$u) {
    http_response_code(401);
    echo json_encode(['error' => 'Not authenticated']);
    exit;
}

ensure_notes_table();

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    if (isset($_GET['projects'])) {
        $projects = $pdo->query('SELECT id, name, code FROM projects ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['projects' => $projects]);
        exit;
    }
    $stmt = $pdo->prepare('SELECT n.id, n.title, n.content, n.is_important, n.is_complete, n.updated_at, n.created_at,
        p.name AS project_name, p.code AS project_code
        FROM notes n LEFT JOIN projects p ON p.id = n.project_id
        WHERE n.user_id = ?
        ORDER BY n.is_complete ASC, n.is_important DESC, n.updated_at DESC LIMIT 50');
    $stmt->execute([$u['id']]);
    echo json_encode(['notes' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    exit;
}

if ($method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = $data['action'] ?? '';

    if ($action === 'add') {
        $projectId = (int)($data['project_id'] ?? 0) ?: null;
        $title = trim($data['title'] ?? '');
        $content = trim($data['content'] ?? '');
        $isImportant = !empty($data['is_important']) ? 1 : 0;
        if ($content === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Note cannot be empty']);
            exit;
        }
        $stmt = $pdo->prepare('INSERT INTO notes (user_id, project_id, title, content, is_important) VALUES (?,?,?,?,?)');
        $stmt->execute([$u['id'], $projectId, $title !== '' ? $title : null, $content, $isImportant]);
        echo json_encode(['status' => 'ok', 'id' => $pdo->lastInsertId()]);
        exit;
    }

    if ($action === 'toggle_important') {
        $noteId = (int)($data['id'] ?? 0);
        if ($noteId) {
            $stmt = $pdo->prepare('UPDATE notes SET is_important = 1 - is_important WHERE id = ? AND user_id = ?');
            $stmt->execute([$noteId, $u['id']]);
        }
        echo json_encode(['status' => 'ok']);
        exit;
    }

    if ($action === 'toggle_complete') {
        $noteId = (int)($data['id'] ?? 0);
        if ($noteId) {
            $stmt = $pdo->prepare('UPDATE notes SET is_complete = 1 - is_complete WHERE id = ? AND user_id = ?');
            $stmt->execute([$noteId, $u['id']]);
        }
        echo json_encode(['status' => 'ok']);
        exit;
    }

    if ($action === 'delete') {
        $noteId = (int)($data['id'] ?? 0);
        if ($noteId) {
            $stmt = $pdo->prepare('DELETE FROM notes WHERE id = ? AND user_id = ?');
            $stmt->execute([$noteId, $u['id']]);
        }
        echo json_encode(['status' => 'ok']);
        exit;
    }

    http_response_code(400);
    echo json_encode(['error' => 'Unknown action']);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
