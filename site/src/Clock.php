<?php
declare(strict_types=1);

namespace Cosmo;

interface Clock
{
    public function now(): int;
}
