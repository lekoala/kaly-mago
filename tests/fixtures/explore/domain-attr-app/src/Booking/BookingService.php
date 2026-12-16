<?php

declare(strict_types=1);

namespace AttrCheck\Booking;

use AttrCheck\Shared\LedgerWriter;

final class BookingService
{
    public function confirm(): void
    {
        LedgerWriter::record();
    }
}
