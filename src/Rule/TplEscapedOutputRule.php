<?php

declare(strict_types=1);

namespace Kaly\Mago\Rule;

use Kaly\Mago\Internal\NameResolver;
use Mago\Sdk\Linter\LintContext;
use Mago\Sdk\Linter\Rule;
use Mago\Sdk\Linter\RuleDefinition;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\Syntax\CallExpression;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;
use Mago\Sdk\Syntax\TriviaKind;

use function array_key_exists;
use function array_map;
use function basename;
use function count;
use function explode;
use function in_array;
use function preg_match_all;
use function str_replace;
use function strrpos;
use function strtolower;
use function substr;
use function trim;

/**
 * Explicit output safety for plain PHP templates.
 *
 * Every dynamic `<?= ... ?>`, `echo` or `print` expression must be escaped
 * through a known helper or be trusted HTML (`Kaly\Tpl\Html`). This is the
 * Track B lint policy for kaly-tpl templates; the method lists below are the
 * shared output policy a future runtime check (Track A) should reuse.
 *
 * Recognized as safe:
 *
 * - literals, `(int)`/`(float)`/`(bool)` casts, and operators whose result is
 *   bool/int/float (comparisons, logic, arithmetic);
 * - concatenation, null coalescing, ternaries and matches whose output
 *   branches are all safe; interpolated strings whose parts are all safe;
 * - calls to the configured native escaping functions (`htmlspecialchars()`,
 *   `htmlentities()` by default);
 * - method calls on the known view variable (`$v` by default, or any variable
 *   documented `@var` as `Kaly\Tpl\HtmlView`/`Kaly\Tpl\TemplateRuntime` in the
 *   same file): the string escapers `e`, `attr`, `url`, `classes` and the
 *   Html-returning `attrs`, `json`, `styleVars`, `html`, `raw`, `date`,
 *   `time`, `datetime`, `money`, `number`, `percent`, `duration`, `inc`,
 *   `each`, `block`, `stack`, `content`;
 * - values documented `@var` as trusted Html or as int/float/bool (unions of
 *   those only), `new Html(...)`, `Html::trusted(...)`;
 * - local variables whose latest preceding assignment in the same file
 *   (plain `=` or `.=`) is itself safe.
 *
 * Deliberately not safe: `$v->title()` — it returns the stored title
 * unescaped (`RenderContext::setTitle()` does not escape) — and the void
 * helpers `layout()`, `start()`, `push()`, `end()`. Any other method call,
 * function call, property/array access or undocumented variable is treated
 * as unescaped. That includes an `Html` value returned by an application
 * helper defined in another file: a lint rule sees one file at a time, so
 * such a value needs a local `@var … Html` to pass.
 *
 * Escaping is context-dependent: this rule does not claim XSS protection.
 * `e()` inside `href="…"` does not validate the URL scheme; use `url()`
 * there. HTML text, attribute, URL, JS and CSS contexts are not
 * distinguished.
 *
 * The rule targets the whole program: a per-node target would deliver only
 * the echo subtree, without the assignments and docblocks the policy needs.
 * The cost is one full-tree snapshot per linted file; the extension filter
 * keeps the walk itself limited to templates.
 *
 * @mago-expect lint:cyclomatic-complexity — one branch per output expression form.
 * @mago-expect lint:kan-defect — the score follows those grammar forms, not a business workflow.
 * @mago-expect lint:too-many-methods — one classifier per output expression form.
 */
final class TplEscapedOutputRule implements Rule
{
    public const string CODE = 'kaly/tpl-escaped-output';

    /** @var list<string> HtmlView methods returning an escaped string. */
    private const array STRING_ESCAPERS = ['e', 'attr', 'url', 'classes'];

    /** @var list<string> HtmlView methods returning trusted Html. */
    private const array HTML_METHODS = [
        'attrs',
        'json',
        'styleVars',
        'html',
        'raw',
        'date',
        'time',
        'datetime',
        'money',
        'number',
        'percent',
        'duration',
        'inc',
        'each',
        'block',
        'stack',
        'content',
    ];

