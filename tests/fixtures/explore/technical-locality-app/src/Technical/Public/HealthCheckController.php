<?php

declare(strict_types=1);

namespace TechnicalLocality\Technical;

final class HealthCheckController
{
    public function __invoke(): string
    {
        return 'ok';
    }
}
