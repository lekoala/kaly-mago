<?php

declare(strict_types=1);

namespace Structured\Inventory;

final class ZzzTinyInventoryService
{
    public function reserve(string $sku): string
    {
        return 'reserved:' . $sku;
    }
}
