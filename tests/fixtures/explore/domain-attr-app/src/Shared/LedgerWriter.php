<?php

declare(strict_types=1);

namespace AttrCheck\Shared;

use AttrCheck\Infrastructure\LedgerClock;

final class LedgerWriter
{
    public static function record(): void
    {
        LedgerClock::now();
    }
}
