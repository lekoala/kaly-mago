<?php

declare(strict_types=1);

namespace Locality\Identity;

final class VerificationToken
{
    public function isValid(string $token): bool
    {
        return $token !== '';
    }
}
