<div class="tiles">
<details class="panel"><summary>Добавить учётную запись</summary>
    <form method="post" action="/admin/account" class="stack">
        <?php field('csrf', $csrf); field('action', 'create') ?>
        <label>Имя<input name="name" maxlength="160" required></label>
        <label>Корпоративная почта<input name="email" type="email" maxlength="254" required></label>
        <label>Роль<select name="role"><option value="employee">Сотрудник</option><option value="manager">Руководитель</option><option value="admin">Администратор</option></select></label>
        <button>Создать и выдать пароль</button>
    </form>
</details>
<details class="panel"><summary>Добавить отдел</summary>
    <form method="post" action="/admin/department" class="stack">
        <?php field('csrf', $csrf); field('action', 'create') ?>
        <label>Название отдела<input name="name" maxlength="160" required></label>
        <button>Создать отдел</button>
    </form>
</details>
</div>
<section><h2>Учётные записи</h2>
<div class="table-wrap"><table>
    <thead><tr><th>Имя</th><th>Почта</th><th>Роль</th><th>Статус</th><th>Отдел</th></tr></thead>
    <tbody><?php foreach ($people as $person): ?><tr>
        <td><a href="/admin/account?id=<?= e($person['id']) ?>"><?= e($person['name']) ?></a></td>
        <td><?= e($person['email']) ?></td><td><?= e(\Worktime\Labels::status($person['role'])) ?></td><td><?php badge($person['status']) ?></td>
        <td><?= e($person['department'] ?? '—') ?></td></tr><?php endforeach ?></tbody>
</table></div></section>
<section><h2>Отделы</h2>
<?php if (!$departments): ?><p class="empty">Отделов пока нет.</p><?php else: ?>
<div class="table-wrap"><table>
    <thead><tr><th>Отдел</th><th>Руководитель</th><th>Статус</th></tr></thead>
    <tbody><?php foreach ($departments as $department): ?><tr>
        <td><a href="/admin/department?id=<?= e($department['id']) ?>"><?= e($department['name']) ?></a></td>
        <td><?= e($department['manager'] ?? 'Не назначен') ?>
            <?php if ($department['manager_status'] === 'blocked'): ?><small class="error">Требуется действующий руководитель.</small><?php endif ?>
        </td><td><?php badge($department['archived'] ? 'archived' : 'active') ?></td></tr><?php endforeach ?></tbody>
</table></div><?php endif ?></section>
<?php if ($events): ?><section><h2>Административный журнал</h2><div class="table-wrap"><table>
    <thead><tr><th>Время</th><th>Автор</th><th>Действие</th><th>Объект</th><th>Причина</th><th>Изменения</th></tr></thead>
    <tbody><?php foreach ($events as $event): ?><tr>
        <td><?= stamp($event['occurred_at'], $calendar) ?></td><td><?= e($event['author'] ?? 'Система / оператор') ?></td>
        <td><?= e(\Worktime\Labels::status($event['action'])) ?></td><td><?= e(implode(' · ', array_filter([$event['subject'], $event['department']]))) ?></td>
        <td><?= e($event['reason']) ?></td><td><?php if ($event['before_value'] || $event['after_value']): ?>
            <details><summary>Данные</summary><div class="pre-wrap">Было <?= e($event['before_value'] ?? '—') ?></div>
            <div class="pre-wrap">Стало <?= e($event['after_value'] ?? '—') ?></div></details><?php endif ?></td>
    </tr><?php endforeach ?></tbody>
</table></div></section><?php endif ?>
