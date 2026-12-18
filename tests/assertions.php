<?php

declare(strict_types=1);

/**
 * Framework-specific regression corpora for the redundant assertion analyzer plugins.
 *
 * Each corpus runs in a throwaway consumer-like workspace. PHPUnit and kaly-tests are
 * represented by local API fixtures: the package never installs either testing framework.
 */

$package = dirname(__DIR__);
$mago = $package . '/vendor/bin/mago';
$failures = 0;

/**
 * @param array<string, string> $files
 * @param list<string> $analyzerPlugins PHP expressions instantiated by the worker
 * @return list<string>
 */
function analyzeAssertions(array $files, array $analyzerPlugins, string $codePrefix): array
{
    $workspace = sys_get_temp_dir() . '/kaly-mago-assertions-' . bin2hex(random_bytes(6));
    mkdir($workspace, 0700, true);

    try {
        foreach ($files as $path => $source) {
            $target = $workspace . '/' . $path;
            $directory = dirname($target);
            if (!is_dir($directory)) {
                mkdir($directory, 0700, true);
            }
            file_put_contents($target, $source);
        }

        return runAssertionWorkspaceAnalysis($workspace, $analyzerPlugins, $codePrefix);
    } finally {
        removeAssertionWorkspace($workspace);
    }
}

/**
 * @param list<string> $analyzerPlugins PHP expressions instantiated by the worker
 * @return list<string>
 */
function runAssertionWorkspaceAnalysis(string $workspace, array $analyzerPlugins, string $codePrefix): array
{
    global $package, $mago;

    if (!is_dir($workspace . '/.mago')) {
        mkdir($workspace . '/.mago');
    }
    $plugins = implode(',', $analyzerPlugins);
    $worker =
        "<?php\nrequire "
        . var_export($package . '/vendor/autoload.php', true)
        . ";\n"
        . "(new Mago\\Sdk\\Worker(new Mago\\Sdk\\Extension(\n"
        . "    identifier: 'assertion-fixture',\n"
        . "    name: 'Assertion fixture',\n"
        . "    version: '1',\n"
        . "    analyzerPlugins: [{$plugins}],\n"
        . ")))->run();\n";
    writeAssertionFileIfChanged($workspace . '/.mago/worker.php', $worker);
    writeAssertionFileIfChanged(
        $workspace . '/mago.toml',
        "[source]\npaths = [\".\"]\nexcludes = [\".mago\", \"vendor\"]\n"
        . "[extension-hosts.assertions]\ncommand = [\"php\", \".mago/worker.php\"]\n",
    );

    $process = proc_open(
        [PHP_BINARY, $mago, '--workspace', $workspace, 'analyze', '--reporting-format', 'json'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    if ($process === false) {
        throw new RuntimeException('Unable to start Mago');
    }

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);

    foreach (['ERROR', 'Fatal error', 'worker failed', 'disconnected', 'Parse error'] as $marker) {
        if (str_contains($stderr, $marker)) {
            throw new RuntimeException("Mago reported an engine or extension error:\n{$stderr}");
        }
    }
    if ($status !== 0 && $status !== 1) {
        throw new RuntimeException("Mago exited with status {$status}:\n{$stdout}\n{$stderr}");
    }

    $report = json_decode((string) $stdout, true);
    if (!is_array($report) || !is_array($report['issues'] ?? null)) {
        throw new RuntimeException("Mago did not return a report (exit {$status}):\n{$stdout}\n{$stderr}");
    }

    $issues = [];
    foreach ($report['issues'] as $issue) {
        $code = $issue['code'] ?? null;
        if (!is_string($code) || !str_starts_with($code, $codePrefix)) {
            continue;
        }
        $annotation = $issue['annotations'][0] ?? null;
        if (!is_array($annotation)) {
            throw new RuntimeException("A {$code} issue has no location");
        }
        $span = $annotation['span'] ?? [];
        $file = $span['file_id']['name'] ?? null;
        $line = $span['start']['line'] ?? null;
        $message = $issue['message'] ?? null;
        $level = $issue['level'] ?? null;
        if (!is_string($file) || !is_int($line) || !is_string($message) || !is_string($level)) {
            throw new RuntimeException("A {$code} issue has an incomplete location or severity");
        }
        $issues[] = $file . ':' . $line . ' ' . $level . ' ' . $code . ': ' . $message;
    }
    sort($issues, SORT_NATURAL);

    return $issues;
}

function writeAssertionFileIfChanged(string $path, string $contents): void
{
    if (!is_file($path) || file_get_contents($path) !== $contents) {
        file_put_contents($path, $contents);
    }
}

function removeAssertionWorkspace(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $entry) {
        $pathname = $entry->getPathname();
        $entry->isDir() && !$entry->isLink() ? rmdir($pathname) : unlink($pathname);
    }
    rmdir($path);
}

