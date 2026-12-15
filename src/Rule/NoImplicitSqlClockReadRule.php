<?php

declare(strict_types=1);

namespace Kaly\Mago\Rule;

use InvalidArgumentException;
use Kaly\Mago\Internal\MethodTargetValidator;
use Kaly\Mago\Internal\NameResolver;
use Kaly\Mago\Internal\SourcePath;
use Kaly\Mago\Lifecycle\LifecycleSyntax;
use Mago\Sdk\Analyzer\AfterAnalysisContext;
use Mago\Sdk\Analyzer\FileAnalysisRequirement;
use Mago\Sdk\Analyzer\MethodCallAnalysisHook;
use Mago\Sdk\Analyzer\MethodTarget;
use Mago\Sdk\Analyzer\NodeAnalysisContext;
use Mago\Sdk\Analyzer\Plugin;
use Mago\Sdk\Analyzer\PluginDefinition;
use Mago\Sdk\Analyzer\PluginRegistry;
use Mago\Sdk\Analyzer\Type;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\SourceLocation;
use Mago\Sdk\Syntax\CallArgument;
use Mago\Sdk\Syntax\CallExpression;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/**
 * SQL sent to a configured database execution method must not ask the database
 * for its own clock. An application that injects time otherwise loses control
 * of time exactly at the persistence boundary.
 *
 * Static resolution is intentionally one level deep: literals, statically
 * visible document/interpolated string and concatenation prefixes, statically
 * evaluable sprintf or implode calls, and constants or variables whose literal
 * value is exposed by Mago's native type inference. Dynamic query construction,
 * parameters, properties, method returns, unpacking, transitive helpers and SQL
 * fragments after a dynamic boundary are documented false negatives.
 *
 * @mago-expect lint:too-many-methods — sink resolution, static SQL extraction and path scope stay separate.
 * @mago-expect lint:excessive-parameter-list — each constructor parameter is an independent consumer-facing rule setting.
 * @mago-expect lint:cyclomatic-complexity — static SQL extraction has one branch per supported expression shape.
 * @mago-expect lint:kan-defect — the score follows those expression shapes, not a business workflow.
 */
final class NoImplicitSqlClockReadRule implements Plugin, MethodCallAnalysisHook, MethodTargetValidator
{
    public const string CODE = 'kaly/no-implicit-sql-clock-read';

    /** @var list<string> */
    public const array DOCTRINE_DBAL_SINKS = [
        'Doctrine\\DBAL\\Connection::executeQuery',
        'Doctrine\\DBAL\\Connection::executeStatement',
        'Doctrine\\DBAL\\Connection::executeCacheQuery',
        'Doctrine\\DBAL\\Connection::fetchAssociative',
        'Doctrine\\DBAL\\Connection::fetchNumeric',
        'Doctrine\\DBAL\\Connection::fetchOne',
        'Doctrine\\DBAL\\Connection::fetchAllAssociative',
        'Doctrine\\DBAL\\Connection::fetchAllNumeric',
        'Doctrine\\DBAL\\Connection::fetchAllKeyValue',
        'Doctrine\\DBAL\\Connection::fetchAllAssociativeIndexed',
        'Doctrine\\DBAL\\Connection::fetchFirstColumn',
        'Doctrine\\DBAL\\Connection::iterateAssociative',
        'Doctrine\\DBAL\\Connection::iterateNumeric',
        'Doctrine\\DBAL\\Connection::iterateColumn',
        'Doctrine\\DBAL\\Connection::prepare',
    ];

    /** @var list<string> */
    public const array KALY_DB_SINKS = [
        'Kaly\\Db\\Database::execute',
        'Kaly\\Db\\Database::executeScript',
        'Kaly\\Db\\Database::fetchOne',
        'Kaly\\Db\\Database::fetchAll',
        'Kaly\\Db\\Database::fetchValue',
        'Kaly\\Db\\Database::fetchColumn',
        'Kaly\\Db\\Database::fetchPairs',
        'Kaly\\Db\\Database::iterate',
    ];

