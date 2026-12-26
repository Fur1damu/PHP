<?php
declare(strict_types=1);

namespace Worktime;

final class Http
{
    // Each entry declares access, CSRF, format, and handler in that order.
    public const ROUTES = [
        'GET' => [
            '/' => [['employee','manager','admin'], false, 'html', 'home'],
            '/login' => ['public', false, 'html', 'loginPage'],
            '/profile' => [['employee','manager','admin'], false, 'html', 'profile'],
            '/tasks' => [['employee','manager'], false, 'html', 'tasks'],
            '/task' => [['employee','manager'], false, 'html', 'task'],
            '/timer' => [['employee'], false, 'json', 'timerRead'],
            '/history' => [['employee'], false, 'html', 'history'],
            '/sheets' => [['employee','manager'], false, 'html', 'sheets'],
            '/sheet' => [['employee','manager'], false, 'html', 'sheet'],
            '/report' => [['manager'], false, 'html', 'report'],
            '/report.xlsx' => [['manager'], false, 'xlsx', 'export'],
            '/admin' => [['admin'], false, 'html', 'admin'],
            '/admin/account' => [['admin'], false, 'html', 'account'],
            '/admin/department' => [['admin'], false, 'html', 'department'],
        ],
        'POST' => [
            '/login' => ['public', true, 'html', 'login'],
            '/logout' => [['employee','manager','admin'], true, 'html', 'logout'],
            '/profile' => [['employee','manager','admin'], true, 'html', 'password'],
            '/tasks' => [['manager'], true, 'html', 'createTask'],
            '/task' => [['employee','manager'], true, 'html', 'changeTask'],
            '/timer' => [['employee'], true, 'json', 'timerWrite'],
            '/sheet' => [['employee','manager'], true, 'html', 'changeSheet'],
            '/entry' => [['employee','manager'], true, 'html', 'changeEntry'],
            '/admin/account' => [['admin'], true, 'html', 'changeAccount'],
            '/admin/department' => [['admin'], true, 'html', 'changeDepartment'],
        ],
    ];
    private const PROFILE_ROUTES = ['/profile', '/logout'];
    private Ledger $ledger;
    private Directory $directory;
    private Auth $auth;
    private Report $reports;
    private ?array $actor = null;
    private string $csrf;
    private array $input = [];
    private ?string $notice = null;
    private ?string $temporary = null;

    public function __construct(private Database $db, private Clock $clock, private Calendar $calendar, private array $config)
    {
        $this->ledger = new Ledger($db, $clock, $calendar, $config['check_interval'], $config['check_window']);
        $this->directory = new Directory($db, $clock, $calendar, $this->ledger);
        $this->auth = new Auth($db, $clock);
        $this->reports = new Report($db, $this->ledger, $calendar, $clock);
    }

