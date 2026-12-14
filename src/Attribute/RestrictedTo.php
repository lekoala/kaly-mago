<?php

declare(strict_types=1);

namespace Kaly\Mago\Attribute;

use Attribute;
use InvalidArgumentException;

/**
 * Restricts a method, static method, or constructor to explicitly listed callers.
 *
 * Authorization is exact: the declaring class, subclasses, tests, and callers in
 * the same namespace are not implicitly authorized. An empty list intentionally
 * authorizes no PHP caller.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class RestrictedTo
{
    /** @var list<string> */
    public readonly array $classes;

    /**
     * @param string ...$classes Fully qualified caller class names, normally written as `ClassName::class`
     */
    public function __construct(string ...$classes)
    {
        foreach ($classes as $class) {
            if ($class === '') {
                throw new InvalidArgumentException('RestrictedTo caller class names cannot be empty.');
            }
        }

        $this->classes = array_values($classes);
    }
}
