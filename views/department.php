<?php
$common = static function (string $action) use ($csrf, $department): void {
    field('csrf', $csrf);
    field('id', $department['id']);
    field('action', $action);
};
?>
<a class="back" href="/admin">← Управление</a>
<section class="panel">
    <?php badge($department['archived'] ? 'archived' : 'active') ?>
    <form method="post" action="/admin/department" class="action-row">
        <?php $common('rename') ?><label>Название<input name="name" value="<?= e($department['name']) ?>" maxlength="160" required></label>
        <button class="secondary">Сохранить название</button>
    </form>
    <form method="post" action="/admin/department" class="action-row">
        <?php $common('manager') ?>
        <label>Руководитель<select name="manager_id"><option value="">Снять назначение</option>
            <?php personOptions($managers, $department['manager_id'] === null ? null : (int)$department['manager_id']) ?>
        </select></label>
        <button>Сохранить назначение</button>
    </form>
    <?php if (!$department['archived']): ?>
        <form method="post" action="/admin/department" class="action-row"><?php $common('archive') ?><button class="danger">Архивировать отдел</button></form>
    <?php endif ?>
</section>
<section class="panel"><h2>Сотрудники отдела</h2>
    <?php if (!$people): ?><p class="muted">Сотрудники пока не назначены.</p><?php else: ?>
        <ul class="record-list"><?php foreach ($people as $person): ?>
        <li><a href="/admin/account?id=<?= e($person['id']) ?>"><?= e($person['name']) ?></a> <?php badge($person['status']) ?></li>
        <?php endforeach ?></ul>
    <?php endif ?>
</section>
