<?php

declare(strict_types=1);

/**
 * Behaviour corpus for the experimental exploration CLI.
 */

$package = dirname(__DIR__);
$fixture = $package . '/tests/fixtures/explore/domain-app';
$conventional = $package . '/tests/fixtures/explore/conventional';
$configured = $package . '/tests/fixtures/explore/configured';
$failures = 0;

/** @return array{status: int, output: string, error: string} */
function explore(array $arguments, string $workspace): array
{
    global $package;

    $command = array_merge([PHP_BINARY, $package . '/bin/kaly-mago', 'explore'], $arguments, ['--path=' . $workspace]);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if ($process === false) {
        throw new RuntimeException('Unable to start the explore command');
    }
    $output = (string) stream_get_contents($pipes[1]);
    $error = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);

    return ['status' => $status, 'output' => $output, 'error' => $error];
}

/** @param array<string, mixed> $options */
function exploreInternal(?string $query, string $workspace, array $options = []): array
{
    $explorer = new Kaly\Mago\Explore\ProjectExplorer($workspace);

    return $explorer->explore($query, $options);
}

function checkExplore(string $name, bool $condition, string $detail = ''): void
{
    global $failures;

    if ($condition) {
        echo "PASSED  {$name}\n";

        return;
    }
    ++$failures;
    echo "FAILED  {$name}\n{$detail}\n";
}

/** @param list<string> $needles */
function containsAll(string $output, array $needles): bool
{
    foreach ($needles as $needle) {
        if (!str_contains($output, $needle)) {
            return false;
        }
    }

    return true;
}

function appearsBefore(string $output, string $first, string $second): bool
{
    $firstPosition = strpos($output, $first);
    $secondPosition = strpos($output, $second);

    return $firstPosition !== false && $secondPosition !== false && $firstPosition < $secondPosition;
}

require_once $package . '/vendor/autoload.php';

$bookingViewDeclaration = (new Kaly\Mago\Explore\PhpSourceIndexer())->indexFile(
    $fixture . '/src/Booking/BookingView.php',
    'src/Booking/BookingView.php',
)[0] ?? [];
checkExplore(
    'property hook references and templates remain indexed',
    in_array('Fixture\\Booking\\BookingService', $bookingViewDeclaration['references'] ?? [], true)
    && in_array('booking/confirmation.html.twig', $bookingViewDeclaration['templateRefs'] ?? [], true),
    json_encode([
        'references' => $bookingViewDeclaration['references'] ?? [],
        'templateRefs' => $bookingViewDeclaration['templateRefs'] ?? [],
    ]),
);

$overview = explore([], $fixture);
checkExplore(
    'project overview groups domains and artifacts',
    $overview['status'] === 0
    && containsAll($overview['output'], [
        'PROJECT OVERVIEW',
        'Booking',
        'Availability',
        'Notification',
        'Templates',
        'inferred namespace/module groups',
    ]),
    $overview['output'] . $overview['error'],
);

$domain = explore(['booking'], $fixture);
checkExplore(
    'domain exploration exposes categorized vocabulary and artifacts',
    $domain['status'] === 0
    && containsAll($domain['output'], [
        'ENTITIES',
        'Appointment',
        'ENUMS',
        'BookingStatus',
        'Pending | Confirmed | Cancelled',
        'VALUE OBJECTS',
        'TimeWindow',
        'ReminderPlanner',
        '[explicit]',
        'SERVICES',
        'INTERFACES',
        'ENTRY POINTS',
        'TEMPLATES',
        'templates/booking/confirmation.html.twig',
        'TESTS',
        'tests/Booking/BookingConfirmationTest.php',
        'DOCUMENTATION',
        'docs/use-cases/booking-confirmation.md',
    ]),
    $domain['output'],
);

checkExplore(
    'inventory ranking prioritizes explicit and direct matches over related rows',
    appearsBefore($domain['output'], 'ReminderPlanner', 'Fixture\\Booking\\BookingService')
    && appearsBefore($domain['output'], 'Fixture\\Availability\\BookingService', 'AvailabilityService'),
    $domain['output'],
);

$scoped = explore(['booking:confirm'], $fixture);
checkExplore(
    'scoped capability exploration narrows operations and keeps explicit participation distinct',
    $scoped['status'] === 0
    && containsAll($scoped['output'], [
        'BOOKING / CONFIRM',
        'BookingController::confirm',
        'BookingService::confirm',
        'ReminderPlanner::planFor',
        '[explicit]',
        'templates/booking/confirmation.html.twig  literal reference',
    ])
    && !str_contains($scoped['output'], 'templates/booking/start.php'),
    $scoped['output'],
);

checkExplore(
    'scoped ranking keeps explicit operations before lexical matches',
    appearsBefore($scoped['output'], 'ReminderPlanner::planFor', 'BookingController::confirm'),
    $scoped['output'],
);

