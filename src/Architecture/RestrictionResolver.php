<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Kaly\Mago\Attribute\RestrictedTo;
use Mago\Sdk\Analyzer\Codebase;
use Mago\Sdk\Analyzer\Metadata\ClassLikeKind;
use Mago\Sdk\Analyzer\Metadata\MethodFields;
use Mago\Sdk\Analyzer\Type\Visibility;
use Mago\Sdk\SourceLocation;

/**
 * Resolves architectural declarations to native semantic method declarations.
 *
 * Receiver-specific methods are deliberately unsupported: Mago's reference
 * graph identifies canonical declarations, not the class syntactically named at
 * each call site.
 *
 * @internal
 * @mago-expect lint:cyclomatic-complexity — declaration validation branches on the supported metadata forms.
 * @mago-expect lint:kan-defect — the score follows those metadata forms, not a business workflow.
 */
final class RestrictionResolver
{
    /** @param list<RestrictedCall> $externalRestrictions */
    public function __construct(
        private readonly array $externalRestrictions,
    ) {}

    /**
     * @return array{
     *     targets: array<string, array{class: string, method: string, restrictions: list<Restriction>}>,
     *     invalid: list<InvalidRestriction>
     * }
     */
    public function resolve(Codebase $codebase, SourceLocation $configurationLocation): array
    {
        $targets = [];
        $invalid = [];

        $methods = $codebase->findMethods(
            withAnyAttribute: [RestrictedTo::class],
            fields: MethodFields::NAMES | MethodFields::LOCATIONS | MethodFields::ATTRIBUTES | MethodFields::METHOD_DETAILS,
        );
        $seenDeclarations = [];
        foreach ($methods as $method) {
            $declaringClass = $method->identifier->class;
            if ($declaringClass === null) {
                continue;
            }
            $declarationKey = self::key($declaringClass, $method->identifier->name);
            if (array_key_exists($declarationKey, $seenDeclarations)) {
                continue;
            }
            $seenDeclarations[$declarationKey] = true;

            $declaringClass = $this->originalClassName($codebase, $declaringClass);
            $methodName = $method->originalName ?? $method->identifier->name;
            $scan = (new RestrictedToAttributeParser())->parse($method->attributes ?? [], $declaringClass, $methodName);
            foreach ($scan['invalid'] as $invalidRestriction) {
                $invalid[] = $invalidRestriction;
            }
            foreach ($scan['restrictions'] as $restriction) {
                $this->validateAllowedCallers($codebase, $restriction, $invalid);
                $this->addRestrictionTargets($codebase, $targets, $declaringClass, $methodName, $restriction);
            }
        }

        foreach ($this->externalRestrictions as $externalRestriction) {
            $resolution = $this->resolveConfiguredTarget(
                $codebase,
                $externalRestriction->class,
                $externalRestriction->method,
                excludeAmbiguousPrivateHomonyms: true,
            );
            if ($resolution['error'] !== null) {
                $invalid[] = new InvalidRestriction($resolution['error'], $configurationLocation);
                continue;
            }

            foreach ($externalRestriction->allowedCallers as $caller) {
                if ($codebase->classLikeExists($caller)) {
                    continue;
                }
                $invalid[] = new InvalidRestriction(
                    "External restriction authorizes unknown class-like `{$caller}`.",
                    $configurationLocation,
                );
            }

            $this->addResolvedTargets(
                $targets,
                $resolution['targets'],
                new Restriction(
                    $externalRestriction->allowedCallers,
                    "external declaration for {$externalRestriction->class}::{$externalRestriction->method}()",
                    null,
                    $externalRestriction->reason,
                ),
            );
        }

        return [
            'targets' => $targets,
            'invalid' => $invalid,
        ];
    }

    /**
     * Resolves a configured method only when it names the declaration itself.
     *
     * @return array{
     *     targets: list<array{class: string, method: string}>,
     *     error: string|null
     * }
     */
    public function resolveConfiguredTarget(
        Codebase $codebase,
        string $class,
        string $method,
        string $targetDescription = 'External restriction',
        bool $excludeAmbiguousPrivateHomonyms = false,
    ): array {
        if (!$codebase->classLikeExists($class)) {
            return [
                'targets' => [],
                'error' => "{$targetDescription} targets unknown class-like `{$class}`.",
            ];
        }

        $metadata = $codebase->getDeclaringMethod($class, $method);
        if ($metadata === null || $metadata->identifier->class === null) {
            return [
                'targets' => [],
                'error' => "{$targetDescription} targets unknown method `{$class}::{$method}()`.",
            ];
        }

        $declaringClass = $metadata->identifier->class;
        if (strcasecmp($declaringClass, $class) !== 0) {
            $declaration = $this->originalClassName($codebase, $declaringClass) . '::' . $metadata->originalName . '()';

            return [
                'targets' => [],
                'error' => "{$targetDescription} target `{$class}::{$method}()` is receiver-specific and resolves to `{$declaration}`; configure that declaration instead.",
            ];
        }

        return [
            'targets' => $this->targetsForDeclaration(
                $codebase,
                $declaringClass,
                $metadata->originalName,
                $excludeAmbiguousPrivateHomonyms,
            ),
            'error' => null,
        ];
    }

