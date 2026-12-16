  </div>
</div>

<!-- Floating sticky-note button (visible on every page, like a WhatsApp
     chat bubble) - quick view/add/pin/delete of the user's personal notes
     without leaving the current page. Backed by notes_quick.php. -->
<button type="button" id="notes-fab" class="notes-fab" title="Quick notes" aria-label="Quick notes"><?= icon('edit') ?></button>
<div id="notes-fab-panel" class="notes-fab-panel" style="display:none;">
  <div class="notes-fab-header">
    <span>Quick Notes</span>
    <a href="/notes.php" class="notes-fab-viewall">View all</a>
    <button type="button" id="notes-fab-close" class="notes-fab-close" aria-label="Close">&times;</button>
  </div>
  <div class="notes-fab-add">
    <select id="notes-fab-project">
      <option value="">No project</option>
    </select>
    <input type="text" id="notes-fab-title" placeholder="Title (optional)">
    <textarea id="notes-fab-input" rows="2" placeholder="Write a quick note..."></textarea>
    <div class="notes-fab-add-row">
      <label><input type="checkbox" id="notes-fab-important"> Important</label>
      <button type="button" id="notes-fab-save" class="btn">Add</button>
    </div>
  </div>
  <div id="notes-fab-list" class="notes-fab-list"></div>
</div>

<script>
(function () {
  var ICON_CHECK = '<?= icon_js('check', 14) ?>';
  var ICON_STAR = '<?= icon_js('star', 14) ?>';
  var fab = document.getElementById('notes-fab');
  var panel = document.getElementById('notes-fab-panel');
  var closeBtn = document.getElementById('notes-fab-close');
  var projectSelect = document.getElementById('notes-fab-project');
  var titleInput = document.getElementById('notes-fab-title');
  var input = document.getElementById('notes-fab-input');
  var importantBox = document.getElementById('notes-fab-important');
  var saveBtn = document.getElementById('notes-fab-save');
  var list = document.getElementById('notes-fab-list');
  if (!fab || !panel) { return; }

  var projectsLoaded = false;

  function escapeHtml(str) {
    var div = document.createElement('div');
    div.textContent = str || '';
    return div.innerHTML;
  }

  function loadProjects() {
    if (projectsLoaded) { return; }
    projectsLoaded = true;
    fetch('/notes_quick.php?projects=1')
      .then(function (res) { return res.json(); })
      .then(function (data) {
        (data.projects || []).forEach(function (p) {
          var opt = document.createElement('option');
          opt.value = p.id;
          opt.textContent = p.name + ' (' + p.code + ')';
          projectSelect.appendChild(opt);
        });
      })
      .catch(function () {});
  }

  function loadNotes() {
    list.innerHTML = '<div class="notes-fab-loading">Loading...</div>';
    fetch('/notes_quick.php')
      .then(function (res) { return res.json(); })
      .then(function (data) {
        var notes = data.notes || [];
        if (!notes.length) {
          list.innerHTML = '<div class="notes-fab-empty">No notes yet.</div>';
          return;
        }
        list.innerHTML = notes.map(function (n) {
          var titleHtml = n.title ? '<div class="notes-fab-item-title">' + escapeHtml(n.title) + '</div>' : '';
          var starClass = n.is_important == 1 ? 'notes-fab-star active' : 'notes-fab-star';
          var completeClass = n.is_complete == 1 ? 'notes-fab-check active' : 'notes-fab-check';
          var tagsHtml = '';
          if (n.is_complete == 1) { tagsHtml += '<span class="notes-fab-tag done">Completed</span>'; }
          if (n.project_name) { tagsHtml += '<span class="notes-fab-tag proj">' + escapeHtml(n.project_name) + '</span>'; }
          var dateHtml = '<div class="notes-fab-item-date">' + escapeHtml(n.created_at ? n.created_at.substring(0, 10) : '') + '</div>';
          return '<div class="notes-fab-item' + (n.is_important == 1 ? ' important' : '') + (n.is_complete == 1 ? ' complete' : '') + '" data-id="' + n.id + '">'
            + '<div class="notes-fab-item-body">' + (tagsHtml ? '<div class="notes-fab-tags">' + tagsHtml + '</div>' : '') + titleHtml
            + '<div class="notes-fab-item-content">' + escapeHtml(n.content) + '</div>' + dateHtml + '</div>'
            + '<div class="notes-fab-item-actions">'
            + '<button type="button" class="' + completeClass + '" data-action="complete" data-id="' + n.id + '" title="Mark complete">' + ICON_CHECK + '</button>'
            + '<button type="button" class="' + starClass + '" data-action="star" data-id="' + n.id + '" title="Toggle important">' + ICON_STAR + '</button>'
            + '<button type="button" class="notes-fab-del" data-action="delete" data-id="' + n.id + '" title="Delete">&times;</button>'
            + '</div></div>';
        }).join('');
      })
      .catch(function () {
        list.innerHTML = '<div class="notes-fab-empty">Could not load notes.</div>';
      });
  }

  fab.addEventListener('click', function () {
    var opening = panel.style.display === 'none';
    panel.style.display = opening ? 'flex' : 'none';
    if (opening) { loadProjects(); loadNotes(); }
  });

  closeBtn.addEventListener('click', function () { panel.style.display = 'none'; });

  saveBtn.addEventListener('click', function () {
    var content = input.value.trim();
    if (!content) { return; }
    saveBtn.disabled = true;
    fetch('/notes_quick.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        action: 'add',
        project_id: projectSelect.value,
        title: titleInput.value.trim(),
        content: content,
        is_important: importantBox.checked,
      }),
    })
      .then(function (res) { return res.json(); })
      .then(function () {
        input.value = '';
        titleInput.value = '';
        importantBox.checked = false;
        projectSelect.value = '';
        loadNotes();
      })
      .finally(function () { saveBtn.disabled = false; });
  });

  list.addEventListener('click', function (e) {
    var btn = e.target.closest('button[data-action]');
    if (!btn) { return; }
    var action = btn.getAttribute('data-action');
    var id = btn.getAttribute('data-id');

    if (action === 'delete') {
      if (!confirm('Delete this note?')) { return; }
      fetch('/notes_quick.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'delete', id: id }),
      }).then(loadNotes);
    } else if (action === 'star') {
      fetch('/notes_quick.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'toggle_important', id: id }),
      }).then(loadNotes);
    } else if (action === 'complete') {
      fetch('/notes_quick.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'toggle_complete', id: id }),
      }).then(loadNotes);
    }
  });
})();
</script>
</body>
</html>
