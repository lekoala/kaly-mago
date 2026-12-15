<?php

declare(strict_types=1);

namespace Kaly\Mago\Internal;

use Mago\Sdk\Analyzer\AfterAnalysisContext;
use Mago\Sdk\SourceLocation;

/**
 * Validates semantically that configured method targets exist in the analyzed codebase.
 *
 * @internal
 */
interface MethodTargetValidator
{
    public function validateTargets(AfterAnalysisContext $context, SourceLocation $configurationLocation): void;
}
