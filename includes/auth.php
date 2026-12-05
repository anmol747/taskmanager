<?php
session_start();
require_once __DIR__ . '/../config/db.php';

function current_user() {
    return $_SESSION['user'] ?? null;
}

function require_login() {
    if (!current_user()) {
        header('Location: /login.php');
        exit;
    }
}

function require_role($roles) {
    require_login();
    $roles = (array) $roles;
    if (!in_array(current_user()['role'], $roles, true)) {
        http_response_code(403);
        die('You do not have access to this page.');
    }
}

function attempt_login($email, $password) {
    global $pdo;
    $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? AND active = 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if ($user && password_verify($password, $user['password_hash'])) {
        unset($user['password_hash']);
        $_SESSION['user'] = $user;
        return true;
    }
    return false;
}

function logout() {
    $_SESSION = [];
    session_destroy();
}

function h($str) {
    return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
}

// Simplified 3-state status shown to employees (Pending / Processing / Complete).
// Maps onto the richer internal enum so nothing already in the database breaks.
function simple_status_options() {
    return ['todo' => 'Pending', 'in_progress' => 'Processing', 'done' => 'Complete'];
}

function status_label($status) {
    $map = [
        'todo' => 'Pending', 'on_hold' => 'Pending', 'cancelled' => 'Pending',
        'in_progress' => 'Processing', 'in_review' => 'Processing', 'changes_requested' => 'Processing',
        'approved' => 'Complete', 'done' => 'Complete',
    ];
    return $map[$status] ?? ucfirst(str_replace('_', ' ', $status));
}

function status_badge_class($status) {
    $map = [
        'todo' => 'todo', 'on_hold' => 'todo', 'cancelled' => 'todo',
        'in_progress' => 'in_progress', 'in_review' => 'in_progress', 'changes_requested' => 'in_progress',
        'approved' => 'done', 'done' => 'done',
    ];
    return $map[$status] ?? 'todo';
}

// A "Team Lead" is simply a user with the manager role, scoped to their own department.
function is_lead($user) {
    return $user['role'] === 'manager';
}

function is_founder_or_hr($user) {
    return $user['role'] === 'admin';
}
