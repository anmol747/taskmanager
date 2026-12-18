<?php
$page_title = 'Board';
$active = 'board';
require_once __DIR__ . '/includes/auth.php';
require_permission('board');
require_once __DIR__ . '/includes/layout_top.php';

$u = current_user();

// AJAX endpoint: drag-drop drops a card into a new column, which posts the
// task id + column label here. Same permission rule as the My Tasks status
// dropdown - only the person holding the task (or an admin) can move it.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['move_task'])) {
    header('Content-Type: application/json');
    $taskId = (int)($_POST['task_id'] ?? 0);
    $columnLabel = $_POST['column'] ?? '';
    $columns = board_columns();

    if (!$taskId || !isset($columns[$columnLabel])) {
        echo json_encode(['ok' => false, 'error' => 'Invalid request.']);
        exit;
    }
    $newStatus = $columns[$columnLabel];

    $check = $pdo->prepare('SELECT assignee_id, created_by, title, status FROM tasks WHERE id = ?');
    $check->execute([$taskId]);
    $row = $check->fetch();
    $isHolder = $row && (int)$row['assignee_id'] === (int)$u['id'];

    if (!$row || !($isHolder || is_founder_or_hr($u))) {
        echo json_encode(['ok' => false, 'error' => 'You cannot move this task.']);
        exit;
    }

    $stmt = $pdo->prepare('UPDATE tasks SET status = ? WHERE id = ?');
    $stmt->execute([$newStatus, $taskId]);
    apply_task_status_timer($taskId, $row['status'], $newStatus);
    $log = $pdo->prepare('INSERT INTO activity_logs (task_id, user_id, action, new_value) VALUES (?,?,?,?)');
    $log->execute([$taskId, $u['id'], 'status_changed', $newStatus]);

    if ($newStatus === 'done') {
        notify_user($row['created_by'], $taskId, $u['name'] . ' marked "' . $row['title'] . '" as Complete.', $u['id'], 'tasks');
    }

    echo json_encode(['ok' => true, 'badge_class' => status_badge_class($newStatus)]);
    exit;
}

// The Board is a shared, company-wide view - everyone sees every task
// regardless of role or department, so anyone can see the whole team's
// work status at a glance. The "Mine" toggle below is just a personal
// filter on top of that, not a visibility restriction.
$params = [];

$projects = $pdo->query('SELECT id, name FROM projects ORDER BY name')->fetchAll();

$projectFilter = (int)($_GET['project_id'] ?? 0);
$mineOnly = isset($_GET['mine']) && $_GET['mine'] === '1';

// Completed tasks stay on the Board only through the day they were
// completed - from the next day on they drop off here (nothing is
// deleted; they're still fully visible via My Tasks / Team Tasks /
// task search / the dated Completed lists, which is where someone
// looks a task up by its finished status later).
$sql = "SELECT t.id, t.title, t.status, t.priority, t.due_date, t.project_id,
    p.name AS project_name,
    a.id AS assignee_id, a.name AS assignee_name,
    c.name AS creator_name,
    (SELECT MAX(al.created_at) FROM activity_logs al WHERE al.task_id = t.id AND al.action = 'status_changed' AND al.new_value = 'done') AS completed_at
  FROM tasks t
  JOIN projects p ON p.id = t.project_id
  LEFT JOIN users a ON a.id = t.assignee_id
  LEFT JOIN users c ON c.id = t.created_by
  WHERE t.status NOT IN ('cancelled')
    AND (t.status != 'done' OR (SELECT MAX(al.created_at) FROM activity_logs al WHERE al.task_id = t.id AND al.action = 'status_changed' AND al.new_value = 'done') >= CURDATE())";

if ($projectFilter) { $sql .= ' AND t.project_id = ?'; $params[] = $projectFilter; }
if ($mineOnly) { $sql .= ' AND t.assignee_id = ?'; $params[] = $u['id']; }
$sql .= ' ORDER BY t.due_date IS NULL, t.due_date ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$tasks = $stmt->fetchAll();

