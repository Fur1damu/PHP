<?php
declare(strict_types=1);

namespace Worktime;

use PDOException;

final class Ledger
{
    public function __construct(
        private Database $db,
        private Clock $clock,
        private Calendar $calendar,
        private int $interval = 3600,
        private int $window = 300,
    ) {
    }

    public function user(int $id, bool $lock = false): array
    {
        return $this->db->one('SELECT * FROM users WHERE id=?' . ($lock ? ' FOR UPDATE' : ''), [$id])
            ?? throw new Problem(404, 'Учётная запись не найдена.');
    }

    public function requireCurrent(array $actor, array $current): void
    {
        if ($current['status'] !== 'active' || $current['must_change']
            || $current['auth_version'] !== $actor['auth_version'] || $current['role'] !== $actor['role']) {
            throw new Problem(401, 'Войдите снова.');
        }
    }

    public function manager(array $actor, ?int $department = null, bool $lock = false): array
    {
        $params = [$actor['id'], $actor['auth_version']];
        if ($department !== null) {
            $params[] = $department;
        }
        $row = $actor['role'] === 'manager' ? $this->db->one(
            "SELECT d.* FROM departments d JOIN users u ON u.id=d.manager_id
             WHERE d.manager_id=? AND u.auth_version=? AND u.status='active' AND u.role='manager' AND u.must_change=0"
            . ($department === null ? '' : ' AND d.id=?') . ($lock ? ' FOR SHARE' : ''), $params) : null;
        return $row ?? throw new Problem(403, 'Действие доступно руководителю этого отдела.');
    }

    public function reconcile(int $id): void
    {
        $now = Calendar::sql($this->clock->now());
        if (!$this->db->one('SELECT 1 FROM department_transfers WHERE pending_user_id=? AND effective_at<=?', [$id, $now])
            && !$this->db->one('SELECT 1 FROM timer_runs WHERE open_user_id=? AND deadline_at<=?', [$id, $now])) {
            return;
        }
        $this->db->transaction(function () use ($id) {
            $user = $this->user($id, true);
            $this->applyDue($user, $this->clock->now());
        });
    }

    public function reconcileDepartment(int $department): void
    {
        $now = Calendar::sql($this->clock->now());
        $ids = $this->db->all(
            "SELECT user_id FROM department_transfers WHERE from_department_id=? AND status='pending' AND effective_at<=?
             UNION SELECT user_id FROM department_transfers WHERE to_department_id=? AND status='pending' AND effective_at<=?
             UNION SELECT r.user_id FROM timer_runs r JOIN tasks t ON t.id=r.task_id
                   WHERE r.is_open=1 AND r.deadline_at<=? AND t.department_id=? ORDER BY user_id",
            [$department, $now, $department, $now, $now, $department]
        );
        foreach ($ids as $row) {
            $this->reconcile((int)$row['user_id']);
        }
    }

    public function applyDue(array $user, int $now): array
    {
        $transfer = $this->db->one('SELECT * FROM department_transfers WHERE pending_user_id=? FOR UPDATE', [$user['id']]);
        if ($transfer && $transfer['effective_at'] <= Calendar::sql($now)) {
            $boundary = Calendar::unix($transfer['effective_at']);
            $this->db->all('SELECT id FROM departments WHERE id IN (?,?) ORDER BY id FOR SHARE',
                [$transfer['from_department_id'], $transfer['to_department_id']]);
            $this->stopOpen((int)$user['id'], $boundary, 'transfer', $now);
            $this->endAssignment($user, $boundary, 'Перевод в другой отдел');
            $this->db->query('INSERT INTO department_assignments (user_id,department_id,started_at) VALUES (?,?,?)',
                [$user['id'], $transfer['to_department_id'], $transfer['effective_at']]);
            $this->db->query('UPDATE users SET department_id=? WHERE id=?', [$transfer['to_department_id'], $user['id']]);
            $this->db->query("UPDATE department_transfers SET status='applied' WHERE id=?", [$transfer['id']]);
            $this->db->query(
                "INSERT INTO admin_events (user_id,department_id,action,occurred_at,before_value,after_value)
                 VALUES (?,?,'transfer_applied',?,?,?)",
                [$user['id'], $transfer['to_department_id'], Calendar::sql($now),
                 json_encode(['department' => $user['department_id']]), json_encode(['effective_at' => $transfer['effective_at']])]
            );
            $user['department_id'] = $transfer['to_department_id'];
        }
        $run = $this->open((int)$user['id'], true);
        if ($run && $run['deadline_at'] <= Calendar::sql($now)) {
            $this->closeRun($run, Calendar::unix($run['question_at']), 'missed', $now);
        }
        return $user;
    }

