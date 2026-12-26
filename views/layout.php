<?php
require_once __DIR__ . '/helpers.php';
$working = $actor && !$actor['must_change'] && ($actor['role'] !== 'employee' || $actor['department_id']);
$showTimer = $working && $actor['role'] === 'employee';
$current = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$navigation = $working ? match ($actor['role']) {
    'employee' => ['/tasks' => 'Задачи', '/sheets' => 'Табели', '/history' => 'История'],
    'manager' => ['/tasks' => 'Задачи', '/sheets' => 'Табели', '/report' => 'Отчёт'],
    'admin' => ['/admin' => 'Управление'],
} : [];
if ($actor) {
    $navigation['/profile'] = 'Профиль';
}
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?> · Рабочее время</title>
    <link rel="stylesheet" href="/assets/app.css">
    <?php if ($showTimer): ?><script src="/assets/timer.js" defer></script><?php endif ?>
</head>
<body>
<header class="top">
    <div class="top-inner">
        <a class="brand" href="/"><span class="clock-mark" aria-hidden="true"></span>Рабочее время</a>
        <?php if ($actor): ?>
        <nav aria-label="Рабочие разделы">
            <?php foreach ($navigation as $url => $label): ?>
                <a href="<?= e($url) ?>" <?= $current === $url ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach ?>
        </nav>
        <form action="/logout" method="post"><?php field('csrf', $csrf) ?><button class="quiet">Выйти</button></form>
        <?php endif ?>
    </div>
</header>
<main class="<?= !$actor ? 'auth-shell' : 'shell' ?>">
    <?php if ($showTimer): ?>
    <aside class="timer" data-timer data-csrf="<?= e($csrf) ?>" aria-label="Таймер">
        <div><span class="timer-light" aria-hidden="true"></span><strong data-timer-title>Таймер</strong>
            <p data-timer-message role="status"></p></div>
        <div class="timer-actions">
            <span class="duration" data-elapsed>0:00:00</span>
            <button type="button" data-stop hidden>Стоп</button>
            <button type="button" class="quiet" data-notifications hidden>Уведомления</button>
            <a href="/login" data-sign-in hidden>Войти снова</a>
        </div>
        <dialog data-activity>
            <h2>Вы продолжаете работу?</h2>
            <p data-deadline></p>
            <p data-response role="status"></p>
            <div class="actions">
                <button type="button" data-answer="continue">Продолжаю работу</button>
                <button type="button" class="secondary" data-answer="finish">Завершить работу</button>
            </div>
        </dialog>
    </aside>
    <?php endif ?>
    <div class="page-heading"><h1><?= e($title) ?></h1></div>
    <?php if ($notice): ?><p class="notice" role="status"><?= e($notice) ?></p><?php endif ?>
    <?php if ($temporary): ?>
        <div class="notice" role="status">Временный пароль на 24 часа <code><?= e($temporary) ?></code></div>
    <?php endif ?>
    <?php require __DIR__ . '/' . $page . '.php' ?>
</main>
</body>
</html>
