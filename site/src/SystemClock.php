<?php
declare(strict_types=1);

namespace Cosmo;

final class SystemClock implements Clock
{
    public function now(): int
    {
        return time();
    }
}
