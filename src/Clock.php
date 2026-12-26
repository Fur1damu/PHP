<?php
declare(strict_types=1);

namespace Worktime;

interface Clock
{
    public function now(): int;
}
