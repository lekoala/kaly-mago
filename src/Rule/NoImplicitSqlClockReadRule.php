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
 * Static resolution is intentionally one level deep: literals, document and
 * interpolated string literal parts, concatenation operands, literal sprintf or
 * implode pieces, literal class constants exposed by Mago, and a local variable
 * assigned once earlier in the same function body. Dynamic query construction,
 * parameters, properties, method returns, unpacking and transitive helpers are
 * documented false negatives.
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
        private readonly bool $allowColumnDefaults = true,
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
                $this->inspectSqlFragments($context, $extraction['pieces']);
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
        if ($node->kind === NodeKind::Variable) {
            return $this->extractSingleAssignedVariable($context, $source, $node, $depth);
        }

        $literalType = $type?->getLiteralString();
        if ($literalType !== null) {
            return self::sqlExtraction($literalType, $node);
        }

        if ($node->kind === NodeKind::Literal) {
            $child = $source->getChildren($node)[0] ?? null;

            return $child === null ? self::emptySqlExtraction() : $this->extractSqlExpression($context, $source, $child, null, $depth + 1);
        }

        if ($node->kind === NodeKind::LiteralString) {
            $literal = $source->getLiteralString($node) ?? trim($source->getText($node), "'\"");

            return self::sqlExtraction($literal, $node);
        }

        if (
            $node->kind === NodeKind::CompositeString
            || $node->kind === NodeKind::DocumentString
            || $node->kind === NodeKind::InterpolatedString
        ) {
            $pieces = [];
            foreach ($source->getDescendants($node, NodeKind::LiteralStringPart) as $part) {
                $text = $source->getText($part);
                if ($text !== '') {
                    $pieces[] = ['text' => $text, 'node' => $part, 'joinPrevious' => false];
                }
            }

            return ['pieces' => $pieces, 'startsStatic' => false, 'endsStatic' => false];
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

        if ($node->kind === NodeKind::Array || $node->kind === NodeKind::LegacyArray) {
            $pieces = [];
            foreach ($source->getDescendants($node, NodeKind::LiteralString) as $literal) {
                $extraction = $this->extractSqlExpression($context, $source, $literal, null, $depth + 1);
                $pieces = array_merge($pieces, $extraction['pieces']);
            }

            return ['pieces' => $pieces, 'startsStatic' => false, 'endsStatic' => false];
        }

        if ($node->kind === NodeKind::Access || $node->kind === NodeKind::ClassConstantAccess) {
            return $this->extractClassConstant($context, $source, $node, $depth);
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
        if ($name !== 'sprintf' && $name !== 'implode' && $name !== 'join') {
            return self::emptySqlExtraction();
        }

        $pieces = [];
        foreach ($call->arguments as $argument) {
            if ($argument->unpacked) {
                continue;
            }
            $extraction = $this->extractSqlExpression($context, $source, $argument->value, null, $depth + 1);
            $pieces = array_merge($pieces, $extraction['pieces']);
        }

        return ['pieces' => $pieces, 'startsStatic' => false, 'endsStatic' => false];
    }

    /** @return array{pieces: list<array{text: string, node: Node, joinPrevious: bool}>, startsStatic: bool, endsStatic: bool} */
    private function extractClassConstant(NodeAnalysisContext $context, SourceFile $source, Node $node, int $depth): array
    {
        $node = self::unwrap($source, $node);
        if ($node->kind === NodeKind::Access) {
            $next = $source->getChildren($node)[0] ?? null;
            if ($next === null) {
                return self::emptySqlExtraction();
            }
            $node = self::unwrap($source, $next);
        }
        if ($node->kind !== NodeKind::ClassConstantAccess) {
            return self::emptySqlExtraction();
        }

        $children = $source->getChildren($node);
        $receiver = $children[0] ?? null;
        $selector = $children[1] ?? null;
        if ($receiver === null || $selector === null) {
            return self::emptySqlExtraction();
        }

        $constantNode = $source->getFirstDescendant($selector, NodeKind::LocalIdentifier);
        $class = $this->constantReceiverClass($source, $node, $receiver);
        if ($constantNode === null || $class === null) {
            return self::emptySqlExtraction();
        }

        $constant = trim($source->getText($constantNode));
        $metadata = $context->codebase->getClassConstant($class, $constant);
        $literal = $metadata?->inferredType?->getLiteralString();
        if ($literal !== null) {
            return self::sqlExtraction($literal, $node);
        }

        return $this->extractLocalConstantDefinition($context, $source, $node, $constant, $depth);
    }

    private function constantReceiverClass(SourceFile $source, Node $access, Node $receiver): ?string
    {
        $unwrapped = self::unwrap($source, $receiver);
        $keyword = strtolower(trim($source->getText($unwrapped)));
        if ($keyword === 'self' || $keyword === 'static' || $keyword === 'parent') {
            foreach ($source->getAncestors($access) as $ancestor) {
                if (
                    $ancestor->kind !== NodeKind::Class_
                    && $ancestor->kind !== NodeKind::Interface
                    && $ancestor->kind !== NodeKind::Trait
                    && $ancestor->kind !== NodeKind::Enum
                ) {
                    continue;
                }

                foreach ($source->getChildren($ancestor) as $child) {
                    if ($child->kind !== NodeKind::LocalIdentifier) {
                        continue;
                    }

                    return strtolower(ltrim($source->getResolvedName($child)?->name ?? $source->getText($child), '\\'));
                }
            }

            return null;
        }

        return NameResolver::className($source, $receiver);
    }

    /** @return array{pieces: list<array{text: string, node: Node, joinPrevious: bool}>, startsStatic: bool, endsStatic: bool} */
    private function extractLocalConstantDefinition(
        NodeAnalysisContext $context,
        SourceFile $source,
        Node $access,
        string $constant,
        int $depth,
    ): array {
        $classLike = null;
        foreach ($source->getAncestors($access) as $ancestor) {
            if (
                $ancestor->kind === NodeKind::Class_
                || $ancestor->kind === NodeKind::Interface
                || $ancestor->kind === NodeKind::Trait
                || $ancestor->kind === NodeKind::Enum
            ) {
                $classLike = $ancestor;
                break;
            }
        }
        if ($classLike === null) {
            return self::emptySqlExtraction();
        }

        foreach ($source->getDescendants($classLike, NodeKind::ClassLikeConstantItem) as $item) {
            $children = $source->getChildren($item);
            $name = null;
            $value = null;
            foreach ($children as $child) {
                if ($child->kind === NodeKind::LocalIdentifier && $name === null) {
                    $name = trim($source->getText($child));
                    continue;
                }
                if ($name !== null && $value === null) {
                    $value = $child;
                }
            }
            if ($name !== $constant || $value === null) {
                continue;
            }

            return $this->extractSqlExpression($context, $source, $value, null, $depth + 1);
        }

        return self::emptySqlExtraction();
    }

    /** @return array{pieces: list<array{text: string, node: Node, joinPrevious: bool}>, startsStatic: bool, endsStatic: bool} */
    private function extractSingleAssignedVariable(NodeAnalysisContext $context, SourceFile $source, Node $variable, int $depth): array
    {
        $name = self::directVariableName($source, $variable);
        if ($name === null) {
            return self::emptySqlExtraction();
        }

        $container = $this->variableScope($source, $variable);
        if ($container === null) {
            return self::emptySqlExtraction();
        }

        $assignments = [];
        foreach ($source->getDescendants($container, NodeKind::Assignment) as $assignment) {
            if (!$this->assignmentBelongsToScope($source, $assignment, $container)) {
                continue;
            }
            $children = $source->getChildren($assignment);
            $operator = null;
            foreach ($children as $index => $child) {
                if ($child->kind === NodeKind::AssignmentOperator) {
                    $operator = $index;
                    break;
                }
            }
            if ($operator === null || !array_key_exists($operator - 1, $children) || !array_key_exists($operator + 1, $children)) {
                continue;
            }
            if (self::directVariableName($source, $children[$operator - 1]) !== $name) {
                continue;
            }
            if ($assignment->span->end > $variable->span->start) {
                continue;
            }
            $assignments[] = $children[$operator + 1];
        }

        if (count($assignments) !== 1) {
            return self::emptySqlExtraction();
        }

        return $this->extractSqlExpression($context, $source, $assignments[0], null, $depth + 1);
    }

    private function variableScope(SourceFile $source, Node $node): ?Node
    {
        $program = null;
        foreach ($source->getAncestors($node) as $ancestor) {
            if ($ancestor->kind === NodeKind::Program) {
                $program = $ancestor;
                continue;
            }
            if (
                $ancestor->kind === NodeKind::Method
                || $ancestor->kind === NodeKind::Function
                || $ancestor->kind === NodeKind::Closure
                || $ancestor->kind === NodeKind::ArrowFunction
            ) {
                return $ancestor;
            }
        }

        return $program;
    }

    private function assignmentBelongsToScope(SourceFile $source, Node $assignment, Node $container): bool
    {
        $scope = $this->variableScope($source, $assignment);

        return $scope !== null && $scope->id === $container->id;
    }

    private static function directVariableName(SourceFile $source, Node $node): ?string
    {
        $node = self::unwrap($source, $node);
        if ($node->kind === NodeKind::DirectVariable) {
            return trim($source->getText($node));
        }
        if ($node->kind !== NodeKind::Variable) {
            return null;
        }

        $child = $source->getChildren($node)[0] ?? null;
        if ($child === null || $child->kind !== NodeKind::DirectVariable) {
            return null;
        }

        return trim($source->getText($child));
    }

    /** @param list<array{text: string, node: Node, joinPrevious: bool}> $pieces */
    private function inspectSqlFragments(NodeAnalysisContext $context, array $pieces): void
    {
        $segments = [];
        $sql = null;
        $map = [];
        foreach ($pieces as $piece) {
            if (!$piece['joinPrevious'] || $sql === null) {
                if ($sql !== null) {
                    $segments[] = ['sql' => $sql, 'map' => $map];
                }
                $sql = '';
                $map = [];
            }

            $start = strlen($sql);
            $sql .= $piece['text'];
            $map[] = [
                'start' => $start,
                'end' => $start + strlen($piece['text']),
                'node' => $piece['node'],
            ];
        }
        if ($sql !== null) {
            $segments[] = ['sql' => $sql, 'map' => $map];
        }

        foreach ($segments as $segment) {
            foreach ($this->dialect->scan($segment['sql']) as $match) {
                $node = null;
                foreach ($segment['map'] as $part) {
                    if ($part['end'] > $part['start'] && $match['offset'] >= $part['start'] && $match['offset'] < $part['end']) {
                        $node = $part['node'];
                        break;
                    }
                }
                if ($node === null) {
                    continue;
                }

                $this->reportSqlMatch($context, $segment['sql'], $match, $node);
            }
        }
    }

    /** @param array{token: string, offset: int, length: int} $match */
    private function reportSqlMatch(NodeAnalysisContext $context, string $sql, array $match, Node $node): void
    {
        if ($this->allowColumnDefaults && preg_match('/\bdefault\s*$/i', substr($sql, 0, $match['offset'])) === 1) {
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
