<?php
require_once __DIR__ . '/includes/auth.php';
require_role(['admin']);

$error = '';
$success = '';

$departments = $pdo->query('SELECT id, name FROM departments ORDER BY name')->fetchAll();
$managers = $pdo->query("SELECT id, name, role FROM users WHERE role IN ('admin','manager') AND active = 1 ORDER BY name")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $role = $_POST['role'] ?? 'team';
    $designation = trim($_POST['designation'] ?? '');
    $department_id = $_POST['department_id'] !== '' ? (int) $_POST['department_id'] : null;
    $reports_to = $_POST['reports_to'] !== '' ? (int) $_POST['reports_to'] : null;
    $date_of_joining = $_POST['date_of_joining'] !== '' ? $_POST['date_of_joining'] : null;
    $valid_roles = ['admin', 'manager', 'team', 'client', 'guest'];

    if ($name === '' || $email === '' || $password === '') {
        $error = 'Name, email and password are all required.';
    } elseif (!in_array($role, $valid_roles, true)) {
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
            $success = "User \"$name\" added as " . ucfirst($role) . ".";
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

$users = $pdo->query('
    SELECT u.id, u.name, u.email, u.role, u.designation, u.active, u.date_of_joining, u.created_at,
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
        <select name="role">
          <option value="team">Team Member</option>
          <option value="manager">Manager / Account Lead</option>
          <option value="admin">Admin / Founder</option>
          <option value="client">Client (external, view-only)</option>
          <option value="guest">Guest / Freelancer</option>
        </select>
      </div>
    </div>
    <div class="form-row">
      <div>
        <label>Designation (job title)</label>
        <input type="text" name="designation" placeholder="e.g. SEO Executive, Developer">
      </div>
      <div>
        <label>Department</label>
        <select name="department_id">
          <option value="">— None —</option>
          <?php foreach ($departments as $d): ?>
            <option value="<?= (int)$d['id'] ?>"><?= h($d['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <div class="form-row">
      <div>
        <label>Reports To</label>
        <select name="reports_to">
          <option value="">— None —</option>
          <?php foreach ($managers as $m): ?>
            <option value="<?= (int)$m['id'] ?>"><?= h($m['name']) ?> (<?= h(ucfirst($m['role'])) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label>Date of Joining</label>
        <input type="date" name="date_of_joining">
      </div>
    </div>
    <button class="btn" type="submit">Add User</button>
  </form>
</div>

<div class="card">
  <h3 style="margin-top:0;">All Team Members</h3>
  <table>
    <tr><th>Name</th><th>Role</th><th>Designation</th><th>Department</th><th>Reports To</th><th>Joined</th><th>Status</th><th></th></tr>
    <?php foreach ($users as $u2): ?>
    <tr>
      <td><?= h($u2['name']) ?><br><span style="color:var(--charcoal);font-size:12px;"><?= h($u2['email']) ?></span></td>
      <td><span class="badge badge-todo"><?= h(ucfirst($u2['role'])) ?></span></td>
      <td><?= h($u2['designation'] ?: '—') ?></td>
      <td><?= h($u2['department_name'] ?: '—') ?></td>
      <td><?= h($u2['manager_name'] ?: '—') ?></td>
      <td><?= $u2['date_of_joining'] ? h(date('d M Y', strtotime($u2['date_of_joining']))) : '—' ?></td>
      <td><?= $u2['active'] ? '<span class="badge badge-approved">Active</span>' : '<span class="badge badge-changes_requested">Disabled</span>' ?></td>
      <td>
        <?php if ((int)$u2['id'] !== (int)current_user()['id']): ?>
          <a href="?toggle=<?= (int)$u2['id'] ?>" onclick="return confirm('<?= $u2['active'] ? 'Disable' : 'Enable' ?> this user?')"><?= $u2['active'] ? 'Disable' : 'Enable' ?></a>
        <?php else: ?>
          <span style="color:#999;">(you)</span>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
</div>

<?php require __DIR__ . '/includes/layout_bottom.php'; ?>
