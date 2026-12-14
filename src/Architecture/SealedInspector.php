<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Kaly\Mago\Attribute\Sealed;
use Mago\Sdk\Analyzer\AfterAnalysisContext;
use Mago\Sdk\Analyzer\Codebase;
use Mago\Sdk\Analyzer\Metadata\AttributeMetadata;
use Mago\Sdk\Analyzer\Metadata\ClassLikeKind;
use Mago\Sdk\Analyzer\Metadata\ClassLikeMetadata;
use Mago\Sdk\Analyzer\Metadata\MetadataFlags;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\SourceLocation;

/**
 * Validates and enforces direct-descendant contracts declared with Sealed.
 *
 * Inheritance relationships come exclusively from Mago's merged codebase metadata.
 *
 * @internal
 * @mago-expect lint:cyclomatic-complexity — declaration validation branches on the supported metadata forms.
 * @mago-expect lint:kan-defect — the score follows those metadata forms, not a business workflow.
 */
final class SealedInspector
{
    public function enforce(AfterAnalysisContext $context): void
    {
        $sealed = $this->inspect($context->codebase);
        foreach ($sealed['invalid'] as $invalid) {
            $context->report(Level::Error, 'invalid-contract', Issue::at($invalid->message, $invalid->location));
        }
        foreach ($sealed['violations'] as $violation) {
            $context->report(Level::Error, 'sealed-violation', $violation);
        }
    }

    /**
     * @return array{invalid: list<InvalidRestriction>, violations: list<Issue>}
     */
    private function inspect(Codebase $codebase): array
    {
        $invalid = [];
        $declarations = $this->declarations($codebase, $invalid);
        if ($declarations === []) {
            return [
                'invalid' => $invalid,
                'violations' => [],
            ];
        }

        $this->validateDeclarations($codebase, $declarations, $invalid);

        return [
            'invalid' => $invalid,
            'violations' => $this->violations($codebase, $declarations),
        ];
    }

    /**
     * @param list<InvalidRestriction> $invalid
     * @return list<array{
     *     metadata: ClassLikeMetadata,
     *     attribute: AttributeMetadata,
     *     permitted: list<array{name: string, normalized: string, location: SourceLocation}>,
     *     permittedNormalized: array<string, true>,
     *     direct: list<string>
     * }>
     */
    private function declarations(Codebase $codebase, array &$invalid): array
    {
        $declarations = [];
        foreach ($this->classLikes($codebase) as $metadata) {
            $attribute = null;
            foreach ($metadata->attributes as $candidateAttribute) {
                if (self::isSealed($candidateAttribute)) {
                    $attribute = $candidateAttribute;
                    break;
                }
            }
            if ($attribute === null) {
                continue;
            }

            $permitted = [];
            $permittedNormalized = [];
            $malformed = false;
            foreach ($attribute->arguments as $argument) {
                $class = $argument->valueType?->getLiteralClassString();
                if ($argument->name !== null || !is_string($class) || $class === '') {
                    $invalid[] = new InvalidRestriction(
                        'Sealed arguments must be positional static class strings, normally written as `ClassName::class`.',
                        $argument->valueLocation ?? $argument->location,
                    );
                    $malformed = true;
                    continue;
                }

                $entry = [
                    'name' => $class,
                    'normalized' => strtolower($class),
                    'location' => $argument->valueLocation ?? $argument->location,
                ];
                $permitted[] = $entry;
                $permittedNormalized[$entry['normalized']] = true;
            }

            if ($metadata->kind !== ClassLikeKind::Class_ && $metadata->kind !== ClassLikeKind::Interface) {
                $invalid[] = new InvalidRestriction(
                    'Sealed can only declare direct inheritance contracts on classes and interfaces.',
                    $attribute->location,
                );
                continue;
            }
            if ($metadata->kind === ClassLikeKind::Class_ && $metadata->flags->contains(MetadataFlags::FINAL)) {
                $invalid[] = new InvalidRestriction(
                    "Sealed is redundant on final class `{$metadata->originalName}` because final already prevents every descendant.",
                    $attribute->location,
                );
                continue;
            }
            if ($malformed) {
                continue;
            }

            $declarations[] = [
                'metadata' => $metadata,
                'attribute' => $attribute,
                'permitted' => $permitted,
                'permittedNormalized' => $permittedNormalized,
                'direct' => [],
            ];
        }

        if ($declarations === []) {
            return [];
        }

        $sealedNames = [];
        foreach ($declarations as $declaration) {
            $sealedNames[] = $declaration['metadata']->name;
        }
        foreach ($codebase->getMultipleDirectClassDescendants($sealedNames) as $index => $direct) {
            $declarations[$index]['direct'] = $direct;
        }

        return $declarations;
    }

    /** @return iterable<ClassLikeMetadata> */
    private function classLikes(Codebase $codebase): iterable
    {
        foreach (array_chunk($codebase->getClassLikeNames(), 250) as $chunk) {
            foreach ($codebase->getMultipleClassLikes($chunk) as $metadata) {
                if ($metadata !== null) {
                    yield $metadata;
                }
            }
        }
    }

