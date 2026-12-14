<?php

declare(strict_types=1);

namespace Kaly\Mago\Assertion;

use Mago\Sdk\Analyzer\Type;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;
use Mago\Sdk\Syntax\Trivia;
use Mago\Sdk\Syntax\TriviaKind;

/**
 * Conservative lexical perimeter shared by assertion integrations when consumers opt into trusted values only.
 *
 * This filter does not infer expression types. It only excludes syntactic shapes whose semantic type is often
 * a runtime contract rather than a compiler-enforced fact. Mago 1.66.3 does not expose type provenance or
 * complete reference ownership, so the variable checks intentionally prefer false negatives.
 *
 * @internal
 */
final class TrustedValueFilter
{
    public function canReportValue(SourceFile $source, Node $value, Type $actualType): bool
    {
        $value = $this->unparenthesized($source, $value);

        return match ($value->kind) {
            NodeKind::Literal, NodeKind::LiteralFloat, NodeKind::LiteralInteger, NodeKind::LiteralString, NodeKind::Call => true,
            NodeKind::Variable => $this->isTrustedVariable($source, $value, $actualType),
            default => false,
        };
    }

    private function isTrustedVariable(SourceFile $source, Node $value, Type $actualType): bool
    {
        if ($actualType->flags->byReference) {
            return false;
        }

        $text = trim($source->getText($value));
        if (!preg_match('/^\$([A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)$/', $text, $match)) {
            return false;
        }

        $name = $match[1];

        return !$this->hasVarAnnotation($source, $name) && !$this->hasReferenceSyntax($source, $name);
    }

    private function hasVarAnnotation(SourceFile $source, string $name): bool
    {
        foreach ($source->getTrivia() as $trivia) {
            if ($trivia->kind !== TriviaKind::DocBlockComment) {
                continue;
            }

            $text = $source->getText($trivia->span);
            if ($this->hasNamedVarAnnotation($text, $name) || $this->hasAssignmentVarAnnotationFor($source, $trivia, $text, $name)) {
                return true;
            }
        }

        return false;
    }

    private function hasNamedVarAnnotation(string $text, string $name): bool
    {
        $pattern = '/(?:@phpstan-var|@psalm-var|@var)\s+.+?\s+\$' . preg_quote($name, '/') . $this->variableEndPattern() . '/s';

        return preg_match($pattern, $text) === 1;
    }

    private function hasAssignmentVarAnnotationFor(SourceFile $source, Trivia $trivia, string $text, string $name): bool
    {
        if (!preg_match('/(?:@phpstan-var|@psalm-var|@var)\s+/', $text)) {
            return false;
        }

        $following = substr($source->contents, $trivia->span->end, 512);
        $pattern = '/^\s*\$' . preg_quote($name, '/') . $this->variableEndPattern() . '[^;=]*=(?![=>])/s';

        return preg_match($pattern, $following) === 1;
    }

    private function hasReferenceSyntax(SourceFile $source, string $name): bool
    {
        return preg_match('/&\s*\$' . preg_quote($name, '/') . $this->variableEndPattern() . '/', $source->contents) === 1;
    }

    private function variableEndPattern(): string
    {
        return '(?![A-Za-z0-9_\x80-\xff])';
    }

    private function unparenthesized(SourceFile $source, Node $node): Node
    {
        while ($node->kind === NodeKind::Parenthesized || $node->kind === NodeKind::Expression) {
            $child = $source->getChildren($node)[0] ?? null;
            if ($child === null) {
                return $node;
            }
            $node = $child;
        }

        return $node;
    }
}
