<?php

declare(strict_types=1);

namespace Fixture\Shared;

final class InterpolationProbe
{
    private string $borrowed = 'borrowed';

    public function render(string $name): string
    {
        $variable = 'name';

        return "value {${$variable}} {$name}";
    }

    public function &borrowed(): string
    {
        return $this->borrowed;
    }

    public function empty(): bool
    {
        return true;
    }

    public function after(): string
    {
        return 'after';
    }
}
