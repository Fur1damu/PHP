<?php
declare(strict_types=1);

namespace Worktime;

final class Input
{
    public static function id(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id) {
            throw new Problem(422, 'Укажите корректный идентификатор.');
        }
        return $id;
    }

    public static function text(mixed $value, int $max, bool $required = true): string
    {
        $value = is_string($value) ? trim($value) : '';
        if (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max || ($required && $value === '')) {
            throw new Problem(422, 'Проверьте обязательные поля и длину текста (максимум ' . $max . ' символов).');
        }
        return $value;
    }

    public static function email(string $email): string
    {
        return strtolower(trim($email));
    }
}