/** @param list<string> $expected @param list<string> $actual */
function checkAssertions(string $name, array $expected, array $actual): void
{
    global $failures;

    if ($expected === $actual) {
        echo "PASSED  {$name}\n";

        return;
    }

    $failures++;
    echo "FAILED  {$name}\n";
    echo "Expected:\n  " . implode("\n  ", $expected) . "\n";
    echo "Actual:\n  " . implode("\n  ", $actual) . "\n";
}

$phpUnitPlugin = 'new Kaly\\Mago\\Assertion\\PhpUnitRedundantAssertionPlugin()';
$phpUnitTrustedPlugin = 'new Kaly\\Mago\\Assertion\\PhpUnitRedundantAssertionPlugin(trustedValuesOnly: true)';
$kalyTestsPlugin = 'new Kaly\\Mago\\Assertion\\KalyTestsRedundantAssertionPlugin()';
$kalyTestsTrustedPlugin = 'new Kaly\\Mago\\Assertion\\KalyTestsRedundantAssertionPlugin(trustedValuesOnly: true)';

$phpUnitFiles = [
    'phpunit-stubs.php' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PHPUnit\Framework;

        abstract class Assert
        {
            final public static function assertIsString(mixed $actual, string $message = ''): void {}
            final public static function assertIsInt(mixed $actual, string $message = ''): void {}
            final public static function assertIsFloat(mixed $actual, string $message = ''): void {}
            final public static function assertIsBool(mixed $actual, string $message = ''): void {}
            final public static function assertIsArray(mixed $actual, string $message = ''): void {}
            final public static function assertIsObject(mixed $actual, string $message = ''): void {}
            final public static function assertIsCallable(mixed $actual, string $message = ''): void {}
            final public static function assertIsIterable(mixed $actual, string $message = ''): void {}
            final public static function assertIsResource(mixed $actual, string $message = ''): void {}
            final public static function assertNull(mixed $actual, string $message = ''): void {}
            final public static function assertNotNull(mixed $actual, string $message = ''): void {}
            final public static function assertTrue(mixed $condition, string $message = ''): void {}
            final public static function assertFalse(mixed $condition, string $message = ''): void {}
            final public static function assertInstanceOf(string $expected, mixed $actual, string $message = ''): void {}
            final public static function assertNotInstanceOf(string $expected, mixed $actual, string $message = ''): void {}
        }

        abstract class TestCase extends Assert {}
        PHP,
    'phpunit-cases.php' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Fixture\PhpUnit;

        use PHPUnit\Framework\Assert;
        use PHPUnit\Framework\Assert as PHPUnitAssert;
        use PHPUnit\Framework\TestCase;

        final class ExternalContract
        {
            /** @return string */
            public function value()
            {
                return 'external';
            }
        }

        final class PrivateCallbackOwner
        {
            private function hidden(): void {}

            /** @return callable */
            public function callback(): callable
            {
                return [$this, 'hidden'];
            }
        }

        abstract class ProjectTestCase extends TestCase {}

        final class PhpUnitAssertionsTest extends ProjectTestCase
        {
            /** @param resource $resource */
            public function redundant(
                string $string,
                int $int,
                float $float,
                bool $bool,
                array $array,
                object $object,
                \Closure $closure,
                iterable $iterable,
                \DateTimeImmutable $date,
                \ArrayObject $arrayObject,
                \Traversable&\Countable $collection,
                $resource,
            ): void {
                self::assertIsString($string);
                static::assertisint($int);
                $this->assertIsFloat($float);
                Assert::assertIsBool($bool);
                PHPUnitAssert::assertIsArray($array);
                \PHPUnit\Framework\Assert::assertIsObject($object);
                self::assertIsCallable($closure);
                self::assertIsIterable($iterable);
                self::assertIsResource($resource);
                self::assertNull(null);
                self::assertNotNull($string);
                self::assertInstanceOf(\DateTimeImmutable::class, $date);
                self::assertNotInstanceOf(\DateTimeImmutable::class, $arrayObject);
                self::assertIsIterable($collection);
                self::assertIsObject($collection);
            }

            public function meaningful(
                mixed $mixed,
                ?string $nullable,
                string|int $union,
                object $object,
                \DateTimeInterface $dateInterface,
                callable $callable,
            ): void {
                self::assertIsString($mixed);
                self::assertIsString($nullable);
                self::assertIsString($union);
                self::assertNull($nullable);
                self::assertNotNull($nullable);
                self::assertInstanceOf(\DateTimeImmutable::class, $object);
                self::assertInstanceOf(\DateTimeImmutable::class, $dateInterface);
                self::assertNotInstanceOf(\DateTimeInterface::class, $dateInterface);
                self::assertIsCallable($callable);
                self::assertIsCallable((new PrivateCallbackOwner())->callback());
            }

            public function namedArguments(string $string): void
            {
                self::assertIsString(message: 'named', actual: $string);
                self::assertInstanceOf(actual: new \DateTimeImmutable(), expected: \DateTimeImmutable::class);
            }

            public function externalContract(ExternalContract $contract): void
            {
                /** @mago-expect analysis:kaly/phpunit/redundant-assertion — validates an untrusted runtime boundary. */
                self::assertIsString($contract->value());
            }
        }

        final class UnrelatedAssertions
        {
            public static function assertIsString(mixed $actual): bool
            {
                return is_string($actual);
            }

            public function run(string $string): void
            {
                self::assertIsString($string);
            }
        }
        PHP,
];

