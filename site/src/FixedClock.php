<?php
declare(strict_types=1);

namespace Cosmo;

/** Settable clock for tests. */
final class FixedClock implements Clock
{
    public function __construct(private int $t) {}

    public function now(): int
    {
        return $this->t;
    }

    public function set(int $t): void
    {
        $this->t = $t;
    }

    public function advance(int $seconds): void
    {
        $this->t += $seconds;
    }
}
