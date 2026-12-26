<?php
declare(strict_types=1);

namespace Worktime;

final class Maintenance
{
    public function __construct(private Database $db, private Ledger $ledger, private Calendar $calendar, private Clock $clock)
    {
    }

    public function tick(string $path): void
    {
        $stamp = Calendar::sql($this->clock->now());
        $ids = $this->db->all("SELECT user_id FROM department_transfers WHERE status='pending' AND effective_at<=?
            UNION SELECT user_id FROM timer_runs WHERE is_open=1 AND deadline_at<=? ORDER BY user_id", [$stamp, $stamp]);
        $failures = [];
        foreach ($ids as $row) {
            try {
                $this->ledger->reconcile((int)$row['user_id']);
            } catch (\Throwable $error) {
                $failures[] = 'Сотрудник ' . $row['user_id'] . ' — ' . $error->getMessage();
            }
        }
        try {
            $this->db->query('DELETE FROM login_attempts WHERE window_started_at<=?', [Calendar::sql($this->clock->now() - 900)]);
        } catch (\Throwable $error) {
            $failures[] = $error->getMessage();
        }
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Не удалось создать каталог журнала планировщика.');
        }
        $line = json_encode(['time' => $stamp, 'status' => $failures ? 'error' : 'ok', 'processed' => count($ids), 'errors' => $failures],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (file_put_contents($path, $line . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException('Не удалось обновить журнал планировщика.');
        }
        if ($failures) {
            throw new \RuntimeException(implode(PHP_EOL, $failures));
        }
        $heartbeat = $path . '.ok';
        if ((!is_file($heartbeat) && file_put_contents($heartbeat, '') === false) || !touch($heartbeat, $this->clock->now())) {
            throw new \RuntimeException('Не удалось обновить время успешного запуска.');
        }
    }

    public function diagnose(): array
    {
        $checks = [
            'Отдел или сотрудник записи не совпадает с табелем' =>
                'SELECT e.id FROM time_entries e JOIN timesheets s ON s.id=e.timesheet_id JOIN tasks t ON t.id=e.task_id
                 WHERE t.department_id<>s.department_id OR e.user_id<>s.user_id',
            'Действующие записи пересекаются' =>
                'SELECT a.id FROM time_entries a JOIN time_entries b ON a.user_id=b.user_id AND a.id<b.id
                 WHERE a.removed=0 AND b.removed=0 AND a.started_at<b.ended_at AND b.started_at<a.ended_at',
            'Запись пересекается с открытым запуском' =>
                'SELECT e.id FROM time_entries e JOIN timer_runs r ON r.open_user_id=e.user_id WHERE e.removed=0 AND e.ended_at>r.started_at',
            'Согласованный итог не совпадает с записями' =>
                "SELECT s.id FROM timesheets s LEFT JOIN time_entries e ON e.timesheet_id=s.id AND e.removed=0
                 WHERE s.status='approved' GROUP BY s.id,s.approved_seconds
                 HAVING NOT (s.approved_seconds <=> COALESCE(SUM(TIMESTAMPDIFF(SECOND,e.started_at,e.ended_at)),0))",
            'Текущий отдел не совпадает с назначением' =>
                'SELECT u.id FROM users u LEFT JOIN department_assignments a ON a.open_user_id=u.id WHERE NOT (u.department_id <=> a.department_id)',
            'Периоды назначений пересекаются' =>
                "SELECT a.id FROM department_assignments a JOIN department_assignments b ON a.user_id=b.user_id AND a.id<b.id
                 WHERE a.started_at<COALESCE(b.ended_at,'9999-12-31') AND b.started_at<COALESCE(a.ended_at,'9999-12-31')
                 AND (a.ended_at IS NULL OR a.started_at<a.ended_at) AND (b.ended_at IS NULL OR b.started_at<b.ended_at)",
            'Недопустимый руководитель' =>
                "SELECT d.id FROM departments d JOIN users u ON u.id=d.manager_id WHERE u.role<>'manager' OR u.status='archived'
                 OR (u.status='blocked' AND NOT EXISTS (SELECT 1 FROM admin_events e WHERE e.user_id=u.id AND e.action='emergency'))",
        ];
        $errors = [];
        foreach ($checks as $name => $sql) {
            $ids = $this->db->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
            if ($ids) {
                $errors[] = $name . ' (ID ' . implode(', ', $ids) . ')';
            }
        }
        foreach ($this->db->all('SELECT * FROM timer_runs WHERE ended_at IS NOT NULL ORDER BY id') as $run) {
            $actual = $this->db->all("SELECT started_at,ended_at FROM time_entries WHERE timer_run_id=? AND source='timer' ORDER BY started_at,id", [$run['id']]);
            $expected = [];
            foreach ($this->calendar->split(Calendar::unix($run['started_at']), Calendar::unix($run['ended_at'])) as [$start, $end]) {
                $expected[] = ['started_at' => Calendar::sql($start), 'ended_at' => Calendar::sql($end)];
            }
            if ($actual !== $expected) {
                $errors[] = 'Исходные части запуска не соответствуют месячным границам (ID ' . $run['id'] . ')';
            }
        }
        foreach ($this->db->all('SELECT * FROM timesheets') as $sheet) {
            try {
                $department = $this->ledger->departmentForMonth((int)$sheet['user_id'], $sheet['month']);
            } catch (Problem) {
                $department = null;
            }
            if ($department !== (int)$sheet['department_id']) {
                $errors[] = 'Табель не соответствует истории назначений (ID ' . $sheet['id'] . ')';
            }
        }
        return $errors;
    }
}
