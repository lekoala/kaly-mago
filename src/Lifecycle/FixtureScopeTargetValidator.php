<?php

declare(strict_types=1);

namespace Kaly\Mago\Lifecycle;

use Kaly\Mago\Internal\MethodTargetValidator;
use Mago\Sdk\Analyzer\AfterAnalysisContext;
use Mago\Sdk\Analyzer\AfterAnalysisHook;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\SourceLocation;
use Mago\Sdk\Span;

/**
 * Validates that explicitly configured fixture operations exist in analyzed metadata.
 *
 * @internal
 */
final class FixtureScopeTargetValidator implements AfterAnalysisHook, MethodTargetValidator
{
    /** @param non-empty-list<array{class: string, method: string, label: string}> $methods */
    public function __construct(
        private readonly array $methods,
    ) {}

    public function afterAnalysis(AfterAnalysisContext $context): void
    {
        $file = $context->analysis->files[0]->file ?? '.mago/worker.php';
        $this->validateTargets($context, new SourceLocation($file, new Span(0, 0)));
    }

    private function methodIsActionable(AfterAnalysisContext $context, string $class, string $method): bool
    {
        if ($context->codebase->getDeclaringMethod($class, $method) !== null) {
            return true;
        }

        // PHP magic instance methods handle otherwise undeclared calls. Their accepted
        // names cannot be validated statically, so treat them as actionable.
        return $context->codebase->getDeclaringMethod($class, '__call') !== null;
    }

    public function validateTargets(AfterAnalysisContext $context, SourceLocation $configurationLocation): void
    {
        foreach ($this->methods as $method) {
            $error = null;
            if (!$context->codebase->classLikeExists($method['class'])) {
                $error = "Fixture scope target `{$method['label']}` names an unknown class-like.";
            } elseif (!$this->methodIsActionable($context, $method['class'], $method['method'])) {
                $error = "Fixture scope target `{$method['label']}` names an unknown method.";
            }
            if ($error === null) {
                continue;
            }

            $context->report(
                Level::Error,
                'invalid-fixture-scope-target',
                Issue::at($error, $configurationLocation)->withHelp(
                    'Configure a Class::method target visible in Mago\'s analyzed metadata.',
                ),
            );
        }
    }
}