    /** @var list<string> */
    public const array DOCTRINE_DQL_SINKS = [
        'Doctrine\\ORM\\EntityManagerInterface::createQuery',
        'Doctrine\\ORM\\QueryBuilder::where#*',
        'Doctrine\\ORM\\QueryBuilder::andWhere#*',
        'Doctrine\\ORM\\QueryBuilder::orWhere#*',
        'Doctrine\\ORM\\QueryBuilder::having#*',
        'Doctrine\\ORM\\QueryBuilder::set#1',
        'Doctrine\\ORM\\QueryBuilder::select#*',
        'Doctrine\\ORM\\QueryBuilder::addSelect#*',
        'Doctrine\\ORM\\QueryBuilder::orderBy',
    ];

    /** @var non-empty-list<MethodTarget> */
    private readonly array $targets;

    /** @var non-empty-list<array{class: string, method: string, argument: int|null, label: string}> */
    private readonly array $sinks;

    private readonly SqlClockDialect $dialect;
    private readonly SqlClockTargetValidator $targetValidator;
    private readonly bool $validateUnknownClasses;

    /**
     * @param list<string>|null $sqlSinks `Class::method`, `Class::method#argument` or `Class::method#*`; null enables the DBAL preset
     * @param list<string> $sourceRoots Roots whose SQL execution calls must bind time explicitly
     * @param list<string> $allowedFiles Exact files exempted from the policy
     * @param list<string> $allowedDirectories Directories exempted from the policy
     */
    public function __construct(
        ?array $sqlSinks = null,
        private readonly array $sourceRoots = ['src', 'modules'],
        private readonly array $allowedFiles = [],
        private readonly array $allowedDirectories = [],
        ?SqlClockDialect $dialect = null,
        private readonly bool $allowColumnDefaults = false,
    ) {
        $this->validateUnknownClasses = $sqlSinks !== null;
        $sqlSinks ??= self::DOCTRINE_DBAL_SINKS;
        if ($sqlSinks === []) {
            throw new InvalidArgumentException('NoImplicitSqlClockReadRule requires at least one SQL sink');
        }

        $targets = [];
        $targetKeys = [];
        $sinks = [];
        foreach ($sqlSinks as $sink) {
            $parsed = self::parseSink($sink);
            $sinks[] = $parsed;
            $targetKey = strtolower($parsed['class'] . '::' . $parsed['method']);
            if (!array_key_exists($targetKey, $targetKeys)) {
                $targetKeys[$targetKey] = true;
                $targets[] = MethodTarget::exact($parsed['class'], $parsed['method']);
            }
        }

        $this->targets = $targets;
        $this->sinks = $sinks;
        $this->dialect = $dialect ?? SqlClockDialect::postgres();
        $this->targetValidator = new SqlClockTargetValidator($this->sinks, $this->validateUnknownClasses);
    }

    public function getDefinition(): PluginDefinition
    {
        return new PluginDefinition(
            'kaly',
            'Kaly SQL clock rules',
            'Reports database clock reads in SQL passed to configured execution methods',
        );
    }

    public function register(PluginRegistry $registry): void
    {
        $registry->registerMethodCallAnalysisHook($this);
        $registry->registerAfterAnalysisHook($this->targetValidator);
    }

    /** @return non-empty-list<MethodTarget> */
    public function getTargets(): array
    {
        return $this->targets;
    }

    /** @return list<FileAnalysisRequirement> */
    public function getRequirements(): array
    {
        return [
            FileAnalysisRequirement::TargetSubtree,
            FileAnalysisRequirement::SourceText,
            FileAnalysisRequirement::ReceiverType,
            FileAnalysisRequirement::ArgumentTypes,
        ];
    }

    public function analyze(NodeAnalysisContext $context): void
    {
        $source = $context->analysis->getSourceFile();
        if (!$this->inScope(SourcePath::normalize($source->path))) {
            return;
        }

        $node = LifecycleSyntax::fullSourceNode($source, $context->node);
        if ($node === null) {
            return;
        }
        $call = CallExpression::fromExpression($source, $node);
        if ($call === null) {
            return;
        }
        $method = strtolower((string) $call->getName($source));
        if ($method === '') {
            return;
        }

        foreach ($this->sinks as $sink) {
            if (strtolower($sink['method']) !== $method || !$this->receiverMatches($context, $sink['class'])) {
                continue;
            }

            foreach ($this->sqlArguments($context, $call, $sink) as $argument) {
                if ($argument->unpacked) {
                    continue;
                }

                $type = $context->argumentTypes[$argument->index] ?? null;
                $extraction = $this->extractSqlExpression($context, $source, $argument->value, $type);
                $this->inspectSqlFragments($context, $extraction);
            }
        }
    }

