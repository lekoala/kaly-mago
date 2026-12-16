<?php

declare(strict_types=1);

namespace Kaly\Mago\Explore;

/**
 * Lightweight declaration indexer used by the experimental explorer.
 *
 * It intentionally extracts declarations and direct lexical evidence only; it is
 * not a type checker, a call-graph builder or a replacement for Mago analysis.
 *
 * Each declaration, member, attribute and type form stays explicit because
 * Mago 1.66 exposes no batch read-only navigation API for this experiment.
 *
 * @internal
 * @experimental
 *
 * @mago-expect lint:cyclomatic-complexity — one branch per PHP declaration and member form keeps lexical evidence extraction explicit.
 * @mago-expect lint:kan-defect — the score follows those PHP source forms, not a runtime business workflow.
 * @mago-expect lint:too-many-methods — token, member, attribute and exact-range extraction remain separate review units.
 * @mago-expect lint:excessive-parameter-list — token stream, source text and resolution context are independent inputs to the extraction pipeline.
 */
final class PhpSourceIndexer
{
    private readonly ?string $referencePattern;

    /** @param list<string> $referencePrefixes */
    public function __construct(array $referencePrefixes = [])
    {
        $referencePrefixes = array_values(array_unique(array_filter(
            $referencePrefixes,
            static fn(string $prefix): bool => preg_match('/^[A-Z][A-Z0-9]*$/D', $prefix) === 1,
        )));
        $this->referencePattern = $referencePrefixes === []
            ? null
            : '/(?<![A-Za-z0-9_])('
            . implode('|', array_map(static fn(string $prefix): string => preg_quote($prefix, '/'), $referencePrefixes))
            . ')-[0-9]+(?![A-Za-z0-9_])/';
    }

    private const BUILTIN_TYPES = [
        'array' => true,
        'bool' => true,
        'callable' => true,
        'false' => true,
        'float' => true,
        'int' => true,
        'iterable' => true,
        'mixed' => true,
        'never' => true,
        'null' => true,
        'object' => true,
        'self' => true,
        'static' => true,
        'string' => true,
        'true' => true,
        'void' => true,
    ];

    /**
     * @return list<array<string, mixed>>
     */
    public function indexFile(string $path, string $relativePath): array
    {
        $source = file_get_contents($path);
        if ($source === false || !str_contains($source, '<?php')) {
            return [];
        }

        $tokens = $this->tokens($source);
        $namespace = $this->readNamespace($tokens);
        $uses = $this->readUses($source);
        $classRanges = [];
        $declarations = [];

        foreach ($tokens as $index => $token) {
            if (!$this->isClassLikeKeyword($token['id'])) {
                continue;
            }
            if ($this->previousMeaningfulText($tokens, $index) === '::') {
                continue;
            }

            $nameIndex = $this->nextMeaningful($tokens, $index);
            $openSearchIndex = $nameIndex ?? $index;
            if ($nameIndex !== null && $tokens[$nameIndex]['id'] !== T_STRING) {
                $openSearchIndex = $index;
                if ($tokens[$nameIndex]['text'] === '(') {
                    $closeConstructor = $this->findMatching($tokens, $nameIndex, '(', ')');
                    if ($closeConstructor === null) {
                        continue;
                    }
                    $openSearchIndex = $closeConstructor;
                }
            }

            $openIndex = $this->findNextText($tokens, $openSearchIndex, '{');
            $endIndex = $openIndex === null ? null : $this->findMatching($tokens, $openIndex, '{', '}');
            if ($openIndex !== null && $endIndex !== null) {
                $classRanges[] = [$index, $endIndex];
            }
            if ($nameIndex === null || $tokens[$nameIndex]['id'] !== T_STRING) {
                continue;
            }
            $declaration = $this->readClassLike($tokens, $source, $index, $namespace, $uses, $relativePath, $openIndex, $endIndex);
            if ($declaration !== null) {
                $declarations[] = $declaration;
            }
        }

        foreach ($tokens as $index => $token) {
            if (
                $token['id'] !== T_FUNCTION
                || strtolower((string) $this->previousMeaningfulText($tokens, $index)) === 'use'
                || $this->insideAnyRange($index, $classRanges)
            ) {
                continue;
            }
            $nameIndex = $this->functionNameIndex($tokens, $index);
            if ($nameIndex === null) {
                continue;
            }

            $function = $this->readFunctionLike($tokens, $source, $index, $nameIndex, $namespace, $uses, $relativePath, null);
            if ($function !== null) {
                unset($function['tokenEnd'], $function['parameterStart'], $function['parameterEnd']);
                $function['kind'] = 'function';
                $function['fqcn'] = ($namespace === '' ? '' : $namespace . '\\') . $function['name'];
                $declarations[] = $function;
            }
        }

        return $declarations;
    }