$columns = board_columns();
$byColumn = array_fill_keys(array_keys($columns), []);
foreach ($tasks as $t) {
    $label = status_label($t['status']);
    if (isset($byColumn[$label])) $byColumn[$label][] = $t;
}

function board_initials($name) {
    if (!$name) return '?';
    $parts = preg_split('/\s+/', trim($name));
    $initials = strtoupper(substr($parts[0], 0, 1) . (count($parts) > 1 ? substr(end($parts), 0, 1) : ''));
    return $initials;
}

// Project tag colors — a fixed pastel palette cycled by project id, so each
// project reads as a consistent colored chip across the board (same idea as
// the show tags in the Tallo reference board).
function project_chip_style($projectId) {
    $palette = [
        ['bg' => '#F3DEDE', 'text' => '#8A2C2C'],
        ['bg' => '#E3E8F5', 'text' => '#30457A'],
        ['bg' => '#E2EFE0', 'text' => '#2E6B3E'],
        ['bg' => '#F6E8D2', 'text' => '#8A5A1B'],
        ['bg' => '#E8E1F3', 'text' => '#5A3A8A'],
        ['bg' => '#DDEFEF', 'text' => '#2A6E6E'],
    ];
    return $palette[$projectId % count($palette)];
}

$columnDotColors = ['Pending' => '#999', 'Processing' => '#3B6FD4', 'Review' => '#C98A3A', 'Complete' => '#3FA05C'];
$priorityColors = ['urgent' => '#C9473F', 'high' => '#C98A3A', 'medium' => '#3B6FD4', 'low' => '#999'];

