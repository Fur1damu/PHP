<?php if ($rows): ?>
<div class="table-wrap"><table>
    <thead><tr><th>Месяц</th><th>Сотрудник</th><th>Отдел</th><th>Статус</th></tr></thead>
    <tbody><?php foreach ($rows as $row): $period = substr($row['month'], 0, 7); ?>
        <tr><td><a href="/sheet?user_id=<?= e($row['user_id']) ?>&amp;month=<?= e($period) ?>"><?= e($period) ?></a></td>
        <td><?= e($row['name']) ?></td><td><?= e($row['department']) ?></td>
        <td><?php badge($row['status'], $row['status'] === 'review' ? 'На согласовании' : null) ?></td></tr>
    <?php endforeach ?></tbody>
</table></div>
<?php else: ?><p class="empty">За доступные периоды табелей пока нет.</p><?php endif ?>
