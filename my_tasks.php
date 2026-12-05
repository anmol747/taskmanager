<?php
$page_title = 'My Tasks';
$active = 'my_tasks';
require_once __DIR__ . '/includes/layout_top.php';

$u = current_user();
$stmt = $pdo->prepare('SELECT t.*, p.name AS project_name
  FROM tasks t JOIN projects p ON p.id = t.project_id
  WHERE t.assignee_id = ? ORDER BY t.due_date IS NULL, t.due_date ASC');
$stmt->execute([$u['id']]);
$tasks = $stmt->fetchAll();

$now = time();
$overdue = $today = $later = [];
foreach ($tasks as $t) {
    if (in_array($t['status'], ['done', 'cancelled'])) continue;
    if (!$t['due_date']) { $later[] = $t; continue; }
    $due = strtotime($t['due_date']);
    if ($due < $now) $overdue[] = $t;
    elseif (date('Y-m-d', $due) === date('Y-m-d')) $today[] = $t;
    else $later[] = $t;
}

function render_group($title, $rows) {
    echo '<div class="card"><h3>' . h($title) . '</h3><table><tr><th>Title</th><th>Project</th><th>Status</th><th>Due</th></tr>';
    if (!$rows) echo '<tr><td colspan="4">Nothing here.</td></tr>';
    foreach ($rows as $t) {
        echo '<tr><td>' . h($t['title']) . '</td><td>' . h($t['project_name']) . '</td>';
        echo '<td><span class="badge badge-' . h($t['status']) . '">' . h(str_replace('_',' ',$t['status'])) . '</span></td>';
        echo '<td>' . ($t['due_date'] ? h(date('d M, H:i', strtotime($t['due_date']))) : '—') . '</td></tr>';
    }
    echo '</table></div>';
}

render_group('Overdue', $overdue);
render_group('Today', $today);
render_group('Later / no due date', $later);

require_once __DIR__ . '/includes/layout_bottom.php';
