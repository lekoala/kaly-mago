<?php

declare(strict_types=1);

namespace Fixture\Shared;

$probe = new class {
    public function hiddenInsideAnonymousClass(): string
    {
        return 'hidden';
    }
};