    /**
     * Returns the declaration and, for non-private class/interface methods,
     * the native overriding or implementing declarations to which its contract applies.
     * Access enforcement can omit private declarations with descendant homonyms
     * because canonical reference edges cannot distinguish parent-scope access from
     * explicit child access. Inventory consumers keep the canonical declaration.
     *
     * @return list<array{class: string, method: string}>
     */
    public function targetsForDeclaration(
        Codebase $codebase,
        string $class,
        string $method,
        bool $excludeAmbiguousPrivateHomonyms = false,
    ): array {
        $metadata = $codebase->getMethod($class, $method);
        $declaringClass = $metadata?->identifier->class ?? $class;
        $methodName = $metadata?->originalName ?? $method;
        $declarations = [
            self::key($declaringClass, $methodName) => [
                'class' => $this->originalClassName($codebase, $declaringClass),
                'method' => $methodName,
            ],
        ];

        $classMetadata = $codebase->getClassLike($declaringClass);
        if ($classMetadata?->kind === ClassLikeKind::Trait) {
            return array_values($declarations);
        }

        $descendantMethods = $codebase->findMethods(
            descendantsOf: $declaringClass,
            name: $methodName,
            fields: MethodFields::NAMES | MethodFields::METHOD_DETAILS,
        );
        if ($metadata?->visibility === Visibility::Private) {
            if ($excludeAmbiguousPrivateHomonyms) {
                foreach ($descendantMethods as $homonym) {
                    if ($homonym->identifier->class !== null) {
                        return [];
                    }
                }
            }

            return array_values($declarations);
        }

        $targetIsInterface = $classMetadata?->kind === ClassLikeKind::Interface;
        foreach ($descendantMethods as $implementation) {
            if ($implementation->identifier->class === null) {
                continue;
            }
            $implementationClass = $implementation->identifier->class;
            $isConstructor = strcasecmp($implementation->identifier->name, '__construct') === 0;
            if ($implementation->visibility === Visibility::Private && !$isConstructor) {
                continue;
            }
            if ($targetIsInterface && !in_array(strtolower($declaringClass), $codebase->getClassAncestors($implementationClass), true)) {
                continue;
            }
            $implementationMethod = $implementation->originalName ?? $implementation->identifier->name;
            $declarations[self::key($implementationClass, $implementationMethod)] = [
                'class' => $this->originalClassName($codebase, $implementationClass),
                'method' => $implementationMethod,
            ];
        }

        return array_values($declarations);
    }

    /**
     * @param array<string, array{class: string, method: string, restrictions: list<Restriction>}> $targets
     */
    private function addRestrictionTargets(
        Codebase $codebase,
        array &$targets,
        string $class,
        string $method,
        Restriction $restriction,
    ): void {
        $this->addResolvedTargets(
            $targets,
            $this->targetsForDeclaration($codebase, $class, $method, excludeAmbiguousPrivateHomonyms: true),
            $restriction,
        );
    }

    /**
     * @param array<string, array{class: string, method: string, restrictions: list<Restriction>}> $targets
     * @param list<array{class: string, method: string}> $declarations
     */
    private function addResolvedTargets(array &$targets, array $declarations, Restriction $restriction): void
    {
        foreach ($declarations as $declaration) {
            $key = self::key($declaration['class'], $declaration['method']);
            if (!array_key_exists($key, $targets)) {
                $targets[$key] = [
                    'class' => $declaration['class'],
                    'method' => $declaration['method'],
                    'restrictions' => [],
                ];
            }
            $targets[$key]['restrictions'][] = $restriction;
        }
    }

    /** @param list<InvalidRestriction> $invalid */
    private function validateAllowedCallers(Codebase $codebase, Restriction $restriction, array &$invalid): void
    {
        foreach ($restriction->allowedCallers as $caller) {
            if ($codebase->classLikeExists($caller)) {
                continue;
            }

            $invalid[] = new InvalidRestriction(
                "RestrictedTo authorizes unknown class-like `{$caller}`.",
                $restriction->location ?? throw new \LogicException('A local restriction requires a declaration location.'),
            );
        }
    }

    private function originalClassName(Codebase $codebase, string $class): string
    {
        return $codebase->getClassLike($class)?->originalName ?? $class;
    }

    private static function key(string $class, string $method): string
    {
        return strtolower($class) . "\0" . strtolower($method);
    }
}
