<?php

declare(strict_types=1);

namespace Kaly\Mago\Explore;

/**
 * Experimental deterministic project exploration engine.
 *
 * Query interpretation and deterministic row composition stay in one class for
 * this experiment so the CLI output contract can be reviewed end to end.
 *
 * @internal
 * @experimental
 *
 * @mago-expect lint:cyclomatic-complexity — each query form and output section is deliberately explicit in the experimental CLI contract.
 * @mago-expect lint:kan-defect — the score follows those output-form branches, not a runtime business workflow.
 * @mago-expect lint:too-many-methods — section, artifact and exact-source rendering remain separate review units.
 * @mago-expect lint:too-many-properties — selective discovery keeps scan state, lightweight symbol evidence and rendering indexes together in the experimental explorer.
 */
final class ProjectExplorer
{
    private const REFERENCE_DISPLAY_LIMIT = 5;
    private const CALLGRAPH_OPERATION_LIMIT = 12;

    private const EXCLUDED_DIRECTORIES = [
        '.git' => true,
        '.mago' => true,
        '.idea' => true,
        '.vscode' => true,
        'vendor' => true,
        'node_modules' => true,
        'coverage' => true,
        'dist' => true,
        'build' => true,
        'cache' => true,
    ];

    private readonly string $root;
    private readonly PhpSourceIndexer $indexer;

    /** @var null|list<array<string, mixed>> */
    private ?array $declarations = null;

    /** @var list<array<string, mixed>> */
    private array $artifacts = [];

    /** @var array<string, array<string, mixed>> */
    private array $byFqcn = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $byShortName = [];

    /** @var array<string, mixed> */
    private array $config;

    /** @var list<string> */
    private array $composerNamespacePrefixes = [];

    /** @var array{selectionTime: float, extractionTime: float, artifactReadTime: float, artifactReads: int} */
    private array $scanStats = [
        'selectionTime' => 0.0,
        'extractionTime' => 0.0,
        'artifactReadTime' => 0.0,
        'artifactReads' => 0,
    ];

    /** @var array{eligible: array<string, true>, candidates: array<string, true>, tokenized: array<string, true>} */
    private array $scanFiles = [
        'eligible' => [],
        'candidates' => [],
        'tokenized' => [],
    ];

    /** @var array<string, string> */
    private array $discoveredSymbolFiles = [];

    /** @var array<string, array<string, true>> */
    private array $discoveredShortNames = [];

    /** @var array<string, string> */
    private array $discoveredFileDomains = [];

    /** @var array<string, array{score: int, files: int}> */
    private array $conceptDirectories = [];

    /** @param list<string>|null $referencePrefixes */
    public function __construct(string $root, ?array $referencePrefixes = null)
    {
        $realRoot = realpath($root);
        if ($realRoot === false || !is_dir($realRoot)) {
            throw new \InvalidArgumentException("Project path does not exist or is not a directory: {$root}");
        }
        $this->root = $realRoot;
        $this->config = $this->readConfiguration();
        $referencePrefixes ??= $this->config['referencePrefixes'];
        $this->indexer = new PhpSourceIndexer($referencePrefixes);
    }

    /**
     * @param array{kind?: string|null, all?: bool, limit?: int, source?: bool, calls?: bool, discovery?: string} $options
     * @return array{status: int, output: string}
     */
    public function explore(?string $query, array $options = []): array
    {
        $query = trim((string) $query);
        if ($query === '') {
            $this->scan();

            return ['status' => 0, 'output' => $this->renderOverview($options)];
        }
        if (preg_match('/^(.+\.php):(\d+)$/i', $query, $fileMatch) === 1) {
            $normalizedFile = $this->normalizeFileQuery($fileMatch[1]);
            $this->scan(
                static fn(string $path, string $relative): bool => (
                    $relative === $normalizedFile
                    || $normalizedFile !== ''
                    && str_ends_with($relative, '/' . $normalizedFile)
                ),
            );

            foreach ($this->artifacts as $artifact) {
                if (
                    $artifact['kind'] === 'test'
                    && (
                        $artifact['path'] === $normalizedFile
                        || $normalizedFile !== ''
                        && str_ends_with($artifact['path'], '/' . $normalizedFile)
                    )
                ) {
                    $this->indexSourceFile($this->root . '/' . $artifact['path'], $artifact['path']);
                }
            }

            return $this->renderFileLine($fileMatch[1], (int) $fileMatch[2]);
        }
        if (str_contains($query, '::')) {
            [$class, $member] = explode('::', $query, 2);
            if ($class === '' || $member === '') {
                return $this->error('Invalid symbol syntax. Use ClassName::method or a fully qualified PHP name.');
            }
            $this->scan($this->symbolScanFilter($class));

            return $this->renderMethod($class, $member, $options);
        }
        if ($this->looksLikeSymbol($query)) {
            $this->scanSymbolSummary($query);

            return $this->renderSymbol($query);
        }
        if (str_contains($query, ':')) {
            $parts = explode(':', $query, 2);
            if ($parts[0] === '' || $parts[1] === '') {
                return $this->error('Invalid scoped query. Use domain:capability, for example booking:confirm.');
            }
            $this->scanConcept($parts[0], $parts[1], (string) ($options['discovery'] ?? 'convention'), $options);

            return $this->renderScopedCapability($parts[0], $parts[1], $options);
        }
        $this->scanConcept($query, null, (string) ($options['discovery'] ?? 'convention'), $options);

        return $this->renderDomain($query, $options);
    }

