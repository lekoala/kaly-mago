<?php

declare(strict_types=1);

namespace Kaly\Mago\Lifecycle;

use InvalidArgumentException;
use Kaly\Mago\Internal\MethodTargetValidator;
use Mago\Sdk\Analyzer\AfterAnalysisContext;
use Mago\Sdk\Analyzer\FileAnalysisRequirement;
use Mago\Sdk\Analyzer\MethodCallAnalysisHook;
use Mago\Sdk\Analyzer\MethodTarget;
use Mago\Sdk\Analyzer\NodeAnalysisContext;
use Mago\Sdk\Analyzer\Plugin;
use Mago\Sdk\Analyzer\PluginDefinition;
use Mago\Sdk\Analyzer\PluginRegistry;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\SourceLocation;
use Mago\Sdk\Syntax\NodeKind;

/**
 * Reports explicitly configured shared-fixture operations when they are directly
 * lexically owned by a per-test lifecycle scope.
 *
 * Coverage is intentionally narrow: PHPUnit `setUp()` in a resolved TestCase
 * hierarchy, and closures directly registered as kaly-tests Test resource
 * factories or release callbacks. Test bodies, indirect calls and dynamic scope
 * expressions are outside the guarantee.
 */
final class FixtureScopeRule implements Plugin, MethodCallAnalysisHook, MethodTargetValidator
{
    /** @var non-empty-list<MethodTarget> */
    private readonly array $targets;

    /** @var non-empty-list<array{class: string, method: string, label: string}> */
    private readonly array $methods;

    private readonly PhpUnitPerTestContext $phpUnitContext;
    private readonly KalyTestsResourceContext $kalyTestsContext;
    private readonly FixtureScopeTargetValidator $targetValidator;

    /** @param list<string> $sharedFixtureMethods Fully qualified `Class::method` operations; at least one is required */
    public function __construct(array $sharedFixtureMethods)
    {
        if ($sharedFixtureMethods === []) {
            throw new InvalidArgumentException('FixtureScopeRule requires at least one shared fixture method');
        }

        $targets = [];
        $methods = [];
        foreach ($sharedFixtureMethods as $method) {
            $parts = explode('::', $method);
            if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
                throw new InvalidArgumentException('Shared fixture methods must use the Class::method form');
            }
            $class = ltrim($parts[0], '\\');
            $targets[] = MethodTarget::exact($class, $parts[1]);
            $methods[] = ['class' => $class, 'method' => $parts[1], 'label' => $class . '::' . $parts[1]];
        }
        $this->targets = $targets;
        $this->methods = $methods;
        $this->phpUnitContext = new PhpUnitPerTestContext();
        $this->kalyTestsContext = new KalyTestsResourceContext();
        $this->targetValidator = new FixtureScopeTargetValidator($this->methods);
    }

    public function getDefinition(): PluginDefinition
    {
        return new PluginDefinition(
            'kaly',
            'Kaly lifecycle rules',
            'Reports configured shared fixture construction inside per-test lifecycle scopes',
        );
    }

    public function register(PluginRegistry $registry): void
    {
        $registry->registerMethodCallAnalysisHook($this);
        $registry->registerAfterAnalysisHook($this->targetValidator);
    }

    /** @return non-empty-list<MethodTarget> */
    public function getTargets(): array
    {
        return $this->targets;
    }

    /** @return list<FileAnalysisRequirement> */
    public function getRequirements(): array
    {
        return [
            FileAnalysisRequirement::TargetSubtree,
            FileAnalysisRequirement::SourceText,
        ];
    }

    public function analyze(NodeAnalysisContext $context): void
    {
        $source = $context->analysis->getSourceFile();
        $node = LifecycleSyntax::fullSourceNode($source, $context->node);
        if ($node === null) {
            return;
        }

        $ancestors = $source->getAncestors($node);
        foreach ($ancestors as $index => $ancestor) {
            if ($ancestor->kind === NodeKind::Method) {
                if ($this->phpUnitContext->matches($context, $source, $ancestor, array_slice($ancestors, $index + 1))) {
                    $this->report($context, 'PHPUnit setUp()');
                }
                return;
            }

            if ($ancestor->kind === NodeKind::Function) {
                return;
            }

            if ($ancestor->kind !== NodeKind::Closure && $ancestor->kind !== NodeKind::ArrowFunction) {
                continue;
            }

            if ($this->kalyTestsContext->matches($context, $source, $ancestor)) {
                $this->report($context, 'a kaly-tests Test resource lifecycle');
            }
            return;
        }
    }

    public function validateTargets(AfterAnalysisContext $context, SourceLocation $configurationLocation): void
    {
        $this->targetValidator->validateTargets($context, $configurationLocation);
    }

    private function report(NodeAnalysisContext $context, string $lifecycle): void
    {
        $context->report(
            Level::Warning,
            'fixture-scope',
            Issue::new(
                'Shared fixture construction inside a per-test lifecycle context (' . $lifecycle . ').',
                $context->node->span,
            )->withHelp(
                'This operation may be repeated for every test. Move it to an appropriate shared fixture scope '
                . 'or explicitly justify per-test construction.',
            ),
        );
    }
}
