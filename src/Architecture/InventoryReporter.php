<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\Analyzer\AfterAnalysisContext;
use Mago\Sdk\Analyzer\FileAnalysis;
use Mago\Sdk\Analyzer\LifecycleContext;
use Mago\Sdk\Analyzer\Metadata\MemberIdentifier;
use Mago\Sdk\Analyzer\ProjectAnalysis;
use Mago\Sdk\Analyzer\SymbolReference;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\SourceLocation;
use Mago\Sdk\Span;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/**
 * Writes the deterministic architectural reference inventory.
 *
 * @internal
 * @mago-expect lint:too-many-methods — serialization, source categorization, and reference projection are separate grammar-shaped operations.
 * @mago-expect lint:cyclomatic-complexity — one branch per inventory source and symbol-reference form.
 * @mago-expect lint:excessive-parameter-list — an inventory record needs the call site, target, and access form together.
 * @mago-expect lint:kan-defect — the score follows those grammar forms, not a business workflow.
 */
final class InventoryReporter
{
    /** @var array<string, array<string, array<string, mixed>>> */
    private array $callSites = [];

    public function __construct(
        private readonly ArchitecturePolicy $policy,
        private readonly CallTargetResolver $callTargetResolver,
    ) {}

    private function reset(): void
    {
        $this->callSites = [];
    }

    private function scanInventoryFile(AfterAnalysisContext $context, FileAnalysis $analysis): void
    {
        $source = $analysis->getSourceFile();
        foreach ($source->getNodes() as $node) {
            if (
                $node->kind === NodeKind::MethodCall
                || $node->kind === NodeKind::NullSafeMethodCall
                || $node->kind === NodeKind::StaticMethodCall
            ) {
                foreach ($this->callTargetResolver->methodCallTargets($context, $source, $analysis, $node) as $target) {
                    $this->collectInventoryCall(
                        $context,
                        $source,
                        $node,
                        $target['class'],
                        $target['method'],
                        $this->inventoryAccessKind($node),
                    );
                }
                continue;
            }

            if ($node->kind === NodeKind::Instantiation) {
                foreach ($this->callTargetResolver->instantiationTargets($analysis, $node) as $target) {
                    $this->collectInventoryCall($context, $source, $node, $target['class'], $target['method'], 'constructor');
                }
                continue;
            }

            if ($node->kind !== NodeKind::MethodPartialApplication && $node->kind !== NodeKind::StaticMethodPartialApplication) {
                continue;
            }

            foreach ($this->callTargetResolver->partialApplicationTargets($context, $source, $analysis, $node) as $target) {
                $this->collectInventoryCall(
                    $context,
                    $source,
                    $node,
                    $target['class'],
                    $target['method'],
                    $this->inventoryAccessKind($node),
                );
            }
        }
    }

    private function inventoryAccessKind(Node $node): string
    {
        return match ($node->kind) {
            NodeKind::MethodCall => 'method-call',
            NodeKind::NullSafeMethodCall => 'null-safe-method-call',
            NodeKind::StaticMethodCall => 'static-method-call',
            NodeKind::MethodPartialApplication => 'first-class-method-reference',
            NodeKind::StaticMethodPartialApplication => 'first-class-static-method-reference',
            default => 'reference',
        };
    }

    private function collectInventoryCall(
        LifecycleContext $context,
        SourceFile $source,
        Node $node,
        string $class,
        string $method,
        string $kind,
    ): void {
        if ($this->policy->inventoryTargets === []) {
            return;
        }

        foreach ($this->policy->inventoryTargets as $target) {
            $resolution = $this->inventoryTargetResolution($context, $class, $method, $target);
            if ($resolution === null) {
                continue;
            }

            $lexical = LexicalCaller::source($source, $node);
            $record = [
                'kind' => $kind,
                'access' => str_starts_with($kind, 'first-class-') ? 'callable-acquisition' : 'invocation',
                'resolution' => $resolution,
                'caller' => [
                    'class' => $lexical['class'],
                    'function' => $lexical['function'],
                ],
                'location' => $this->nodeLocation($source, $node),
                'category' => $this->sourceCategory($source->path),
                'target' => [
                    'selected' => $target->class . '::' . $target->method,
                    'staticReceiver' => $class . '::' . $method,
                ],
            ];

            $targetKey = strtolower($target->class) . "\0" . strtolower($target->method);
            $recordKey = json_encode($record, JSON_THROW_ON_ERROR);
            $this->callSites[$targetKey][$recordKey] = $record;
        }
    }