$testLookup = explore(['tests/Booking/BookingConfirmationTest.php:14'], $fixture);
$scopedWithSource = explore(['booking:confirm', '--source'], $fixture);
checkExplore(
    'scoped output reports factual locations, ranked cross-module tests and navigable test methods',
    containsAll($scoped['output'], [
        'src/Booking/ — 3 matching operations',
        'src/Notification/ — 1 matching operation',
        'tests/Integration/AppointmentFlowTest.php  [BookingService]',
    ])
    && containsAll($scopedWithSource['output'], [
        'test_the_service_confirms_a_hold:11',
        'it_records_booking_confirmation:14',
    ])
    && appearsBefore($scoped['output'], 'tests/Integration/AppointmentFlowTest.php', 'tests/Booking/BookingConfirmationTest.php')
    && appearsBefore($scoped['output'], 'tests/Booking/BookingConfirmationTest.php', 'tests/Confirm/ConfirmWorkflowTest.php')
    && !str_contains($scoped['output'], 'tests/Booking/GenericMethodNameTest.php')
    && !str_contains($scoped['output'], 'docs/misc/operations.md')
    && !str_contains($scoped['output'], 'src/Unrelated/')
    && $testLookup['status'] === 0
    && str_contains($testLookup['output'], '#[Test]')
    && str_contains($testLookup['output'], 'it_records_booking_confirmation'),
    $scoped['output'] . $scopedWithSource['output'] . $testLookup['output'] . $testLookup['error'],
);

$allScoped = explore(['booking:confirm', '--all'], $fixture);
checkExplore(
    'isolated documentation keywords remain lower-confidence all-mode evidence',
    str_contains($allScoped['output'], 'docs/misc/operations.md  [capability keyword]'),
    $allScoped['output'],
);

$structured = $package . '/tests/fixtures/explore/structured-context-app';
$structuredSource = explore(['inventory:reserve', '--source'], $structured);
$structuredLimitedSource = explore(['inventory:reserve', '--source', '--limit=1'], $structured);
$exactTiny = explore(['ZzzTinyInventoryService::reserve'], $structured);
$exactLarge = explore(['AaaLargeInventoryService::reserve'], $structured);
checkExplore(
    'scoped source retrieval preserves complete methods within a shared budget',
    $structuredSource['status'] === 0
    && str_contains($structuredSource['output'], 'AaaLargeInventoryService::reserve omitted — exceeds the shared 6000-byte source budget')
    && str_contains($structuredSource['output'], $exactTiny['output'])
    && !str_contains($structuredSource['output'], 'inventory-reserve-decision-149')
    && $exactLarge['status'] === 0
    && str_contains($exactLarge['output'], 'inventory-reserve-decision-149')
    && $structuredLimitedSource['status'] === 0
    && str_contains($structuredLimitedSource['output'], 'src/Inventory/ — 2 matching operations')
    && !str_contains($structuredLimitedSource['output'], 'ZzzTinyInventoryService::reserve' . "\nsrc/"),
    json_encode([
        'source' => $structuredSource['output'],
        'limited' => $structuredLimitedSource['output'],
        'exact' => $exactTiny['output'],
    ]),
);

$historical = $package . '/tests/fixtures/explore/historical-references-app';
$historicalDeclaration = (new Kaly\Mago\Explore\PhpSourceIndexer(['MY', 'ADR']))->indexFile(
    $historical . '/src/Historical/HistoricalService.php',
    'src/Historical/HistoricalService.php',
)[0] ?? [];
$historicalMethods = array_column($historicalDeclaration['methods'] ?? [], null, 'name');
$unprefixedDeclaration = (new Kaly\Mago\Explore\PhpSourceIndexer())->indexFile(
    $historical . '/src/Historical/HistoricalService.php',
    'src/Historical/HistoricalService.php',
)[0] ?? [];
checkExplore(
    'historical references are scoped, deduplicated and limited to configured comment prefixes',
    ($historicalDeclaration['links'] ?? []) === ['MY-100', 'ADR-7']
    && ($historicalMethods['confirm']['links'] ?? []) === [
        'MY-199',
        'MY-200',
        'MY-201',
        'MY-601',
        'MY-602',
        'MY-603',
        'MY-604',
        'MY-605',
        'MY-606',
    ]
    && ($historicalMethods['cancel']['links'] ?? []) === ['MY-999']
    && ($unprefixedDeclaration['links'] ?? []) === []
    && ($unprefixedDeclaration['methods'][0]['links'] ?? null) === [],
    json_encode([
        'declaration' => $historicalDeclaration['links'] ?? [],
        'confirm' => $historicalMethods['confirm']['links'] ?? [],
        'cancel' => $historicalMethods['cancel']['links'] ?? [],
    ]),
);

$historicalConcept = explore(['historical'], $historical);
$historicalScoped = explore(['historical:confirm'], $historical);
$historicalSource = explore(['historical:confirm', '--source'], $historical);
$historicalClass = explore(['HistoricalService'], $historical);
$historicalOverride = explore(['historical:confirm', '--links=ADR'], $historical);
checkExplore(
    'configured references appear compactly in concept, scoped, source and class inspection output',
    containsAll($historicalConcept['output'], ['HistoricalService', 'links: MY-100, ADR-7'])
    && containsAll($historicalScoped['output'], [
        'links: MY-199, MY-200, MY-201, MY-601, MY-602 (+4 omitted)',
        'HistoricalService links: MY-100, ADR-7',
    ])
    && substr_count($historicalScoped['output'], 'HistoricalService links:') === 1
    && containsAll($historicalSource['output'], [
        'HistoricalServiceTest links: MY-500',
        'test_confirmation_history_is_visible:12 [links: MY-501]',
    ])
    && containsAll($historicalClass['output'], [
        'Historical references: MY-100, ADR-7',
        'L19–25 [links: MY-199, MY-200, MY-201, MY-601, MY-602 (+4 omitted)]',
        'L27–30 [links: MY-999]',
    ])
    && str_contains($historicalOverride['output'], 'HistoricalService links: ADR-7')
    && !str_contains($historicalOverride['output'], 'MY-100')
    && !str_contains($historicalOverride['output'], 'MY-200')
    && !str_contains($domain['output'], 'links:')
    && !str_contains($scoped['output'], 'links:'),
    json_encode([
        'concept' => $historicalConcept['output'],
        'scoped' => $historicalScoped['output'],
        'source' => $historicalSource['output'],
        'class' => $historicalClass['output'],
        'override' => $historicalOverride['output'],
    ]),
);

