<?php
// Returns the current unread-notification counts for the logged-in user,
// split by sidebar tab, e.g. {"my_tasks":2,"tasks":0}. Used by shell-animate.js
// to keep the nav badges live without a full page reload. Never marks
// anything as read — that only happens when the user actually opens the
// matching tab (see includes/layout_top.php).
require_once __DIR__ . '/includes/auth.php';
require_login();
header('Content-Type: application/json');

$u = current_user();
echo json_encode(get_unread_counts($u['id']));
