<?php

declare(strict_types=1);

namespace Fixture\Shared;

enum KeywordStatus: string
{
    case Ready = 'ready';
    case Empty = 'empty';
    case Protected = 'protected';
    case Include = 'include';
    case Done = 'done';
}