$invalidLinks = explore(['historical:confirm', '--links=my'], $historical);
checkExplore(
    'explicit reference prefixes are validated',
    $invalidLinks['status'] === 2 && str_contains($invalidLinks['error'], 'Expected --links=MY,ADR'),
    $invalidLinks['error'],
);

$invokableScoped = explore(['booking:cancel'], $fixture);
checkExplore(
    'scoped queries list matching public invokable controllers',
    $invokableScoped['status'] === 0
    && containsAll($invokableScoped['output'], [
        'BookingService::cancel',
        'CancelBookingController::__invoke',
    ])
    && !str_contains($invokableScoped['output'], '__construct')
    && !str_contains($invokableScoped['output'], '__toString'),
    $invokableScoped['output'],
);

$handlerScoped = explore(['notification:reminder'], $fixture);
checkExplore(
    'scoped queries list matching public invokable message handlers',
    $handlerScoped['status'] === 0 && str_contains($handlerScoped['output'], 'SendReminderHandler::__invoke'),
    $handlerScoped['output'],
);

$notificationInventory = explore(['notification'], $fixture);
checkExplore(
    'inventories show invoke as an operation while hiding other magic methods',
    $notificationInventory['status'] === 0
    && preg_match('/^SendReminderHandler\s+__invoke\s+src\/Notification\/SendReminderHandler\.php/m', $notificationInventory['output'])
        === 1
    && preg_match('/^CancelBookingController\s+__invoke\s+src\/Booking\/CancelBookingController\.php/m', $domain['output']) === 1
    && !str_contains($notificationInventory['output'], '__construct')
    && !str_contains($domain['output'], '__toString'),
    $domain['output'] . $notificationInventory['output'],
);

$limitedOperations = explore(['booking:confirm', '--limit=1'], $fixture);
checkExplore(
    'scoped operation output explicitly reports omitted results',
    $limitedOperations['status'] === 0 && str_contains($limitedOperations['output'], '1 shown / 4 found'),
    $limitedOperations['output'],
);

$enums = explore(['booking', '--kind=enum'], $fixture);
checkExplore(
    'enum filtering is compact and keeps cases visible',
    $enums['status'] === 0
    && containsAll($enums['output'], [
        'ENUMS',
        'BookingChannel',
        'Online | Staff | Import',
    ])
    && !str_contains($enums['output'], 'SERVICES')
    && !str_contains($enums['output'], 'TEMPLATES'),
    $enums['output'],
);

$keywordEnum = explore(['KeywordStatus'], $fixture);
checkExplore(
    'keyword-named enum cases remain visible',
    $keywordEnum['status'] === 0 && str_contains($keywordEnum['output'], 'Cases: Ready | Empty | Protected | Include | Done'),
    $keywordEnum['output'],
);

$limited = explore(['booking', '--kind=enum', '--limit=1'], $fixture);
checkExplore(
    'limited output explicitly reports omitted results',
    $limited['status'] === 0 && str_contains($limited['output'], '1 shown / 3 found'),
    $limited['output'],
);

$symbol = explore(['Fixture\\Booking\\BookingService'], $fixture);
checkExplore(
    'qualified symbol exploration exposes signatures, ranges, dependencies and relationships',
    $symbol['status'] === 0
    && containsAll($symbol['output'], [
        'Fixture\\Booking\\BookingService',
        'src/Booking/BookingService.php:',
        'final class BookingService',
        'confirm(BookingHold $hold, BookingChannel $channel = BookingChannel::Online): Appointment|BookingRefusal',
        'validateRequest(...)',
        'Dependencies:',
        'ReminderPlanner',
        'Related declarations:',
    ]),
    $symbol['output'],
);

$valueObject = explore(['BookingRequest'], $fixture);
checkExplore(
    'value-object exploration exposes low-token property vocabulary',
    $valueObject['status'] === 0
    && containsAll($valueObject['output'], [
        'Properties:',
        'customerId: string',
        'window: TimeWindow',
        'channel: BookingChannel',
    ]),
    $valueObject['output'],
);

$ambiguous = explore(['BookingService'], $fixture);
checkExplore(
    'ambiguous short class names return actionable candidates',
    $ambiguous['status'] === 2
    && containsAll($ambiguous['output'], [
        'Ambiguous symbol `BookingService`',
        'Fixture\\Availability\\BookingService',
        'Fixture\\Booking\\BookingService',
        'fully qualified PHP name',
    ]),
    $ambiguous['output'],
);