// Preserve the current filters when switching the Everyone/Mine toggle or a
// project chip, so clicking one doesn't reset the other.
function board_filter_url($overrides) {
    $params = array_merge(['project_id' => $_GET['project_id'] ?? 0, 'mine' => $_GET['mine'] ?? ''], $overrides);
    $params = array_filter($params, fn($v) => $v !== '' && $v !== 0 && $v !== '0');
    return '/board.php' . ($params ? '?' . http_build_query($params) : '');
}
?>
<div class="sage-wrap">
  <div class="chip-row">
    <span class="pill-toggle">
      <a href="<?= h(board_filter_url(['mine' => ''])) ?>" class="<?= !$mineOnly ? 'active' : '' ?>">Everyone</a>
      <a href="<?= h(board_filter_url(['mine' => '1'])) ?>" class="<?= $mineOnly ? 'active' : '' ?>">Mine</a>
    </span>
    <a href="<?= h(board_filter_url(['project_id' => ''])) ?>" class="chip" style="background:<?= !$projectFilter ? 'var(--teal)' : '#fff' ?>;color:<?= !$projectFilter ? '#fff' : '#555' ?>;">All projects</a>
    <?php foreach ($projects as $p): $style = project_chip_style((int)$p['id']); ?>
      <a href="<?= h(board_filter_url(['project_id' => (int)$p['id']])) ?>" class="chip" style="background:<?= $projectFilter === (int)$p['id'] ? h($style['text']) : h($style['bg']) ?>;color:<?= $projectFilter === (int)$p['id'] ? '#fff' : h($style['text']) ?>;">
        <span class="chip-dot" style="background:<?= h($style['text']) ?>;"></span><?= h($p['name']) ?>
      </a>
    <?php endforeach; ?>
  </div>

  <div id="board-error" style="display:none;background:#fbdede;color:#a52a2a;padding:8px 12px;border-radius:6px;margin-bottom:10px;font-size:13px;"></div>

  <div class="board-columns">
    <?php foreach ($columns as $label => $dbStatus): ?>
      <div class="board-column" data-column="<?= h($label) ?>">
        <div class="board-col-head">
          <span class="dot" style="background:<?= h($columnDotColors[$label]) ?>;"></span>
          <span class="title"><?= h($label) ?></span>
          <span class="count board-col-count"><?= count($byColumn[$label]) ?></span>
        </div>
        <div class="board-column-body">
          <?php foreach ($byColumn[$label] as $t):
            $canMove = (int)$t['assignee_id'] === (int)$u['id'] || is_founder_or_hr($u);
            $chip = project_chip_style((int)$t['project_id'] ?? 0);
            $prColor = $priorityColors[$t['priority']] ?? '#999';
          ?>
            <div class="board-card" draggable="<?= $canMove ? 'true' : 'false' ?>" data-task-id="<?= (int)$t['id'] ?>" <?= $canMove ? '' : 'style="opacity:.8;"' ?>>
              <div class="board-card-top">
                <span class="chip" style="background:<?= h($chip['bg']) ?>;color:<?= h($chip['text']) ?>;"><?= h($t['project_name']) ?></span>
                <span class="priority-flag" style="color:<?= h($prColor) ?>;"><?= h(ucfirst($t['priority'])) ?></span>
              </div>
              <a href="/task_view.php?id=<?= (int)$t['id'] ?>" class="board-card-title"><?= h($t['title']) ?></a>
              <div class="board-card-assign">
                <span>To: <?= h($t['assignee_name'] ?: 'Unassigned') ?></span>
                <?php if ($t['creator_name']): ?>
                  <span class="board-card-assign-sep">|</span>
                  <span>From: <?= h($t['creator_name']) ?></span>
                <?php endif; ?>
              </div>
              <div class="board-card-foot">
                <span class="due-pill"><?= $t['due_date'] ? icon('clock', 14) . ' ' . h(date('d M', strtotime($t['due_date']))) : 'No due date' ?></span>
                <span class="board-avatar" title="<?= h($t['assignee_name'] ?: 'Unassigned') ?>"><?= h(board_initials($t['assignee_name'])) ?></span>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  var columns = document.querySelectorAll('.board-column');
  var errorBox = document.getElementById('board-error');
  var dragged = null;

  document.querySelectorAll('.board-card[draggable="true"]').forEach(function (card) {
    card.addEventListener('dragstart', function (e) {
      dragged = card;
      e.dataTransfer.effectAllowed = 'move';
      e.dataTransfer.setData('text/plain', card.dataset.taskId);
    });
  });

  columns.forEach(function (col) {
    col.addEventListener('dragover', function (e) {
      e.preventDefault();
      col.classList.add('drag-over');
    });
    col.addEventListener('dragleave', function () {
      col.classList.remove('drag-over');
    });
    col.addEventListener('drop', function (e) {
      e.preventDefault();
      col.classList.remove('drag-over');
      if (!dragged) return;
      var fromColumn = dragged.closest('.board-column');
      var toColumn = col;
      var taskId = dragged.dataset.taskId;
      var targetLabel = toColumn.dataset.column;

      if (fromColumn === toColumn) return;

      var fromBody = fromColumn.querySelector('.board-column-body');
      var toBody = toColumn.querySelector('.board-column-body');
      var originalParent = fromBody;
      var originalNext = dragged.nextSibling;

      toBody.appendChild(dragged);
      updateCounts();

      var body = new URLSearchParams();
      body.set('move_task', '1');
      body.set('task_id', taskId);
      body.set('column', targetLabel);

      fetch('/board.php', { method: 'POST', body: body, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data.ok) {
            originalParent.insertBefore(dragged, originalNext);
            updateCounts();
            showError(data.error || 'Could not move the task.');
          }
        })
        .catch(function () {
          originalParent.insertBefore(dragged, originalNext);
          updateCounts();
          showError('Could not reach the server. Try again.');
        });

      dragged = null;
    });
  });

  function updateCounts() {
    columns.forEach(function (col) {
      var count = col.querySelectorAll('.board-card').length;
      col.querySelector('.board-col-count').textContent = count;
    });
  }

  function showError(msg) {
    errorBox.textContent = msg;
    errorBox.style.display = 'block';
    setTimeout(function () { errorBox.style.display = 'none'; }, 4000);
  }
});
</script>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
