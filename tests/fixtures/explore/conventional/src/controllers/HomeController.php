<?php

declare(strict_types=1);

namespace Conventional\Controllers;

use Conventional\Models\User;

final class HomeController
{
    public function show(User $user): string
    {
        return 'home';
    }
}
