<?php

declare(strict_types=1);

namespace Fixture\Tests\Booking;

final class GenericMethodNameTest
{
    public function test_a_generic_helper_name_is_not_strong_evidence(): void
    {
        $this->confirm();
    }

    private function confirm(): void {}
}
