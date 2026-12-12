<?php

declare(strict_types=1);

namespace Kaly\Mago\Rule;

use Kaly\Mago\Internal\NameResolver;
use Kaly\Mago\Internal\SourcePath;
use Mago\Sdk\Linter\LintContext;
use Mago\Sdk\Linter\Rule;
use Mago\Sdk\Linter\RuleDefinition;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\Syntax\CallExpression;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/**
 * Process-wide runtime state belongs to an explicit bootstrap boundary.
 *
 * Unlike a broad disallowed-function list, this rule distinguishes accessors
 * whose argument decides whether they mutate state: `umask()` or `umask(null)`
 * reads the current mask, while `umask(0)` changes it. Unpacked arguments are
 * left alone because their arity cannot be proven by a lint rule.
 *
 * Files and directories are configured separately. Paths are anchored at the
 * workspace root.
 *
 * @mago-expect lint:cyclomatic-complexity — path scope and mutation forms each branch on configuration.
 * @mago-expect lint:kan-defect — the score follows those forms, not a business workflow.
 */
final class NoAmbientStateMutationRule implements Rule
{
    public const string CODE = 'kaly/no-ambient-state-mutation';

    /**
     * @param list<string> $sourceRoots Roots whose PHP code must not mutate process state
     * @param list<string> $allowedFiles Exact bootstrap files allowed to mutate process state
     * @param list<string> $allowedDirectories Bootstrap directories allowed to mutate process state
     * @param list<string> $mutatingFunctions Calls that always mutate process state
     * @param list<string> $accessorFunctions Calls that mutate process state when invoked with a non-null argument
     */
    public function __construct(
        private readonly array $sourceRoots = ['src', 'modules'],
        private readonly array $allowedFiles = [],
        private readonly array $allowedDirectories = [],
        private readonly array $mutatingFunctions = [
            'putenv',
            'date_default_timezone_set',
            'setlocale',
            'chdir',
            'ini_set',
            'ini_alter',
            'ini_restore',
        ],
        private readonly array $accessorFunctions = [
            'error_reporting',
            'umask',
            'mb_internal_encoding',
        ],
    ) {}

    public function getDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            code: self::CODE,
            name: 'No ambient state mutation',
            description: 'Flags process-wide runtime state mutations outside configured bootstrap boundaries.',
            defaultLevel: Level::Warning,
            defaultEnabled: true,
            targets: [NodeKind::FunctionCall, NodeKind::Function],
        );
    }

    public function lint(LintContext $context): void
    {
        if ($context->node->kind !== NodeKind::FunctionCall) {
            return;
        }
        if (!$this->inScope(SourcePath::normalize($context->file->path))) {
            return;
        }

        $call = CallExpression::fromNode($context->file, $context->node);
        if (!$call->isFunction()) {
            return;
        }

        $name = NameResolver::functionName($context->file, $call);
        if ($name === null) {
            return;
        }

        $mutating = self::functionNames($this->mutatingFunctions);
        $mutation = in_array($name, $mutating, true);
        if (!$mutation && $this->isMutatingAccessorCall($context->file, $call, $name)) {
            $mutation = true;
        }
        if (!$mutation) {
            return;
        }

        $context->report(Issue::new("`{$name}()` mutates process-wide runtime state.", $context->node->span)->withHelp(
            'Move process-wide mutation to a configured bootstrap boundary.',
        ));
    }

    private function isMutatingAccessorCall(SourceFile $file, CallExpression $call, string $name): bool
    {
        $accessors = self::functionNames($this->accessorFunctions);
        if (!in_array($name, $accessors, true)) {
            return false;
        }

        $argument = $call->arguments[0] ?? null;
        if ($argument === null || $argument->unpacked) {
            return false;
        }

        return !self::isNullLiteral($file, $argument->value);
    }

    private static function isNullLiteral(SourceFile $file, Node $node): bool
    {
        while ($node->kind === NodeKind::Expression || $node->kind === NodeKind::Parenthesized) {
            $next = $file->getChildren($node)[0] ?? null;
            if ($next === null) {
                return false;
            }
            $node = $next;
        }

        return strtolower(trim($file->getText($node))) === 'null';
    }

    private function inScope(string $path): bool
    {
        foreach ($this->allowedFiles as $file) {
            if (SourcePath::isFile($path, $file)) {
                return false;
            }
        }
        foreach ($this->allowedDirectories as $directory) {
            if (SourcePath::isInDirectory($path, $directory)) {
                return false;
            }
        }

        foreach ($this->sourceRoots as $root) {
            if (SourcePath::relative($path, $root) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $functions
     * @return list<string>
     */
    private static function functionNames(array $functions): array
    {
        return array_map(static fn(string $function): string => strtolower(ltrim($function, '\\')), $functions);
    }
}