    private function inventoryTargetResolution(LifecycleContext $context, string $class, string $method, InventoryTarget $target): ?string
    {
        if (strcasecmp($method, $target->method) !== 0) {
            return null;
        }
        if (strcasecmp($class, $target->class) === 0) {
            return 'resolved';
        }

        $declaration = $context->codebase->getDeclaringMethod($class, $method);
        $declaringClass = $declaration?->identifier->class;
        if (is_string($declaringClass) && strcasecmp($declaringClass, $target->class) === 0) {
            return 'resolved';
        }

        return $this->classHierarchyContains($context, $class, $target->class) ? 'potential-polymorphic-target' : null;
    }

    private function classHierarchyContains(LifecycleContext $context, string $class, string $ancestor): bool
    {
        $seen = [];
        $queue = [$class];
        while ($queue !== []) {
            $current = array_shift($queue);
            if ($current === '') {
                continue;
            }
            $key = strtolower($current);
            if (array_key_exists($key, $seen)) {
                continue;
            }
            $seen[$key] = true;
            if (strcasecmp($current, $ancestor) === 0) {
                return true;
            }

            $metadata = $context->codebase->getClassLike($current);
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
            ] as $parent) {
                if (is_string($parent) && $parent !== '') {
                    $queue[] = $parent;
                }
            }
        }

        return false;
    }

    /** @return array{file: string, offset: int, line: int, column: int} */
    private function nodeLocation(SourceFile $source, Node $node): array
    {
        $offset = $node->span->start;
        $prefix = substr($source->contents, 0, $offset);
        $line = substr_count($prefix, "\n") + 1;
        $lineStart = strrpos($prefix, "\n");
        $column = $offset - ($lineStart === false ? 0 : $lineStart + 1) + 1;

        return [
            'file' => $source->path,
            'offset' => $offset,
            'line' => $line,
            'column' => $column,
        ];
    }

    private function sourceCategory(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        foreach ($this->policy->sourceCategories as $category => $patterns) {
            foreach ($patterns as $pattern) {
                $pattern = str_replace('\\', '/', $pattern);
                if (strpbrk($pattern, '*?[') !== false) {
                    if (fnmatch($pattern, $path)) {
                        return $category;
                    }
                    continue;
                }
                if ($path === rtrim($pattern, '/') || str_starts_with($path, $pattern)) {
                    return $category;
                }
            }
        }

        return 'unclassified';
    }

    /**
     * @mago-expect lint:halstead — serializing the stable inventory schema is deliberately explicit.
     * @mago-expect analysis:mixed-array-access — the homogeneous record shape is constructed locally and serialized as JSON.
     */
    public function write(AfterAnalysisContext $context): void
    {
        $reportPath = $this->policy->inventoryReportPath;
        if ($reportPath === null) {
            return;
        }

        $this->reset();
        foreach ($context->analysis->files as $fileAnalysis) {
            $this->scanInventoryFile($context, $fileAnalysis);
        }

        $symbols = [];
        foreach ($this->policy->inventoryTargets as $target) {
            $targetKey = strtolower($target->class) . "\0" . strtolower($target->method);
            $callSites = array_values($this->callSites[$targetKey] ?? []);
            usort(
                $callSites,
                static fn(array $left, array $right): int => (
                    [
                        $left['location']['file'],
                        $left['location']['line'],
                        $left['location']['column'],
                        $left['kind'],
                        json_encode($left['caller'], JSON_THROW_ON_ERROR),
                    ] <=> [
                        $right['location']['file'],
                        $right['location']['line'],
                        $right['location']['column'],
                        $right['kind'],
                        json_encode($right['caller'], JSON_THROW_ON_ERROR),
                    ]
                ),
            );

            $references = [];
            if ($context->codebase->methodExists($target->class, $target->method)) {
                foreach ($context
                    ->analysis
                    ->references
                    ->getReferencesTo(new MemberIdentifier($target->class, $target->method)) as $reference) {
                    $references[] = $this->inventoryReference($context, $reference);
                }
            } else {
                $this->reportInvalidContract(
                    $context,
                    "Inventory target is unknown method `{$target->class}::{$target->method}()`.",
                    $this->configurationLocation($context->analysis),
                );
            }

            usort($references, static fn(array $left, array $right): int => strcmp(
                json_encode($left, JSON_THROW_ON_ERROR),
                json_encode($right, JSON_THROW_ON_ERROR),
            ));

            $callerClasses = [];
            $resolvedCallSites = 0;
            $potentialTargets = 0;
            $callableAcquisitions = 0;
            foreach ($callSites as $callSite) {
                if (is_string($callSite['caller']['class'])) {
                    $callerClasses[strtolower($callSite['caller']['class'])] = true;
                }
                if ($callSite['resolution'] === 'resolved') {
                    $resolvedCallSites++;
                }
                if ($callSite['resolution'] === 'potential-polymorphic-target') {
                    $potentialTargets++;
                }
                if ($callSite['access'] === 'callable-acquisition') {
                    $callableAcquisitions++;
                }
            }
            $referenceSources = [];
            foreach ($references as $reference) {
                $referenceSources[json_encode($reference['source'], JSON_THROW_ON_ERROR)] = true;
            }

            $symbols[] = [
                'symbol' => $target->class . '::' . $target->method,
                'callSites' => $callSites,
                'symbolReferences' => $references,
                'summary' => [
                    'distinctCallerClasses' => count($callerClasses),
                    'resolvedCallSites' => $resolvedCallSites,
                    'potentialPolymorphicTargets' => $potentialTargets,
                    'callableAcquisitions' => $callableAcquisitions,
                    'symbolReferenceEdges' => count($references),
                    'distinctSymbolReferenceSources' => count($referenceSources),
                ],
            ];
        }

        $report = [
            'schema' => 'kaly-mago/architectural-inventory@1',
            'coverage' => [
                'callSites' => 'statically-resolved-method-constructor-static-null-safe-and-first-class-access-forms',
                'resolvedCalls' => 'static-receiver-types-only',
                'potentialPolymorphicTargets' => 'marked-explicitly',
                'dynamicCalls' => 'not-analyzed',
                'arrayStringCallables' => 'not-analyzed',
                'symbolReferences' => 'dependency-graph-edges-not-source-occurrences',
                'unresolvedReferences' => 'unknown',
                'sourcePackage' => 'unavailable',
            ],
            'symbols' => $symbols,
        ];

        $path = $reportPath;
        if (!str_starts_with($path, '/') && !preg_match('~^[A-Za-z]:[\\\\/]~', $path)) {
            $path = rtrim((string) getcwd(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $path;
        }
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }
        file_put_contents($path, json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /** @return array<string, mixed> */
    private function inventoryReference(AfterAnalysisContext $context, SymbolReference $reference): array
    {
        $source = [];
        $symbol = $reference->source->symbol;
        if ($symbol instanceof MemberIdentifier) {
            $method = $context->codebase->getDeclaringMethod($symbol->class, $symbol->member);
            $source = [
                'type' => $method === null ? 'member' : 'method',
                'class' => $method === null ? $symbol->class : $method->identifier->class,
                'method' => $method === null ? $symbol->member : $method->originalName,
            ];
            if ($method !== null) {
                $source['declaration'] = $this->sourceLocation($context->analysis, $method->location);
            }
        } elseif (is_string($symbol)) {
            $function = $context->codebase->getFunction($symbol);
            $source = [
                'type' => $function === null ? 'symbol' : 'function',
                'name' => $function === null ? $symbol : $function->originalName,
            ];
            if ($function !== null) {
                $source['declaration'] = $this->sourceLocation($context->analysis, $function->location);
            }
        } elseif ($reference->source->file !== null) {
            $source = [
                'type' => 'file',
                'file' => $reference->source->file,
            ];
        }

        $categoryFile = $source['declaration']['file'] ?? $source['file'] ?? null;

        return [
            'kind' => strtolower($reference->kind->name),
            'source' => $source,
            'category' => is_string($categoryFile) ? $this->sourceCategory($categoryFile) : 'unclassified',
        ];
    }

    /** @return array{file: string, offset: int, line?: int} */
    private function sourceLocation(ProjectAnalysis $analysis, SourceLocation $location): array
    {
        $fileName = $location->file ?? '<unknown>';
        $result = [
            'file' => $fileName,
            'offset' => $location->span->start,
        ];
        $file = $location->file === null ? null : $analysis->getFile($location->file);
        if ($file === null) {
            return $result;
        }

        $contents = $file->getSourceFile()->contents;
        $result['line'] = substr_count(substr($contents, 0, $location->span->start), "\n") + 1;

        return $result;
    }

    private function reportInvalidContract(AfterAnalysisContext $context, string $message, SourceLocation $location): void
    {
        $context->report(Level::Error, 'invalid-contract', Issue::at($message, $location));
    }

    private function configurationLocation(ProjectAnalysis $analysis): SourceLocation
    {
        $file = $analysis->files[0]->file ?? '.mago/worker.php';

        return new SourceLocation($file, new Span(0, 0));
    }
}