$method = explore(['Fixture\\Booking\\BookingService::confirm'], $fixture);
checkExplore(
    'method exploration retrieves exact multiline implementation source',
    $method['status'] === 0
    && containsAll($method['output'], [
        'Fixture\\Booking\\BookingService::confirm',
        'Confirms a booking hold and schedules its reminder.',
        'public function confirm(',
        'BookingChannel $channel = BookingChannel::Online',
        'return BookingRefusal::SlotUnavailable;',
        '$this->reminders->planFor($appointment);',
    ]),
    $method['output'],
);

$metadataMethod = explore(['ReminderPlanner::planFor'], $fixture);
checkExplore(
    'method retrieval preserves attributes',
    $metadataMethod['status'] === 0 && str_contains($metadataMethod['output'], "#[Discover('booking:confirm', 'booking:import')]"),
    $metadataMethod['output'],
);

$methodCalls = ['status' => 2, 'output' => '', 'error' => 'unsupported platform'];
$scopedCalls = $methodCalls;
$callgraphCounter = sys_get_temp_dir() . '/kaly-mago-fake-callgraph-' . md5($fixture);
$exactCallgraphProcesses = 0;
$scopedCallgraphProcesses = 0;
if (PHP_OS_FAMILY !== 'Windows') {
    putenv('KALY_MAGO_CALLGRAPH=' . $package . '/tests/fixtures/explore/fake-callgraph.php');
    @unlink($callgraphCounter);
    $methodCalls = explore(['Fixture\\Booking\\BookingService::confirm', '--calls'], $fixture);
    $exactCallgraphProcesses = is_file($callgraphCounter) ? (int) file_get_contents($callgraphCounter) : 0;
    @unlink($callgraphCounter);
    $scopedCalls = explore(['booking:confirm', '--calls', '--limit=4'], $fixture);
    $scopedCallgraphProcesses = is_file($callgraphCounter) ? (int) file_get_contents($callgraphCounter) : 0;
    @unlink($callgraphCounter);
}
checkExplore(
    'exact method exploration is enriched through one structured Callgraph process',
    PHP_OS_FAMILY === 'Windows'
    || $methodCalls['status'] === 0
    && $exactCallgraphProcesses === 1
    && containsAll($methodCalls['output'], [
        'CALLGRAPH (experimental)',
        '1 process · 3 files',
        'BookingController::confirm L20',
        'GenericMethodNameTest::test_a_generic_helper_name_is_not_strong_evidence L11?',
        'AvailabilityService::isAvailable L28',
        'BookingRepository::save L33',
        'ReminderPlanner::planFor L34',
        '? marks name-only matches whose receiver type is unresolved.',
    ]),
    $methodCalls['output'] . $methodCalls['error'],
);
checkExplore(
    'scoped exploration reuses the same Callgraph graph for all displayed operations',
    PHP_OS_FAMILY === 'Windows'
    || $scopedCalls['status'] === 0
    && $scopedCallgraphProcesses === 1
    && containsAll($scopedCalls['output'], [
        'CALLGRAPH (experimental)',
        '1 process · 3 files',
        'ReminderPlanner::planFor',
        'BookingService::confirm L34',
        'AvailabilityService::isAvailable L28',
    ]),
    $scopedCalls['output'] . $scopedCalls['error'],
);

putenv('KALY_MAGO_CALLGRAPH=' . $package . '/tests/fixtures/explore/missing-callgraph');
$withoutCallgraph = explore(['Fixture\\Booking\\BookingService::confirm', '--calls'], $fixture);
putenv('KALY_MAGO_CALLGRAPH');
checkExplore(
    'exploration remains available without Callgraph',
    $withoutCallgraph['status'] === 0
    && str_contains($withoutCallgraph['output'], 'Unavailable: Callgraph executable was not found in PATH')
    && str_contains($withoutCallgraph['output'], 'Exploration results above remain valid'),
    $withoutCallgraph['output'] . $withoutCallgraph['error'],
);

$interpolated = explore(['InterpolationProbe::render'], $fixture);
$afterInterpolation = explore(['InterpolationProbe::after'], $fixture);
checkExplore(
    'interpolated strings do not truncate method ranges or hide following methods',
    $interpolated['status'] === 0
    && str_contains($interpolated['output'], '"value {${$variable}} {$name}";')
    && str_contains($interpolated['output'], "\n    }\n")
    && $afterInterpolation['status'] === 0,
    $interpolated['output'] . $afterInterpolation['output'],
);

$referenceMethod = explore(['InterpolationProbe::borrowed'], $fixture);
$keywordMethod = explore(['InterpolationProbe::empty'], $fixture);
$referenceFunction = explore(['Fixture\\Shared\\top_reference'], $fixture);
checkExplore(
    'reference-returning and contextual-keyword declarations remain navigable',
    $referenceMethod['status'] === 0
    && str_contains($referenceMethod['output'], 'function &borrowed()')
    && $keywordMethod['status'] === 0
    && str_contains($keywordMethod['output'], 'function empty()')
    && $referenceFunction['status'] === 0
    && str_contains($referenceFunction['output'], 'function &top_reference('),
    $referenceMethod['output'] . $keywordMethod['output'] . $referenceFunction['output'],
);

