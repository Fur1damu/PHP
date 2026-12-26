<?php
$common = static function (string $action) use ($csrf, $user): void {
    field('csrf', $csrf);
    field('id', $user['id']);
    field('action', $action);
};
$self = $user['id'] === $actor['id'];
$active = $user['status'] === 'active';
$archived = $user['status'] === 'archived';
?>
<a class="back" href="/admin">← Управление</a>
<section class="panel">
    <dl class="facts">
    <div><dt>Почта</dt><dd><?= e($user['email']) ?></dd></div>
    <div><dt>Роль</dt><dd><?php badge($user['role']) ?></dd></div>
    <div><dt>Статус</dt><dd><?php badge($user['status']) ?></dd></div>
    <?php if ($manager): ?><div><dt>Руководит отделом</dt><dd><a href="/admin/department?id=<?= e($manager['id']) ?>"><?= e($manager['name']) ?></a></dd></div><?php endif ?>
    </dl>
    <form action="/admin/account" method="post" class="action-row">
        <?php $common('rename') ?><label>Имя<input name="name" required maxlength="160" value="<?= e($user['name']) ?>"></label>
        <button class="secondary">Сохранить имя</button>
    </form>
</section>
<section class="panel"><h2>Доступ</h2>
    <?php if ($active): ?>
    <form action="/admin/account" method="post" class="action-row"><?php $common('reset') ?><button class="secondary">Выдать новый временный пароль</button></form>
    <?php endif ?>
    <?php if ($active && !$self && !$manager && !$assignments): ?>
    <form action="/admin/account" method="post" class="action-row"><?php $common('role') ?>
        <label>Новая роль<select name="role"><?php foreach (['employee','manager','admin'] as $role): ?>
            <option value="<?= e($role) ?>" <?= $user['role'] === $role ? 'selected' : '' ?>><?= e(\Worktime\Labels::status($role)) ?></option><?php endforeach ?>
        </select></label><button class="secondary">Изменить роль</button>
    </form>
    <?php endif ?>
    <?php if ($user['status'] === 'blocked'): ?>
    <form action="/admin/account" method="post" class="action-row"><?php $common('unblock') ?><button>Восстановить доступ</button></form>
    <?php endif ?>
    <?php if ($active && !$self): ?>
    <form action="/admin/account" method="post" class="action-row"><?php $common($manager ? 'emergency' : 'block') ?>
        <label>Причина <?= $manager ? '' : '(необязательно)' ?><input name="reason" maxlength="4000" <?= $manager ? 'required' : '' ?>></label>
        <button class="danger"><?= $manager ? 'Экстренно заблокировать' : 'Заблокировать' ?></button>
    </form>
    <?php endif ?>
    <?php if (!$archived && !$manager && !$self): ?>
    <form action="/admin/account" method="post" class="action-row"><?php $common('archive') ?>
        <label>Причина архивирования<input name="reason" maxlength="4000"></label><button class="danger">Архивировать</button>
    </form>
    <?php endif ?>
</section>
<?php if ($user['role'] === 'employee'): ?>
<section class="panel"><h2>Назначения в отдел</h2>
    <?php if ($transfer): ?>
        <p>Перевод в отдел «<?= e($transfer['name']) ?>» с <?= stamp($transfer['effective_at'], $calendar) ?>.</p>
        <form action="/admin/account" method="post"><?php $common('cancel_transfer') ?><button class="secondary">Отменить перевод</button></form>
    <?php elseif ($departments && ($active || $archived)):
        $action = $archived ? 'rehire' : ($user['department_id'] ? 'transfer' : 'assign'); ?>
        <?php if ($action === 'transfer'): ?><p class="muted">С первого числа следующего месяца таймер будет остановлен, а незавершённые задачи прежнего отдела отменены.</p><?php endif ?>
        <form action="/admin/account" method="post" class="action-row"><?php $common($action) ?>
            <label>Отдел<select name="department_id" required><option value="">Выберите отдел</option>
            <?php foreach ($departments as $department): if ($department['id'] === $user['department_id']) { continue; } ?>
                <option value="<?= e($department['id']) ?>"><?= e($department['name']) ?></option>
            <?php endforeach ?></select></label>
            <button><?= match ($action) {'transfer' => 'Запланировать перевод','rehire' => 'Оформить повторный найм',default => 'Назначить в отдел'} ?></button>
        </form>
    <?php endif ?>
    <?php if ($assignments): ?><ul class="record-list"><?php foreach ($assignments as $assignment): ?>
        <li><a href="/admin/department?id=<?= e($assignment['department_id']) ?>"><?= e($assignment['name']) ?></a>
        · <?= stamp($assignment['started_at'], $calendar) ?> — <?= $assignment['ended_at'] ? stamp($assignment['ended_at'], $calendar) : 'по настоящее время' ?></li>
    <?php endforeach ?></ul><?php endif ?>
</section>
<?php endif ?>
