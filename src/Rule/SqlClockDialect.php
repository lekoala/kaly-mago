<?php

declare(strict_types=1);

namespace Kaly\Mago\Rule;

/**
 * SQL clock-token vocabulary scanned by NoImplicitSqlClockReadRule.
 *
 * The scanner is deliberately lexical. It is not a SQL parser; it only skips
 * quoted text, quoted identifiers, placeholders and comments well enough to
 * avoid matching clock-looking text inside those constructs.
 *
 * @mago-expect lint:too-many-methods — token scanning keeps each SQL lexical form separate.
 * @mago-expect lint:excessive-parameter-list — dialect vocabulary and lexical behavior are independent consumer-facing settings.
 * @mago-expect lint:cyclomatic-complexity — SQL lexing has one branch per token and quoting form.
 * @mago-expect lint:kan-defect — the score follows those lexer forms, not a business workflow.
 */
final class SqlClockDialect
{
    /** @var array<string, true> */
    private readonly array $clockFunctions;

    /** @var array<string, true> */
    private readonly array $clockKeywords;

    /** @var array<string, true> */
    private readonly array $emptyArgumentClockFunctions;

    /** @var array<string, true> */
    private readonly array $nowInputFunctions;

    /**
     * @param list<string> $clockFunctions Functions that read the database clock when called
     * @param list<string> $clockKeywords Keywords that read the database clock, with optional precision parentheses
     * @param list<string> $emptyArgumentClockFunctions Functions that read the clock only when called without an argument
     * @param list<string> $nowInputFunctions Functions that read the clock when given a literal `now` input
     */
    public function __construct(
        array $clockFunctions = [],
        array $clockKeywords = [],
        array $emptyArgumentClockFunctions = [],
        array $nowInputFunctions = [],
        private readonly bool $specialDateTimeInputs = false,
        private readonly bool $nestedBlockComments = false,
        private readonly bool $backtickIdentifiers = false,
        private readonly bool $backslashStringEscapes = false,
        private readonly bool $pgCatalogQualification = false,
    ) {
        $this->clockFunctions = self::names($clockFunctions);
        $this->clockKeywords = self::names($clockKeywords);
        $this->emptyArgumentClockFunctions = self::names($emptyArgumentClockFunctions);
        $this->nowInputFunctions = self::names($nowInputFunctions);
    }

    public static function postgres(): self
    {
        return new self(
            clockFunctions: ['now', 'transaction_timestamp', 'statement_timestamp', 'clock_timestamp', 'timeofday'],
            clockKeywords: ['current_timestamp', 'current_date', 'current_time', 'localtime', 'localtimestamp'],
            specialDateTimeInputs: true,
            nestedBlockComments: true,
            pgCatalogQualification: true,
        );
    }

    public static function mysql(): self
    {
        return new self(
            clockFunctions: ['now', 'sysdate', 'curdate', 'curtime', 'utc_timestamp', 'utc_date'],
            clockKeywords: ['current_timestamp', 'current_date', 'current_time', 'localtime', 'localtimestamp'],
            emptyArgumentClockFunctions: ['unix_timestamp'],
            backtickIdentifiers: true,
            backslashStringEscapes: true,
        );
    }

    public static function sqlite(): self
    {
        return new self(
            clockKeywords: ['current_timestamp', 'current_date', 'current_time'],
            emptyArgumentClockFunctions: ['date', 'time', 'datetime', 'julianday', 'unixepoch'],
            nowInputFunctions: ['date', 'time', 'datetime', 'julianday', 'strftime', 'unixepoch'],
            backtickIdentifiers: true,
        );
    }

    public static function doctrineDql(): self
    {
        return new self(clockFunctions: ['current_date', 'current_time', 'current_timestamp']);
    }

