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
 * is inspected for a `.php` literal. A variable path is not guessed. The same
 * functions are left alone when the path is a template or a fixture that does
 * not name PHP source.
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

        $name = $this->functionName($file, $call);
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
        if (!$call->isStaticMethod() || $call->receiver === null || $call->getName($file) !== 'tokenize') {
            return null;
        }

        return $this->className($file, $call->receiver) === 'phptoken' ? 'PhpToken::tokenize' : null;
    }

    private function iteratorScan(LintContext $context): ?string
    {
        $file = $context->file;
        $class = self::directChild($file, $context->node, NodeKind::Expression);
        if ($class === null) {
            return null;
        }

        return match ($this->className($file, $class)) {
            'recursivedirectoryiterator' => 'RecursiveDirectoryIterator',
            'recursiveiteratoriterator' => 'RecursiveIteratorIterator',
            default => null,
        };
    }

    private function functionName(SourceFile $file, CallExpression $call): ?string
    {
        $raw = $call->getName($file);
        if ($raw === null) {
            return null;
        }
        $raw = strtolower(ltrim($raw, '\\'));

        $resolved = $file->getResolvedName($call->callee);
        if ($resolved === null) {
            return $raw;
        }

        $name = strtolower(ltrim($resolved->name, '\\'));
        if ($name === $raw || $resolved->imported) {
            return $name;
        }

        return self::declaresFunction($file, $raw) ? $name : $raw;
    }

    private static function declaresFunction(SourceFile $file, string $shortName): bool
    {
        foreach ($file->getNodes(NodeKind::Function) as $function) {
            foreach ($file->getChildren($function) as $child) {
                if (
                    ($child->kind === NodeKind::Identifier || $child->kind === NodeKind::LocalIdentifier)
                    && strtolower($file->getText($child)) === $shortName
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function className(SourceFile $file, Node $node): ?string
    {
        $resolved = $file->getResolvedName($node)?->name;
        if ($resolved === null && $node->kind === NodeKind::Expression) {
            $identifier =
                self::directChild($file, $node, NodeKind::Identifier)
                ?? self::directChild($file, $node, NodeKind::LocalIdentifier)
                ?? self::directChild($file, $node, NodeKind::QualifiedIdentifier)
                ?? self::directChild($file, $node, NodeKind::FullyQualifiedIdentifier);
            if ($identifier !== null) {
                $resolved = $file->getResolvedName($identifier)?->name ?? $file->getText($identifier);
            }
        }

        $name = trim($resolved ?? $file->getText($node));

        return strtolower(ltrim($name, '\\'));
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
     * concatenation. Only the path argument is searched.
     */
    private function containsPhpLiteral(SourceFile $file, Node $node): bool
    {
        if ($node->kind === NodeKind::LiteralString) {
            $literal = $file->getLiteralString($node) ?? trim($file->getText($node), "'\"");

            return str_contains(strtolower($literal), '.php');
        }

        foreach ($file->getChildren($node) as $child) {
            if ($this->containsPhpLiteral($file, $child)) {
                return true;
            }
        }

        return false;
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
