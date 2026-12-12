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
 * Production code receives configuration as an input; it does not read the
 * process environment implicitly.
 *
 * `getenv()` and `$_ENV` are always environment access. `$_SERVER` also
 * contains HTTP request data, so only configured keys are reported there.
 * Dynamic `$_SERVER` keys are left alone because the rule cannot prove that
 * they name configuration rather than request metadata.
 *
 * Files and directories are configured separately. Paths are anchored at the
 * workspace root.
 *
 * @mago-expect lint:cyclomatic-complexity — environment access forms and path scope each branch on the syntax grammar.
 * @mago-expect lint:kan-defect — the score follows those access forms, not a business workflow.
 */
final class NoDirectEnvironmentAccessRule implements Rule
{
    public const string CODE = 'kaly/no-direct-environment-access';

    /**
     * @param list<string> $sourceRoots Roots whose PHP code must receive configuration explicitly
     * @param list<string> $allowedFiles Exact bootstrap or configuration files
     * @param list<string> $allowedDirectories Bootstrap or configuration directories
     * @param list<string> $serverKeys `$_SERVER` keys treated as environment configuration
     * @param list<string> $functions Environment access functions to report
     */
    public function __construct(
        private readonly array $sourceRoots = ['src', 'modules'],
        private readonly array $allowedFiles = [],
        private readonly array $allowedDirectories = [],
        private readonly array $serverKeys = [],
        private readonly array $functions = ['getenv'],
    ) {}

    public function getDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            code: self::CODE,
            name: 'No direct environment access',
            description: 'Flags implicit process-environment reads in configured source roots.',
            defaultLevel: Level::Warning,
            defaultEnabled: true,
            targets: [NodeKind::FunctionCall, NodeKind::ArrayAccess, NodeKind::Function],
        );
    }

    public function lint(LintContext $context): void
    {
        if (!$this->inScope(SourcePath::normalize($context->file->path))) {
            return;
        }

        if ($context->node->kind === NodeKind::FunctionCall) {
            $this->lintFunctionCall($context);

            return;
        }
        if ($context->node->kind !== NodeKind::ArrayAccess) {
            return;
        }

        $this->lintArrayAccess($context);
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

    private function lintFunctionCall(LintContext $context): void
    {
        $call = CallExpression::fromNode($context->file, $context->node);
        if (!$call->isFunction()) {
            return;
        }

        $name = NameResolver::functionName($context->file, $call);
        if ($name === null) {
            return;
        }

        $functions = array_map(static fn(string $function): string => strtolower(ltrim($function, '\\')), $this->functions);
        if (!in_array($name, $functions, true)) {
            return;
        }

        $context->report(Issue::new("`{$name}()` accesses process environment state directly.", $context->node->span)->withHelp(
            'Inject configuration explicitly through constructor parameters or a configuration object.',
        ));
    }

    private function lintArrayAccess(LintContext $context): void
    {
        $file = $context->file;
        $children = $file->getChildren($context->node);
        $target = $children[0] ?? null;
        $key = $children[1] ?? null;
        if ($target === null) {
            return;
        }

        $variable = self::directVariable($file, $target);
        if ($variable === '_ENV') {
            $this->reportArrayAccess($context, '`$_ENV` accesses process environment state directly.');

            return;
        }

        if ($variable !== '_SERVER' || $key === null) {
            return;
        }

        $literal = self::literalString($file, $key);
        if ($literal === null || !in_array($literal, $this->serverKeys, true)) {
            return;
        }

        $this->reportArrayAccess($context, "`\$_SERVER['{$literal}']` accesses configured environment state through the server bag.");
    }

    private function reportArrayAccess(LintContext $context, string $message): void
    {
        $context->report(Issue::new($message, $context->node->span)->withHelp(
            'Inject configuration explicitly through constructor parameters or a configuration object.',
        ));
    }

    private static function directVariable(SourceFile $file, Node $node): ?string
    {
        while ($node->kind === NodeKind::Expression) {
            $next = $file->getChildren($node)[0] ?? null;
            if ($next === null) {
                return null;
            }
            $node = $next;
        }

        if ($node->kind !== NodeKind::Variable) {
            return null;
        }
        $child = $file->getChildren($node)[0] ?? null;
        if ($child === null || $child->kind !== NodeKind::DirectVariable) {
            return null;
        }

        $name = substr(trim($file->getText($child)), 1);

        return $name === '' ? null : $name;
    }

    private static function literalString(SourceFile $file, Node $node): ?string
    {
        while ($node->kind === NodeKind::Expression || $node->kind === NodeKind::Literal || $node->kind === NodeKind::Parenthesized) {
            $next = $file->getChildren($node)[0] ?? null;
            if ($next === null) {
                return null;
            }
            $node = $next;
        }

        if ($node->kind !== NodeKind::LiteralString) {
            return null;
        }

        return $file->getLiteralString($node) ?? trim($file->getText($node), "'\"");
    }
}