    public function endAssignment(array $user, int $at, string $reason): void
    {
        $assignment = $this->db->one('SELECT * FROM department_assignments WHERE open_user_id=? FOR UPDATE', [$user['id']]);
        if (!$assignment) {
            return;
        }
        $stamp = Calendar::sql($at);
        foreach ($this->calendar->split(Calendar::unix($assignment['started_at']), $at) as $month => $_) {
            $this->sheet((int)$user['id'], $month, (int)$assignment['department_id'], true);
        }
        $tasks = $this->db->all("SELECT * FROM tasks WHERE user_id=? AND department_id=?
            AND status IN ('assigned','working','review') ORDER BY id FOR UPDATE", [$user['id'], $assignment['department_id']]);
        foreach ($tasks as $task) {
            $this->taskEvent($task, null, 'cancel', 'cancelled', $at, $reason);
        }
        $this->db->query('UPDATE department_assignments SET ended_at=? WHERE id=?', [$stamp, $assignment['id']]);
    }

    public function departmentForMonth(int $id, string $month, bool $lock = false): int
    {
        [$start, $end] = $this->calendar->monthBounds($month);
        if ($month > $this->calendar->month($this->clock->now())) {
            throw new Problem(422, 'Месяц ещё не наступил.');
        }
        $assignment = $this->db->one(
            'SELECT department_id FROM department_assignments WHERE user_id=? AND started_at<?
             AND (ended_at IS NULL OR (ended_at>? AND ended_at>started_at)) ORDER BY started_at DESC,id DESC LIMIT 1'
             . ($lock ? ' FOR UPDATE' : ''), [$id, Calendar::sql($end), Calendar::sql($start)]
        );
        return (int)($assignment['department_id'] ?? throw new Problem(404, 'За этот месяц назначения нет.'));
    }

    public function sheet(int $id, string $month, int $department, bool $create = false, bool $lock = false): ?array
    {
        $sql = 'SELECT * FROM timesheets WHERE user_id=? AND month=?';
        $key = [$id, $month];
        $sheet = $this->db->one($sql . ($lock || $create ? ' FOR UPDATE' : ''), $key);
        if (!$sheet && $create) {
            try {
                $this->db->query('INSERT INTO timesheets (user_id,month,department_id) VALUES (?,?,?)', [$id, $month, $department]);
            } catch (PDOException $error) {
                if ((int)($error->errorInfo[1] ?? 0) !== 1062) {
                    throw $error;
                }
            }
            $sheet = $this->db->one($sql . ' FOR UPDATE', $key);
        }
        if ($sheet && (int)$sheet['department_id'] !== $department) {
            throw new Problem(409, 'Месяц закреплён за другим отделом.');
        }
        return $sheet;
    }

    private function open(int $user, bool $lock = false): ?array
    {
        return $this->db->one('SELECT * FROM timer_runs WHERE open_user_id=?' . ($lock ? ' FOR UPDATE' : ''), [$user]);
    }

    public function stopOpen(int $user, int $at, string $reason, ?int $processed = null): void
    {
        $run = $this->open($user, true);
        if ($run) {
            $expired = $run['deadline_at'] <= Calendar::sql($at);
            $this->closeRun($run, $expired ? Calendar::unix($run['question_at']) : $at,
                $expired ? 'missed' : $reason, $processed ?? $at);
        }
    }

    private function recordAnswer(array $run, string $result, int $at): void
    {
        $this->db->query('INSERT INTO activity_checks VALUES (?,?,?,?,?,?)',
            [$run['id'], $run['question'], $run['question_at'], $run['deadline_at'], $result, Calendar::sql($at)]);
    }

    private function closeRun(array $run, int $end, string $reason, int $processed): void
    {
        $start = Calendar::unix($run['started_at']);
        $task = $this->task((int)$run['task_id'], true);
        foreach ($this->calendar->split($start, $end) as $month => [$from, $to]) {
            $department = $this->departmentForMonth((int)$run['user_id'], $month, true);
            $sheet = $this->sheet((int)$run['user_id'], $month, $department, true);
            if ($task['department_id'] !== $sheet['department_id']) {
                throw new \LogicException('Отдел таймера не совпадает с отделом табеля.');
            }
            $this->editable($sheet);
            $this->db->query("INSERT INTO time_entries (user_id,task_id,timesheet_id,started_at,ended_at,source,timer_run_id)
                             VALUES (?,?,?,?,?,'timer',?)",
                [$run['user_id'], $run['task_id'], $sheet['id'], Calendar::sql($from), Calendar::sql($to), $run['id']]);
        }
        if ($end >= Calendar::unix($run['question_at'])) {
            $answer = match ($reason) {'missed' => 'missed', 'finish' => 'finish', default => 'stopped'};
            $this->recordAnswer($run, $answer, $processed);
        }
        $this->db->query('UPDATE timer_runs SET ended_at=?,stop_reason=? WHERE id=?', [Calendar::sql($end), $reason, $run['id']]);
    }

    public function timerState(int $id, ?int $now = null): array
    {
        $run = $this->db->one('SELECT r.*,t.title FROM timer_runs r JOIN tasks t ON t.id=r.task_id WHERE r.open_user_id=?', [$id]);
        $last = $this->db->one('SELECT id,stop_reason,ended_at FROM timer_runs WHERE user_id=? AND ended_at IS NOT NULL ORDER BY id DESC LIMIT 1', [$id]);
        if ($last) {
            $last['ended_at'] = Calendar::unix($last['ended_at']);
        }
        return [
            'server_time' => $now ?? $this->clock->now(),
            'run' => $run ? [
                'id' => (int)$run['id'], 'task_id' => (int)$run['task_id'], 'title' => $run['title'],
                'started_at' => Calendar::unix($run['started_at']), 'question' => (int)$run['question'],
                'question_at' => Calendar::unix($run['question_at']), 'deadline_at' => Calendar::unix($run['deadline_at']),
            ] : null,
            'last_stop' => $last,
        ];
    }

    public function timer(array $actor, array $input): array
    {
        $id = (int)$actor['id'];
        $this->reconcile($id);
        return $this->db->transaction(function () use ($id, $actor, $input) {
            $user = $this->user($id, true);
            $this->requireCurrent($actor, $user);
            $now = $this->clock->now();
            $user = $this->applyDue($user, $now);
            if (!$user['department_id']) {
                throw new Problem(403, 'Вам пока не назначен отдел.');
            }
            $run = $this->open($id, true);
            $action = $input['action'] ?? '';
            $code = 200;
            $originalRun = null;
            if ($action === 'start') {
                [$code, $originalRun] = $this->startTimer($user, $run, $input, $now);
            } elseif (in_array($action, ['stop', 'continue', 'finish'], true)) {
                $runId = Input::id($input['run_id'] ?? null);
                if ($run && (int)$run['id'] === $runId) {
                    if ($action === 'stop') {
                        $this->closeRun($run, $now, 'stop', $now);
                    } elseif ((int)$run['question'] === Input::id($input['question'] ?? null)
                        && Calendar::sql($now) >= $run['question_at'] && Calendar::sql($now) < $run['deadline_at']) {
                        if ($action === 'finish') {
                            $this->closeRun($run, $now, 'finish', $now);
                        } else {
                            $this->recordAnswer($run, 'continue', $now);
                            $next = $now + (int)$run['check_interval'];
                            $this->db->query('UPDATE timer_runs SET question=question+1,question_at=?,deadline_at=? WHERE id=?',
                                [Calendar::sql($next), Calendar::sql($next + (int)$run['check_window']), $run['id']]);
                        }
                    }
                }
            } else {
                throw new Problem(422, 'Неизвестная команда таймера.');
            }
            $state = $this->timerState($id, $now);
            if ($originalRun !== null) {
                $state['start_run_id'] = (int)$originalRun;
            }
            if ($code === 409) {
                $state['error'] = 'Запуск недоступен. Обновите карточку или остановите текущий таймер.';
            }
            return [$code, $state];
        });
    }

    private function startTimer(array $user, ?array $run, array $input, int $now): array
    {
        $request = is_string($input['start_request_id'] ?? null) ? strtolower($input['start_request_id']) : '';
        if (!preg_match('/^[\da-f]{8}-[\da-f]{4}-[1-8][\da-f]{3}-[89ab][\da-f]{3}-[\da-f]{12}$/D', $request)) {
            throw new Problem(422, 'Некорректный идентификатор команды запуска.');
        }
        $taskId = Input::id($input['task_id'] ?? null);
        $saved = $this->db->one('SELECT * FROM timer_start_requests WHERE user_id=? AND start_request_id=? FOR UPDATE', [$user['id'], $request]);
        if ($saved) {
            return (int)$saved['task_id'] === $taskId ? [(int)$saved['result'], $saved['timer_run_id']] : [409, null];
        }
        $task = $this->task($taskId, true);
        if ($task['user_id'] !== $user['id'] || $task['department_id'] !== $user['department_id']) {
            throw new Problem(403, 'Задача вам недоступна.');
        }
        $code = 200;
        $runId = null;
        if ($run) {
            if ((int)$run['task_id'] === $taskId) {
                $runId = $run['id'];
            } else {
                $code = 409;
            }
        } elseif (in_array($task['status'], ['assigned', 'working'], true)) {
            $sheet = $this->sheet((int)$user['id'], $this->calendar->month($now), (int)$user['department_id'], true);
            $this->editable($sheet);
            $runId = $this->db->insert(
                'INSERT INTO timer_runs (user_id,task_id,timesheet_id,started_at,check_interval,check_window,question_at,deadline_at)
                 VALUES (?,?,?,?,?,?,?,?)',
                [$user['id'], $taskId, $sheet['id'], Calendar::sql($now), $this->interval, $this->window,
                 Calendar::sql($now + $this->interval), Calendar::sql($now + $this->interval + $this->window)]
            );
            if ($task['status'] === 'assigned') {
                $this->taskEvent($task, (int)$user['id'], 'start', 'working', $now);
            }
        } else {
            $code = 409;
        }
        $this->db->query('INSERT INTO timer_start_requests VALUES (?,?,?,?,?)', [$user['id'], $request, $taskId, $runId, $code]);
        return [$code, $runId];
    }

    public function task(int $id, bool $lock = false): array
    {
        return $this->db->one('SELECT * FROM tasks WHERE id=?' . ($lock ? ' FOR UPDATE' : ''), [$id])
            ?? throw new Problem(404, 'Задача не найдена.');
    }

    public function taskAccess(array $actor, array $task): void
    {
        if ($actor['role'] === 'manager') {
            $this->manager($actor, (int)$task['department_id']);
        } elseif ($actor['role'] !== 'employee' || $actor['id'] !== $task['user_id']) {
            throw new Problem(403, 'Задача вам недоступна.');
        }
    }

    private function taskEvent(array $task, ?int $actor, string $action, string $status, int $now, ?string $reason = null): void
    {
        $event = $this->db->insert(
            'INSERT INTO task_events (task_id,actor_id,user_id,action,status,occurred_at,submission_id,reason) VALUES (?,?,?,?,?,?,?,?)',
            [$task['id'], $actor, $task['user_id'], $action, $status, Calendar::sql($now), $task['submission_id'], $reason]
        );
        if ($action !== 'create') {
            $this->db->query('UPDATE tasks SET user_id=?,status=?,version=version+1,submission_id=? WHERE id=?',
                [$task['user_id'], $status, $status === 'review' ? $event : null, $task['id']]);
        }
    }

    public function createTask(array $actor, array $input): int
    {
        $id = Input::id($input['user_id'] ?? null);
        $title = Input::text($input['title'] ?? null, 200);
        $description = Input::text($input['description'] ?? null, 10000, false);
        $this->reconcile($id);
        return $this->db->transaction(function () use ($actor, $id, $title, $description) {
            $user = $this->user($id, true);
            $department = $this->manager($actor, null, true);
            $now = $this->clock->now();
            $user = $this->applyDue($user, $now);
            $this->assignee($user, $department);
            $taskId = $this->db->insert('INSERT INTO tasks (department_id,creator_id,user_id,title,description,created_at) VALUES (?,?,?,?,?,?)',
                [$department['id'], $actor['id'], $id, $title, $description, Calendar::sql($now)]);
            $this->taskEvent($this->task($taskId, true), (int)$actor['id'], 'create', 'assigned', $now);
            return $taskId;
        });
    }

    private function assignee(array $user, array $department): void
    {
        if ($department['archived'] || $user['status'] !== 'active' || $user['role'] !== 'employee'
            || $user['department_id'] !== $department['id']) {
            throw new Problem(409, 'Выберите действующего сотрудника отдела.');
        }
    }

    public function hasManualTime(int $task, int $user, bool $lock = false): bool
    {
        return (bool)$this->db->one(
            'SELECT id FROM time_entries WHERE task_id=? AND user_id=? AND removed=0 AND timer_run_id IS NULL LIMIT 1'
            . ($lock ? ' FOR UPDATE' : ''), [$task, $user]
        );
    }

    public function changeTask(array $actor, int $id, array $input): void
    {
        $action = $input['action'] ?? '';
        $original = $this->task($id);
        $this->taskAccess($actor, $original);
        $assignee = (int)$original['user_id'];
        $next = $action === 'reassign' ? Input::id($input['user_id'] ?? null) : $assignee;
        $ids = array_unique([$assignee, $next]);
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $userId) {
            $this->reconcile($userId);
        }
        $this->db->transaction(function () use ($actor, $id, $input, $action, $ids, $assignee, $next) {
            $people = [];
            foreach ($ids as $person) {
                $people[$person] = $this->user($person, true);
            }
            $department = $actor['role'] === 'manager' ? $this->manager($actor, null, true) : null;
            $now = $this->clock->now();
            foreach ($people as $person => $user) {
                $people[$person] = $this->applyDue($user, $now);
            }
            $task = $this->task($id, true);
            $url = '/task?id=' . $id;
            if ((int)$task['user_id'] !== $assignee) {
                throw new Problem(409, 'Исполнитель уже изменился.', $url);
            }
            if ($department && $task['department_id'] !== $department['id']) {
                throw new Problem(403, 'Задача другого отдела.');
            }
            $run = $this->open($assignee, true);
            $running = $run && (int)$run['task_id'] === $id;
            $status = $task['status'];
            $reason = null;
            if ($department && (string)$task['version'] !== ($input['version'] ?? null)) {
                throw new Problem(409, 'Версия задачи изменилась.', $url);
            }
            if ($action === 'edit') {
                if (!$department) {
                    throw new Problem(403, 'Редактирование доступно руководителю отдела.');
                }
                if ($status !== 'assigned' || $running) {
                    throw new Problem(409, 'Редактирование доступно, пока задача в статусе «Назначена».', $url);
                }
                $title = Input::text($input['title'] ?? null, 200);
                $description = Input::text($input['description'] ?? null, 10000, false);
                $this->db->query('UPDATE tasks SET title=?,description=? WHERE id=?', [$title, $description, $id]);
            } elseif ($action === 'submit' && !$department) {
                $this->requireCurrent($actor, $people[$assignee]);
                $manual = $status === 'assigned' && $this->hasManualTime($id, $assignee, true);
                if ($running || ($status !== 'working' && !$manual)) {
                    throw new Problem(409, 'Остановите таймер задачи и проверьте её статус и учтённое время.', $url);
                }
                $status = 'review';
            } elseif ($department && in_array($action, ['accept', 'return'], true)) {
                if ($status !== 'review' || (string)$task['submission_id'] !== ($input['submission_id'] ?? null)) {
                    throw new Problem(409, 'Версия задачи изменилась.', $url);
                }
                $status = $action === 'accept' ? 'done' : 'working';
                $reason = $action === 'return' ? Input::text($input['reason'] ?? null, 4000) : null;
            } elseif ($department && $action === 'cancel' && !$running && in_array($status, ['assigned','working','review'], true)) {
                $status = 'cancelled';
                $reason = Input::text($input['reason'] ?? null, 4000);
            } elseif ($department && $action === 'reassign' && $next !== $assignee && !$running && in_array($status, ['assigned','working'], true)
                && !$this->db->one('SELECT id FROM time_entries WHERE task_id=? LIMIT 1 FOR UPDATE', [$id])) {
                $this->assignee($people[$next], $department);
                $task['user_id'] = $next;
                $status = 'assigned';
            } else {
                throw new Problem(409, 'Действие недоступно для текущего состояния задачи.', $url);
            }
            $this->taskEvent($task, (int)$actor['id'], $action, $status, $now, $reason);
        });
    }

