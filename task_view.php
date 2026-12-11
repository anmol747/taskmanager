<?php
$page_title = 'Task';
$active = '';
// Auth + POST handling run before layout_top.php (which echoes the page
// shell) so any header('Location: ...') redirect below can still be sent.
require_once __DIR__ . '/includes/auth.php';
require_login();

$u = current_user();
$taskId = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare('SELECT t.*, p.name AS project_name, p.code AS project_code,
    usr.name AS assignee_name, usr.department_id AS assignee_dept,
    creator.name AS creator_name, creator.designation AS creator_designation
  FROM tasks t
  JOIN projects p ON p.id = t.project_id
  LEFT JOIN users usr ON usr.id = t.assignee_id
  LEFT JOIN users creator ON creator.id = t.created_by
  WHERE t.id = ?');
$stmt->execute([$taskId]);
$task = $stmt->fetch();
if (!$task) {
    http_response_code(404);
    die('Task not found.');
}

$isAdmin = is_founder_or_hr($u);
// Anyone in the company can now view any task's details (the All Tasks list
// on Assign Task is open to everyone), but only the people actually
// involved - or admins/leads - can act on it (change status, reassign etc).
$canAct = $isAdmin
    || (int)$task['assignee_id'] === (int)$u['id']
    || (int)$task['created_by'] === (int)$u['id']
    || (is_lead($u) && $task['assignee_dept'] !== null && (int)$task['assignee_dept'] === (int)$u['department_id']);

// Editing the task itself (title, description, assignee, priority, due
// date) is for whoever assigned it, Founder/Hr, or the Team Lead of the
// assignee's department - not just anyone who happens to be assigned to it.
$canEdit = $isAdmin
    || (int)$task['created_by'] === (int)$u['id']
    || (is_lead($u) && $task['assignee_dept'] !== null && (int)$task['assignee_dept'] === (int)$u['department_id']);

if ($canEdit) {
    $editAssignable = $pdo->query('
        SELECT u.id, u.name, d.name AS department_name
        FROM users u LEFT JOIN departments d ON d.id = u.department_id
        WHERE u.active = 1 ORDER BY u.name
    ')->fetchAll();
    $editProjects = $pdo->query('SELECT id, name, code FROM projects ORDER BY name')->fetchAll();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_task'])) {
    if (!$canEdit) {
        die('You are not allowed to edit this task.');
    }
    $newProjectId = (int)($_POST['project_id'] ?? 0);
    $newTitle = trim($_POST['title'] ?? '');
    $newAssignee = $_POST['assignee_id'] ?: null;
    if (!$newProjectId || $newTitle === '') {
        die('Please choose a project and enter a title.');
    }
    $editAssignableIds = array_column($editAssignable, 'id');
    if ($newAssignee !== null && !in_array((int)$newAssignee, array_map('intval', $editAssignableIds), true)) {
        die('That person is not an active team member.');
    }

    $newDescription = sanitize_rich_text($_POST['description'] ?? '');
    $newDueDate = !empty($_POST['due_date']) ? date('Y-m-d H:i:s', strtotime($_POST['due_date'])) : null;
    $newPriority = $_POST['priority'] ?? $task['priority'];

    $oldAssigneeId = $task['assignee_id'];

    $stmt = $pdo->prepare('UPDATE tasks SET project_id = ?, title = ?, description = ?, assignee_id = ?, priority = ?, due_date = ? WHERE id = ?');
    $stmt->execute([$newProjectId, $newTitle, $newDescription, $newAssignee, $newPriority, $newDueDate, $taskId]);

    $log = $pdo->prepare('INSERT INTO activity_logs (task_id, user_id, action) VALUES (?,?,?)');
    $log->execute([$taskId, $u['id'], 'edited']);

    if ($newAssignee && (int)$newAssignee !== (int)$oldAssigneeId) {
        notify_user($newAssignee, $taskId, $u['name'] . ' assigned you "' . $newTitle . '".', $u['id'], 'my_tasks', true);
    }

    header('Location: /task_view.php?id=' . $taskId . '&edited=1');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_comment'])) {
    $body = trim($_POST['body'] ?? '');
    if ($body !== '') {
        // Notify everyone else already involved in this task: the assignee, the
        // person who created/assigned it, and anyone who has commented before —
        // except the person posting this comment.
        $recipients = [$task['assignee_id'], $task['created_by']];
        $priorCommenters = $pdo->prepare('SELECT DISTINCT user_id FROM comments WHERE task_id = ?');
        $priorCommenters->execute([$taskId]);
        foreach ($priorCommenters->fetchAll(PDO::FETCH_COLUMN) as $cid) {
            $recipients[] = $cid;
        }
        $recipients = array_unique(array_filter($recipients));

        $stmt = $pdo->prepare('INSERT INTO comments (task_id, user_id, body) VALUES (?,?,?)');
        $stmt->execute([$taskId, $u['id'], $body]);
        $log = $pdo->prepare('INSERT INTO activity_logs (task_id, user_id, action) VALUES (?,?,?)');
        $log->execute([$taskId, $u['id'], 'commented']);

        // Route each recipient's notification to the tab where they'd actually
        // see this task: the assignee uses My Tasks, the creator/assigner uses
        // Team Tasks; anyone else already on the thread (a prior commenter who
        // is neither) goes by their role - lead/founder/hr see it via Team
        // Tasks, everyone else via My Tasks.
        $otherIds = array_diff($recipients, [$task['assignee_id'], $task['created_by']]);
        $otherRoles = [];
        if ($otherIds) {
            $placeholders = implode(',', array_fill(0, count($otherIds), '?'));
            $roleStmt = $pdo->prepare("SELECT id, role FROM users WHERE id IN ($placeholders)");
            $roleStmt->execute(array_values($otherIds));
            foreach ($roleStmt->fetchAll() as $row) {
                $otherRoles[(int)$row['id']] = $row['role'];
            }
        }

        $msg = $u['name'] . ' commented on "' . $task['title'] . '".';
        foreach ($recipients as $rid) {
            if ((int)$rid === (int)$task['assignee_id']) {
                $tab = 'my_tasks';
            } elseif ((int)$rid === (int)$task['created_by']) {
                $tab = 'tasks';
            } else {
                $tab = in_array($otherRoles[(int)$rid] ?? '', ['founder', 'hr', 'manager'], true) ? 'tasks' : 'my_tasks';
            }
            notify_user($rid, $taskId, $msg, $u['id'], $tab);
        }
    }
    header('Location: /task_view.php?id=' . $taskId);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_attachment'])) {
    save_task_attachment($taskId, 'attachment', $u['id']);
    header('Location: /task_view.php?id=' . $taskId);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_task'])) {
    if (!$canEdit) {
        die('You are not allowed to delete this task.');
    }
    // Attachment rows cascade-delete with the task, but the uploaded files
    // themselves live on disk - remove those first so nothing is orphaned.
    $fileStmt = $pdo->prepare('SELECT stored_name FROM attachments WHERE task_id = ?');
    $fileStmt->execute([$taskId]);
    foreach ($fileStmt->fetchAll() as $f) {
        @unlink(__DIR__ . '/uploads/tasks/' . basename($f['stored_name']));
    }
    $pdo->prepare('DELETE FROM tasks WHERE id = ?')->execute([$taskId]);
    header('Location: /dashboard.php?task_deleted=1');
    exit;
}

require_once __DIR__ . '/includes/layout_top.php';

$comments = $pdo->prepare('SELECT c.*, usr.name AS author_name FROM comments c JOIN users usr ON usr.id = c.user_id WHERE c.task_id = ? ORDER BY c.created_at ASC');
$comments->execute([$taskId]);
$comments = $comments->fetchAll();

$attachments = $pdo->prepare('SELECT a.*, usr.name AS uploader_name FROM attachments a LEFT JOIN users usr ON usr.id = a.uploaded_by WHERE a.task_id = ? ORDER BY a.created_at DESC');
$attachments->execute([$taskId]);
$attachments = $attachments->fetchAll();
?>

<div class="card">
  <h3><?= h($task['task_code']) ?> &middot; <?= h($task['title']) ?></h3>
  <p style="color:#777;font-size:13px;">
    Project: <?= h($task['project_name']) ?> &nbsp;|&nbsp;
    Assigned to: <?= h($task['assignee_name'] ?? 'Unassigned') ?> &nbsp;|&nbsp;
    Priority: <?= h(ucfirst($task['priority'])) ?> &nbsp;|&nbsp;
    Status: <span class="badge badge-<?= h(status_badge_class($task['status'])) ?>"><?= h(status_label($task['status'])) ?></span> &nbsp;|&nbsp;
    Due: <?= $task['due_date'] ? h(date('d M, H:i', strtotime($task['due_date']))) : '&mdash;' ?>
  </p>
  <p style="background:var(--blush);color:var(--deep-maroon);display:inline-block;padding:4px 12px;border-radius:6px;font-size:13px;font-weight:bold;margin:0 0 12px;">
    Assigned by <?= h($task['creator_name'] ?? 'Unknown') ?><?= $task['creator_designation'] ? ' (' . h($task['creator_designation']) . ')' : '' ?>
  </p>
  <?php if ($task['description']): ?><div class="rte-display"><?= $task['description'] ?></div><?php endif; ?>
  <?php if (!empty($task['link_url'])): ?><p>Link: <a href="<?= h($task['link_url']) ?>" target="_blank" rel="noopener noreferrer"><?= h($task['link_url']) ?></a></p><?php endif; ?>

  <?php if ($canEdit): ?>
  <details style="margin-top:14px;">
    <summary class="btn" style="display:inline-block;cursor:pointer;">Edit task</summary>
    <?php if (($_GET['edited'] ?? '') === '1'): ?>
      <p style="background:#e6f7ec;color:#1a7a3f;padding:10px 14px;border-radius:8px;font-size:14px;margin-top:10px;">Task updated.</p>
    <?php endif; ?>
    <form method="post" style="margin-top:10px;">
      <div class="form-row">
        <div>
          <label>Project</label>
          <select name="project_id" required>
            <?php foreach ($editProjects as $p): ?>
              <option value="<?= (int)$p['id'] ?>" <?= (int)$p['id'] === (int)$task['project_id'] ? 'selected' : '' ?>><?= h($p['name']) ?> (<?= h($p['code']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div><label>Title</label><input type="text" name="title" value="<?= h($task['title']) ?>" required></div>
        <div>
          <label>Assign to</label>
          <select name="assignee_id">
            <option value="">Unassigned</option>
            <?php foreach ($editAssignable as $usr): ?>
              <option value="<?= (int)$usr['id'] ?>" <?= (int)$usr['id'] === (int)$task['assignee_id'] ? 'selected' : '' ?>><?= h($usr['name']) ?><?= $usr['department_name'] ? ' (' . h($usr['department_name']) . ')' : '' ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="form-row">
        <div>
          <label>Priority</label>
          <select name="priority">
            <?php foreach (['medium' => 'Medium', 'urgent' => 'Urgent', 'high' => 'High', 'low' => 'Low'] as $val => $label): ?>
              <option value="<?= $val ?>" <?= $task['priority'] === $val ? 'selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label>Deadline (date &amp; time)</label>
          <input type="datetime-local" name="due_date" value="<?= $task['due_date'] ? h(date('Y-m-d\TH:i', strtotime($task['due_date']))) : '' ?>">
        </div>
      </div>
      <label>Description &mdash; what to do</label>
      <div class="rte">
        <div class="rte-toolbar">
          <button type="button" data-cmd="bold"><b>B</b></button>
          <button type="button" data-cmd="italic"><i>I</i></button>
          <button type="button" data-cmd="underline"><u>U</u></button>
          <button type="button" data-cmd="insertUnorderedList">&bull; List</button>
          <button type="button" data-cmd="insertOrderedList">1. List</button>
        </div>
        <div class="rte-editor" contenteditable="true" data-placeholder="Describe the task... paste a link here if needed"></div>
        <input type="hidden" name="description" value="<?= h($task['description']) ?>">
      </div>
      <button class="btn" type="submit" name="edit_task">Save changes</button>
    </form>
  </details>
  <form method="post" id="deleteTaskForm" style="margin-top:14px;display:inline-block;">
    <input type="hidden" name="delete_task" value="1">
    <button class="btn" type="submit" style="background:#C9473F;border-color:#C9473F;">Delete Task</button>
  </form>
  <script>
  (function () {
    var f = document.getElementById('deleteTaskForm');
    if (f) {
      f.addEventListener('submit', function (e) {
        if (!confirm('Delete this task permanently? This also removes its comments and attachments. This cannot be undone.')) {
          e.preventDefault();
        }
      });
    }
  })();
  </script>
  <?php endif; ?>

  <?php if ($attachments): ?>
  <div style="margin-top:14px;">
    <strong style="font-size:13px;">Files attached:</strong>
    <ul style="margin:6px 0 0;padding-left:18px;">
      <?php foreach ($attachments as $a): ?>
        <li style="font-size:13px;">
          <a href="/uploads/tasks/<?= h($a['stored_name']) ?>" download="<?= h($a['original_name']) ?>">&#128206; <?= h($a['original_name']) ?></a>
          <span style="color:#999;"> &ndash; uploaded by <?= h($a['uploader_name'] ?? 'Unknown') ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
  <?php endif; ?>
</div>

<div class="card">
  <h3>Attachments</h3>
  <table>
    <tr><th>File</th><th>Uploaded by</th><th>Date</th></tr>
    <?php foreach ($attachments as $a): ?>
      <tr>
        <td><a href="/uploads/tasks/<?= h($a['stored_name']) ?>" download="<?= h($a['original_name']) ?>"><?= h($a['original_name']) ?></a></td>
        <td><?= h($a['uploader_name'] ?? 'Unknown') ?></td>
        <td><?= h(date('d M, H:i', strtotime($a['created_at']))) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$attachments): ?><tr><td colspan="3">No files yet.</td></tr><?php endif; ?>
  </table>
  <form method="post" enctype="multipart/form-data" style="margin-top:10px;display:flex;gap:8px;align-items:center;">
    <input type="file" name="attachment" required>
    <button class="btn" type="submit" name="add_attachment">Upload</button>
  </form>
</div>

<div class="card">
  <h3>Comments</h3>
  <?php foreach ($comments as $c): ?>
    <div style="border-bottom:1px solid #eee;padding:8px 0;">
      <strong><?= h($c['author_name']) ?></strong>
      <span style="color:#999;font-size:12px;"><?= h(date('d M, H:i', strtotime($c['created_at']))) ?></span>
      <p style="margin:4px 0 0;"><?= nl2br(h($c['body'])) ?></p>
    </div>
  <?php endforeach; ?>
  <?php if (!$comments): ?><p style="color:#777;">No comments yet.</p><?php endif; ?>
  <form method="post" style="margin-top:10px;">
    <textarea name="body" rows="2" placeholder="Write a comment..." required></textarea>
    <button class="btn" type="submit" name="add_comment">Post comment</button>
  </form>
</div>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
