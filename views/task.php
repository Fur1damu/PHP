<?php
$status = $task['status'];
$manager = $actor['role'] === 'manager';
$common = static function () use ($csrf, $task): void {
    field('csrf', $csrf);
    field('id', $task['id']);
    field('submission_id', $task['submission_id']);
    field('version', $task['version']);
};
?>
<a class="back" href="/tasks">← Все задачи</a>
<section class="panel">
    <?php badge($status, $status === 'review' ? 'На приёмке' : null) ?>
    <dl class="facts"><div><dt>Исполнитель</dt><dd><?= e($events[0]['name'] ?? '') ?></dd></div>
    <div><dt>Создана</dt><dd><?= stamp($task['created_at'], $calendar) ?></dd></div></dl>
    <?php if ($task['description'] !== ''): ?><p class="pre-wrap"><?= e($task['description']) ?></p><?php endif ?>
    <?php if ($manager && $status === 'assigned'): ?>
        <details>
            <summary class="button">Редактировать задачу</summary>
            <form action="/task" method="post" class="stack">
                <?php $common(); field('action', 'edit') ?>
                <label>Название<input name="title" value="<?= e($task['title']) ?>" maxlength="200" required></label>
                <label>Описание<textarea name="description" maxlength="10000" rows="3"><?= e($task['description']) ?></textarea></label>
                <button>Сохранить изменения</button>
            </form>
        </details>
    <?php endif ?>
    <?php if (!$manager && in_array($status, ['assigned','working'], true)): ?>
        <div class="actions">
            <button type="button" data-start-task="<?= e($task['id']) ?>" disabled>Запустить таймер</button>
            <form action="/task" method="post"><?php $common(); field('action', 'submit') ?><button class="secondary" data-submit-task="<?= e($task['id']) ?>" <?= $status === 'assigned' && !$manual ? 'disabled' : '' ?>>Отправить на приёмку</button></form>
        </div>
        <p class="muted" data-task-hint><?= $status === 'assigned' && !$manual ? 'Для отправки на приёмку запустите и остановите таймер или добавьте время вручную в табеле и обновите карточку.' : '' ?></p>
    <?php endif ?>
</section>
<?php if ($manager && in_array($status, ['assigned','working','review'], true)): ?>
<section class="panel"><h2>Действия по задаче</h2>
    <?php if ($running): ?>
        <p class="muted">Сотрудник работает над задачей. Для отмены дождитесь остановки таймера и обновите карточку.</p>
    <?php elseif ($status === 'review'): ?>
        <form method="post" action="/task" class="action-row"><?php $common(); field('action', 'accept') ?><button>Принять задачу</button></form>
        <form method="post" action="/task" class="action-row"><?php $common(); field('action', 'return') ?>
            <label>Причина возврата<input name="reason" required maxlength="4000"></label><button class="secondary">Вернуть в работу</button></form>
    <?php elseif ($people): ?>
        <form method="post" action="/task" class="action-row"><?php $common(); field('action', 'reassign') ?>
            <label>Новый исполнитель<select name="user_id" required><option value="">Выберите сотрудника</option><?php personOptions($people) ?></select></label>
            <button class="secondary">Переназначить</button></form>
    <?php elseif ($hasTime): ?>
        <p class="muted">Исполнителя нельзя сменить, поскольку по задаче уже учитывалось время. Это правило действует и для удалённых записей.</p>
    <?php else: ?>
        <p class="muted">Для переназначения нужен другой активный сотрудник отдела.</p>
    <?php endif ?>
    <?php if (!$running): ?>
    <form method="post" action="/task" class="action-row"><?php $common(); field('action', 'cancel') ?>
        <label>Причина отмены<input name="reason" required maxlength="4000"></label><button class="danger">Отменить задачу</button></form>
    <?php endif ?>
</section>
<?php endif ?>
<section>
<h2>История задачи</h2>
<div class="table-wrap"><table>
    <thead><tr><th>Время</th><th>Действие</th><th>Автор</th><th>Исполнитель</th><th>Причина</th></tr></thead>
    <tbody><?php foreach ($events as $event): ?>
        <tr><td><?= stamp($event['occurred_at'], $calendar) ?></td><td><?= e(\Worktime\Labels::status($event['action'])) ?></td>
        <td><?= e($event['author'] ?? 'Система') ?></td><td><?= e($event['name']) ?></td><td><?= e($event['reason']) ?></td></tr>
    <?php endforeach ?></tbody>
</table></div>
</section>