    /**
     * @return list<array{id: int|null, text: string, line: int, offset: int}>
     */
    private function tokens(string $source): array
    {
        $result = [];
        $offset = 0;
        $line = 1;
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                [$id, $text, $tokenLine] = $token;
                $line = $tokenLine;
            } else {
                $id = null;
                $text = $token;
                $tokenLine = $line;
            }
            $result[] = [
                'id' => $id,
                'text' => $text,
                'line' => $tokenLine,
                'offset' => $offset,
            ];
            $offset += strlen($text);
            $line += substr_count($text, "\n");
        }

        return $result;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     * @return list<string>
     */
    private function commentLinks(array $tokens, int $startIndex, int $endIndex): array
    {
        if ($this->referencePattern === null) {
            return [];
        }
        $links = [];
        for ($cursor = max(0, $startIndex), $count = min(count($tokens) - 1, $endIndex); $cursor <= $count; ++$cursor) {
            if (!in_array($tokens[$cursor]['id'], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            preg_match_all($this->referencePattern, $tokens[$cursor]['text'], $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($matches as $match) {
                [$id, $offset] = $match[0];
                $before = substr($tokens[$cursor]['text'], max(0, $offset - 32), min(32, $offset));
                if (preg_match('/(?:^|\W)(?:pr|pull\s+request)[\s:.\-]*$/i', $before) === 1) {
                    continue;
                }
                $links[$id] = true;
            }
        }

        return array_keys($links);
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     */
    private function commentStartsMethodPrefix(array $tokens, int $commentIndex): bool
    {
        if (!$this->commentStartsOnOwnLine($tokens, $commentIndex)) {
            return false;
        }

        $modifierIds = [T_FINAL, T_ABSTRACT, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC];
        if (defined('T_READONLY')) {
            $modifierIds[] = T_READONLY;
        }
        $attributeDepth = 0;
        for ($cursor = $commentIndex + 1, $count = count($tokens); $cursor < $count; ++$cursor) {
            $token = $tokens[$cursor];
            if ($attributeDepth > 0) {
                if ($token['text'] === '[') {
                    ++$attributeDepth;
                } elseif ($token['text'] === ']') {
                    --$attributeDepth;
                }
                continue;
            }
            if ($token['id'] === T_WHITESPACE || in_array($token['id'], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if (defined('T_ATTRIBUTE') && $token['id'] === T_ATTRIBUTE) {
                $attributeDepth = 1;
                continue;
            }
            if (in_array($token['id'], $modifierIds, true)) {
                continue;
            }

            return $token['id'] === T_FUNCTION;
        }

        return false;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     */
    private function commentStartsOnOwnLine(array $tokens, int $commentIndex): bool
    {
        for ($previous = $commentIndex - 1; $previous >= 0; --$previous) {
            if ($tokens[$previous]['id'] === T_WHITESPACE) {
                continue;
            }

            return $tokens[$previous]['line'] !== $tokens[$commentIndex]['line'];
        }

        return true;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     */
    private function readNamespace(array $tokens): string
    {
        foreach ($tokens as $index => $token) {
            if ($token['id'] !== T_NAMESPACE) {
                continue;
            }
            $name = '';
            for ($cursor = $index + 1, $count = count($tokens); $cursor < $count; ++$cursor) {
                $text = $tokens[$cursor]['text'];
                if ($text === ';' || $text === '{') {
                    break;
                }
                if ($tokens[$cursor]['id'] === T_WHITESPACE) {
                    continue;
                }
                $name .= $text;
            }

            return trim($name, '\\');
        }

        return '';
    }

    /**
     * @return array<string, string>
     */
    private function readUses(string $source): array
    {
        $firstDeclaration = preg_match(
            '/\b(?:final\s+|abstract\s+|readonly\s+)*?(?:class|interface|trait|enum)\s+[A-Za-z_]/',
            $source,
            $declarationMatch,
            PREG_OFFSET_CAPTURE,
        ) === 1
            ? $declarationMatch[0][1]
            : false;
        $header = $firstDeclaration === false ? $source : substr($source, 0, (int) $firstDeclaration);
        $uses = [];
        if (!preg_match_all('/^use\s+(?!function\s|const\s)([^;]+);/mi', $header, $matches)) {
            return $uses;
        }

        foreach ($matches[1] as $useStatement) {
            foreach (explode(',', trim($useStatement)) as $use) {
                $use = trim($use);
                if ($use === '' || str_contains($use, '{')) {
                    continue;
                }
                $alias = null;
                if (preg_match('/\s+as\s+([A-Za-z_][A-Za-z0-9_]*)$/i', $use, $aliasMatch) === 1) {
                    $alias = $aliasMatch[1];
                    $use = trim(substr($use, 0, -strlen($aliasMatch[0])));
                }
                $use = trim($use, '\\');
                $lastSeparator = strrpos($use, '\\');
                $alias ??= $lastSeparator === false ? $use : substr($use, $lastSeparator + 1);
                $uses[strtolower($alias)] = $use;
            }
        }

        return $uses;
    }

    private function isClassLikeKeyword(?int $id): bool
    {
        return in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT, defined('T_ENUM') ? T_ENUM : -1], true);
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     * @param array<string, string> $uses
     * @return null|array<string, mixed>
     */
    private function readClassLike(
        array $tokens,
        string $source,
        int $index,
        string $namespace,
        array $uses,
        string $relativePath,
        ?int $openIndex = null,
        ?int $endIndex = null,
    ): ?array {
        $nameIndex = $this->nextMeaningful($tokens, $index);
        if ($nameIndex === null) {
            return null;
        }
        $name = $tokens[$nameIndex]['text'];
        $openIndex ??= $this->findNextText($tokens, $nameIndex, '{');
        if ($openIndex === null) {
            return null;
        }
        $endIndex ??= $this->findMatching($tokens, $openIndex, '{', '}');
        if ($endIndex === null) {
            return null;
        }

        $prefixTokenStart = $this->findPrefixTokenStart($tokens, $index);
        $prefixStart = $tokens[$prefixTokenStart]['offset'];
        $prefix = substr($source, $prefixStart, $tokens[$index]['offset'] - $prefixStart);
        $kind = 'class';
        if ($tokens[$index]['id'] === T_INTERFACE) {
            $kind = 'interface';
        } elseif ($tokens[$index]['id'] === T_TRAIT) {
            $kind = 'trait';
        } elseif (defined('T_ENUM') && $tokens[$index]['id'] === T_ENUM) {
            $kind = 'enum';
        }
        $start = $tokens[$index]['offset'];
        $end = $tokens[$endIndex]['offset'] + 1;
        $fqcn = ($namespace === '' ? '' : $namespace . '\\') . $name;
        [$extends, $implements] = $this->readInheritance($tokens, $nameIndex, $openIndex, $namespace, $uses);
        $members = $this->readMembers($tokens, $source, $openIndex, $endIndex, $namespace, $uses, $relativePath, $fqcn);
        $attributes = $this->readAttributes($prefix);
        $templateReferences = $members['templateRefs'];
        foreach ($members['methods'] as $method) {
            array_push($templateReferences, ...$method['templateRefs']);
        }

        return [
            'kind' => $kind,
            'name' => $name,
            'fqcn' => $fqcn,
            'namespace' => $namespace,
            'file' => $relativePath,
            'line' => $tokens[$index]['line'],
            'endLine' => $this->lineAt($source, $end),
            'start' => $start,
            'end' => $end,
            'prefixStart' => $prefixStart,
            'prefixLine' => $this->lineAt($source, $prefixStart),
            'modifiers' => $this->readModifiers($prefix),
            'doc' => $this->readDocSummary($prefix),
            'attributes' => $attributes,
            'extends' => $extends,
            'implements' => $implements,
            'methods' => $members['methods'],
            'enumCases' => $members['enumCases'],
            'properties' => $members['properties'],
            'references' => $this->readReferences($extends, $implements, $members),
            'templateRefs' => array_values(array_unique($templateReferences)),
            'links' => array_values(array_unique(array_merge($this->commentLinks($tokens, $prefixTokenStart, $index), $members['links']))),
        ];
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     * @return array{list<string>, list<string>}
     */
    private function readInheritance(array $tokens, int $nameIndex, int $openIndex, string $namespace, array $uses): array
    {
        $extends = [];
        $implements = [];
        $target = null;
        for ($cursor = $nameIndex + 1; $cursor < $openIndex; ++$cursor) {
            if ($tokens[$cursor]['id'] === T_EXTENDS) {
                $target = 'extends';
                continue;
            }
            if ($tokens[$cursor]['id'] === T_IMPLEMENTS) {
                $target = 'implements';
                continue;
            }
            if ($target !== null && $this->isNameToken($tokens[$cursor]['id'])) {
                $resolved = $this->resolveName($tokens[$cursor]['text'], $namespace, $uses);
                if ($target === 'extends') {
                    $extends[] = $resolved;
                } else {
                    $implements[] = $resolved;
                }
            }
        }

        return [array_values(array_unique($extends)), array_values(array_unique($implements))];
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     * @param array<string, string> $uses
     * @return array{methods: list<array<string, mixed>>, enumCases: list<string>, properties: list<array<string, mixed>>, references: list<string>, templateRefs: list<string>, links: list<string>}
     */
    private function readMembers(
        array $tokens,
        string $source,
        int $openIndex,
        int $endIndex,
        string $namespace,
        array $uses,
        string $relativePath,
        string $owner,
    ): array {
        $methods = [];
        $enumCases = [];
        $properties = [];
        $references = [];
        $templateReferences = [];
        $links = [];
        $pendingMethodLinks = [];
        $depth = 1;
        $interpolationDepth = 0;
        for ($cursor = $openIndex + 1; $cursor < $endIndex; ++$cursor) {
            $text = $tokens[$cursor]['text'];
            if ($this->isInterpolationOpen($tokens[$cursor]['id'])) {
                ++$interpolationDepth;
                continue;
            }
            if ($interpolationDepth > 0) {
                if ($text === '{') {
                    ++$interpolationDepth;
                } elseif ($text === '}') {
                    --$interpolationDepth;
                }
                continue;
            }
            if ($text === '{') {
                ++$depth;
                continue;
            }
            if ($text === '}') {
                --$depth;
                continue;
            }
            if ($tokens[$cursor]['id'] === T_CONSTANT_ENCAPSED_STRING) {
                $templateReference = $this->templateReferenceAt($tokens[$cursor]['text']);
                if ($templateReference !== null) {
                    $templateReferences[] = $templateReference;
                }
            }
            if ($this->isNameToken($tokens[$cursor]['id']) && preg_match('/^[A-Z\\\\]/', $tokens[$cursor]['text']) === 1) {
                $reference = $this->typeReferenceAt($tokens, $cursor, $namespace, $uses);
                if ($reference !== null) {
                    $references[] = $reference;
                }
            }
            if ($depth === 1 && $tokens[$cursor]['id'] === T_COMMENT && $this->commentStartsOnOwnLine($tokens, $cursor)) {
                $commentLinks = $this->commentLinks($tokens, $cursor, $cursor);
                if ($this->commentStartsMethodPrefix($tokens, $cursor)) {
                    array_push($pendingMethodLinks, ...$commentLinks);
                } else {
                    array_push($links, ...$commentLinks);
                }
            }
            if ($depth !== 1) {
                continue;
            }

            if ($tokens[$cursor]['id'] === T_FUNCTION) {
                $nameIndex = $this->functionNameIndex($tokens, $cursor);
                $methodLinks = $pendingMethodLinks;
                $pendingMethodLinks = [];
                if ($nameIndex !== null) {
                    $method = $this->readFunctionLike(
                        $tokens,
                        $source,
                        $cursor,
                        $nameIndex,
                        $namespace,
                        $uses,
                        $relativePath,
                        $owner,
                        $methodLinks,
                    );
                    if ($method !== null) {
                        $methodEndIndex = $method['tokenEnd'];
                        for (
                            $propertyCursor = $method['parameterStart'] + 1;
                            $propertyCursor < $method['parameterEnd'];
                            ++$propertyCursor
                        ) {
                            if ($tokens[$propertyCursor]['id'] !== T_VARIABLE) {
                                continue;
                            }
                            $property = $this->readProperty($tokens, $source, $propertyCursor, $namespace, $uses);
                            if ($property !== null) {
                                $properties[] = $property;
                            }
                        }
                        unset($method['tokenEnd'], $method['parameterStart'], $method['parameterEnd']);
                        $methods[] = $method;
                        $cursor = $methodEndIndex;
                    }
                }
                continue;
            }

            if ($tokens[$cursor]['id'] === T_CASE) {
                $caseIndex = $this->nextMeaningful($tokens, $cursor);
                if ($caseIndex !== null && preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $tokens[$caseIndex]['text']) === 1) {
                    $enumCases[] = $tokens[$caseIndex]['text'];
                }
                continue;
            }

            if ($tokens[$cursor]['id'] === T_VARIABLE) {
                $property = $this->readProperty($tokens, $source, $cursor, $namespace, $uses);
                if ($property !== null) {
                    $properties[] = $property;
                }
            }
        }

        return [
            'methods' => $methods,
            'enumCases' => array_values(array_unique($enumCases)),
            'properties' => $properties,
            'references' => array_values(array_unique($references)),
            'templateRefs' => array_values(array_unique($templateReferences)),
            'links' => array_values(array_unique($links)),
        ];
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     * @param array<string, string> $uses
     * @param list<string> $leadingLinks
     * @return null|array<string, mixed>
     */
    private function readFunctionLike(
        array $tokens,
        string $source,
        int $functionIndex,
        int $nameIndex,
        string $namespace,
        array $uses,
        string $relativePath,
        ?string $owner,
        array $leadingLinks = [],
    ): ?array {
        $openParenthesis = $this->findNextText($tokens, $nameIndex, '(');
        if ($openParenthesis === null) {
            return null;
        }
        $closeParenthesis = $this->findMatching($tokens, $openParenthesis, '(', ')');
        if ($closeParenthesis === null) {
            return null;
        }
        $terminator = null;
        for ($cursor = $closeParenthesis + 1, $count = count($tokens); $cursor < $count; ++$cursor) {
            if ($tokens[$cursor]['text'] === '{' || $tokens[$cursor]['text'] === ';') {
                $terminator = $cursor;
                break;
            }
        }
        if ($terminator === null) {
            return null;
        }

        $hasBody = $tokens[$terminator]['text'] === '{';
        $endIndex = $hasBody ? $this->findMatching($tokens, $terminator, '{', '}') : $terminator;
        if ($endIndex === null) {
            return null;
        }

        $modifierStart = $this->findModifierStart($tokens, $functionIndex);
        $prefixTokenStart = $this->findPrefixTokenStart($tokens, $functionIndex);
        $prefixStart = $tokens[$prefixTokenStart]['offset'];
        $signatureStart = $tokens[$modifierStart]['offset'];
        $signatureEnd = $tokens[$terminator]['offset'];
        $signature = trim(substr($source, $signatureStart, $signatureEnd - $signatureStart));
        $parametersSource = substr(
            $source,
            $tokens[$openParenthesis]['offset'] + 1,
            $tokens[$closeParenthesis]['offset'] - $tokens[$openParenthesis]['offset'] - 1,
        );
        $parameters = $this->readParameters($parametersSource, $namespace, $uses);
        $returnTypes = $this->readReturnTypes($tokens, $source, $closeParenthesis, $terminator, $namespace, $uses);
        $prefix = substr($source, $prefixStart, $tokens[$functionIndex]['offset'] - $prefixStart);
        $visibility = 'public';
        foreach (['private', 'protected', 'public'] as $candidate) {
            if (
                preg_match('/\b' . $candidate . '\b/', substr(
                    $source,
                    $signatureStart,
                    $tokens[$functionIndex]['offset'] - $signatureStart,
                )) === 1
            ) {
                $visibility = $candidate;
                break;
            }
        }

        $start = $tokens[$functionIndex]['offset'];
        $end = $tokens[$endIndex]['offset'] + strlen($tokens[$endIndex]['text']);
        $bodyEvidence = $this->readBodyEvidence($tokens, $functionIndex, $endIndex, $namespace, $uses);

        return [
            'kind' => 'method',
            'owner' => $owner,
            'name' => $tokens[$nameIndex]['text'],
            'namespace' => $namespace,
            'file' => $relativePath,
            'line' => $tokens[$functionIndex]['line'],
            'endLine' => $this->lineAt($source, $end),
            'start' => $start,
            'end' => $end,
            'prefixStart' => $prefixStart,
            'prefixLine' => $this->lineAt($source, $prefixStart),
            'signature' => $this->normalizeSignature($signature),
            'rawSignature' => $signature,
            'visibility' => $owner === null ? '' : $visibility,
            'static' => str_contains(substr($source, $signatureStart, $tokens[$functionIndex]['offset'] - $signatureStart), 'static'),
            'parameters' => $parameters,
            'returnTypes' => $returnTypes,
            'doc' => $this->readDocSummary($prefix),
            'attributes' => $this->readAttributes($prefix),
            'templateRefs' => $bodyEvidence['templateRefs'],
            'references' => $bodyEvidence['references'],
            'links' => array_values(array_unique(array_merge(
                $leadingLinks,
                $this->commentLinks($tokens, $prefixTokenStart, $functionIndex),
                $bodyEvidence['links'],
            ))),
            'tokenEnd' => $endIndex,
            'parameterStart' => $openParenthesis,
            'parameterEnd' => $closeParenthesis,
        ];
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     * @param array<string, string> $uses
     * @return null|array{name: string, types: list<string>, visibility: string}
     */
    private function readProperty(array $tokens, string $source, int $index, string $namespace, array $uses): ?array
    {
        $before = substr($source, max(0, $tokens[$index]['offset'] - 180), min(180, $tokens[$index]['offset']));
        if (!preg_match(
            '/\b(public|protected|private)\b[^;{}()]*?([?\\\\A-Za-z_][\\\\A-Za-z0-9_|&?]*)\s*(?:static\s+)?$/',
            $before,
            $match,
        )) {
            return null;
        }

        return [
            'name' => substr($tokens[$index]['text'], 1),
            'types' => $this->resolveTypeList($match[2], $namespace, $uses, true),
            'visibility' => $match[1],
        ];
    }

    /**
     * @param array<string, string> $uses
     * @return list<array{name: string, types: list<string>, promoted: bool}>
     */
    private function readParameters(string $source, string $namespace, array $uses): array
    {
        $parameters = [];
        foreach ($this->splitTopLevel($source) as $parameter) {
            $parameter = trim($parameter);
            if ($parameter === '' || !str_contains($parameter, '$')) {
                continue;
            }
            if (!preg_match('/\$[A-Za-z_][A-Za-z0-9_]*(?:\s*=\s*.*)?$/s', $parameter, $variableMatch)) {
                continue;
            }
            $beforeVariable = trim(substr($parameter, 0, -strlen($variableMatch[0])));
            $beforeVariable = (string) preg_replace('/#\[.*?\]\s*/s', '', $beforeVariable);
            $promoted = preg_match('/\b(?:public|protected|private|readonly)\b/', $beforeVariable) === 1;
            $beforeVariable = trim((string) preg_replace('/\b(?:public|protected|private|readonly|static)\b/', '', $beforeVariable));
            $beforeVariable = trim(str_replace(['&', '...'], '', $beforeVariable));
            $variableToken = strtok($variableMatch[0], '=');
            $name = trim($variableToken === false ? '' : $variableToken);
            $parameters[] = [
                'name' => ltrim($name, '$'),
                'types' => $this->resolveTypeList($beforeVariable, $namespace, $uses),
                'promoted' => $promoted,
            ];
        }

        return $parameters;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     * @param array<string, string> $uses
     * @return list<string>
     */
    private function readReturnTypes(
        array $tokens,
        string $source,
        int $closeParenthesis,
        int $terminator,
        string $namespace,
        array $uses,
    ): array {
        $text = substr(
            $source,
            $tokens[$closeParenthesis]['offset'] + 1,
            $tokens[$terminator]['offset'] - $tokens[$closeParenthesis]['offset'] - 1,
        );
        if (!preg_match('/:\s*([^\s{;]+)/', $text, $match)) {
            return [];
        }

        return $this->resolveTypeList($match[1], $namespace, $uses);
    }

    /**
     * @param array<string, string> $uses
     * @return list<string>
     */
    private function resolveTypeList(string $type, string $namespace, array $uses, bool $includeBuiltins = false): array
    {
        $type = trim($type);
        if ($type === '') {
            return [];
        }
        $type = trim($type, '()');
        $types = [];
        $typeParts = preg_split('/[|&]/', $type);
        if ($typeParts === false) {
            return [];
        }
        foreach ($typeParts as $part) {
            $part = trim($part);
            $nullable = str_starts_with($part, '?');
            $part = ltrim($part, '?');
            if ($part === '') {
                continue;
            }
            if (array_key_exists(strtolower($part), self::BUILTIN_TYPES)) {
                if ($includeBuiltins && !in_array(strtolower($part), ['null', 'false', 'true'], true)) {
                    $types[] = ($nullable ? '?' : '') . strtolower($part);
                }
                continue;
            }
            $types[] = $this->resolveName($part, $namespace, $uses);
        }

        return array_values(array_unique($types));
    }

    /**
     * @param array<string, string> $uses
     */
    private function resolveName(string $name, string $namespace, array $uses): string
    {
        $name = trim($name);
        if ($name === '') {
            return $name;
        }
        if ($name[0] === '\\') {
            return trim($name, '\\');
        }
        $parts = explode('\\', $name);
        $first = strtolower($parts[0]);
        if (array_key_exists($first, $uses)) {
            $parts[0] = $uses[$first];

            return implode('\\', $parts);
        }

        return ($namespace === '' ? '' : $namespace . '\\') . $name;
    }

    /**
     * @param array{methods: list<array<string, mixed>>, properties: list<array<string, mixed>>, references: list<string>} $members
     * @param list<string> $extends
     * @param list<string> $implements
     * @return list<string>
     */
    private function readReferences(array $extends, array $implements, array $members): array
    {
        $references = array_merge($extends, $implements);
        foreach ($members['properties'] as $property) {
            array_push($references, ...$property['types']);
        }
        foreach ($members['methods'] as $method) {
            foreach ($method['parameters'] as $parameter) {
                array_push($references, ...$parameter['types']);
            }
            array_push($references, ...$method['returnTypes'], ...$method['references']);
        }
        array_push($references, ...$members['references']);

        return array_values(array_unique($references));
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     * @param array<string, string> $uses
     * @return array{references: list<string>, templateRefs: list<string>, links: list<string>}
     */
    private function readBodyEvidence(array $tokens, int $startIndex, int $endIndex, string $namespace, array $uses): array
    {
        $references = [];
        $templates = [];
        $links = [];
        for ($cursor = $startIndex; $cursor <= $endIndex; ++$cursor) {
            $token = $tokens[$cursor];
            if (in_array($token['id'], [T_COMMENT, T_DOC_COMMENT], true)) {
                array_push($links, ...$this->commentLinks($tokens, $cursor, $cursor));
            }
            if ($token['id'] === T_CONSTANT_ENCAPSED_STRING) {
                $templateReference = $this->templateReferenceAt($token['text']);
                if ($templateReference !== null) {
                    $templates[] = $templateReference;
                }
            }
            if (!$this->isNameToken($token['id']) || !preg_match('/^[A-Z\\\\]/', $token['text'])) {
                continue;
            }
            $reference = $this->typeReferenceAt($tokens, $cursor, $namespace, $uses);
            if ($reference !== null) {
                $references[] = $reference;
            }
        }

        return [
            'references' => array_values(array_unique($references)),
            'templateRefs' => array_values(array_unique($templates)),
            'links' => array_values(array_unique($links)),
        ];
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     * @param array<string, string> $uses
     */
    private function typeReferenceAt(array $tokens, int $cursor, string $namespace, array $uses): ?string
    {
        $previous = $this->previousMeaningfulText($tokens, $cursor);
        if ($previous === 'new' || $previous === 'instanceof' || $previous === 'extends' || $previous === 'implements') {
            return $this->resolveName($tokens[$cursor]['text'], $namespace, $uses);
        }
        if ($this->nextMeaningfulText($tokens, $cursor) === '::') {
            return $this->resolveName($tokens[$cursor]['text'], $namespace, $uses);
        }

        return null;
    }

    private function templateReferenceAt(string $tokenText): ?string
    {
        $literal = trim($tokenText, '\'"');
        if (preg_match('/^[A-Za-z0-9_.@\-]+\/[A-Za-z0-9_.\/@-]+\.(?:html\.twig|twig|phtml|php)$/', $literal) !== 1) {
            return null;
        }

        return ltrim($literal, '@');
    }

    /**
     * @return list<array{name: string, arguments: list<string>}>
     */
    private function readAttributes(string $prefix): array
    {
        $attributes = [];
        if (!preg_match_all('/#\[([^\]]+)\]/s', $prefix, $groups)) {
            return $attributes;
        }
        foreach ($groups[1] as $group) {
            foreach ($this->splitTopLevel($group) as $attribute) {
                if (!preg_match('/^\s*(\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*)\s*(?:\((.*)\))?\s*$/s', $attribute, $match)) {
                    continue;
                }
                $arguments = [];
                if (array_key_exists(2, $match) && preg_match_all('/[\'"]((?:\\\\.|[^\'"])*)[\'"]/', $match[2], $argumentMatches)) {
                    $arguments = array_map(static fn(string $value): string => stripcslashes($value), $argumentMatches[1]);
                }
                $attributes[] = [
                    'name' => trim($match[1], '\\'),
                    'arguments' => $arguments,
                ];
            }
        }

        return $attributes;
    }

    /**
     * @return list<string>
     */
    private function readModifiers(string $prefix): array
    {
        preg_match_all('/\b(final|readonly|abstract|public|protected|private|static)\b/', $prefix, $matches);

        return array_values(array_unique($matches[1]));
    }

    private function readDocSummary(string $prefix): string
    {
        if (!preg_match('/\/\*\*(.*?)\*\//s', $prefix, $match)) {
            return '';
        }
        foreach (explode("\n", $match[1]) as $line) {
            $line = trim((string) preg_replace('/^\s*\*\s?/', '', $line));
            if ($line !== '' && !str_starts_with($line, '@')) {
                return $line;
            }
        }

        return '';
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     */
    private function findPrefixTokenStart(array $tokens, int $declarationIndex): int
    {
        $startIndex = $declarationIndex;
        $modifierIds = [T_FINAL, T_ABSTRACT, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC];
        if (defined('T_READONLY')) {
            $modifierIds[] = T_READONLY;
        }

        for ($cursor = $declarationIndex - 1; $cursor >= 0; --$cursor) {
            $token = $tokens[$cursor];
            if ($token['id'] === T_WHITESPACE || $token['id'] === T_COMMENT) {
                continue;
            }
            if ($token['id'] === T_DOC_COMMENT || in_array($token['id'], $modifierIds, true)) {
                $startIndex = $cursor;
                continue;
            }
            if ($token['text'] === ']') {
                $attributeStart = $this->findAttributeStart($tokens, $cursor);
                if ($attributeStart !== null) {
                    $startIndex = $attributeStart;
                    $cursor = $attributeStart;
                    continue;
                }
            }
            break;
        }

        return $startIndex;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     */
    private function findAttributeStart(array $tokens, int $closingBracket): ?int
    {
        $depth = 0;
        for ($cursor = $closingBracket; $cursor >= 0; --$cursor) {
            if ($tokens[$cursor]['text'] === ']') {
                ++$depth;
            } elseif ($tokens[$cursor]['text'] === '[') {
                --$depth;
            } elseif ($tokens[$cursor]['id'] === (defined('T_ATTRIBUTE') ? T_ATTRIBUTE : -1) && $depth <= 1) {
                return $cursor;
            }
        }

        return null;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     */
    private function findModifierStart(array $tokens, int $functionIndex): int
    {
        $modifierIds = [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL];
        if (defined('T_READONLY')) {
            $modifierIds[] = T_READONLY;
        }
        $start = $functionIndex;
        for ($cursor = $functionIndex - 1; $cursor >= 0; --$cursor) {
            if ($tokens[$cursor]['id'] === T_WHITESPACE) {
                continue;
            }
            if (!in_array($tokens[$cursor]['id'], $modifierIds, true)) {
                break;
            }
            $start = $cursor;
        }

        return $start;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     */
    private function functionNameIndex(array $tokens, int $functionIndex): ?int
    {
        $nameIndex = $this->nextMeaningful($tokens, $functionIndex);
        if ($nameIndex !== null && $tokens[$nameIndex]['text'] === '&') {
            $nameIndex = $this->nextMeaningful($tokens, $nameIndex);
        }
        if ($nameIndex === null || preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $tokens[$nameIndex]['text']) !== 1) {
            return null;
        }

        return $nameIndex;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     */
    private function findNextText(array $tokens, int $start, string $text): ?int
    {
        for ($cursor = $start + 1, $count = count($tokens); $cursor < $count; ++$cursor) {
            if ($tokens[$cursor]['text'] === $text) {
                return $cursor;
            }
        }

        return null;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     */
    private function findMatching(array $tokens, int $openIndex, string $open, string $close): ?int
    {
        $depth = 0;
        $interpolationDepth = 0;
        for ($cursor = $openIndex, $count = count($tokens); $cursor < $count; ++$cursor) {
            if ($this->isInterpolationOpen($tokens[$cursor]['id'])) {
                ++$interpolationDepth;
                continue;
            }
            if ($interpolationDepth > 0) {
                if ($tokens[$cursor]['text'] === '{') {
                    ++$interpolationDepth;
                } elseif ($tokens[$cursor]['text'] === '}') {
                    --$interpolationDepth;
                }
                continue;
            }
            if ($tokens[$cursor]['text'] === $open) {
                ++$depth;
            } elseif ($tokens[$cursor]['text'] === $close) {
                --$depth;
                if ($depth === 0) {
                    return $cursor;
                }
            }
        }

        return null;
    }

    private function isInterpolationOpen(?int $id): bool
    {
        return in_array($id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true);
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     */
    private function nextMeaningful(array $tokens, int $index): ?int
    {
        for ($cursor = $index + 1, $count = count($tokens); $cursor < $count; ++$cursor) {
            if (in_array($tokens[$cursor]['id'], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $cursor;
        }

        return null;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     */
    private function previousMeaningfulText(array $tokens, int $index): ?string
    {
        for ($cursor = $index - 1; $cursor >= 0; --$cursor) {
            if (in_array($tokens[$cursor]['id'], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $tokens[$cursor]['text'];
        }

        return null;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int, offset: int}> $tokens
     */
    private function nextMeaningfulText(array $tokens, int $index): ?string
    {
        $next = $this->nextMeaningful($tokens, $index);

        return $next === null ? null : $tokens[$next]['text'];
    }

    /**
     * @param list<array{int, int}> $classRanges
     */
    private function insideAnyRange(int $index, array $classRanges): bool
    {
        foreach ($classRanges as [$start, $end]) {
            if ($index > $start && $index <= $end) {
                return true;
            }
        }

        return false;
    }

    private function isNameToken(?int $id): bool
    {
        $nameTokens = [T_STRING];
        if (defined('T_NAME_QUALIFIED')) {
            $nameTokens[] = T_NAME_QUALIFIED;
        }
        if (defined('T_NAME_FULLY_QUALIFIED')) {
            $nameTokens[] = T_NAME_FULLY_QUALIFIED;
        }

        return in_array($id, $nameTokens, true);
    }

    /**
     * @return list<string>
     */
    private function splitTopLevel(string $source): array
    {
        $parts = [];
        $current = '';
        $depth = 0;
        $quote = null;
        $escaped = false;
        $length = strlen($source);
        for ($index = 0; $index < $length; ++$index) {
            $char = $source[$index];
            if ($quote !== null) {
                $current .= $char;
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '\'' || $char === '"') {
                $quote = $char;
                $current .= $char;
                continue;
            }
            if (str_contains('([{', $char)) {
                ++$depth;
            } elseif (str_contains(')]}', $char)) {
                --$depth;
            }
            if ($char === ',' && $depth === 0) {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $char;
        }
        if (trim($current) !== '') {
            $parts[] = $current;
        }

        return $parts;
    }

    private function normalizeSignature(string $signature): string
    {
        $normalized = trim((string) preg_replace('/\s+/', ' ', $signature));
        $normalized = (string) preg_replace('/,\s*\)/', ')', $normalized);
        $normalized = (string) preg_replace('/\(\s+/', '(', $normalized);
        $normalized = (string) preg_replace('/\s+\)/', ')', $normalized);
        return (string) preg_replace('/\s*,\s*/', ', ', $normalized);
    }

    private function lineAt(string $source, int $offset): int
    {
        return substr_count($source, "\n", 0, $offset) + 1;
    }
}
