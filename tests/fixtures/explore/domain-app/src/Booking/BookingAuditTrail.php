<?php

declare(strict_types=1);

namespace Fixture\Booking;

trait BookingAuditTrail
{
    public function auditBookingEvent(string $event): void {}
}
