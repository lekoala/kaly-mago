<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\Analyzer\FileAnalysis;
use Mago\Sdk\Analyzer\LifecycleContext;
use Mago\Sdk\Analyzer\NodeAnalysisContext;
use Mago\Sdk\Analyzer\Type;
use Mago\Sdk\Analyzer\Type\NamedObjectType;
use Mago\Sdk\Syntax\CallExpression;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/**
 * Resolves statically known architectural call targets and lexical caller classes.
 *
 * Targeted node snapshots do not retain ancestors, so enforcement resolves the
 * lexical class by span containment in the exact file source.
 *
 * @internal
 * @mago-expect lint:too-many-methods — target resolution and lexical syntax each require one small grammar-specific operation.
 * @mago-expect lint:cyclomatic-complexity — one branch per supported call and declaration form.
 * @mago-expect lint:kan-defect — the score follows those grammar forms, not a business workflow.
 */
final class CallTargetResolver
{
    /** @var array<string, array{source: SourceFile, nodes: list<Node>}> */
    private array $lexicalClassIndexes = [];

    public function clear(): void
    {
        $this->lexicalClassIndexes = [];
    }

    /** @return list<array{class: string, method: string}> */
    public function methodCallTargets(LifecycleContext $context, SourceFile $source, FileAnalysis $analysis, Node $node): array
    {
        $call = CallExpression::fromNode($source, $node);
        $method = $call->getName($source);
        if ($method === null) {
            return [];
        }

        $classes = $call->isStaticMethod()
            ? $this->staticClassNames($context, $source, $call->callee)
            : $this->objectNames($call->receiver === null ? null : $analysis->getExpressionType($call->receiver));
        $targets = array_map(static fn(string $class): array => ['class' => $class, 'method' => $method], $classes);

        return $this->applyPrivateMethodScope($context, $source, $node, $targets, $call->isStaticMethod());
    }

    /** @return list<array{class: string, method: string}> */
    public function instantiationTargets(FileAnalysis $analysis, Node $node): array
    {
        return array_map(static fn(string $class): array => [
            'class' => $class,
            'method' => '__construct',
        ], $this->objectNames($analysis->getExpressionType($node)));
    }

    /** @return list<array{class: string, method: string}> */
    public function partialApplicationTargets(LifecycleContext $context, SourceFile $source, FileAnalysis $analysis, Node $node): array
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

        $targets = array_map(static fn(string $class): array => ['class' => $class, 'method' => $method], $classes);

        return $this->applyPrivateMethodScope($context, $source, $node, $targets, $node->kind === NodeKind::StaticMethodPartialApplication);
    }

    /**
     * @param list<array{class: string, method: string}> $targets
     * @return list<array{class: string, method: string}>
     */
    private function applyPrivateMethodScope(
        LifecycleContext $context,
        SourceFile $source,
        Node $node,
        array $targets,
        bool $staticTarget = false,
    ): array {
        if ($targets === []) {
            return [];
        }

        $scopeNode = $this->lexicalClassNode($context, $source, $node);
        if ($scopeNode === null || $scopeNode->kind === NodeKind::AnonymousClass) {
            return $targets;
        }

        $declarationSource = $context instanceof NodeAnalysisContext ? $context->analysis->getSourceFile() : $source;
        $scope = $this->classLikeName($declarationSource, $scopeNode);
        if ($scope === null) {
            return $targets;
        }

        $scoped = [];
        foreach ($targets as $target) {
            $targetIsOverridden = $staticTarget && $context->codebase->getDeclaringMethod($target['class'], $target['method']) !== null;
            if (
                !$targetIsOverridden
                && $this->lexicalScopeDeclaresPrivateMethod($declarationSource, $scopeNode, $target['method'])
                && $this->isSameOrDescendant($context, $target['class'], $scope)
            ) {
                $target['class'] = $scope;
            }
            $scoped[strtolower($target['class']) . "\0" . strtolower($target['method'])] = $target;
        }

        return array_values($scoped);
    }

    private function lexicalScopeDeclaresPrivateMethod(SourceFile $source, Node $classNode, string $method): bool
    {
        foreach ($source->getChildren($classNode) as $member) {
            if ($member->kind !== NodeKind::ClassLikeMember) {
                continue;
            }
            foreach ($source->getChildren($member) as $declaration) {
                if ($declaration->kind !== NodeKind::Method) {
                    continue;
                }

                $private = false;
                $name = null;
                foreach ($source->getChildren($declaration) as $part) {
                    if ($part->kind === NodeKind::Modifier && strtolower(trim($source->getText($part))) === 'private') {
                        $private = true;
                    }
                    if ($name === null && $part->kind === NodeKind::LocalIdentifier) {
                        $name = $source->getText($part);
                    }
                }
                if ($private && $name !== null && strcasecmp($name, $method) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isSameOrDescendant(LifecycleContext $context, string $class, string $ancestor): bool
    {
        if (strcasecmp($class, $ancestor) === 0) {
            return true;
        }

        $metadata = $context->codebase->getClassLike($class);
        if ($metadata === null) {
            return false;
        }
        foreach ($metadata->parentClasses as $parent) {
            if (strcasecmp($parent, $ancestor) === 0) {
                return true;
            }
        }

        return false;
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
                if (
                    $ancestor->kind === NodeKind::AnonymousClass
                    && LexicalCaller::isWithinAnonymousConstructorArguments($source, $ancestor, $node->span->start)
                ) {
                    continue;
                }

                return $ancestor;
            }
        }

        return null;
    }

    public function callerClass(NodeAnalysisContext $context, Node $node): ?string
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
            if (
                $candidate->kind === NodeKind::AnonymousClass
                && LexicalCaller::isWithinAnonymousConstructorArguments($source, $candidate, $offset)
            ) {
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
            if ($parent !== null) {
                $parent = $context->codebase->getClassLike($parent)?->originalName ?? $parent;
            }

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
}