$anonymousMethod = explore(['Fixture\\Shared\\hiddenInsideAnonymousClass'], $fixture);
checkExplore(
    'anonymous class methods are not exposed as top-level functions',
    $anonymousMethod['status'] === 1,
    $anonymousMethod['output'],
);

$compactWorkspace = sys_get_temp_dir() . '/kaly-mago-explore-compact-' . bin2hex(random_bytes(8));
if (!mkdir($compactWorkspace . '/src', 0700, true)) {
    throw new RuntimeException('Unable to create the compact exploration fixture');
}
file_put_contents(
    $compactWorkspace . '/src/CompactProbe.php',
    "<?php\nnamespace CompactFixture;\nfinal class CompactProbe\n{\n    public function before(): string { return 'before'; } public function compact(): string { return 'compact'; }\n}\n",
);
$compactMethod = explore(['CompactProbe::compact'], $compactWorkspace);
checkExplore(
    'exact retrieval excludes neighboring declarations on the same line',
    $compactMethod['status'] === 0
    && str_contains($compactMethod['output'], 'public function compact(): string')
    && !str_contains($compactMethod['output'], 'function before'),
    $compactMethod['output'],
);

file_put_contents(
    $compactWorkspace . "/src/Control\x1BProbe.php",
    "<?php\nnamespace CompactFixture;\nfinal class ControlProbe\n{\n    public function render(): string\n    {\n        return 'unsafe"
    . "\x1B"
    . "\xc2\x85"
    . "value';\n    }\n}\n",
);
$controlMethod = explore(['ControlProbe::render'], $compactWorkspace);
checkExplore(
    'terminal control characters are visibly escaped throughout output',
    $controlMethod['status'] === 0
    && str_contains($controlMethod['output'], 'src/Control\\x1BProbe.php')
    && str_contains($controlMethod['output'], "return 'unsafe\\x1B\\u0085value';")
    && !str_contains($controlMethod['output'], "\x1B")
    && !str_contains($controlMethod['output'], "\xc2\x85"),
    $controlMethod['output'],
);

$controlDiagnostic = explore(["--invalid\x1Boption"], $fixture);
checkExplore(
    'terminal control characters are visibly escaped in diagnostics',
    $controlDiagnostic['status'] === 2
    && str_contains($controlDiagnostic['error'], '--invalid\\x1Boption')
    && !str_contains($controlDiagnostic['error'], "\x1B"),
    $controlDiagnostic['error'],
);

$rankingWorkspace = sys_get_temp_dir() . '/kaly-mago-explore-ranking-' . bin2hex(random_bytes(8));
if (!mkdir($rankingWorkspace . '/src/Ranking', 0700, true)) {
    throw new RuntimeException('Unable to create the ranking exploration fixture');
}
for ($index = 0; $index < 8; ++$index) {
    file_put_contents(
        $rankingWorkspace . '/src/Ranking/Alpha' . $index . 'Service.php',
        "<?php\nnamespace RankingFixture;\nfinal class Alpha{$index}Service\n{\n    public function confirmNoise{$index}(): bool\n    {\n        return true;\n    }\n}\n",
    );
}
file_put_contents(
    $rankingWorkspace . '/src/Ranking/ZedService.php',
    "<?php\nnamespace RankingFixture;\nfinal class ZedService\n{\n    public function confirm(): bool\n    {\n        return true;\n    }\n}\n",
);
$rankedOperations = explore(['ranking:confirm'], $rankingWorkspace);
checkExplore(
    'the exact operation ranks before alphabetical truncation',
    $rankedOperations['status'] === 0
    && preg_match('/MATCHING OPERATIONS\n([^\n]+)/', $rankedOperations['output'], $operationMatch) === 1
    && str_starts_with($operationMatch[1], 'ZedService::confirm')
    && str_contains($rankedOperations['output'], '8 shown / 9 found'),
    $rankedOperations['output'],
);

$invokeRankingWorkspace = sys_get_temp_dir() . '/kaly-mago-explore-invoke-ranking-' . bin2hex(random_bytes(8));
if (!mkdir($invokeRankingWorkspace . '/src/order', 0700, true)) {
    throw new RuntimeException('Unable to create the invokable ranking exploration fixture');
}
file_put_contents(
    $invokeRankingWorkspace . '/src/order/AlphaCancelController.php',
    "<?php\nnamespace InvokeFixture\\Order;\nfinal class AlphaCancelController\n{\n    public function __Invoke(string \$id): void\n    {\n    }\n}\n",
);
for ($index = 0; $index < 8; ++$index) {
    file_put_contents(
        $invokeRankingWorkspace . '/src/order/ZedNoise' . $index . 'Service.php',
        "<?php\nnamespace InvokeFixture\\Order;\nfinal class ZedNoise{$index}Service\n{\n    public function cancelNoise{$index}(): bool\n    {\n        return true;\n    }\n}\n",
    );
}
$rankedInvokableOperations = explore(['order:cancel'], $invokeRankingWorkspace);
checkExplore(
    'mixed-case invokable operations rank by class name before truncation',
    $rankedInvokableOperations['status'] === 0
    && preg_match('/MATCHING OPERATIONS\n([^\n]+)/', $rankedInvokableOperations['output'], $invokeOperationMatch) === 1
    && str_starts_with($invokeOperationMatch[1], 'AlphaCancelController::__Invoke')
    && str_contains($rankedInvokableOperations['output'], '8 shown / 9 found'),
    $rankedInvokableOperations['output'],
);

