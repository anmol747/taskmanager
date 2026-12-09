<?php
// AJAX endpoint the browser calls when a user switches the notifications
// toggle OFF. Deletes the matching row so this browser/device stops
// receiving pushes. Bare JSON endpoint, not a full page - requires
// auth.php directly, not layout_top.php.
require_once __DIR__ . '/includes/auth.php';

header('Content-Type: application/json');

$u = current_user();
if (!$u) {
    http_response_code(401);
    echo json_encode(['error' => 'Not authenticated']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
$endpoint = trim($data['endpoint'] ?? '');

if (!$endpoint) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing endpoint']);
    exit;
}

ensure_push_subscriptions_table();

// Scope the delete to this user so one user can't unsubscribe another's
// device by guessing/replaying an endpoint value.
$stmt = $pdo->prepare('DELETE FROM push_subscriptions WHERE endpoint = ? AND user_id = ?');
$stmt->execute([$endpoint, $u['id']]);

echo json_encode(['status' => 'ok']);
