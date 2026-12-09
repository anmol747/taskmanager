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
    $stmt = $pdo->prepare('SELECT id, title, content, is_important, updated_at FROM notes WHERE user_id = ? ORDER BY is_important DESC, updated_at DESC LIMIT 50');
    $stmt->execute([$u['id']]);
    echo json_encode(['notes' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    exit;
}

if ($method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = $data['action'] ?? '';

    if ($action === 'add') {
        $title = trim($data['title'] ?? '');
        $content = trim($data['content'] ?? '');
        $isImportant = !empty($data['is_important']) ? 1 : 0;
        if ($content === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Note cannot be empty']);
            exit;
        }
        $stmt = $pdo->prepare('INSERT INTO notes (user_id, title, content, is_important) VALUES (?,?,?,?)');
        $stmt->execute([$u['id'], $title !== '' ? $title : null, $content, $isImportant]);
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
