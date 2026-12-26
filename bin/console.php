<?php
declare(strict_types=1);

use Worktime\Calendar;
use Worktime\Directory;
use Worktime\Ledger;
use Worktime\Maintenance;
use Worktime\Migrations;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

try {
    $command = $argv[1] ?? 'help';
    if ($command === 'help') {
        echo "php bin/console.php migrate\n"
           . "php bin/console.php admin:create EMAIL NAME\n"
           . "php bin/console.php admin:reset EMAIL\n"
           . "php bin/console.php seed:test\n"
           . "php bin/console.php scheduler:run\n"
           . "php bin/console.php diagnose\n";
        exit(0);
    }
    require dirname(__DIR__) . '/bootstrap.php';
    [$db, $clock, $calendar, $config] = application($command === 'migrate');
    if ($command === 'migrate') {
        (new Migrations($db, $calendar, $clock))->run();
        echo "Миграции применены.\n";
        exit(0);
    }
    $ledger = new Ledger($db, $clock, $calendar, $config['check_interval'], $config['check_window']);
    $directory = new Directory($db, $clock, $calendar, $ledger);
    $maintenance = new Maintenance($db, $ledger, $calendar, $clock);
    switch ($command) {
        case 'admin:create':
            $password = $directory->create(null, ['email' => $argv[2] ?? null, 'name' => $argv[3] ?? null]);
            echo "Временный пароль на 24 часа $password\n";
            break;
        case 'admin:reset':
            $password = $directory->recover($argv[2] ?? '');
            echo "Временный пароль на 24 часа $password\n";
            break;
        case 'scheduler:run':
            $maintenance->tick($config['scheduler_log']);
            break;
        case 'diagnose':
            $errors = $maintenance->diagnose();
            echo $errors ? implode(PHP_EOL, $errors) . PHP_EOL : "Нарушений инвариантов нет.\n";
            exit($errors ? 1 : 0);
        case 'seed:test':
            if (!str_ends_with($db->one('SELECT DATABASE() AS name')['name'], '_test') || $db->one('SELECT id FROM users LIMIT 1')) {
                throw new RuntimeException('Для наполнения нужна пустая выделенная база с суффиксом _test.');
            }
            $password = $directory->create(null, ['email' => 'admin@example.test', 'name' => 'Администратор']);
            $admin = $db->one("SELECT * FROM users WHERE email='admin@example.test'");
            (new Worktime\Auth($db, $clock))->change($admin, $password, $password . '!demo');
            $admin = $ledger->user((int)$admin['id']);
            echo 'admin@example.test ' . $password . "!demo\n";
            foreach (['Север','Юг'] as $index => $name) {
                $number = $index + 1;
                $directory->department($admin, null, ['action' => 'create', 'name' => $name]);
                $department = $db->one('SELECT id FROM departments WHERE name=?', [$name]);
                foreach (['manager' => 'Руководитель', 'employee' => 'Сотрудник'] as $role => $label) {
                    $email = $role . $number . '@example.test';
                    $temporary = $directory->create($admin, ['email' => $email, 'name' => "$label $name", 'role' => $role]);
                    $person = $db->one('SELECT id FROM users WHERE email=?', [$email]);
                    if ($role === 'manager') {
                        $directory->department($admin, (int)$department['id'], ['action' => 'manager', 'manager_id' => $person['id']]);
                    } else {
                        $directory->account($admin, (int)$person['id'], ['action' => 'assign', 'department_id' => $department['id']]);
                    }
                    echo "$email $temporary\n";
                }
            }
            break;
        default:
            throw new InvalidArgumentException('Неизвестная команда. См. php bin/console.php help.');
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
