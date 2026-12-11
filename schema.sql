-- Task Manager Task Tracker CRM — core schema (Phase 1 skeleton)
-- Client and Project are merged into one level: "projects" now carries client info directly.
-- Import this directly into your existing Hostinger database (no CREATE DATABASE/USE needed).

CREATE TABLE departments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL UNIQUE,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  email VARCHAR(150) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('founder','hr','admin','manager','team','client','guest') NOT NULL DEFAULT 'team',
  designation VARCHAR(100) DEFAULT NULL,
  department_id INT DEFAULT NULL,
  reports_to INT DEFAULT NULL,
  date_of_joining DATE DEFAULT NULL,
  avatar VARCHAR(255) DEFAULT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
  FOREIGN KEY (reports_to) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE projects (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  code VARCHAR(20) NOT NULL UNIQUE,
  industry VARCHAR(100) DEFAULT NULL,
  contact_name VARCHAR(150) DEFAULT NULL,
  contact_email VARCHAR(150) DEFAULT NULL,
  contact_phone VARCHAR(30) DEFAULT NULL,
  type ENUM('one_time','recurring') NOT NULL DEFAULT 'one_time',
  start_date DATE DEFAULT NULL,
  end_date DATE DEFAULT NULL,
  owner_id INT DEFAULT NULL,
  status ENUM('active','on_hold','completed','cancelled') NOT NULL DEFAULT 'active',
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE project_team (
  project_id INT NOT NULL,
  user_id INT NOT NULL,
  PRIMARY KEY (project_id, user_id),
  FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE tasks (
  id INT AUTO_INCREMENT PRIMARY KEY,
  task_code VARCHAR(30) NOT NULL UNIQUE,
  project_id INT NOT NULL,
  parent_task_id INT DEFAULT NULL,
  title VARCHAR(200) NOT NULL,
  description TEXT DEFAULT NULL,
  link_url VARCHAR(500) DEFAULT NULL,
  assignee_id INT DEFAULT NULL,
  status ENUM('todo','in_progress','in_review','approved','changes_requested','on_hold','cancelled','done') NOT NULL DEFAULT 'todo',
  priority ENUM('urgent','high','medium','low') NOT NULL DEFAULT 'medium',
  task_type ENUM('design','copywriting','video','ad_campaign','seo','reporting','meeting','other') NOT NULL DEFAULT 'other',
  start_date DATE DEFAULT NULL,
  due_date DATETIME DEFAULT NULL,
  estimated_hours DECIMAL(6,2) DEFAULT NULL,
  created_by INT DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  FOREIGN KEY (parent_task_id) REFERENCES tasks(id) ON DELETE CASCADE,
  FOREIGN KEY (assignee_id) REFERENCES users(id) ON DELETE SET NULL,
  FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE comments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  task_id INT NOT NULL,
  user_id INT NOT NULL,
  body TEXT NOT NULL,
  is_internal TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE attachments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  task_id INT NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  stored_name VARCHAR(255) NOT NULL,
  uploaded_by INT DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE,
  FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE activity_logs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  task_id INT NOT NULL,
  user_id INT DEFAULT NULL,
  action VARCHAR(100) NOT NULL,
  old_value VARCHAR(255) DEFAULT NULL,
  new_value VARCHAR(255) DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE
);

-- Seed: starter departments — add/remove your own from the Departments page later
INSERT INTO departments (name) VALUES ('SEO'), ('Development'), ('Design'), ('Ads / Paid Media'), ('Content');

-- Seed: one admin user. Change this password after first login.
-- Password below is: ChangeMe123!
INSERT INTO users (name, email, password_hash, role, designation) VALUES
('Sanjay Ananda', 'admin@oddtusk.com', '$2y$10$a8Uwh8BhbsxCEKCi/T4dROq9Ai5SIgjE4CEXPrxW.KiR22MWNHFbW', 'founder', 'Founder & CEO');

-- Attendance (clock in/out) — one row per user per day.
CREATE TABLE attendance (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  date DATE NOT NULL,
  clock_in DATETIME DEFAULT NULL,
  clock_out DATETIME DEFAULT NULL,
  mode ENUM('office','remote') NOT NULL DEFAULT 'office',
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_user_date (user_id, date),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- Leave / WFH requests — one row per request, approved/declined by a manager
-- (for their own direct reports) or an admin (for anyone).
CREATE TABLE leave_requests (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  type ENUM('leave','wfh','sick','emergency') NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  reason TEXT DEFAULT NULL,
  status ENUM('pending','approved','declined') NOT NULL DEFAULT 'pending',
  decided_by INT DEFAULT NULL,
  decided_at DATETIME DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (decided_by) REFERENCES users(id) ON DELETE SET NULL
);

-- Time tracking entries — one row per start/stop timer session or manually
-- logged block of time, with a draft -> submitted -> approved workflow
-- (submitted by the user, approved by their manager/department or an admin).
CREATE TABLE time_entries (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  task_id INT DEFAULT NULL,
  project_id INT DEFAULT NULL,
  start_time DATETIME NOT NULL,
  end_time DATETIME DEFAULT NULL,
  duration_seconds INT DEFAULT NULL,
  note VARCHAR(255) DEFAULT NULL,
  status ENUM('draft','submitted','approved') NOT NULL DEFAULT 'draft',
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE SET NULL,
  FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL
);