$phpUnitBooleanFiles = [
    'phpunit-stubs.php' => $phpUnitFiles['phpunit-stubs.php'],
    'phpunit-boolean-cases.php' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Fixture\PhpUnitBoolean;

        use PHPUnit\Framework\Assert;

        function booleanAssertions(bool $bool): void
        {
            Assert::assertTrue(true);
            Assert::assertFalse(false);
            Assert::assertTRUE(condition: true);
            Assert::assertTrue((true));
            Assert::assertTrue(false);
            Assert::assertFalse(true);
            Assert::assertTrue($bool);
            Assert::assertFalse($bool);
        }
        PHP,
];

checkAssertions(
    'phpunit: boolean assertions cover literal truth values without reporting meaningful failures',
    [
        'phpunit-boolean-cases.php:11 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertTrue()` is redundant because the value is already true.',
        'phpunit-boolean-cases.php:12 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertFalse()` is redundant because the value is already false.',
        'phpunit-boolean-cases.php:13 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertTrue()` is redundant because the value is already true.',
        'phpunit-boolean-cases.php:14 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertTrue()` is redundant because the value is already true.',
    ],
    analyzeAssertions($phpUnitBooleanFiles, [$phpUnitPlugin], 'kaly/phpunit/'),
);

$phpUnitTrustedFiles = [
    'phpunit-stubs.php' => $phpUnitFiles['phpunit-stubs.php'],
    'phpunit-trusted-cases.php' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Fixture\PhpUnitTrusted;

        use PHPUnit\Framework\Assert;

        final class TrustedFixture
        {
            public string $name = 'x';
        }

        function trustedNative(): string
        {
            return 'x';
        }

        /** @return string */
        function trustedDocblock()
        {
            return 'x';
        }

        function trustedCases(string $param, TrustedFixture $fixture): void
        {
            Assert::assertIsString($param);
            $local = 'x';
            Assert::assertIsString($local);
            Assert::assertIsString(trustedNative());
            Assert::assertIsString(trustedDocblock());
            Assert::assertIsString(($param));

            /** @var string $documented */
            $documented = json_decode('"x"', false, 512, JSON_THROW_ON_ERROR);
            Assert::assertIsString($documented);

            /** @var string */
            $unnamedDocumented = json_decode('"x"', false, 512, JSON_THROW_ON_ERROR);
            Assert::assertIsString($unnamedDocumented);

            /** @phpstan-var string $stanDocumented */
            $stanDocumented = json_decode('"x"', false, 512, JSON_THROW_ON_ERROR);
            Assert::assertIsString($stanDocumented);

            /** @psalm-var string */
            $psalmDocumented = json_decode('"x"', false, 512, JSON_THROW_ON_ERROR);
            Assert::assertIsString($psalmDocumented);

            /** @var string same as $other */
            $describedDocumented = json_decode('"x"', false, 512, JSON_THROW_ON_ERROR);
            Assert::assertIsString($describedDocumented);

            /** @var string */
            $commentedDocumented /* runtime payload shape */ = json_decode('"x"', false, 512, JSON_THROW_ON_ERROR);
            Assert::assertIsString($commentedDocumented);

            /** @var string */
            $donnée = json_decode('"x"', false, 512, JSON_THROW_ON_ERROR);
            Assert::assertIsString($donnée);

            $reference = 'x';
            $alias =& $reference;
            Assert::assertIsString($reference);
            Assert::assertIsString($alias);

            $filters = ['x'];
            Assert::assertIsString($filters[0]);
            Assert::assertIsString($fixture->name);
        }
        PHP,
];

