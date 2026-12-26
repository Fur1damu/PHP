<?php
declare(strict_types=1);

namespace Worktime;

use PDOException;

final class Directory
{
    public function __construct(private Database $db, private Clock $clock, private Calendar $calendar, private Ledger $ledger)
    {
    }

    private function serialized(?array $actor, array $ids, callable $operation): mixed
    {
        if ($actor) {
            $ids[] = (int)$actor['id'];
        }
        $ids = array_unique($ids);
        sort($ids, SORT_NUMERIC);
        try {
            return $this->db->transaction(function () use ($actor, $ids, $operation) {
                $people = [];
                foreach ($ids as $id) {
                    $people[$id] = $this->ledger->user($id, true);
                }
                $this->db->one('SELECT id FROM admin_guard WHERE id=1 FOR UPDATE');
                if ($actor) {
                    $this->ledger->requireCurrent($actor, $people[$actor['id']]);
                    if ($actor['role'] !== 'admin') {
                        throw new Problem(403, 'Действие доступно администратору.');
                    }
                }
                return $operation($people);
            });
        } catch (PDOException $error) {
            if ((int)($error->errorInfo[1] ?? 0) === 1062) {
                throw new Problem(409, 'Название отдела, email или назначение уже используется.');
            }
            throw $error;
        }
    }

