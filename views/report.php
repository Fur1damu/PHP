<form class="panel stack" action="/report" method="get">
    <div class="fields">
        <label>Начало периода <small><?= e($calendar->zone->getName()) ?></small><input type="datetime-local" step="1" name="start" value="<?= e($startText) ?>" required></label>
        <label>Конец периода <small><?= e($calendar->zone->getName()) ?></small><input type="datetime-local" step="1" name="end" value="<?= e($endText) ?>" required></label>
        <label>Сотрудник<select name="user_id"><option value="">Все сотрудники</option><?php personOptions($people, $filter) ?></select></label>
    </div>
    <details <?= $startOffset !== '' || $endOffset !== '' ? 'open' : '' ?>><summary>Смещения UTC для неоднозначного времени</summary><div class="fields">
        <label>Смещение начала<input name="start_offset" placeholder="+02:00" maxlength="6" value="<?= e($startOffset) ?>"></label>
        <label>Смещение конца<input name="end_offset" placeholder="+01:00" maxlength="6" value="<?= e($endOffset) ?>"></label>
    </div></details>
    <div class="actions"><button>Показать</button><button class="secondary" formaction="/report.xlsx">Скачать XLSX</button></div>
</form>
<h2>Учтённое время</h2>
<div class="table-wrap"><table>
<thead><tr><th>Сотрудник</th><th>Месяц</th><th>Задача</th><th>Табель</th><th>Длительность</th></tr></thead>
<tbody><?php foreach ($rows as $row): ?><tr>
    <td><?= e($row['name']) ?></td><td><a href="/sheet?user_id=<?= e($row['user_id']) ?>&amp;month=<?= e(substr($row['month'], 0, 7)) ?>"><?= e(substr($row['month'], 0, 7)) ?></a></td>
    <td><?= e($row['title']) ?></td><td><?php badge($row['status'], $row['status'] === 'review' ? 'На согласовании' : null) ?></td>
    <td class="duration"><?= e(\Worktime\Calendar::duration((int)$row['seconds'])) ?></td></tr><?php endforeach ?>
    <?php if (!$rows): ?><tr><td colspan="5" class="muted">За выбранный период записей нет.</td></tr><?php endif ?>
</tbody><tfoot><tr><th colspan="4" scope="row">Итого</th><td class="duration"><?= e(\Worktime\Calendar::duration($seconds)) ?></td></tr></tfoot>
</table></div>
<?php if ($runs): ?><section><h2>Открытые таймеры</h2><div class="table-wrap"><table>
    <thead><tr><th>Сотрудник</th><th>Задача</th><th>Начало</th></tr></thead>
    <tbody><?php foreach ($runs as $row): ?><tr><td><?= e($row['name']) ?></td><td><?= e($row['title']) ?></td>
        <td><?= stamp($row['started_at'], $calendar) ?></td></tr><?php endforeach ?></tbody>
</table></div></section><?php endif ?>