    public function validateTargets(AfterAnalysisContext $context, SourceLocation $configurationLocation): void
    {
        $this->targetValidator->validateTargets($context, $configurationLocation);
    }

    /** @return array{class: string, method: string, argument: int|null, label: string} */
    private static function parseSink(string $sink): array
    {
        if (preg_match('/^([^:]+)::([^:#]+)(?:#([0-9]+|\*))?$/', $sink, $match) !== 1) {
            throw new InvalidArgumentException('SQL sinks must use the Class::method, Class::method#argument or Class::method#* form');
        }

        $class = ltrim($match[1], '\\');
        $method = $match[2];
        if (!array_key_exists(3, $match)) {
            $argument = 0;
        } elseif ($match[3] === '*') {
            $argument = null;
        } else {
            $argument = (int) $match[3];
        }

        return [
            'class' => $class,
            'method' => $method,
            'argument' => $argument,
            'label' => $class . '::' . $method . '#' . ($argument ?? '*'),
        ];
    }

    private function receiverMatches(NodeAnalysisContext $context, string $class): bool
    {
        $receiverType = $context->receiverType;
        if ($receiverType === null) {
            return false;
        }

        $targetType = Type::namedObject($class);

        return $context->types->canBeIdentical($receiverType, $targetType) || $context->types->isContainedBy($receiverType, $targetType);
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
     * @param array{class: string, method: string, argument: int|null, label: string} $sink
     * @return list<CallArgument>
     */
    private function sqlArguments(NodeAnalysisContext $context, CallExpression $call, array $sink): array
    {
        if ($sink['argument'] === null) {
            return $call->arguments;
        }

        $names = [];
        $method = $context->codebase->getDeclaringMethod($sink['class'], $sink['method']);
        if ($method !== null && array_key_exists($sink['argument'], $method->parameters)) {
            $names[] = ltrim($method->parameters[$sink['argument']]->name, '$');
        }
        if ($sink['argument'] === 0) {
            foreach (['sql', 'query', 'statement'] as $conventionalName) {
                if (!in_array($conventionalName, $names, true)) {
                    $names[] = $conventionalName;
                }
            }
        }

        if ($names === []) {
            $argument = $call->getArgument($sink['argument']);

            return $argument === null ? [] : [$argument];
        }

        foreach ($names as $name) {
            $argument = $call->getArgument($sink['argument'], $name);
            if ($argument !== null) {
                return [$argument];
            }
        }

        return [];
    }

    /**
     * Extracts statically visible SQL fragments without following the query through helpers.
     *
     * @return array{pieces: list<array{text: string, node: Node, joinPrevious: bool}>, startsStatic: bool, endsStatic: bool}
     * @mago-expect lint:halstead — extraction is intentionally explicit about each static SQL expression shape.
     */
    private function extractSqlExpression(
        NodeAnalysisContext $context,
        SourceFile $source,
        Node $node,
        ?Type $type = null,
        int $depth = 0,
    ): array {
        if ($depth > 8) {
            return self::emptySqlExtraction();
        }

        $node = self::unwrap($source, $node);
        $literalType = $type?->getLiteralString();
        if ($literalType !== null) {
            return self::sqlExtraction($literalType, $node);
        }

        if ($node->kind === NodeKind::Literal) {
            $child = $source->getChildren($node)[0] ?? null;

            return $child === null ? self::emptySqlExtraction() : $this->extractSqlExpression($context, $source, $child, null, $depth + 1);
        }

        if ($node->kind === NodeKind::LiteralString) {
            $literal = $source->getLiteralString($node);
            if ($literal === null) {
                $text = $source->getText($node);
                $literal = strlen($text) >= 2 ? substr($text, 1, -1) : $text;
            }

            return self::sqlExtraction($literal, $node);
        }

        if (
            $node->kind === NodeKind::CompositeString
            || $node->kind === NodeKind::DocumentString
            || $node->kind === NodeKind::InterpolatedString
        ) {
            $pieces = [];
            $startsStatic = false;
            $endsStatic = false;
            $previousStatic = false;
            $first = true;
            foreach ($source->getDescendants($node, NodeKind::StringPart) as $part) {
                $child = $source->getChildren($part)[0] ?? null;
                $static = $child !== null && $child->kind === NodeKind::LiteralStringPart;
                if ($first) {
                    $startsStatic = $static;
                    $first = false;
                }
                $endsStatic = $static;

                if ($static) {
                    $text = $source->getText($child);
                    if ($text !== '') {
                        $pieces[] = ['text' => $text, 'node' => $child, 'joinPrevious' => $previousStatic];
                    }
                }
                $previousStatic = $static;
            }

            return ['pieces' => $pieces, 'startsStatic' => $startsStatic, 'endsStatic' => $endsStatic];
        }

        if ($node->kind === NodeKind::Binary) {
            $children = $source->getChildren($node);
            $operator = null;
            foreach ($children as $index => $child) {
                if ($child->kind === NodeKind::BinaryOperator) {
                    $operator = $index;
                    break;
                }
            }
            if ($operator === null || trim($source->getText($children[$operator])) !== '.') {
                return self::emptySqlExtraction();
            }

            $left = array_key_exists($operator - 1, $children)
                ? $this->extractSqlExpression($context, $source, $children[$operator - 1], null, $depth + 1)
                : self::emptySqlExtraction();
            $right = array_key_exists($operator + 1, $children)
                ? $this->extractSqlExpression($context, $source, $children[$operator + 1], null, $depth + 1)
                : self::emptySqlExtraction();
            $pieces = array_merge($left['pieces'], $right['pieces']);
            $boundary = count($left['pieces']);
            if ($boundary > 0 && $right['pieces'] !== [] && $left['endsStatic'] && $right['startsStatic']) {
                $pieces[$boundary]['joinPrevious'] = true;
            }

            return [
                'pieces' => $pieces,
                'startsStatic' => $left['startsStatic'],
                'endsStatic' => $right['endsStatic'],
            ];
        }

        if ($node->kind === NodeKind::Call) {
            $child = $source->getChildren($node)[0] ?? null;
            if ($child !== null) {
                return $this->extractSqlExpression($context, $source, $child, null, $depth + 1);
            }

            return self::emptySqlExtraction();
        }

        if ($node->kind === NodeKind::FunctionCall) {
            return $this->extractFunctionPieces($context, $source, $node, $depth);
        }

        return self::emptySqlExtraction();
    }

    /** @return array{pieces: list<array{text: string, node: Node, joinPrevious: bool}>, startsStatic: bool, endsStatic: bool} */
    private static function emptySqlExtraction(): array
    {
        return ['pieces' => [], 'startsStatic' => false, 'endsStatic' => false];
    }

    /** @return array{pieces: list<array{text: string, node: Node, joinPrevious: bool}>, startsStatic: bool, endsStatic: bool} */
    private static function sqlExtraction(string $text, Node $node): array
    {
        return [
            'pieces' => [['text' => $text, 'node' => $node, 'joinPrevious' => false]],
            'startsStatic' => true,
            'endsStatic' => true,
        ];
    }

    /** @return array{pieces: list<array{text: string, node: Node, joinPrevious: bool}>, startsStatic: bool, endsStatic: bool} */
    private function extractFunctionPieces(NodeAnalysisContext $context, SourceFile $source, Node $node, int $depth): array
    {
        $call = CallExpression::fromNode($source, $node);
        $name = NameResolver::functionName($source, $call);

        if ($name === 'sprintf') {
            return $this->extractSprintf($context, $source, $node, $call, $depth);
        }
        if ($name === 'implode' || $name === 'join') {
            return $this->extractImplode($context, $source, $node, $call, $depth);
        }

        return self::emptySqlExtraction();
    }

    /** @return array{pieces: list<array{text: string, node: Node, joinPrevious: bool}>, startsStatic: bool, endsStatic: bool} */
    private function extractSprintf(NodeAnalysisContext $context, SourceFile $source, Node $node, CallExpression $call, int $depth): array
    {
        $formatArgument = $call->getArgument(0, 'format');
        if ($formatArgument === null) {
            return self::emptySqlExtraction();
        }

        $format = self::exactStaticText($this->extractSqlExpression($context, $source, $formatArgument->value, null, $depth + 1));
        if ($format === null) {
            return self::emptySqlExtraction();
        }

        $values = [];
        foreach ($call->arguments as $argument) {
            if ($argument->index === 0) {
                continue;
            }
            if ($argument->unpacked || $argument->name !== null) {
                return self::emptySqlExtraction();
            }

            $value = self::exactStaticText($this->extractSqlExpression($context, $source, $argument->value, null, $depth + 1));
            if ($value === null) {
                return self::emptySqlExtraction();
            }
            $values[] = $value;
        }

        try {
            $sql = sprintf($format, ...$values);
        } catch (\Throwable) {
            return self::emptySqlExtraction();
        }

        return self::sqlExtraction($sql, $node);
    }

    /** @return array{pieces: list<array{text: string, node: Node, joinPrevious: bool}>, startsStatic: bool, endsStatic: bool} */
    private function extractImplode(NodeAnalysisContext $context, SourceFile $source, Node $node, CallExpression $call, int $depth): array
    {
        $separatorArgument = $call->getArgument(0, 'separator');
        $arrayArgument = $call->getArgument(1, 'array');
        $separator = null;
        if ($arrayArgument === null) {
            if ($separatorArgument === null || $separatorArgument->name !== null || count($call->arguments) !== 1) {
                return self::emptySqlExtraction();
            }

            $arrayArgument = $separatorArgument;
            $separator = '';
        }
        if ($separatorArgument === null) {
            return self::emptySqlExtraction();
        }

        $separator ??= self::exactStaticText($this->extractSqlExpression($context, $source, $separatorArgument->value, null, $depth + 1));
        $values = $this->extractStaticArrayValues($context, $source, $arrayArgument->value, $depth);
        if ($separator === null || $values === null) {
            return self::emptySqlExtraction();
        }

        return self::sqlExtraction(implode($separator, $values), $node);
    }

    /**
     * @return list<string>|null
     */
    private function extractStaticArrayValues(NodeAnalysisContext $context, SourceFile $source, Node $node, int $depth): ?array
    {
        $array = self::unwrap($source, $node);
        if ($array->kind !== NodeKind::Array && $array->kind !== NodeKind::LegacyArray) {
            return null;
        }

        $values = [];
        $keyed = null;
        $keys = [];
        foreach ($source->getChildren($array) as $element) {
            if ($element->kind === NodeKind::ArrayElement) {
                $element = $source->getChildren($element)[0] ?? $element;
            }

            $elementChildren = $source->getChildren($element);
            $valueNode = null;
            if ($element->kind === NodeKind::ValueArrayElement) {
                if ($keyed === true) {
                    return null;
                }
                $keyed = false;
                $valueNode = $elementChildren[0] ?? null;
            } elseif ($element->kind === NodeKind::KeyValueArrayElement) {
                if ($keyed === false) {
                    return null;
                }
                $keyed = true;
                $keyNode = $elementChildren[0] ?? null;
                $key = $keyNode === null ? null : self::staticArrayKey($source, $keyNode);
                if ($key === null || array_key_exists($key, $keys)) {
                    return null;
                }
                $keys[$key] = true;
                $valueNode = $elementChildren[1] ?? null;
            }
            if ($valueNode === null) {
                return null;
            }

            $value = self::exactStaticText($this->extractSqlExpression($context, $source, $valueNode, null, $depth + 1));
            if ($value === null) {
                return null;
            }
            $values[] = $value;
        }

        return $values;
    }

    private static function staticArrayKey(SourceFile $source, Node $node): string|int|null
    {
        $node = self::unwrap($source, $node);
        if ($node->kind === NodeKind::Literal) {
            $node = $source->getChildren($node)[0] ?? $node;
        }

        if ($node->kind === NodeKind::LiteralString) {
            $literal = $source->getLiteralString($node);
            if ($literal === null) {
                $text = trim($source->getText($node));
                if (strlen($text) < 2 || $text[0] !== "'" && $text[0] !== '"' || $text[strlen($text) - 1] !== $text[0]) {
                    return null;
                }
                $literal = substr($text, 1, -1);
                if (str_contains($literal, "\\") || str_contains($literal, $text[0]) || $text[0] === '"' && str_contains($literal, '$')) {
                    return null;
                }
            }

            return preg_match('/^[+-]?\d+$/', $literal) === 1 ? null : $literal;
        }

        if ($node->kind === NodeKind::LiteralInteger) {
            $text = str_replace('_', '', trim($source->getText($node)));

            return preg_match('/^\d+$/', $text) === 1 ? (int) $text : null;
        }

        return null;
    }

    /** @param array{pieces: list<array{text: string, node: Node, joinPrevious: bool}>, startsStatic: bool, endsStatic: bool} $extraction */
    private static function exactStaticText(array $extraction): ?string
    {
        if ($extraction['pieces'] === [] || !$extraction['startsStatic'] || !$extraction['endsStatic']) {
            return null;
        }

        $text = '';
        foreach ($extraction['pieces'] as $index => $piece) {
            if ($index > 0 && !$piece['joinPrevious']) {
                return null;
            }
            $text .= $piece['text'];
        }

        return $text;
    }

    /** @param array{pieces: list<array{text: string, node: Node, joinPrevious: bool}>, startsStatic: bool, endsStatic: bool} $extraction */
    private function inspectSqlFragments(NodeAnalysisContext $context, array $extraction): void
    {
        if (!$extraction['startsStatic'] || $extraction['pieces'] === []) {
            return;
        }

        $pieces = [];
        $truncated = !$extraction['endsStatic'];
        foreach ($extraction['pieces'] as $index => $piece) {
            if ($index > 0 && !$piece['joinPrevious']) {
                $truncated = true;
                break;
            }
            $pieces[] = $piece;
        }

        $sql = '';
        $map = [];
        foreach ($pieces as $piece) {
            $start = strlen($sql);
            $sql .= $piece['text'];
            $map[] = [
                'start' => $start,
                'end' => $start + strlen($piece['text']),
                'node' => $piece['node'],
            ];
        }

        foreach ($this->dialect->scan($sql) as $match) {
            $matchEnd = $match['offset'] + $match['length'];
            if ($truncated && $matchEnd === strlen($sql) && $matchEnd > 0) {
                $lastByte = $sql[$matchEnd - 1];
                if (ctype_alnum($lastByte) || $lastByte === '_' || $lastByte === '$' || $lastByte === "'") {
                    continue;
                }
            }

            $node = null;
            foreach ($map as $part) {
                if ($part['end'] > $part['start'] && $match['offset'] >= $part['start'] && $match['offset'] < $part['end']) {
                    $node = $part['node'];
                    break;
                }
            }
            if ($node === null) {
                continue;
            }

            $this->reportSqlMatch($context, $match, $node);
        }
    }

    /** @param array{token: string, offset: int, length: int, columnDefault: bool} $match */
    private function reportSqlMatch(NodeAnalysisContext $context, array $match, Node $node): void
    {
        if ($this->allowColumnDefaults && $match['columnDefault']) {
            return;
        }

        $token = $match['token'];
        $context->report(
            Level::Warning,
            'no-implicit-sql-clock-read',
            Issue::new(
                "SQL `{$token}` reads the database clock, not the application clock; `now()` and `clock_timestamp()` are distinct database clocks.",
                $node->span,
            )->withHelp("Bind the caller's instant as a parameter and capture it once per use case."),
        );
    }

    private static function unwrap(SourceFile $source, Node $node): Node
    {
        while ($node->kind === NodeKind::Expression || $node->kind === NodeKind::Parenthesized) {
            $next = $source->getChildren($node)[0] ?? null;
            if ($next === null) {
                return $node;
            }
            $node = $next;
        }

        return $node;
    }
}
