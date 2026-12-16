<?php

declare(strict_types=1);

namespace Fixture\Configured;

use Fixture\Metadata\Exposes;
use Fixture\Metadata\Module;

#[Module('inventory')]
final class TrackedService
{
    #[Exposes('inventory:check')]
    public function check(): string
    {
        return 'views/inventory/check.twig';
    }
}