checkAssertions(
    'phpunit: trusted-values mode ignores documented variables, references, properties and array elements',
    [
        'phpunit-trusted-cases.php:27 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsString()` is redundant because the value is already a string.',
        'phpunit-trusted-cases.php:29 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsString()` is redundant because the value is already a string.',
        'phpunit-trusted-cases.php:30 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsString()` is redundant because the value is already a string.',
        'phpunit-trusted-cases.php:31 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsString()` is redundant because the value is already a string.',
        'phpunit-trusted-cases.php:32 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsString()` is redundant because the value is already a string.',
    ],
    analyzeAssertions($phpUnitTrustedFiles, [$phpUnitTrustedPlugin], 'kaly/phpunit/'),
);

checkAssertions(
    'phpunit: redundant type assertions use native semantic types',
    [
        'phpunit-cases.php:50 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsString()` is redundant because the value is already a string.',
        'phpunit-cases.php:51 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsInt()` is redundant because the value is already an int.',
        'phpunit-cases.php:52 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsFloat()` is redundant because the value is already a float.',
        'phpunit-cases.php:53 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsBool()` is redundant because the value is already a bool.',
        'phpunit-cases.php:54 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsArray()` is redundant because the value is already an array.',
        'phpunit-cases.php:55 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsObject()` is redundant because the value is already an object.',
        'phpunit-cases.php:56 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsCallable()` is redundant because the value is already callable.',
        'phpunit-cases.php:57 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsIterable()` is redundant because the value is already iterable.',
        'phpunit-cases.php:58 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsResource()` is redundant because the value is already a resource.',
        'phpunit-cases.php:59 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertNull()` is redundant because the value is already null.',
        'phpunit-cases.php:60 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertNotNull()` is redundant because the value cannot be null.',
        'phpunit-cases.php:61 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertInstanceOf()` is redundant because the value is already an instance of `DateTimeImmutable`.',
        'phpunit-cases.php:62 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertNotInstanceOf()` is redundant because the value cannot be an instance of `DateTimeImmutable`.',
        'phpunit-cases.php:63 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsIterable()` is redundant because the value is already iterable.',
        'phpunit-cases.php:64 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsObject()` is redundant because the value is already an object.',
        'phpunit-cases.php:89 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsString()` is redundant because the value is already a string.',
        'phpunit-cases.php:90 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertInstanceOf()` is redundant because the value is already an instance of `DateTimeImmutable`.',
    ],
    analyzeAssertions($phpUnitFiles, [$phpUnitPlugin], 'kaly/phpunit/'),
);

