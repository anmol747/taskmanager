<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('manage_users');

$error = '';
$success = '';

// Display label for a stored role: founder/hr shown as-is, manager shows as
// Team Lead, team shows as Executive.
function role_label($role, $designation = '') {
    if ($role === 'founder') return 'Admin';
    if ($role === 'hr') return 'Hr';
    if ($role === 'manager') return 'Team Lead';
    if ($role === 'team') return 'Executive';
    return ucfirst($role);
}

$departments = $pdo->query('SELECT id, name FROM departments ORDER BY name')->fetchAll();
$managers = $pdo->query("SELECT id, name, role, designation, department_id FROM users WHERE role IN ('founder','hr','manager') AND active = 1 ORDER BY name")->fetchAll();

// The four role choices shown in the UI map onto the underlying role enum:
//   Founder   -> role=founder, designation = whatever is typed (manual)
//   Hr        -> role=hr,      designation = whatever is typed (manual)
//   Team Lead -> role=manager, designation = "<Department> (Team Lead)" (auto)
//   Executive -> role=team,    designation = "<Department> Executive"   (auto)
$role_choices = [
    'founder'    => 'founder',
    'hr'         => 'hr',
    'team_lead'  => 'manager',
    'executive'  => 'team',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_user'])) {
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $roleChoice = $_POST['role'] ?? 'executive';
    $department_id = ($_POST['department_id'] ?? '') !== '' ? (int) $_POST['department_id'] : null;
    $reports_to = ($_POST['reports_to'] ?? '') !== '' ? (int) $_POST['reports_to'] : null;
    $date_of_joining = ($_POST['date_of_joining'] ?? '') !== '' ? $_POST['date_of_joining'] : null;

    $deptName = '';
    if ($department_id) {
        foreach ($departments as $d) {
            if ((int)$d['id'] === $department_id) { $deptName = $d['name']; break; }
        }
    }

    if (!isset($role_choices[$roleChoice])) {
        $error = 'Invalid role.';
        $role = 'team';
        $designation = trim($_POST['designation'] ?? '');
    } else {
        $role = $role_choices[$roleChoice];
        if ($roleChoice === 'team_lead') {
            $designation = $deptName !== '' ? $deptName . ' (Team Lead)' : 'Team Lead';
        } elseif ($roleChoice === 'executive') {
            $designation = $deptName !== '' ? $deptName . ' Executive' : 'Executive';
        } else {
            // Founder / Hr keep whatever designation was typed in, unchanged.
            $designation = trim($_POST['designation'] ?? '');
        }
    }

    if ($name === '' || $email === '' || $password === '') {
        $error = 'Name, email and password are all required.';
    } elseif (!isset($role_choices[$roleChoice])) {
        $error = 'Invalid role.';
    } elseif (strlen($password) < 6) {
        $error = 'Password must be at least 6 characters.';
    } else {
        $check = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $check->execute([$email]);
        if ($check->fetch()) {
            $error = 'A user with that email already exists.';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare('INSERT INTO users (name, email, password_hash, role, designation, department_id, reports_to, date_of_joining, active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)');
            $stmt->execute([$name, $email, $hash, $role, $designation ?: null, $department_id, $reports_to, $date_of_joining]);
            $roleLabels = ['founder' => 'Admin', 'hr' => 'Hr', 'team_lead' => 'Team Lead', 'executive' => 'Executive'];
            $success = "User \"$name\" added as " . ($roleLabels[$roleChoice] ?? ucfirst($role)) . ".";

            // Email the new account's own login details to their own address -
            // never to the admin who created it - so they have the credentials
            // without the admin having to forward them manually.
            $welcomeMessage = "Hi $name,\n\nAn account has been created for you on the Oddtusk Task Manager.\n\n"
                . "Login email: $email\n"
                . "Password: $password\n\n"
                . "Please log in and change your password from your profile once you're in.";
            $welcomeBody = render_notification_email('Your Task Manager account is ready', $welcomeMessage, 'https://taskmanager.oddtusk.com/login.php', 'Log in');
            send_app_email($email, $name, 'Your Task Manager account is ready', $welcomeBody);
        }
    }
}

