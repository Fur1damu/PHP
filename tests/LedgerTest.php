<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Worktime\Auth;
use Worktime\Calendar;
use Worktime\Clock;
use Worktime\Database;
use Worktime\Directory;
use Worktime\Ledger;
use Worktime\Maintenance;
use Worktime\Migrations;
use Worktime\Problem;
use Worktime\Report;

final class LedgerTest extends TestCase
{
    private Database $db;
    private Ledger $ledger;
    private Directory $directory;
    private Calendar $calendar;
    private Clock $clock;
    private array $admin;
    private array $manager;
    private array $secondManager;
    private array $employee;
    private int $department;
    private int $secondDepartment;
    private static ?string $hash = null;

    protected function setUp(): void
    {
        if (!getenv('WORKTIME_CONFIG')) {
            self::markTestSkipped('Укажите WORKTIME_CONFIG для отдельной базы MySQL с суффиксом _test.');
        }
        require_once dirname(__DIR__) . '/bootstrap.php';
        $config = settings();
        $this->calendar = new Calendar($config['timezone']);
        $this->clock = new class implements Clock {
            public int $time;
            public function now(): int { return $this->time; }
        };
        $this->at('2026-01-31T08:00');
        $migration = new Database($config, true);
        $schema = $migration->one('SELECT DATABASE() AS name')['name'];
        if (!str_ends_with($schema, '_test')) {
            self::fail('Интеграционным тестам требуется отдельная база с суффиксом _test.');
        }
        (new Migrations($migration, $this->calendar, $this->clock))->run();
        $this->db = new Database($config);
        $this->ledger = new Ledger($this->db, $this->clock, $this->calendar);
        $this->directory = new Directory($this->db, $this->clock, $this->calendar, $this->ledger);
        $suffix = bin2hex(random_bytes(7));
        $this->admin = $this->person('admin', $suffix);
        $this->manager = $this->person('manager', $suffix . 'a');
        $this->secondManager = $this->person('manager', $suffix . 'b');
        $this->employee = $this->person('employee', $suffix);
        $this->department = $this->db->insert('INSERT INTO departments (name,manager_id) VALUES (?,?)', [$suffix . 'a', $this->manager['id']]);
        $this->secondDepartment = $this->db->insert('INSERT INTO departments (name,manager_id) VALUES (?,?)', [$suffix . 'b', $this->secondManager['id']]);
        $this->directory->account($this->admin, $this->employee['id'], ['action' => 'assign', 'department_id' => $this->department]);
        $this->employee = $this->ledger->user($this->employee['id']);
    }

    private function person(string $role, string $suffix): array
    {
        self::$hash ??= Auth::password('test-password-123');
        $id = $this->db->insert('INSERT INTO users (name,email,role,password_hash,must_change,created_at) VALUES (?,?,?,?,0,?)',
            [$role . $suffix, $role . $suffix . '@example.test', $role, self::$hash, Calendar::sql($this->clock->now())]);
        return $this->ledger->user($id);
    }

    private function at(string $local): void
    {
        $this->clock->time = $this->calendar->local($local);
    }

    private function task(string $title = '=SUM(1,2)'): int
    {
        return $this->ledger->createTask($this->manager, ['user_id' => $this->employee['id'], 'title' => $title]);
    }

    private function startCommand(int $task): array
    {
        return ['action' => 'start', 'task_id' => $task, 'start_request_id' => sprintf('%s-0000-4000-8000-%s',
            bin2hex(random_bytes(4)), bin2hex(random_bytes(6)))];
    }

    private function problem(int $code, callable $operation): void
    {
        try {
            $operation();
        } catch (Problem $error) {
            self::assertSame($code, $error->status, $error->getMessage());
            return;
        }
        self::fail('Ожидался HTTP ' . $code);
    }

