<?php if (!$actor['must_change']): ?><section class="panel">
    <dl class="facts">
        <div><dt>Имя</dt><dd><?= e($actor['name']) ?></dd></div>
        <div><dt>Почта</dt><dd><?= e($actor['email']) ?></dd></div>
        <div><dt>Роль</dt><dd><?php badge($actor['role']) ?></dd></div>
        <?php if ($department): ?><div><dt>Отдел</dt><dd><?= e($department['name']) ?></dd></div><?php endif ?>
    </dl>
    <?php if ($actor['role'] === 'employee' && !$department): ?><p class="muted">Дождитесь назначения в отдел.</p><?php endif ?>
    <?php if ($transfer): ?><p>Перевод в отдел «<?= e($transfer['name']) ?>» с <?= stamp($transfer['effective_at'], $calendar) ?>.</p><?php endif ?>
</section><?php endif ?>
<section class="panel">
    <?php if (!$actor['must_change']): ?><h2>Смена пароля</h2><?php endif ?>
    <?php if ($actor['must_change']): ?><p class="notice">Замените временный пароль, чтобы открыть рабочие разделы.</p><?php endif ?>
    <form class="stack narrow" action="/profile" method="post">
        <?php field('csrf', $csrf) ?>
        <label>Текущий пароль<input type="password" name="current" autocomplete="current-password" required></label>
        <label>Новый пароль<input type="password" name="password" autocomplete="new-password" minlength="12" required></label>
        <button>Сохранить пароль</button>
    </form>
</section>