$kalyCases = <<<'PHP'
    <?php

    declare(strict_types=1);

    namespace Fixture\KalyCases;

    use function Kaly\Tests\expect;
    use function Kaly\Tests\expect as expectThat;

    final class ExternalContract
    {
        /** @return string */
        public function value()
        {
            return 'external';
        }
    }

    interface FirstContract {}

    class BaseFixture {}

    class OtherFixture {}

    final class ChildFixture extends BaseFixture {}

    final class KalyExpectationCases
    {
        public function direct(
            string $string,
            int $int,
            bool $bool,
            mixed $mixed,
            ?string $nullable,
            string|int $union,
            object $object,
        ): void {
            expect($string)->TOBESTRING();
            expect($mixed)->toBeString();
            expect($nullable)->toBeString();
            expect($union)->toBeString();
            expect(null)->toBeNull();
            expect($string)->notToBeNull();
            expect(new \DateTimeImmutable())->toBeInstanceOf(\DateTimeImmutable::class);
            expect($object)->toBeInstanceOf(\DateTimeImmutable::class);
            expectThat($int)->toBeInt();
            \Kaly\Tests\EXPECT($bool)->toBeBool();
        }

        public function chains(string $string, mixed $mixed): void
        {
            expect($string)->toContain('x')->toBeString();
            expect($mixed)->TOBESTRING()->toBeString();
            expect($mixed)->notToBeNull()->notToBeNull();
            expect($string)->toBeInt()->toBeString();
            expect($string)->toBeString()->toBeInt();
            expect($mixed)->toBeTrue()->toBeBool();
        }

        public function variables(string $string, mixed $mixed): void
        {
            $expectation = expect($string);
            $expectation->toBeString();

            $narrowed = expect($mixed);
            $narrowed->toBeString();
            $narrowed->toStartWith('ABC');
            $narrowed->toBeString();
        }

        public function externalContract(ExternalContract $contract): void
        {
            /** @mago-expect analysis:kaly/kaly-tests/redundant-assertion — validates an untrusted runtime boundary. */
            expect($contract->value())->toBeString();
        }

        public function remoteBoundary(string $payload): void
        {
            // Validates decoded remote input despite its documented contract.
            expect(fetchRemoteValue($payload))->toBeString();
        }

        public function impossibleInstanceChain(BaseFixture $base): void
        {
            expect($base)->toBeInstanceOf(FirstContract::class)->toBeInstanceOf(OtherFixture::class)->toBeInstanceOf(OtherFixture::class);
            expect($base)->toBeInstanceOf(OtherFixture::class)->toBeString()->toBeString();
            expect($base)->toBeInstanceOf(FirstContract::class)->toBeInstanceOf(ChildFixture::class)->notToBeNull();
        }

        public function narrowingSurvivesNonRefiningLinks(mixed $mixed): void
        {
            expect($mixed)->toBeString()->toStartWith('ABC')->toBeString();
        }
    }

    /** @return string */
    function fetchRemoteValue(string $payload)
    {
        return json_decode($payload, true);
    }
    PHP;

$kalyUnrelatedCases = <<<'PHP'
    <?php

    declare(strict_types=1);

    namespace Fixture\KalyUnrelated;

    final class CustomExpectation
    {
        public function toBeString(): self
        {
            return $this;
        }
    }

    function expect(mixed $actual): CustomExpectation
    {
        return new CustomExpectation();
    }

    expect('x')->toBeString();
    (new CustomExpectation())->toBeString();
    PHP;

