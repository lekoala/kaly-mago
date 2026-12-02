<?php

declare(strict_types=1);

namespace Kaly\Mago\Rule;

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
 * Production code receives time as an input; it does not read the wall clock
 * implicitly.
 *
 * The rule is deliberately conservative. It reports:
 *
 * - a `DateTime`/`DateTimeImmutable` instantiation without a datetime
 *   argument, including `new DateTimeImmutable;` and a timezone-only
 *   instantiation;
 * - an empty datetime literal (`new DateTimeImmutable('')`), which PHP
 *   resolves to the current time;
 * - a relative datetime literal (`now`, `today`, `next monday`, `+1 day`);
 * - configured zero-argument clock functions such as `time()`.
 *
 * Class and function names come from Mago's resolved names, not from the
 * textual expression. Aliases and fully qualified names behave like the class
 * they name; a local class or imported function with the same short name does
 * not. A dynamic class name and an unresolvable name are left alone.
 *
 * Regex is used only to classify the decoded literal value. Parsing
 * (`createFromFormat`, an absolute date string) and a value passed from
 * outside are not clock reads. SQL clock reads are a separate policy:
 * `DEFAULT CURRENT_TIMESTAMP` can be a legitimate persistence decision.
 *
 * SDK limits: a linter snapshot may not expose decoded literal strings; the
 * rule falls back to the source text for a literal node and does not attempt
 * to evaluate concatenations or constants.
 *
 * @mago-expect lint:cyclomatic-complexity — the Instantiation grammar has one branch per argument variant.
 * @mago-expect lint:kan-defect — the score follows those grammar branches, not a business workflow.
 */
final class NoImplicitClockReadRule implements Rule
{
    public const string CODE = 'kaly/no-implicit-clock-read';

    private const string RELATIVE_WORDS = '/^(?:now|today|tomorrow|yesterday|midnight|noon)$/i';
    private const string RELATIVE_PHRASE = '/^(?:(?:first|last) day of )?(?:next|last|this)\s+(?:monday|tuesday|wednesday|thursday|friday|saturday|sunday|week|month|year)$/i';
    private const string RELATIVE_OFFSET = '/^[+-]?\d+\s+(?:second|minute|hour|day|week|month|year)s?$/i';

    /**
     * @param list<string> $sourceRoots Roots whose PHP code must receive time
     * @param list<string> $allowedFiles Exact clock implementations
     * @param list<string> $allowedDirectories Clock implementation directories
     * @param list<string> $forbiddenFunctions Zero-argument clock functions to report
     */
    public function __construct(
        private readonly array $sourceRoots = ['src', 'modules'],
        private readonly array $allowedFiles = [],
        private readonly array $allowedDirectories = [],
        private readonly array $forbiddenFunctions = ['time'],
    ) {}

    public function getDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            code: self::CODE,
            name: 'No implicit clock read',
            description: 'Flags implicit wall-clock reads in configured source roots.',
            defaultLevel: Level::Warning,
            defaultEnabled: true,
            targets: [NodeKind::Instantiation, NodeKind::FunctionCall],
        );
    }

    public function lint(LintContext $context): void
    {
        if (!$this->inScope(SourcePath::normalize($context->file->path))) {
            return;
        }

        if ($context->node->kind === NodeKind::Instantiation) {
            $this->lintInstantiation($context);

            return;
        }

        $this->lintFunctionCall($context);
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
     * @mago-expect lint:halstead — decoding the Instantiation grammar is deliberately explicit.
     */
    private function lintInstantiation(LintContext $context): void
    {
        $file = $context->file;
        $class = self::directChild($file, $context->node, NodeKind::Expression);
        if ($class === null) {
            return;
        }

        $resolved = $file->getResolvedName($class);
        if ($resolved === null) {
            $identifier = self::directChild($file, $class, NodeKind::Identifier);
            $resolved = $identifier === null ? null : $file->getResolvedName($identifier);
        }

        $class = strtolower(ltrim($resolved?->name ?? '', '\\'));
        if ($class !== 'datetime' && $class !== 'datetimeimmutable') {
            return;
        }

        $argumentList = self::directChild($file, $context->node, NodeKind::ArgumentList);
        if ($argumentList === null) {
            $this->report($context, 'A `new DateTime*()` without a datetime argument reads the wall clock.');

            return;
        }

        $datetime = null;
        $uncertain = false;
        foreach ($file->getChildren($argumentList) as $argument) {
            $variant = $file->getChildren($argument)[0] ?? null;
            if ($variant === null) {
                $uncertain = true;
                continue;
            }

            if ($variant->kind === NodeKind::NamedArgument) {
                $parts = $file->getChildren($variant);
                $nameNode = $parts[0] ?? null;
                $value = $parts[1] ?? null;
                if ($nameNode === null || $value === null) {
                    $uncertain = true;
                    continue;
                }
                if (strtolower(trim($file->getText($nameNode), "'\"")) === 'datetime' && $datetime === null) {
                    $datetime = $value;
                }
                continue;
            }

            if ($variant->kind === NodeKind::PositionalArgument) {
                $value = $file->getChildren($variant)[0] ?? null;
                if ($value === null) {
                    $uncertain = true;
                    continue;
                }
                $datetime ??= $value;
                continue;
            }

            // Unpacked or placeholder arguments cannot be classified.
            $uncertain = true;
        }

        if ($uncertain) {
            return;
        }

        if ($datetime === null) {
            $this->report($context, 'A `new DateTime*()` without a datetime argument reads the wall clock.');

            return;
        }

        $literal = self::literalString($file, $datetime);
        if ($literal === null) {
            return;
        }

        $literal = trim($literal);
        if ($literal === '') {
            $this->report($context, 'An empty datetime string reads the wall clock.');

            return;
        }

        if (
            preg_match(self::RELATIVE_WORDS, $literal) === 1
            || preg_match(self::RELATIVE_PHRASE, $literal) === 1
            || preg_match(self::RELATIVE_OFFSET, $literal) === 1
        ) {
            $this->report($context, "Relative date literal '{$literal}' reads an unstated clock.");
        }
    }

    private function lintFunctionCall(LintContext $context): void
    {
        $file = $context->file;
        $call = CallExpression::fromNode($file, $context->node);
        if (!$call->isFunction() || count($call->arguments) !== 0) {
            return;
        }

        $resolved = $file->getResolvedName($call->callee);
        $name = strtolower(ltrim($resolved?->name ?? $call->getName($file) ?? '', '\\'));
        $forbidden = array_map(static fn(string $function): string => strtolower(ltrim($function, '\\')), $this->forbiddenFunctions);
        if (!in_array($name, $forbidden, true)) {
            return;
        }

        $this->report($context, "`{$name}()` reads the wall clock.");
    }

    private static function directChild(SourceFile $file, Node $node, NodeKind $kind): ?Node
    {
        foreach ($file->getChildren($node) as $child) {
            if ($child->kind === $kind) {
                return $child;
            }
        }

        return null;
    }

    private static function literalString(SourceFile $file, Node $node): ?string
    {
        while ($node->kind === NodeKind::Expression || $node->kind === NodeKind::Literal) {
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

    private function report(LintContext $context, string $message): void
    {
        $context->report(Issue::new($message, $context->node->span)->withHelp(
            'Inject a clock (Psr\Clock\ClockInterface) and pass the instant as an input.',
        ));
    }
}
