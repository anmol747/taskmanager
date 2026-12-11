<?php
// Small JSON endpoint behind the Punch In/Out popup and header switch, so
// punching in/out doesn't navigate away from whatever page you're on.
require_once __DIR__ . '/includes/auth.php';
require_login();
header('Content-Type: application/json');

$u = current_user();
ensure_attendance_table();
$action = $_POST['action'] ?? '';

if ($action === 'punch_in') {
    $open = current_open_attendance($u);
    if (!$open) {
        $mode = ($_POST['mode'] ?? 'office') === 'remote' ? 'remote' : 'office';
        $pdo->prepare('INSERT INTO attendance (user_id, date, clock_in, mode) VALUES (?, CURDATE(), NOW(), ?)')
            ->execute([$u['id'], $mode]);
    }
} elseif ($action === 'punch_out') {
    $pdo->prepare('UPDATE attendance SET clock_out = NOW() WHERE user_id = ? AND clock_in IS NOT NULL AND clock_out IS NULL')
        ->execute([$u['id']]);
} else {
    echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
    exit;
}

$open = current_open_attendance($u);
echo json_encode([
    'ok' => true,
    'punched_in' => (bool) $open,
    'since' => $open ? date('h:i A', strtotime($open['clock_in'])) : null,
]);
