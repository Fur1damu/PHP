<?php
$status = $sheet['status'] ?? 'draft';
$manager = $actor['role'] === 'manager';
$common = static function () use ($csrf, $user, $month): void {
    field('csrf', $csrf);
    field('user_id', $user['id']);
    field('month', substr($month, 0, 7));
};
$decision = static function () use ($common, $sheet, $seconds): void {
    $common();
    field('submission_id', $sheet['submission_id'] ?? null);
    field('approval_id', $sheet['approval_id'] ?? null);
    field('seconds', $seconds);
};
?>
<a class="back" href="/sheets">← Все табели</a>
<section class="panel">
    <dl class="facts">
        <div><dt>Сотрудник</dt><dd><?= e($user['name']) ?></dd></div>
        <div><dt>Отдел</dt><dd><?= e($name) ?></dd></div>
        <div><dt>Статус</dt><dd><?php badge($status, $status === 'review' ? 'На согласовании' : null) ?></dd></div>
        <div><dt>Учтено</dt><dd class="duration"><?= e(\Worktime\Calendar::duration($seconds)) ?></dd></div>
    </dl>
    <?php if ($canEdit): ?>
        <div class="actions">
        <?php if (!$sheet): ?><form action="/sheet" method="post"><?php $common(); field('action', 'create') ?><button class="secondary">Создать черновик</button></form><?php endif ?>
        <?php if ($now >= $end): ?><form action="/sheet" method="post"><?php $common(); field('action', 'submit') ?><button>Отправить на согласование</button></form>
        <?php else: ?><p class="muted">Табель можно отправить после окончания месяца.</p><?php endif ?>
        </div>
    <?php elseif ($manager && in_array($status, ['review','approved'], true)): ?>
        <?php if ($status === 'review'): ?><form class="action-row" action="/sheet" method="post"><?php $decision(); field('action', 'approve') ?>
            <button>Согласовать</button></form><?php endif ?>
        <form class="action-row" action="/sheet" method="post"><?php $decision(); field('action', 'return') ?>
            <label>Причина возврата<input name="reason" required maxlength="4000"></label><button class="secondary">Вернуть на исправление</button>
        </form>
    <?php endif ?>
</section>
<?php if ($canEdit && $tasks): ?>
<details class="panel"><summary>Добавить время вручную</summary>
    <form action="/entry" method="post" class="stack">
        <?php $common(); field('action', 'add') ?>
        <label>Задача<select name="task_id" required><?php foreach ($tasks as $task): ?>
            <option value="<?= e($task['id']) ?>"><?= e($task['title']) ?></option><?php endforeach ?></select></label>
        <?php $entry = null; require __DIR__ . '/interval.php' ?>
        <button>Добавить запись</button>
    </form>
</details>
<?php endif ?>
<section><h2>Записи времени</h2>
<?php if (!$entries): ?><p class="empty">Записей за этот месяц пока нет.</p>
<?php else: ?><div class="table-wrap"><table>
<thead><tr><th>Задача</th><th>Начало</th><th>Конец</th><th>Время</th><th>Источник</th><?php if ($canEdit): ?><th>Действия</th><?php endif ?></tr></thead>
<tbody><?php foreach ($entries as $entry): ?>
<tr>
    <td><?= e($entry['title']) ?></td><td><?= stamp($entry['started_at'], $calendar) ?></td><td><?= stamp($entry['ended_at'], $calendar) ?></td>
    <td class="duration"><?= e(\Worktime\Calendar::duration((int)$entry['seconds'])) ?></td>
    <td><?= e(\Worktime\Labels::status($entry['source'])) ?>
        <?php if ($entry['stop_reason']): ?><small><?= e(\Worktime\Labels::status($entry['stop_reason'])) ?></small><?php endif ?></td>
    <?php if ($canEdit): ?><td><details><summary>Исправить или удалить</summary>
    <form action="/entry" method="post" class="stack"><?php $common(); field('action', 'edit'); field('entry_id', $entry['id']); ?>
        <?php require __DIR__ . '/interval.php' ?><button class="secondary">Сохранить правку</button>
    </form>
    <form action="/entry" method="post" class="stack"><?php $common(); field('action', 'delete'); field('entry_id', $entry['id']); ?>
        <label>Причина удаления<input name="reason" required maxlength="4000"></label><button class="danger">Удалить запись</button>
    </form>
    </details></td><?php endif ?>
</tr>
<?php endforeach ?></tbody></table></div><?php endif ?>
</section>
<?php if ($events): ?><section><h2>Согласование</h2><div class="table-wrap"><table>
    <thead><tr><th>Время</th><th>Автор</th><th>Решение</th><th>Итог</th><th>Причина</th></tr></thead>
    <tbody><?php foreach ($events as $row): ?><tr><td><?= stamp($row['occurred_at'], $calendar) ?></td><td><?= e($row['name']) ?></td>
        <td><?php badge($row['status'], $row['status'] === 'review' ? 'Отправлен' : null) ?></td>
        <td class="duration"><?= e(\Worktime\Calendar::duration((int)$row['seconds'])) ?></td><td><?= e($row['reason']) ?></td></tr><?php endforeach ?></tbody>
</table></div></section><?php endif ?>
<?php if ($changes): ?><section><h2>Правки времени</h2><div class="table-wrap"><table>
    <thead><tr><th>Время</th><th>Автор</th><th>Было</th><th>Стало</th><th>Причина</th></tr></thead>
    <tbody><?php foreach ($changes as $row): ?><tr><td><?= stamp($row['occurred_at'], $calendar) ?></td><td><?= e($row['name']) ?></td>
        <td><?php if ($row['before']): ?><?= stamp($row['before']['started_at'], $calendar) ?> — <?= stamp($row['before']['ended_at'], $calendar) ?><?php else: ?>—<?php endif ?></td>
        <td><?php foreach ($row['after'] as $part): ?><div><?= stamp($part['started_at'], $calendar) ?> — <?= stamp($part['ended_at'], $calendar) ?></div><?php endforeach ?>
            <?php if (!$row['after']): ?>—<?php endif ?></td>
        <td><?= e($row['reason']) ?></td></tr><?php endforeach ?></tbody>
</table></div></section><?php endif ?>
