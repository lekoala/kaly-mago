<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Kaly\Mago\Internal\MethodTargetValidator;
use Mago\Sdk\Analyzer\AfterAnalysisContext;
use Mago\Sdk\Analyzer\FileAnalysisRequirement;
use Mago\Sdk\Analyzer\MethodCallAnalysisHook;
use Mago\Sdk\Analyzer\MethodTarget;
use Mago\Sdk\Analyzer\NodeAnalysisContext;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\SourceLocation;

/**
 * Enforces configured build-time-only methods through Mago's native method-call resolution.
 *
 * @internal
 */
final class BuildTimeOnlyEnforcer implements MethodCallAnalysisHook, MethodTargetValidator
{
    public function __construct(
        private readonly BuildTimeOnlyRule $rule,
    ) {}

    /** @return non-empty-list<MethodTarget> */
    public function getTargets(): array
    {
        $targets = [];
        foreach ($this->rule->methods() as $method) {
            $targets[] = MethodTarget::exact($method['class'], $method['method']);
        }

        return $targets;
    }

    /** @return list<FileAnalysisRequirement> */
    public function getRequirements(): array
    {
        return [];
    }

    public function analyze(NodeAnalysisContext $context): void
    {
        if ($this->rule->allowsPath($context->source->path)) {
            return;
        }

        $context->report(
            Level::Error,
            'build-time-only',
            Issue::new(
                'This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
                $context->node->span,
            ),
        );
    }

    public function validateTargets(AfterAnalysisContext $context, SourceLocation $configurationLocation): void
    {
        foreach ($this->rule->methods() as $method) {
            $error = null;
            if (!$context->codebase->classLikeExists($method['class'])) {
                $error = "Build-time-only target `{$method['label']}` names an unknown class-like.";
            } elseif ($context->codebase->getDeclaringMethod($method['class'], $method['method']) === null) {
                $error = "Build-time-only target `{$method['label']}` names an unknown method.";
            }
            if ($error === null) {
                continue;
            }

            $context->report(
                Level::Error,
                'invalid-build-time-only-target',
                Issue::at($error, $configurationLocation)->withHelp(
                    'Configure a class-like and method visible in Mago\'s analyzed metadata.',
                ),
            );
        }
    }
}
