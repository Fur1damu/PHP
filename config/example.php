<?php
declare(strict_types=1);

return [
    'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=worktime;charset=utf8mb4',
    'user' => 'worktime',
    'password' => 'change-me',
    // Use a separate MySQL account with DDL privileges for migrations.
    'migration_user' => 'worktime_migrate',
    'migration_password' => 'change-me',
    'timezone' => 'Asia/Tokyo',
    'secure' => true,
    'trusted_proxies' => [],
    'session_path' => dirname(__DIR__) . '/var/sessions',
    'scheduler_log' => dirname(__DIR__) . '/var/scheduler.log',
    'check_interval' => 3600,
    'check_window' => 300,
];