    /** @var list<string> Types whose documented values are safe to echo. */
    private const array SAFE_SCALAR_TYPES = ['int', 'float', 'bool', 'null', 'true', 'false'];

    /** @var list<string> */
    private const array VIEW_TYPES = ['kaly\\tpl\\htmlview', 'kaly\\tpl\\templateruntime'];

    /**
     * @param list<string> $extensions File extensions treated as templates; empty means every file
     * @param string $trustedHtmlClass Trusted HTML value class, without a leading backslash
     * @param list<string> $escapingFunctions Native functions whose return value counts as escaped
     * @param string $viewVariable Conventional view variable name, without the `$`
     */
    public function __construct(
        private readonly array $extensions = ['phtml'],
        private readonly string $trustedHtmlClass = 'Kaly\\Tpl\\Html',
        private readonly array $escapingFunctions = ['htmlspecialchars', 'htmlentities'],
        private readonly string $viewVariable = 'v',
    ) {}

    public function getDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            code: self::CODE,
            name: 'Template escaped output',
            description: 'Reports dynamic template output that is not escaped or trusted HTML.',
            defaultLevel: Level::Warning,
            defaultEnabled: true,
            targets: [NodeKind::Program],
        );
    }

    public function lint(LintContext $context): void
    {
        $file = $context->file;
        if (!$this->isTemplate($file->path)) {
            return;
        }

        $documented = $this->documentedTypes($file);
        /** @var array<string, bool> $safeVariables */
        $safeVariables = [];

        foreach ($file->getDescendants($context->node) as $node) {
            if ($node->kind === NodeKind::Assignment) {
                $this->recordAssignment($file, $node, $safeVariables, $documented);
                continue;
            }
            if ($node->kind === NodeKind::Foreach) {
                $this->markParametersUnsafe($file, $node, $safeVariables);
                continue;
            }
            if ($node->kind === NodeKind::EchoTag || $node->kind === NodeKind::Echo || $node->kind === NodeKind::PrintConstruct) {
                $this->lintOutput($context, $file, $node, $safeVariables, $documented);
            }
        }
    }

    private function isTemplate(string $path): bool
    {
        if ($this->extensions === []) {
            return true;
        }
        $base = basename(str_replace('\\', '/', $path));
        $dot = strrpos($base, '.');
        if ($dot === false) {
            return false;
        }
        $extension = strtolower(substr($base, $dot + 1));

        return in_array($extension, array_map(strtolower(...), $this->extensions), true);
    }

    /**
     * @return array<string, string> variable name => documented type text
     */
    private function documentedTypes(SourceFile $file): array
    {
        $types = [];
        foreach ($file->getTrivia() as $trivia) {
            if ($trivia->kind !== TriviaKind::DocBlockComment) {
                continue;
            }
            $text = $file->getText($trivia->span);
            if (!preg_match_all('/@var\s+(.+?)\s+\$(\w+)\b/s', $text, $matches, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($matches as $match) {
                $types[$match[2]] = trim($match[1]);
            }
        }

        return $types;
    }

    /**
     * @param array<string, bool> $safeVariables
     * @param array<string, string> $documented
     */
    private function recordAssignment(SourceFile $file, Node $node, array &$safeVariables, array $documented): void
    {
        $children = $file->getChildren($node);
        $target = ($children[0] ?? null) !== null ? $this->directVariable($file, $children[0]) : null;
        $operator = ($children[1] ?? null) !== null ? trim($file->getText($children[1])) : '';
        $value = $children[2] ?? null;
        if ($target === null || $value === null) {
            return;
        }

        if ($operator === '.=') {
            $safeVariables[$target] = ($safeVariables[$target] ?? false) && $this->isSafe($file, $value, $safeVariables, $documented);

            return;
        }
        // Compound arithmetic assignment leaves a numeric-or-error value;
        // stay conservative outside plain and concatenation assignment.
        $safeVariables[$target] = $operator === '=' && $this->isSafe($file, $value, $safeVariables, $documented);
    }

    /**
     * @param array<string, bool> $safeVariables
     */
    private function markParametersUnsafe(SourceFile $file, Node $node, array &$safeVariables): void
    {
        foreach ($file->getChildren($node) as $child) {
            if ($child->kind !== NodeKind::ForeachTarget) {
                continue;
            }
            foreach ($file->getDescendants($child, NodeKind::DirectVariable) as $variable) {
                $name = substr(trim($file->getText($variable)), 1);
                if ($name !== '') {
                    $safeVariables[$name] = false;
                }
            }
        }
    }

    /**
     * @param array<string, bool> $safeVariables
     * @param array<string, string> $documented
     */
    private function lintOutput(LintContext $context, SourceFile $file, Node $node, array $safeVariables, array $documented): void
    {
        foreach ($file->getChildren($node) as $child) {
            if ($child->kind === NodeKind::Keyword || $child->kind === NodeKind::Terminator) {
                continue;
            }
            if ($this->isSafe($file, $child, $safeVariables, $documented)) {
                continue;
            }
            $context->report(Issue::new('Unescaped template output.', $child->span)->withHelp(
                'Escape with a view helper (e.g. $v->e(...), $v->attr(...), $v->url(...)) or'
                . ' output explicitly trusted HTML (Kaly\\Tpl\\Html). Escaping is context-dependent:'
                . ' this rule does not prove URL, JS or CSS safety.',
            ));
        }
    }

    /**
     * @param array<string, bool> $safeVariables
     * @param array<string, string> $documented
     */
    private function isSafe(SourceFile $file, Node $node, array $safeVariables, array $documented): bool
    {
        $node = $this->unwrap($file, $node);

        return match ($node->kind) {
            NodeKind::Literal => $this->isSafeLiteral($file, $node),
            NodeKind::Binary => $this->isSafeBinary($file, $node, $safeVariables, $documented),
            NodeKind::UnaryPrefix => $this->isSafeUnaryPrefix($file, $node, $safeVariables, $documented),
            NodeKind::UnaryPostfix => false,
            NodeKind::Conditional => $this->isSafeConditional($file, $node, $safeVariables, $documented),
            NodeKind::Variable => $this->isSafeVariable($file, $node, $safeVariables, $documented),
            NodeKind::Assignment => $this->isSafeAssignmentValue($file, $node, $safeVariables, $documented),
            NodeKind::CompositeString, NodeKind::InterpolatedString => $this->isSafeInterpolated($file, $node, $safeVariables, $documented),
            NodeKind::Match => $this->isSafeMatch($file, $node, $safeVariables, $documented),
            NodeKind::FunctionCall, NodeKind::MethodCall, NodeKind::NullSafeMethodCall, NodeKind::StaticMethodCall => $this->isSafeCall(
                $file,
                $node,
                $safeVariables,
                $documented,
            ),
            NodeKind::Instantiation => $this->isSafeInstantiation($file, $node),
            default => false,
        };
    }

    /**
     * @param array<string, bool> $safeVariables
     * @param array<string, string> $documented
     */
    private function isSafeAssignmentValue(SourceFile $file, Node $node, array $safeVariables, array $documented): bool
    {
        $value = $file->getChildren($node)[2] ?? null;

        return $value !== null && $this->isSafe($file, $value, $safeVariables, $documented);
    }

    private function unwrap(SourceFile $file, Node $node): Node
    {
        while ($node->kind === NodeKind::Expression || $node->kind === NodeKind::Parenthesized || $node->kind === NodeKind::Call) {
            $next = $file->getChildren($node)[0] ?? null;
            if ($next === null) {
                break;
            }
            $node = $next;
        }

        return $node;
    }

    public function isSafeLiteral(SourceFile $file, Node $node): bool
    {
        $inner = $file->getChildren($node)[0] ?? null;
        if ($inner === null) {
            return false;
        }

        return match ($inner->kind) {
            NodeKind::LiteralString, NodeKind::LiteralInteger, NodeKind::LiteralFloat => true,
            NodeKind::Keyword => in_array(strtolower(trim($file->getText($inner))), ['true', 'false', 'null'], true),
            default => false,
        };
    }

    /**
     * @param array<string, bool> $safeVariables
     * @param array<string, string> $documented
     */
    private function isSafeBinary(SourceFile $file, Node $node, array $safeVariables, array $documented): bool
    {
        $children = $file->getChildren($node);
        if (count($children) !== 3) {
            return false;
        }
        $operator = trim($file->getText($children[1]));

        // Comparisons, logic and arithmetic can only produce bool/int/float.
        if (in_array(
            $operator,
            [
                '==',
                '===',
                '!=',
                '!==',
                '<>',
                '<',
                '>',
                '<=',
                '>=',
                '&&',
                '||',
                'and',
                'or',
                'xor',
                '!',
                '+',
                '-',
                '*',
                '/',
                '%',
                '**',
                'instanceof',
            ],
            true,
        )) {
            return true;
        }
        if ($operator === '.' || $operator === '??') {
            return (
                $this->isSafe($file, $children[0], $safeVariables, $documented)
                && $this->isSafe($file, $children[2], $safeVariables, $documented)
            );
        }

        return false;
    }

    /**
     * @param array<string, bool> $safeVariables
     * @param array<string, string> $documented
     */
    private function isSafeUnaryPrefix(SourceFile $file, Node $node, array $safeVariables, array $documented): bool
    {
        $children = $file->getChildren($node);
        if (count($children) !== 2) {
            return false;
        }
        $operator = strtolower(trim($file->getText($children[0])));

        return match ($operator) {
            '(int)', '(integer)', '(float)', '(double)', '(real)', '(bool)', '(boolean)', '!' => true,
            '(string)' => $this->isSafe($file, $children[1], $safeVariables, $documented),
            default => $this->isSafe($file, $children[1], $safeVariables, $documented),
        };
    }

    /**
     * @param array<string, bool> $safeVariables
     * @param array<string, string> $documented
     */
    private function isSafeConditional(SourceFile $file, Node $node, array $safeVariables, array $documented): bool
    {
        $children = $file->getChildren($node);
        // The condition is not output; only the outcome(s) are.
        $outcomes = match (count($children)) {
            3 => [$children[1], $children[2]],
            2 => [$children[1]],
            default => [],
        };
        foreach ($outcomes as $outcome) {
            if (!$this->isSafe($file, $outcome, $safeVariables, $documented)) {
                return false;
            }
        }

        return $outcomes !== [];
    }

    /**
     * @param array<string, bool> $safeVariables
     * @param array<string, string> $documented
     */
    private function isSafeVariable(SourceFile $file, Node $node, array $safeVariables, array $documented): bool
    {
        $name = $this->directVariable($file, $node);
        if ($name === null) {
            return false;
        }
        if (array_key_exists($name, $safeVariables)) {
            return $safeVariables[$name];
        }
        $type = $documented[$name] ?? null;
        if ($type === null) {
            return false;
        }

        return $this->isSafeDocumentedType($type);
    }

    private function isSafeDocumentedType(string $type): bool
    {
        $trusted = strtolower(ltrim($this->trustedHtmlClass, '\\'));
        $trustedShort = strtolower(substr($trusted, (int) strrpos($trusted, '\\') + 1));
        foreach (explode('|', $type) as $member) {
            $member = strtolower(ltrim(trim($member), '?\\'));
            if ($member === '') {
                return false;
            }
            if (!in_array($member, self::SAFE_SCALAR_TYPES, true) && $member !== $trusted && $member !== $trustedShort) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, bool> $safeVariables
     * @param array<string, string> $documented
     */
    private function isSafeInterpolated(SourceFile $file, Node $node, array $safeVariables, array $documented): bool
    {
        foreach ($file->getDescendants($node, NodeKind::StringPart) as $part) {
            $braced = $file->getDescendants($part, NodeKind::BracedExpressionStringPart);
            if ($braced !== []) {
                foreach ($braced as $bracedPart) {
                    $expression = $file->getChildren($bracedPart)[0] ?? null;
                    if ($expression === null || !$this->isSafe($file, $expression, $safeVariables, $documented)) {
                        return false;
                    }
                }
                continue;
            }
            // Simple interpolation (`"$x"`, `"$a[k]"`): variables and accesses
            // appear directly under the part.
            foreach ($file->getDescendants($part) as $descendant) {
                if ($descendant->kind === NodeKind::Variable && !$this->isSafe($file, $descendant, $safeVariables, $documented)) {
                    return false;
                }
                if ($descendant->kind === NodeKind::ArrayAccess || $descendant->kind === NodeKind::PropertyAccess) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param array<string, bool> $safeVariables
     * @param array<string, string> $documented
     */
    private function isSafeMatch(SourceFile $file, Node $node, array $safeVariables, array $documented): bool
    {
        $arms = 0;
        foreach ($file->getChildren($node) as $child) {
            if ($child->kind !== NodeKind::MatchArm) {
                continue;
            }
            $arms++;
            $arm = $file->getChildren($child)[0] ?? null;
            $parts = $arm === null ? [] : $file->getChildren($arm);
            $value = $parts[count($parts) - 1] ?? null;
            if ($value === null || !$this->isSafe($file, $value, $safeVariables, $documented)) {
                return false;
            }
        }

        return $arms > 0;
    }

    /**
     * @param array<string, bool> $safeVariables
     * @param array<string, string> $documented
     */
    private function isSafeCall(SourceFile $file, Node $node, array $safeVariables, array $documented): bool
    {
        $call = CallExpression::fromNode($file, $node);

        if ($call->isFunction()) {
            $name = NameResolver::functionName($file, $call);
            if ($name === null) {
                return false;
            }
            $allowed = array_map(static fn(string $function): string => strtolower(ltrim($function, '\\')), $this->escapingFunctions);

            return in_array(strtolower($name), $allowed, true);
        }

        $method = $call->getName($file);
        if ($method === null) {
            return false;
        }
        $method = strtolower($method);

        if ($call->isStaticMethod()) {
            $class = NameResolver::className($file, $call->callee);
            $trusted = strtolower(ltrim($this->trustedHtmlClass, '\\'));

            return $method === 'trusted' && $class === $trusted;
        }

        if (!in_array($method, self::STRING_ESCAPERS, true) && !in_array($method, self::HTML_METHODS, true)) {
            return false;
        }

        return $call->receiver !== null && $this->isViewReceiver($file, $call->receiver, $documented);
    }

    /**
     * @param array<string, string> $documented
     */
    private function isViewReceiver(SourceFile $file, Node $receiver, array $documented): bool
    {
        $name = $this->directVariable($file, $receiver);
        if ($name === null) {
            return false;
        }
        if ($name === $this->viewVariable) {
            return true;
        }
        $type = strtolower(ltrim(trim($documented[$name] ?? ''), '?\\'));

        return in_array($type, self::VIEW_TYPES, true);
    }

    private function isSafeInstantiation(SourceFile $file, Node $node): bool
    {
        $class = null;
        foreach ($file->getChildren($node) as $child) {
            if ($child->kind !== NodeKind::Expression) {
                continue;
            }
            $class = $child;
            break;
        }
        if ($class === null) {
            return false;
        }
        $resolved = NameResolver::className($file, $class);
        $trusted = strtolower(ltrim($this->trustedHtmlClass, '\\'));

        return $resolved === $trusted;
    }

    private function directVariable(SourceFile $file, Node $node): ?string
    {
        $node = $this->unwrap($file, $node);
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
}
