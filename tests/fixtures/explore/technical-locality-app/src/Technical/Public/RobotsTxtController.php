<?php

declare(strict_types=1);

namespace TechnicalLocality\Technical;

final class RobotsTxtController
{
    public function __invoke(): string
    {
        return 'User-agent: *';
    }
}
