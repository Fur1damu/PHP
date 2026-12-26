<?php
declare(strict_types=1);

namespace Worktime;

final class Migrations
{
    public function __construct(private Database $db, private Calendar $calendar, private Clock $clock)
    {
    }

    public function run(): void
    {
        $schema = $this->db->one('SELECT DATABASE() AS name')['name'];
        $lock = 'worktime:migrate:' . substr(hash('sha256', $schema), 0, 40);
        if ((int)$this->db->one('SELECT GET_LOCK(?,5) AS acquired', [$lock])['acquired'] !== 1) {
            throw new \RuntimeException('Другая миграция уже выполняется.');
        }
        try {
            $this->db->query('CREATE TABLE IF NOT EXISTS schema_migrations (
                version INT PRIMARY KEY, applied_at DATETIME NOT NULL) ENGINE=InnoDB');
            foreach (glob(dirname(__DIR__) . '/database/*.sql') as $file) {
                $version = (int)basename($file);
                if ($this->db->one('SELECT version FROM schema_migrations WHERE version=?', [$version])) {
                    continue;
                }
                $sql = file_get_contents($file);
                if ($sql === false) {
                    throw new \RuntimeException('Не удалось прочитать миграцию ' . basename($file));
                }
                if ($version !== 2 || !$this->departmentForeignKey()) {
                    foreach (preg_split('/;\s*(?:\r?\n|$)/', $sql, -1, PREG_SPLIT_NO_EMPTY) as $index => $statement) {
                        if (trim($statement) === '') {
                            continue;
                        }
                        fwrite(STDERR, sprintf("Миграция %03d, шаг %d\n", $version, $index + 1));
                        $this->db->query($statement);
                    }
                }
                $this->verify($version);
                $this->db->query('INSERT INTO schema_migrations VALUES (?,?)', [$version, Calendar::sql($this->clock->now())]);
            }
            $this->db->query('INSERT IGNORE INTO organization_settings VALUES (1,?)', [$this->calendar->zone->getName()]);
            if ($this->db->one('SELECT timezone FROM organization_settings WHERE id=1')['timezone'] !== $this->calendar->zone->getName()) {
                throw new \RuntimeException('Настроенный часовой пояс отличается от сохранённого.');
            }
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private function departmentForeignKey(): bool
    {
        return (bool)$this->db->one("SELECT 1 FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='users' AND CONSTRAINT_NAME='users_department_fk' AND COLUMN_NAME='department_id'
            AND REFERENCED_TABLE_NAME='departments' AND REFERENCED_COLUMN_NAME='id'");
    }

    private function verify(int $version): void
    {
        if ($version === 1) {
            $tables = ['users','departments','organization_settings','department_assignments','department_transfers','tasks','task_events',
                'timesheets','timesheet_events','timer_runs','activity_checks','timer_start_requests','time_entries','time_entry_changes',
                'admin_events','login_attempts','admin_guard'];
            foreach ($tables as $table) {
                if (!$this->db->one("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND ENGINE='InnoDB'", [$table])) {
                    throw new \RuntimeException('Не найдена таблица InnoDB ' . $table);
                }
            }
        }
        if ($version === 2 && !$this->departmentForeignKey()) {
            throw new \RuntimeException('Не создан внешний ключ текущего отдела.');
        }
    }
}
