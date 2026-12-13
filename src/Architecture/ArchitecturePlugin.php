<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Kaly\Mago\Attribute\RestrictedTo;
use Mago\Sdk\Analyzer\AfterAnalysisContext;
use Mago\Sdk\Analyzer\AfterAnalysisHook;
use Mago\Sdk\Analyzer\BeforeAnalysisContext;
use Mago\Sdk\Analyzer\BeforeAnalysisHook;
use Mago\Sdk\Analyzer\FileAnalysis;
use Mago\Sdk\Analyzer\FileAnalysisRequirement;
use Mago\Sdk\Analyzer\InitializationContext;
use Mago\Sdk\Analyzer\InitializationHook;
use Mago\Sdk\Analyzer\LifecycleContext;
use Mago\Sdk\Analyzer\Metadata\MemberIdentifier;
use Mago\Sdk\Analyzer\Metadata\MethodFields;
use Mago\Sdk\Analyzer\NodeAnalysisContext;
use Mago\Sdk\Analyzer\NodeAnalysisHook;
use Mago\Sdk\Analyzer\Plugin;
use Mago\Sdk\Analyzer\PluginDefinition;
use Mago\Sdk\Analyzer\PluginRegistry;
use Mago\Sdk\Analyzer\ProjectAnalysis;
use Mago\Sdk\Analyzer\SymbolReference;
use Mago\Sdk\Analyzer\Type;
use Mago\Sdk\Analyzer\Type\NamedObjectType;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\SourceLocation;
use Mago\Sdk\Span;
use Mago\Sdk\Syntax\CallExpression;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/**
 * Enforces Kaly architectural contracts using Mago's analyzed syntax and metadata.
 *
 * @mago-expect lint:too-many-methods — one small hook method per analyzed call form.
 * @mago-expect lint:cyclomatic-complexity — one branch per call form, contract source, and inventory source kind.
 * @mago-expect lint:kan-defect — the score follows those grammar forms, not a business workflow.
 * @mago-expect lint:excessive-parameter-list — enforcement needs the call site, target, and access form together.
 */
final class ArchitecturePlugin implements Plugin, InitializationHook, BeforeAnalysisHook, NodeAnalysisHook, AfterAnalysisHook
{
    private readonly RestrictionResolver $restrictionResolver;

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $inventoryCallSites = [];

    /** @var array<string, array{source: SourceFile, nodes: list<Node>}> */
    private array $lexicalClassIndexes = [];

    public function __construct(
        private readonly ArchitecturePolicy $policy = new ArchitecturePolicy(),
    ) {
        $this->restrictionResolver = new RestrictionResolver($policy->restrictedCalls);
    }

    public function getDefinition(): PluginDefinition
    {
        return new PluginDefinition('kaly', 'Kaly Architecture', 'Enforces explicit architectural contracts');
    }

    public function register(PluginRegistry $registry): void
    {
        $registry->registerInitializationHook($this);
        $registry->registerBeforeAnalysisHook($this);
        $registry->registerNodeAnalysisHook($this);
        $registry->registerAfterAnalysisHook($this);
    }

    public function initialize(InitializationContext $context): void
    {
        $context->addStub('kaly-mago-architectural-attributes.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Kaly\Mago\Attribute;

            #[\Attribute(\Attribute::TARGET_METHOD)]
            final class RestrictedTo
            {
                public function __construct(string ...$classes) {}
            }
            PHP);
    }

    public function beforeAnalysis(BeforeAnalysisContext $context): void
    {
        $this->restrictionResolver->clear();
        $this->inventoryCallSites = [];
        $this->lexicalClassIndexes = [];
    }

    public function getRequirements(): array
    {
        return [
            FileAnalysisRequirement::TargetSubtree,
            FileAnalysisRequirement::SourceText,
        ];
    }

    /** @return non-empty-list<NodeKind> */
    public function getTargets(): array
    {
        return [
            NodeKind::MethodCall,
            NodeKind::NullSafeMethodCall,
            NodeKind::StaticMethodCall,
            NodeKind::Instantiation,
            NodeKind::MethodPartialApplication,
            NodeKind::StaticMethodPartialApplication,
        ];
    }

    public function analyze(NodeAnalysisContext $context): void
    {
        $source = $context->source;
        $node = $context->node;
        match ($node->kind) {
            NodeKind::MethodCall, NodeKind::NullSafeMethodCall, NodeKind::StaticMethodCall => $this->analyzeMethodCall(
                $context,
                $source,
                $node,
            ),
            NodeKind::Instantiation => $this->analyzeInstantiation($context, $source, $node),
            NodeKind::MethodPartialApplication, NodeKind::StaticMethodPartialApplication => $this->analyzePartialApplication(
                $context,
                $source,
                $node,
            ),
            default => null,
        };
    }

