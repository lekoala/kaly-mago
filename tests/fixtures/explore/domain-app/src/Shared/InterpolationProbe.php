<?php

declare(strict_types=1);

namespace Fixture\Shared;

final class InterpolationProbe
{
    public function render(string $name): string
    {
        $variable = 'name';

        return "value ${$variable} {$name}";
    }

    public function after(): string
    {
        return 'after';
    }
}