    public function dispatch(): void
    {
        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        $method = $_SERVER['REQUEST_METHOD'];
        $route = self::ROUTES[$method][$path] ?? null;
        if (!$route) {
            $methods = array_keys(array_filter(self::ROUTES, static fn ($routes) => isset($routes[$path])));
            if ($methods) {
                header('Allow: ' . implode(', ', $methods));
            }
            throw new Problem($methods ? 405 : 404, $methods ? 'Метод запроса недоступен.' : 'Страница не найдена.');
        }
        [$access, $csrf, $format, $handler] = $route;
        $this->startSession();
        $now = $this->clock->now();
        $session = $_SESSION['user'] ?? null;
        if ($session && $now - $session['last'] < 5400 && $now - $session['login'] < 43200) {
            $user = $this->db->one('SELECT * FROM users WHERE id=?', [$session['id']]);
            if ($user && $user['status'] === 'active' && $user['auth_version'] === $session['version']
                && (!$user['must_change'] || ($user['temporary_until'] ?? '') > Calendar::sql($now))) {
                $this->actor = $user;
                if (!($method === 'GET' && $path === '/timer')) {
                    $_SESSION['user']['last'] = $now;
                }
            }
        }
        if (!$this->actor && $session) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        $this->csrf = $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
        if ($method === 'GET' && $format === 'html' && ($this->actor || $path === '/login')) {
            [$this->notice, $this->temporary] = [$_SESSION['notice'] ?? null, $_SESSION['temporary'] ?? null];
            unset($_SESSION['notice'], $_SESSION['temporary']);
        }
        session_write_close();
        if ($access !== 'public') {
            if (!$this->actor) {
                if ($format === 'json') {
                    throw new Problem(401, 'Сессия закончилась. Войдите снова.');
                }
                $this->redirect('/login');
                return;
            }
            if (!in_array($this->actor['role'], $access, true)) {
                throw new Problem(403, 'У вашей роли нет доступа к этой странице.');
            }
            if ($this->actor['must_change'] && !in_array($path, self::PROFILE_ROUTES, true)) {
                $this->restricted($format);
                return;
            }
            if ($this->actor['role'] === 'employee' && !$this->actor['department_id'] && !in_array($path, self::PROFILE_ROUTES, true)) {
                $this->restricted($format);
                return;
            }
        }
        if ($csrf) {
            if ($format === 'json') {
                try {
                    $raw = file_get_contents('php://input', false, null, 0, 8193);
                    $this->input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    throw new Problem(422, 'Некорректный JSON.');
                }
                if (!is_array($this->input) || strlen($raw) > 8192) {
                    throw new Problem(422, 'Некорректная команда таймера.');
                }
                $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
            } else {
                $this->input = $_POST;
                $token = $_POST['csrf'] ?? '';
            }
            if (!is_string($token) || !hash_equals($this->csrf, $token)) {
                throw new Problem(403, 'Защитный токен устарел. Обновите страницу.');
            }
        }
        $this->$handler();
    }

