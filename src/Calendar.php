<?php
declare(strict_types=1);

namespace Worktime;

use DateTimeImmutable;
use DateTimeZone;

final class Calendar
{
    public readonly DateTimeZone $zone;

    public function __construct(string $timezone)
    {
        if (!in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new \InvalidArgumentException('Укажите часовой пояс IANA.');
        }
        $this->zone = new DateTimeZone($timezone);
    }

    public static function sql(int $time): string
    {
        return gmdate('Y-m-d H:i:s', $time);
    }

    public static function unix(string $sql): int
    {
        return (new DateTimeImmutable($sql, new DateTimeZone('UTC')))->getTimestamp();
    }

    public function format(int $time, string $format = 'Y-m-d H:i:s'): string
    {
        return (new DateTimeImmutable('@' . $time))->setTimezone($this->zone)->format($format);
    }

    public function month(int $time): string
    {
        return $this->format($time, 'Y-m-01');
    }

    public function monthBounds(string $month): array
    {
        if (!preg_match('/^(\d{4})-(\d{2})-01$/D', $month, $match)
            || !checkdate((int)$match[2], 1, (int)$match[1])) {
            throw new Problem(422, 'Укажите месяц в формате ГГГГ-ММ.');
        }
        $first = new DateTimeImmutable($month . ' 00:00:00', $this->zone);
        $next = (new DateTimeImmutable($month . ' 12:00:00', $this->zone))->modify('first day of next month')->setTime(0, 0);
        return [$first->getTimestamp(), $next->getTimestamp()];
    }

    public function local(string $value, string $offset = ''): int
    {
        $value = str_replace('T', ' ', $value);
        if (strlen($value) === 16) {
            $value .= ':00';
        }
        $naive = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        if (!$naive || $naive->format('Y-m-d H:i:s') !== $value) {
            throw new Problem(422, 'Укажите дату и время.');
        }
        $epoch = $naive->getTimestamp();
        $results = [];
        foreach ($this->zone->getTransitions($epoch - 172800, $epoch + 172800) as $transition) {
            $candidate = $epoch - $transition['offset'];
            if ($this->format($candidate) === $value) {
                $results[$this->format($candidate, 'P')] = $candidate;
            }
        }
        if ($results === []) {
            throw new Problem(422, 'Такого местного времени нет в часовом поясе организации.');
        }
        if ($offset !== '' && isset($results[$offset])) {
            return $results[$offset];
        }
        if ($offset === '' && count($results) === 1) {
            return reset($results);
        }
        throw new Problem(422, 'Укажите смещение UTC для этого времени (' . implode(' или ', array_keys($results)) . ').');
    }

    public function split(int $start, int $end): \Generator
    {
        while ($start < $end) {
            $month = $this->month($start);
            [, $boundary] = $this->monthBounds($month);
            $stop = min($end, $boundary);
            yield $month => [$start, $stop];
            $start = $stop;
        }
    }

    public static function duration(int $seconds): string
    {
        return sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }
}
