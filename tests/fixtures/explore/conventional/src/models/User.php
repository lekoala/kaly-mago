<?php

declare(strict_types=1);

namespace Conventional\Models;

final class User
{
    public function __construct(
        public readonly string $name,
    ) {}
}
