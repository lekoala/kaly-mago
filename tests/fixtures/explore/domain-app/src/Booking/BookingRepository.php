<?php

declare(strict_types=1);

namespace Fixture\Booking;

interface BookingRepository
{
    public function find(string $id): ?Appointment;

    public function save(Appointment $appointment): void;

    /**
     * @return list<BookingHold>
     */
    public function findConflicts(BookingHold $hold): array;
}