    public function sheetAccess(array $actor, array $employee, int $department, bool $edit = false): void
    {
        if ($actor['role'] === 'manager') {
            $this->manager($actor, $department, $edit);
            if ($edit && $employee['status'] === 'active') {
                throw new Problem(403, 'Действующий сотрудник сам исправляет и отправляет табель.');
            }
        } elseif ($actor['role'] !== 'employee' || $actor['id'] !== $employee['id']) {
            throw new Problem(403, 'Табель вам недоступен.');
        } elseif ($edit) {
            $this->requireCurrent($actor, $employee);
        }
    }

    public function scopeSheetUser(array $actor, int $id): void
    {
        if ($actor['role'] === 'employee' && (int)$actor['id'] === $id) {
            return;
        }
        if ($actor['role'] === 'manager') {
            $department = $this->manager($actor)['id'];
            if ($this->db->one('SELECT id FROM department_assignments WHERE user_id=? AND department_id=? LIMIT 1', [$id, $department])
                || $this->db->one('SELECT id FROM department_transfers WHERE pending_user_id=? AND to_department_id=? AND effective_at<=?',
                    [$id, $department, Calendar::sql($this->clock->now())])) {
                return;
            }
        }
        throw new Problem(403, 'Табель вам недоступен.');
    }

    private function editable(array $sheet): void
    {
        if (!in_array($sheet['status'], ['draft', 'returned'], true)) {
            throw new Problem(409, 'Табель закрыт для правок.');
        }
    }

