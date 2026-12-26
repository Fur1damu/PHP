<section class="panel"><h2>Итоги по месяцам</h2>
    <?php if (!$totals): ?><p class="muted">Учтённого времени пока нет.</p><?php else: ?>
    <dl class="facts"><?php foreach ($totals as $month => $seconds): ?>
        <div><dt><?= e(substr($month, 0, 7)) ?></dt><dd class="duration"><?= e(\Worktime\Calendar::duration($seconds)) ?></dd></div>
    <?php endforeach ?></dl><?php endif ?>
</section>
<?php if ($rows): ?><section><h2>Учтённое время</h2><div class="table-wrap"><table>
    <thead><tr><th>Задача</th><th>Начало</th><th>Конец</th><th>Длительность</th><th>Источник</th></tr></thead>
    <tbody><?php foreach ($rows as $row): ?>
        <tr><td><a href="/sheet?month=<?= e(substr($row['month'], 0, 7)) ?>"><?= e($row['title']) ?></a></td>
        <td><?= stamp($row['started_at'], $calendar) ?></td><td><?= stamp($row['ended_at'], $calendar) ?></td>
        <td class="duration"><?= e(\Worktime\Calendar::duration((int)$row['seconds'])) ?></td>
        <td><?= e(\Worktime\Labels::status($row['source'])) ?></td></tr>
    <?php endforeach ?></tbody>
</table></div></section><?php endif ?>
<?php if ($runs): ?><section><h2>Недавние остановки таймера</h2><div class="table-wrap"><table>
    <thead><tr><th>Задача</th><th>Начало</th><th>Конец</th><th>Причина</th></tr></thead>
    <tbody><?php foreach ($runs as $row): ?><tr><td><?= e($row['title']) ?></td>
        <td><?= stamp($row['started_at'], $calendar) ?></td><td><?= stamp($row['ended_at'], $calendar) ?></td>
        <td><?= e(\Worktime\Labels::status($row['stop_reason'])) ?></td></tr><?php endforeach ?></tbody>
</table></div></section><?php endif ?>
