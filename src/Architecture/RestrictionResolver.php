<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Kaly\Mago\Attribute\RestrictedTo;
use Mago\Sdk\Analyzer\Codebase;
use Mago\Sdk\Analyzer\Metadata\AttributeMetadata;
use Mago\Sdk\Analyzer\Metadata\FunctionLikeMetadata;
use Mago\Sdk\Analyzer\Type\Visibility;

/**
 * Resolves local and external restrictions into one effective contract.
 *
 * @internal
 * @mago-expect lint:cyclomatic-complexity — hierarchy traversal and attribute forms each branch on metadata shape.
 * @mago-expect lint:kan-defect — the score follows those metadata forms, not a business workflow.
 */
final class RestrictionResolver
{
    /** @var array<string, array{restrictions: list<Restriction>, invalid: list<InvalidRestriction>}> */
    private array $cache = [];

    /** @param list<RestrictedCall> $externalRestrictions */
    public function __construct(
        private readonly array $externalRestrictions,
    ) {}

    public function clear(): void
    {
        $this->cache = [];
    }

    /**
     * @return array{restrictions: list<Restriction>, invalid: list<InvalidRestriction>}
     */
    public function forMethod(Codebase $codebase, string $class, string $method): array
    {
        $key = strtolower($class) . "\0" . strtolower($method);
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        $restrictions = [];
        $invalid = [];
        $candidates = $this->hierarchyCandidates($codebase, $class);
        $rootDeclaration = $codebase->getDeclaringMethod($class, $method);
        $rootDeclarationKey = $rootDeclaration?->identifier->class === null
            ? null
            : strtolower($rootDeclaration->identifier->class) . "\0" . strtolower($rootDeclaration->identifier->name);
        $declarations = [];
        $declarationCandidates = [];
        foreach ($candidates as $candidate) {
            $declaration = $codebase->getDeclaringMethod($candidate, $method);
            if ($declaration === null || $declaration->identifier->class === null) {
                continue;
            }

            $declarationKey = strtolower($declaration->identifier->class) . "\0" . strtolower($declaration->identifier->name);
            $declarations[$declarationKey] = $declaration;
            $declarationCandidates[$declarationKey][] = $candidate;
        }

        foreach ($declarations as $declarationKey => $declaration) {
            if ($declaration->visibility === Visibility::Private && $declarationKey !== $rootDeclarationKey) {
                continue;
            }

            $scan = $this->scanAttributes($declaration);
            foreach ($scan['restrictions'] as $restriction) {
                $restrictions[] = $restriction;
            }
            foreach ($scan['invalid'] as $invalidRestriction) {
                $invalid[] = $invalidRestriction;
            }
        }

        foreach ($this->externalRestrictionsFor($declarations, $declarationCandidates, $rootDeclarationKey, $method) as $restriction) {
            $restrictions[] = $restriction;
        }

        return $this->cache[$key] = [
            'restrictions' => $restrictions,
            'invalid' => $invalid,
        ];
    }

    /**
     * @param array<string, FunctionLikeMetadata> $declarations
     * @param array<string, list<string>> $declarationCandidates
     * @return list<Restriction>
     */
    private function externalRestrictionsFor(
        array $declarations,
        array $declarationCandidates,
        ?string $rootDeclarationKey,
        string $method,
    ): array {
        $restrictions = [];
        foreach ($this->externalRestrictions as $externalRestriction) {
            foreach ($declarations as $declarationKey => $declaration) {
                if ($declaration->visibility === Visibility::Private && $declarationKey !== $rootDeclarationKey) {
                    continue;
                }
                if (!$this->externalRestrictionMatches(
                    $declarationCandidates[$declarationKey] ?? [],
                    $declaration,
                    $method,
                    $externalRestriction,
                )) {
                    continue;
                }

                $restrictions[] = new Restriction(
                    $externalRestriction->allowedCallers,
                    "external declaration for {$externalRestriction->class}::{$externalRestriction->method}()",
                    null,
                    $externalRestriction->reason,
                );
                break;
            }
        }

        return $restrictions;
    }

    /** @param list<string> $candidates */
    private function externalRestrictionMatches(
        array $candidates,
        FunctionLikeMetadata $declaration,
        string $visibleMethod,
        RestrictedCall $externalRestriction,
    ): bool {
        if (strcasecmp($externalRestriction->method, $visibleMethod) === 0) {
            foreach ($candidates as $candidate) {
                if (strcasecmp($candidate, $externalRestriction->class) === 0) {
                    return true;
                }
            }
        }

        $declarationClass = $declaration->identifier->class;

        return (
            $declarationClass !== null
            && strcasecmp($declarationClass, $externalRestriction->class) === 0
            && strcasecmp($declaration->identifier->name, $externalRestriction->method) === 0
        );
    }

    /**
     * Extracts restrictions from one declaration without applying hierarchy or external declarations.
     *
     * @return array{restrictions: list<Restriction>, invalid: list<InvalidRestriction>}
     */
    public function scanAttributes(FunctionLikeMetadata $declaration): array
    {
        $restrictions = [];
        $invalid = [];
        foreach ($declaration->attributes as $attribute) {
            if (!$this->isRestrictedTo($attribute)) {
                continue;
            }

            $callers = [];
            $valid = true;
            foreach ($attribute->arguments as $argument) {
                $caller = $argument->valueType?->getLiteralClassString();
                if ($argument->name !== null || !is_string($caller) || $caller === '') {
                    $invalid[] = new InvalidRestriction(
                        'RestrictedTo arguments must be positional static class strings, normally written as `ClassName::class`.',
                        $argument->valueLocation ?? $argument->location,
                    );
                    $valid = false;
                    continue;
                }

                $callers[] = $caller;
            }

            if (!$valid) {
                continue;
            }

            $declaringClass = $declaration->identifier->class ?? 'unknown-class';
            $restrictions[] = new Restriction(
                array_values($callers),
                "{$declaringClass}::{$declaration->originalName}()",
                $attribute->location,
            );
        }

        return [
            'restrictions' => $restrictions,
            'invalid' => $invalid,
        ];
    }

    /** @return list<string> */
    private function hierarchyCandidates(Codebase $codebase, string $class): array
    {
        $candidates = [];
        $queue = [$class];
        while ($queue !== []) {
            $current = array_shift($queue);
            if ($current === '') {
                continue;
            }
            $key = strtolower($current);
            if (array_key_exists($key, $candidates)) {
                continue;
            }
            $candidates[$key] = $current;

            $metadata = $codebase->getClassLike($current);
            if ($metadata === null) {
                continue;
            }
            foreach ([
                $metadata->directParentClass,
                ...$metadata->directParentInterfaces,
                ...$metadata->parentInterfaces,
                ...$metadata->parentClasses,
                ...$metadata->usedTraits,
                ...$metadata->requiredExtends,
                ...$metadata->requiredImplements,
            ] as $ancestor) {
                if (is_string($ancestor) && $ancestor !== '') {
                    $queue[] = $ancestor;
                }
            }
        }

        return array_values($candidates);
    }

    private function isRestrictedTo(AttributeMetadata $attribute): bool
    {
        return strcasecmp(ltrim($attribute->name, '\\'), RestrictedTo::class) === 0;
    }
}
