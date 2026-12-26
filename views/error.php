<?php require_once __DIR__ . '/helpers.php' ?>
<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Ошибка · Рабочее время</title><link rel="stylesheet" href="/assets/app.css"></head>
<body><main class="auth-shell">
<h1><?= e($message) ?></h1>
<a class="button" href="<?= e($location ?? '/') ?>"><?= $location ? 'Открыть актуальную страницу' : 'На главную' ?></a>
</main></body></html>
