<?php

declare(strict_types=1);

namespace Kaly\Mago\Rule;

use Kaly\Mago\Internal\MethodTargetValidator;
use Mago\Sdk\Analyzer\AfterAnalysisContext;
use Mago\Sdk\Analyzer\AfterAnalysisHook;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\SourceLocation;
use Mago\Sdk\Span;

/**
 * Validates explicitly configured SQL sink methods against analyzed metadata.
 *
 * @internal
 */
final class SqlClockTargetValidator implements AfterAnalysisHook, MethodTargetValidator
{
    /**
     * @param non-empty-list<array{class: string, method: string, argument: int|null, label: string}> $sinks
     */
    public function __construct(
        private readonly array $sinks,
        private readonly bool $validateUnknownClasses,
    ) {}

    public function afterAnalysis(AfterAnalysisContext $context): void
    {
        $file = $context->analysis->files[0]->file ?? '.mago/worker.php';
        $this->validateTargets($context, new SourceLocation($file, new Span(0, 0)));
    }

    public function validateTargets(AfterAnalysisContext $context, SourceLocation $configurationLocation): void
    {
        // The built-in presets are optional integrations: their classes need not
        // exist in a consumer. Explicit consumer configuration is strict.
        if (!$this->validateUnknownClasses) {
            return;
        }

        foreach ($this->sinks as $sink) {
            $error = null;
            if (!$context->codebase->classLikeExists($sink['class'])) {
                if (!$this->validateUnknownClasses) {
                    continue;
                }
                $error = "SQL clock sink `{$sink['label']}` names an unknown class-like.";
            } else {
                $method = $context->codebase->getDeclaringMethod($sink['class'], $sink['method']);
                if ($method === null && $context->codebase->getDeclaringMethod($sink['class'], '__call') === null) {
                    $error = "SQL clock sink `{$sink['label']}` names an unknown method.";
                } elseif ($method !== null && $sink['argument'] !== null && !array_key_exists($sink['argument'], $method->parameters)) {
                    $error = "SQL clock sink `{$sink['label']}` names argument index {$sink['argument']}, but the method has no such parameter.";
                }
            }

            if ($error === null) {
                continue;
            }

            $context->report(
                Level::Error,
                'invalid-sql-clock-sink',
                Issue::at($error, $configurationLocation)->withHelp(
                    'Configure a Class::method, Class::method#argument or Class::method#* target visible in Mago\'s analyzed metadata.',
                ),
            );
        }
    }
}
