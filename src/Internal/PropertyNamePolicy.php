<?php

declare(strict_types=1);

namespace Kaly\Mago\Internal;

use InvalidArgumentException;

/**
 * Consumer-owned property naming policy.
 *
 * Class-like names follow PHP's case-insensitive identity semantics. Property
 * names remain exact and case-sensitive, like PHP property declarations.
 *
 * @internal
 */
final class PropertyNamePolicy
{
    private const string PROPERTY_NAME = '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/';
    private const string CLASS_LIKE = '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*$/';

    /** @var array<string, string> */
    private readonly array $properties;

    /** @var array<string, true> */
    private readonly array $allowed;

    /**
     * @param array<string, string> $properties
     * @param list<string> $allowedProperties
     */
    public function __construct(array $properties, array $allowedProperties)
    {
        foreach ($properties as $property => $explanation) {
            if (!is_string($property) || preg_match(self::PROPERTY_NAME, $property) !== 1) {
                throw new InvalidArgumentException('Disallowed property names must be valid PHP property identifiers.');
            }
            if (!is_string($explanation) || trim($explanation) === '') {
                throw new InvalidArgumentException("Disallowed property `{$property}` needs an actionable explanation.");
            }
        }
        $this->properties = $properties;

        $allowed = [];
        foreach ($allowedProperties as $allowedProperty) {
            $parts = is_string($allowedProperty) ? explode('::$', $allowedProperty) : [];
            $classLike = count($parts) === 2 ? ltrim($parts[0], '\\') : '';
            if (count($parts) !== 2 || preg_match(self::CLASS_LIKE, $classLike) !== 1 || preg_match(self::PROPERTY_NAME, $parts[1]) !== 1) {
                throw new InvalidArgumentException('Allowed properties must use the declaring identity form `ClassLike::$property`.');
            }
            $allowed[self::key($classLike, $parts[1])] = true;
        }
        $this->allowed = $allowed;
    }

    public function isEmpty(): bool
    {
        return $this->properties === [];
    }

    public function explanation(string $property): ?string
    {
        return $this->properties[$property] ?? null;
    }

    public function allows(string $classLike, string $property): bool
    {
        return ($this->allowed[self::key($classLike, $property)] ?? null) === true;
    }

    private static function key(string $classLike, string $property): string
    {
        return strtolower(ltrim($classLike, '\\')) . "\0" . $property;
    }
}
