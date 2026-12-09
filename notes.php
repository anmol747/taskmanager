<?php
$page_title = 'Notes';
$active = 'notes';
// Auth + POST handling run before layout_top.php (which echoes the page
// shell) so any header('Location: ...') redirect below can still be sent.
require_once __DIR__ . '/includes/auth.php';
require_login();

$u = current_user();
ensure_notes_table();

// Personal notes: every note is private to the user who wrote it - there is
// no sharing/assignment here, just a reminder pad each person keeps for
// their own important points and tasks. A note can optionally be linked to
// a project for context, and marked complete once it's done.

$projectsForNotes = $pdo->query('SELECT id, name, code FROM projects ORDER BY name')->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_note'])) {
    $projectId = (int)($_POST['project_id'] ?? 0) ?: null;
    $title = trim($_POST['title'] ?? '');
    $content = trim($_POST['content'] ?? '');
    $isImportant = isset($_POST['is_important']) ? 1 : 0;

    if ($content !== '') {
        $stmt = $pdo->prepare('INSERT INTO notes (user_id, project_id, title, content, is_important) VALUES (?,?,?,?,?)');
        $stmt->execute([$u['id'], $projectId, $title !== '' ? $title : null, $content, $isImportant]);
    }
    header('Location: /notes.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_note'])) {
    $noteId = (int)($_POST['note_id'] ?? 0);
    $projectId = (int)($_POST['project_id'] ?? 0) ?: null;
    $title = trim($_POST['title'] ?? '');
    $content = trim($_POST['content'] ?? '');
    $isImportant = isset($_POST['is_important']) ? 1 : 0;

    if ($noteId && $content !== '') {
        // Scoped to user_id so a note's owner is the only one who can edit it.
        $stmt = $pdo->prepare('UPDATE notes SET project_id = ?, title = ?, content = ?, is_important = ? WHERE id = ? AND user_id = ?');
        $stmt->execute([$projectId, $title !== '' ? $title : null, $content, $isImportant, $noteId, $u['id']]);
    }
    header('Location: /notes.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_important'])) {
    $noteId = (int)($_POST['note_id'] ?? 0);
    if ($noteId) {
        $stmt = $pdo->prepare('UPDATE notes SET is_important = 1 - is_important WHERE id = ? AND user_id = ?');
        $stmt->execute([$noteId, $u['id']]);
    }
    header('Location: /notes.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_complete'])) {
    $noteId = (int)($_POST['note_id'] ?? 0);
    if ($noteId) {
        $stmt = $pdo->prepare('UPDATE notes SET is_complete = 1 - is_complete WHERE id = ? AND user_id = ?');
        $stmt->execute([$noteId, $u['id']]);
    }
    header('Location: /notes.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_note'])) {
    $noteId = (int)($_POST['delete_note'] ?? 0);
    if ($noteId) {
        $stmt = $pdo->prepare('DELETE FROM notes WHERE id = ? AND user_id = ?');
        $stmt->execute([$noteId, $u['id']]);
    }
    header('Location: /notes.php');
    exit;
}

$editingId = isset($_GET['edit']) ? (int)$_GET['edit'] : 0;
$editingNote = null;
if ($editingId) {
    $stmt = $pdo->prepare('SELECT * FROM notes WHERE id = ? AND user_id = ?');
    $stmt->execute([$editingId, $u['id']]);
    $editingNote = $stmt->fetch();
    if (!$editingNote) { $editingId = 0; }
}