$kalyActualStub = <<<'PHP'
    <?php

    declare(strict_types=1);

    namespace Kaly\Tests\Assertion;

    final class Expectation
    {
        public function __construct(private readonly mixed $actual, private readonly string $context = '') {}

        public function toBeString(): self
        {
            return $this;
        }

        public function toBeInt(): self
        {
            return $this;
        }

        public function toBeBool(): self
        {
            return $this;
        }

        public function toBeNull(): self
        {
            return $this;
        }

        public function notToBeNull(): self
        {
            return $this;
        }

        public function toBeInstanceOf(string $class): self
        {
            return $this;
        }

        public function toContain(mixed $needle): self
        {
            return $this;
        }

        public function toStartWith(string $prefix): self
        {
            return $this;
        }
    }

    namespace Kaly\Tests;

    use Kaly\Tests\Assertion\Expectation;

    function expect(mixed $actual, string $context = ''): Expectation
    {
        return new Expectation($actual, $context);
    }
    PHP;

$kalyGenericStub = <<<'PHP'
    <?php

    declare(strict_types=1);

    namespace Kaly\Tests\Assertion;

    /** @template-covariant TActual */
    final class Expectation
    {
        /**
         * @param TActual $actual
         */
        public function __construct(private readonly mixed $actual, private readonly string $context = '') {}

        /**
         * @return $this
         * @phpstan-this-out static<TActual&true>
         */
        public function toBeTrue(): self
        {
            return $this;
        }

        /**
         * @return $this
         * @phpstan-this-out static<TActual&string>
         */
        public function toBeString(): self
        {
            return $this;
        }

        /**
         * @return $this
         * @phpstan-this-out static<TActual&int>
         */
        public function toBeInt(): self
        {
            return $this;
        }

        /**
         * @return $this
         * @phpstan-this-out static<TActual&bool>
         */
        public function toBeBool(): self
        {
            return $this;
        }

        /**
         * @return $this
         * @phpstan-this-out static<TActual&null>
         */
        public function toBeNull(): self
        {
            return $this;
        }

        /** @return $this */
        public function notToBeNull(): self
        {
            return $this;
        }

        /**
         * @template TInstance of object
         * @param class-string<TInstance> $class
         * @return $this
         * @phpstan-this-out static<TInstance&TActual>
         */
        public function toBeInstanceOf(string $class): self
        {
            return $this;
        }

        /** @return $this */
        public function toContain(mixed $needle): self
        {
            return $this;
        }

        /** @return $this */
        public function toStartWith(string $prefix): self
        {
            return $this;
        }
    }

    namespace Kaly\Tests;

    use Kaly\Tests\Assertion\Expectation;

    /**
     * @template TActual
     * @param TActual $actual
     * @return Expectation<TActual>
     */
    function expect(mixed $actual, string $context = ''): Expectation
    {
        return new Expectation($actual, $context);
    }
    PHP;

checkAssertions(
    'kaly-tests: the current non-generic expectation API is analyzed through the public chain',
    [
        'kaly-cases.php:38 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        'kaly-cases.php:42 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeNull()` is redundant because the expected value is already null.',
        'kaly-cases.php:43 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `notToBeNull()` is redundant because the expected value cannot be null.',
        'kaly-cases.php:44 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeInstanceOf()` is redundant because the expected value is already an instance of `DateTimeImmutable`.',
        'kaly-cases.php:46 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeInt()` is redundant because the expected value is already an int.',
        'kaly-cases.php:47 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeBool()` is redundant because the expected value is already a bool.',
        'kaly-cases.php:52 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        'kaly-cases.php:53 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        'kaly-cases.php:54 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `notToBeNull()` is redundant because the expected value cannot be null.',
        'kaly-cases.php:56 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        'kaly-cases.php:80 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        'kaly-cases.php:92 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
    ],
    analyzeAssertions(
        [
            'kaly-stub.php' => $kalyActualStub,
            'kaly-cases.php' => $kalyCases,
            'unrelated-cases.php' => $kalyUnrelatedCases,
        ],
        [$kalyTestsPlugin],
        'kaly/kaly-tests/',
    ),
);