    private function audit(?array $actor, ?int $id, ?int $department, string $action, int $now, ?string $reason = null,
        ?array $before = null, ?array $after = null): void
    {
        $this->db->query(
            'INSERT INTO admin_events (actor_id,user_id,department_id,action,occurred_at,reason,before_value,after_value) VALUES (?,?,?,?,?,?,?,?)',
            [$actor['id'] ?? null, $id, $department, $action, Calendar::sql($now), $reason,
             $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
             $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR)]
        );
    }

    private function role(mixed $role): string
    {
        if (!in_array($role, ['employee','manager','admin'], true)) {
            throw new Problem(422, 'Выберите роль.');
        }
        return $role;
    }

    public function create(?array $actor, array $input): string
    {
        $name = Input::text($input['name'] ?? null, 160);
        $email = Input::email(Input::text($input['email'] ?? null, 254));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Problem(422, 'Введите действительный адрес электронной почты.');
        }
        $role = $actor ? $this->role($input['role'] ?? null) : 'admin';
        $password = Auth::temporary();
        $hash = Auth::password($password);
        $this->serialized($actor, [], function () use ($actor, $name, $email, $role, $hash) {
            if (!$actor && $this->db->one("SELECT id FROM users WHERE role='admin' LIMIT 1 FOR UPDATE")) {
                throw new Problem(409, 'Администратор уже существует. Для восстановления используйте admin:reset.');
            }
            $now = $this->clock->now();
            $id = $this->db->insert('INSERT INTO users (name,email,password_hash,role,temporary_until,created_at) VALUES (?,?,?,?,?,?)',
                [$name, $email, $hash, $role, Calendar::sql($now + 86400), Calendar::sql($now)]);
            $this->audit($actor, $id, null, $actor ? 'issue_password' : 'bootstrap_admin', $now, null, null, ['role' => $role, 'email' => $email]);
        });
        return $password;
    }

    public function recover(string $email): string
    {
        $user = $this->db->one('SELECT id FROM users WHERE email=?', [Input::email($email)])
            ?? throw new Problem(404, 'Администратор не найден.');
        return $this->account(null, (int)$user['id'], ['action' => 'reset']);
    }

    public function account(?array $actor, int $id, array $input): ?string
    {
        $action = $input['action'] ?? '';
        if ($actor) {
            $this->ledger->reconcile($id);
        }
        $password = in_array($action, ['reset','rehire','unblock'], true) ? Auth::temporary() : null;
        $hash = $password === null ? null : Auth::password($password);
        $result = $this->serialized($actor, [$id], function (array $people) use ($actor, $id, $action, $input, $hash) {
            $user = $people[$id];
            $now = $this->clock->now();
            $user = $this->ledger->applyDue($user, $now);
            $department = $user['department_id'] === null ? null : (int)$user['department_id'];
            $reason = null;
            $before = ['status' => $user['status'], 'role' => $user['role'], 'department' => $department, 'name' => $user['name']];
            $after = $before;
            $issue = false;

            switch ($action) {
                case 'rename':
                    $after['name'] = Input::text($input['name'] ?? null, 160);
                    break;
                case 'reset':
                    if ($user['status'] !== 'active' || (!$actor && $user['role'] !== 'admin')) {
                        throw new Problem(409, 'Сброс доступен для действующей учётной записи.');
                    }
                    $issue = true;
                    break;
                case 'block':
                case 'emergency':
                case 'archive':
                case 'role':
                case 'unblock':
                    $this->validateAccountState($actor, $user, $action);
                    if ($action === 'role') {
                        $after['role'] = $this->role($input['role'] ?? null);
                        if ($user['role'] === 'employee' && $after['role'] !== 'employee'
                            && $this->db->one('SELECT id FROM department_assignments WHERE user_id=? LIMIT 1 FOR UPDATE', [$id])) {
                            throw new Problem(409, 'У сотрудника есть история назначений.');
                        }
                        if ($after['role'] === $user['role']) {
                            return false;
                        }
                    } elseif ($action === 'unblock') {
                        $after['status'] = 'active';
                        $issue = $user['role'] === 'manager';
                    } else {
                        $reason = Input::text($input['reason'] ?? null, 4000, $action === 'emergency');
                        $after['status'] = $action === 'archive' ? 'archived' : 'blocked';
                        $this->ledger->stopOpen($id, $now, $action);
                        if ($action === 'archive') {
                            $this->ledger->endAssignment($user, $now, 'Архивирование учётной записи');
                            $this->db->query("UPDATE department_transfers SET status='cancelled' WHERE pending_user_id=?", [$id]);
                            $after['department'] = null;
                        }
                    }
                    $this->protectAdministrators($actor, $user, $after);
                    break;
                case 'assign':
                case 'rehire':
                case 'transfer':
                    $target = Input::id($input['department_id'] ?? null);
                    $this->db->all('SELECT id FROM departments WHERE id IN (?,?) ORDER BY id FOR UPDATE', [$department ?? $target, $target]);
                    $this->workingDepartment($target);
                    if ($user['role'] !== 'employee') {
                        throw new Problem(409, 'Назначение в отдел доступно сотруднику.');
                    }
                    if ($action === 'transfer') {
                        if (!$department || $target === $department || $user['status'] !== 'active') {
                            throw new Problem(409, 'Перевод возможен для активного сотрудника в другой отдел.');
                        }
                        $this->workingDepartment($department);
                        [, $boundary] = $this->calendar->monthBounds($this->calendar->month($now));
                        $this->db->query('INSERT INTO department_transfers
                            (user_id,from_department_id,to_department_id,actor_id,effective_at) VALUES (?,?,?,?,?)',
                            [$id, $department, $target, $actor['id'], Calendar::sql($boundary)]);
                        $this->audit($actor, $id, $department, 'transfer_planned', $now, null, $before,
                            ['department' => $target, 'effective_at' => Calendar::sql($boundary)]);
                        return false;
                    }
                    if ($department || $user['status'] !== ($action === 'assign' ? 'active' : 'archived')) {
                        throw new Problem(409, 'Текущее назначение или состояние учётной записи не допускает операцию.');
                    }
                    [$start, $end] = $this->calendar->monthBounds($this->calendar->month($now));
                    if ($this->db->one('SELECT id FROM department_assignments WHERE user_id=? AND department_id<>?
                        AND started_at<? AND (ended_at IS NULL OR (ended_at>? AND ended_at>started_at)) LIMIT 1 FOR UPDATE',
                        [$id, $target, Calendar::sql($end), Calendar::sql($start)])) {
                        throw new Problem(409, 'Месяц закреплён за прежним отделом. Назначение возможно в следующем месяце.');
                    }
                    $this->db->query('INSERT INTO department_assignments (user_id,department_id,started_at) VALUES (?,?,?)',
                        [$id, $target, Calendar::sql($now)]);
                    $after['department'] = $target;
                    $after['status'] = 'active';
                    $issue = $action === 'rehire';
                    break;
                case 'cancel_transfer':
                    if (!$this->db->query("UPDATE department_transfers SET status='cancelled' WHERE pending_user_id=? AND effective_at>?",
                        [$id, Calendar::sql($now)])->rowCount()) {
                        throw new Problem(409, 'Ожидающий перевод не найден.');
                    }
                    $this->audit($actor, $id, $department, 'transfer_cancelled', $now);
                    return false;
                default:
                    throw new Problem(422, 'Неизвестная кадровая операция.');
            }
            $this->db->query('UPDATE users SET name=?,role=?,status=?,department_id=?,auth_version=auth_version+? WHERE id=?',
                [$after['name'], $after['role'], $after['status'], $after['department'],
                 (int)in_array($action, ['reset','block','emergency','archive','role','unblock','rehire'], true), $id]);
            if ($issue) {
                $this->db->query('UPDATE users SET password_hash=?,must_change=1,temporary_until=? WHERE id=?',
                    [$hash, Calendar::sql($now + 86400), $id]);
            }
            $this->audit($actor, $id, $after['department'] ?? $department, $actor ? $action : 'cli_admin_reset',
                $now, $reason, $before, $after);
            return $issue;
        });
        return $result ? $password : null;
    }

    private function validateAccountState(?array $actor, array $user, string $action): void
    {
        $status = $user['status'];
        $assigned = $user['role'] === 'manager' && $this->db->one('SELECT id FROM departments WHERE manager_id=? FOR UPDATE', [$user['id']]);
        $valid = match ($action) {
            'role' => $status === 'active' && !$assigned,
            'block' => $status === 'active' && !$assigned,
            'archive' => $status !== 'archived' && !$assigned,
            'emergency' => $status === 'active' && $assigned,
            'unblock' => $status === 'blocked',
        };
        if (!$valid) {
            throw new Problem(409, 'Операция недоступна. Проверьте статус учётной записи и назначение руководителя.');
        }
    }

    private function protectAdministrators(?array $actor, array $user, array $after): void
    {
        if ($user['role'] !== 'admin' || ($after['role'] === 'admin' && $after['status'] === 'active')) {
            return;
        }
        if (($actor['id'] ?? null) === $user['id'] || !$this->db->one(
            "SELECT id FROM users WHERE id<>? AND role='admin' AND status='active' LIMIT 1", [$user['id']]
        )) {
            throw new Problem(409, 'Нельзя ограничить собственный доступ или оставить систему без действующего администратора.');
        }
    }

    private function workingDepartment(int $id): void
    {
        // The department row is already locked; all manager changes share the administrative guard.
        $department = $this->db->one("SELECT d.id FROM departments d JOIN users u ON u.id=d.manager_id
            WHERE d.id=? AND d.archived=0 AND u.role='manager' AND u.status='active'", [$id]);
        if (!$department) {
            throw new Problem(409, 'Нужен действующий отдел с активным руководителем.');
        }
    }

    public function department(array $actor, ?int $id, array $input): void
    {
        $action = $input['action'] ?? '';
        $newManager = $action === 'manager' && ($input['manager_id'] ?? '') !== '' ? Input::id($input['manager_id']) : null;
        if ($id !== null) {
            $this->ledger->reconcileDepartment($id);
        }
        $existing = $id === null ? null : $this->db->one('SELECT manager_id FROM departments WHERE id=?', [$id]);
        $ids = array_filter([$newManager, isset($existing['manager_id']) ? (int)$existing['manager_id'] : null]);
        $this->serialized($actor, $ids, function (array $people) use ($actor, $id, $action, $input, $newManager, $existing) {
            if ($action === 'create' && $id === null) {
                $name = Input::text($input['name'] ?? null, 160);
                $department = $this->db->insert('INSERT INTO departments (name) VALUES (?)', [$name]);
                $this->audit($actor, null, $department, 'department_create', $this->clock->now(), null, null, ['name' => $name]);
                return;
            }
            $before = $this->db->one('SELECT * FROM departments WHERE id=? FOR UPDATE', [$id]);
            if (!$before) {
                throw new Problem(404, 'Отдел не найден.');
            }
            if ($before['manager_id'] !== $existing['manager_id']) {
                throw new Problem(409, 'Руководитель отдела уже изменился.');
            }
            $after = $before;
            $now = $this->clock->now();
            if ($action === 'rename') {
                $after['name'] = Input::text($input['name'] ?? null, 160);
            } elseif ($action === 'manager') {
                if ($newManager !== null && ($people[$newManager]['status'] !== 'active' || $people[$newManager]['role'] !== 'manager')) {
                    throw new Problem(409, 'Выберите действующего руководителя.');
                }
                if ($newManager === null && $this->departmentHasWork((int)$id, true)) {
                    throw new Problem(409, 'В отделе с сотрудниками или историей требуется руководитель.');
                }
                $after['manager_id'] = $newManager;
            } elseif ($action === 'archive') {
                if ($this->departmentHasWork((int)$id, false)) {
                    throw new Problem(409, 'В отделе есть сотрудники, переводы или незавершённые задачи.');
                }
                if ($this->departmentHasWork((int)$id, true)
                    && (!$before['manager_id'] || $people[$before['manager_id']]['status'] !== 'active')) {
                    throw new Problem(409, 'У отдела с историей должен остаться действующий руководитель.');
                }
                $after['archived'] = 1;
            } else {
                throw new Problem(422, 'Неизвестное действие с отделом.');
            }
            $this->db->query('UPDATE departments SET name=?,manager_id=?,archived=? WHERE id=?',
                [$after['name'], $after['manager_id'], $after['archived'], $id]);
            $this->audit($actor, $newManager, $id, 'department_' . $action, $now, null, $before, $after);
        });
    }

    private function departmentHasWork(int $id, bool $history): bool
    {
        return (bool)($this->db->one('SELECT id FROM users WHERE department_id=? LIMIT 1', [$id])
            || $this->db->one("SELECT id FROM department_transfers WHERE status='pending' AND (from_department_id=? OR to_department_id=?) LIMIT 1", [$id, $id])
            || $this->db->one('SELECT id FROM tasks WHERE department_id=?' . ($history ? '' : " AND status IN ('assigned','working','review')") . ' LIMIT 1', [$id])
            || ($history && $this->db->one('SELECT id FROM timesheets WHERE department_id=? LIMIT 1', [$id])));
    }
}