// Incomplete notes first (important ones pinned within that group), then
// completed notes at the bottom, newest first within each group.
$stmt = $pdo->prepare('SELECT n.*, p.name AS project_name, p.code AS project_code
    FROM notes n
    LEFT JOIN projects p ON p.id = n.project_id
    WHERE n.user_id = ?
    ORDER BY n.is_complete ASC, n.is_important DESC, n.updated_at DESC');
$stmt->execute([$u['id']]);
$allNotes = $stmt->fetchAll();

require_once __DIR__ . '/includes/layout_top.php';
?>
<div class="card">
  <h3 style="margin-top:0;">New Note</h3>
  <form method="post">
    <label>Project <span style="font-weight:normal;color:#888;">(optional)</span></label>
    <select name="project_id">
      <option value="">No project</option>
      <?php foreach ($projectsForNotes as $p): ?>
        <option value="<?= (int)$p['id'] ?>"><?= h($p['name']) ?> (<?= h($p['code']) ?>)</option>
      <?php endforeach; ?>
    </select>
    <label>Title <span style="font-weight:normal;color:#888;">(optional)</span></label>
    <input type="text" name="title" placeholder="e.g. Client follow-up">
    <label>Description</label>
    <textarea name="content" rows="3" placeholder="Write a reminder, important point, or task for yourself..." required></textarea>
    <label style="display:flex;align-items:center;gap:8px;font-weight:normal;margin-top:6px;">
      <input type="checkbox" name="is_important" style="width:auto;"> Mark as important
    </label>
    <input type="hidden" name="create_note" value="1">
    <button class="btn" type="submit" style="margin-top:10px;">Add note</button>
  </form>
</div>

<div class="card">
  <h3 style="margin-top:0;">My Notes</h3>
  <?php if (!$allNotes): ?>
    <p style="color:#888;">No notes yet. Add one above to keep track of reminders, important points, or tasks.</p>
  <?php endif; ?>

  <?php foreach ($allNotes as $note): ?>
    <?php if ($editingId === (int)$note['id']): ?>
      <div class="card" style="background:#FCF5EA;box-shadow:none;margin-bottom:14px;">
        <form method="post">
          <label>Project</label>
          <select name="project_id">
            <option value="">No project</option>
            <?php foreach ($projectsForNotes as $p): ?>
              <option value="<?= (int)$p['id'] ?>" <?= (int)$note['project_id'] === (int)$p['id'] ? 'selected' : '' ?>><?= h($p['name']) ?> (<?= h($p['code']) ?>)</option>
            <?php endforeach; ?>
          </select>
          <label>Title</label>
          <input type="text" name="title" value="<?= h($note['title'] ?? '') ?>">
          <label>Description</label>
          <textarea name="content" rows="3" required><?= h($note['content']) ?></textarea>
          <label style="display:flex;align-items:center;gap:8px;font-weight:normal;margin-top:6px;">
            <input type="checkbox" name="is_important" style="width:auto;" <?= $note['is_important'] ? 'checked' : '' ?>> Mark as important
          </label>
          <input type="hidden" name="note_id" value="<?= (int)$note['id'] ?>">
          <input type="hidden" name="update_note" value="1">
          <div style="margin-top:10px;display:flex;gap:8px;">
            <button class="btn" type="submit">Save</button>
            <a href="/notes.php" class="btn leave-decline-btn" style="text-decoration:none;display:inline-flex;align-items:center;">Cancel</a>
          </div>
        </form>
      </div>
    <?php else: ?>
      <div style="border:1px solid #eee;border-radius:12px;padding:14px 18px;margin-bottom:12px;<?= $note['is_complete'] ? 'opacity:0.6;background:#F7F7F7;' : ($note['is_important'] ? 'border-color:#E0B65C;background:#FFF9EC;' : '') ?>">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;">
          <div style="min-width:0;">
            <div style="margin-bottom:6px;display:flex;gap:6px;flex-wrap:wrap;">
              <?php if ($note['is_complete']): ?><span class="chip" style="background:#D7F0E0;color:#1F7A4D;">&#10003; Completed</span><?php endif; ?>
              <?php if ($note['is_important']): ?><span class="chip" style="background:#FBE8B8;color:#8A5A00;">&#9733; Important</span><?php endif; ?>
              <?php if ($note['project_name']): ?><span class="chip" style="background:#E3E8F5;color:#30457A;"><?= h($note['project_name']) ?> (<?= h($note['project_code']) ?>)</span><?php endif; ?>
            </div>
            <?php if ($note['title']): ?><div style="font-weight:bold;margin-bottom:4px;<?= $note['is_complete'] ? 'text-decoration:line-through;' : '' ?>"><?= h($note['title']) ?></div><?php endif; ?>
            <div style="white-space:pre-wrap;color:#333;<?= $note['is_complete'] ? 'text-decoration:line-through;' : '' ?>"><?= h($note['content']) ?></div>
            <div style="font-size:12px;color:#999;margin-top:8px;">
              Created <?= h(date('d M Y, g:i A', strtotime($note['created_at']))) ?>
              <?php if ($note['updated_at'] !== $note['created_at']): ?>
                &middot; Updated <?= h(date('d M Y, g:i A', strtotime($note['updated_at']))) ?>
              <?php endif; ?>
            </div>
          </div>
          <div style="display:flex;flex-direction:column;gap:6px;flex-shrink:0;">
            <form method="post">
              <input type="hidden" name="note_id" value="<?= (int)$note['id'] ?>">
              <input type="hidden" name="toggle_complete" value="1">
              <button class="btn" type="submit" style="width:100%;"><?= $note['is_complete'] ? 'Reopen' : 'Mark complete' ?></button>
            </form>
            <a href="/notes.php?edit=<?= (int)$note['id'] ?>" class="btn" style="text-decoration:none;text-align:center;">Edit</a>
            <form method="post">
              <input type="hidden" name="note_id" value="<?= (int)$note['id'] ?>">
              <input type="hidden" name="toggle_important" value="1">
              <button class="btn" type="submit" style="width:100%;"><?= $note['is_important'] ? 'Unpin' : 'Pin' ?></button>
            </form>
            <form method="post" onsubmit="return confirm('Delete this note?');">
              <input type="hidden" name="delete_note" value="<?= (int)$note['id'] ?>">
              <button class="btn leave-decline-btn" type="submit" style="width:100%;">Delete</button>
            </form>
          </div>
        </div>
      </div>
    <?php endif; ?>
  <?php endforeach; ?>
</div>

<?php require_once __DIR__ . '/includes/layout_bottom.php'; ?>
