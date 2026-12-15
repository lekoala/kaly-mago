<?php

declare(strict_types=1);

namespace Kaly\Mago\Lifecycle;

use Mago\Sdk\Analyzer\NodeAnalysisContext;
use Mago\Sdk\Analyzer\Type\NamedObjectType;
use Mago\Sdk\Syntax\CallExpression;

/** @internal */
final class ResourceDefinitionsType
{
    public static function matchesReceiver(NodeAnalysisContext $context, CallExpression $call): bool
    {
        if ($call->receiver === null) {
            return false;
        }
        $type = $context->analysis->getExpressionType($call->receiver);
        if ($type === null) {
            return false;
        }
        foreach ($type->atomicTypes as $atomicType) {
            if (
                $atomicType instanceof NamedObjectType
                && self::normalize($atomicType->name) === 'kaly\\tests\\resource\\resourcedefinitions'
            ) {
                return true;
            }
        }

        return false;
    }

    private static function normalize(string $class): string
    {
        return strtolower(ltrim($class, '\\'));
    }
}
