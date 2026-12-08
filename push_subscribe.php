<?php
// AJAX endpoint the browser calls after a user clicks "Enable notifications"
// and the Push API returns a subscription. Bare JSON endpoint, not a full
// page - so it requires auth.php directly, not layout_top.php.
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
$p256dh = trim($data['keys']['p256dh'] ?? '');
$auth = trim($data['keys']['auth'] ?? '');

if (!$endpoint || !$p256dh || !$auth) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing subscription fields']);
    exit;
}

ensure_push_subscriptions_table();

// One row per browser/device: if this exact endpoint already exists (e.g.
// re-subscribing, or a different user now on the same browser profile),
// re-point it at the current user rather than erroring on the unique key.
$stmt = $pdo->prepare(
    'INSERT INTO push_subscriptions (user_id, endpoint, p256dh, auth) VALUES (?,?,?,?)
     ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth = VALUES(auth)'
);
$stmt->execute([$u['id'], $endpoint, $p256dh, $auth]);

echo json_encode(['status' => 'ok']);
