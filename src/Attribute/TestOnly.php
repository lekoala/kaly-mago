<?php

declare(strict_types=1);

namespace Kaly\Mago\Attribute;

use Attribute;

/**
 * Marks an API as available only from explicitly configured test source categories.
 *
 * The attribute does not infer test code from class names and does not authorize
 * other test-only callers by itself.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION)]
final class TestOnly {}