// Reset a user's password (Founder/Hr only — this whole page already requires admin).
$resetSuccess = '';
$resetError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_password'])) {
    $resetId = (int) $_POST['reset_user_id'];
    $newPassword = $_POST['new_password'] ?? '';
    if (strlen($newPassword) < 6) {
        $resetError = 'New password must be at least 6 characters.';
    } else {
        $nameStmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
        $nameStmt->execute([$resetId]);
        $target = $nameStmt->fetch();
        if (!$target) {
            $resetError = 'User not found.';
        } else {
            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $stmt->execute([$hash, $resetId]);
            $resetSuccess = "Password reset for \"{$target['name']}\". Share the new password with them directly.";
        }
    }
}

// Edit an existing user's role/department/designation/reports-to
// (Founder/Hr only — this whole page already requires admin).
$editSuccess = '';
$editError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_user'])) {
    $editId = (int) $_POST['edit_user_id'];
    $name = trim($_POST['edit_name'] ?? '');
    $email = trim($_POST['edit_email'] ?? '');
    $roleChoice = $_POST['edit_role'] ?? 'executive';
    $department_id = ($_POST['edit_department_id'] ?? '') !== '' ? (int) $_POST['edit_department_id'] : null;
    $reports_to = ($_POST['edit_reports_to'] ?? '') !== '' ? (int) $_POST['edit_reports_to'] : null;
    $designation = trim($_POST['edit_designation'] ?? '');
    $date_of_joining = ($_POST['edit_date_of_joining'] ?? '') !== '' ? $_POST['edit_date_of_joining'] : null;
    $newPassword = trim($_POST['edit_new_password'] ?? '');

    if ($name === '') {
        $editError = 'Name cannot be blank.';
    } elseif ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $editError = 'Enter a valid email.';
    } elseif (!isset($role_choices[$roleChoice])) {
        $editError = 'Invalid role.';
    } elseif ($reports_to === $editId) {
        $editError = 'A user cannot report to themselves.';
    } elseif ($newPassword !== '' && strlen($newPassword) < 6) {
        $editError = 'New password must be at least 6 characters.';
    } else {
        $role = $role_choices[$roleChoice];
        $nameStmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
        $nameStmt->execute([$editId]);
        $target = $nameStmt->fetch();
        $dupStmt = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id != ?');
        $dupStmt->execute([$email, $editId]);
        if (!$target) {
            $editError = 'User not found.';
        } elseif ($dupStmt->fetch()) {
            $editError = 'Another user already has that email.';
        } else {
            $stmt = $pdo->prepare('UPDATE users SET name = ?, email = ?, role = ?, designation = ?, department_id = ?, reports_to = ?, date_of_joining = ? WHERE id = ?');
            $stmt->execute([$name, $email, $role, $designation ?: null, $department_id, $reports_to, $date_of_joining, $editId]);
            if ($newPassword !== '') {
                $hash = password_hash($newPassword, PASSWORD_DEFAULT);
                $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$hash, $editId]);
            }
            $editSuccess = "Updated \"{$name}\".";
        }
    }
}

// Toggle active/inactive
if (isset($_GET['toggle'])) {
    $id = (int) $_GET['toggle'];
    if ($id !== (int) current_user()['id']) {
        $stmt = $pdo->prepare('UPDATE users SET active = NOT active WHERE id = ?');
        $stmt->execute([$id]);
    }
    header('Location: /users.php');
    exit;
}

// Permanently delete a user (Founder/Hr only - this whole page already
// requires admin). Foreign keys are set up with ON DELETE SET NULL/CASCADE
// (schema.sql), so this cleanly nulls out assignee_id/created_by on their
// tasks and removes their own attendance/time-entry/notification rows,
// without leaving orphaned references.
$deleteSuccess = '';
$deleteError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_user'])) {
    $deleteId = (int) $_POST['delete_user_id'];
    if ($deleteId === (int) current_user()['id']) {
        $deleteError = 'You cannot delete your own account.';
    } else {
        $nameStmt = $pdo->prepare('SELECT name, active FROM users WHERE id = ?');
        $nameStmt->execute([$deleteId]);
        $target = $nameStmt->fetch();
        if (!$target) {
            $deleteError = 'User not found.';
        } elseif ($target['active']) {
            $deleteError = 'Disable this user first, then delete.';
        } else {
            $stmt = $pdo->prepare('DELETE FROM users WHERE id = ?');
            $stmt->execute([$deleteId]);
            $deleteSuccess = "Deleted \"{$target['name']}\" permanently.";
        }
    }
}

