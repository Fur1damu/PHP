CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(160) NOT NULL,
    email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('employee','manager','admin') NOT NULL,
    status ENUM('active','blocked','archived') NOT NULL DEFAULT 'active',
    auth_version INT UNSIGNED NOT NULL DEFAULT 1,
    must_change BOOLEAN NOT NULL DEFAULT TRUE,
    temporary_until DATETIME NULL,
    department_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    INDEX (department_id, status),
    CHECK (department_id IS NULL OR role = 'employee')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS departments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(160) NOT NULL UNIQUE,
    manager_id BIGINT UNSIGNED NULL UNIQUE,
    archived BOOLEAN NOT NULL DEFAULT FALSE,
    FOREIGN KEY (manager_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS organization_settings (
    id TINYINT PRIMARY KEY CHECK (id = 1),
    timezone VARCHAR(80) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS department_assignments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    department_id BIGINT UNSIGNED NOT NULL,
    started_at DATETIME NOT NULL,
    ended_at DATETIME NULL,
    open_user_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(ended_at IS NULL,user_id,NULL)) STORED UNIQUE,
    INDEX (user_id, started_at),
    INDEX (department_id, started_at),
    CHECK (ended_at IS NULL OR ended_at >= started_at),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (department_id) REFERENCES departments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS department_transfers (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    from_department_id BIGINT UNSIGNED NOT NULL,
    to_department_id BIGINT UNSIGNED NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    effective_at DATETIME NOT NULL,
    status ENUM('pending','applied','cancelled') NOT NULL DEFAULT 'pending',
    pending_user_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(status='pending',user_id,NULL)) STORED UNIQUE,
    INDEX (status,effective_at,user_id),
    INDEX (from_department_id,status,effective_at),
    INDEX (to_department_id,status,effective_at),
    CHECK (from_department_id <> to_department_id),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (actor_id) REFERENCES users(id),
    FOREIGN KEY (from_department_id) REFERENCES departments(id),
    FOREIGN KEY (to_department_id) REFERENCES departments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tasks (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    department_id BIGINT UNSIGNED NOT NULL,
    creator_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT NOT NULL,
    status ENUM('assigned','working','review','done','cancelled') NOT NULL DEFAULT 'assigned',
    version INT UNSIGNED NOT NULL DEFAULT 1,
    submission_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    INDEX (department_id,status),
    INDEX (user_id,status),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (creator_id) REFERENCES users(id),
    FOREIGN KEY (department_id) REFERENCES departments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS task_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    task_id BIGINT UNSIGNED NOT NULL,
    actor_id BIGINT UNSIGNED NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    action VARCHAR(30) NOT NULL,
    status VARCHAR(20) NOT NULL,
    occurred_at DATETIME NOT NULL,
    submission_id BIGINT UNSIGNED NULL,
    reason TEXT NULL,
    INDEX (task_id,occurred_at,id),
    FOREIGN KEY (task_id) REFERENCES tasks(id),
    FOREIGN KEY (actor_id) REFERENCES users(id),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (submission_id) REFERENCES task_events(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS timesheets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    department_id BIGINT UNSIGNED NOT NULL,
    month DATE NOT NULL CHECK (DAYOFMONTH(month) = 1),
    status ENUM('draft','returned','review','approved') NOT NULL DEFAULT 'draft',
    submission_id BIGINT UNSIGNED NULL,
    approval_id BIGINT UNSIGNED NULL,
    approved_seconds BIGINT UNSIGNED NULL,
    UNIQUE (user_id,month),
    INDEX (department_id,month),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (department_id) REFERENCES departments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS timesheet_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    timesheet_id BIGINT UNSIGNED NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL,
    occurred_at DATETIME NOT NULL,
    submission_id BIGINT UNSIGNED NULL,
    seconds BIGINT UNSIGNED NOT NULL,
    reason TEXT NULL,
    FOREIGN KEY (timesheet_id) REFERENCES timesheets(id),
    FOREIGN KEY (actor_id) REFERENCES users(id),
    FOREIGN KEY (submission_id) REFERENCES timesheet_events(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS timer_runs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    task_id BIGINT UNSIGNED NOT NULL,
    timesheet_id BIGINT UNSIGNED NOT NULL,
    started_at DATETIME NOT NULL,
    ended_at DATETIME NULL,
    stop_reason VARCHAR(30) NULL,
    check_interval INT UNSIGNED NOT NULL CHECK (check_interval > 0),
    check_window INT UNSIGNED NOT NULL CHECK (check_window > 0),
    question INT UNSIGNED NOT NULL DEFAULT 1,
    question_at DATETIME NOT NULL,
    deadline_at DATETIME NOT NULL,
    open_user_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(ended_at IS NULL,user_id,NULL)) STORED UNIQUE,
    is_open BOOLEAN GENERATED ALWAYS AS (ended_at IS NULL) STORED,
    INDEX (is_open,deadline_at,user_id),
    INDEX (user_id,started_at),
    CHECK (ended_at IS NULL OR ended_at >= started_at),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (task_id) REFERENCES tasks(id),
    FOREIGN KEY (timesheet_id) REFERENCES timesheets(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS activity_checks (
    timer_run_id BIGINT UNSIGNED NOT NULL,
    question INT UNSIGNED NOT NULL,
    question_at DATETIME NOT NULL,
    deadline_at DATETIME NOT NULL,
    result ENUM('continue','finish','missed','stopped') NOT NULL,
    processed_at DATETIME NOT NULL,
    PRIMARY KEY (timer_run_id,question),
    FOREIGN KEY (timer_run_id) REFERENCES timer_runs(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS timer_start_requests (
    user_id BIGINT UNSIGNED NOT NULL,
    start_request_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    task_id BIGINT UNSIGNED NOT NULL,
    timer_run_id BIGINT UNSIGNED NULL,
    result SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id,start_request_id),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (task_id) REFERENCES tasks(id),
    FOREIGN KEY (timer_run_id) REFERENCES timer_runs(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS time_entries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    task_id BIGINT UNSIGNED NOT NULL,
    timesheet_id BIGINT UNSIGNED NOT NULL,
    started_at DATETIME NOT NULL,
    ended_at DATETIME NOT NULL,
    source ENUM('timer','manual','correction') NOT NULL,
    timer_run_id BIGINT UNSIGNED NULL,
    replaces_entry_id BIGINT UNSIGNED NULL,
    removed BOOLEAN NOT NULL DEFAULT FALSE,
    INDEX (user_id,removed,started_at),
    INDEX (timesheet_id,started_at),
    INDEX (timer_run_id,source,started_at),
    CHECK (ended_at > started_at),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (task_id) REFERENCES tasks(id),
    FOREIGN KEY (timesheet_id) REFERENCES timesheets(id),
    FOREIGN KEY (timer_run_id) REFERENCES timer_runs(id),
    FOREIGN KEY (replaces_entry_id) REFERENCES time_entries(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS time_entry_changes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    original_id BIGINT UNSIGNED NULL,
    occurred_at DATETIME NOT NULL,
    reason TEXT NOT NULL,
    before_value JSON NULL,
    after_value JSON NOT NULL,
    INDEX (user_id,occurred_at),
    FOREIGN KEY (actor_id) REFERENCES users(id),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (original_id) REFERENCES time_entries(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS admin_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_id BIGINT UNSIGNED NULL,
    user_id BIGINT UNSIGNED NULL,
    department_id BIGINT UNSIGNED NULL,
    action VARCHAR(40) NOT NULL,
    occurred_at DATETIME NOT NULL,
    reason TEXT NULL,
    before_value JSON NULL,
    after_value JSON NULL,
    FOREIGN KEY (actor_id) REFERENCES users(id),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (department_id) REFERENCES departments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS login_attempts (
    email VARBINARY(254) NOT NULL,
    ip VARBINARY(16) NOT NULL,
    window_started_at DATETIME NOT NULL,
    failures SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (email,ip),
    INDEX (window_started_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS admin_guard (
    id TINYINT PRIMARY KEY CHECK (id = 1)
) ENGINE=InnoDB;

INSERT IGNORE INTO admin_guard (id) VALUES (1);
