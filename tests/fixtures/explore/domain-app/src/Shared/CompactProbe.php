<?php

declare(strict_types=1);

namespace Fixture\Shared;

final class CompactProbe
{
    public function before(): string { return 'before'; } public function compact(): string { return 'compact'; }
}
