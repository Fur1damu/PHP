<?php if ($actor['role'] === 'manager'):
    $canCreate = $department && !$department['archived'] && $people;
?>
<details class="panel"<?= $canCreate ? '' : ' open' ?>>
    <summary class="button">Создать задачу</summary>
    <?php if ($canCreate): ?>
        <form action="/tasks" method="post" class="stack">
            <?php field('csrf', $csrf) ?>
            <label>Название<input name="title" maxlength="200" required></label>
            <label>Описание<textarea name="description" maxlength="10000" rows="3"></textarea></label>
            <label>Исполнитель<select name="user_id" required><?php personOptions($people) ?></select></label>
            <button>Создать и назначить</button>
        </form>
    <?php elseif (!$department): ?>
        <p class="muted">Попросите администратора назначить вас руководителем отдела.</p>
    <?php elseif ($department['archived']): ?>
        <p class="muted">Отдел в архиве. Здесь можно посмотреть историю его задач.</p>
    <?php else: ?>
        <p class="muted">В отделе пока нет активных сотрудников. Попросите администратора назначить сотрудника в ваш отдел.</p>
    <?php endif ?>
</details>
<?php endif ?>
<?php if ($tasks): ?>
<div class="table-wrap"><table>
    <thead><tr><th scope="col">Задача</th><?php if ($department): ?><th scope="col">Исполнитель</th><?php endif ?><th scope="col">Статус</th><th scope="col">Создана</th></tr></thead>
    <tbody>
    <?php foreach ($tasks as $task): ?>
        <tr><td><a href="/task?id=<?= e($task['id']) ?>"><?= e($task['title']) ?></a></td>
        <?php if ($department): ?><td><?= e($task['name']) ?></td><?php endif ?>
        <td><?php badge($task['status'], $task['status'] === 'review' ? 'На приёмке' : null) ?></td>
        <td><?= stamp($task['created_at'], $calendar, 'd.m.Y') ?></td></tr>
    <?php endforeach ?>
    </tbody>
</table></div>
<?php elseif ($department || $actor['role'] === 'employee'): ?><p class="empty">Задач пока нет.</p><?php endif ?>
<?php if ($transfers): ?>
<section class="panel"><h2>Запланированные переводы</h2><ul class="record-list">
<?php foreach ($transfers as $row): ?><li><?= e($row['name']) ?> → <?= e($row['destination']) ?> · <?= stamp($row['effective_at'], $calendar) ?></li><?php endforeach ?>
</ul></section>
<?php endif ?>
