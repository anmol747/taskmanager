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
// their own important points and tasks.

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_note'])) {
    $title = trim($_POST['title'] ?? '');
    $content = trim($_POST['content'] ?? '');
    $isImportant = isset($_POST['is_important']) ? 1 : 0;

    if ($content !== '') {
        $stmt = $pdo->prepare('INSERT INTO notes (user_id, title, content, is_important) VALUES (?,?,?,?)');
        $stmt->execute([$u['id'], $title !== '' ? $title : null, $content, $isImportant]);
    }
    header('Location: /notes.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_note'])) {
    $noteId = (int)($_POST['note_id'] ?? 0);
    $title = trim($_POST['title'] ?? '');
    $content = trim($_POST['content'] ?? '');
    $isImportant = isset($_POST['is_important']) ? 1 : 0;

    if ($noteId && $content !== '') {
        // Scoped to user_id so a note's owner is the only one who can edit it.
        $stmt = $pdo->prepare('UPDATE notes SET title = ?, content = ?, is_important = ? WHERE id = ? AND user_id = ?');
        $stmt->execute([$title !== '' ? $title : null, $content, $isImportant, $noteId, $u['id']]);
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

$stmt = $pdo->prepare('SELECT * FROM notes WHERE user_id = ? ORDER BY is_important DESC, updated_at DESC');
$stmt->execute([$u['id']]);
$allNotes = $stmt->fetchAll();

require_once __DIR__ . '/includes/layout_top.php';
?>
<div class="card">
  <h3 style="margin-top:0;">New Note</h3>
  <form method="post">
    <label>Title <span style="font-weight:normal;color:#888;">(optional)</span></label>
    <input type="text" name="title" placeholder="e.g. Client follow-up">
    <label>Note</label>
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
          <label>Title</label>
          <input type="text" name="title" value="<?= h($note['title'] ?? '') ?>">
          <label>Note</label>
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
      <div style="border:1px solid #eee;border-radius:12px;padding:14px 18px;margin-bottom:12px;<?= $note['is_important'] ? 'border-color:#E0B65C;background:#FFF9EC;' : '' ?>">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;">
          <div style="min-width:0;">
            <?php if ($note['is_important']): ?><span class="chip" style="background:#FBE8B8;color:#8A5A00;margin-bottom:6px;">&#9733; Important</span><?php endif; ?>
            <?php if ($note['title']): ?><div style="font-weight:bold;margin-bottom:4px;"><?= h($note['title']) ?></div><?php endif; ?>
            <div style="white-space:pre-wrap;color:#333;"><?= h($note['content']) ?></div>
            <div style="font-size:12px;color:#999;margin-top:8px;">Updated <?= h(date('d M Y, g:i A', strtotime($note['updated_at']))) ?></div>
          </div>
          <div style="display:flex;flex-direction:column;gap:6px;flex-shrink:0;">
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
