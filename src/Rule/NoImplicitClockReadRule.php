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
use Mago\Sdk\Syntax\NodeKind;

/**
 * Production code receives time as an input; it does not read the wall clock
 * implicitly.
 *
 * The rule is deliberately conservative. It reports a bare `new DateTime*()`,
 * a relative date literal, and configured clock functions. It does not report
 * parsing (`createFromFormat`, an absolute date string) or a value passed
 * from outside, because those do not prove a clock read. A clock
 * implementation is allowed to read the system clock through `allowedPaths`.
 *
 * SQL clock reads are a separate policy: `DEFAULT CURRENT_TIMESTAMP` can be a
 * legitimate persistence decision, so it is not part of this rule.
 */
final class NoImplicitClockReadRule implements Rule
{
    public const string CODE = 'kaly/no-implicit-clock-read';

    private const string BARE = '/^new\s+\\\\?(?:DateTime|DateTimeImmutable)\s*\(\s*\)$/';
    private const string FIRST_LITERAL = '/^new\s+\\\\?(?:DateTime|DateTimeImmutable)\s*\(\s*[\'"]([^\'"]*)[\'"]\s*(?:,|\))/';
    private const string RELATIVE_WORDS = '/^(?:now|today|tomorrow|yesterday|midnight|noon)$/i';
    private const string RELATIVE_PHRASE = '/^(?:(?:first|last) day of )?(?:next|last|this)\s+(?:monday|tuesday|wednesday|thursday|friday|saturday|sunday|week|month|year)$/i';
    private const string RELATIVE_OFFSET = '/^[+-]?\d+\s+(?:second|minute|hour|day|week|month|year)s?$/i';

    /**
     * @param list<string> $sourceRoots Roots whose PHP code must receive time
     * @param list<string> $allowedPaths Clock implementations that own the system read
     * @param list<string> $forbiddenFunctions Zero-argument clock functions to report
     */
    public function __construct(
        private readonly array $sourceRoots = ['src', 'modules'],
        private readonly array $allowedPaths = [],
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
        $path = SourcePath::normalize($context->file->path);
        if (!$this->inScope($path)) {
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
        foreach ($this->allowedPaths as $allowed) {
            if (SourcePath::isWithin($path, $allowed)) {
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

    private function lintInstantiation(LintContext $context): void
    {
        $text = trim($context->file->getText($context->node));
        if (preg_match(self::BARE, $text) === 1) {
            $this->report($context, 'A bare `new DateTime*()` reads the wall clock.');
            return;
        }

        $matches = [];
        if (preg_match(self::FIRST_LITERAL, $text, $matches) !== 1) {
            return;
        }

        $literal = $matches[1];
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
        $call = CallExpression::fromNode($context->file, $context->node);
        if (!$call->isFunction() || count($call->arguments) !== 0) {
            return;
        }

        $name = strtolower(ltrim((string) $call->getName($context->file), '\\'));
        if (!in_array($name, $this->forbiddenFunctions, true)) {
            return;
        }

        $this->report($context, "`{$name}()` reads the wall clock.");
    }

    private function report(LintContext $context, string $message): void
    {
        $context->report(Issue::new($message, $context->node->span)->withHelp(
            'Inject a clock (Psr\Clock\ClockInterface) and pass the instant as an input.',
        ));
    }
}