    /**
     * Finds clock reads in SQL text.
     *
     * @return list<array{token: string, offset: int, length: int, columnDefault: bool}>
     * @mago-expect lint:halstead — the scanner is intentionally explicit about SQL lexical forms.
     */
    public function scan(string $sql): array
    {
        $matches = [];
        $quotedStrings = [];
        $significantBefore = [];
        $previousSignificant = null;
        $length = strlen($sql);
        $offset = 0;

        while ($offset < $length) {
            $char = $sql[$offset];
            if (ctype_space($char)) {
                $offset++;
                continue;
            }

            if ($char === '-' && ($sql[$offset + 1] ?? '') === '-') {
                $offset = self::skipLineComment($sql, $offset + 2);
                continue;
            }
            if ($char === '/' && ($sql[$offset + 1] ?? '') === '*') {
                $offset = self::skipBlockComment($sql, $offset + 2, $this->nestedBlockComments);
                continue;
            }
            if ($char === "'") {
                [$endOffset, $quoted] = self::readSingleQuotedString($sql, $offset, $this->usesBackslashEscapes($sql, $offset));
                $quoted['significantBefore'] = $previousSignificant;
                $quotedStrings[] = $quoted;
                $offset = $endOffset;
                $previousSignificant = null;
                continue;
            }
            if ($char === '"') {
                $offset = self::skipDoubleQuotedIdentifier($sql, $offset + 1);
                $previousSignificant = null;
                continue;
            }
            if ($char === '`' && $this->backtickIdentifiers) {
                $offset = self::skipBacktickQuotedIdentifier($sql, $offset + 1);
                $previousSignificant = null;
                continue;
            }
            if ($char === '$') {
                $dollarEnd = self::skipDollarQuotedString($sql, $offset);
                if ($dollarEnd !== null) {
                    $offset = $dollarEnd;
                    $previousSignificant = null;
                    continue;
                }
                if (preg_match('/\G\$[0-9]+/', $sql, $match, 0, $offset) === 1) {
                    $offset += strlen($match[0]);
                    $previousSignificant = null;
                    continue;
                }
            }
            if ($char === '?' || $char === ':' && self::isIdentifierStart($sql[$offset + 1] ?? '')) {
                $offset = self::skipPlaceholder($sql, $offset);
                $previousSignificant = null;
                continue;
            }

            if (!self::isIdentifierStart($char)) {
                $offset++;
                $previousSignificant = null;
                continue;
            }

            $end = $offset + 1;
            while ($end < $length && self::isIdentifierPart($sql[$end])) {
                $end++;
            }
            $word = substr($sql, $offset, $end - $offset);
            $lower = strtolower($word);
            $next = self::nextNonSpace($sql, $end);
            $significantBefore[$offset] = $previousSignificant;

            $catalogStart = $this->pgCatalogClockFunctionStart($sql, $offset, $lower);
            if ($this->isQualified($sql, $offset, $next) && $catalogStart === null) {
                $offset = $end;
                continue;
            }
            $matchStart = $catalogStart ?? $offset;
            $columnDefault = ($significantBefore[$matchStart] ?? null) === 'default';

            $matchCount = count($matches);
            if (array_key_exists($lower, $this->clockKeywords)) {
                $tokenEnd = $end;
                if (($sql[$next] ?? '') === '(') {
                    $close = $this->closingParenthesis($sql, $next);
                    $tokenEnd = $close === null ? $end : $close + 1;
                }
                $matches[] = self::match($matchStart, $tokenEnd, $lower, $columnDefault);
            } elseif (array_key_exists($lower, $this->clockFunctions) && ($sql[$next] ?? '') === '(') {
                $close = $this->closingParenthesis($sql, $next);
                $tokenEnd = $close === null ? $end : $close + 1;
                $matches[] = self::match($matchStart, $tokenEnd, $lower . '()', $columnDefault);
            } elseif (array_key_exists($lower, $this->emptyArgumentClockFunctions) && ($sql[$next] ?? '') === '(') {
                $close = $this->closingParenthesis($sql, $next);
                if ($close !== null && trim(substr($sql, $next + 1, $close - $next - 1)) === '') {
                    $matches[] = self::match($matchStart, $close + 1, $lower . '()', $columnDefault);
                }
            }

            if (count($matches) === $matchCount && array_key_exists($lower, $this->nowInputFunctions) && ($sql[$next] ?? '') === '(') {
                $close = $this->closingParenthesis($sql, $next);
                if ($close !== null && self::containsNowInput(substr($sql, $next + 1, $close - $next - 1))) {
                    $matches[] = self::match($matchStart, $close + 1, $lower . "('now')", $columnDefault);
                }
            }

            $offset = $end;
            $previousSignificant = $lower;
        }

        if ($this->specialDateTimeInputs) {
            foreach ($quotedStrings as $quoted) {
                if (!$this->isSpecialDateTimeInput($sql, $quoted)) {
                    continue;
                }
                $matches[] = [
                    'token' => "'" . trim($quoted['content']) . "'",
                    'offset' => $quoted['start'],
                    'length' => $quoted['end'] - $quoted['start'],
                    'columnDefault' => ($quoted['significantBefore'] ?? null) === 'default',
                ];
            }
        }

        usort($matches, static fn(array $left, array $right): int => $left['offset'] <=> $right['offset']);

        return $matches;
    }