    public function total(int $sheet, bool $lock = false): int
    {
        $rows = $this->db->all('SELECT TIMESTAMPDIFF(SECOND,started_at,ended_at) AS seconds FROM time_entries
            WHERE timesheet_id=? AND removed=0' . ($lock ? ' FOR UPDATE' : ''), [$sheet]);
        return (int)array_sum(array_column($rows, 'seconds'));
    }

    public function changeSheet(array $actor, int $id, string $month, array $input): void
    {
        $this->scopeSheetUser($actor, $id);
        $this->reconcile($id);
        $this->db->transaction(function () use ($actor, $id, $month, $input) {
            $user = $this->user($id, true);
            $now = $this->clock->now();
            $user = $this->applyDue($user, $now);
            $department = $this->departmentForMonth($id, $month, true);
            $action = $input['action'] ?? '';
            $edit = in_array($action, ['create','submit'], true);
            $this->sheetAccess($actor, $user, $department, $edit);
            if (!$edit) {
                $this->manager($actor, $department, true);
            }
            $sheet = $this->sheet($id, $month, $department, $edit, true);
            $url = '/sheet?user_id=' . $id . '&month=' . substr($month, 0, 7);
            if (!$sheet) {
                throw new Problem(409, 'Табель ещё не отправлен.', $url);
            }
            $reason = null;
            $seconds = $this->total((int)$sheet['id'], true);
            if ($edit) {
                $this->editable($sheet);
                if ($action === 'create') {
                    return;
                }
                [$start, $end] = $this->calendar->monthBounds($month);
                $run = $this->open($id, true);
                if ($now < $end || ($run && Calendar::unix($run['started_at']) < $end && $now > $start)) {
                    throw new Problem(409, 'Отправка доступна после конца месяца и остановки пересекающегося с ним таймера.', $url);
                }
                $status = 'review';
            } else {
                if ((string)$sheet['submission_id'] !== ($input['submission_id'] ?? null)
                    || (string)$seconds !== ($input['seconds'] ?? null)
                    || ($sheet['status'] === 'approved' && (string)$sheet['approval_id'] !== ($input['approval_id'] ?? null))) {
                    throw new Problem(409, 'Версия табеля изменилась.', $url);
                }
                if ($action === 'approve' && $sheet['status'] === 'review') {
                    $status = 'approved';
                } elseif ($action === 'return' && in_array($sheet['status'], ['review','approved'], true)) {
                    $status = 'returned';
                    $reason = Input::text($input['reason'] ?? null, 4000);
                } else {
                    throw new Problem(409, 'Действие недоступно для текущего состояния табеля.', $url);
                }
            }
            $event = $this->db->insert(
                'INSERT INTO timesheet_events (timesheet_id,actor_id,status,occurred_at,submission_id,seconds,reason) VALUES (?,?,?,?,?,?,?)',
                [$sheet['id'], $actor['id'], $status, Calendar::sql($now), $status === 'review' ? null : $sheet['submission_id'], $seconds, $reason]
            );
            $approved = $status === 'approved';
            $this->db->query('UPDATE timesheets SET status=?,submission_id=?,approval_id=?,approved_seconds=? WHERE id=?',
                [$status, $status === 'review' ? $event : $sheet['submission_id'], $approved ? $event : null, $approved ? $seconds : null, $sheet['id']]);
        });
    }

    public function changeEntry(array $actor, int $id, string $month, array $input): void
    {
        $this->scopeSheetUser($actor, $id);
        $reason = Input::text($input['reason'] ?? null, 4000);
        $action = $input['action'] ?? '';
        if (!in_array($action, ['add','edit','delete'], true)) {
            throw new Problem(422, 'Неизвестная операция с записью времени.');
        }
        $this->reconcile($id);
        $this->db->transaction(function () use ($actor, $id, $month, $input, $reason, $action) {
            $user = $this->user($id, true);
            $now = $this->clock->now();
            $user = $this->applyDue($user, $now);
            $department = $this->departmentForMonth($id, $month, true);
            $this->sheetAccess($actor, $user, $department, true);
            $original = null;
            if ($action !== 'add') {
                $sheet = $this->sheet($id, $month, $department, false, true);
                $original = $sheet ? $this->db->one('SELECT * FROM time_entries WHERE id=? AND timesheet_id=? AND removed=0 FOR UPDATE',
                    [Input::id($input['entry_id'] ?? null), $sheet['id']]) : null;
                if (!$original) {
                    throw new Problem(409, 'Запись уже изменилась.');
                }
                $this->editable($sheet);
            }
            $added = [];
            if ($action !== 'delete') {
                $task = $this->task($original ? (int)$original['task_id'] : Input::id($input['task_id'] ?? null), true);
                $start = $this->calendar->local(Input::text($input['start'] ?? null, 19), Input::text($input['start_offset'] ?? null, 6, false));
                $end = $this->calendar->local(Input::text($input['end'] ?? null, 19), Input::text($input['end_offset'] ?? null, 6, false));
                if ($end <= $start || $end > $now || $end - $start > 86400 || (int)$task['department_id'] !== $department) {
                    throw new Problem(422, 'Проверьте отдел задачи, границы интервала и предел в 24 часа.');
                }
                if ($action === 'add' && $this->calendar->month($start) !== $month) {
                    throw new Problem(422, 'Начало новой записи должно относиться к открытому месяцу.');
                }
                $this->checkEntry($id, $task, $start, $end, $original);
                foreach ($this->calendar->split($start, $end) as $partMonth => [$from, $to]) {
                    $partDepartment = $this->departmentForMonth($id, $partMonth, true);
                    if ($partDepartment !== $department) {
                        throw new Problem(422, 'Интервал выходит за пределы назначения в отделе задачи.');
                    }
                    $sheet = $this->sheet($id, $partMonth, $department, true);
                    $this->editable($sheet);
                    $row = [$id, $task['id'], $sheet['id'], Calendar::sql($from), Calendar::sql($to),
                        $original ? 'correction' : 'manual', $original['timer_run_id'] ?? null, $original['id'] ?? null];
                    $entryId = $this->db->insert('INSERT INTO time_entries
                        (user_id,task_id,timesheet_id,started_at,ended_at,source,timer_run_id,replaces_entry_id) VALUES (?,?,?,?,?,?,?,?)', $row);
                    $added[] = ['id' => $entryId, 'started_at' => $row[3], 'ended_at' => $row[4], 'timesheet_id' => $sheet['id'], 'task_id' => $task['id']];
                }
            }
            if ($original) {
                $this->db->query('UPDATE time_entries SET removed=1 WHERE id=?', [$original['id']]);
            }
            $this->db->query('INSERT INTO time_entry_changes
                (actor_id,user_id,original_id,occurred_at,reason,before_value,after_value) VALUES (?,?,?,?,?,?,?)',
                [$actor['id'], $id, $original['id'] ?? null, Calendar::sql($now), $reason,
                 $original ? json_encode($original, JSON_THROW_ON_ERROR) : null, json_encode($added, JSON_THROW_ON_ERROR)]);
        });
    }

    private function checkEntry(int $id, array $task, int $start, int $end, ?array $original): void
    {
        $from = Calendar::sql($start);
        $to = Calendar::sql($end);
        $assignment = $this->db->one('SELECT id FROM department_assignments WHERE user_id=? AND department_id=?
            AND started_at<=? AND (ended_at IS NULL OR ended_at>=?) LIMIT 1 FOR UPDATE', [$id, $task['department_id'], $from, $to]);
        $initial = $this->db->one('SELECT * FROM task_events WHERE task_id=? AND occurred_at<=?
            ORDER BY occurred_at DESC,id DESC LIMIT 1 FOR UPDATE', [$task['id'], $from]);
        // In each second, the last event defines the state from that boundary onward.
        $changes = $this->db->all('SELECT * FROM task_events WHERE task_id=? AND occurred_at>? AND occurred_at<?
            ORDER BY occurred_at,id FOR UPDATE', [$task['id'], $from, $to]);
        $states = [];
        foreach ($changes as $event) {
            $states[$event['occurred_at']] = $event;
        }
        array_unshift($states, $initial);
        foreach ($states as $event) {
            if (!$assignment || !$event || (int)$event['user_id'] !== $id || !in_array($event['status'], ['assigned','working'], true)) {
                throw new Problem(422, 'На всём интервале задача должна быть назначена сотруднику и доступна для работы.');
            }
        }
        $run = $this->open($id, true);
        if (($run && $run['started_at'] < $to) || $this->db->one(
            'SELECT id FROM time_entries WHERE user_id=? AND removed=0 AND id<>? AND started_at<? AND ended_at>? LIMIT 1 FOR UPDATE',
            [$id, $original['id'] ?? 0, $to, $from]
        )) {
            throw new Problem(409, 'Интервал пересекается с учтённым временем или открытым таймером.');
        }
    }
}