    /**
     * @param list<array{
     *     metadata: ClassLikeMetadata,
     *     attribute: AttributeMetadata,
     *     permitted: list<array{name: string, normalized: string, location: SourceLocation}>,
     *     permittedNormalized: array<string, true>,
     *     direct: list<string>
     * }> $declarations
     * @param list<InvalidRestriction> $invalid
     */
    private function validateDeclarations(Codebase $codebase, array &$declarations, array &$invalid): void
    {
        $permittedNames = [];
        foreach ($declarations as $declaration) {
            foreach ($declaration['permitted'] as $permitted) {
                $permittedNames[$permitted['normalized']] = $permitted['name'];
            }
        }
        if ($permittedNames === []) {
            return;
        }

        $permittedNameList = array_keys($permittedNames);
        $permittedMetadata = [];
        foreach ($codebase->getMultipleClassLikes($permittedNameList) as $index => $metadata) {
            $permittedMetadata[$permittedNameList[$index]] = $metadata;
            if ($metadata !== null) {
                $permittedMetadata[$metadata->name] = $metadata;
            }
        }

        foreach ($declarations as &$declaration) {
            $canonical = [];
            foreach ($declaration['permitted'] as $index => $permitted) {
                $metadata = $permittedMetadata[$permitted['normalized']] ?? null;
                if ($metadata === null) {
                    continue;
                }

                $declaration['permitted'][$index]['name'] = $metadata->originalName;
                $declaration['permitted'][$index]['normalized'] = $metadata->name;
                $canonical[$metadata->name] = true;
            }
            $declaration['permittedNormalized'] = $canonical;
        }
        unset($declaration);

        foreach ($declarations as $declaration) {
            $direct = [];
            foreach ($declaration['direct'] as $descendant) {
                $direct[strtolower($descendant)] = true;
            }

            foreach ($declaration['permitted'] as $permitted) {
                $metadata = $permittedMetadata[$permitted['normalized']] ?? null;
                if ($metadata === null) {
                    $invalid[] = new InvalidRestriction(
                        "Sealed permits unknown class-like `{$permitted['name']}`.",
                        $permitted['location'],
                    );
                    continue;
                }
                if (!array_key_exists($metadata->name, $direct)) {
                    $invalid[] = new InvalidRestriction(
                        "Sealed permission `{$metadata->originalName}` is not a direct descendant of `{$declaration['metadata']->originalName}`.",
                        $permitted['location'],
                    );
                }
            }
        }
    }

    /**
     * @param list<array{
     *     metadata: ClassLikeMetadata,
     *     attribute: AttributeMetadata,
     *     permitted: list<array{name: string, normalized: string, location: SourceLocation}>,
     *     permittedNormalized: array<string, true>,
     *     direct: list<string>
     * }> $declarations
     * @return list<Issue>
     */
    private function violations(Codebase $codebase, array $declarations): array
    {
        $descendantNames = [];
        foreach ($declarations as $declaration) {
            foreach ($declaration['direct'] as $descendant) {
                $descendantNames[strtolower($descendant)] = true;
            }
        }
        if ($descendantNames === []) {
            return [];
        }

        $descendantList = array_keys($descendantNames);
        $descendantMetadata = [];
        foreach ($codebase->getMultipleClassLikes($descendantList) as $index => $metadata) {
            if ($metadata !== null) {
                $descendantMetadata[$metadata->name] = $metadata;
            }
        }

        $violations = [];
        foreach ($declarations as $declaration) {
            $sealed = $declaration['metadata'];
            foreach ($declaration['direct'] as $descendant) {
                if (array_key_exists(strtolower($descendant), $declaration['permittedNormalized'])) {
                    continue;
                }

                $metadata = $descendantMetadata[strtolower($descendant)] ?? null;
                if ($metadata === null) {
                    continue;
                }

                $violations[] = $this->violation($sealed, $declaration['attribute'], $declaration['permitted'], $metadata);
            }
        }

        return $violations;
    }

    /**
     * @param list<array{name: string, normalized: string, location: SourceLocation}> $permitted
     */
    private function violation(
        ClassLikeMetadata $sealed,
        AttributeMetadata $attribute,
        array $permitted,
        ClassLikeMetadata $descendant,
    ): Issue {
        $verb = self::inheritanceVerb($sealed, $descendant);
        $kind = $sealed->kind === ClassLikeKind::Interface ? 'interface' : 'class';
        $issue = Issue::at(
            "`{$descendant->originalName}` may not directly {$verb} sealed {$kind} `{$sealed->originalName}`.",
            $descendant->nameLocation ?? $descendant->location,
            'This direct inheritance is not authorized',
        )->withSecondaryLocation($attribute->location, 'The sealed direct-descendant contract is declared here.');

        if ($permitted === []) {
            $issue = $issue->withNote('The Sealed contract permits no direct descendants.');
        } else {
            $names = [];
            foreach ($permitted as $entry) {
                $names[] = $entry['name'];
            }
            $issue = $issue->withNote(
                (count($names) === 1 ? 'Authorized direct descendant: ' : 'Authorized direct descendants: ') . implode(', ', $names),
            );
        }

        return $issue->withHelp(
            "Authorize this declaration in the Sealed attribute on `{$sealed->originalName}` or remove the direct inheritance.",
        );
    }

    private static function inheritanceVerb(ClassLikeMetadata $sealed, ClassLikeMetadata $descendant): string
    {
        if ($sealed->kind === ClassLikeKind::Class_) {
            return 'extend';
        }
        if ($descendant->kind === ClassLikeKind::Interface) {
            foreach ($descendant->directParentInterfaces as $parentInterface) {
                if (strcasecmp($parentInterface, $sealed->name) === 0) {
                    return 'extend';
                }
            }
        }

        return 'implement';
    }

    private static function isSealed(AttributeMetadata $attribute): bool
    {
        return strcasecmp(ltrim($attribute->name, '\\'), Sealed::class) === 0;
    }
}