    /** @param list<string> $names */
    private static function names(array $names): array
    {
        $normalized = [];
        foreach ($names as $name) {
            $normalized[strtolower($name)] = true;
        }

        return $normalized;
    }

    /** @return array{token: string, offset: int, length: int, columnDefault: bool} */
    private static function match(int $start, int $end, string $lexeme, bool $columnDefault): array
    {
        return ['token' => $lexeme, 'offset' => $start, 'length' => max(1, $end - $start), 'columnDefault' => $columnDefault];
    }

    private function isQualified(string $sql, int $start, int $next): bool
    {
        $previous = $start - 1;
        while ($previous >= 0 && ctype_space($sql[$previous])) {
            $previous--;
        }

        return $previous >= 0 && $sql[$previous] === '.' || ($sql[$next] ?? '') === '.';
    }

    private function pgCatalogClockFunctionStart(string $sql, int $start, string $function): ?int
    {
        if (!$this->pgCatalogQualification || !array_key_exists($function, $this->clockFunctions)) {
            return null;
        }

        $dot = $start - 1;
        while ($dot >= 0 && ctype_space($sql[$dot])) {
            $dot--;
        }
        if ($dot < 0 || $sql[$dot] !== '.') {
            return null;
        }

        $qualifierEnd = $dot;
        $qualifierStart = $qualifierEnd - 1;
        while ($qualifierStart >= 0 && ctype_space($sql[$qualifierStart])) {
            $qualifierStart--;
        }
        $qualifierEnd = $qualifierStart + 1;
        while ($qualifierStart >= 0 && self::isIdentifierPart($sql[$qualifierStart])) {
            $qualifierStart--;
        }

        $qualifierOffset = $qualifierStart + 1;
        $qualifier = strtolower(substr($sql, $qualifierOffset, $qualifierEnd - $qualifierOffset));
        if ($qualifier !== 'pg_catalog') {
            return null;
        }

        $beforeQualifier = $qualifierStart;
        while ($beforeQualifier >= 0 && ctype_space($sql[$beforeQualifier])) {
            $beforeQualifier--;
        }

        return $beforeQualifier < 0 || $sql[$beforeQualifier] !== '.' ? $qualifierOffset : null;
    }

    private function usesBackslashEscapes(string $sql, int $quote): bool
    {
        if ($this->backslashStringEscapes) {
            return true;
        }

        $prefix = $quote - 1;
        if ($prefix < 0 || $sql[$prefix] !== 'e' && $sql[$prefix] !== 'E') {
            return false;
        }

        return $prefix === 0 || !self::isIdentifierPart($sql[$prefix - 1]);
    }

    /** @param array{start: int, end: int, content: string} $quoted */
    private function isSpecialDateTimeInput(string $sql, array $quoted): bool
    {
        $content = strtolower(trim($quoted['content']));
        if (!in_array($content, ['now', 'today', 'tomorrow', 'yesterday'], true)) {
            return false;
        }

        $before = substr($sql, 0, $quoted['start']);
        $after = substr($sql, $quoted['end']);

        return (
            preg_match('/\b(?:timestamp|timestamptz|date|time)\s*$/i', $before) === 1
            || preg_match('/^\s*::\s*(?:timestamp|timestamptz|date|time)\b/i', $after) === 1
            || preg_match('/\bcast\s*\(\s*$/i', $before) === 1
            && preg_match('/^\s+as\s+(?:timestamp|timestamptz|date|time)\b/i', $after) === 1
        );
    }