    public function afterAnalysis(AfterAnalysisContext $context): void
    {
        $this->validateLocalDeclarations($context);
        $this->validateExternalDeclarations($context);
        $this->writeInventory($context);
    }

    private function analyzeMethodCall(NodeAnalysisContext $context, SourceFile $source, Node $node): void
    {
        foreach ($this->methodCallTargets($context, $source, $context->analysis, $node) as $target) {
            $this->enforceRestrictions($context, $source, $node, $target['class'], $target['method'], false);
        }
    }

    private function analyzeInstantiation(NodeAnalysisContext $context, SourceFile $source, Node $node): void
    {
        foreach ($this->instantiationTargets($context->analysis, $node) as $target) {
            $this->enforceRestrictions($context, $source, $node, $target['class'], $target['method'], false);
        }
    }

    private function analyzePartialApplication(NodeAnalysisContext $context, SourceFile $source, Node $node): void
    {
        foreach ($this->partialApplicationTargets($context, $source, $context->analysis, $node) as $target) {
            $this->enforceRestrictions($context, $source, $node, $target['class'], $target['method'], true);
        }
    }

    /**
     * @return list<array{class: string, method: string}>
     */
    private function methodCallTargets(LifecycleContext $context, SourceFile $source, FileAnalysis $analysis, Node $node): array
    {
        $call = CallExpression::fromNode($source, $node);
        $method = $call->getName($source);
        if ($method === null) {
            return [];
        }

        $classes = $call->isStaticMethod()
            ? $this->staticClassNames($context, $source, $call->callee)
            : $this->objectNames($call->receiver === null ? null : $analysis->getExpressionType($call->receiver));

        return array_map(static fn(string $class): array => ['class' => $class, 'method' => $method], $classes);
    }

    /**
     * @return list<array{class: string, method: string}>
     */
    private function instantiationTargets(FileAnalysis $analysis, Node $node): array
    {
        return array_map(static fn(string $class): array => [
            'class' => $class,
            'method' => '__construct',
        ], $this->objectNames($analysis->getExpressionType($node)));
    }

