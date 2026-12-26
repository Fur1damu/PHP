<?php
declare(strict_types=1);

use Worktime\Clock;
use Worktime\Ledger;
use Worktime\Problem;

require dirname(__DIR__) . '/bootstrap.php';

try {
    [, $id, $task, $request, $time, $barrier] = $argv;
    [$db, , $calendar, $config] = application();
    $clock = new class((int)$time) implements Clock {
        public function __construct(private int $time) {}
        public function now(): int { return $this->time; }
    };
    $ledger = new Ledger($db, $clock, $calendar);
    $user = $ledger->user((int)$id);
    echo "ready\n";
    flush();
    if ($barrier !== '-') {
        if ((int)$db->one('SELECT GET_LOCK(?,10) AS acquired', [$barrier])['acquired'] !== 1) {
            throw new RuntimeException('Barrier timed out');
        }
        $db->query('SELECT RELEASE_LOCK(?)', [$barrier]);
    }
    try {
        $result = $ledger->timer($user, ['action' => 'start', 'task_id' => (int)$task, 'start_request_id' => $request]);
    } catch (Problem $problem) {
        $result = [$problem->status];
    }
    echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $error) {
    fwrite(STDERR, (string)$error);
    exit(1);
}