    private function startSession(): void
    {
        $path = $this->config['session_path'];
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
            throw new \RuntimeException('Не удалось создать хранилище сессий.');
        }
        session_name('WORKTIME');
        session_save_path($path);
        if (!session_start([
            'use_strict_mode' => 1, 'use_only_cookies' => 1, 'gc_maxlifetime' => 43200,
            'cookie_secure' => $this->config['secure'], 'cookie_httponly' => true, 'cookie_samesite' => 'Lax',
            'cookie_path' => '/', 'cache_limiter' => '',
        ])) {
            throw new \RuntimeException('Не удалось открыть сессию.');
        }
    }

    private function restricted(string $format): void
    {
        if ($format === 'json') {
            throw new Problem(403, 'Откройте профиль и проверьте доступ к рабочему разделу.');
        }
        $this->redirect('/profile');
    }

    private function redirect(string $url): void
    {
        header('Location: ' . $url, true, 303);
    }

    private function updated(string $url, ?string $temporary = null): void
    {
        $this->startSession();
        if (($_SESSION['user']['id'] ?? null) === $this->actor['id']
            && ($_SESSION['user']['version'] ?? null) === $this->actor['auth_version']) {
            $_SESSION['notice'] = 'Изменения сохранены.';
            if ($temporary !== null) {
                $_SESSION['temporary'] = $temporary;
            }
        }
        session_write_close();
        $this->redirect($url);
    }

    private function establish(array $user, int $version, ?int $login = null): void
    {
        $this->startSession();
        session_regenerate_id(true);
        $now = $this->clock->now();
        $_SESSION = [
            'user' => ['id' => $user['id'], 'version' => $version, 'login' => $login ?? $now, 'last' => $now],
            'csrf' => bin2hex(random_bytes(32)),
        ];
        session_write_close();
    }

    private function view(string $page, string $title, array $data = []): void
    {
        $actor = $this->actor;
        $csrf = $this->csrf;
        $calendar = $this->calendar;
        $notice = $this->notice;
        $temporary = $this->temporary;
        $now = $this->clock->now();
        extract($data, EXTR_SKIP);
        require dirname(__DIR__) . '/views/layout.php';
    }

    private function home(): void
    {
        if ($this->actor['role'] === 'admin') {
            $this->redirect('/admin');
            return;
        }
        $this->redirect('/tasks');
    }

    private function loginPage(): void
    {
        if ($this->actor) {
            $this->redirect('/');
            return;
        }
        $this->view('login', 'Вход');
    }

    private function login(): void
    {
        try {
            $user = $this->auth->login((string)($this->input['email'] ?? ''), (string)($this->input['password'] ?? ''),
                Auth::ip($_SERVER, $this->config['trusted_proxies']));
        } catch (Problem $error) {
            if ($error->status !== 401) {
                throw $error;
            }
            http_response_code(401);
            $this->view('login', 'Вход', ['failure' => $error->getMessage()]);
            return;
        }
        $this->establish($user, (int)$user['auth_version']);
        $this->redirect($user['must_change'] ? '/profile' : '/');
    }

    private function logout(): void
    {
        $this->startSession();
        $_SESSION = [];
        session_destroy();
        setcookie(session_name(), '', [
            'expires' => 1, 'path' => '/', 'secure' => $this->config['secure'], 'httponly' => true, 'samesite' => 'Lax',
        ]);
        $this->redirect('/login');
    }

    private function profile(): void
    {
        if ($this->actor['must_change']) {
            $this->view('profile', 'Смена пароля');
            return;
        }
        $this->ledger->reconcile((int)$this->actor['id']);
        $this->actor = $this->ledger->user((int)$this->actor['id']);
        $department = $this->db->one('SELECT name FROM departments WHERE id=? OR manager_id=?', [$this->actor['department_id'], $this->actor['id']]);
        $transfer = $this->db->one('SELECT p.effective_at,d.name FROM department_transfers p JOIN departments d
            ON d.id=p.to_department_id WHERE p.pending_user_id=?', [$this->actor['id']]);
        $this->view('profile', 'Профиль', compact('department','transfer'));
    }

    private function password(): void
    {
        $version = $this->auth->change($this->actor, (string)($this->input['current'] ?? ''), (string)($this->input['password'] ?? ''));
        $this->establish($this->actor, $version, (int)($_SESSION['user']['login'] ?? $this->clock->now()));
        $this->actor['auth_version'] = $version;
        $this->updated('/profile');
    }

    private function managerDepartment(): ?array
    {
        $department = $this->db->one('SELECT * FROM departments WHERE manager_id=?', [$this->actor['id']]);
        if ($department) {
            $this->ledger->manager($this->actor, (int)$department['id']);
            $this->ledger->reconcileDepartment((int)$department['id']);
        }
        return $department;
    }

    private function tasks(): void
    {
        $department = $this->actor['role'] === 'manager' ? $this->managerDepartment() : null;
        $people = [];
        $tasks = [];
        $transfers = [];
        if ($department) {
            $tasks = $this->db->all('SELECT t.*,u.name FROM tasks t JOIN users u ON u.id=t.user_id JOIN departments d ON d.id=t.department_id
                WHERE t.department_id=? AND d.manager_id=? ORDER BY t.id DESC', [$department['id'], $this->actor['id']]);
            $people = $this->db->all("SELECT id,name FROM users WHERE department_id=? AND role='employee' AND status='active' ORDER BY name", [$department['id']]);
            $transfers = $this->db->all('SELECT u.name,d.name AS destination,p.effective_at FROM department_transfers p
                JOIN users u ON u.id=p.user_id JOIN departments d ON d.id=p.to_department_id
                WHERE p.from_department_id=? AND p.status=\'pending\' ORDER BY u.name', [$department['id']]);
        } elseif ($this->actor['role'] === 'employee') {
            $this->ledger->reconcile((int)$this->actor['id']);
            $tasks = $this->db->all('SELECT * FROM tasks WHERE user_id=? ORDER BY id DESC', [$this->actor['id']]);
        }
        $this->view('tasks', 'Задачи', compact('tasks','department','people','transfers'));
    }

    private function task(): void
    {
        $id = Input::id($_GET['id'] ?? null);
        $task = $this->ledger->task($id);
        $this->ledger->taskAccess($this->actor, $task);
        $this->ledger->reconcile((int)$task['user_id']);
        $task = $this->ledger->task($id);
        $this->ledger->taskAccess($this->actor, $task);
        $events = $this->db->all('SELECT e.*,a.name AS author,u.name FROM task_events e LEFT JOIN users a ON a.id=e.actor_id
            JOIN users u ON u.id=e.user_id WHERE task_id=? ORDER BY e.occurred_at DESC,e.id DESC', [$id]);
        $manager = $this->actor['role'] === 'manager';
        $running = $hasTime = $manual = false;
        $people = [];
        if (in_array($task['status'], ['assigned', 'working'], true)) {
            if ($manager) {
                $running = (bool)$this->db->one('SELECT id FROM timer_runs WHERE open_user_id=? AND task_id=?', [$task['user_id'], $id]);
                $hasTime = (bool)$this->db->one('SELECT id FROM time_entries WHERE task_id=? LIMIT 1', [$id]);
                if (!$running && !$hasTime) {
                    $people = $this->db->all("SELECT id,name FROM users WHERE department_id=? AND role='employee'
                        AND status='active' AND id<>? ORDER BY name", [$task['department_id'], $task['user_id']]);
                }
            } elseif ($task['status'] === 'assigned') {
                $manual = $this->ledger->hasManualTime($id, (int)$task['user_id']);
            }
        }
        $this->view('task', $task['title'], compact('task','events','people','running','hasTime','manual'));
    }

    private function createTask(): void
    {
        $id = $this->ledger->createTask($this->actor, $this->input);
        $this->updated('/task?id=' . $id);
    }

    private function changeTask(): void
    {
        $id = Input::id($this->input['id'] ?? null);
        $this->ledger->changeTask($this->actor, $id, $this->input);
        $this->updated('/task?id=' . $id);
    }

    private function json(array $state, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function timerRead(): void
    {
        $id = (int)$this->actor['id'];
        $this->ledger->reconcile($id);
        $this->json($this->ledger->timerState($id));
    }

    private function timerWrite(): void
    {
        [$code, $state] = $this->ledger->timer($this->actor, $this->input);
        $this->json($state, $code);
    }

    private function history(): void
    {
        $this->ledger->reconcile((int)$this->actor['id']);
        $rows = $this->db->all('SELECT e.*,t.title,s.month,r.stop_reason,
            TIMESTAMPDIFF(SECOND,e.started_at,e.ended_at) AS seconds FROM time_entries e JOIN tasks t ON e.task_id=t.id
            JOIN timesheets s ON e.timesheet_id=s.id LEFT JOIN timer_runs r ON e.timer_run_id=r.id
            WHERE e.user_id=? AND e.removed=0 ORDER BY e.started_at DESC,e.id DESC', [$this->actor['id']]);
        $totals = [];
        foreach ($rows as $row) {
            $totals[$row['month']] = ($totals[$row['month']] ?? 0) + (int)$row['seconds'];
        }
        $runs = $this->db->all('SELECT r.*,t.title FROM timer_runs r JOIN tasks t ON r.task_id=t.id
            WHERE r.user_id=? AND r.ended_at IS NOT NULL ORDER BY r.id DESC LIMIT 50', [$this->actor['id']]);
        $this->view('history', 'История времени', compact('rows','totals','runs'));
    }

    private function sheets(): void
    {
        $department = $this->actor['role'] === 'manager' ? $this->managerDepartment() : null;
        $rows = [];
        if ($department || $this->actor['role'] === 'employee') {
            if (!$department) {
                $this->ledger->reconcile((int)$this->actor['id']);
            }
            $column = $department ? 'a.department_id' : 'a.user_id';
            $key = $department['id'] ?? $this->actor['id'];
            $assignments = $this->db->all("SELECT a.*,u.name,d.name AS department FROM department_assignments a
                JOIN users u ON a.user_id=u.id JOIN departments d ON d.id=a.department_id WHERE $column=? ORDER BY a.started_at DESC", [$key]);
            $stored = $this->db->all('SELECT * FROM timesheets WHERE ' . ($department ? 'department_id' : 'user_id') . '=?', [$key]);
            $statuses = [];
            foreach ($stored as $sheet) {
                $statuses[$sheet['user_id'] . '/' . $sheet['month']] = $sheet['status'];
            }
            $now = $this->clock->now();
            foreach ($assignments as $assignment) {
                $end = $assignment['ended_at'] === null ? $now + 1 : Calendar::unix($assignment['ended_at']);
                foreach ($this->calendar->split(Calendar::unix($assignment['started_at']), $end) as $month => $_) {
                    $key = $assignment['user_id'] . '/' . $month;
                    $rows[$key] = $assignment + ['month' => $month, 'status' => $statuses[$key] ?? 'draft'];
                }
            }
            usort($rows, static fn ($a, $b) => strcmp($b['month'], $a['month']) ?: strcmp($a['name'], $b['name']));
        }
        $this->view('sheets', 'Месячные табели', compact('rows'));
    }

    private function sheetKey(array $data): array
    {
        $id = Input::id($data['user_id'] ?? $this->actor['id']);
        $month = Input::text($data['month'] ?? substr($this->calendar->month($this->clock->now()), 0, 7), 7) . '-01';
        $this->calendar->monthBounds($month);
        return [$id, $month];
    }

    private function sheet(): void
    {
        [$id, $month] = $this->sheetKey($_GET);
        $this->ledger->scopeSheetUser($this->actor, $id);
        $this->ledger->reconcile($id);
        $user = $this->ledger->user($id);
        $department = $this->ledger->departmentForMonth($id, $month);
        $this->ledger->sheetAccess($this->actor, $user, $department);
        $sheet = $this->ledger->sheet($id, $month, $department);
        $name = $this->db->one('SELECT name FROM departments WHERE id=?', [$department])['name'];
        $entries = $events = $changes = [];
        if ($sheet) {
            $entries = $this->db->all('SELECT e.*,t.title,r.stop_reason,TIMESTAMPDIFF(SECOND,e.started_at,e.ended_at) AS seconds
                FROM time_entries e JOIN tasks t ON e.task_id=t.id LEFT JOIN timer_runs r ON e.timer_run_id=r.id
                WHERE e.timesheet_id=? AND e.removed=0 ORDER BY e.started_at,e.id', [$sheet['id']]);
            $events = $this->db->all('SELECT e.*,u.name FROM timesheet_events e JOIN users u ON e.actor_id=u.id
                WHERE timesheet_id=? ORDER BY e.id DESC', [$sheet['id']]);
            $changes = $this->db->all("SELECT c.*,u.name FROM time_entry_changes c JOIN users u ON u.id=c.actor_id
                LEFT JOIN time_entries original ON original.id=c.original_id WHERE c.user_id=?
                AND (original.timesheet_id=? OR JSON_CONTAINS(c.after_value, JSON_OBJECT('timesheet_id',CAST(? AS UNSIGNED)))) ORDER BY c.id DESC",
                [$id, $sheet['id'], $sheet['id']]);
        }
        // Each correction may span several months; show only the pieces of the current sheet.
        foreach ($changes as &$change) {
            $old = json_decode($change['before_value'] ?? 'null', true);
            $change['before'] = $old && (int)$old['timesheet_id'] === (int)$sheet['id'] ? $old : null;
            $change['after'] = array_filter(json_decode($change['after_value'], true),
                static fn ($part) => (int)$part['timesheet_id'] === (int)$sheet['id']);
        }
        unset($change);
        $seconds = (int)array_sum(array_column($entries,'seconds'));
        $canEdit = ($this->actor['role'] === 'employee' || $user['status'] !== 'active')
            && in_array($sheet['status'] ?? 'draft', ['draft','returned'], true);
        $tasks = $canEdit ? $this->db->all('SELECT DISTINCT t.id,t.title FROM tasks t JOIN task_events e ON e.task_id=t.id
            WHERE t.department_id=? AND e.user_id=? ORDER BY t.title', [$department, $id]) : [];
        [, $end] = $this->calendar->monthBounds($month);
        $this->view('sheet', 'Табель за ' . substr($month, 0, 7), compact(
            'user','month','name','sheet','entries','events','changes','seconds','canEdit','tasks','end'
        ));
    }

    private function changeSheet(): void
    {
        [$id, $month] = $this->sheetKey($this->input);
        $this->ledger->changeSheet($this->actor, $id, $month, $this->input);
        $this->updated('/sheet?user_id=' . $id . '&month=' . substr($month, 0, 7));
    }

    private function changeEntry(): void
    {
        [$id, $month] = $this->sheetKey($this->input);
        $this->ledger->changeEntry($this->actor, $id, $month, $this->input);
        $this->updated('/sheet?user_id=' . $id . '&month=' . substr($month, 0, 7));
    }

    private function report(): void
    {
        $this->view('report', 'Отчёт отдела', $this->reports->read($this->actor, $_GET));
    }

    private function export(): void
    {
        $this->reports->export($this->reports->read($this->actor, $_GET));
    }

    private function admin(): void
    {
        $departments = $this->db->all('SELECT d.*,u.name AS manager,u.status AS manager_status FROM departments d
            LEFT JOIN users u ON u.id=d.manager_id ORDER BY d.archived,d.name');
        foreach ($departments as $department) {
            $this->ledger->reconcileDepartment((int)$department['id']);
        }
        $people = $this->db->all('SELECT u.id,u.name,u.email,u.role,u.status,d.name AS department FROM users u
            LEFT JOIN departments d ON d.id=u.department_id OR d.manager_id=u.id ORDER BY u.name,u.id');
        $events = $this->db->all('SELECT e.action,e.occurred_at,e.reason,e.before_value,e.after_value,u.name AS subject,
            a.name AS author,d.name AS department FROM admin_events e LEFT JOIN users u ON u.id=e.user_id
            LEFT JOIN users a ON a.id=e.actor_id LEFT JOIN departments d ON d.id=e.department_id ORDER BY e.id DESC LIMIT 100');
        $this->view('admin', 'Управление', compact('departments','people','events'));
    }

    private function account(): void
    {
        $id = Input::id($_GET['id'] ?? null);
        $this->ledger->reconcile($id);
        $user = $this->ledger->user($id);
        $departments = $this->db->all("SELECT d.id,d.name FROM departments d JOIN users u ON u.id=d.manager_id
            WHERE d.archived=0 AND u.status='active' ORDER BY d.name");
        $manager = $this->db->one('SELECT id,name FROM departments WHERE manager_id=?', [$id]);
        $transfer = $this->db->one('SELECT p.*,d.name FROM department_transfers p JOIN departments d ON d.id=p.to_department_id
            WHERE p.pending_user_id=?', [$id]);
        $assignments = $this->db->all('SELECT a.*,d.name FROM department_assignments a JOIN departments d ON d.id=a.department_id
            WHERE a.user_id=? ORDER BY a.started_at DESC,a.id DESC', [$id]);
        $this->view('account', $user['name'], compact('user','departments','manager','transfer','assignments'));
    }

    private function changeAccount(): void
    {
        if (($this->input['action'] ?? '') === 'create') {
            $this->updated('/admin', $this->directory->create($this->actor, $this->input));
            return;
        }
        $id = Input::id($this->input['id'] ?? null);
        $temporary = $this->directory->account($this->actor, $id, $this->input);
        if ($id === (int)$this->actor['id'] && $temporary !== null) {
            $this->startSession();
            session_regenerate_id(true);
            $_SESSION = ['temporary' => $temporary];
            session_write_close();
            $this->redirect('/login');
            return;
        }
        $this->updated('/admin/account?id=' . $id, $temporary);
    }

    private function department(): void
    {
        $id = Input::id($_GET['id'] ?? null);
        $this->ledger->reconcileDepartment($id);
        $department = $this->db->one('SELECT * FROM departments WHERE id=?', [$id])
            ?? throw new Problem(404, 'Отдел не найден.');
        $managers = $this->db->all("SELECT u.id,u.name FROM users u LEFT JOIN departments d ON d.manager_id=u.id
            WHERE u.role='manager' AND u.status='active' AND (d.id IS NULL OR d.id=?) ORDER BY u.name", [$id]);
        $people = $this->db->all('SELECT u.id,u.name,u.status FROM users u WHERE department_id=? ORDER BY name', [$id]);
        $this->view('department', $department['name'], compact('department','managers','people'));
    }

    private function changeDepartment(): void
    {
        $id = isset($this->input['id']) ? Input::id($this->input['id']) : null;
        $this->directory->department($this->actor, $id, $this->input);
        $this->updated($id ? '/admin/department?id=' . $id : '/admin');
    }
}