$users = $pdo->query('
    SELECT u.id, u.name, u.email, u.role, u.designation, u.active, u.date_of_joining, u.created_at,
           u.department_id, u.reports_to,
           d.name AS department_name, m.name AS manager_name
    FROM users u
    LEFT JOIN departments d ON d.id = u.department_id
    LEFT JOIN users m ON m.id = u.reports_to
    ORDER BY u.created_at DESC
')->fetchAll();

$page_title = 'Team Members';
$active = 'users';
require __DIR__ . '/includes/layout_top.php';
?>

<div class="card">
  <h3 style="margin-top:0;">Add Team Member</h3>
  <?php if ($error): ?><div class="error"><?= h($error) ?></div><?php endif; ?>
  <?php if ($success): ?><div class="success"><?= h($success) ?></div><?php endif; ?>
  <?php if (!$departments): ?>
    <div class="error">No departments set up yet. <a href="/departments.php">Add departments first</a> (SEO, Development, Design, etc.) — optional, but recommended for a big team.</div>
  <?php endif; ?>
  <form method="post">
    <div class="form-row">
      <div>
        <label>Full Name</label>
        <input type="text" name="name" required>
      </div>
      <div>
        <label>Email</label>
        <input type="email" name="email" required>
      </div>
    </div>
    <div class="form-row">
      <div>
        <label>Password</label>
        <input type="password" name="password" required minlength="6">
      </div>
      <div>
        <label>Role (controls access)</label>
        <select name="role" id="role_select">
          <option value="founder">Admin</option>
          <option value="hr">Hr</option>
          <option value="team_lead">Team Lead</option>
          <option value="executive" selected>Executive</option>
        </select>
      </div>
    </div>
    <div class="form-row">
      <div>
        <label>Designation (job title)</label>
        <input type="text" name="designation" id="designation_field" placeholder="e.g. SEO Executive, Developer">
      </div>
      <div>
        <label>Department</label>
        <select name="department_id" id="department_select">
          <option value="">— None —</option>
          <?php foreach ($departments as $d): ?>
            <option value="<?= (int)$d['id'] ?>"><?= h($d['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <script>
      document.addEventListener('DOMContentLoaded', function () {
        var roleSel = document.getElementById('role_select');
        var deptSel = document.getElementById('department_select');
        var desigField = document.getElementById('designation_field');

        function updateDesignation() {
          var role = roleSel.value;
          var deptName = deptSel.options[deptSel.selectedIndex].text;
          if (deptSel.value === '') deptName = '';

          if (role === 'team_lead' || role === 'executive') {
            desigField.readOnly = true;
            if (role === 'team_lead') {
              desigField.value = deptName ? deptName + ' (Team Lead)' : 'Team Lead';
            } else {
              desigField.value = deptName ? deptName + ' Executive' : 'Executive';
            }
          } else {
            // Founder / Hr: designation stays manual.
            desigField.readOnly = false;
          }
        }

        // Reports To is scoped to the chosen department: that department's
        // Team Lead, plus Hr and Founder, who are common to everyone.
        var reportsSel = document.getElementById('reports_to_select');
        var allManagers = <?= json_encode(array_map(function ($m) {
            return [
                'id' => (int)$m['id'],
                'label' => $m['name'] . ' (' . role_label($m['role'], $m['designation']) . ')',
                'department_id' => $m['department_id'] !== null ? (int)$m['department_id'] : null,
                'is_common' => in_array($m['role'], ['founder', 'hr'], true),
            ];
        }, $managers)) ?>;

        function updateReportsTo() {
          var deptId = deptSel.value !== '' ? parseInt(deptSel.value, 10) : null;
          var currentVal = reportsSel.value;
          reportsSel.innerHTML = '';
          reportsSel.appendChild(new Option('— None —', ''));
          allManagers.forEach(function (m) {
            if (m.is_common || (deptId !== null && m.department_id === deptId)) {
              reportsSel.appendChild(new Option(m.label, m.id));
            }
          });
          if ([].slice.call(reportsSel.options).some(function (o) { return o.value === currentVal; })) {
            reportsSel.value = currentVal;
          }
        }

        roleSel.addEventListener('change', updateDesignation);
        deptSel.addEventListener('change', function () { updateDesignation(); updateReportsTo(); });
        updateDesignation();
        updateReportsTo();
      });
    </script>
    <div class="form-row">
      <div>
        <label>Reports To</label>
        <select name="reports_to" id="reports_to_select">
          <option value="">— None —</option>
        </select>
      </div>
      <div>
        <label>Date of Joining</label>
        <input type="date" name="date_of_joining">
      </div>
    </div>
    <button class="btn" type="submit" name="add_user">Add User</button>
  </form>
</div>

<div class="card">
  <h3 style="margin-top:0;">All Team Members</h3>
  <?php if ($resetError): ?><div class="error"><?= h($resetError) ?></div><?php endif; ?>
  <?php if ($resetSuccess): ?><div class="success"><?= h($resetSuccess) ?></div><?php endif; ?>
  <?php if ($editError): ?><div class="error"><?= h($editError) ?></div><?php endif; ?>
  <?php if ($editSuccess): ?><div class="success"><?= h($editSuccess) ?></div><?php endif; ?>
  <?php if ($deleteError): ?><div class="error"><?= h($deleteError) ?></div><?php endif; ?>
  <?php if ($deleteSuccess): ?><div class="success"><?= h($deleteSuccess) ?></div><?php endif; ?>
  <table>
    <tr><th>Name</th><th>Role</th><th>Designation</th><th>Department</th><th>Reports To</th><th>Joined</th><th>Status</th><th></th></tr>
    <?php foreach ($users as $u2): ?>
    <tr>
      <td><?= h($u2['name']) ?><br><span style="color:var(--charcoal);font-size:12px;"><?= h($u2['email']) ?></span></td>
      <td><span class="badge badge-todo"><?= h(role_label($u2['role'], $u2['designation'])) ?></span></td>
      <td><?= h($u2['designation'] ?: '—') ?></td>
      <td><?= h($u2['department_name'] ?: '—') ?></td>
      <td><?= h($u2['manager_name'] ?: '—') ?></td>
      <td><?= $u2['date_of_joining'] ? h(date('d M Y', strtotime($u2['date_of_joining']))) : '—' ?></td>
      <td><?= $u2['active'] ? '<span class="badge badge-approved">Active</span>' : '<span class="badge badge-changes_requested">Disabled</span>' ?></td>
      <td style="display:flex;flex-direction:column;gap:4px;min-width:190px;">
        <?php if ((int)$u2['id'] !== (int)current_user()['id']): ?>
          <a href="?toggle=<?= (int)$u2['id'] ?>" onclick="return confirm('<?= $u2['active'] ? 'Disable' : 'Enable' ?> this user?')"><?= $u2['active'] ? 'Disable' : 'Enable' ?></a>
        <?php else: ?>
          <span style="color:#999;">(you)</span>
        <?php endif; ?>
        <form method="post" style="display:flex;gap:4px;" onsubmit="return confirm('Set a new password for <?= h(addslashes($u2['name'])) ?>?');">
          <input type="hidden" name="reset_user_id" value="<?= (int)$u2['id'] ?>">
          <input type="password" name="new_password" placeholder="New password" minlength="6" required style="font-size:12px;padding:4px 6px;margin:0;flex:1;min-width:0;">
          <button class="btn" type="submit" name="reset_password" style="padding:4px 8px;font-size:12px;">Reset</button>
        </form>
        <?php
          $curChoice = 'executive';
          if ($u2['role'] === 'founder') { $curChoice = 'founder'; }
          elseif ($u2['role'] === 'hr') { $curChoice = 'hr'; }
          elseif ($u2['role'] === 'manager') { $curChoice = 'team_lead'; }
          elseif ($u2['role'] === 'team') { $curChoice = 'executive'; }
        ?>
        <button type="button" class="btn-edit-user"
          data-id="<?= (int)$u2['id'] ?>"
          data-name="<?= h($u2['name']) ?>"
          data-email="<?= h($u2['email']) ?>"
          data-role="<?= h($curChoice) ?>"
          data-designation="<?= h($u2['designation'] ?? '') ?>"
          data-department="<?= $u2['department_id'] !== null ? (int)$u2['department_id'] : '' ?>"
          data-reports="<?= $u2['reports_to'] !== null ? (int)$u2['reports_to'] : '' ?>"
          data-doj="<?= h($u2['date_of_joining'] ?? '') ?>"
          style="padding:4px 8px;font-size:12px;">Edit</button>
        <?php if ((int)$u2['id'] !== (int)current_user()['id'] && !$u2['active']): ?>
        <form method="post" onsubmit="return confirm('Permanently delete <?= h(addslashes($u2['name'])) ?>? This cannot be undone. Their past tasks/attendance stay, just unlinked from their name.');">
          <input type="hidden" name="delete_user_id" value="<?= (int)$u2['id'] ?>">
          <button class="btn" type="submit" name="delete_user" style="padding:4px 8px;font-size:12px;background:#c0392b;border-color:#c0392b;">Delete</button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
</div>

<div id="editUserOverlay" class="edit-user-overlay">
  <div class="edit-user-modal">
    <h3 style="margin-top:0;">Edit Team Member</h3>
    <form method="post">
      <input type="hidden" name="edit_user_id" id="edit_modal_id">
      <label>Name</label>
      <input type="text" name="edit_name" id="edit_modal_name" required>
      <label>Email</label>
      <input type="email" name="edit_email" id="edit_modal_email" required>
      <label>Role (controls access)</label>
      <select name="edit_role" id="edit_modal_role">
        <option value="founder">Admin</option>
        <option value="hr">Hr</option>
        <option value="team_lead">Team Lead</option>
        <option value="executive">Executive</option>
      </select>
      <label>Designation</label>
      <input type="text" name="edit_designation" id="edit_modal_designation" placeholder="e.g. SEO Executive, Developer">
      <label>Department</label>
      <select name="edit_department_id" id="edit_modal_department">
        <option value="">— None —</option>
        <?php foreach ($departments as $d): ?>
          <option value="<?= (int)$d['id'] ?>"><?= h($d['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <label>Reports To</label>
      <select name="edit_reports_to" id="edit_modal_reports">
        <option value="">— None —</option>
        <?php foreach ($managers as $m): ?>
          <option value="<?= (int)$m['id'] ?>" data-self-id="<?= (int)$m['id'] ?>"><?= h($m['name']) ?> (<?= h(role_label($m['role'], $m['designation'])) ?>)</option>
        <?php endforeach; ?>
      </select>
      <label>Date of Joining</label>
      <input type="date" name="edit_date_of_joining" id="edit_modal_doj">
      <label>New Password <span style="font-weight:normal;color:#999;">(leave blank to keep current)</span></label>
      <input type="password" name="edit_new_password" id="edit_modal_password" minlength="6" placeholder="Leave blank to keep current">
      <div style="display:flex;gap:10px;margin-top:14px;">
        <button class="btn" type="submit" name="edit_user">Save Changes</button>
        <button type="button" class="btn-cancel-edit">Cancel</button>
      </div>
    </form>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  var overlay = document.getElementById('editUserOverlay');
  var idField = document.getElementById('edit_modal_id');
  var nameField = document.getElementById('edit_modal_name');
  var emailField = document.getElementById('edit_modal_email');
  var roleField = document.getElementById('edit_modal_role');
  var desigField = document.getElementById('edit_modal_designation');
  var deptField = document.getElementById('edit_modal_department');
  var reportsField = document.getElementById('edit_modal_reports');
  var dojField = document.getElementById('edit_modal_doj');
  var passwordField = document.getElementById('edit_modal_password');

  function openModal(btn) {
    var id = btn.getAttribute('data-id');
    idField.value = id;
    nameField.value = btn.getAttribute('data-name') || '';
    emailField.value = btn.getAttribute('data-email') || '';
    roleField.value = btn.getAttribute('data-role') || 'executive';
    desigField.value = btn.getAttribute('data-designation') || '';
    deptField.value = btn.getAttribute('data-department') || '';
    dojField.value = btn.getAttribute('data-doj') || '';
    passwordField.value = '';

    // Hide the "report to self" option, then restore the saved value.
    [].forEach.call(reportsField.options, function (opt) {
      opt.hidden = opt.getAttribute('data-self-id') === id;
    });
    reportsField.value = btn.getAttribute('data-reports') || '';

    overlay.classList.add('open');
  }
  function closeModal() {
    overlay.classList.remove('open');
  }

  document.querySelectorAll('.btn-edit-user').forEach(function (btn) {
    btn.addEventListener('click', function () { openModal(btn); });
  });
  overlay.querySelector('.btn-cancel-edit').addEventListener('click', closeModal);
  overlay.addEventListener('click', function (e) {
    if (e.target === overlay) closeModal();
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeModal();
  });
});
</script>

<?php require __DIR__ . '/includes/layout_bottom.php'; ?>