$reverseWorkspace = sys_get_temp_dir() . '/kaly-mago-explore-reverse-' . bin2hex(random_bytes(8));
if (!mkdir($reverseWorkspace . '/src/Target', 0700, true) || !mkdir($reverseWorkspace . '/src/Consumers', 0700, true)) {
    throw new RuntimeException('Unable to create the reverse-reference exploration fixture');
}
file_put_contents(
    $reverseWorkspace . '/src/Target/Target.php',
    "<?php\nnamespace ReverseFixture\\Target;\nuse ReverseFixture\\Shared\\Intermediate;\nfinal class Target\n{\n    public function useIntermediate(Intermediate \$intermediate): bool\n    {\n        return true;\n    }\n}\n",
);
if (!mkdir($reverseWorkspace . '/src/Shared', 0700, true)) {
    throw new RuntimeException('Unable to create the reverse-reference exploration fixture');
}
file_put_contents(
    $reverseWorkspace . '/src/Shared/Intermediate.php',
    "<?php\nnamespace ReverseFixture\\Shared;\nfinal class Intermediate\n{\n}\n",
);
file_put_contents(
    $reverseWorkspace . '/src/Consumers/ChainedConsumer.php',
    "<?php\nnamespace ReverseFixture\\Consumers;\nuse ReverseFixture\\Shared\\Intermediate;\nfinal class ChainedConsumer\n{\n    public function consume(Intermediate \$intermediate): bool\n    {\n        return true;\n    }\n}\n",
);
file_put_contents(
    $reverseWorkspace . '/src/Consumers/DirectConsumer.php',
    "<?php\nnamespace ReverseFixture\\Consumers;\nuse ReverseFixture\\Target\\Target;\nfinal class DirectConsumer\n{\n    public function consume(Target \$target): bool\n    {\n        return true;\n    }\n}\n",
);
$reverseReferences = explore(['target'], $reverseWorkspace);
checkExplore(
    'reverse references do not recursively expand through related rows',
    $reverseReferences['status'] === 0
    && str_contains($reverseReferences['output'], 'DirectConsumer')
    && !str_contains($reverseReferences['output'], 'ChainedConsumer'),
    $reverseReferences['output'],
);

$groupWorkspace = sys_get_temp_dir() . '/kaly-mago-explore-groups-' . bin2hex(random_bytes(8));
$groupTypes = ['zed' => 2, 'alpha' => 1, 'bravo' => 1, 'charlie' => 1, 'delta' => 1, 'echo' => 1];
$uses = [];
$parameters = [];
foreach ($groupTypes as $group => $typeCount) {
    if (!mkdir($groupWorkspace . '/src/' . $group, 0700, true)) {
        throw new RuntimeException('Unable to create the related-group exploration fixture');
    }
    for ($index = 1; $index <= $typeCount; ++$index) {
        $type = ucfirst($group) . 'Type' . $index;
        $uses[] = 'use GroupFixture\\' . ucfirst($group) . '\\' . $type . ';';
        $parameters[] = $type . ' $value' . count($parameters);
        file_put_contents(
            $groupWorkspace . '/src/' . $group . '/' . $type . '.php',
            "<?php\nnamespace GroupFixture\\" . ucfirst($group) . ";\nfinal class {$type}\n{\n}\n",
        );
    }
}
if (!mkdir($groupWorkspace . '/src/target', 0700, true)) {
    throw new RuntimeException('Unable to create the related-group exploration fixture');
}
file_put_contents(
    $groupWorkspace . '/src/target/GroupTarget.php',
    "<?php\nnamespace GroupFixture\\Target;\n"
    . implode("\n", $uses)
    . "\nfinal class GroupTarget\n{\n    public function useTypes("
    . implode(', ', $parameters)
    . "): bool\n    {\n        return true;\n    }\n}\n",
);
$relatedGroups = explore(['target'], $groupWorkspace);
checkExplore(
    'related groups are ranked by direct links and explicitly bounded',
    $relatedGroups['status'] === 0
    && str_contains($relatedGroups['output'], 'Related groups: Zed, Alpha, Bravo, Charlie, Delta; 1 more omitted'),
    $relatedGroups['output'],
);

$fileLine = explore(['src/Booking/BookingService.php:30'], $fixture);
$docLine = explore(['src/Booking/BookingService.php:24'], $fixture);
checkExplore(
    'file-and-line lookup retrieves the enclosing method',
    $fileLine['status'] === 0
    && str_contains($fileLine['output'], 'BookingService::confirm')
    && $docLine['status'] === 0
    && str_contains($docLine['output'], 'BookingService::confirm'),
    $fileLine['output'] . $docLine['output'],
);

$artifactOnly = explore(['orphan'], $fixture);
checkExplore(
    'artifact-only concept matches are returned',
    $artifactOnly['status'] === 0 && str_contains($artifactOnly['output'], 'templates/orphan/panel.twig'),
    $artifactOnly['output'],
);