    public function testReassignmentAndCancellationRequireCurrentTaskAndEligibleEmployee(): void
    {
        $id = $this->task();
        $other = $this->person('employee', bin2hex(random_bytes(7)));
        $this->directory->account($this->admin, $other['id'], ['action' => 'assign', 'department_id' => $this->department]);
        $version = fn () => (string)$this->ledger->task($id)['version'];
        $change = fn ($input) => $this->ledger->changeTask($this->manager, $id, $input);
        $move = ['action' => 'reassign', 'version' => $version()];
        $cancel = ['action' => 'cancel', 'reason' => 'Дубликат'];
        $this->problem(409, fn () => $change($move + ['user_id' => $this->employee['id']]));
        $change($move + ['user_id' => $other['id']]);
        $this->problem(403, fn () => $this->ledger->taskAccess($this->employee, $this->ledger->task($id)));
        $this->problem(409, fn () => $change($move + ['user_id' => $this->employee['id']]));
        $this->problem(409, fn () => $change($cancel + ['version' => $move['version']]));
        $other = $this->ledger->user($other['id']);
        [, $state] = $this->ledger->timer($other, $this->startCommand($id));
        $this->problem(409, fn () => $change($cancel + ['version' => $version()]));
        $this->problem(409, fn () => $this->ledger->changeTask($other, $id, ['action' => 'submit']));
        $this->clock->time += 10;
        $this->ledger->timer($other, ['action' => 'stop', 'run_id' => $state['run']['id']]);
        $this->problem(409, fn () => $change(['version' => $version(), 'user_id' => $this->employee['id']] + $move));
        $change($cancel + ['version' => $version()]);
        self::assertSame('cancelled', $this->ledger->task($id)['status']);
        $this->problem(409, fn () => $change($cancel + ['version' => $version()]));
    }

    public function testManagerCanEditAssignedTaskWithCurrentVersion(): void
    {
        $id = $this->task('Исходное название');
        $original = $this->ledger->task($id);
        $edit = [
            'action' => 'edit',
            'version' => (string)$original['version'],
            'title' => 'Уточнённая задача',
            'description' => 'Новое описание',
        ];

        $this->problem(403, fn () => $this->ledger->changeTask($this->secondManager, $id, $edit));
        $this->problem(403, fn () => $this->ledger->changeTask($this->employee, $id, $edit));
        $this->ledger->changeTask($this->manager, $id, $edit);

        $saved = $this->ledger->task($id);
        self::assertSame($edit['title'], $saved['title']);
        self::assertSame($edit['description'], $saved['description']);
        self::assertSame('assigned', $saved['status']);
        self::assertSame($original['version'] + 1, $saved['version']);
        self::assertSame($original['user_id'], $saved['user_id']);
        $event = $this->db->one('SELECT actor_id,action FROM task_events WHERE task_id=? ORDER BY id DESC LIMIT 1', [$id]);
        self::assertSame((int)$this->manager['id'], (int)$event['actor_id']);
        self::assertSame('edit', $event['action']);

        $this->problem(409, fn () => $this->ledger->changeTask($this->manager, $id, $edit));
        $this->ledger->timer($this->employee, $this->startCommand($id));
        $edit['version'] = (string)$this->ledger->task($id)['version'];
        $this->problem(409, fn () => $this->ledger->changeTask($this->manager, $id, $edit));
    }

    public static function checkBoundaries(): array
    {
        return [
            ['2026-01-31T10:00:00', true],
            ['2026-01-31T10:04:59', true],
            ['2026-01-31T10:05:00', false],
        ];
    }

    #[DataProvider('checkBoundaries')]
    public function testActivityBoundary(string $answerAt, bool $accepted): void
    {
        $task = $this->task();
        $this->at('2026-01-31T09:00');
        [, $state] = $this->ledger->timer($this->employee, $this->startCommand($task));
        $id = $state['run']['id'];
        $this->at($answerAt);
        $answer = ['action' => 'continue', 'run_id' => $id, 'question' => 1];
        [, $state] = $this->ledger->timer($this->employee, $answer);
        [, $repeated] = $this->ledger->timer($this->employee, $answer);
        self::assertSame($state, $repeated);
        if ($accepted) {
            self::assertSame(2, $state['run']['question']);
            self::assertSame($this->clock->now() + 3600, $state['run']['question_at']);
        } else {
            self::assertNull($state['run']);
            self::assertSame('missed', $state['last_stop']['stop_reason']);
            $sheet = $this->ledger->sheet($this->employee['id'], '2026-01-01', $this->department);
            self::assertSame(3600, $this->ledger->total($sheet['id']));
        }
    }