    /**
     * @return list<array{class: string, method: string}>
     */
    private function partialApplicationTargets(LifecycleContext $context, SourceFile $source, FileAnalysis $analysis, Node $node): array
    {
        $children = $source->getChildren($node);
        $receiver = $children[0] ?? null;
        $member = $children[1] ?? null;
        if ($receiver === null || $member === null) {
            return [];
        }

        $method = $this->memberName($source, $member);
        if ($method === null) {
            return [];
        }

        $classes = $node->kind === NodeKind::StaticMethodPartialApplication
            ? $this->staticClassNames($context, $source, $receiver)
            : $this->objectNames($analysis->getExpressionType($receiver));

        return array_map(static fn(string $class): array => ['class' => $class, 'method' => $method], $classes);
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
                foreach ($this->methodCallTargets($context, $source, $analysis, $node) as $target) {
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
                foreach ($this->instantiationTargets($analysis, $node) as $target) {
                    $this->collectInventoryCall($context, $source, $node, $target['class'], $target['method'], 'constructor');
                }
                continue;
            }

            if ($node->kind !== NodeKind::MethodPartialApplication && $node->kind !== NodeKind::StaticMethodPartialApplication) {
                continue;
            }

            foreach ($this->partialApplicationTargets($context, $source, $analysis, $node) as $target) {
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
            $this->inventoryCallSites[$targetKey][$recordKey] = $record;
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

    private function enforceRestrictions(
        NodeAnalysisContext $context,
        SourceFile $source,
        Node $node,
        string $class,
        string $method,
        bool $referenceOnly,
    ): void {
        $scan = $this->restrictionResolver->forMethod($context->codebase, $class, $method);
        $restrictions = $scan['restrictions'];
        if ($restrictions === []) {
            return;
        }

        $caller = $this->callerClass($context, $node);
        $allowed = Restriction::effectiveAllowedCallers($restrictions);
        if ($caller !== null && in_array(strtolower($caller), $allowed, true)) {
            return;
        }

        $callerLabel = $caller ?? '<no class>';
        $action = $referenceOnly ? 'referenced' : 'used';
        $issue = Issue::new("{$class}::{$method}() cannot be {$action} from {$callerLabel}.", $node->span);

        if ($allowed === []) {
            $issue = $issue->withNote('The effective contract authorizes no PHP caller.');
        } else {
            $displayNames = [];
            foreach ($restrictions as $restriction) {
                foreach ($restriction->allowedCallers as $allowedCaller) {
                    $normalized = strtolower($allowedCaller);
                    if (in_array($normalized, $allowed, true)) {
                        $displayNames[$normalized] = $allowedCaller;
                    }
                }
            }
            $issue = $issue->withNote(
                (count($displayNames) === 1 ? 'Authorized caller: ' : 'Authorized callers: ') . implode(', ', array_values($displayNames)),
            );
        }

        $reasons = [];
        foreach ($restrictions as $restriction) {
            if ($restriction->reason !== null && $restriction->reason !== '') {
                $reasons[$restriction->reason] = true;
            }
        }
        foreach (array_keys($reasons) as $reason) {
            $issue = $issue->withNote('Reason: ' . $reason);
        }

        $context->report(Level::Error, 'restricted-access', $issue);
    }

    /** @return list<string> */
    private function objectNames(?Type $type): array
    {
        if ($type === null) {
            return [];
        }

        $names = [];
        foreach ($type->atomicTypes as $atomicType) {
            $this->collectObjectNames($atomicType, $names);
        }

        return array_values($names);
    }

    /** @param array<string, string> $names */
    private function collectObjectNames(Type\AtomicType $atomicType, array &$names): void
    {
        if (!$atomicType instanceof NamedObjectType) {
            return;
        }

        $names[strtolower($atomicType->name)] = $atomicType->name;
        foreach ($atomicType->intersections ?? [] as $intersection) {
            $this->collectObjectNames($intersection, $names);
        }
    }

    private function lexicalClassName(LifecycleContext $context, SourceFile $source, Node $node): ?string
    {
        $classNode = $this->lexicalClassNode($context, $source, $node);
        if ($classNode === null || $classNode->kind === NodeKind::AnonymousClass) {
            return null;
        }

        $declarationSource = $context instanceof NodeAnalysisContext ? $context->analysis->getSourceFile() : $source;

        return $this->classLikeName($declarationSource, $classNode);
    }

    private function lexicalClassNode(LifecycleContext $context, SourceFile $source, Node $node): ?Node
    {
        if ($context instanceof NodeAnalysisContext) {
            return $this->callerClassNode($context, $node);
        }

        foreach ($source->getAncestors($node) as $ancestor) {
            if (
                $ancestor->kind === NodeKind::Class_
                || $ancestor->kind === NodeKind::AnonymousClass
                || $ancestor->kind === NodeKind::Trait
                || $ancestor->kind === NodeKind::Enum
                || $ancestor->kind === NodeKind::Interface
            ) {
                return $ancestor;
            }
        }

        return null;
    }

    private function callerClass(NodeAnalysisContext $context, Node $node): ?string
    {
        $classNode = $this->callerClassNode($context, $node);
        if ($classNode === null || $classNode->kind === NodeKind::AnonymousClass) {
            return null;
        }

        return $this->classLikeName($context->analysis->getSourceFile(), $classNode);
    }

    private function callerClassNode(NodeAnalysisContext $context, Node $node): ?Node
    {
        $source = $context->analysis->getSourceFile();
        $index = $this->lexicalClassIndexes[$source->path] ?? null;
        if ($index === null || $index['source'] !== $source) {
            $classNodes = [];
            foreach ($source->getNodes() as $candidate) {
                if (
                    $candidate->kind === NodeKind::Class_
                    || $candidate->kind === NodeKind::AnonymousClass
                    || $candidate->kind === NodeKind::Trait
                    || $candidate->kind === NodeKind::Enum
                    || $candidate->kind === NodeKind::Interface
                ) {
                    $classNodes[] = $candidate;
                }
            }
            $index = [
                'source' => $source,
                'nodes' => $classNodes,
            ];
            $this->lexicalClassIndexes[$source->path] = $index;
        }
        $classNodes = $index['nodes'];

        $innermost = null;
        $offset = $node->span->start;
        foreach ($classNodes as $candidate) {
            if ($candidate->span->start > $offset || $candidate->span->end < $offset) {
                continue;
            }
            if ($innermost === null || $candidate->span->start > $innermost->span->start) {
                $innermost = $candidate;
            }
        }

        return $innermost;
    }

    private function classLikeName(SourceFile $source, Node $classNode): ?string
    {
        foreach ($source->getChildren($classNode) as $child) {
            if ($child->kind !== NodeKind::LocalIdentifier && $child->kind !== NodeKind::Identifier) {
                continue;
            }

            $resolved = $source->getResolvedName($child);

            return $resolved === null ? $source->getText($child) : $resolved->name;
        }

        return null;
    }

    /** @return list<string> */
    private function staticClassNames(LifecycleContext $context, SourceFile $source, Node $node): array
    {
        $text = strtolower(trim($source->getText($node)));
        if ($text === 'self' || $text === 'static') {
            $caller = $this->lexicalClassName($context, $source, $node);

            return $caller === null ? [] : [$caller];
        }
        if ($text === 'parent') {
            $classNode = $this->lexicalClassNode($context, $source, $node);
            if ($classNode === null) {
                return [];
            }

            $declarationSource = $context instanceof NodeAnalysisContext ? $context->analysis->getSourceFile() : $source;
            if ($classNode->kind === NodeKind::AnonymousClass) {
                $parent = $this->anonymousParentClassName($declarationSource, $classNode);

                return $parent === null ? [] : [$parent];
            }

            $caller = $this->classLikeName($declarationSource, $classNode);
            $parent = $caller === null ? null : $context->codebase->getClassLike($caller)?->directParentClass;

            return $parent === null ? [] : [$parent];
        }

        $resolved = $source->getResolvedName($node);
        if ($resolved !== null) {
            return [$resolved->name];
        }

        $resolvedNames = $source->getResolvedNames($node);

        return $resolvedNames === [] ? [] : [$resolvedNames[0]->name];
    }

    private function anonymousParentClassName(SourceFile $source, Node $classNode): ?string
    {
        foreach ($source->getChildren($classNode) as $child) {
            if ($child->kind !== NodeKind::Extends) {
                continue;
            }

            foreach ($source->getChildren($child) as $parent) {
                if ($parent->kind !== NodeKind::Identifier && $parent->kind !== NodeKind::LocalIdentifier) {
                    continue;
                }

                $resolved = $source->getResolvedName($parent);
                if ($resolved !== null) {
                    return $resolved->name;
                }

                return $source->getText($parent);
            }
        }

        return null;
    }

    private function memberName(SourceFile $source, Node $member): ?string
    {
        $selector = $source->getChildren($member)[0] ?? null;
        if ($selector === null || $selector->kind !== NodeKind::LocalIdentifier) {
            return null;
        }

        return $source->getText($selector);
    }

    private function validateLocalDeclarations(AfterAnalysisContext $context): void
    {
        $methods = $context->codebase->findMethods(
            withAnyAttribute: [RestrictedTo::class],
            fields: MethodFields::NAMES | MethodFields::LOCATIONS | MethodFields::ATTRIBUTES,
        );

        $seen = [];
        foreach ($methods as $method) {
            $identifier = $method->identifier;
            if ($identifier->class === null) {
                continue;
            }
            $key = strtolower($identifier->class) . "\0" . strtolower($identifier->name);
            if (array_key_exists($key, $seen)) {
                continue;
            }
            $seen[$key] = true;

            $metadata = $context->codebase->getMethod($identifier->class, $identifier->name);
            if ($metadata === null) {
                continue;
            }
            $scan = $this->restrictionResolver->scanAttributes($metadata);
            foreach ($scan['invalid'] as $invalid) {
                $this->reportInvalidContract($context, $invalid->message, $invalid->location);
            }
            foreach ($scan['restrictions'] as $restriction) {
                foreach ($restriction->allowedCallers as $caller) {
                    if ($context->codebase->classLikeExists($caller)) {
                        continue;
                    }

                    $this->reportInvalidContract(
                        $context,
                        "RestrictedTo authorizes unknown class-like `{$caller}`.",
                        $restriction->location ?? $metadata->location,
                    );
                }
            }
        }
    }

    private function validateExternalDeclarations(AfterAnalysisContext $context): void
    {
        foreach ($this->policy->restrictedCalls as $restrictedCall) {
            $class = $context->codebase->getClassLike($restrictedCall->class);
            if ($class === null) {
                $this->reportInvalidContract(
                    $context,
                    "External restriction targets unknown class-like `{$restrictedCall->class}`.",
                    $this->configurationLocation($context->analysis),
                );
                continue;
            }
            if (!$context->codebase->methodExists($restrictedCall->class, $restrictedCall->method)) {
                $this->reportInvalidContract(
                    $context,
                    "External restriction targets unknown method `{$restrictedCall->class}::{$restrictedCall->method}()`.",
                    $class->location,
                );
            }
            foreach ($restrictedCall->allowedCallers as $caller) {
                if (!$context->codebase->classLikeExists($caller)) {
                    $this->reportInvalidContract(
                        $context,
                        "External restriction authorizes unknown class-like `{$caller}`.",
                        $class->location,
                    );
                }
            }
        }
    }

    /**
     * @mago-expect lint:halstead — serializing the stable inventory schema is deliberately explicit.
     * @mago-expect analysis:mixed-array-access — the homogeneous record shape is constructed locally and serialized as JSON.
     */
    private function writeInventory(AfterAnalysisContext $context): void
    {
        $reportPath = $this->policy->inventoryReportPath;
        if ($reportPath === null) {
            return;
        }

        $this->inventoryCallSites = [];
        foreach ($context->analysis->files as $fileAnalysis) {
            $this->scanInventoryFile($context, $fileAnalysis);
        }

        $symbols = [];
        foreach ($this->policy->inventoryTargets as $target) {
            $targetKey = strtolower($target->class) . "\0" . strtolower($target->method);
            $callSites = array_values($this->inventoryCallSites[$targetKey] ?? []);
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
