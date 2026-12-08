<?php
$page_title = 'Board';
$active = 'board';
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

    $check = $pdo->prepare('SELECT assignee_id, created_by, title FROM tasks WHERE id = ?');
    $check->execute([$taskId]);
    $row = $check->fetch();
    $isHolder = $row && (int)$row['assignee_id'] === (int)$u['id'];

    if (!$row || !($isHolder || is_founder_or_hr($u))) {
        echo json_encode(['ok' => false, 'error' => 'You cannot move this task.']);
        exit;
    }

    $stmt = $pdo->prepare('UPDATE tasks SET status = ? WHERE id = ?');
    $stmt->execute([$newStatus, $taskId]);
    $log = $pdo->prepare('INSERT INTO activity_logs (task_id, user_id, action, new_value) VALUES (?,?,?,?)');
    $log->execute([$taskId, $u['id'], 'status_changed', $newStatus]);

    if ($newStatus === 'done') {
        notify_user($row['created_by'], $taskId, $u['name'] . ' marked "' . $row['title'] . '" as Complete.', $u['id'], 'tasks');
    }

    echo json_encode(['ok' => true, 'badge_class' => status_badge_class($newStatus)]);
    exit;
}

// Scope: founder/HR see everything, Team Leads see their department, everyone
// else sees only their own tasks - same scoping used across the app.
$params = [];
$scopeSql = '';
if (is_founder_or_hr($u)) {
    // no restriction
} elseif (is_lead($u)) {
    $scopeSql = ' AND (assignee.department_id = ? OR t.assignee_id = ?)';
    $params[] = $u['department_id'];
    $params[] = $u['id'];
} else {
    $scopeSql = ' AND t.assignee_id = ?';
    $params[] = $u['id'];
}

$projects = $pdo->query('SELECT id, name FROM projects ORDER BY name')->fetchAll();

$projectFilter = (int)($_GET['project_id'] ?? 0);
$mineOnly = isset($_GET['mine']) && $_GET['mine'] === '1';

$sql = "SELECT t.id, t.title, t.status, t.priority, t.due_date,
    p.name AS project_name,
    a.id AS assignee_id, a.name AS assignee_name
  FROM tasks t
  JOIN projects p ON p.id = t.project_id
  LEFT JOIN users a ON a.id = t.assignee_id
  LEFT JOIN users assignee ON assignee.id = t.assignee_id
  WHERE t.status NOT IN ('cancelled')" . $scopeSql;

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
?>
<div class="card" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
  <form method="get" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:0;">
    <select name="project_id" onchange="this.form.submit()" style="width:auto;margin-bottom:0;">
      <option value="0">All projects</option>
      <?php foreach ($projects as $p): ?>
        <option value="<?= (int)$p['id'] ?>" <?= $projectFilter === (int)$p['id'] ? 'selected' : '' ?>><?= h($p['name']) ?></option>
      <?php endforeach; ?>
    </select>
    <label style="display:flex;align-items:center;gap:6px;font-size:13px;">
      <input type="checkbox" name="mine" value="1" onchange="this.form.submit()" <?= $mineOnly ? 'checked' : '' ?> style="width:auto;">
      Mine only
    </label>
  </form>
</div>

<div id="board-error" style="display:none;background:#fbdede;color:#a52a2a;padding:8px 12px;border-radius:6px;margin-bottom:10px;font-size:13px;"></div>

<div class="board-columns" style="display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;">
  <?php foreach ($columns as $label => $dbStatus): ?>
    <div class="board-column" data-column="<?= h($label) ?>" style="background:var(--surface-2,#f7f3ef);border-radius:12px;padding:10px;min-height:120px;">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;padding:0 2px;">
        <span style="font-size:13px;font-weight:600;color:var(--charcoal);"><?= h($label) ?></span>
        <span class="board-col-count" style="font-size:12px;color:#999;"><?= count($byColumn[$label]) ?></span>
      </div>
      <div class="board-column-body" style="display:flex;flex-direction:column;gap:8px;min-height:40px;">
        <?php foreach ($byColumn[$label] as $t):
          $canMove = (int)$t['assignee_id'] === (int)$u['id'] || is_founder_or_hr($u);
        ?>
          <div class="board-card" draggable="<?= $canMove ? 'true' : 'false' ?>" data-task-id="<?= (int)$t['id'] ?>"
               style="background:#fff;border:1px solid #e6e0d8;border-radius:10px;padding:10px;<?= $canMove ? 'cursor:grab;' : 'opacity:.85;' ?>">
            <a href="/task_view.php?id=<?= (int)$t['id'] ?>" style="font-size:13px;font-weight:600;color:var(--charcoal);display:block;margin-bottom:6px;text-decoration:none;"><?= h($t['title']) ?></a>
            <div style="display:flex;justify-content:space-between;align-items:center;">
              <span style="background:#f1e4e7;color:var(--deep-maroon);font-size:11px;border-radius:999px;padding:2px 8px;max-width:70%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= h($t['project_name']) ?></span>
              <span class="board-avatar" title="<?= h($t['assignee_name'] ?: 'Unassigned') ?>" style="width:22px;height:22px;border-radius:50%;background:var(--maroon);color:#fff;font-size:10px;display:flex;align-items:center;justify-content:center;flex-shrink:0;"><?= h(board_initials($t['assignee_name'])) ?></span>
            </div>
            <?php if ($t['due_date']): ?>
              <div style="font-size:11px;color:#999;margin-top:6px;"><?= h(date('d M', strtotime($t['due_date']))) ?></div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<style>
@media (max-width: 900px) {
  .board-columns { grid-template-columns: repeat(2, minmax(0,1fr)) !important; }
}
@media (max-width: 560px) {
  .board-columns { grid-template-columns: 1fr !important; }
}
.board-card[draggable="true"]:active { cursor: grabbing; }
.board-column.drag-over { outline: 2px dashed var(--maroon); outline-offset: -2px; }
</style>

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
