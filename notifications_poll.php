<?php
require_once __DIR__ . '/includes/auth.php';
require_login();
header('Content-Type: application/json');

$u = current_user();
ensure_notifications_table();

$stmt = $pdo->prepare('SELECT id, task_id, message, created_at FROM notifications WHERE user_id = ? AND is_read = 0 ORDER BY created_at ASC LIMIT 20');
$stmt->execute([$u['id']]);
$rows = $stmt->fetchAll();

if ($rows) {
    $ids = array_column($rows, 'id');
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id IN ($placeholders)")->execute($ids);
}

echo json_encode(array_map(function ($r) {
    return [
        'message' => $r['message'],
        'task_id' => $r['task_id'] ? (int)$r['task_id'] : null,
        'url' => $r['task_id'] ? ('/task_view.php?id=' . (int)$r['task_id']) : null,
    ];
}, $rows));
