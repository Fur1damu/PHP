<?php if (isset($failure)): ?><p class="error" role="alert"><?= e($failure) ?></p><?php endif ?>
<form class="panel stack" action="/login" method="post">
    <?php field('csrf', $csrf) ?>
    <label>Корпоративная почта<input type="email" name="email" autocomplete="username" required maxlength="254"></label>
    <label>Пароль<input type="password" name="password" autocomplete="current-password" required></label>
    <button>Войти</button>
</form>
