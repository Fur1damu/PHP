<?php
declare(strict_types=1);

use Worktime\Calendar;
use Worktime\Labels;

function e(string|int|float|null $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function field(string $name, string|int|null $value): void
{
    echo '<input type="hidden" name="' . e($name) . '" value="' . e($value) . '">';
}

function stamp(?string $utc, Calendar $calendar, string $format = 'd.m.Y H:i:s'): string
{
    return $utc === null ? '—' : e($calendar->format(Calendar::unix($utc), $format));
}

function badge(string $code, ?string $label = null): void
{
    echo '<span class="badge" data-status="' . e($code) . '">' . e($label ?? Labels::status($code)) . '</span>';
}

function personOptions(array $people, ?int $selected = null): void
{
    foreach ($people as $person) {
        echo '<option value="' . e($person['id']) . '"' . ((int)$person['id'] === $selected ? ' selected' : '') . '>'
            . e($person['name']) . '</option>';
    }
}
