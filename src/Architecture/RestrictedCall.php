<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use InvalidArgumentException;

/**
 * An application-owned restriction for a method it does not necessarily control.
 *
 * External restrictions compose by intersection with attribute-based contracts:
 * they can narrow an owner declaration, never silently widen it. Targets must
 * name the canonical declaration itself rather than a receiver-specific subclass
 * or trait-consuming class.
 */
final class RestrictedCall
{
    /** @var class-string */
    public readonly string $class;

    public readonly string $method;

    /** @var list<class-string> */
    public readonly array $allowedCallers;

    public readonly ?string $reason;

    /**
     * @param array{0: class-string, 1: string} $target `[SomeClass::class, 'method']`
     * @param list<class-string> $allowedCallers Exact caller classes authorized by this declaration
     * @mago-expect analysis:redundant-condition-given-docblock-type — array-shape validation guards runtime consumers.
     * @mago-expect analysis:redundant-type-comparison — array-shape validation guards runtime consumers.
     * @mago-expect analysis:redundant-logical-operation — array-shape validation guards runtime consumers.
     */
    public function __construct(array $target, array $allowedCallers, ?string $reason = null)
    {
        $class = $target[0] ?? null;
        $method = $target[1] ?? null;
        if (count($target) !== 2 || !is_string($class) || $class === '' || !is_string($method) || $method === '') {
            throw new InvalidArgumentException('A restricted call target must be `[ClassName::class, \'method\']`.');
        }
        foreach ($allowedCallers as $caller) {
            if (!is_string($caller) || $caller === '') {
                throw new InvalidArgumentException('Restricted call caller class names must be non-empty strings.');
            }
        }

        $this->class = $class;
        $this->method = $method;
        $this->allowedCallers = array_values($allowedCallers);
        $this->reason = $reason;
    }
}
