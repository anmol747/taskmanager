Task Manager — Task Tracker CRM (core skeleton, Phase 1 start)
================================================================

WHAT THIS IS
A working PHP + MySQL skeleton covering: login, roles, projects
(client and project are merged into one level — a "project" row
carries the client's name/contact info directly), tasks, My Tasks,
and status updates. This is Step 3 of the roadmap (M1: Foundation)
— the base everything else builds on.

HOW TO PUT IT ON HOSTINGER
1. hPanel -> Databases -> MySQL Databases -> create a database and
   a database user. Note the database name, username, password.
2. Open schema.sql, replace nothing needed, then hPanel -> phpMyAdmin
   -> select your new database -> Import -> upload schema.sql.
   This creates all tables and one admin login:
      email:    admin@oddtusk.com
      password: ChangeMe123!
   Change this password after your first login.
3. Open config/db.php and fill in:
      DB_NAME, DB_USER, DB_PASS  (from step 1)
   DB_HOST is usually "localhost" on Hostinger shared hosting.
4. Upload the whole taskmanager folder's CONTENTS (not the folder
   itself) into your subdomain's public_html folder via File
   Manager or FTP.
5. Visit your subdomain in a browser -> you should land on the
   login page. Log in with the admin account above.

WHAT WORKS RIGHT NOW
- Login / logout, role-based access (admin, manager, team, client, guest)
- Add projects (each project = one client; admin/manager only)
- Add tasks under a project, assign them, set priority/type/due date
- Change task status inline (dropdown)
- My Tasks view: Overdue / Today / Later
- Home dashboard: active project count, overdue count, my tasks

WHAT'S NOT BUILT YET (next steps per the roadmap)
- Board and Calendar views (List view only for now)
- Comments / @mentions
- File attachments
- Notifications (in-app and email)
- Client portal / client login restrictions on data
- Internal + client approval workflow (currently just a status field)
- Search and saved filters
- Templates, recurring tasks, time tracking (Phase 2 items)

FOLDER MAP
config/db.php          - database connection settings (edit this)
includes/auth.php       - login/session/role functions
includes/layout_top.php - shared page header + sidebar
includes/layout_bottom.php - shared page footer
login.php, logout.php, index.php, dashboard.php
projects.php, tasks.php, my_tasks.php
assets/css/style.css   - Oddtusk maroon/charcoal theme
schema.sql              - run this once in phpMyAdmin

SECURITY NOTE
Change the admin password immediately after first login (there is
no "change password" screen yet — next build step. For now, run
this in phpMyAdmin's SQL tab, after generating a new hash):
  UPDATE users SET password_hash = '<new_bcrypt_hash>' WHERE email = 'admin@oddtusk.com';
