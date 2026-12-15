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
        );
    }

    public static function mysql(): self
    {
        return new self(
            clockFunctions: ['now', 'sysdate', 'curdate', 'curtime', 'utc_timestamp', 'utc_date'],
            clockKeywords: ['current_timestamp', 'current_date', 'current_time', 'localtime', 'localtimestamp'],
            emptyArgumentClockFunctions: ['unix_timestamp'],
        );
    }

    public static function sqlite(): self
    {
        return new self(clockKeywords: ['current_timestamp', 'current_date', 'current_time'], nowInputFunctions: [
            'date',
            'time',
            'datetime',
            'julianday',
            'strftime',
            'unixepoch',
        ]);
    }

    public static function doctrineDql(): self
    {
        return new self(clockFunctions: ['current_date', 'current_time', 'current_timestamp']);
    }

    /**
     * Finds clock reads in SQL text.
     *
     * @return list<array{token: string, offset: int, length: int}>
     * @mago-expect lint:halstead — the scanner is intentionally explicit about SQL lexical forms.
     */
    public function scan(string $sql): array
    {
        $matches = [];
        $quotedStrings = [];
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
                $offset = self::skipBlockComment($sql, $offset + 2);
                continue;
            }
            if ($char === "'") {
                [$offset, $quotedStrings[]] = self::readSingleQuotedString($sql, $offset);
                continue;
            }
            if ($char === '"') {
                $offset = self::skipDoubleQuotedIdentifier($sql, $offset + 1);
                continue;
            }
            if ($char === '$') {
                $dollarEnd = self::skipDollarQuotedString($sql, $offset);
                if ($dollarEnd !== null) {
                    $offset = $dollarEnd;
                    continue;
                }
                if (preg_match('/\G\$[0-9]+/', $sql, $match, 0, $offset) === 1) {
                    $offset += strlen($match[0]);
                    continue;
                }
            }
            if ($char === '?' || $char === ':' && self::isIdentifierStart($sql[$offset + 1] ?? '')) {
                $offset = self::skipPlaceholder($sql, $offset);
                continue;
            }

            if (!self::isIdentifierStart($char)) {
                $offset++;
                continue;
            }

            $end = $offset + 1;
            while ($end < $length && self::isIdentifierPart($sql[$end])) {
                $end++;
            }
            $word = substr($sql, $offset, $end - $offset);
            $lower = strtolower($word);
            $next = self::nextNonSpace($sql, $end);

            if ($this->isQualified($sql, $offset, $next)) {
                $offset = $end;
                continue;
            }

            if (array_key_exists($lower, $this->clockKeywords)) {
                $tokenEnd = $end;
                if (($sql[$next] ?? '') === '(') {
                    $close = self::closingParenthesis($sql, $next);
                    $tokenEnd = $close === null ? $end : $close + 1;
                }
                $matches[] = self::match($offset, $tokenEnd, $lower);
            } elseif (array_key_exists($lower, $this->clockFunctions) && ($sql[$next] ?? '') === '(') {
                $close = self::closingParenthesis($sql, $next);
                $tokenEnd = $close === null ? $end : $close + 1;
                $matches[] = self::match($offset, $tokenEnd, $lower . '()');
            } elseif (array_key_exists($lower, $this->emptyArgumentClockFunctions) && ($sql[$next] ?? '') === '(') {
                $close = self::closingParenthesis($sql, $next);
                if ($close !== null && trim(substr($sql, $next + 1, $close - $next - 1)) === '') {
                    $matches[] = self::match($offset, $close + 1, $lower . '()');
                }
            } elseif (array_key_exists($lower, $this->nowInputFunctions) && ($sql[$next] ?? '') === '(') {
                $close = self::closingParenthesis($sql, $next);
                if ($close !== null && self::containsNowInput(substr($sql, $next + 1, $close - $next - 1))) {
                    $matches[] = self::match($offset, $close + 1, $lower . "('now')");
                }
            }

            $offset = $end;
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

    /** @return array{token: string, offset: int, length: int} */
    private static function match(int $start, int $end, string $lexeme): array
    {
        return ['token' => $lexeme, 'offset' => $start, 'length' => max(1, $end - $start)];
    }

    private function isQualified(string $sql, int $start, int $next): bool
    {
        $previous = $start - 1;
        while ($previous >= 0 && ctype_space($sql[$previous])) {
            $previous--;
        }

        return $previous >= 0 && $sql[$previous] === '.' || ($sql[$next] ?? '') === '.';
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
    private static function readSingleQuotedString(string $sql, int $start): array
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
            if ($sql[$offset] === '\\' && ($offset + 1) < $length) {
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

    private static function skipBlockComment(string $sql, int $offset): int
    {
        $end = strpos($sql, '*/', $offset);

        return $end === false ? strlen($sql) : $end + 2;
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

    private static function closingParenthesis(string $sql, int $opening): ?int
    {
        $depth = 0;
        $length = strlen($sql);
        for ($offset = $opening; $offset < $length; $offset++) {
            if ($sql[$offset] === "'") {
                [$offset] = self::readSingleQuotedString($sql, $offset);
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