    public function testStartReplayAndOldStopPreserveCurrentRun(): void
    {
        $first = $this->task('Первый');
        $second = $this->task('Второй');
        $initial = $this->startCommand($first);
        $sameTask = $this->startCommand($first);
        $differentTask = $this->startCommand($second);
        [, $state] = $this->ledger->timer($this->employee, $initial);
        $firstId = $state['run']['id'];
        [, $same] = $this->ledger->timer($this->employee, $sameTask);
        self::assertSame($firstId, $same['start_run_id']);
        self::assertSame(409, $this->ledger->timer($this->employee, $differentTask)[0]);
        $this->at('2026-01-31T08:10');
        $stop = ['action' => 'stop', 'run_id' => $firstId];
        $this->ledger->timer($this->employee, $stop);
        [, $new] = $this->ledger->timer($this->employee, $this->startCommand($second));
        self::assertNotSame($firstId, $new['run']['id']);
        foreach ([$initial, $sameTask, $differentTask, $stop] as $command) {
            [, $replay] = $this->ledger->timer($this->employee, $command);
            self::assertSame($new['run']['id'], $replay['run']['id']);
        }
        self::assertSame(409, $this->ledger->timer($this->employee, array_replace($initial, ['task_id' => $second]))[0]);
    }

    public function testFinishDuringQuestionUsesTimeOfAnswer(): void
    {
        $task = $this->task();
        $this->at('2026-01-31T09:00');
        [, $started] = $this->ledger->timer($this->employee, $this->startCommand($task));
        $this->at('2026-01-31T10:02');
        [, $state] = $this->ledger->timer($this->employee, ['action' => 'finish', 'run_id' => $started['run']['id'], 'question' => 1]);
        self::assertNull($state['run']);
        self::assertSame('finish', $state['last_stop']['stop_reason']);
        $sheet = $this->ledger->sheet($this->employee['id'], '2026-01-01', $this->department);
        self::assertSame(3720, $this->ledger->total($sheet['id']));
    }

    public function testOnlyIntersectingTimerPreventsSheetSubmission(): void
    {
        $task = $this->task();
        $id = $this->employee['id'];
        $month = '2026-01-01';
        $this->at('2026-01-31T23:45');
        [, $started] = $this->ledger->timer($this->employee, $this->startCommand($task));
        $this->at('2026-02-01T00:01');
        $this->problem(409, fn () => $this->ledger->changeSheet($this->employee, $id, $month, ['action' => 'submit']));
        $this->ledger->timer($this->employee, ['action' => 'stop', 'run_id' => $started['run']['id']]);
        $this->ledger->timer($this->employee, $this->startCommand($task));
        $this->ledger->changeSheet($this->employee, $id, $month, ['action' => 'submit']);
        $sheet = $this->ledger->sheet($id, $month, $this->department);
        self::assertSame('review', $sheet['status']);
        self::assertSame(900, $this->ledger->total($sheet['id']));
    }

    public function testOnlyEditableMonthOfSplitRunCanBeCorrected(): void
    {
        $task = $this->task();
        $id = $this->employee['id'];
        $this->at('2026-01-31T23:45');
        [, $started] = $this->ledger->timer($this->employee, $this->startCommand($task));
        $this->at('2026-02-01T00:30');
        $this->ledger->timer($this->employee, ['action' => 'stop', 'run_id' => $started['run']['id']]);
        $january = '2026-01-01';
        $february = '2026-02-01';
        $this->ledger->changeSheet($this->employee, $id, $january, ['action' => 'submit']);
        $closed = $this->ledger->sheet($id, $january, $this->department);
        $this->ledger->changeSheet($this->manager, $id, $january,
            ['action' => 'approve', 'submission_id' => (string)$closed['submission_id'], 'seconds' => '900']);
        $open = $this->ledger->sheet($id, $february, $this->department);
        $original = $this->db->one('SELECT * FROM time_entries WHERE timesheet_id=?', [$open['id']]);
        $edit = ['action' => 'edit', 'entry_id' => $original['id'], 'reason' => 'Исправление', 'end' => '2026-02-01T00:20'];
        $this->problem(409, fn () => $this->ledger->changeEntry($this->employee, $id, $february, $edit + ['start' => '2026-01-31T23:30']));
        self::assertSame(1800, $this->ledger->total($open['id']));
        $this->ledger->changeEntry($this->employee, $id, $february, $edit + ['start' => '2026-02-01T00:00']);
        self::assertSame(1200, $this->ledger->total($open['id']));
        self::assertSame(900, $this->ledger->total($closed['id']));
        $replacement = $this->db->one('SELECT * FROM time_entries WHERE replaces_entry_id=?', [$original['id']]);
        self::assertSame($original['timer_run_id'], $replacement['timer_run_id']);
    }

