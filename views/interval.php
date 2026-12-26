<div class="fields">
    <?php foreach (['start' => ['Начало','started_at'], 'end' => ['Конец','ended_at']] as $key => [$label, $column]): ?>
    <label><?= e($label) ?> <small><?= e($calendar->zone->getName()) ?></small>
        <input type="datetime-local" step="1" name="<?= e($key) ?>" required
               value="<?= $entry ? stamp($entry[$column], $calendar, 'Y-m-d\TH:i:s') : '' ?>">
    </label>
    <label>Смещение UTC <small>если время неоднозначно</small>
        <input name="<?= e($key) ?>_offset" placeholder="+02:00" pattern="(?:\+|-)[0-9]{2}:[0-9]{2}" maxlength="6"
            value="<?= $entry ? stamp($entry[$column], $calendar, 'P') : '' ?>">
    </label>
    <?php endforeach ?>
</div>
<label>Причина<input name="reason" maxlength="4000" required></label>
