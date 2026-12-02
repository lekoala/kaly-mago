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
 * Architecture tests do not parse, list, read or recursively walk PHP source.
 *
 * Mago already parses the tree once, so a source invariant belongs in a lint
 * rule (or in the Guard perimeter), where the editor and the lint gate see it.
 * The rare hybrid test that also proves parser-invisible metadata can carry a
 * local `@mago-expect lint:kaly/no-source-scan-test` with its reason.
 *
 * Recursive directory iterators are refused even when their argument points at
 * a tree that contains no PHP. In an architecture test, owning a recursive walk
 * is the scan the rule exists to keep out; a real need is a lint or Guard rule,
 * not a test-local parser.
 *
 * Only the path argument of `glob`, `scandir`, `file_get_contents` and `file`
 * is inspected for a `.php` literal. The path expression is followed through
 * concatenation and string literals only; a call such as `sprintf()` or a
 * wrapper function is not explored, and a variable path is not guessed. The
 * same functions are left alone when the path is a template or a fixture that
 * does not name PHP source.
 *
 * Paths are anchored at the workspace root: `tests/Architecture` matches
 * `tests/Architecture/Foo.php`, never `tests/ArchitectureSupport/Foo.php` or
 * `src/tests/Architecture/Foo.php`.
 *
 * @mago-expect lint:cyclomatic-complexity — one branch per scan family and path form.
 * @mago-expect lint:kan-defect — the score follows those scan families, not a business workflow.
 * @mago-expect lint:too-many-methods — scanning, path selection and literal classification stay separate.
 */
final class NoSourceScanTestRule implements Rule
{
    public const string CODE = 'kaly/no-source-scan-test';

    /** Listing a directory is a scan when the path names PHP files. */
    private const array LISTINGS = ['glob', 'scandir'];

    /** Reading a PHP file is the same scan as tokenizing it, only blinder. */
    private const array FILE_READS = ['file_get_contents', 'file'];

    /**
     * @param list<string> $testFiles Exact architecture-test files
     * @param list<string> $testDirectories Directories that hold architecture tests
     */
    public function __construct(
        private readonly array $testFiles = [],
        private readonly array $testDirectories = ['tests/Architecture'],
    ) {}

    public function getDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            code: self::CODE,
            name: 'No source scan in architecture tests',
            description: 'Flags tokenization, recursive source-tree walks and .php file listing or reading inside configured architecture tests.',
            defaultLevel: Level::Warning,
            defaultEnabled: true,
            targets: [NodeKind::FunctionCall, NodeKind::StaticMethodCall, NodeKind::Instantiation, NodeKind::Function],
        );
    }

    public function lint(LintContext $context): void
    {
        if (!$this->inScope(SourcePath::normalize($context->file->path))) {
            return;
        }

        $scan = match ($context->node->kind) {
            NodeKind::FunctionCall => $this->functionScan($context),
            NodeKind::StaticMethodCall => $this->staticScan($context),
            NodeKind::Instantiation => $this->iteratorScan($context),
            default => null,
        };
        if ($scan === null) {
            return;
        }

        $context->report(Issue::new("An architecture test may not scan PHP source through {$scan}.", $context->node->span)->withHelp(
            'Move the source invariant to a lint rule; Mago Guard can encode an architectural boundary.'
            . ' If the test also proves parser-invisible metadata, exempt it locally with @mago-expect lint:'
            . self::CODE
            . ' and that reason.',
        ));
    }

    private function inScope(string $path): bool
    {
        foreach ($this->testFiles as $file) {
            if (SourcePath::isFile($path, $file)) {
                return true;
            }
        }
        foreach ($this->testDirectories as $directory) {
            if (SourcePath::isInDirectory($path, $directory)) {
                return true;
            }
        }

        return false;
    }

    private function functionScan(LintContext $context): ?string
    {
        $file = $context->file;
        $call = CallExpression::fromNode($file, $context->node);
        if (!$call->isFunction()) {
            return null;
        }

        $name = NameResolver::functionName($file, $call);
        if ($name === 'token_get_all') {
            return 'token_get_all';
        }
        if (!in_array($name, self::LISTINGS, true) && !in_array($name, self::FILE_READS, true)) {
            return null;
        }

        $path = $this->pathArgument($call);
        if ($path === null || !$this->containsPhpLiteral($file, $path)) {
            return null;
        }

        return $name;
    }

    private function staticScan(LintContext $context): ?string
    {
        $file = $context->file;
        $call = CallExpression::fromNode($file, $context->node);
        $method = $call->getName($file);
        if (!$call->isStaticMethod() || $call->receiver === null || $method === null || strtolower($method) !== 'tokenize') {
            return null;
        }

        return NameResolver::className($file, $call->receiver) === 'phptoken' ? 'PhpToken::tokenize' : null;
    }

    private function iteratorScan(LintContext $context): ?string
    {
        $file = $context->file;
        $class = self::directChild($file, $context->node, NodeKind::Expression);
        if ($class === null) {
            return null;
        }

        return match (NameResolver::className($file, $class)) {
            'recursivedirectoryiterator' => 'RecursiveDirectoryIterator',
            'recursiveiteratoriterator' => 'RecursiveIteratorIterator',
            default => null,
        };
    }

    /**
     * The path argument of the listing/read call, in source order or by name.
     */
    private function pathArgument(CallExpression $call): ?Node
    {
        foreach ($call->arguments as $argument) {
            if ($argument->unpacked) {
                return null;
            }
            if ($argument->name !== null) {
                if (in_array(strtolower($argument->name), ['filename', 'directory', 'pattern', 'path'], true)) {
                    return $argument->value;
                }
                continue;
            }
            if ($argument->index === 0) {
                return $argument->value;
            }
        }

        return null;
    }

    /**
     * Whether the path expression names a `.php` file, directly or through a
     * concatenation. The walk is deliberately bounded to those two forms.
     */
    private function containsPhpLiteral(SourceFile $file, Node $node): bool
    {
        $node = self::unwrapExpression($file, $node);
        if ($node === null) {
            return false;
        }

        if ($node->kind === NodeKind::Binary) {
            if (!self::isConcatenation($file, $node)) {
                return false;
            }
            foreach ($file->getChildren($node) as $child) {
                if ($child->kind === NodeKind::Expression && $this->containsPhpLiteral($file, $child)) {
                    return true;
                }
            }

            return false;
        }

        $literal = self::literalString($file, $node);

        return $literal !== null && str_contains(strtolower($literal), '.php');
    }

    private static function isConcatenation(SourceFile $file, Node $node): bool
    {
        foreach ($file->getChildren($node) as $child) {
            if ($child->kind === NodeKind::BinaryOperator) {
                return trim($file->getText($child)) === '.';
            }
        }

        return false;
    }

    private static function unwrapExpression(SourceFile $file, Node $node): ?Node
    {
        while ($node->kind === NodeKind::Expression) {
            $next = $file->getChildren($node)[0] ?? null;
            if ($next === null) {
                return null;
            }
            $node = $next;
        }

        return $node;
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

    private static function directChild(SourceFile $file, Node $node, NodeKind $kind): ?Node
    {
        foreach ($file->getChildren($node) as $child) {
            if ($child->kind === $kind) {
                return $child;
            }
        }

        return null;
    }
}