    public function testMissedQuestionSplitsMonthAndReportReconciles(): void
    {
        $task = $this->task();
        $this->at('2026-01-31T23:30');
        $this->ledger->timer($this->employee, $this->startCommand($task));
        $this->at('2026-02-01T00:35');
        $report = new Report($this->db, $this->ledger, $this->calendar, $this->clock);
        $query = ['start' => '2026-01-31T23:45', 'end' => '2026-02-01T00:45', 'user_id' => $this->employee['id']];
        $data = $report->read($this->manager, $query);
        self::assertSame([900, 1800], array_map('intval', array_column($data['rows'], 'seconds')));
        self::assertSame(2700, $data['seconds']);
        self::assertSame([], $data['runs']);
        self::assertSame('missed', $this->ledger->timerState($this->employee['id'])['last_stop']['stop_reason']);
        self::assertSame(1800, $this->ledger->total($this->ledger->sheet($this->employee['id'], '2026-01-01', $this->department)['id']));
        $this->problem(403, fn () => $report->read($this->secondManager, $query));

        ob_start();
        try {
            $report->export($data);
            $xlsx = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $file = tempnam(sys_get_temp_dir(), 'worktime-xlsx');
        try {
            file_put_contents($file, $xlsx);
            $book = IOFactory::createReader('Xlsx')->load($file);
            $sheet = $book->getSheet(0);
            self::assertSame(DataType::TYPE_STRING, $sheet->getCell('C2')->getDataType());
            self::assertSame('=SUM(1,2)', $sheet->getCell('C2')->getValue());
            self::assertSame(2700, (int)round($sheet->getCell('E4')->getValue() * 86400));
            self::assertSame('[h]:mm:ss', $sheet->getStyle('E4')->getNumberFormat()->getFormatCode());
            $book->disconnectWorksheets();
        } finally {
            unlink($file);
        }
    }

    public function testManualTaskAcceptanceAndSheetVersions(): void
    {
        $id = $this->employee['id'];
        $task = $this->task('Ручной ввод');
        $month = '2026-01-01';
        $this->problem(409, fn () => $this->ledger->changeTask($this->employee, $task, ['action' => 'submit']));
        $this->at('2026-02-01T12:00');
        $this->ledger->changeEntry($this->employee, $id, $month, [
            'action' => 'add', 'reason' => 'Работа без таймера', 'task_id' => $task,
            'start' => '2026-01-31T09:00', 'end' => '2026-01-31T10:00',
        ]);
        $this->ledger->changeTask($this->employee, $task, ['action' => 'submit']);
        $review = $this->ledger->task($task);
        $decision = ['action' => 'accept', 'submission_id' => (string)$review['submission_id'], 'version' => (string)$review['version']];
        $this->problem(403, fn () => $this->ledger->changeTask($this->secondManager, $task, $decision));
        $this->ledger->changeTask($this->manager, $task, $decision);
        $this->problem(409, fn () => $this->ledger->changeTask($this->manager, $task, $decision));
        self::assertNull($this->ledger->timerState($id)['last_stop']);

        $this->ledger->changeSheet($this->employee, $id, $month, ['action' => 'submit']);
        $sheet = $this->ledger->sheet($id, $month, $this->department);
        $approve = ['action' => 'approve', 'submission_id' => (string)$sheet['submission_id'], 'seconds' => '3600'];
        $this->ledger->changeSheet($this->manager, $id, $month, $approve);
        $sheet = $this->ledger->sheet($id, $month, $this->department);
        self::assertSame(3600, $sheet['approved_seconds']);
        $this->ledger->changeSheet($this->manager, $id, $month, array_replace($approve, [
            'action' => 'return', 'approval_id' => (string)$sheet['approval_id'], 'reason' => 'Уточнить интервал',
        ]));
        self::assertNull($this->ledger->sheet($id, $month, $this->department)['approved_seconds']);
        $this->ledger->changeSheet($this->employee, $id, $month, ['action' => 'submit']);
        $this->problem(409, fn () => $this->ledger->changeSheet($this->manager, $id, $month, $approve));
    }

    public function testTransferWhileBlockedAndHistoricalPermissions(): void
    {
        $task = $this->task('Отмена при переводе');
        $this->directory->account($this->admin, $this->employee['id'], ['action' => 'transfer', 'department_id' => $this->secondDepartment]);
        $this->at('2026-01-31T23:30');
        $this->ledger->timer($this->employee, $this->startCommand($task));
        $this->at('2026-01-31T23:55');
        $this->directory->account($this->admin, $this->employee['id'], ['action' => 'block']);
        $this->at('2026-02-01T12:00');
        $this->ledger->reconcileDepartment($this->secondDepartment);
        $user = $this->ledger->user($this->employee['id']);
        self::assertSame('blocked', $user['status']);
        self::assertSame($this->secondDepartment, $user['department_id']);
        self::assertSame('cancelled', $this->ledger->task($task)['status']);
        self::assertSame($this->department, $this->ledger->departmentForMonth($user['id'], '2026-01-01'));
        self::assertSame($this->secondDepartment, $this->ledger->departmentForMonth($user['id'], '2026-02-01'));
        $this->problem(403, fn () => $this->ledger->changeSheet($this->secondManager, $user['id'], '2026-01-01', ['action' => 'submit']));
        $this->ledger->changeSheet($this->manager, $user['id'], '2026-01-01', ['action' => 'submit']);
        self::assertSame('review', $this->ledger->sheet($user['id'], '2026-01-01', $this->department)['status']);
        $maintenance = new Maintenance($this->db, $this->ledger, $this->calendar, $this->clock);
        // Other tests may have advanced past this fixture's simulated February clock.
        $this->at('2026-12-01T12:00');
        self::assertSame([], $maintenance->diagnose());
    }

    public function testAuthenticationThrottleAndRevocation(): void
    {
        $user = $this->person('employee', bin2hex(random_bytes(6)));
        $auth = new Auth($this->db, $this->clock);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->problem(401, fn () => $auth->login($user['email'], 'wrong pass', '127.0.0.1'));
        }
        $this->problem(401, fn () => $auth->login($user['email'], 'test-password-123', '127.0.0.1'));
        $loggedIn = $auth->login(' ' . strtoupper($user['email']) . ' ', 'test-password-123', '127.0.0.2');
        $temporary = $this->directory->account($this->admin, $user['id'], ['action' => 'reset']);
        $fresh = $this->ledger->user($user['id']);
        $this->problem(401, fn () => $this->ledger->requireCurrent($loggedIn, $fresh));
        self::assertSame(1, $auth->login($user['email'], $temporary, '127.0.0.2')['must_change']);
        $this->at('2026-02-01T08:00');
        $this->problem(401, fn () => $auth->login($user['email'], $temporary, '127.0.0.2'));
    }

