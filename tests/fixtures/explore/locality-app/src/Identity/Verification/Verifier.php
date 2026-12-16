<?php

declare(strict_types=1);

namespace Locality\Identity;

final class EmailVerification
{
    public function verify(string $email): bool
    {
        return $email !== '';
    }
}
