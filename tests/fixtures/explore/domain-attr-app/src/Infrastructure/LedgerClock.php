<?php

declare(strict_types=1);

namespace AttrCheck\Infrastructure;

use Kaly\Explore\Domain;

#[Domain('ledger')]
final class LedgerClock
{
    public static function now(): void {}
}