    private function startWorker(int $task, string $barrier): array
    {
        $command = $this->startCommand($task);
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/worker.php', (string)$this->employee['id'], (string)$task,
             $command['start_request_id'], (string)$this->clock->now(), $barrier],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        stream_set_timeout($pipes[1], 15);
        self::assertSame("ready\n", str_replace("\r", '', (string)fgets($pipes[1])), 'Дочерний процесс не запустился.');
        return [$process, $pipes];
    }

    private function workerResult(array $worker): array
    {
        [$process, [$stdout, $stderr]] = [$worker[0], array_values($worker[1])];
        $result = stream_get_contents($stdout);
        $error = stream_get_contents($stderr);
        fclose($stdout);
        fclose($stderr);
        self::assertSame(0, proc_close($process), $error);
        return json_decode($result, true, 32, JSON_THROW_ON_ERROR);
    }

    public function testConcurrentStartsShareOneRunAndOneSheet(): void
    {
        $task = $this->task();
        $barrier = 'worktime:test:' . bin2hex(random_bytes(8));
        self::assertSame(1, $this->db->one('SELECT GET_LOCK(?,5) AS acquired', [$barrier])['acquired']);
        try {
            $first = $this->startWorker($task, $barrier);
            $second = $this->startWorker($task, $barrier);
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(?)', [$barrier]);
        }
        [$firstCode, $firstState] = $this->workerResult($first);
        [$secondCode, $secondState] = $this->workerResult($second);
        self::assertSame(200, $firstCode);
        self::assertSame(200, $secondCode);
        self::assertSame($firstState['start_run_id'], $secondState['start_run_id']);
        foreach (['timer_runs','timesheets'] as $table) {
            self::assertSame(1, $this->db->one("SELECT COUNT(*) AS n FROM $table WHERE user_id=?", [$this->employee['id']])['n']);
        }
    }

    public function testHeldEmployeeLockReturnsTemporaryFailure(): void
    {
        $task = $this->task();
        $this->db->pdo->beginTransaction();
        try {
            $this->ledger->user($this->employee['id'], true);
            $started = hrtime(true);
            $worker = $this->startWorker($task, '-');
            self::assertSame([503], $this->workerResult($worker));
            self::assertLessThan(5_000_000_000, hrtime(true) - $started);
        } finally {
            $this->db->pdo->rollBack();
        }
        self::assertSame(200, $this->ledger->timer($this->employee, $this->startCommand($task))[0]);
    }
}