$empty = explore(['does-not-exist'], $fixture);
checkExplore(
    'empty results are explicit and use the documented exit code',
    $empty['status'] === 1 && str_contains($empty['output'], 'No declarations or artifacts match'),
    $empty['output'],
);

$invalid = explore(['booking:'], $fixture);
checkExplore(
    'invalid input is actionable and uses the documented exit code',
    $invalid['status'] === 2 && str_contains($invalid['output'], 'Invalid scoped query'),
    $invalid['output'],
);

$invalidKind = explore(['booking', '--kind=aggregate'], $fixture);
checkExplore(
    'invalid kind filters are actionable and use the documented exit code',
    $invalidKind['status'] === 2 && str_contains($invalidKind['output'], 'Unknown kind filter'),
    $invalidKind['output'],
);

$repeat = explore(['booking:confirm'], $fixture);
checkExplore(
    'scoped output is deterministic and deduplicated',
    $repeat['output'] === $scoped['output'] && preg_match_all('/^ReminderPlanner::planFor\\s+src\\//m', $repeat['output']) === 1,
    $repeat['output'],
);

$function = explore(['Fixture\\Shared\\booking_window'], $fixture);
checkExplore(
    'top-level functions remain navigable by qualified name',
    $function['status'] === 0
    && containsAll($function['output'], [
        'function booking_window(',
        'src/Shared/functions.php:',
        'TimeWindow',
    ])
    && !str_contains($function['output'], 'Fixture\\Shared\\strlen'),
    $function['output'],
);

$marker = $fixture . '/executed-marker';
if (is_file($marker)) {
    unlink($marker);
}
explore(['booking'], $fixture);
checkExplore('exploration reads source without executing project files', !is_file($marker), 'The fixture side-effect marker was created');

$configuredDomain = explore(['inventory'], $configured);
$configuredScoped = explore(['inventory:check'], $configured);
$ignoredSymbol = explore(['IgnoredService'], $configured);
$excludedSymbol = explore(['ExcludedService'], $configured);
checkExplore(
    'optional configuration customizes metadata, artifacts, source roots and excludes',
    $configuredDomain['status'] === 0
    && str_contains($configuredDomain['output'], 'TrackedService')
    && str_contains($configuredDomain['output'], 'views/inventory/check.twig')
    && $configuredScoped['status'] === 0
    && str_contains($configuredScoped['output'], '[explicit]')
    && $ignoredSymbol['status'] === 1
    && $excludedSymbol['status'] === 1,
    $configuredDomain['output'] . $configuredScoped['output'] . $ignoredSymbol['output'] . $excludedSymbol['output'],
);

$conventionalOverview = explore([], $conventional);
$conventionalSymbol = explore(['HomeController'], $conventional);
checkExplore(
    'projects without domain organization remain explorable',
    $conventionalOverview['status'] === 0
    && str_contains($conventionalOverview['output'], 'PROJECT OVERVIEW')
    && $conventionalSymbol['status'] === 0
    && str_contains($conventionalSymbol['output'], 'Conventional\\Controllers\\HomeController'),
    $conventionalOverview['output'] . $conventionalSymbol['output'],
);

$fullBooking = exploreInternal('booking', $fixture, ['discovery' => 'full']);
$conventionBooking = exploreInternal('booking', $fixture, ['discovery' => 'convention']);
$fullScoped = exploreInternal('booking:confirm', $fixture, ['discovery' => 'full']);
$conventionScoped = exploreInternal('booking:confirm', $fixture, ['discovery' => 'convention']);
$fullScopedSource = exploreInternal('booking:confirm', $fixture, ['discovery' => 'full', 'source' => true]);
$conventionScopedSource = exploreInternal('booking:confirm', $fixture, ['discovery' => 'convention', 'source' => true]);
$fullConventional = exploreInternal('controllers', $conventional, ['discovery' => 'full']);
$conventionConventional = exploreInternal('controllers', $conventional, ['discovery' => 'convention']);
checkExplore(
    'convention-aware selection preserves existing domain, scoped and technical-directory output',
    $conventionBooking['status'] === 0
    && $conventionScoped['status'] === 0
    && $conventionConventional['status'] === 0
    && $conventionBooking['output'] === $fullBooking['output']
    && $conventionScoped['output'] === $fullScoped['output']
    && $conventionScopedSource['output'] === $fullScopedSource['output']
    && $conventionConventional['output'] === $fullConventional['output'],
    json_encode([
        'booking' => [$fullBooking['status'], $conventionBooking['status']],
        'scoped' => [$fullScoped['status'], $conventionScoped['status']],
        'conventional' => [$fullConventional['status'], $conventionConventional['status']],
    ]),
);

$domainAttributes = $package . '/tests/fixtures/explore/domain-attr-app';
$fullDomainAttributes = exploreInternal('booking', $domainAttributes, ['discovery' => 'full']);
$conventionDomainAttributes = exploreInternal('booking', $domainAttributes, ['discovery' => 'convention']);
checkExplore(
    'selective scans preserve explicit domain ownership in related groups',
    $conventionDomainAttributes['status'] === 0
    && $conventionDomainAttributes['output'] === $fullDomainAttributes['output']
    && str_contains($conventionDomainAttributes['output'], 'Related groups: Ledger, Shared'),
    $conventionDomainAttributes['output'] . $fullDomainAttributes['output'],
);

