<?php
declare(strict_types=1);

namespace Worktime;

final class Problem extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message, public readonly ?string $location = null)
    {
        parent::__construct($message);
    }
}