    private function scan(?\Closure $sourceFilter = null): void
    {
        if ($this->declarations !== null) {
            return;
        }
        $this->declarations = [];
        $this->artifacts = [];
        $this->byFqcn = [];
        $this->byShortName = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            function (\SplFileInfo $file): bool {
                if (!$file->isDir()) {
                    return true;
                }
                $name = $file->getFilename();

                return !array_key_exists($name, self::EXCLUDED_DIRECTORIES) && !str_starts_with($name, '.');
            },
        ));

        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            $path = $file->getPathname();
            $relative = $this->relativePath($path);
            if ($this->isExcludedPath($relative)) {
                continue;
            }
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if ($this->isTestPath($relative)) {
                if ($extension === 'php') {
                    $this->artifacts[] = $this->artifact('test', $relative);
                }
                continue;
            }
            if ($this->isTemplatePath($relative)) {
                if (in_array($extension, ['php', 'phtml', 'twig'], true)) {
                    $this->artifacts[] = $this->artifact('template', $relative);
                }
                continue;
            }
            if ($extension === 'php') {
                if ($this->isTestPath($relative)) {
                    $this->artifacts[] = $this->artifact('test', $relative);
                    continue;
                }
                if ($this->isSourcePath($relative)) {
                    $this->scanFiles['eligible'][$relative] = true;
                    if ($sourceFilter !== null) {
                        $selectionStart = microtime(true);
                        $accepted = $sourceFilter($path, $relative);
                        $this->scanStats['selectionTime'] += microtime(true) - $selectionStart;
                        if (!$accepted) {
                            continue;
                        }
                    }
                    $this->scanFiles['candidates'][$relative] = true;
                    $this->indexSourceFile($path, $relative);
                }
                continue;
            }
            if ($extension === 'md' && (str_starts_with($relative, 'docs/') || strcasecmp(basename($relative), 'README.md') === 0)) {
                $this->artifacts[] = $this->artifact('documentation', $relative);
            }
        }

        $this->sortScannedArtifacts();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function indexSourceFile(string $path, string $relative): array
    {
        if (array_key_exists($relative, $this->scanFiles['tokenized'])) {
            return [];
        }
        $this->scanFiles['tokenized'][$relative] = true;
        $extractionStart = microtime(true);
        $fileDeclarations = $this->indexer->indexFile($path, $relative);
        $this->scanStats['extractionTime'] += microtime(true) - $extractionStart;
        foreach ($fileDeclarations as $declaration) {
            $this->addDeclaration($declaration);
        }

        return $fileDeclarations;
    }

    private function sortScannedArtifacts(): void
    {
        usort(
            $this->declarations,
            static fn(array $left, array $right): int => [$left['fqcn'], $left['file']] <=> [$right['fqcn'], $right['file']],
        );
        usort($this->artifacts, static fn(array $left, array $right): int => $left['path'] <=> $right['path']);
    }

    /**
     * @param array<string, mixed> $declaration
     */
    private function addDeclaration(array $declaration): void
    {
        $declaration['domain'] = $this->inferDomain($declaration);
        $declaration['architecturalKind'] = $this->classify($declaration);
        $searchable = [$declaration['fqcn'], $declaration['file'], $declaration['doc']];
        array_push($searchable, ...$declaration['enumCases'] ?? []);
        foreach ($declaration['methods'] ?? [] as $method) {
            $searchable[] = $method['name'];
            $searchable[] = $method['doc'];
        }
        $declaration['searchableText'] = implode(' ', array_filter($searchable));
        $this->declarations[] = $declaration;
        $fqcnKey = strtolower($declaration['fqcn']);
        if (!array_key_exists($fqcnKey, $this->byFqcn) || strcmp($declaration['file'], $this->byFqcn[$fqcnKey]['file']) > 0) {
            $this->byFqcn[$fqcnKey] = $declaration;
        }
        $this->byShortName[strtolower($declaration['name'])][] = $declaration;
    }

    /**
     * @return array{kind: string, path: string, name: string, words: string}
     */
    private function artifact(string $kind, string $path): array
    {
        return [
            'kind' => $kind,
            'path' => $path,
            'name' => basename($path),
            'words' => strtolower(str_replace(['-', '_', '/', '.'], ' ', $path)),
        ];
    }

    /**
     * @param array<string, mixed> $declaration
     */
    private function inferDomain(array $declaration): string
    {
        $explicitDomains = $this->attributeValues($declaration, 'domain');
        if ($explicitDomains !== []) {
            return $this->slug($explicitDomains[0]);
        }

        $parts = explode('/', $declaration['file']);
        array_pop($parts);
        $ignored = ['src' => true, 'app' => true, 'lib' => true, 'tests' => true, 'test' => true, 'module' => true, 'modules' => true];
        foreach ($parts as $part) {
            if (!array_key_exists(strtolower($part), $ignored)) {
                return $this->slug($part);
            }
        }

        $namespace = $declaration['namespace'];
        foreach ($this->composerNamespacePrefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($namespace . '\\', $prefix . '\\')) {
                $remainder = trim(substr($namespace, strlen($prefix)), '\\');
                if ($remainder === '') {
                    $prefixSegments = array_values(array_filter(explode('\\', $prefix)));
                    $namespace = (string) end($prefixSegments);
                } else {
                    $namespace = $remainder;
                }
                break;
            }
        }
        $segments = array_values(array_filter(explode('\\', $namespace)));
        if (($segments[0] ?? '') === 'App') {
            array_shift($segments);
        }

        return $segments !== [] ? $this->slug($segments[0]) : 'unassigned';
    }

    /**
     * @param array<string, mixed> $declaration
     */
    private function classify(array $declaration): string
    {
        if ($declaration['kind'] !== 'class') {
            return $declaration['kind'];
        }
        $attributeNames = array_map(static fn(array $attribute): string => strtolower(basename(str_replace(
            '\\',
            '/',
            $attribute['name'],
        ))), $declaration['attributes']);
        if (in_array('entity', $attributeNames, true)) {
            return 'entity';
        }
        if (in_array('valueobject', $attributeNames, true) || in_array('value-object', $attributeNames, true)) {
            return 'value-object';
        }
        $name = $declaration['name'];
        if (str_ends_with($name, 'Exception')) {
            return 'exception';
        }
        if (preg_match('/(Controller|Api|Command|Endpoint)$/', $name) === 1) {
            return 'entry-point';
        }
        if (preg_match('/(Service|Policy|Planner|Repository|Factory)$/', $name) === 1) {
            return 'service';
        }
        return 'class';
    }

    /**
     * @param array{kind?: string|null, all?: bool, limit?: int} $options
     */
    private function renderOverview(array $options): string
    {
        $groups = [];
        foreach ($this->declarations as $declaration) {
            $domain = $declaration['domain'];
            $groups[$domain] ??= ['entity' => 0, 'enum' => 0, 'interface' => 0, 'class' => 0, 'template' => 0];
            $architecturalKind = $declaration['architecturalKind'];
            if ($architecturalKind === 'entity') {
                ++$groups[$domain]['entity'];
            } elseif ($declaration['kind'] === 'enum') {
                ++$groups[$domain]['enum'];
            } elseif ($declaration['kind'] === 'interface') {
                ++$groups[$domain]['interface'];
            } elseif ($declaration['kind'] === 'class') {
                ++$groups[$domain]['class'];
            }
        }
        foreach ($this->artifacts as $artifact) {
            if ($artifact['kind'] !== 'template') {
                continue;
            }
            $domain = $this->inferArtifactDomain($artifact['path']);
            $groups[$domain] ??= ['entity' => 0, 'enum' => 0, 'interface' => 0, 'class' => 0, 'template' => 0];
            ++$groups[$domain]['template'];
        }
        ksort($groups, SORT_NATURAL);

        $lines = [
            'PROJECT OVERVIEW (experimental)',
            '',
            sprintf('%-18s %8s %6s %11s %8s %10s', 'Group', 'Entities', 'Enums', 'Interfaces', 'Classes', 'Templates'),
        ];
        foreach ($groups as $group => $counts) {
            if ($group === 'unassigned') {
                continue;
            }
            $lines[] = sprintf(
                '%-18s %8d %6d %11d %8d %10s',
                $this->displayName($group),
                $counts['entity'],
                $counts['enum'],
                $counts['interface'],
                $counts['class'],
                $counts['template'] === 0 ? '-' : (string) $counts['template'],
            );
        }
        $domainCount = count(array_filter(array_keys($groups), static fn(string $group): bool => $group !== 'unassigned'));
        $unassigned = 0;
        foreach ($this->declarations as $declaration) {
            if ($declaration['domain'] === 'unassigned') {
                ++$unassigned;
            }
        }
        $lines[] = '';
        $lines[] = $domainCount . ' inferred namespace/module groups';
        $lines[] = $unassigned . ' unassigned declarations';
        $lines[] = '';
        $lines[] = 'Explore a domain or module:';
        $example = array_key_first(array_filter($groups, static fn(string $group): bool => $group !== 'unassigned', ARRAY_FILTER_USE_KEY));
        $lines[] = '  kaly-mago explore ' . ($example === null ? '<concept>' : $example);

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array{kind?: string|null, all?: bool, limit?: int} $options
     */
    private function renderDomain(string $query, array $options): array
    {
        $key = $this->resolveGroup($query);
        $kindFilter = strtolower((string) ($options['kind'] ?? ''));
        $validKinds = [
            'entity' => true,
            'entities' => true,
            'enum' => true,
            'enums' => true,
            'value-object' => true,
            'value-objects' => true,
            'service' => true,
            'services' => true,
            'interface' => true,
            'interfaces' => true,
            'entry-point' => true,
            'entry-points' => true,
            'trait' => true,
            'traits' => true,
            'class' => true,
            'classes' => true,
            'function' => true,
            'functions' => true,
        ];
        if ($kindFilter !== '' && !array_key_exists($kindFilter, $validKinds)) {
            return $this->error(
                'Unknown kind filter `'
                . $kindFilter
                . '`. Use entity, enum, value-object, service, interface, entry-point, trait, class or function.',
            );
        }
        $selected = [];
        foreach ($this->declarations as $declaration) {
            $reason = null;
            if ($key !== null && $declaration['domain'] === $key) {
                $reason = 'domain';
            } elseif ($this->hasDiscoverAssociation($declaration, $query)) {
                $reason = 'explicit';
            } elseif ($this->matches($query, $declaration['searchableText'])) {
                $reason = 'match';
            }
            if ($reason !== null) {
                $selected[$declaration['fqcn']] = ['declaration' => $declaration, 'reason' => $reason];
            }
        }

        $directlySelectedNames = [];
        foreach ($selected as $item) {
            $directlySelectedNames[strtolower($item['declaration']['fqcn'])] = true;
        }
        $selectedDeclarations = array_column($selected, 'declaration');
        $templates = $this->matchingTemplates($query, $selectedDeclarations);
        $tests = array_values(array_filter(
            $this->artifacts,
            fn(array $artifact): bool => $artifact['kind'] === 'test' && $this->matches($query, $artifact['path']),
        ));
        $documents = array_values(array_filter(
            $this->artifacts,
            fn(array $artifact): bool => $artifact['kind'] === 'documentation' && $this->artifactMatches($query, $artifact),
        ));
        $artifactResults = $kindFilter === '' && ($templates !== [] || $tests !== [] || $documents !== []);
        if ($selected === [] && !$artifactResults) {
            return [
                'status' => 1,
                'output' =>
                    'No declarations or artifacts match `'
                        . $query
                        . "`. Try `kaly-mago explore` for the project overview or use a fully qualified symbol name.\n",
            ];
        }

        foreach (array_values($selected) as $item) {
            foreach ($this->explorationReferences($item['declaration'], $query, $key) as $reference) {
                $target = $this->byFqcn[strtolower($reference)] ?? null;
                if ($target !== null && !array_key_exists($target['fqcn'], $selected)) {
                    $selected[$target['fqcn']] = ['declaration' => $target, 'reason' => 'related'];
                }
            }
        }

        foreach ($this->declarations as $candidate) {
            if (array_key_exists($candidate['fqcn'], $selected)) {
                continue;
            }
            foreach ($candidate['methods'] ?? [] as $method) {
                $references = $method['references'] ?? [];
                foreach ($method['parameters'] ?? [] as $parameter) {
                    array_push($references, ...$parameter['types']);
                }
                array_push($references, ...$method['returnTypes'] ?? []);
                foreach ($references as $reference) {
                    if (array_key_exists(strtolower($reference), $directlySelectedNames)) {
                        $selected[$candidate['fqcn']] = ['declaration' => $candidate, 'reason' => 'related'];
                        break 2;
                    }
                }
            }
        }

        $selectedDeclarations = array_column($selected, 'declaration');
        $templates = $this->matchingTemplates($query, $selectedDeclarations);
        $title = strtoupper($this->displayName($key ?? $this->slug($query)));
        $lines = [$title, ''];
        $relatedDomains = $this->relatedDomains($selectedDeclarations, $key ?? $this->slug($query));
        if ($relatedDomains !== []) {
            $shownDomains = array_slice(array_keys($relatedDomains), 0, 5);
            $summary = implode(', ', array_map($this->displayName(...), $shownDomains));
            if (count($relatedDomains) > count($shownDomains)) {
                $summary .= '; ' . (count($relatedDomains) - count($shownDomains)) . ' more omitted';
            }
            $lines[] = 'Related groups: ' . $summary;
            $lines[] = '';
        }
        $this->appendLocationSection($lines);

        $sections = [
            'ENTITIES' => static fn(array $d): bool => $d['architecturalKind'] === 'entity',
            'ENUMS' => static fn(array $d): bool => $d['kind'] === 'enum',
            'VALUE OBJECTS' => static fn(array $d): bool => $d['architecturalKind'] === 'value-object',
            'SERVICES' => static fn(array $d): bool => $d['architecturalKind'] === 'service',
            'INTERFACES' => static fn(array $d): bool => $d['kind'] === 'interface',
            'ENTRY POINTS' => static fn(array $d): bool => $d['architecturalKind'] === 'entry-point',
            'TRAITS' => static fn(array $d): bool => $d['kind'] === 'trait',
            'CLASSES' => static fn(array $d): bool => $d['kind'] === 'class'
            && in_array($d['architecturalKind'], ['class', 'exception'], true),
            'FUNCTIONS' => static fn(array $d): bool => $d['kind'] === 'function',
        ];
        foreach ($sections as $heading => $predicate) {
            if ($kindFilter !== '' && !$this->kindMatchesFilter($kindFilter, $heading)) {
                continue;
            }
            $rows = [];
            foreach ($selected as $item) {
                if ($predicate($item['declaration'])) {
                    $rows[] = $item;
                }
            }
            $this->appendDeclarationSection($lines, $heading, $rows, $options, $query);
        }

        if ($kindFilter === '') {
            $this->appendArtifactSection($lines, 'TEMPLATES', $templates, $options);
            $this->appendArtifactSection($lines, 'TESTS', $tests, $options);
            $this->appendArtifactSection($lines, 'DOCUMENTATION', $documents, $options);
        }

        $lines[] = '';
        $lines[] = 'Inspect a symbol or narrow the scope, for example:';
        $lines[] = '  kaly-mago explore ' . $query . ':<capability>';
        $lines[] = '  kaly-mago explore <ClassName>::<method>';

        return ['status' => 0, 'output' => implode("\n", $lines) . "\n"];
    }

    /**
     * @param array{kind?: string|null, all?: bool, limit?: int, source?: bool, calls?: bool} $options
     */
    private function renderScopedCapability(string $domainQuery, string $capability, array $options): array
    {
        $domainKey = $this->resolveGroup($domainQuery) ?? $this->slug($domainQuery);
        $domainDeclarations = [];
        foreach ($this->declarations as $declaration) {
            if (
                $declaration['domain'] === $domainKey
                || $this->hasDiscoverAssociation($declaration, $domainQuery)
                || $this->matches($domainQuery, $declaration['searchableText'])
            ) {
                $domainDeclarations[] = $declaration;
            }
        }

        $operations = [];
        $scopedAssociation = $domainQuery . ':' . $capability;
        foreach ($domainDeclarations as $declaration) {
            foreach ($declaration['methods'] ?? [] as $method) {
                $explicit = $this->methodHasDiscoverAssociation($method, $scopedAssociation);
                if ($this->isHiddenMagicMethod($method['name'], $explicit)) {
                    continue;
                }
                $methodMatches = $this->matches($capability, $method['name'] . ' ' . $method['doc']);
                $publicCapabilityEntrypoint =
                    ($method['visibility'] ?? 'public') === 'public'
                    && $this->matches($capability, $declaration['name'] . ' ' . $declaration['doc']);
                if ($explicit || $methodMatches || $publicCapabilityEntrypoint) {
                    $operations[] = [
                        'declaration' => $declaration,
                        'method' => $method,
                        'reason' => $explicit ? 'explicit' : 'match',
                    ];
                }
            }
        }

        $operationKeys = [];
        foreach ($operations as $operation) {
            $operationKeys[$operation['declaration']['fqcn'] . '::' . $operation['method']['name']] = true;
        }
        foreach ($this->declarations as $declaration) {
            foreach ($declaration['methods'] ?? [] as $method) {
                $key = $declaration['fqcn'] . '::' . $method['name'];
                if (!array_key_exists($key, $operationKeys) && $this->methodHasDiscoverAssociation($method, $scopedAssociation)) {
                    $operations[] = ['declaration' => $declaration, 'method' => $method, 'reason' => 'explicit'];
                    $operationKeys[$key] = true;
                }
            }
        }

        if ($operations === []) {
            return [
                'status' => 1,
                'output' =>
                    'No operations match `'
                        . $domainQuery
                        . ':'
                        . $capability
                        . "`. This is a lexical exploration result, not proof that the capability is absent.\n",
            ];
        }

        $operations = $this->sortOperations($operations, $domainKey, $capability);
        $allOperations = $operations;
        $operationLimit = $options['all'] ?? false ? PHP_INT_MAX : max(1, (int) ($options['limit'] ?? 8));
        $totalOperations = count($operations);
        $operations = array_slice($operations, 0, $operationLimit);

        $lines = [strtoupper($this->displayName($domainKey) . ' / ' . $capability), '', 'MATCHING OPERATIONS'];
        $linkedOwners = [];
        foreach ($operations as $operation) {
            $reason = $this->reasonWithReferenceLinks($operation['reason'], $operation['method']['links'] ?? []);
            $lines[] = sprintf(
                '%s::%s%s  %s:%d [%s]',
                $operation['declaration']['name'],
                $operation['method']['name'],
                str_repeat(' ', max(1, 24 - strlen($operation['declaration']['name'] . '::' . $operation['method']['name']))),
                $operation['declaration']['file'],
                $operation['method']['line'],
                $reason,
            );
            $owner = $operation['declaration'];
            if (($owner['links'] ?? []) !== [] && !array_key_exists($owner['fqcn'], $linkedOwners)) {
                $lines[] = '  ' . $owner['name'] . ' links: ' . $this->formatReferenceLinks($owner['links']);
                $linkedOwners[$owner['fqcn']] = true;
            }
        }
        if ($totalOperations > count($operations)) {
            $lines[] = count($operations) . ' shown / ' . $totalOperations . ' found; use --all to expand';
        }
        $this->appendOperationLocationSection($lines, $allOperations);

        $related = [];
        foreach ($operations as $operation) {
            $references = $operation['method']['references'];
            foreach ($operation['method']['parameters'] as $parameter) {
                array_push($references, ...$parameter['types']);
            }
            array_push($references, ...$operation['method']['returnTypes']);
            foreach ($references as $reference) {
                $target = $this->byFqcn[strtolower($reference)] ?? null;
                if ($target !== null && $target['fqcn'] !== $operation['declaration']['fqcn']) {
                    $related[$target['fqcn']] = [
                        'declaration' => $target,
                        'reason' => $target['domain'] === $domainKey ? 'domain' : 'related',
                    ];
                }
            }
        }
        if ($related !== []) {
            if (end($lines) !== '') {
                $lines[] = '';
            }
            $lines[] = 'RELATED DECLARATIONS';
            foreach ($this->sortItems($related) as $item) {
                $declaration = $item['declaration'];
                $lines[] = sprintf(
                    '%-24s %-11s %s:%d [%s]',
                    $this->displayDeclarationName($declaration),
                    $declaration['architecturalKind'],
                    $declaration['file'],
                    $declaration['line'],
                    $item['reason'],
                );
            }
        }

        $relatedDomains = $this->relatedDomains(array_column($related, 'declaration'), $domainKey);
        if ($relatedDomains !== []) {
            $lines[] = '';
            $lines[] = 'RELATED GROUPS';
            $shownDomains = array_slice($relatedDomains, 0, 5, true);
            foreach ($shownDomains as $domain => $directLinks) {
                $lines[] = $this->displayName($domain) . '  ' . $directLinks . ' direct declaration links';
            }
            if (count($relatedDomains) > count($shownDomains)) {
                $lines[] = count($shownDomains) . ' shown / ' . count($relatedDomains) . ' groups';
            }
        }

        $templates = [];
        foreach ($operations as $operation) {
            foreach ($operation['method']['templateRefs'] as $reference) {
                foreach ($this->artifacts as $artifact) {
                    if ($artifact['kind'] === 'template' && str_ends_with($artifact['path'], $reference)) {
                        $artifact['evidence'] = 'literal reference';
                        $templates[$artifact['path']] = $artifact;
                    }
                }
            }
        }
        foreach ($this->artifacts as $artifact) {
            if (
                $artifact['kind'] === 'template'
                && !array_key_exists($artifact['path'], $templates)
                && $this->matches($capability, $artifact['path'])
            ) {
                $artifact['evidence'] = 'path match';
                $templates[$artifact['path']] = $artifact;
            }
        }
        if ($templates !== []) {
            $lines[] = '';
            $lines[] = 'TEMPLATES';
            foreach ($templates as $template) {
                $lines[] = $template['path'] . '  ' . $template['evidence'];
            }
            $lines[] = '';
        }

        $evidenceNames = [];
        foreach ($allOperations as $operation) {
            $evidenceNames[$operation['declaration']['name']] = true;
        }
        $evidenceNames = array_keys($evidenceNames);

        $testContext = ['capability' => $capability, 'evidenceNames' => $evidenceNames];
        $tests = $this->rankScopedArtifacts('test', $evidenceNames, $domainQuery, $capability, $options);
        $this->appendScopedArtifactSection($lines, 'TESTS', $tests, $options, $testContext);
        $documents = $this->rankScopedArtifacts('documentation', $evidenceNames, $domainQuery, $capability, $options);
        $this->appendScopedArtifactSection($lines, 'DOCUMENTATION', $documents, $options, $testContext);
        if ($options['source'] ?? false) {
            $this->appendSourceSection($lines, $operations);
        }
        if ($options['calls'] ?? false) {
            $this->appendCallgraphSection($lines, $operations);
        }

        $first = $operations[0];
        $lines[] = '';
        $lines[] = 'Inspect an operation:';
        $lines[] = '  kaly-mago explore ' . $first['declaration']['name'] . '::' . $first['method']['name'];

        return ['status' => 0, 'output' => implode("\n", $lines) . "\n"];
    }

    private function renderSymbol(string $query): array
    {
        [$declaration, $candidates] = $this->resolveSymbol($query);
        if ($declaration === null) {
            if ($candidates !== []) {
                $lines = ['Ambiguous symbol `' . $query . '`. Candidates:', ''];
                foreach ($candidates as $candidate) {
                    $lines[] = $candidate['fqcn'] . '  ' . $candidate['file'] . ':' . $candidate['line'];
                }
                $lines[] = '';
                $lines[] = 'Use a fully qualified PHP name.';

                return ['status' => 2, 'output' => implode("\n", $lines) . "\n"];
            }

            return [
                'status' => 1,
                'output' => 'No declaration named `' . $query . "` was found. Try `kaly-mago explore` or a concept query.\n",
            ];
        }

        $lines = [
            $declaration['fqcn'],
            $declaration['file'] . ':' . $declaration['line'] . '–' . $declaration['endLine'],
            '',
        ];
        if ($declaration['kind'] === 'function') {
            $lines[] = $declaration['signature'];
            if (($declaration['links'] ?? []) !== []) {
                $lines[] = 'Historical references: ' . $this->formatReferenceLinks($declaration['links']);
            }
            $lines[] = '';
            $lines[] = 'Exact implementation:';
            $lines[] = '  kaly-mago explore ' . $declaration['file'] . ':' . $declaration['line'];

            return ['status' => 0, 'output' => implode("\n", $lines) . "\n"];
        }

        $modifiers = implode(' ', array_filter(
            $declaration['modifiers'],
            static fn(string $modifier): bool => !in_array($modifier, ['public', 'private', 'protected'], true),
        ));
        $lines[] = trim(($modifiers === '' ? '' : $modifiers . ' ') . $declaration['kind'] . ' ' . $declaration['name']);
        if ($declaration['doc'] !== '') {
            $lines[] = $declaration['doc'];
        }
        if (($declaration['links'] ?? []) !== []) {
            $lines[] = 'Historical references: ' . $this->formatReferenceLinks($declaration['links']);
        }
        if ($declaration['extends'] !== []) {
            $lines[] = 'Extends: ' . implode(', ', array_map($this->shortName(...), $declaration['extends']));
        }
        if ($declaration['implements'] !== []) {
            $lines[] = 'Implements: ' . implode(', ', array_map($this->shortName(...), $declaration['implements']));
        }
        if ($declaration['kind'] === 'enum' && $declaration['enumCases'] !== []) {
            $lines[] = '';
            $lines[] = 'Cases: ' . implode(' | ', $declaration['enumCases']);
        }
        $visibleProperties = [];
        foreach ($declaration['properties'] ?? [] as $property) {
            $visibleProperties[] = $property['name'] . ': ' . implode('|', array_map($this->shortName(...), $property['types']));
        }
        if ($visibleProperties !== []) {
            $lines[] = '';
            $lines[] = 'Properties:';
            foreach (array_slice($visibleProperties, 0, 8) as $property) {
                $lines[] = '  ' . $property;
            }
            if (count($visibleProperties) > 8) {
                $lines[] = '  8 shown / ' . count($visibleProperties) . ' found';
            }
        }

        $public = [];
        $private = [];
        foreach ($declaration['methods'] ?? [] as $method) {
            if ($method['visibility'] === 'public') {
                $public[] = $method;
            } else {
                $private[] = $method;
            }
        }
        if ($public !== []) {
            $lines[] = '';
            $lines[] = 'Public API:';
            foreach ($public as $method) {
                $lines[] = '  ' . $method['signature'];
                $methodLocation = '    L' . $method['line'] . '–' . $method['endLine'];
                if (($method['links'] ?? []) !== []) {
                    $methodLocation .= ' [links: ' . $this->formatReferenceLinks($method['links']) . ']';
                }
                $lines[] = $methodLocation;
            }
        }
        if ($private !== []) {
            $lines[] = '';
            $lines[] = 'Non-public methods:';
            foreach ($private as $method) {
                $methodRow = sprintf('  %-28s L%d–%d', $method['name'] . '(...)', $method['line'], $method['endLine']);
                if (($method['links'] ?? []) !== []) {
                    $methodRow .= ' [links: ' . $this->formatReferenceLinks($method['links']) . ']';
                }
                $lines[] = $methodRow;
            }
        }

        $dependencies = [];
        foreach ($declaration['methods'] ?? [] as $method) {
            if ($method['name'] !== '__construct') {
                continue;
            }
            foreach ($method['parameters'] as $parameter) {
                array_push($dependencies, ...$parameter['types']);
            }
        }
        foreach ($declaration['properties'] ?? [] as $property) {
            array_push($dependencies, ...$property['types']);
        }
        $dependencies = $this->knownReferences(array_values(array_unique($dependencies)));
        if ($dependencies !== []) {
            $lines[] = '';
            $lines[] = 'Dependencies:';
            foreach ($dependencies as $dependency) {
                $lines[] = '  ' . $this->shortName($dependency);
            }
        }

        $related = $this->knownReferences($declaration['references']);
        if ($related !== []) {
            $lines[] = '';
            $lines[] = 'Related declarations:';
            foreach (array_slice($related, 0, 12) as $reference) {
                $lines[] = '  ' . $this->shortName($reference);
            }
            if (count($related) > 12) {
                $lines[] = '  12 shown / ' . count($related) . ' found';
            }
        }

        return ['status' => 0, 'output' => implode("\n", $lines) . "\n"];
    }

    /**
     * @param array{calls?: bool} $options
     */
    private function renderMethod(string $classQuery, string $methodName, array $options = []): array
    {
        [$declaration, $candidates] = $this->resolveSymbol($classQuery);
        if ($declaration === null) {
            if ($candidates !== []) {
                $lines = ['Ambiguous class `' . $classQuery . '`. Candidates:'];
                foreach ($candidates as $candidate) {
                    $lines[] = $candidate['fqcn'] . '  ' . $candidate['file'] . ':' . $candidate['line'];
                }

                return ['status' => 2, 'output' => implode("\n", $lines) . "\n"];
            }

            return ['status' => 1, 'output' => 'No class-like declaration named `' . $classQuery . "` was found.\n"];
        }

        $method = null;
        foreach ($declaration['methods'] ?? [] as $candidate) {
            if (strcasecmp($candidate['name'], $methodName) === 0) {
                $method = $candidate;
                break;
            }
        }
        if ($method === null) {
            return ['status' => 1, 'output' => 'Method `' . $methodName . '` was not found on ' . $declaration['fqcn'] . ".\n"];
        }

        $output = $this->renderExactDeclaration($declaration, $method);
        if ($options['calls'] ?? false) {
            $lines = [];
            $this->appendCallgraphSection($lines, [['declaration' => $declaration, 'method' => $method, 'reason' => 'exact']]);
            $output .= "\n" . implode("\n", $lines) . "\n";
        }

        return ['status' => 0, 'output' => $output];
    }

    private function renderFileLine(string $file, int $line): array
    {
        $normalized = $this->normalizeFileQuery($file);
        $exactMatches = [];
        $suffixMatches = [];
        foreach ($this->declarations as $declaration) {
            if ($declaration['file'] === $normalized) {
                $exactMatches[] = $declaration;
            } elseif ($normalized !== '' && str_ends_with($declaration['file'], '/' . $normalized)) {
                $suffixMatches[] = $declaration;
            }
        }
        $candidates = $exactMatches !== [] ? $exactMatches : $suffixMatches;
        foreach ($candidates as $declaration) {
            foreach ($declaration['methods'] ?? [] as $method) {
                if ($line >= ($method['prefixLine'] ?? $method['line']) && $line <= $method['endLine']) {
                    return ['status' => 0, 'output' => $this->renderExactDeclaration($declaration, $method)];
                }
            }
            if ($line >= ($declaration['prefixLine'] ?? $declaration['line']) && $line <= $declaration['endLine']) {
                $source = file_get_contents($this->root . '/' . $declaration['file']);
                if ($source === false) {
                    return ['status' => 1, 'output' => 'Unable to read ' . $declaration['file'] . "\n"];
                }
                $output =
                    $declaration['fqcn']
                    . "\n"
                    . $declaration['file']
                    . ':'
                    . $declaration['line']
                    . '–'
                    . $declaration['endLine']
                    . "\n\n";
                $prefixStart = $this->declarationStartOffset($source, $declaration['prefixStart']);
                $output .= rtrim(substr($source, $prefixStart, $declaration['end'] - $prefixStart)) . "\n";

                return ['status' => 0, 'output' => $output];
            }
        }

        return ['status' => 1, 'output' => 'No enclosing PHP declaration found at ' . $file . ':' . $line . ".\n"];
    }

    private function normalizeFileQuery(string $file): string
    {
        $isAbsolute = str_starts_with($file, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $file) === 1;
        $realFile = $isAbsolute ? realpath($file) : false;
        $normalized = trim(str_replace('\\', '/', $realFile === false ? $file : $realFile), '/');
        $rootPath = trim(str_replace('\\', '/', $this->root), '/');
        if ($normalized !== '' && str_starts_with($normalized, $rootPath . '/')) {
            return substr($normalized, strlen($rootPath) + 1);
        }

        return $normalized;
    }

    /**
     * @return array{eligible: int, candidates: int, tokenized: int, selectionTime: float, extractionTime: float, artifactReadTime: float, artifactReads: int}
     */
    public function scanStats(): array
    {
        return [
            'eligible' => count($this->scanFiles['eligible']),
            'candidates' => count($this->scanFiles['candidates']),
            'tokenized' => count($this->scanFiles['tokenized']),
            'selectionTime' => $this->scanStats['selectionTime'],
            'extractionTime' => $this->scanStats['extractionTime'],
            'artifactReadTime' => $this->scanStats['artifactReadTime'],
            'artifactReads' => $this->scanStats['artifactReads'],
        ];
    }

    private function scanConcept(
        string $domainQuery,
        ?string $capability = null,
        string $strategy = 'convention',
        array $options = [],
    ): void {
        if ($strategy === 'full') {
            $this->scan();
            $this->conceptDirectories = [];
            $this->indexConceptNeighborhoods(array_keys($this->scanFiles['candidates']), $domainQuery . ' ' . (string) $capability);
            $this->sortScannedArtifacts();

            return;
        }

        $this->conceptDirectories = [];
        $this->scan($this->conceptScanFilter($domainQuery, $capability));
        if ($strategy === 'lexical') {
            return;
        }

        $this->indexConceptNeighborhoods(array_keys($this->scanFiles['candidates']), $domainQuery . ' ' . (string) $capability);
        [$seedNames, $seedReferences] = $this->conceptSeedEvidence($domainQuery, $capability, $options);
        $this->expandReferenceFiles($seedReferences);
        if ($capability === null) {
            $this->indexFilesContainingAny($seedNames);
        }

        $this->sortScannedArtifacts();
    }

    /**
     * @param list<string> $initialCandidates
     */
    private function indexConceptNeighborhoods(array $initialCandidates, string $query): void
    {
        $words = $this->words($query);
        if ($words === []) {
            return;
        }
        $matches = [];
        $directoryNameMatches = [];
        foreach ($initialCandidates as $relative) {
            $directory = dirname($relative);
            $directoryText = str_replace(['/', '-', '_'], ' ', strtolower($directory));
            $basename = strtolower(pathinfo($relative, PATHINFO_FILENAME));
            foreach ($words as $word) {
                if (str_contains($basename, $word)) {
                    $matches[$directory][strtolower($relative)] = true;
                }
                if (str_contains($directoryText, $word)) {
                    $directoryNameMatches[$directory] = true;
                }
            }
        }
        $directories = $directoryNameMatches;
        foreach ($matches as $directory => $files) {
            if (count($files) > 1) {
                $directories[$directory] = true;
            }
        }
        if ($directories === []) {
            return;
        }

        $directorySizes = [];
        foreach (array_keys($this->scanFiles['eligible']) as $relative) {
            $directory = dirname($relative);
            $directorySizes[$directory] = ($directorySizes[$directory] ?? 0) + 1;
        }

        $files = [];
        foreach (array_keys($this->scanFiles['eligible']) as $relative) {
            $directory = dirname($relative);
            if (array_key_exists($directory, $directories) && ($directorySizes[$directory] ?? 0) <= 24) {
                $files[] = $relative;
            }
        }
        foreach (array_keys($directories) as $directory) {
            if ($directory !== '.' && ($directorySizes[$directory] ?? 0) <= 24) {
                $this->conceptDirectories[$directory] = [
                    'score' => (count($matches[$directory] ?? []) * 2) + (array_key_exists($directory, $directoryNameMatches) ? 1 : 0),
                    'files' => $directorySizes[$directory] ?? 0,
                ];
            }
        }
        $this->indexCandidateFiles($files);
    }

    /**
     * @return array{list<string>, list<string>}
     */
    private function conceptSeedEvidence(string $domainQuery, ?string $capability, array $options): array
    {
        $names = [];
        $references = [];
        if ($capability !== null) {
            $domainKey = $this->resolveGroup($domainQuery) ?? $this->slug($domainQuery);
            $scopedAssociation = $domainQuery . ':' . $capability;
            $operations = [];
            foreach ($this->declarations as $declaration) {
                $inDomain =
                    $declaration['domain'] === $domainKey
                    || $this->hasDiscoverAssociation($declaration, $domainQuery)
                    || $this->matches($domainQuery, $declaration['searchableText']);
                foreach ($declaration['methods'] ?? [] as $method) {
                    $explicit = $this->methodHasDiscoverAssociation($method, $scopedAssociation);
                    if ($this->isHiddenMagicMethod($method['name'], $explicit)) {
                        continue;
                    }
                    $methodMatches = $this->matches($capability, $method['name'] . ' ' . $method['doc']);
                    $publicCapabilityEntrypoint =
                        ($method['visibility'] ?? 'public') === 'public'
                        && $this->matches($capability, $declaration['name'] . ' ' . $declaration['doc']);
                    if (!$explicit && (!$inDomain || !$methodMatches && !$publicCapabilityEntrypoint)) {
                        continue;
                    }
                    $operations[] = [
                        'declaration' => $declaration,
                        'method' => $method,
                        'reason' => $explicit ? 'explicit' : 'match',
                    ];
                }
            }

            $operations = $this->sortOperations($operations, $domainKey, $capability);
            $operationLimit = $options['all'] ?? false ? PHP_INT_MAX : max(1, (int) ($options['limit'] ?? 8));
            foreach (array_slice($operations, 0, $operationLimit) as $operation) {
                $method = $operation['method'];
                $names[] = $operation['declaration']['name'];
                $methodReferences = $method['references'] ?? [];
                foreach ($method['parameters'] ?? [] as $parameter) {
                    array_push($methodReferences, ...$parameter['types']);
                }
                array_push($references, ...$methodReferences, ...$method['returnTypes'] ?? []);
            }

            return [array_values(array_unique($names)), array_values(array_unique($references))];
        }

        $domainKey = $this->resolveGroup($domainQuery);
        foreach ($this->declarations as $declaration) {
            $selected =
                $domainKey !== null && $declaration['domain'] === $domainKey
                || $this->hasDiscoverAssociation($declaration, $domainQuery)
                || $this->matches($domainQuery, $declaration['searchableText']);
            if (!$selected) {
                continue;
            }
            $names[] = $declaration['name'];
            array_push($references, ...$declaration['references'] ?? []);
        }

        return [array_values(array_unique($names)), array_values(array_unique($references))];
    }

    /**
     * @param list<string> $references
     * @return list<array<string, mixed>>
     */
    private function expandReferenceFiles(array $references): array
    {
        $files = [];
        foreach ($references as $reference) {
            $reference = ltrim($reference, '?');
            $shortName = $this->shortSymbolName($reference);
            if ($shortName === '' || $this->isBuiltinTypeName($shortName)) {
                continue;
            }
            $mapped = $this->discoveredSymbolFiles[strtolower($reference)] ?? null;
            if ($mapped !== null) {
                $files[$mapped] = true;
                continue;
            }
            foreach (array_keys($this->scanFiles['eligible']) as $relative) {
                if (strcasecmp(basename($relative), $shortName . '.php') === 0) {
                    $files[$relative] = true;
                }
            }
        }

        return $this->indexCandidateFiles(array_keys($files));
    }

    /**
     * @param list<string> $names
     * @return list<array<string, mixed>>
     */
    private function indexFilesContainingAny(array $names): array
    {
        $needles = [];
        foreach ($names as $name) {
            $name = strtolower($this->shortSymbolName($name));
            if ($name !== '' && !$this->isBuiltinTypeName($name)) {
                $needles[$name] = true;
            }
        }
        $needles = array_keys($needles);
        if ($needles === []) {
            return [];
        }

        $files = [];
        $selectionStart = microtime(true);
        foreach (array_keys($this->scanFiles['eligible']) as $relative) {
            if (array_key_exists($relative, $this->scanFiles['tokenized'])) {
                continue;
            }
            $source = file_get_contents($this->root . '/' . $relative);
            if ($source === false) {
                continue;
            }
            $haystack = strtolower($source);
            foreach ($needles as $needle) {
                $pattern = '/(?<![a-z0-9_\x80-\xff])' . preg_quote($needle, '/') . '(?![a-z0-9_\x80-\xff])/';
                if (preg_match($pattern, $haystack) === 1) {
                    $files[$relative] = true;
                    break;
                }
            }
        }
        $this->scanStats['selectionTime'] += microtime(true) - $selectionStart;

        return $this->indexCandidateFiles(array_keys($files));
    }

    /**
     * @param list<string> $files
     * @return list<array<string, mixed>>
     */
    private function indexCandidateFiles(array $files): array
    {
        sort($files);
        $declarations = [];
        foreach ($files as $relative) {
            if (!array_key_exists($relative, $this->scanFiles['eligible'])) {
                continue;
            }
            $this->scanFiles['candidates'][$relative] = true;
            array_push($declarations, ...$this->indexSourceFile($this->root . '/' . $relative, $relative));
        }

        return $declarations;
    }

    private function conceptScanFilter(string $domainQuery, ?string $capability): \Closure
    {
        $needles = $this->words($domainQuery . ' ' . (string) $capability);
        $compactNeedle = implode('', $needles);
        $compactPattern = null;
        if ($compactNeedle !== '') {
            $compactPattern =
                '/'
                . implode('[^a-z0-9]*+', array_map(static fn(string $character): string => preg_quote(
                    $character,
                    '/',
                ), str_split($compactNeedle)))
                . '/';
        }

        return function (string $path, string $relative) use ($needles, $compactPattern): bool {
            $source = file_get_contents($path);
            if ($source === false) {
                return false;
            }
            $this->registerDiscoveredSymbols($source, $relative);
            if ($needles === []) {
                return true;
            }
            $haystack = strtolower($relative . '\n' . $source);
            $direct = true;
            foreach ($needles as $needle) {
                if (!str_contains($haystack, $needle)) {
                    $direct = false;
                    break;
                }
            }
            if ($direct) {
                return true;
            }
            return $compactPattern !== null && preg_match($compactPattern, $haystack) === 1;
        };
    }

    private function registerDiscoveredSymbols(string $source, string $relative): void
    {
        // This lightweight map is discovery evidence only; PhpSourceIndexer remains
        // the authority for parsed declarations.
        $namespace = '';
        if (preg_match('/^\s*namespace\s+([^;{]+)/m', $source, $namespaceMatch) === 1) {
            $namespace = trim($namespaceMatch[1], " \\");
        }
        foreach ($this->config['domainAttributes'] as $attribute) {
            $shortAttribute = basename(str_replace('\\', '/', (string) $attribute));
            if (preg_match('/#\[[^\]]*' . preg_quote($shortAttribute, '/') . '\s*\(\s*[\'"]([^\'"]+)/i', $source, $domainMatch) === 1) {
                $this->discoveredFileDomains[$relative] = $this->slug($domainMatch[1]);
                break;
            }
        }
        preg_match_all(
            '/^\s*(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+([A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)/mi',
            $source,
            $declarations,
        );
        foreach ($declarations[1] as $name) {
            $fqcn = ($namespace === '' ? '' : $namespace . '\\') . $name;
            $this->discoveredSymbolFiles[strtolower($fqcn)] = $relative;
            $this->discoveredShortNames[strtolower($name)][$relative] = true;
        }
    }

    private function isBuiltinTypeName(string $name): bool
    {
        return in_array(
            strtolower($name),
            [
                'array',
                'bool',
                'callable',
                'false',
                'float',
                'int',
                'iterable',
                'mixed',
                'never',
                'null',
                'object',
                'self',
                'static',
                'string',
                'true',
                'void',
            ],
            true,
        );
    }

    private function scanSymbolSummary(string $query): void
    {
        $queryName = $this->shortSymbolName($query);
        $this->scan($this->symbolFileNameScanFilter($queryName));
        [$declaration] = $this->resolveSymbol($query);
        if ($declaration === null) {
            $this->declarations = null;
            $this->scanFiles = ['eligible' => [], 'candidates' => [], 'tokenized' => []];
            $this->scan($this->symbolScanFilter($query));
            [$declaration] = $this->resolveSymbol($query);
        }
        if ($declaration === null) {
            return;
        }

        $names = [$queryName];
        foreach ($declaration['references'] ?? [] as $reference) {
            $names[] = $this->shortSymbolName($reference);
        }
        $this->declarations = null;
        $this->scanFiles = ['eligible' => [], 'candidates' => [], 'tokenized' => []];
        $this->scan($this->symbolListScanFilter($names));
    }

    private function symbolFileNameScanFilter(string $shortName): \Closure
    {
        return static fn(string $path, string $relative): bool => $shortName !== '' && stripos(basename($relative), $shortName) !== false;
    }

    private function symbolScanFilter(string $classQuery): \Closure
    {
        return $this->symbolListScanFilter([$this->shortSymbolName($classQuery)]);
    }

    /**
     * @param list<string> $names
     */
    private function symbolListScanFilter(array $names): \Closure
    {
        $uniqueNames = [];
        foreach ($names as $name) {
            if ($name !== '') {
                $uniqueNames[strtolower($name)] = $name;
            }
        }
        $uniqueNames = array_values($uniqueNames);

        return static function (string $path, string $relative) use ($uniqueNames): bool {
            $source = file_get_contents($path);
            if ($source === false) {
                return false;
            }
            foreach ($uniqueNames as $name) {
                if (stripos($source, $name) !== false) {
                    return true;
                }
            }

            return false;
        };
    }

    private function shortSymbolName(string $name): string
    {
        $name = trim($name, '\\?');
        $separatorPosition = strrpos($name, '\\');

        return $separatorPosition === false ? $name : substr($name, $separatorPosition + 1);
    }

    /**
     * @param array<string, mixed> $declaration
     * @param array<string, mixed> $method
     */
    private function renderExactDeclaration(array $declaration, array $method): string
    {
        $source = file_get_contents($this->root . '/' . $declaration['file']);
        if ($source === false) {
            return 'Unable to read ' . $declaration['file'] . "\n";
        }
        $owner = $declaration['kind'] === 'function' ? '' : $declaration['fqcn'] . '::';
        $output = $owner . $method['name'] . "\n";
        $output .= $declaration['file'] . ':' . $method['line'] . '–' . $method['endLine'] . "\n\n";
        $prefixStart = $this->declarationStartOffset($source, $method['prefixStart']);
        $output .= rtrim(substr($source, $prefixStart, $method['end'] - $prefixStart)) . "\n";

        return $output;
    }

    /**
     * @return array{0: array<string, mixed>|null, 1: list<array<string, mixed>>}
     */
    private function resolveSymbol(string $query): array
    {
        $query = trim($query, '\\');
        $exact = $this->byFqcn[strtolower($query)] ?? null;
        if ($exact !== null) {
            return [$exact, []];
        }
        $short = $this->byShortName[strtolower($query)] ?? [];
        if (count($short) === 1) {
            return [$short[0], []];
        }
        if (count($short) > 1) {
            usort($short, static fn(array $left, array $right): int => $left['fqcn'] <=> $right['fqcn']);

            return [null, $short];
        }
        $suffix = [];
        foreach ($this->declarations as $declaration) {
            if (str_ends_with(strtolower($declaration['fqcn']), '\\' . strtolower($query))) {
                $suffix[] = $declaration;
            }
        }
        if (count($suffix) === 1) {
            return [$suffix[0], []];
        }

        return [null, $suffix];
    }

    private function looksLikeSymbol(string $query): bool
    {
        return str_contains($query, '\\') || preg_match('/^[A-Z]/', $query) === 1;
    }

    private function resolveGroup(string $query): ?string
    {
        $wanted = $this->slug($query);
        $groups = [];
        foreach ($this->declarations as $declaration) {
            $groups[$declaration['domain']] = true;
        }
        foreach (array_keys($groups) as $group) {
            if ($group === $wanted) {
                return $group;
            }
        }
        foreach (array_keys($groups) as $group) {
            if ($this->matches($wanted, $group)) {
                return $group;
            }
        }

        return null;
    }

    /**
     * Returns direct relationships that are useful for a broad inventory.
     *
     * Constructor dependencies are implementation noise unless they point to a
     * meaningful capability or domain type; operation signatures remain the
     * primary relationship evidence.
     *
     * @param array<string, mixed> $declaration
     * @return list<string>
     */
    private function explorationReferences(array $declaration, string $query, ?string $domainKey): array
    {
        $references = array_merge($declaration['extends'] ?? [], $declaration['implements'] ?? []);
        $declarationIsInScope =
            $domainKey !== null && $declaration['domain'] === $domainKey
            || $this->matches($query, $declaration['name'] . ' ' . $declaration['file'] . ' ' . $declaration['doc']);
        foreach ($declaration['methods'] ?? [] as $method) {
            if (($method['visibility'] ?? 'public') !== 'public') {
                continue;
            }
            $methodIsRelevant =
                $declarationIsInScope || $this->matches($query, $method['name'] . ' ' . $method['doc'] . ' ' . $method['signature']);
            if (!$methodIsRelevant) {
                continue;
            }
            foreach ($method['parameters'] as $parameter) {
                foreach ($parameter['types'] as $type) {
                    $target = $this->byFqcn[strtolower($type)] ?? null;
                    if ($method['name'] !== '__construct' || $target !== null && $target['architecturalKind'] !== 'class') {
                        $references[] = $type;
                    }
                }
            }
            if ($method['name'] !== '__construct') {
                array_push($references, ...$method['returnTypes'], ...$method['references']);
            }
        }

        return array_values(array_unique($references));
    }

    /**
     * @param list<array<string, mixed>> $declarations
     * @return array<string, int>
     */
    private function relatedDomains(array $declarations, string $selectedDomain): array
    {
        $counts = [];
        foreach ($declarations as $declaration) {
            foreach ($declaration['references'] ?? [] as $reference) {
                $domain = $this->referenceDomain($reference);
                if ($domain !== null && $domain !== $selectedDomain) {
                    $counts[$domain] = ($counts[$domain] ?? 0) + 1;
                }
            }
        }
        $rows = [];
        foreach ($counts as $domain => $count) {
            $rows[] = ['domain' => $domain, 'count' => $count];
        }
        usort($rows, static function (array $left, array $right): int {
            $countOrder = $right['count'] <=> $left['count'];

            return $countOrder !== 0 ? $countOrder : strcmp($left['domain'], $right['domain']);
        });

        return array_column($rows, 'count', 'domain');
    }

    private function referenceDomain(string $reference): ?string
    {
        $reference = ltrim($reference, '?');
        $target = $this->byFqcn[strtolower($reference)] ?? null;
        if ($target !== null) {
            return $target['domain'];
        }
        $file = $this->discoveredSymbolFiles[strtolower($reference)] ?? null;
        if ($file === null) {
            return null;
        }
        $namespace = '';
        $separator = strrpos($reference, '\\');
        if ($separator !== false) {
            $namespace = substr($reference, 0, $separator);
        }
        if (array_key_exists($file, $this->discoveredFileDomains)) {
            return $this->discoveredFileDomains[$file];
        }

        return $this->inferDomain([
            'attributes' => [],
            'file' => $file,
            'namespace' => $namespace,
        ]);
    }

    /**
     * @param array<string, array{declaration: array<string, mixed>, reason: string}> $rows
     * @param array{all?: bool, limit?: int} $options
     * @param list<string> $lines
     */
    private function appendDeclarationSection(
        array &$lines,
        string $heading,
        array $rows,
        array $options,
        ?string $priorityQuery = null,
    ): void {
        if ($rows === []) {
            return;
        }
        $rows = $this->sortItems($rows);
        $limit = $options['all'] ?? false ? PHP_INT_MAX : max(1, (int) ($options['limit'] ?? 8));
        $shown = array_slice($rows, 0, $limit);
        $lines[] = $heading;
        foreach ($shown as $item) {
            $declaration = $item['declaration'];
            $detail = $this->declarationRowDetail($declaration, $priorityQuery);
            $reason = $this->reasonWithReferenceLinks($item['reason'], $declaration['links'] ?? []);
            $lines[] = trim(sprintf(
                '%-24s %-42s %s:%d [%s]',
                $this->displayDeclarationName($declaration),
                $detail,
                $declaration['file'],
                $declaration['line'],
                $reason,
            ));
        }
        if (count($rows) > count($shown)) {
            $lines[] = count($shown) . ' shown / ' . count($rows) . ' found; use --all or --kind to expand';
        }
        $lines[] = '';
    }

    /** @param array<string, mixed> $declaration */
    private function declarationRowDetail(array $declaration, ?string $priorityQuery): string
    {
        if ($declaration['kind'] === 'enum') {
            $cases = $declaration['enumCases'];

            return count($cases) <= 4 ? implode(' | ', $cases) : count($cases) . ' cases';
        }
        $operations = [];
        foreach ($declaration['methods'] ?? [] as $method) {
            if ($method['visibility'] === 'public' && !$this->isHiddenMagicMethod($method['name'])) {
                $operations[] = $method['name'];
            }
        }
        if ($priorityQuery !== null) {
            $matchingOperations = [];
            $otherOperations = [];
            foreach ($operations as $operation) {
                if ($this->matches($priorityQuery, $operation)) {
                    $matchingOperations[] = $operation;
                } else {
                    $otherOperations[] = $operation;
                }
            }
            $operations = array_merge($matchingOperations, $otherOperations);
        }
        $detail = implode(', ', array_slice($operations, 0, 4));
        if (count($operations) > 4) {
            $detail .= ' +' . (count($operations) - 4) . ' more';
        }

        return $detail;
    }

    /**
     * @param list<string> $lines
     */
    private function appendLocationSection(array &$lines): void
    {
        if ($this->conceptDirectories === []) {
            return;
        }
        $rows = [];
        foreach ($this->conceptDirectories as $directory => $detail) {
            $rows[] = ['directory' => $directory, 'score' => $detail['score'], 'files' => $detail['files']];
        }
        usort($rows, static function (array $left, array $right): int {
            $scoreOrder = $right['score'] <=> $left['score'];
            if ($scoreOrder !== 0) {
                return $scoreOrder;
            }
            $sizeOrder = $left['files'] <=> $right['files'];

            return $sizeOrder !== 0 ? $sizeOrder : strcmp($left['directory'], $right['directory']);
        });

        if ($lines !== [] && end($lines) !== '') {
            $lines[] = '';
        }
        $lines[] = 'LOCATION';
        $shown = array_slice($rows, 0, 3);
        foreach ($shown as $row) {
            $count = $row['files'];
            $lines[] = rtrim($row['directory'], '/') . '/ — ' . $count . ' PHP file' . ($count === 1 ? '' : 's');
        }
        if (count($rows) > count($shown)) {
            $lines[] = count($shown) . ' shown / ' . count($rows) . ' locations';
        }
        $lines[] = '';
    }

    /**
     * @param list<string> $lines
     * @param list<array{declaration: array<string, mixed>, method: array<string, mixed>, reason: string}> $operations
     */
    private function appendCallgraphSection(array &$lines, array $operations): void
    {
        $analysis = (new CallgraphAnalyzer($this->root))->analyzeProject();
        if ($lines !== [] && end($lines) !== '') {
            $lines[] = '';
        }
        $lines[] = 'CALLGRAPH (experimental)';
        if (!$analysis['available']) {
            $lines[] = 'Unavailable: ' . $analysis['error'];
            $lines[] = 'Exploration results above remain valid without structural enrichment.';

            return;
        }

        $displayedOperations = array_slice($operations, 0, self::CALLGRAPH_OPERATION_LIMIT);
        $enrichment = $this->callgraphEnrichment($displayedOperations, $analysis['rows']);
        $lines[] = sprintf('1 process · %d files · %.0f ms', $analysis['files'], $analysis['elapsed'] * 1000);
        $hasUncertainty = false;
        foreach ($displayedOperations as $index => $operation) {
            $entry = $enrichment[$index];
            $hasUncertainty = $hasUncertainty || $entry['uncertainCallers'] !== [] || $entry['uncertainCalls'] !== [];
            $lines[] = '';
            $lines[] = $operation['declaration']['name'] . '::' . $operation['method']['name'];
            $lines[] = '  CALLERS';
            $this->appendCallgraphEntries(
                $lines,
                array_merge($entry['callers'], $entry['uncertainCallers']),
                '    (none statically resolved)',
            );
            $lines[] = '  CALLS';
            $this->appendCallgraphEntries($lines, array_merge($entry['calls'], $entry['uncertainCalls']), '    (none statically resolved)');
        }
        if (count($operations) > count($displayedOperations)) {
            $lines[] = '';
            $lines[] = count($displayedOperations) . ' enriched / ' . count($operations) . ' displayed operations';
        }
        if ($hasUncertainty) {
            $lines[] = '';
            $lines[] = '? marks name-only matches whose receiver type is unresolved.';
        }
    }

    /**
     * @param list<string> $lines
     * @param list<array{label: string, line: int, uncertain: bool}> $entries
     */
    private function appendCallgraphEntries(array &$lines, array $entries, string $emptyLine): void
    {
        if ($entries === []) {
            $lines[] = $emptyLine;

            return;
        }
        foreach (array_slice($entries, 0, 6) as $entry) {
            $line = '    ' . $entry['label'];
            if ($entry['line'] > 0) {
                $line .= ' L' . $entry['line'];
            }
            if ($entry['uncertain']) {
                $line .= '?';
            }
            $lines[] = $line;
        }
        if (count($entries) > 6) {
            $lines[] = '    6 shown / ' . count($entries) . ' found';
        }
    }

    /**
     * @param list<array{declaration: array<string, mixed>, method: array<string, mixed>, reason: string}> $operations
     * @param list<array<string, mixed>> $rows
     * @return array<int, array{
     *     callers: list<array{label: string, line: int, uncertain: bool}>,
     *     uncertainCallers: list<array{label: string, line: int, uncertain: bool}>,
     *     calls: list<array{label: string, line: int, uncertain: bool}>,
     *     uncertainCalls: list<array{label: string, line: int, uncertain: bool}>
     * }>
     */
    private function callgraphEnrichment(array $operations, array $rows): array
    {
        $results = [];
        $targetIndexes = [];
        $ownerIndexes = [];
        foreach ($operations as $index => $operation) {
            $results[$index] = [
                'callers' => [],
                'uncertainCallers' => [],
                'calls' => [],
                'uncertainCalls' => [],
            ];
            $targetIndexes[strtolower($operation['declaration']['fqcn'] . '::' . $operation['method']['name'])][] = $index;
            $ownerKey = strtolower(
                $operation['declaration']['file'] . "\0" . $operation['declaration']['name'] . "\0" . $operation['method']['name'],
            );
            $ownerIndexes[$ownerKey] = $index;
        }

        $declaredMethods = [];
        $containerTypes = [];
        foreach ($rows as $row) {
            $file = $this->relativePath((string) ($row['file'] ?? ''));
            foreach ($row['methods'] ?? [] as $method) {
                if (!is_array($method)) {
                    continue;
                }
                $container = (string) ($method['container'] ?? '');
                $methodName = (string) ($method['name'] ?? '');
                if ($container === '' || $methodName === '') {
                    continue;
                }
                $containerKey = strtolower($file . "\0" . $container);
                $namespace = trim((string) ($row['namespace'] ?? ''), '\\');
                $containerTypes[$containerKey] = ($namespace === '' ? '' : $namespace . '\\') . $container;
                $declaredMethods[strtolower($file . "\0" . $container . "\0" . $methodName)] = true;
            }
        }

        $callTypes = ['method_call' => true, 'nullsafe_method_call' => true, 'static_call' => true];
        foreach ($rows as $row) {
            $file = $this->relativePath((string) ($row['file'] ?? ''));
            foreach ($row['calls'] ?? [] as $call) {
                if (!is_array($call)) {
                    continue;
                }
                $type = (string) ($call['type'] ?? '');
                if (!array_key_exists($type, $callTypes)) {
                    continue;
                }
                $line = max(0, (int) ($call['line'] ?? 0));
                $callerName = $this->callgraphCallerLabel($call);
                $container = (string) ($call['container'] ?? '');
                $target = (string) ($call['target'] ?? '');
                $selfResolved = null;
                if (($call['on'] ?? '') === 'this' && $container !== '' && $target !== '') {
                    $declarationKey = strtolower($file . "\0" . $container . "\0" . $target);
                    if (array_key_exists($declarationKey, $declaredMethods)) {
                        $containerKey = strtolower($file . "\0" . $container);
                        $selfResolved = ($containerTypes[$containerKey] ?? $container) . '::' . $target;
                    }
                }
                $resolved = (string) ($call['resolved'] ?? '');
                if ($resolved === '' && $selfResolved !== null) {
                    $resolved = $selfResolved;
                }

                $callerKey = strtolower($file . "\0" . $container . "\0" . (string) ($call['caller'] ?? ''));
                if (array_key_exists($callerKey, $ownerIndexes)) {
                    $operationIndex = $ownerIndexes[$callerKey];
                    [$label, $uncertain] = $this->callgraphCalleeLabel($call, $resolved);
                    $this->addCallgraphEntry($results[$operationIndex][$uncertain ? 'uncertainCalls' : 'calls'], $label, $line, $uncertain);
                }

                if ($resolved !== '') {
                    foreach ($targetIndexes[strtolower($resolved)] ?? [] as $operationIndex) {
                        $this->addCallgraphEntry($results[$operationIndex]['callers'], $callerName, $line, false);
                    }
                    continue;
                }
                foreach ($operations as $operationIndex => $operation) {
                    if ($this->callgraphTargetMatchesMethod($target, $operation['method']['name'])) {
                        $this->addCallgraphEntry($results[$operationIndex]['uncertainCallers'], $callerName, $line, true);
                    }
                }
            }
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $call
     */
    private function callgraphCallerLabel(array $call): string
    {
        $caller = (string) ($call['caller'] ?? '');
        $container = (string) ($call['container'] ?? '');
        if ($caller === '__top__') {
            return 'top-level code';
        }

        return $container !== '' ? $container . '::' . $caller : $caller;
    }

    /**
     * @param array<string, mixed> $call
     * @return array{string, bool}
     */
    private function callgraphCalleeLabel(array $call, ?string $resolvedOverride = null): array
    {
        $resolved = $resolvedOverride ?? (string) ($call['resolved'] ?? '');
        if ($resolved !== '') {
            return [$this->shortName($resolved), false];
        }
        $target = (string) ($call['target'] ?? 'unknown');

        return [$target, true];
    }

    /**
     * @param list<array{label: string, line: int, uncertain: bool}> $entries
     */
    private function addCallgraphEntry(array &$entries, string $label, int $line, bool $uncertain): void
    {
        foreach ($entries as $entry) {
            if (strcasecmp($entry['label'], $label) === 0 && $entry['line'] === $line) {
                return;
            }
        }
        $entries[] = ['label' => $label, 'line' => $line, 'uncertain' => $uncertain];
    }

    private function callgraphTargetMatchesMethod(string $target, string $method): bool
    {
        $target = strtolower($target);
        $method = strtolower($method);

        return $target === $method || str_ends_with($target, '::' . $method);
    }

    /**
     * @param list<string> $lines
     * @param list<array{declaration: array<string, mixed>, method: array<string, mixed>, reason: string}> $operations
     */
    private function appendOperationLocationSection(array &$lines, array $operations): void
    {
        $counts = [];
        foreach ($operations as $operation) {
            $directory = dirname($operation['declaration']['file']);
            $counts[$directory] = ($counts[$directory] ?? 0) + 1;
        }
        if ($counts === []) {
            return;
        }
        $rows = [];
        foreach ($counts as $directory => $count) {
            $rows[] = ['directory' => $directory, 'count' => $count];
        }
        usort(
            $rows,
            static fn(array $left, array $right): int => [$right['count'], $left['directory']] <=> [$left['count'], $right['directory']],
        );

        if ($lines !== [] && end($lines) !== '') {
            $lines[] = '';
        }
        $lines[] = 'LOCATION';
        $shown = array_slice($rows, 0, 3);
        foreach ($shown as $row) {
            $count = $row['count'];
            $lines[] = rtrim($row['directory'], '/') . '/ — ' . $count . ' matching operation' . ($count === 1 ? '' : 's');
        }
        if (count($rows) > count($shown)) {
            $lines[] = count($shown) . ' shown / ' . count($rows) . ' locations';
        }
        $lines[] = '';
    }

    /**
     * @param list<string> $lines
     * @param list<array{declaration: array<string, mixed>, method: array<string, mixed>, reason: string}> $operations
     */
    private function appendSourceSection(array &$lines, array $operations): void
    {
        if ($lines !== [] && end($lines) !== '') {
            $lines[] = '';
        }
        $lines[] = 'SOURCE';
        $remaining = 6000;
        foreach ($operations as $operation) {
            $snippet = $this->renderExactDeclaration($operation['declaration'], $operation['method']);
            if (strlen($snippet) > $remaining) {
                $lines[] =
                    $operation['declaration']['name']
                    . '::'
                    . $operation['method']['name']
                    . ' omitted — exceeds the shared 6000-byte source budget';
                continue;
            }
            $remaining -= strlen($snippet);
            $lines[] = $snippet;
        }
    }

    /**
     * @param string|false $contents
     * @param list<string> $evidenceNames
     */
    private function strongArtifactEvidence(string $path, string|false $contents, array $evidenceNames): ?string
    {
        foreach ($evidenceNames as $name) {
            if ($this->containsIdentifier($name, $path) || $contents !== false && $this->containsIdentifier($name, $contents)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @param array{kind: string, path: string, name: string, words: string} $artifact
     * @param array{kind: string, evidenceNames: list<string>, domainQuery: string, capability: string, all: bool} $context
     * @param string|false $contents
     * @return array{rank: int, evidence: string}|null
     */
    private function scopedArtifactEvidence(array $artifact, string|false $contents, array $context): ?array
    {
        $strongEvidence = $this->strongArtifactEvidence($artifact['path'], $contents, $context['evidenceNames']);
        if ($strongEvidence !== null) {
            return ['rank' => 0, 'evidence' => $strongEvidence];
        }

        $pathDomain = $this->matches($context['domainQuery'], $artifact['path']);
        $pathCapability = $this->matches($context['capability'], $artifact['path']);
        $isDocumentation = $context['kind'] === 'documentation';
        $textDomain = $isDocumentation && $contents !== false && $this->matches($context['domainQuery'], $contents);
        $textCapability = $isDocumentation && $contents !== false && $this->matches($context['capability'], $contents);
        if ($pathDomain && $pathCapability) {
            return ['rank' => 1, 'evidence' => 'domain + capability in path'];
        }
        if ($pathCapability) {
            return ['rank' => 2, 'evidence' => 'capability path'];
        }
        if ($pathDomain && $textCapability || $textDomain && $pathCapability || $textDomain && $textCapability) {
            return ['rank' => 3, 'evidence' => 'domain + capability in text'];
        }
        if ($isDocumentation && $context['all'] && $textCapability) {
            return ['rank' => 4, 'evidence' => 'capability keyword'];
        }

        return null;
    }

    /**
     * @param list<string> $evidenceNames
     * @param array{all?: bool, limit?: int} $options
     * @return list<array<string, mixed>>
     */
    private function rankScopedArtifacts(string $kind, array $evidenceNames, string $domainQuery, string $capability, array $options): array
    {
        $context = [
            'kind' => $kind,
            'evidenceNames' => $evidenceNames,
            'domainQuery' => $domainQuery,
            'capability' => $capability,
            'all' => $options['all'] ?? false,
        ];
        $rows = [];
        foreach ($this->artifacts as $artifact) {
            if ($artifact['kind'] !== $kind) {
                continue;
            }
            $evidence = $this->scopedArtifactEvidence($artifact, $this->readArtifactPrefix($artifact['path']), $context);
            if ($evidence === null) {
                continue;
            }
            $artifact['rank'] = $evidence['rank'];
            $artifact['evidence'] = $evidence['evidence'];
            $rows[] = $artifact;
        }
        usort($rows, static fn(array $left, array $right): int => [$left['rank'], $left['path']] <=> [$right['rank'], $right['path']]);

        return $rows;
    }

    /**
     * @param list<string> $lines
     * @param list<array<string, mixed>> $rows
     * @param array{all?: bool, limit?: int, source?: bool} $options
     * @param array{capability: string, evidenceNames: list<string>} $testContext
     */
    private function appendScopedArtifactSection(array &$lines, string $heading, array $rows, array $options, array $testContext): void
    {
        if ($rows === []) {
            return;
        }
        $limit = $options['all'] ?? false ? PHP_INT_MAX : max(1, (int) ($options['limit'] ?? 8));
        $total = count($rows);
        $rows = array_slice($rows, 0, $limit);
        if ($lines !== [] && end($lines) !== '') {
            $lines[] = '';
        }
        $lines[] = $heading;
        foreach ($rows as $row) {
            $lines[] = $row['path'] . '  [' . $row['evidence'] . ']';
            if ($heading === 'TESTS' && ($options['source'] ?? false)) {
                foreach ($this->testMethodRows($row['path'], $testContext['capability'], $testContext['evidenceNames']) as $methodRow) {
                    $lines[] = '    ' . $methodRow;
                }
            }
        }
        if ($total > count($rows)) {
            $lines[] = count($rows) . ' shown / ' . $total . ' found; use --all to expand';
        }
        $lines[] = '';
    }

    /**
     * @param list<string> $evidenceNames
     * @return list<string>
     */
    private function testMethodRows(string $relative, string $capability, array $evidenceNames): array
    {
        $this->indexSourceFile($this->root . '/' . $relative, $relative);
        $rows = [];
        foreach ($this->declarations as $declaration) {
            if ($declaration['file'] !== $relative) {
                continue;
            }
            foreach ($declaration['methods'] ?? [] as $method) {
                if (!$this->isRecognizedTestMethod($method)) {
                    continue;
                }
                $score = 2;
                if ($this->matches($capability, $method['name'])) {
                    $score = 0;
                } else {
                    foreach ($evidenceNames as $name) {
                        if ($this->containsIdentifier($name, $method['name'])) {
                            $score = 1;
                            break;
                        }
                    }
                }
                $rows[] = [
                    'name' => $method['name'],
                    'line' => $method['line'],
                    'score' => $score,
                    'links' => $method['links'] ?? [],
                    'owner' => $declaration['name'],
                    'ownerLinks' => $declaration['links'] ?? [],
                ];
            }
        }
        if ($rows === []) {
            return [];
        }
        $preferred = array_values(array_filter($rows, static fn(array $row): bool => $row['score'] < 2));
        if ($preferred !== []) {
            $rows = $preferred;
        }
        usort(
            $rows,
            static fn(array $left, array $right): int => (
                [$left['score'], $left['line'], $left['name']] <=> [$right['score'], $right['line'], $right['name']]
            ),
        );

        return $this->formatTestMethodRows(array_slice($rows, 0, 3));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function formatTestMethodRows(array $rows): array
    {
        $result = [];
        $linkedOwners = [];
        foreach ($rows as $row) {
            if ($row['ownerLinks'] !== [] && !array_key_exists($row['owner'], $linkedOwners)) {
                $result[] = $row['owner'] . ' links: ' . $this->formatReferenceLinks($row['ownerLinks']);
                $linkedOwners[$row['owner']] = true;
            }
            $methodRow = $row['name'] . ':' . $row['line'];
            if ($row['links'] !== []) {
                $methodRow .= ' [links: ' . $this->formatReferenceLinks($row['links']) . ']';
            }
            $result[] = $methodRow;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $method
     */
    private function isRecognizedTestMethod(array $method): bool
    {
        if (str_starts_with(strtolower((string) $method['name']), 'test')) {
            return true;
        }
        foreach ($method['attributes'] ?? [] as $attribute) {
            if (strtolower(basename(str_replace('\\', '/', (string) $attribute['name']))) === 'test') {
                return true;
            }
        }

        return false;
    }

    private function containsIdentifier(string $needle, string $haystack): bool
    {
        if (!str_contains($haystack, $needle)) {
            return false;
        }

        return preg_match('/(?<![A-Za-z0-9_])' . preg_quote($needle, '/') . '(?![A-Za-z0-9_])/', $haystack) === 1;
    }

    /**
     * @param list<array<string, mixed>> $artifacts
     * @param array{all?: bool, limit?: int} $options
     * @param list<string> $lines
     */
    private function appendArtifactSection(array &$lines, string $heading, array $artifacts, array $options): void
    {
        if ($artifacts === []) {
            return;
        }
        usort($artifacts, static fn(array $left, array $right): int => $left['path'] <=> $right['path']);
        $limit = $options['all'] ?? false ? PHP_INT_MAX : max(1, (int) ($options['limit'] ?? 8));
        $shown = array_slice($artifacts, 0, $limit);
        $lines[] = $heading;
        foreach ($shown as $artifact) {
            $lines[] = $artifact['path'];
        }
        if (count($artifacts) > count($shown)) {
            $lines[] = count($shown) . ' shown / ' . count($artifacts) . ' found; use --all to expand';
        }
        $lines[] = '';
    }

    /**
     * @param array<string, array{declaration: array<string, mixed>, reason: string}> $items
     * @return list<array{declaration: array<string, mixed>, reason: string}>
     */
    private function sortItems(array $items): array
    {
        $items = array_values($items);
        usort(
            $items,
            fn(array $left, array $right): int => (
                [
                    $this->reasonRank($left['reason']),
                    strtolower($left['declaration']['name']),
                    strtolower($left['declaration']['fqcn']),
                ] <=> [
                    $this->reasonRank($right['reason']),
                    strtolower($right['declaration']['name']),
                    strtolower($right['declaration']['fqcn']),
                ]
            ),
        );

        return $items;
    }

    /**
     * @param list<array{declaration: array<string, mixed>, method: array<string, mixed>, reason: string}> $operations
     * @return list<array{declaration: array<string, mixed>, method: array<string, mixed>, reason: string}>
     */
    private function sortOperations(array $operations, string $domainKey, string $capability): array
    {
        usort(
            $operations,
            fn(array $left, array $right): int => (
                $this->operationSortKey($left, $domainKey, $capability) <=> $this->operationSortKey($right, $domainKey, $capability)
            ),
        );

        return $operations;
    }

    /**
     * @param array{declaration: array<string, mixed>, method: array<string, mixed>, reason: string} $operation
     * @return array{0: int, 1: int, 2: int, 3: string, 4: string}
     */
    private function operationSortKey(array $operation, string $domainKey, string $capability): array
    {
        $methodName = $operation['method']['name'];
        $rankingName = strcasecmp($methodName, '__invoke') === 0 ? $operation['declaration']['name'] : $methodName;
        $methodRank = 2;
        if ($this->slug($rankingName) === $this->slug($capability)) {
            $methodRank = 0;
        } elseif ($this->matches($capability, $rankingName)) {
            $methodRank = 1;
        }

        return [
            $this->reasonRank($operation['reason']),
            $operation['declaration']['domain'] === $domainKey ? 0 : 1,
            $methodRank,
            strtolower($operation['declaration']['fqcn']),
            strtolower($methodName),
        ];
    }

    private function isHiddenMagicMethod(string $methodName, bool $explicit = false): bool
    {
        if ($explicit || strcasecmp($methodName, '__invoke') === 0) {
            return false;
        }

        return str_starts_with($methodName, '__');
    }

    private function reasonRank(string $reason): int
    {
        return ['explicit' => 0, 'domain' => 1, 'match' => 2, 'related' => 3][$reason] ?? 4;
    }

    /** @param list<string> $links */
    private function reasonWithReferenceLinks(string $reason, array $links): string
    {
        if ($links === []) {
            return $reason;
        }

        return $reason . '; links: ' . $this->formatReferenceLinks($links);
    }

    /** @param list<string> $links */
    private function formatReferenceLinks(array $links): string
    {
        $shown = array_slice($links, 0, self::REFERENCE_DISPLAY_LIMIT);
        $formatted = implode(', ', $shown);
        $omitted = count($links) - count($shown);
        if ($omitted > 0) {
            $formatted .= ' (+' . $omitted . ' omitted)';
        }

        return $formatted;
    }

    /**
     * @return string|false
     */
    private function readArtifactPrefix(string $relative, int $limit = 16_384): string|false
    {
        $readStart = microtime(true);
        ++$this->scanStats['artifactReads'];
        $contents = false;
        $path = $this->root . '/' . $relative;
        if (is_file($path) && is_readable($path)) {
            $handle = fopen($path, 'rb');
            if ($handle !== false) {
                $contents = fread($handle, $limit);
                fclose($handle);
            }
        }
        $this->scanStats['artifactReadTime'] += microtime(true) - $readStart;

        return $contents;
    }

    /**
     * @param array{kind: string, path: string, name: string, words: string} $artifact
     */
    private function artifactMatches(string $query, array $artifact): bool
    {
        if ($this->matches($query, $artifact['path'])) {
            return true;
        }
        if (
            $artifact['kind'] !== 'documentation'
            || strcasecmp(basename($artifact['path']), 'README.md') !== 0
            || !str_contains($artifact['path'], '/')
            || str_starts_with($artifact['path'], 'docs/')
        ) {
            return false;
        }
        $source = $this->readArtifactPrefix($artifact['path']);
        if ($source === false) {
            return false;
        }

        return $this->matches($query, $source);
    }

    /**
     * @param list<array<string, mixed>> $declarations
     * @return list<array<string, mixed>>
     */
    private function matchingTemplates(string $query, array $declarations): array
    {
        $literalReferences = [];
        foreach ($declarations as $declaration) {
            array_push($literalReferences, ...$declaration['templateRefs']);
            foreach ($declaration['methods'] ?? [] as $method) {
                array_push($literalReferences, ...$method['templateRefs']);
            }
        }
        $templates = [];
        foreach ($this->artifacts as $artifact) {
            if ($artifact['kind'] !== 'template') {
                continue;
            }
            foreach ($literalReferences as $reference) {
                if (str_ends_with($artifact['path'], $reference)) {
                    $templates[$artifact['path']] = $artifact;
                    continue 2;
                }
            }
            if ($this->matches($query, $artifact['path'])) {
                $templates[$artifact['path']] = $artifact;
            }
        }

        return array_values($templates);
    }

    /**
     * @param array<string, mixed> $declaration
     */
    private function hasDiscoverAssociation(array $declaration, string $query): bool
    {
        foreach ($this->attributeValues($declaration, 'discover') as $association) {
            if ($this->matches($query, $association)) {
                return true;
            }
        }
        foreach ($declaration['methods'] ?? [] as $method) {
            foreach ($method['attributes'] ?? [] as $attribute) {
                if (!$this->isConfiguredAttribute($attribute['name'], 'discover')) {
                    continue;
                }
                foreach ($attribute['arguments'] as $association) {
                    if ($this->matches($query, $association)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $method
     */
    private function methodHasDiscoverAssociation(array $method, string $query): bool
    {
        foreach ($method['attributes'] ?? [] as $attribute) {
            if (!$this->isConfiguredAttribute($attribute['name'], 'discover')) {
                continue;
            }
            foreach ($attribute['arguments'] as $association) {
                if ($this->slug($association) === $this->slug($query)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $declaration
     * @return list<string>
     */
    private function attributeValues(array $declaration, string $type): array
    {
        $values = [];
        foreach ($declaration['attributes'] ?? [] as $attribute) {
            if (!$this->isConfiguredAttribute($attribute['name'], $type)) {
                continue;
            }
            array_push($values, ...$attribute['arguments']);
        }

        return $values;
    }

    private function isConfiguredAttribute(string $name, string $type): bool
    {
        $short = strtolower(basename(str_replace('\\', '/', $name)));
        $configured = $type === 'domain' ? $this->config['domainAttributes'] : $this->config['discoverAttributes'];
        foreach ($configured as $attribute) {
            if ($short === strtolower(basename(str_replace('\\', '/', (string) $attribute)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $references
     * @return list<string>
     */
    private function knownReferences(array $references): array
    {
        $known = [];
        foreach ($references as $reference) {
            if (array_key_exists(strtolower($reference), $this->byFqcn)) {
                $known[] = $reference;
            }
        }
        sort($known, SORT_NATURAL);

        return array_values(array_unique($known));
    }

    private function matches(string $query, string $text): bool
    {
        $queryWords = $this->words($query);
        if ($queryWords === []) {
            return false;
        }
        $textWords = $this->words($text);
        $compactQuery = implode('', $queryWords);
        $compactLength = strlen($compactQuery);
        if ($compactLength > 0) {
            $textWordCount = count($textWords);
            for ($start = 0; $start < $textWordCount; $start++) {
                $compactText = '';
                for ($end = $start; $end < $textWordCount && strlen($compactText) < $compactLength; $end++) {
                    $compactText .= $textWords[$end];
                    if ($compactText === $compactQuery) {
                        return true;
                    }
                }
            }
        }
        foreach ($queryWords as $word) {
            if (in_array($word, $textWords, true)) {
                continue;
            }
            $found = false;
            if (strlen($word) >= 5) {
                foreach ($textWords as $textWord) {
                    if (str_starts_with($textWord, $word)) {
                        $found = true;
                        break;
                    }
                }
            }
            if (!$found) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function words(string $value): array
    {
        $value = (string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $value);
        $value = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', ' ', $value));

        return array_values(array_filter(explode(' ', $value), static fn(string $word): bool => $word !== ''));
    }

    private function slug(string $value): string
    {
        $value = (string) preg_replace('/(?<=[a-z])(?=[A-Z])/', '-', $value);
        $value = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', $value));

        return trim($value, '-');
    }

    /**
     * @param array<string, mixed> $declaration
     */
    private function displayDeclarationName(array $declaration): string
    {
        $shortName = strtolower($declaration['name']);
        if (count($this->byShortName[$shortName] ?? []) > 1 || count($this->discoveredShortNames[$shortName] ?? []) > 1) {
            return $declaration['fqcn'];
        }

        return $declaration['name'];
    }

    private function displayName(string $group): string
    {
        return str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $group)));
    }

    private function inferArtifactDomain(string $path): string
    {
        $parts = explode('/', dirname($path));
        foreach (array_reverse($parts) as $part) {
            if (!in_array(strtolower($part), ['templates', 'template', 'tests', 'test', 'docs'], true)) {
                return $this->slug($part);
            }
        }

        return 'unassigned';
    }

    private function isTemplatePath(string $relative): bool
    {
        foreach ($this->config['templateDirectories'] as $directory) {
            $directory = trim((string) $directory, '/');
            if ($directory !== '' && str_starts_with($relative, $directory . '/')) {
                return true;
            }
        }

        return preg_match('/(?:^|\/)templates?\//', $relative) === 1;
    }

    private function isTestPath(string $relative): bool
    {
        foreach ($this->config['testDirectories'] as $directory) {
            $directory = trim((string) $directory, '/');
            if ($directory !== '' && str_starts_with($relative, $directory . '/')) {
                return true;
            }
        }

        return preg_match('/(?:^|\/)tests?\//', $relative) === 1 || str_ends_with($relative, 'Test.php');
    }

    private function kindMatchesFilter(string $filter, string $heading): bool
    {
        $heading = strtolower(str_replace(' ', '-', $heading));
        $aliases = [
            'entity' => 'entities',
            'enum' => 'enums',
            'value-object' => 'value-objects',
            'service' => 'services',
            'interface' => 'interfaces',
            'entry-point' => 'entry-points',
            'trait' => 'traits',
            'class' => 'classes',
            'function' => 'functions',
        ];

        return ($aliases[$filter] ?? null) === $heading || $filter === $heading;
    }

    private function isSourcePath(string $relative): bool
    {
        $paths = $this->config['sourcePaths'];
        if ($paths === []) {
            return true;
        }
        foreach ($paths as $path) {
            $path = trim((string) $path, '/');
            if ($path === '' || $path === '.') {
                return true;
            }
            if ($relative === $path || str_starts_with($relative, $path . '/')) {
                return true;
            }
        }

        return false;
    }

    private function isExcludedPath(string $relative): bool
    {
        foreach ($this->config['excludes'] as $excluded) {
            $excluded = trim((string) $excluded, '/');
            if ($excluded !== '' && ($relative === $excluded || str_starts_with($relative, $excluded . '/'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function readTomlStringArray(string $section, string $key): array
    {
        if (!preg_match('/^' . preg_quote($key, '/') . '\s*=\s*\[(.*?)\]\s*$/ms', $section, $match)) {
            return [];
        }
        preg_match_all('/"((?:\\\\.|[^"])*)"/', $match[1], $strings);

        return array_map(static fn(string $value): string => stripcslashes($value), $strings[1]);
    }

    /**
     * @return array<string, mixed>
     */
    private function readConfiguration(): array
    {
        $config = [
            'templateDirectories' => ['templates'],
            'testDirectories' => ['tests'],
            'domainAttributes' => ['Domain'],
            'discoverAttributes' => ['Discover'],
            'referencePrefixes' => [],
            'sourcePaths' => [],
            'excludes' => [],
        ];
        $composerFile = $this->root . '/composer.json';
        if (is_file($composerFile)) {
            $composer = json_decode((string) file_get_contents($composerFile), true);
            $prefixes = array_keys(array_merge($composer['autoload']['psr-4'] ?? [], $composer['autoload-dev']['psr-4'] ?? []));
            usort($prefixes, static fn(string $left, string $right): int => strlen($right) <=> strlen($left));
            $this->composerNamespacePrefixes = array_map(static fn(string $prefix): string => trim($prefix, '\\'), $prefixes);
        }
        $magoFile = $this->root . '/mago.toml';
        if (is_file($magoFile)) {
            $mago = (string) file_get_contents($magoFile);
            if (preg_match('/^\[source\]\s*(.*?)(?=^\[|\z)/ms', $mago, $sourceSection) === 1) {
                $config['sourcePaths'] = $this->readTomlStringArray($sourceSection[1], 'paths');
                $config['excludes'] = $this->readTomlStringArray($sourceSection[1], 'excludes');
            }
        }
        $configFile = $this->root . '/kaly-mago-explore.json';
        if (!is_file($configFile)) {
            return $config;
        }
        $decoded = json_decode((string) file_get_contents($configFile), true);
        if (!is_array($decoded)) {
            return $config;
        }
        foreach (array_keys($config) as $key) {
            if (array_key_exists($key, $decoded) && is_array($decoded[$key])) {
                $config[$key] = array_values(array_filter($decoded[$key], 'is_string'));
            }
        }

        return $config;
    }

    private function lineStartOffset(string $source, int $offset): int
    {
        $newline = strrpos(substr($source, 0, $offset), "\n");

        return $newline === false ? 0 : $newline + 1;
    }

    private function declarationStartOffset(string $source, int $prefixStart): int
    {
        $lineStart = $this->lineStartOffset($source, $prefixStart);
        $beforeDeclaration = substr($source, $lineStart, $prefixStart - $lineStart);

        return preg_match('/^[ \t]*$/', $beforeDeclaration) === 1 ? $lineStart : $prefixStart;
    }

    private function relativePath(string $path): string
    {
        $normalizedPath = str_replace('\\', '/', $path);
        $normalizedRoot = rtrim(str_replace('\\', '/', $this->root), '/');
        if (str_starts_with($normalizedPath, $normalizedRoot . '/')) {
            return substr($normalizedPath, strlen($normalizedRoot) + 1);
        }

        return ltrim($normalizedPath, '/');
    }

    private function shortName(string $name): string
    {
        $position = strrpos($name, '\\');

        return $position === false ? $name : substr($name, $position + 1);
    }

    private function error(string $message): array
    {
        return ['status' => 2, 'output' => 'Error: ' . $message . "\n"];
    }
}
