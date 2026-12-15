<?php

declare(strict_types=1);

namespace Kaly\Mago\Lifecycle;

use Mago\Sdk\Analyzer\NodeAnalysisContext;
use Mago\Sdk\Syntax\CallExpression;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/** @internal */
final class KalyTestsResourceContext
{
    private readonly KalyTestsScopeDetector $scopes;

    public function __construct()
    {
        $this->scopes = new KalyTestsScopeDetector();
    }

    public function matches(NodeAnalysisContext $context, SourceFile $source, Node $closure): bool
    {
        $argumentNode = FactoryArgument::containingArgument($source, $closure);
        if ($argumentNode === null) {
            return false;
        }

        $argumentList = $source->getParent($argumentNode);
        $callNode = $argumentList === null ? null : $source->getParent($argumentList);
        if ($argumentList?->kind !== NodeKind::ArgumentList || $callNode === null || !$this->isCallNode($callNode)) {
            return false;
        }

        $call = CallExpression::fromNode($source, $callNode);
        foreach ($call->arguments as $argument) {
            if ($argument->unpacked) {
                return false;
            }
        }
        if ($call->getName($source) !== 'factory' || !ResourceDefinitionsType::matchesReceiver($context, $call)) {
            return false;
        }

        $position = FactoryArgument::position($call, $argumentNode);
        if ($position !== 1 && $position !== 2) {
            return false;
        }

        return $this->scopes->hasTestScope($source, $call);
    }

    private function isCallNode(Node $node): bool
    {
        return in_array($node->kind, [NodeKind::MethodCall, NodeKind::NullSafeMethodCall, NodeKind::StaticMethodCall], true);
    }
}
