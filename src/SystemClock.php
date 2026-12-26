<?php
declare(strict_types=1);

namespace Worktime;

final class SystemClock implements Clock
{
    public function now(): int
    {
        return time();
    }
}
