<?php
declare(strict_types=1);

use Worktime\Calendar;
use Worktime\Database;
use Worktime\SystemClock;

require __DIR__ . '/vendor/autoload.php';

function settings(): array
{
    $file = getenv('WORKTIME_CONFIG') ?: __DIR__ . '/config/local.php';
    if (!is_file($file)) {
        throw new RuntimeException('Отсутствует конфигурация. См. config/example.php.');
    }
    $settings = require $file;
    if ($settings['check_interval'] < 1 || $settings['check_window'] < 1
        || $settings['check_interval'] + $settings['check_window'] >= 5400) {
        throw new RuntimeException('Интервалы проверки активности должны укладываться в таймаут сессии.');
    }
    return $settings;
}

function application(bool $migration = false): array
{
    $config = settings();
    $db = new Database($config, $migration);
    $calendar = new Calendar($config['timezone']);
    if (!$migration && $db->one('SELECT timezone FROM organization_settings WHERE id=1')['timezone'] !== $config['timezone']) {
        throw new RuntimeException('Часовой пояс приложения не совпадает с настройками базы данных.');
    }
    return [$db, new SystemClock(), $calendar, $config];
}