    /** @return array{int, array{start: int, end: int, content: string}} */
    private static function readSingleQuotedString(string $sql, int $start, bool $backslashEscapes = false): array
    {
        $length = strlen($sql);
        $content = '';
        $offset = $start + 1;
        while ($offset < $length) {
            if ($sql[$offset] === "'" && ($sql[$offset + 1] ?? '') === "'") {
                $content .= "'";
                $offset += 2;
                continue;
            }
            if ($backslashEscapes && $sql[$offset] === '\\' && ($offset + 1) < $length) {
                $content .= $sql[$offset + 1];
                $offset += 2;
                continue;
            }
            if ($sql[$offset] === "'") {
                $offset++;
                break;
            }
            $content .= $sql[$offset];
            $offset++;
        }

        return [$offset, ['start' => $start, 'end' => $offset, 'content' => $content]];
    }

    private static function skipLineComment(string $sql, int $offset): int
    {
        $end = strpos($sql, "\n", $offset);

        return $end === false ? strlen($sql) : $end + 1;
    }

    private static function skipBlockComment(string $sql, int $offset, bool $nested): int
    {
        if (!$nested) {
            $end = strpos($sql, '*/', $offset);

            return $end === false ? strlen($sql) : $end + 2;
        }

        $depth = 1;
        $length = strlen($sql);
        while ($offset < $length) {
            if (($sql[$offset] ?? '') === '/' && ($sql[$offset + 1] ?? '') === '*') {
                $depth++;
                $offset += 2;
                continue;
            }
            if (($sql[$offset] ?? '') === '*' && ($sql[$offset + 1] ?? '') === '/') {
                $depth--;
                $offset += 2;
                if ($depth === 0) {
                    return $offset;
                }
                continue;
            }
            $offset++;
        }

        return $length;
    }

    private static function skipBacktickQuotedIdentifier(string $sql, int $offset): int
    {
        $length = strlen($sql);
        while ($offset < $length) {
            if ($sql[$offset] === '`' && ($sql[$offset + 1] ?? '') === '`') {
                $offset += 2;
                continue;
            }
            if ($sql[$offset] === '`') {
                return $offset + 1;
            }
            $offset++;
        }

        return $length;
    }

    private static function skipDoubleQuotedIdentifier(string $sql, int $offset): int
    {
        $length = strlen($sql);
        while ($offset < $length) {
            if ($sql[$offset] === '"' && ($sql[$offset + 1] ?? '') === '"') {
                $offset += 2;
                continue;
            }
            if ($sql[$offset] === '"') {
                return $offset + 1;
            }
            $offset++;
        }

        return $length;
    }

    private static function skipDollarQuotedString(string $sql, int $offset): ?int
    {
        if (preg_match('/\G\$[A-Za-z_][A-Za-z0-9_]*\$|\G\$\$/', $sql, $match, 0, $offset) !== 1) {
            return null;
        }

        $delimiter = $match[0];
        $contentStart = $offset + strlen($delimiter);
        $end = strpos($sql, $delimiter, $contentStart);

        return $end === false ? strlen($sql) : $end + strlen($delimiter);
    }

    private static function skipPlaceholder(string $sql, int $offset): int
    {
        if ($sql[$offset] === '?') {
            return $offset + 1;
        }

        $offset++;
        $length = strlen($sql);
        while ($offset < $length && self::isIdentifierPart($sql[$offset])) {
            $offset++;
        }

        return $offset;
    }

    private static function containsNowInput(string $arguments): bool
    {
        return preg_match("/'\\s*now\\s*'/i", $arguments) === 1;
    }

    private static function nextNonSpace(string $sql, int $offset): int
    {
        $length = strlen($sql);
        while ($offset < $length && ctype_space($sql[$offset])) {
            $offset++;
        }

        return $offset;
    }

    private function closingParenthesis(string $sql, int $opening): ?int
    {
        $depth = 0;
        $length = strlen($sql);
        for ($offset = $opening; $offset < $length; $offset++) {
            if ($sql[$offset] === "'") {
                [$offset] = self::readSingleQuotedString($sql, $offset, $this->usesBackslashEscapes($sql, $offset));
                $offset--;
                continue;
            }
            if ($sql[$offset] === '(') {
                $depth++;
                continue;
            }
            if ($sql[$offset] !== ')') {
                continue;
            }
            $depth--;
            if ($depth === 0) {
                return $offset;
            }
        }

        return null;
    }

    private static function isIdentifierStart(string $char): bool
    {
        return $char !== '' && (ctype_alpha($char) || $char === '_');
    }

    private static function isIdentifierPart(string $char): bool
    {
        return $char !== '' && (ctype_alnum($char) || $char === '_' || $char === '$');
    }
}