checkAssertions(
    'kaly-tests: generic receiver metadata supports expectation variables',
    [
        'kaly-cases.php:38 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        'kaly-cases.php:42 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeNull()` is redundant because the expected value is already null.',
        'kaly-cases.php:43 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `notToBeNull()` is redundant because the expected value cannot be null.',
        'kaly-cases.php:44 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeInstanceOf()` is redundant because the expected value is already an instance of `DateTimeImmutable`.',
        'kaly-cases.php:46 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeInt()` is redundant because the expected value is already an int.',
        'kaly-cases.php:47 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeBool()` is redundant because the expected value is already a bool.',
        'kaly-cases.php:52 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        'kaly-cases.php:53 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        'kaly-cases.php:54 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `notToBeNull()` is redundant because the expected value cannot be null.',
        'kaly-cases.php:56 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        'kaly-cases.php:57 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeBool()` is redundant because the expected value is already a bool.',
        'kaly-cases.php:63 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        'kaly-cases.php:68 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        'kaly-cases.php:80 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        'kaly-cases.php:92 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
    ],
    analyzeAssertions(
        [
            'kaly-stub.php' => $kalyGenericStub,
            'kaly-cases.php' => $kalyCases,
            'unrelated-cases.php' => $kalyUnrelatedCases,
        ],
        [$kalyTestsPlugin],
        'kaly/kaly-tests/',
    ),
);

$kalyTrustedCases = <<<'PHP'
    <?php

    declare(strict_types=1);

    namespace Fixture\KalyTrusted;

    use function Kaly\Tests\expect;

    final class TrustedFixture
    {
        public string $name = 'x';
    }

    function trustedNative(): string
    {
        return 'x';
    }

    /** @return string */
    function trustedDocblock()
    {
        return 'x';
    }

    function trustedCases(string $param, TrustedFixture $fixture): void
    {
        expect($param)->toBeString();
        $local = 'x';
        expect($local)->toBeString();
        expect(trustedNative())->toBeString();
        expect(trustedDocblock())->toBeString();
        expect(($param))->toBeString();

        /** @var string $documented */
        $documented = json_decode('"x"', false, 512, JSON_THROW_ON_ERROR);
        expect($documented)->toBeString();

        /** @var string */
        $unnamedDocumented = json_decode('"x"', false, 512, JSON_THROW_ON_ERROR);
        expect($unnamedDocumented)->toBeString();

        /** @phpstan-var string $stanDocumented */
        $stanDocumented = json_decode('"x"', false, 512, JSON_THROW_ON_ERROR);
        expect($stanDocumented)->toBeString();

        /** @psalm-var string */
        $psalmDocumented = json_decode('"x"', false, 512, JSON_THROW_ON_ERROR);
        expect($psalmDocumented)->toBeString();

        $reference = 'x';
        $alias =& $reference;
        expect($reference)->toBeString();
        expect($alias)->toBeString();

        $filters = ['x'];
        expect($filters[0])->toBeString();
        expect($fixture->name)->toBeString();
    }
    PHP;

checkAssertions(
    'kaly-tests: trusted-values mode applies the same conservative runtime-boundary perimeter',
    [
        'kaly-trusted-cases.php:27 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        'kaly-trusted-cases.php:29 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        'kaly-trusted-cases.php:30 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        'kaly-trusted-cases.php:31 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        'kaly-trusted-cases.php:32 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
    ],
    analyzeAssertions(
        [
            'kaly-stub.php' => $kalyActualStub,
            'kaly-trusted-cases.php' => $kalyTrustedCases,
        ],
        [$kalyTestsTrustedPlugin],
        'kaly/kaly-tests/',
    ),
);

$kalyGenericTrustedCases = <<<'PHP'
    <?php

    declare(strict_types=1);

    namespace Fixture\KalyGenericTrusted;

    use function Kaly\Tests\expect;

    function trustedGenericCases(string $param): void
    {
        expect($param)->toBeString();
        $expectation = expect($param);
        $expectation->toBeString();
    }
    PHP;

checkAssertions(
    'kaly-tests: trusted-values mode keeps direct chains but skips non-local expectation variables',
    [
        'kaly-generic-trusted-cases.php:11 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
    ],
    analyzeAssertions(
        [
            'kaly-stub.php' => $kalyGenericStub,
            'kaly-generic-trusted-cases.php' => $kalyGenericTrustedCases,
        ],
        [$kalyTestsTrustedPlugin],
        'kaly/kaly-tests/',
    ),
);

checkAssertions(
    'assertions: PHPUnit analysis stays inactive when only the kaly-tests plugin is enabled',
    [],
    analyzeAssertions($phpUnitFiles, [$kalyTestsPlugin], 'kaly/phpunit/'),
);

checkAssertions(
    'assertions: kaly-tests analysis stays inactive when only the PHPUnit plugin is enabled',
    [],
    analyzeAssertions(
        [
            'kaly-stub.php' => $kalyActualStub,
            'kaly-cases.php' => $kalyCases,
        ],
        [$phpUnitPlugin],
        'kaly/kaly-tests/',
    ),
);

$assertionIncrementalWorkspace = sys_get_temp_dir() . '/kaly-mago-assertions-inc-' . bin2hex(random_bytes(6));
mkdir($assertionIncrementalWorkspace, 0700, true);
try {
    $incrementalFiles = ['phpunit-stubs.php' => $phpUnitFiles['phpunit-stubs.php']];
    $incrementalFiles['kaly-stub.php'] = $kalyActualStub;
    $incrementalFiles['provider.php'] = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Fixture\AssertionIncremental;

        final class TypeProvider
        {
            public function value(): mixed
            {
                return 'x';
            }
        }
        PHP;
    $incrementalFiles['cases.php'] = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Fixture\AssertionIncremental;

        use PHPUnit\Framework\Assert;
        use function Kaly\Tests\expect;

        function assertionIncrementalCases(TypeProvider $provider): void
        {
            Assert::assertIsString($provider->value());
            expect($provider->value())->toBeString();
        }
        PHP;

    foreach ($incrementalFiles as $path => $source) {
        file_put_contents($assertionIncrementalWorkspace . '/' . $path, $source);
    }

    checkAssertions(
        'assertions: mixed cross-file contracts stay meaningful before incremental narrowing',
        [],
        runAssertionWorkspaceAnalysis($assertionIncrementalWorkspace, [$phpUnitPlugin, $kalyTestsPlugin], 'kaly/'),
    );

    file_put_contents($assertionIncrementalWorkspace . '/provider.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Fixture\AssertionIncremental;

        final class TypeProvider
        {
            public function value(): string
            {
                return 'x';
            }
        }
        PHP);

    checkAssertions(
        'assertions: cross-file type changes invalidate warm assertion analysis',
        [
            'cases.php:12 Warning kaly/phpunit/redundant-assertion: PHPUnit `assertIsString()` is redundant because the value is already a string.',
            'cases.php:13 Warning kaly/kaly-tests/redundant-assertion: kaly-tests `toBeString()` is redundant because the expected value is already a string.',
        ],
        runAssertionWorkspaceAnalysis($assertionIncrementalWorkspace, [$phpUnitPlugin, $kalyTestsPlugin], 'kaly/'),
    );
} finally {
    removeAssertionWorkspace($assertionIncrementalWorkspace);
}

checkAssertions('assertions: inactive plugins produce no framework diagnostics', [], analyzeAssertions($phpUnitFiles, [], 'kaly/phpunit/'));

if ($failures > 0) {
    exit(1);
}

echo "Assertion analyzer corpora passed\n";