$locality = $package . '/tests/fixtures/explore/locality-app';
$localityDomain = explore(['reservation'], $locality);
$localityLexical = exploreInternal('reservation', $locality, ['discovery' => 'lexical']);
$localityScoped = explore(['reservation:reserve'], $locality);
checkExplore(
    'architectural locality preserves cross-module matches without inferring nearby relevance',
    $localityDomain['status'] === 0
    && containsAll($localityDomain['output'], [
        'ReservationStore',
        'ReservationInvoice',
        'PdoReservationStore',
        'LOCATION',
        'src/Booking/Operations/ — 4 PHP files',
        'src/Booking/Operations/README.md',
    ])
    && !str_contains($localityDomain['output'], 'AllocationAudit')
    && !str_contains($localityDomain['output'], '[nearby]')
    && !str_contains($localityLexical['output'], 'AllocationAudit')
    && $localityScoped['status'] === 0
    && containsAll($localityScoped['output'], [
        'ReservationShipmentHandler::reserve',
        'ReservationReminderHandler::reserve',
        'src/Booking/Operations/README.md',
    ]),
    $localityDomain['output'] . $localityLexical['output'] . $localityScoped['output'],
);

$compoundCompact = explore(['emailverification'], $locality);
$compoundHyphenated = explore(['email-verification'], $locality);
$compoundSpaced = explore(['email verification'], $locality);
$compoundSymbol = explore(['EmailVerification'], $locality);
checkExplore(
    'compound concept forms normalize strongly without changing exact symbol lookup',
    $compoundCompact['status'] === 0
    && $compoundHyphenated['status'] === 0
    && $compoundSpaced['status'] === 0
    && str_contains($compoundCompact['output'], 'EmailVerification')
    && str_contains($compoundCompact['output'], 'VerificationToken')
    && str_contains($compoundHyphenated['output'], 'EmailVerification')
    && str_contains($compoundHyphenated['output'], 'VerificationToken')
    && str_contains($compoundSpaced['output'], 'EmailVerification')
    && str_contains($compoundSpaced['output'], 'VerificationToken')
    && $compoundSymbol['status'] === 0
    && str_contains($compoundSymbol['output'], 'Locality\Identity\EmailVerification'),
    $compoundCompact['output'] . $compoundHyphenated['output'] . $compoundSpaced['output'] . $compoundSymbol['output'],
);

$technicalLocality = $package . '/tests/fixtures/explore/technical-locality-app';
$robots = explore(['robots'], $technicalLocality);
$crawler = explore(['crawler'], $technicalLocality);
$crawlerExplorer = new Kaly\Mago\Explore\ProjectExplorer($technicalLocality);
$crawlerExplorer->explore('crawler');
$crawlerStats = $crawlerExplorer->scanStats();
checkExplore(
    'technical-directory neighbors remain inspectable candidates but are not relevance evidence',
    $robots['status'] === 0
    && containsAll($robots['output'], [
        'RobotsTxtController',
        'RobotsCache',
        'LOCATION',
        'src/Technical/Public/ — 4 PHP files',
    ])
    && !str_contains($robots['output'], 'HealthCheckController')
    && !str_contains($robots['output'], '[nearby]')
    && $crawler['status'] === 1
    && str_contains($crawler['output'], 'No declarations or artifacts match')
    && $crawlerStats['tokenized'] === 1,
    $robots['output'] . $crawler['output'] . json_encode($crawlerStats),
);

$lexicalExplorer = new Kaly\Mago\Explore\ProjectExplorer($locality);
$lexicalExplorer->explore('reservation', ['discovery' => 'lexical']);
$conventionExplorer = new Kaly\Mago\Explore\ProjectExplorer($locality);
$conventionExplorer->explore('reservation', ['discovery' => 'convention']);
$lexicalStats = $lexicalExplorer->scanStats();
$conventionStats = $conventionExplorer->scanStats();
checkExplore(
    'concept-directory evidence expands candidates without indexing the whole project',
    $conventionStats['tokenized'] === ($lexicalStats['tokenized'] + 1) && $conventionStats['tokenized'] < $conventionStats['eligible'],
    json_encode(['lexical' => $lexicalStats, 'convention' => $conventionStats]),
);

$publicStrategy = explore(['booking', '--discovery=full'], $fixture);
checkExplore(
    'discovery strategy selection remains internal rather than a public CLI concern',
    $publicStrategy['status'] === 2 && str_contains($publicStrategy['error'], 'Unknown option `--discovery=full`'),
    $publicStrategy['output'] . $publicStrategy['error'],
);

$overviewExplorer = new Kaly\Mago\Explore\ProjectExplorer($fixture);
$overviewExplorer->explore(null, ['discovery' => 'lexical']);
$overviewStats = $overviewExplorer->scanStats();
checkExplore(
    'unfiltered project overview remains exhaustive for every discovery strategy',
    $overviewStats['eligible'] > 0
    && $overviewStats['candidates'] === $overviewStats['eligible']
    && $overviewStats['tokenized'] === $overviewStats['eligible'],
    json_encode($overviewStats),
);

if ($failures > 0) {
    throw new RuntimeException($failures . ' explore corpus assertion(s) failed');
}

echo "Explore corpus passed\n";
