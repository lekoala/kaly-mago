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
use Mago\Sdk\Syntax\CallArgument;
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
 * - configured clock functions such as `time()`;
 * - date formatting without an explicit timestamp, such as `date('c')`;
 * - relative `strtotime()` expressions without an explicit base timestamp.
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
 * @mago-expect lint:cyclomatic-complexity — the Instantiation and function-signature grammars have one branch per argument variant.
 * @mago-expect lint:kan-defect — the score follows those grammar branches, not a business workflow.
 * @mago-expect lint:too-many-methods — instantiation, call signatures, literals and path scope stay separate.
 * @mago-expect lint:excessive-parameter-list — each constructor parameter is an independent consumer-facing rule setting.
 */
final class NoImplicitClockReadRule implements Rule
{
    public const string CODE = 'kaly/no-implicit-clock-read';

    private const string RELATIVE_START = '/^(?:now|today|tomorrow|yesterday|midnight|noon|(?:(?:first|last) day of )?(?:next|last|this)\s+(?:monday|tuesday|wednesday|thursday|friday|saturday|sunday|week|month|year))\b/i';
    private const string RELATIVE_OFFSET = '/^[+-]?\d+\s+(?:second|minute|hour|day|week|month|year)s?$/i';
    private const string RELATIVE_AGO = '/^[+-]?\d+\s+(?:second|minute|hour|day|week|month|year)s?(?:\s+[+-]?\d+\s+(?:second|minute|hour|day|week|month|year)s?)*\s+ago$/i';

    /**
     * @param list<string> $sourceRoots Roots whose PHP code must receive time
     * @param list<string> $allowedFiles Exact clock implementations
     * @param list<string> $allowedDirectories Clock implementation directories
     * @param list<string> $forbiddenFunctions Clock functions to report regardless of arguments
     * @param list<string> $formattingFunctions Formatting functions requiring an explicit timestamp
     * @param list<string> $relativeTimeFunctions Parser functions requiring an explicit base timestamp for relative input
     */
    public function __construct(
        private readonly array $sourceRoots = ['src', 'modules'],
        private readonly array $allowedFiles = [],
        private readonly array $allowedDirectories = [],
        private readonly array $forbiddenFunctions = ['time'],
        private readonly array $formattingFunctions = ['date', 'gmdate'],
        private readonly array $relativeTimeFunctions = ['strtotime'],
    ) {}

    public function getDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            code: self::CODE,
            name: 'No implicit clock read',
            description: 'Flags implicit wall-clock reads in configured source roots.',
            defaultLevel: Level::Warning,
            defaultEnabled: true,
            targets: [NodeKind::Instantiation, NodeKind::FunctionCall, NodeKind::Function],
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
        if ($context->node->kind !== NodeKind::FunctionCall) {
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

        $class = NameResolver::className($file, $class);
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

        if (self::isRelativeDateTimeLiteral($literal)) {
            $this->report($context, "Relative date literal '{$literal}' reads an unstated clock.");
        }
    }

    private function lintFunctionCall(LintContext $context): void
    {
        $file = $context->file;
        $call = CallExpression::fromNode($file, $context->node);
        if (!$call->isFunction()) {
            return;
        }

        $name = NameResolver::functionName($file, $call);
        if ($name === null) {
            return;
        }

        $forbidden = self::functionNames($this->forbiddenFunctions);
        if (in_array($name, $forbidden, true)) {
            $this->report($context, "`{$name}()` reads the wall clock.");

            return;
        }

        $formatting = self::functionNames($this->formattingFunctions);
        if (in_array($name, $formatting, true) && self::missingExplicitArgument($file, $call, 1, 'timestamp')) {
            $this->report($context, "`{$name}()` formats the current time when no explicit timestamp is provided.");

            return;
        }

        $relativeTime = self::functionNames($this->relativeTimeFunctions);
        if (!in_array($name, $relativeTime, true) || !self::missingExplicitArgument($file, $call, 1, 'baseTimestamp')) {
            return;
        }

        $datetime = self::argumentAt($call, 0, 'datetime');
        $literal = $datetime === null ? null : self::literalString($file, $datetime->value);
        if ($literal !== null && self::isRelativeDateTimeLiteral(trim($literal))) {
            $this->report(
                $context,
                "`{$name}()` resolves a relative datetime against the current time when no explicit base timestamp is provided.",
            );
        }
    }

    /**
     * @param list<string> $functions
     * @return list<string>
     */
    private static function functionNames(array $functions): array
    {
        return array_map(static fn(string $function): string => strtolower(ltrim($function, '\\')), $functions);
    }

    private static function missingExplicitArgument(SourceFile $file, CallExpression $call, int $position, string $name): bool
    {
        foreach ($call->arguments as $argument) {
            if ($argument->unpacked) {
                return false;
            }
        }

        $argument = self::argumentAt($call, $position, $name);

        return $argument === null || self::isNullLiteral($file, $argument->value);
    }

    private static function argumentAt(CallExpression $call, int $position, string $name): ?CallArgument
    {
        $positional = 0;
        foreach ($call->arguments as $argument) {
            if ($argument->name !== null) {
                if ($argument->name === $name) {
                    return $argument;
                }
                continue;
            }

            if ($positional === $position) {
                return $argument;
            }
            $positional++;
        }

        return null;
    }

    private static function isNullLiteral(SourceFile $file, Node $node): bool
    {
        $node = self::unwrap($file, $node);

        return strtolower(trim($file->getText($node))) === 'null';
    }

    private static function isRelativeDateTimeLiteral(string $literal): bool
    {
        return (
            preg_match(self::RELATIVE_START, $literal) === 1
            || preg_match(self::RELATIVE_OFFSET, $literal) === 1
            || preg_match(self::RELATIVE_AGO, $literal) === 1
        );
    }

    private static function unwrap(SourceFile $file, Node $node): Node
    {
        while ($node->kind === NodeKind::Expression || $node->kind === NodeKind::Parenthesized) {
            $next = $file->getChildren($node)[0] ?? null;
            if ($next === null) {
                return $node;
            }
            $node = $next;
        }

        return $node;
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

    private function report(LintContext $context, string $message): void
    {
        $context->report(Issue::new($message, $context->node->span)->withHelp(
            'Inject a clock (Psr\Clock\ClockInterface) and pass the instant as an input.',
        ));
    }
}
