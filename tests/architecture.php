<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Behaviour corpus for the architectural analyzer.
 *
 * Every case runs the real Mago executable and extension worker in a throwaway
 * workspace. Native diagnostics are not assertions here; the corpus checks the
 * exact architectural diagnostics emitted by the extension.
 */

$package = dirname(__DIR__);
$mago = $package . '/vendor/bin/mago';
$failures = 0;

/**
 * @param array<string, string> $files
 * @return list<string>
 */
function analyzeArchitecture(string $extension, array $files): array
{
    global $package, $mago;

    $workspace = sys_get_temp_dir() . '/kaly-mago-architecture-' . bin2hex(random_bytes(6));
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

        mkdir($workspace . '/.mago');
        file_put_contents(
            $workspace . '/.mago/worker.php',
            "<?php\nrequire "
            . var_export($package . '/vendor/autoload.php', true)
            . ";\n(new Mago\\Sdk\\Worker("
            . $extension
            . "))->run();\n",
        );
        file_put_contents(
            $workspace . '/mago.toml',
            "[source]\npaths = [\"src\", \"tests\"]\n[extension-hosts.kaly]\ncommand = [\"php\", \".mago/worker.php\"]\n",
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
            if (!is_string($code) || !str_starts_with($code, 'kaly/')) {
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
            if (!is_string($file) || !is_int($line) || !is_string($message)) {
                throw new RuntimeException("A {$code} issue has an incomplete location");
            }
            $notes = array_values(array_filter(array_map(static fn(mixed $note): ?string => is_string($note)
                ? $note
                : null, $issue['notes'] ?? [])));
            $issues[] = $file . ':' . $line . ' ' . $code . ': ' . $message . ($notes === [] ? '' : ' [' . implode(' | ', $notes) . ']');
        }
        sort($issues, SORT_NATURAL);

        return $issues;
    } finally {
        removeArchitectureWorkspace($workspace);
    }
}

function removeArchitectureWorkspace(string $path): void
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
function checkArchitecture(string $name, array $expected, array $actual): void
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

function checkBuildTimeOnlyRejection(string $name, callable $factory): void
{
    global $failures;

    try {
        $factory();
    } catch (InvalidArgumentException) {
        echo "PASSED  {$name}\n";

        return;
    }

    $failures++;
    echo "FAILED  {$name}: invalid configuration was accepted\n";
}

$defaultExtension = 'Kaly\\Mago\\KalyExtension::create(analyzerPlugins: [], architecture: true)';

$mutationOwnership = [
    'src/Account.php' => <<<'PHP'
        <?php

        namespace Fixture\Account;

        use Kaly\Mago\Attribute\RestrictedTo;

        final class EmailAddress
        {
        }

        final class Account
        {
            #[RestrictedTo(ChangeAccountEmail::class)]
            public function replaceEmail(EmailAddress $email): void
            {
            }

            public function updateFromImport(EmailAddress $email): void
            {
                $this->replaceEmail($email);
            }
        }

        final class ChangeAccountEmail
        {
            public function apply(Account $account, EmailAddress $email): void
            {
                $account->replaceEmail($email);
            }
        }

        final class ImportAccounts
        {
            public function update(Account $account, EmailAddress $email): void
            {
                $account->replaceEmail($email);
            }
        }
        PHP,
];

checkArchitecture(
    'restricted-to: the mutation-ownership operation cannot be bypassed',
    [
        'src/Account.php:18 kaly/restricted-access: Fixture\\Account\\Account::replaceEmail() cannot be referenced from Fixture\\Account\\Account::updateFromImport(). [Authorized caller: Fixture\\Account\\ChangeAccountEmail]',
        'src/Account.php:34 kaly/restricted-access: Fixture\\Account\\Account::replaceEmail() cannot be referenced from Fixture\\Account\\ImportAccounts::update(). [Authorized caller: Fixture\\Account\\ChangeAccountEmail]',
    ],
    analyzeArchitecture($defaultExtension, $mutationOwnership),
);

checkArchitecture(
    'restricted-to: unrelated homonymous methods and explicit self authorization',
    [
        'src/SelfAccess.php:22 kaly/restricted-access: Fixture\\SelfAccess\\Target::mutate() cannot be referenced from Fixture\\SelfAccess\\Intruder::run(). [Authorized caller: Fixture\\SelfAccess\\Target]',
        'src/SelfAccess.php:40 kaly/restricted-access: Fixture\\SelfAccess\\StaticTarget::create() cannot be referenced from Fixture\\SelfAccess\\StaticTarget::internal(). [Authorized caller: Fixture\\SelfAccess\\Owner]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/SelfAccess.php' => <<<'PHP'
            <?php

            namespace Fixture\SelfAccess;

            use Kaly\Mago\Attribute\RestrictedTo;

            final class Target
            {
                #[RestrictedTo(self::class)]
                public function mutate(): void
                {
                }

                public function internal(): void
                {
                    $this->mutate();
                }
            }

            final class Intruder
            {
                public function run(Target $target): void
                {
                    $target->mutate();
                }
            }

            final class Owner
            {
            }

            final class StaticTarget
            {
                #[RestrictedTo(Owner::class)]
                public static function create(): self
                {
                    return new self();
                }

                public static function internal(): void
                {
                    self::create();
                }
            }

            final class Unrelated
            {
                public function mutate(): void
                {
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: homonymous method constants keep their caller class',
    [
        'src/MemberCollision.php:1 kaly/restricted-access: Fixture\MemberCollision\Target::mutate() cannot be referenced from Fixture\MemberCollision\Intruder::run. [Authorized caller: Fixture\MemberCollision\Allowed]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/MemberCollision.php' => <<<'PHP'
            <?php

            namespace Fixture\MemberCollision;

            use Kaly\Mago\Attribute\RestrictedTo;

            final class Target
            {
                #[RestrictedTo(Allowed::class)]
                public function mutate(): void
                {
                }
            }

            final class Allowed
            {
                public const run = 'constant';

                public function run(Target $target): void
                {
                    $target->mutate();
                }
            }

            final class Intruder
            {
                public const run = 'constant';

                public function run(Target $target): void
                {
                    $target->mutate();
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: constructors, static methods, closures and first-class callables',
    [
        'src/Calls.php:22 kaly/restricted-access: Fixture\\Calls\\Document::__construct() cannot be referenced from Fixture\\Calls\\DirectFactory::create(). [Authorized caller: Fixture\\Calls\\DocumentFactory]',
        'src/Calls.php:55 kaly/restricted-access: Fixture\\Calls\\Token::create() cannot be referenced from Fixture\\Calls\\StaticIntruder::create(). [Authorized caller: Fixture\\Calls\\StaticOwner]',
        'src/Calls.php:71 kaly/restricted-access: Fixture\\Calls\\Document::seal() cannot be referenced from Fixture\\Calls\\CallableIntruder::callback(). [Authorized caller: Fixture\\Calls\\CallableOwner]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/Calls.php' => <<<'PHP'
            <?php

            namespace Fixture\Calls;

            use Kaly\Mago\Attribute\RestrictedTo;

            final class Document
            {
                #[RestrictedTo(DocumentFactory::class)]
                public function __construct()
                {
                }

                #[RestrictedTo(CallableOwner::class)]
                public function seal(): void
                {
                }
            }

            final class DirectFactory
            {
                public function create(): Document
                {
                    return new Document();
                }
            }

            final class DocumentFactory
            {
                public function create(): Document
                {
                    return new Document();
                }
            }

            final class Token
            {
                #[RestrictedTo(StaticOwner::class)]
                public static function create(): self
                {
                    return new self();
                }
            }

            final class StaticOwner
            {
                public function create(): void
                {
                    Token::create();
                }
            }

            final class StaticIntruder
            {
                public function create(): void
                {
                    Token::create();
                }
            }

            final class CallableOwner
            {
                public function callback(Document $document): callable
                {
                    return fn() => $document->seal();
                }
            }

            final class CallableIntruder
            {
                public function callback(Document $document): callable
                {
                    return $document->seal(...);
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: private method contracts still apply to their declaring class',
    [
        'src/PrivateDirect.php:14 kaly/restricted-access: Fixture\\PrivateDirect\\Service::execute() cannot be referenced from Fixture\\PrivateDirect\\Service::internal(). [Authorized caller: Fixture\\PrivateDirect\\Collaborator]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/PrivateDirect.php' => <<<'PHP'
            <?php

            namespace Fixture\PrivateDirect;

            use Kaly\Mago\Attribute\RestrictedTo;

            final class Service
            {
                #[RestrictedTo(Collaborator::class)]
                private function execute(): void
                {
                }

                public function internal(): void
                {
                    $this->execute();
                }
            }

            final class Collaborator
            {
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: private parent methods do not restrict unrelated child methods',
    [],
    analyzeArchitecture($defaultExtension, [
        'src/PrivateParent.php' => <<<'PHP'
            <?php

            namespace Fixture\PrivateParent;

            use Kaly\Mago\Attribute\RestrictedTo;

            class ParentService
            {
                #[RestrictedTo(Collaborator::class)]
                private function execute(): void
                {
                }
            }

            final class ChildService extends ParentService
            {
                public function execute(): void
                {
                }
            }

            final class Collaborator
            {
            }

            final class Caller
            {
                public function run(ChildService $service): void
                {
                    $service->execute();
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'upstream limitation: private parent scope with a child homonym is not guaranteed',
    [],
    analyzeArchitecture($defaultExtension, [
        'src/PrivateScope.php' => <<<'PHP'
            <?php

            namespace Fixture\PrivateScope;

            use Kaly\Mago\Attribute\RestrictedTo;

            class ParentService
            {
                #[RestrictedTo(Owner::class)]
                private function execute(): void
                {
                }

                public function passThrough(ChildService $service): void
                {
                    $service->execute();
                }
            }

            final class ChildService extends ParentService
            {
                public function execute(): void
                {
                }
            }

            final class Owner
            {
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: explicit child static calls do not use the parent private scope',
    [
        'src/StaticPrivateScope.php:14 kaly/restricted-access: Fixture\\StaticPrivateScope\\ChildService::execute() cannot be referenced from Fixture\\StaticPrivateScope\\ParentService::callChild(). [Authorized caller: Fixture\\StaticPrivateScope\\ChildCollaborator]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/StaticPrivateScope.php' => <<<'PHP'
            <?php

            namespace Fixture\StaticPrivateScope;

            use Kaly\Mago\Attribute\RestrictedTo;

            class ParentService
            {
                #[RestrictedTo(ParentCollaborator::class)]
                private static function execute(): void
                {
                }

                public function callChild(): void
                {
                    ChildService::execute();
                    ChildService::execute(...);
                }
            }

            final class ChildService extends ParentService
            {
                #[RestrictedTo(ChildCollaborator::class)]
                public static function execute(): void
                {
                }
            }

            final class ParentCollaborator
            {
            }

            final class ChildCollaborator
            {
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: inherited private static methods use the parent scope',
    [
        'src/InheritedStaticPrivateScope.php:14 kaly/restricted-access: Fixture\\InheritedStaticPrivateScope\\ParentService::execute() cannot be referenced from Fixture\\InheritedStaticPrivateScope\\ParentService::callChild(). [Authorized caller: Fixture\\InheritedStaticPrivateScope\\ParentCollaborator]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/InheritedStaticPrivateScope.php' => <<<'PHP'
            <?php

            namespace Fixture\InheritedStaticPrivateScope;

            use Kaly\Mago\Attribute\RestrictedTo;

            class ParentService
            {
                #[RestrictedTo(ParentCollaborator::class)]
                private static function execute(): void
                {
                }

                public function callChild(): void
                {
                    ChildService::execute();
                    ChildService::execute(...);
                }
            }

            final class ChildService extends ParentService
            {
            }

            final class ParentCollaborator
            {
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: intersection receivers include every object type',
    [
        'src/Intersection.php:31 kaly/restricted-access: Fixture\\Intersection\\RestrictedBoundary::act() cannot be referenced from Fixture\\Intersection\\Intruder::run(). [Authorized caller: Fixture\\Intersection\\Owner]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/Intersection.php' => <<<'PHP'
            <?php

            namespace Fixture\Intersection;

            use Kaly\Mago\Attribute\RestrictedTo;

            interface PlainBoundary
            {
                public function act(): void;
            }

            interface RestrictedBoundary
            {
                #[RestrictedTo(Owner::class)]
                public function act(): void;
            }

            final class Service implements PlainBoundary, RestrictedBoundary
            {
                public function act(): void
                {
                }
            }

            final class Owner
            {
            }

            final class Intruder
            {
                public function run(PlainBoundary&RestrictedBoundary $service): void
                {
                    $service->act();
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: resolved array callables are references within the contract perimeter',
    [
        'src/ArrayCallable.php:21 kaly/restricted-access: Fixture\\ArrayCallable\\Document::seal() cannot be referenced from Fixture\\ArrayCallable\\Intruder::bypass(). [Authorized caller: Fixture\\ArrayCallable\\Owner]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/ArrayCallable.php' => <<<'PHP'
            <?php

            namespace Fixture\ArrayCallable;

            use Kaly\Mago\Attribute\RestrictedTo;

            final class Document
            {
                #[RestrictedTo(Owner::class)]
                public function seal(): void
                {
                }
            }

            final class Owner
            {
            }

            final class Intruder
            {
                public function bypass(Document $document): void
                {
                    $callback = [$document, 'seal'];
                    call_user_func($callback);
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: parent calls in anonymous classes are not dropped',
    [
        'src/AnonymousParent.php:24 kaly/restricted-access: Fixture\\AnonymousParent\\Document::seal() cannot be referenced from <no class>. [Authorized caller: Fixture\\AnonymousParent\\Owner]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/AnonymousParent.php' => <<<'PHP'
            <?php

            namespace Fixture\AnonymousParent;

            use Kaly\Mago\Attribute\RestrictedTo;

            class Document
            {
                #[RestrictedTo(Owner::class)]
                public function seal(): void
                {
                }
            }

            final class Owner
            {
            }

            final class Factory
            {
                public function anonymous(): object
                {
                    return new class extends Document {
                        public function run(): void
                        {
                            parent::seal();
                        }
                    };
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: anonymous constructor arguments use the enclosing parent scope',
    [
        'src/AnonymousConstructor.php:37 kaly/restricted-access: Fixture\\AnonymousConstructor\\OuterParent::outerSeed() cannot be referenced from Fixture\\AnonymousConstructor\\Outer::create(). [Authorized caller: Fixture\\AnonymousConstructor\\Owner]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/AnonymousConstructor.php' => <<<'PHP'
            <?php

            namespace Fixture\AnonymousConstructor;

            use Kaly\Mago\Attribute\RestrictedTo;

            class OuterParent
            {
                #[RestrictedTo(Owner::class)]
                protected static function outerSeed(): int
                {
                    return 1;
                }

                protected static function anonymousSeed(): int
                {
                    return 2;
                }
            }

            class AnonymousBase
            {
                protected static function outerSeed(): int
                {
                    return 3;
                }

                #[RestrictedTo(Owner::class)]
                protected static function anonymousSeed(): int
                {
                    return 4;
                }
            }

            final class Outer extends OuterParent
            {
                public function create(): void
                {
                    new class(
                        parent::outerSeed(),
                        parent::anonymousSeed(),
                    ) extends AnonymousBase {
                        public function __construct(int $outerSeed, int $anonymousSeed)
                        {
                        }
                    };
                }
            }

            final class Owner
            {
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: anonymous classes and closures are not implicit callers',
    [
        'src/Anonymous.php:24 kaly/restricted-access: Fixture\\AnonymousAccess\\Document::seal() cannot be referenced from <no class>. [Authorized caller: Fixture\\AnonymousAccess\\Owner]',
        'src/Anonymous.php:34 kaly/restricted-access: Fixture\\AnonymousAccess\\Document::seal() cannot be referenced from Fixture\\AnonymousAccess\\Intruder::closure(). [Authorized caller: Fixture\\AnonymousAccess\\Owner]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/Anonymous.php' => <<<'PHP'
            <?php

            namespace Fixture\AnonymousAccess;

            use Kaly\Mago\Attribute\RestrictedTo;

            final class Document
            {
                #[RestrictedTo(Owner::class)]
                public function seal(): void
                {
                }
            }

            final class Owner
            {
            }

            final class Factory
            {
                public function anonymous(Document $document): object
                {
                    return new class {
                        public function seal(Document $document): void
                        {
                            $document->seal();
                        }
                    };
                }
            }

            final class Intruder
            {
                public function closure(Document $document): callable
                {
                    return function () use ($document): void {
                        $document->seal();
                    };
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: inherited attribute contracts cannot be widened',
    [
        'src/InheritanceIntersection.php:23 kaly/restricted-access: Fixture\\InheritanceIntersection\\Account::run() cannot be referenced from Fixture\\InheritanceIntersection\\Owner::apply(). [The effective contract authorizes no PHP caller.]',
        'src/InheritanceIntersection.php:31 kaly/restricted-access: Fixture\\InheritanceIntersection\\Account::run() cannot be referenced from Fixture\\InheritanceIntersection\\Importer::apply(). [The effective contract authorizes no PHP caller.]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/InheritanceIntersection.php' => <<<'PHP'
            <?php

            namespace Fixture\InheritanceIntersection;

            use Kaly\Mago\Attribute\RestrictedTo;

            interface Contract
            {
                #[RestrictedTo(Owner::class)]
                public function run(): void;
            }

            final class Account implements Contract
            {
                #[RestrictedTo(Importer::class)]
                public function run(): void
                {
                }
            }

            final class Owner
            {
                public function apply(Account $account): void
                {
                    $account->run();
                }
            }

            final class Importer
            {
                public function apply(Account $account): void
                {
                    $account->run();
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: private trait methods keep their contract through aliases',
    [
        'src/PrivateTraitAlias.php:28 kaly/restricted-access: Fixture\\PrivateTraitAlias\\DocumentOperations::seal() cannot be referenced from Fixture\\PrivateTraitAlias\\Intruder::run(). [Authorized caller: Fixture\\PrivateTraitAlias\\Owner]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/PrivateTraitAlias.php' => <<<'PHP'
            <?php

            namespace Fixture\PrivateTraitAlias;

            use Kaly\Mago\Attribute\RestrictedTo;

            trait DocumentOperations
            {
                #[RestrictedTo(Owner::class)]
                private function seal(): void
                {
                }
            }

            final class Document
            {
                use DocumentOperations {
                    seal as public sealInternal;
                }
            }

            final class Owner
            {
            }

            final class Intruder
            {
                public function run(Document $document): void
                {
                    $document->sealInternal();
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: trait aliases preserve the implementation contract',
    [
        'src/TraitAlias.php:28 kaly/restricted-access: Fixture\\TraitAlias\\DocumentOperations::seal() cannot be referenced from Fixture\\TraitAlias\\Intruder::run(). [Authorized caller: Fixture\\TraitAlias\\Owner]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/TraitAlias.php' => <<<'PHP'
            <?php

            namespace Fixture\TraitAlias;

            use Kaly\Mago\Attribute\RestrictedTo;

            trait DocumentOperations
            {
                #[RestrictedTo(Owner::class)]
                public function seal(): void
                {
                }
            }

            final class Document
            {
                use DocumentOperations {
                    seal as sealInternal;
                }
            }

            final class Owner
            {
            }

            final class Intruder
            {
                public function run(Document $document, IndependentDocument $independent): void
                {
                    $document->sealInternal();
                    $independent->sealInternal();
                }
            }

            final class IndependentDocument
            {
                public function sealInternal(): void
                {
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: traits are exact lexical callers',
    [
        'src/Traits.php:25 kaly/restricted-access: Fixture\\TraitAccess\\Document::seal() cannot be referenced from Fixture\\TraitAccess\\IntruderTrait::seal(). [Authorized caller: Fixture\\TraitAccess\\SealDocument]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/Traits.php' => <<<'PHP'
            <?php

            namespace Fixture\TraitAccess;

            use Kaly\Mago\Attribute\RestrictedTo;

            final class Document
            {
                #[RestrictedTo(SealDocument::class)]
                public function seal(): void
                {
                }
            }

            trait SealDocument
            {
                public function seal(Document $document): void
                {
                    $document->seal();
                }
            }

            trait IntruderTrait
            {
                public function seal(Document $document): void
                {
                    $document->seal();
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: interface contracts survive implementation omission',
    [
        'src/Inheritance.php:26 kaly/restricted-access: Fixture\\Inheritance\\Account::replaceEmail() cannot be referenced from Fixture\\Inheritance\\Importer::run(). [Authorized caller: Fixture\\Inheritance\\ChangeAccountEmail]',
        'src/Inheritance.php:26 kaly/restricted-access: Fixture\\Inheritance\\MutableAccount::replaceEmail() cannot be referenced from Fixture\\Inheritance\\Importer::run(). [Authorized caller: Fixture\\Inheritance\\ChangeAccountEmail]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/Inheritance.php' => <<<'PHP'
            <?php

            namespace Fixture\Inheritance;

            use Kaly\Mago\Attribute\RestrictedTo;

            interface MutableAccount
            {
                #[RestrictedTo(ChangeAccountEmail::class)]
                public function replaceEmail(): void;
            }

            final class Account implements MutableAccount
            {
                public function replaceEmail(): void
                {
                }
            }

            final class ChangeAccountEmail
            {
            }

            final class Importer
            {
                public function run(Account $account, MutableAccount $contract): void
                {
                    $account->replaceEmail();
                    $contract->replaceEmail();
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: private constructor overrides preserve the parent contract',
    [
        'src/PrivateConstructor.php:21 kaly/restricted-access: Fixture\PrivateConstructor\PrivateDocument::__construct() cannot be referenced from Fixture\PrivateConstructor\PrivateDocument::make(). [Authorized caller: Fixture\PrivateConstructor\DocumentFactory]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/PrivateConstructor.php' => <<<'PHP'
            <?php

            namespace Fixture\PrivateConstructor;

            use Kaly\Mago\Attribute\RestrictedTo;

            class Document
            {
                #[RestrictedTo(DocumentFactory::class)]
                public function __construct()
                {
                }
            }

            final class PrivateDocument extends Document
            {
                private function __construct()
                {
                }

                public static function make(): self
                {
                    return new self();
                }
            }

            final class DocumentFactory
            {
            }
            PHP,
    ]),
);

checkArchitecture(
    'upstream limitation: interface contracts do not claim ambiguous inherited or trait implementations',
    [
        'src/AmbiguousInterface.php:42 kaly/restricted-access: Fixture\AmbiguousInterface\Boundary::act() cannot be referenced from Fixture\AmbiguousInterface\Caller::runContract(). [Authorized caller: Fixture\AmbiguousInterface\Owner]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/AmbiguousInterface.php' => <<<'PHP'
            <?php

            namespace Fixture\AmbiguousInterface;

            use Kaly\Mago\Attribute\RestrictedTo;

            interface Boundary
            {
                #[RestrictedTo(Owner::class)]
                public function act(): void;
            }

            class BaseImplementation
            {
                public function act(): void
                {
                }
            }

            final class ImplementingChild extends BaseImplementation implements Boundary
            {
            }

            final class UnrelatedChild extends BaseImplementation
            {
            }

            trait SharedImplementation
            {
                public function act(): void
                {
                }
            }

            final class TraitImplementer implements Boundary
            {
                use SharedImplementation;
            }

            final class Caller
            {
                public function runContract(Boundary $boundary): void
                {
                    $boundary->act();
                }

                public function runInherited(ImplementingChild $implementing, UnrelatedChild $unrelated): void
                {
                    $implementing->act();
                    $unrelated->act();
                }

                public function runTrait(TraitImplementer $implementer): void
                {
                    $implementer->act();
                }
            }

            final class Owner
            {
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: inherited contracts apply across file boundaries',
    [
        'src/ImportAccounts.php:7 kaly/restricted-access: Fixture\\CrossFile\\Account::replaceEmail() cannot be referenced from Fixture\\CrossFile\\ImportAccounts::run(). [Authorized caller: Fixture\\CrossFile\\ChangeAccountEmail]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/MutableAccount.php' => <<<'PHP'
            <?php

            namespace Fixture\CrossFile;

            use Kaly\Mago\Attribute\RestrictedTo;

            interface MutableAccount
            {
                #[RestrictedTo(ChangeAccountEmail::class)]
                public function replaceEmail(): void;
            }
            PHP,
        'src/Account.php' => <<<'PHP'
            <?php

            namespace Fixture\CrossFile;

            final class Account implements MutableAccount
            {
                public function replaceEmail(): void
                {
                }
            }
            PHP,
        'src/ChangeAccountEmail.php' => <<<'PHP'
            <?php

            namespace Fixture\CrossFile;

            final class ChangeAccountEmail
            {
                public function apply(Account $account): void
                {
                    $account->replaceEmail();
                }
            }
            PHP,
        'src/ImportAccounts.php' => <<<'PHP'
            <?php

            namespace Fixture\CrossFile;

            final class ImportAccounts
            {
                public function run(Account $account): void
                {
                    $account->replaceEmail();
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'restricted-to: empty authorization is intentional and exact',
    [
        'src/Empty.php:14 kaly/restricted-access: Fixture\\EmptyAccess\\EntryPoint::handle() cannot be referenced from Fixture\\EmptyAccess\\EntryPoint::invoke(). [The effective contract authorizes no PHP caller.]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/Empty.php' => <<<'PHP'
            <?php

            namespace Fixture\EmptyAccess;

            use Kaly\Mago\Attribute\RestrictedTo;

            final class EntryPoint
            {
                #[RestrictedTo]
                public function handle(): void
                {
                }

                public function invoke(): void
                {
                    $this->handle();
                }
            }
            PHP,
    ]),
);

$externalPolicy = 'Kaly\\Mago\\KalyExtension::create(
    analyzerPlugins: [],
    architecture: new Kaly\\Mago\\Architecture\\ArchitecturePolicy(
        restrictedCalls: [
            new Kaly\\Mago\\Architecture\\RestrictedCall(
                target: [Fixture\\External\\Gateway::class, "send"],
                allowedCallers: [Fixture\\External\\WebhookDelivery::class],
                reason: "Network access is owned by webhook delivery.",
            ),
        ],
    ),
)';

checkArchitecture(
    'restricted-call: external policies restrict methods without local attributes',
    [
        'src/External.php:22 kaly/restricted-access: Fixture\\External\\Gateway::send() cannot be referenced from Fixture\\External\\Reporter::run(). [Authorized caller: Fixture\\External\\WebhookDelivery | Reason: Network access is owned by webhook delivery.]',
    ],
    analyzeArchitecture($externalPolicy, [
        'src/External.php' => <<<'PHP'
            <?php

            namespace Fixture\External;

            final class Gateway
            {
                public function send(): void
                {
                }
            }

            final class WebhookDelivery
            {
                public function run(Gateway $gateway): void
                {
                    $gateway->send();
                }
            }

            final class Reporter
            {
                public function run(Gateway $gateway): void
                {
                    $gateway->send();
                }
            }
            PHP,
    ]),
);

$intersectionPolicy = 'Kaly\\Mago\\KalyExtension::create(
    analyzerPlugins: [],
    architecture: new Kaly\\Mago\\Architecture\\ArchitecturePolicy(
        restrictedCalls: [
            new Kaly\\Mago\\Architecture\\RestrictedCall(
                target: [Fixture\\Intersection\\Account::class, "replaceEmail"],
                allowedCallers: [Fixture\\Intersection\\Importer::class],
            ),
        ],
    ),
)';

checkArchitecture(
    'restricted-call: external declarations cannot widen owner contracts',
    [
        'src/Intersection.php:14 kaly/restricted-access: Fixture\\Intersection\\Account::replaceEmail() cannot be referenced from Fixture\\Intersection\\Account::internal(). [The effective contract authorizes no PHP caller.]',
        'src/Intersection.php:22 kaly/restricted-access: Fixture\\Intersection\\Account::replaceEmail() cannot be referenced from Fixture\\Intersection\\ChangeAccountEmail::apply(). [The effective contract authorizes no PHP caller.]',
        'src/Intersection.php:30 kaly/restricted-access: Fixture\\Intersection\\Account::replaceEmail() cannot be referenced from Fixture\\Intersection\\Importer::apply(). [The effective contract authorizes no PHP caller.]',
    ],
    analyzeArchitecture($intersectionPolicy, [
        'src/Intersection.php' => <<<'PHP'
            <?php

            namespace Fixture\Intersection;

            use Kaly\Mago\Attribute\RestrictedTo;

            final class Account
            {
                #[RestrictedTo(ChangeAccountEmail::class)]
                public function replaceEmail(): void
                {
                }

                public function internal(): void
                {
                    $this->replaceEmail();
                }
            }

            final class ChangeAccountEmail
            {
                public function apply(Account $account): void
                {
                    $account->replaceEmail();
                }
            }

            final class Importer
            {
                public function apply(Account $account): void
                {
                    $account->replaceEmail();
                }
            }
            PHP,
    ]),
);

$multipleExternalPolicy = 'Kaly\\Mago\\KalyExtension::create(
    analyzerPlugins: [],
    architecture: new Kaly\\Mago\\Architecture\\ArchitecturePolicy(
        restrictedCalls: [
            new Kaly\\Mago\\Architecture\\RestrictedCall(
                target: [Fixture\\MultipleExternal\\Gateway::class, "send"],
                allowedCallers: [Fixture\\MultipleExternal\\Owner::class, Fixture\\MultipleExternal\\Importer::class],
            ),
            new Kaly\\Mago\\Architecture\\RestrictedCall(
                target: [Fixture\\MultipleExternal\\Gateway::class, "send"],
                allowedCallers: [Fixture\\MultipleExternal\\Owner::class, Fixture\\MultipleExternal\\Reporter::class],
            ),
        ],
    ),
)';

checkArchitecture(
    'restricted-call: external interface contracts apply to implementations',
    [
        'src/ExternalInheritance.php:27 kaly/restricted-access: Fixture\\ExternalInheritance\\Gateway::send() cannot be referenced from Fixture\\ExternalInheritance\\Intruder::run(). [Authorized caller: Fixture\\ExternalInheritance\\Client]',
    ],
    analyzeArchitecture(
        'Kaly\Mago\KalyExtension::create(analyzerPlugins: [], architecture: new Kaly\Mago\Architecture\ArchitecturePolicy(restrictedCalls: [new Kaly\Mago\Architecture\RestrictedCall([Fixture\ExternalInheritance\Boundary::class, "send"], [Fixture\ExternalInheritance\Client::class])]))',
        [
            'src/ExternalInheritance.php' => <<<'PHP'
                <?php

                namespace Fixture\ExternalInheritance;

                interface Boundary
                {
                    public function send(): void;
                }

                final class Gateway implements Boundary
                {
                    public function send(): void
                    {
                    }
                }

                final class Client
                {
                    public function run(Gateway $gateway): void
                    {
                        $gateway->send();
                    }
                }

                final class Intruder
                {
                    public function run(Gateway $gateway): void
                    {
                        $gateway->send();
                    }
                }
                PHP,
        ],
    ),
);

checkArchitecture(
    'restricted-call: multiple external declarations intersect',
    [
        'src/MultipleExternal.php:22 kaly/restricted-access: Fixture\\MultipleExternal\\Gateway::send() cannot be referenced from Fixture\\MultipleExternal\\Importer::run(). [Authorized caller: Fixture\\MultipleExternal\\Owner]',
        'src/MultipleExternal.php:30 kaly/restricted-access: Fixture\\MultipleExternal\\Gateway::send() cannot be referenced from Fixture\\MultipleExternal\\Reporter::run(). [Authorized caller: Fixture\\MultipleExternal\\Owner]',
    ],
    analyzeArchitecture($multipleExternalPolicy, [
        'src/MultipleExternal.php' => <<<'PHP'
            <?php

            namespace Fixture\MultipleExternal;

            final class Gateway
            {
                public function send(): void
                {
                }
            }

            final class Owner
            {
                public function run(Gateway $gateway): void
                {
                    $gateway->send();
                }
            }

            final class Importer
            {
                public function run(Gateway $gateway): void
                {
                    $gateway->send();
                }
            }

            final class Reporter
            {
                public function run(Gateway $gateway): void
                {
                    $gateway->send();
                }
            }
            PHP,
    ]),
);

checkArchitecture('upstream limitation: external private parent scope with a child homonym is not guaranteed', [], analyzeArchitecture(
    'Kaly\Mago\KalyExtension::create(analyzerPlugins: [], architecture: new Kaly\Mago\Architecture\ArchitecturePolicy(restrictedCalls: [new Kaly\Mago\Architecture\RestrictedCall([Fixture\ExternalPrivate\ParentService::class, "execute"], [Fixture\ExternalPrivate\Owner::class])]))',
    [
        'src/ExternalPrivate.php' => <<<'PHP'
            <?php

            namespace Fixture\ExternalPrivate;

            class ParentService
            {
                private function execute(): void
                {
                }

                public function passThrough(ChildService $service): void
                {
                    $service->execute();
                }
            }

            final class ChildService extends ParentService
            {
                public function execute(): void
                {
                }
            }

            final class Caller
            {
                public function run(ChildService $service): void
                {
                    $service->execute();
                }
            }

            final class Owner
            {
            }
            PHP,
    ],
));

checkArchitecture(
    'restricted-call: external trait contracts apply to aliases without affecting homonyms',
    [
        'src/ExternalTraitAlias.php:25 kaly/restricted-access: Fixture\\ExternalTraitAlias\\DocumentOperations::seal() cannot be referenced from Fixture\\ExternalTraitAlias\\Intruder::run(). [Authorized caller: Fixture\\ExternalTraitAlias\\Owner]',
    ],
    analyzeArchitecture(
        'Kaly\Mago\KalyExtension::create(analyzerPlugins: [], architecture: new Kaly\Mago\Architecture\ArchitecturePolicy(restrictedCalls: [new Kaly\Mago\Architecture\RestrictedCall([Fixture\ExternalTraitAlias\DocumentOperations::class, "seal"], [Fixture\ExternalTraitAlias\Owner::class])]))',
        [
            'src/ExternalTraitAlias.php' => <<<'PHP'
                <?php

                namespace Fixture\ExternalTraitAlias;

                trait DocumentOperations
                {
                    public function seal(): void
                    {
                    }
                }

                final class Document
                {
                    use DocumentOperations {
                        seal as sealInternal;
                    }
                }

                final class Owner
                {
                }

                final class Intruder
                {
                    public function run(Document $document, IndependentDocument $independent): void
                    {
                        $document->sealInternal();
                        $independent->sealInternal();
                    }
                }

                final class IndependentDocument
                {
                    public function sealInternal(): void
                    {
                    }
                }
                PHP,
        ],
    ),
);

checkArchitecture(
    'restricted-call: canonical external declarations apply across sibling receivers',
    [
        'src/CanonicalExternal.php:22 kaly/restricted-access: Fixture\CanonicalExternal\Repository::save() cannot be referenced from Fixture\CanonicalExternal\UseRepositories::run(). [Authorized caller: Fixture\CanonicalExternal\Owner]',
    ],
    analyzeArchitecture(
        'Kaly\Mago\KalyExtension::create(analyzerPlugins: [], architecture: new Kaly\Mago\Architecture\ArchitecturePolicy(restrictedCalls: [new Kaly\Mago\Architecture\RestrictedCall([Fixture\CanonicalExternal\Repository::class, "save"], [Fixture\CanonicalExternal\Owner::class])]))',
        [
            'src/CanonicalExternal.php' => <<<'PHP'
                <?php

                namespace Fixture\CanonicalExternal;

                class Repository
                {
                    public function save(): void
                    {
                    }
                }

                final class OrderRepository extends Repository
                {
                }

                final class ProductRepository extends Repository
                {
                }

                final class UseRepositories
                {
                    public function run(OrderRepository $order, ProductRepository $product): void
                    {
                        $order->save();
                        $product->save();
                    }
                }

                final class Owner
                {
                }
                PHP,
        ],
    ),
);

checkArchitecture(
    'restricted-call: receiver-specific external targets are rejected explicitly',
    [
        'src/ReceiverSpecific.php:1 kaly/invalid-contract: External restriction target `Fixture\ReceiverSpecific\AlphaUse::shared()` is receiver-specific and resolves to `Fixture\ReceiverSpecific\SharedOperations::shared()`; configure that declaration instead.',
        'src/ReceiverSpecific.php:1 kaly/invalid-contract: External restriction target `Fixture\ReceiverSpecific\OrderRepository::save()` is receiver-specific and resolves to `Fixture\ReceiverSpecific\Repository::save()`; configure that declaration instead.',
    ],
    analyzeArchitecture(
        'Kaly\Mago\KalyExtension::create(analyzerPlugins: [], architecture: new Kaly\Mago\Architecture\ArchitecturePolicy(restrictedCalls: [new Kaly\Mago\Architecture\RestrictedCall([Fixture\ReceiverSpecific\OrderRepository::class, "save"], [Fixture\ReceiverSpecific\Owner::class]), new Kaly\Mago\Architecture\RestrictedCall([Fixture\ReceiverSpecific\AlphaUse::class, "shared"], [Fixture\ReceiverSpecific\Owner::class])]))',
        [
            'src/ReceiverSpecific.php' => <<<'PHP'
                <?php

                namespace Fixture\ReceiverSpecific;

                class Repository
                {
                    public function save(): void
                    {
                    }
                }

                final class OrderRepository extends Repository
                {
                }

                trait SharedOperations
                {
                    public function shared(): void
                    {
                    }
                }

                final class AlphaUse
                {
                    use SharedOperations;
                }

                final class Owner
                {
                }
                PHP,
        ],
    ),
);

checkArchitecture(
    'restricted-to: malformed and unknown declarations are diagnosed',
    [
        'src/Invalid.php:9 kaly/invalid-contract: RestrictedTo arguments must be positional static class strings, normally written as `ClassName::class`.',
        'src/Invalid.php:14 kaly/invalid-contract: RestrictedTo authorizes unknown class-like `Fixture\Invalid\MissingCollaborator`.',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/Invalid.php' => <<<'PHP'
            <?php

            namespace Fixture\Invalid;

            use Kaly\Mago\Attribute\RestrictedTo;

            final class InvalidDeclarations
            {
                #[RestrictedTo('Fixture\\Invalid\\Owner')]
                public function malformed(): void
                {
                }

                #[RestrictedTo(MissingCollaborator::class)]
                public function missing(): void
                {
                }
            }
            PHP,
    ]),
);

$unknownExternalPolicy = 'Kaly\\Mago\\KalyExtension::create(
    analyzerPlugins: [],
    architecture: new Kaly\\Mago\\Architecture\\ArchitecturePolicy(
        restrictedCalls: [
            new Kaly\\Mago\\Architecture\\RestrictedCall(
                target: [Fixture\\Unknown\\MissingGateway::class, "send"],
                allowedCallers: [Fixture\\Unknown\\Caller::class],
            ),
        ],
    ),
)';

checkArchitecture(
    'restricted-call: unknown external targets are diagnosed',
    [
        'src/Unknown.php:1 kaly/invalid-contract: External restriction targets unknown class-like `Fixture\Unknown\MissingGateway`.',
    ],
    analyzeArchitecture($unknownExternalPolicy, [
        'src/Unknown.php' => <<<'PHP'
            <?php

            namespace Fixture\Unknown;

            final class Caller
            {
            }
            PHP,
    ]),
);

$testOnlyPolicy = 'Kaly\\Mago\\KalyExtension::create(
    analyzerPlugins: [],
    architecture: new Kaly\\Mago\\Architecture\\ArchitecturePolicy(
        sourceCategories: [
            "fixture" => ["tests/Fixtures/"],
            "test" => ["tests/"],
            "production" => ["src/"],
        ],
        testSourceCategories: ["fixture", "test"],
    ),
)';

checkArchitecture(
    'test-only: methods and functions are limited to configured test sources',
    [
        'src/CallableAcquisition.php:7 kaly/test-only-access: Fixture\TestOnlyMembers\Container::replace() is restricted to test code and cannot be referenced from Fixture\TestOnlyMembers\CallableAcquirer::acquire(). [Authorized test source categories: fixture, test]',
        'src/TestOnlyMembers.php:17 kaly/test-only-access: Fixture\TestOnlyMembers\Container::replace() is restricted to test code and cannot be referenced from Fixture\TestOnlyMembers\ProductionCaller::run(). [Authorized test source categories: fixture, test]',
        'src/TestOnlyMembers.php:31 kaly/test-only-access: Fixture\TestOnlyMembers\make_fake_service() is restricted to test code and cannot be referenced from Fixture\TestOnlyMembers\FunctionCaller::run(). [Authorized test source categories: fixture, test]',
    ],
    analyzeArchitecture($testOnlyPolicy, [
        'src/TestOnlyMembers.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyMembers;

            use Kaly\Mago\Attribute\TestOnly;

            final class Container
            {
                #[TestOnly]
                public function replace(string $id, object $service): void
                {
                }
            }

            final class ProductionCaller
            {
                public function run(Container $container): void
                {
                    $container->replace('id', new \stdClass());
                }
            }

            #[TestOnly]
            function make_fake_service(): object
            {
                return new \stdClass();
            }

            final class FunctionCaller
            {
                public function run(): void
                {
                    make_fake_service();
                }
            }
            PHP,
        'src/CallableAcquisition.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyMembers;

            final class CallableAcquirer
            {
                public function acquire(Container $container): callable
                {
                    return $container->replace(...);
                }
            }
            PHP,
        'tests/Unit/ContainerTest.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyMembers\Tests;

            use Fixture\TestOnlyMembers\Container;
            use function Fixture\TestOnlyMembers\make_fake_service;

            final class ContainerTest
            {
                public function run(Container $container): void
                {
                    $container->replace('id', new \stdClass());
                    make_fake_service();
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'upstream limitation: test-only private parent scope with a child homonym is not guaranteed',
    [],
    analyzeArchitecture($testOnlyPolicy, [
        'src/TestOnlyPrivateScope.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyPrivateScope;

            use Kaly\Mago\Attribute\TestOnly;

            class ParentService
            {
                #[TestOnly]
                private static function execute(): void
                {
                }

                public static function call(): void
                {
                    self::execute();
                    ChildService::execute();
                }
            }

            final class ChildService extends ParentService
            {
                public static function execute(): void
                {
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'test-only: class type dependencies are enforced without test-only caller exemptions',
    [
        'src/TestOnlyStructure.php:12 kaly/test-only-access: Fixture\TestOnlyTypes\TestClockInterface is restricted to test code and cannot be referenced from Fixture\TestOnlyTypes\ProductionClock. [Authorized test source categories: fixture, test]',
        'src/TestOnlyTypes.php:22 kaly/test-only-access: Fixture\TestOnlyTypes\FakeClock is restricted to test code and cannot be referenced from Fixture\TestOnlyTypes\OrderService::$clock. [Authorized test source categories: fixture, test]',
        'src/TestOnlyTypes.php:22 kaly/test-only-access: Fixture\TestOnlyTypes\FakeClock is restricted to test code and cannot be referenced from Fixture\TestOnlyTypes\OrderService::__construct(). [Authorized test source categories: fixture, test]',
        'src/TestOnlyTypes.php:26 kaly/test-only-access: Fixture\TestOnlyTypes\FakeClock is restricted to test code and cannot be referenced from Fixture\TestOnlyTypes\OrderService::clock(). [Authorized test source categories: fixture, test]',
        'src/TestOnlyTypes.php:35 kaly/test-only-access: Fixture\TestOnlyTypes\Container::replace() is restricted to test code and cannot be referenced from Fixture\TestOnlyTypes\TestDouble::replaceService(). [Authorized test source categories: fixture, test]',
    ],
    analyzeArchitecture($testOnlyPolicy, [
        'src/TestOnlyTypes.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyTypes;

            use Kaly\Mago\Attribute\TestOnly;

            final class Container
            {
                #[TestOnly]
                public function replace(string $id, object $service): void
                {
                }
            }

            #[TestOnly]
            final class FakeClock
            {
            }

            final class OrderService
            {
                public function __construct(private FakeClock $clock)
                {
                }

                public function clock(): FakeClock
                {
                    return $this->clock;
                }
            }

            #[TestOnly]
            final class TestDouble
            {
                public function replaceService(Container $container): void
                {
                    $container->replace('id', new \stdClass());
                }
            }
            PHP,
        'src/TestOnlyStructure.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyTypes;

            use Kaly\Mago\Attribute\TestOnly;

            #[TestOnly]
            interface TestClockInterface
            {
            }

            final class ProductionClock implements TestClockInterface
            {
            }
            PHP,
        'tests/Unit/ClockTest.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyTypes\Tests;

            use Fixture\TestOnlyTypes\FakeClock;

            final class ClockTest
            {
                public function run(): void
                {
                    new FakeClock();
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'test-only: inherited method and class contracts cannot be widened',
    [
        'src/TestOnlyClassUsage.php:7 kaly/test-only-access: Fixture\TestOnlyInheritance\TestClockImplementation is restricted to test code and cannot be referenced from Fixture\TestOnlyInheritance\TestClockCaller::run(). [Authorized test source categories: fixture, test]',
        'src/TestOnlyInheritance.php:22 kaly/test-only-access: Fixture\TestOnlyInheritance\Store::reset() is restricted to test code and cannot be referenced from Fixture\TestOnlyInheritance\ResetCaller::run(). [Authorized test source categories: fixture, test]',
    ],
    analyzeArchitecture($testOnlyPolicy, [
        'src/TestOnlyInheritance.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyInheritance;

            use Kaly\Mago\Attribute\TestOnly;

            interface Resettable
            {
                #[TestOnly]
                public function reset(): void;
            }

            final class Store implements Resettable
            {
                public function reset(): void
                {
                }
            }

            final class ResetCaller
            {
                public function run(Store $store): void
                {
                    $store->reset();
                }
            }
            PHP,
        'src/TestOnlyClockInterface.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyInheritance;

            use Kaly\Mago\Attribute\TestOnly;

            #[TestOnly]
            interface TestClockInterface
            {
            }
            PHP,
        'src/TestOnlyClassUsage.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyInheritance;

            final class TestClockCaller
            {
                public function run(): void
                {
                    new TestClockImplementation();
                }
            }
            PHP,
        'tests/Fixtures/TestClockImplementation.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyInheritance;

            final class TestClockImplementation implements TestClockInterface
            {
            }
            PHP,
    ]),
);

checkArchitecture('test-only: property and constant signatures keep their source files', [], analyzeArchitecture($testOnlyPolicy, [
    'src/FakeClock.php' => <<<'PHP'
        <?php

        namespace Fixture\TestOnlyMembers;

        use Kaly\Mago\Attribute\TestOnly;

        #[TestOnly]
        final class FakeClock
        {
        }
        PHP,
    'tests/Fixtures/TypedDependencies.php' => <<<'PHP'
        <?php

        namespace Fixture\TestOnlyMembers\Fixtures;

        use Fixture\TestOnlyMembers\FakeClock;

        final class TypedConstantFixture
        {
            private const ?FakeClock CLOCK = null;
        }

        final class AnonymousFixture
        {
            public function make(): object
            {
                return new class {
                    private FakeClock $clock;
                };
            }
        }
        PHP,
]));

checkArchitecture(
    'test-only: imported aliases activate all declaration kinds',
    [
        'src/AliasedTestOnly.php:28 kaly/test-only-access: Fixture\TestOnlyAlias\Container::replace() is restricted to test code and cannot be referenced from Fixture\TestOnlyAlias\ProductionCaller::run(). [Authorized test source categories: fixture, test]',
        'src/AliasedTestOnly.php:28 kaly/test-only-access: Fixture\TestOnlyAlias\FakeClock is restricted to test code and cannot be referenced from Fixture\TestOnlyAlias\ProductionCaller::run(). [Authorized test source categories: fixture, test]',
        'src/AliasedTestOnly.php:28 kaly/test-only-access: Fixture\TestOnlyAlias\make_fake_clock() is restricted to test code and cannot be referenced from Fixture\TestOnlyAlias\ProductionCaller::run(). [Authorized test source categories: fixture, test]',
    ],
    analyzeArchitecture($testOnlyPolicy, [
        'src/AliasedTestOnly.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyAlias;

            use Kaly\Mago\Attribute\TestOnly as TestOnlyAttribute;

            final class Container
            {
                #[TestOnlyAttribute]
                public function replace(string $id, object $service): void
                {
                }
            }

            #[TestOnlyAttribute]
            final class FakeClock
            {
            }

            #[TestOnlyAttribute]
            function make_fake_clock(): object
            {
                return new \stdClass();
            }

            final class ProductionCaller
            {
                public function run(Container $container): void
                {
                    $container->replace('id', new \stdClass());
                    make_fake_clock();
                    new FakeClock();
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'test-only: homonymous target symbols are rejected explicitly',
    [
        'src/CollidingSymbols.php:8 kaly/test-only-ambiguous-symbol: Fixture\TestOnlyCollision\SameName cannot be enforced as TestOnly because its name is shared by multiple symbol kinds. [Mago reference targets do not carry a symbol-kind discriminator; rename one symbol or remove TestOnly.]',
    ],
    analyzeArchitecture($testOnlyPolicy, [
        'src/CollidingSymbols.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyCollision;

            use Kaly\Mago\Attribute\TestOnly;

            #[TestOnly]
            final class SameName
            {
            }

            function SameName(): void
            {
            }

            final class FunctionCaller
            {
                public function run(): void
                {
                    SameName();
                }
            }

            final class ClassCaller
            {
                public function run(): void
                {
                    new SameName();
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'test-only: homonymous reference origins fail closed',
    [
        'tests/Helper.php:1 kaly/test-only-access: Fixture\TestOnlyOrigin\TestDouble is restricted to test code and cannot be referenced from Fixture\TestOnlyOrigin\Helper. [The reference origin is ambiguous because multiple symbol kinds share the same name. | Authorized test source categories: fixture, test]',
    ],
    analyzeArchitecture($testOnlyPolicy, [
        'src/TestDouble.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyOrigin;

            use Kaly\Mago\Attribute\TestOnly;

            #[TestOnly]
            final class TestDouble
            {
                public static function make(): void
                {
                }
            }
            PHP,
        'src/functions.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyOrigin;

            function Helper(): void
            {
                TestDouble::make();
            }
            PHP,
        'tests/Helper.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyOrigin;

            final class Helper
            {
            }
            PHP,
    ]),
);

checkArchitecture(
    'test-only: homonymous method constants reject the target explicitly',
    [
        'src/CollidingMembers.php:12 kaly/test-only-ambiguous-symbol: Fixture\TestOnlyMemberCollision\ReplacementTarget::replace() cannot be enforced as TestOnly because its name is shared by multiple symbol kinds. [Mago reference targets do not carry a symbol-kind discriminator; rename one symbol or remove TestOnly.]',
    ],
    analyzeArchitecture($testOnlyPolicy, [
        'src/CollidingMembers.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyMemberCollision;

            use Kaly\Mago\Attribute\TestOnly;

            final class ReplacementTarget
            {
                public const REPLACE = 'constant';

                #[TestOnly]
                public function replace(): void
                {
                }
            }

            final class ProductionCaller
            {
                public function run(ReplacementTarget $target): void
                {
                    $target->replace();
                }
            }
            PHP,
    ]),
);

$testOnlyStrictBoundaryPolicy = 'Kaly\\Mago\\KalyExtension::create(
    analyzerPlugins: [],
    architecture: new Kaly\\Mago\\Architecture\\ArchitecturePolicy(
        sourceCategories: [
            "test-support" => ["tests/Support/"],
            "test" => ["tests/"],
            "production" => ["src/"],
        ],
        testSourceCategories: ["test"],
    ),
)';

checkArchitecture(
    'test-only: support categories require explicit authorization',
    [
        'tests/Support/Factory.php:9 kaly/test-only-access: Fixture\TestOnlyBoundary\Container::replace() is restricted to test code and cannot be referenced from Fixture\TestOnlyBoundary\Tests\Support\Factory::replace(). [Authorized test source categories: test]',
    ],
    analyzeArchitecture($testOnlyStrictBoundaryPolicy, [
        'src/Container.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyBoundary;

            use Kaly\Mago\Attribute\TestOnly;

            final class Container
            {
                #[TestOnly]
                public function replace(string $id, object $service): void
                {
                }
            }
            PHP,
        'tests/Support/Factory.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyBoundary\Tests\Support;

            use Fixture\TestOnlyBoundary\Container;

            final class Factory
            {
                public function replace(Container $container): void
                {
                    $container->replace('id', new \stdClass());
                }
            }
            PHP,
        'tests/Unit/ContainerTest.php' => <<<'PHP'
            <?php

            namespace Fixture\TestOnlyBoundary\Tests;

            use Fixture\TestOnlyBoundary\Container;

            final class ContainerTest
            {
                public function replace(Container $container): void
                {
                    $container->replace('id', new \stdClass());
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'test-only: TestOnly and RestrictedTo compose independently',
    [
        'src/Composed.php:19 kaly/test-only-access: Fixture\ComposedTestOnly\Container::replace() is restricted to test code and cannot be referenced from Fixture\ComposedTestOnly\ProductionAuthorized::run(). [Authorized test source categories: fixture, test]',
        'tests/Unit/ComposedTest.php:9 kaly/restricted-access: Fixture\ComposedTestOnly\Container::replace() cannot be referenced from Fixture\ComposedTestOnly\Tests\TestIntruder::run(). [Authorized caller: Fixture\ComposedTestOnly\ProductionAuthorized]',
    ],
    analyzeArchitecture($testOnlyPolicy, [
        'src/Composed.php' => <<<'PHP'
            <?php

            namespace Fixture\ComposedTestOnly;

            use Kaly\Mago\Attribute\RestrictedTo;
            use Kaly\Mago\Attribute\TestOnly;

            final class Container
            {
                #[TestOnly]
                #[RestrictedTo(ProductionAuthorized::class)]
                public function replace(string $id, object $service): void
                {
                }
            }

            final class ProductionAuthorized
            {
                public function run(Container $container): void
                {
                    $container->replace('id', new \stdClass());
                }
            }
            PHP,
        'tests/Unit/ComposedTest.php' => <<<'PHP'
            <?php

            namespace Fixture\ComposedTestOnly\Tests;

            use Fixture\ComposedTestOnly\Container;

            final class TestIntruder
            {
                public function run(Container $container): void
                {
                    $container->replace('id', new \stdClass());
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'sealed: interfaces authorize exact direct implementations and open indirect branches',
    [
        'src/SealedInterface.php:20 kaly/sealed-violation: `Fixture\SealedInterface\Forbidden` may not directly implement sealed interface `Fixture\SealedInterface\Result`. [Authorized direct descendants: Fixture\SealedInterface\Success, Fixture\SealedInterface\Failure, Fixture\SealedInterface\AllowedEnum]',
        'src/SealedInterface.php:32 kaly/sealed-violation: `Fixture\SealedInterface\ForbiddenEnum` may not directly implement sealed interface `Fixture\SealedInterface\Result`. [Authorized direct descendants: Fixture\SealedInterface\Success, Fixture\SealedInterface\Failure, Fixture\SealedInterface\AllowedEnum]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/SealedInterface.php' => <<<'PHP'
            <?php

            namespace Fixture\SealedInterface;

            use Kaly\Mago\Attribute\Sealed;

            #[Sealed(Success::class, Failure::class, AllowedEnum::class)]
            interface Result
            {
            }

            final class Success implements Result
            {
            }

            abstract class Failure implements Result
            {
            }

            final class Forbidden implements Result
            {
            }

            final class IndirectFailure extends Failure
            {
            }

            enum AllowedEnum implements Result
            {
            }

            enum ForbiddenEnum implements Result
            {
            }
            PHP,
    ]),
);

checkArchitecture(
    'sealed: repeated root implementations are native direct relationships',
    [
        'src/RepeatedImplementation.php:20 kaly/sealed-violation: `Fixture\RepeatedImplementation\NetworkFailure` may not directly implement sealed interface `Fixture\RepeatedImplementation\Result`. [Authorized direct descendants: Fixture\RepeatedImplementation\Success, Fixture\RepeatedImplementation\Failure]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/RepeatedImplementation.php' => <<<'PHP'
            <?php

            namespace Fixture\RepeatedImplementation;

            use Kaly\Mago\Attribute\Sealed;

            #[Sealed(Success::class, Failure::class)]
            interface Result
            {
            }

            final class Success implements Result
            {
            }

            abstract class Failure implements Result
            {
            }

            final class NetworkFailure extends Failure implements Result
            {
            }
            PHP,
    ]),
);

checkArchitecture('sealed: resolved class aliases authorize the canonical descendant', [], analyzeArchitecture($defaultExtension, [
    'src/AliasedSealed.php' => <<<'PHP'
        <?php

        namespace Fixture\AliasedSealed;

        use Kaly\Mago\Attribute\Sealed;

        #[Sealed(SuccessAlias::class)]
        interface Result
        {
        }

        final class Success implements Result
        {
        }

        class_alias(Success::class, SuccessAlias::class);
        PHP,
]));

checkArchitecture(
    'sealed: abstract and concrete classes compose nested direct contracts',
    [
        'src/NestedSealed.php:33 kaly/sealed-violation: `Fixture\NestedSealed\OtherFailure` may not directly extend sealed class `Fixture\NestedSealed\Failure`. [Authorized direct descendants: Fixture\NestedSealed\ValidationFailure, Fixture\NestedSealed\OpenFailure]',
        'src/NestedSealed.php:46 kaly/sealed-violation: `Fixture\NestedSealed\CashPayment` may not directly extend sealed class `Fixture\NestedSealed\Payment`. [Authorized direct descendant: Fixture\NestedSealed\ConcretePayment]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/NestedSealed.php' => <<<'PHP'
            <?php

            namespace Fixture\NestedSealed;

            use Kaly\Mago\Attribute\Sealed;

            #[Sealed(Success::class, Failure::class)]
            interface Result
            {
            }

            final class Success implements Result
            {
            }

            #[Sealed(ValidationFailure::class, OpenFailure::class)]
            abstract class Failure implements Result
            {
            }

            final class ValidationFailure extends Failure
            {
            }

            abstract class OpenFailure extends Failure
            {
            }

            final class NetworkFailure extends OpenFailure
            {
            }

            final class OtherFailure extends Failure
            {
            }

            #[Sealed(ConcretePayment::class)]
            class Payment
            {
            }

            class ConcretePayment extends Payment
            {
            }

            class CashPayment extends Payment
            {
            }
            PHP,
    ]),
);

checkArchitecture(
    'sealed: interface inheritance and simultaneous contracts stay independent',
    [
        'src/SimultaneousSealed.php:16 kaly/sealed-violation: `Fixture\SimultaneousSealed\UnauthorizedChild` may not directly extend sealed interface `Fixture\SimultaneousSealed\ParentContract`. [Authorized direct descendant: Fixture\SimultaneousSealed\AuthorizedChild]',
        'src/SimultaneousSealed.php:42 kaly/sealed-violation: `Fixture\SimultaneousSealed\Both` may not directly implement sealed interface `Fixture\SimultaneousSealed\AlphaContract`. [Authorized direct descendant: Fixture\SimultaneousSealed\Alpha]',
        'src/SimultaneousSealed.php:42 kaly/sealed-violation: `Fixture\SimultaneousSealed\Both` may not directly implement sealed interface `Fixture\SimultaneousSealed\BetaContract`. [Authorized direct descendant: Fixture\SimultaneousSealed\Beta]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/SimultaneousSealed.php' => <<<'PHP'
            <?php

            namespace Fixture\SimultaneousSealed;

            use Kaly\Mago\Attribute\Sealed;

            #[Sealed(AuthorizedChild::class)]
            interface ParentContract
            {
            }

            interface AuthorizedChild extends ParentContract
            {
            }

            interface UnauthorizedChild extends ParentContract
            {
            }

            final class IndirectImplementation implements AuthorizedChild
            {
            }

            #[Sealed(Alpha::class)]
            interface AlphaContract
            {
            }

            #[Sealed(Beta::class)]
            interface BetaContract
            {
            }

            final class Alpha implements AlphaContract
            {
            }

            final class Beta implements BetaContract
            {
            }

            final class Both implements AlphaContract, BetaContract
            {
            }
            PHP,
    ]),
);

checkArchitecture(
    'sealed: anonymous implementations of closed interfaces are reported',
    [
        'src/AnonymousSealed.php:16 kaly/sealed-violation: `{anonymous-class:src/AnonymousSealed.php:16:16}` may not directly implement sealed interface `Fixture\AnonymousSealed\AnonymousResult`. [The Sealed contract permits no direct descendants.]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/AnonymousSealed.php' => <<<'PHP'
            <?php

            namespace Fixture\AnonymousSealed;

            use Kaly\Mago\Attribute\Sealed;

            #[Sealed]
            interface AnonymousResult
            {
            }

            final class AnonymousConsumer
            {
                public function make(): object
                {
                    return new class implements AnonymousResult {
                    };
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'sealed: cross-file homonyms use exact class-like identities',
    [
        'src/PackageTwo/Implementation.php:7 kaly/sealed-violation: `Fixture\CrossPackage\PackageTwo\Implementation` may not directly implement sealed interface `Fixture\CrossPackage\Contracts\ExportedResult`. [Authorized direct descendant: Fixture\CrossPackage\PackageOne\Implementation]',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/Contracts/ExportedResult.php' => <<<'PHP'
            <?php

            namespace Fixture\CrossPackage\Contracts;

            use Fixture\CrossPackage\PackageOne\Implementation;
            use Kaly\Mago\Attribute\Sealed;

            #[Sealed(Implementation::class)]
            interface ExportedResult
            {
            }
            PHP,
        'src/PackageOne/Implementation.php' => <<<'PHP'
            <?php

            namespace Fixture\CrossPackage\PackageOne;

            use Fixture\CrossPackage\Contracts\ExportedResult;

            class Implementation implements ExportedResult
            {
            }
            PHP,
        'src/PackageTwo/Implementation.php' => <<<'PHP'
            <?php

            namespace Fixture\CrossPackage\PackageTwo;

            use Fixture\CrossPackage\Contracts\ExportedResult;

            class Implementation implements ExportedResult
            {
            }
            PHP,
    ]),
);

checkArchitecture(
    'sealed: malformed, unknown, unrelated, redundant, and empty declarations are diagnosed',
    [
        'src/IndirectPermission.php:7 kaly/invalid-contract: Sealed permission `Fixture\InvalidSealed\IndirectPermission` is not a direct descendant of `Fixture\InvalidSealed\IndirectContract`.',
        'src/IndirectPermission.php:12 kaly/sealed-violation: `Fixture\InvalidSealed\DirectPermission` may not directly extend sealed interface `Fixture\InvalidSealed\IndirectContract`. [Authorized direct descendant: Fixture\InvalidSealed\IndirectPermission]',
        'src/InvalidSealed.php:7 kaly/invalid-contract: Sealed permits unknown class-like `Fixture\InvalidSealed\MissingPermission`.',
        'src/InvalidSealed.php:12 kaly/invalid-contract: Sealed permission `Fixture\InvalidSealed\UnrelatedPermission` is not a direct descendant of `Fixture\InvalidSealed\UnrelatedContract`.',
        'src/InvalidSealed.php:26 kaly/sealed-violation: `Fixture\InvalidSealed\ClosedImplementation` may not directly implement sealed interface `Fixture\InvalidSealed\ClosedContract`. [The Sealed contract permits no direct descendants.]',
        'src/InvalidSealed.php:30 kaly/invalid-contract: Sealed is redundant on final class `Fixture\InvalidSealed\AlreadyFinal` because final already prevents every descendant.',
        'src/InvalidSealed.php:35 kaly/invalid-contract: Sealed can only declare direct inheritance contracts on classes and interfaces.',
        'src/InvalidSealed.php:40 kaly/invalid-contract: Sealed can only declare direct inheritance contracts on classes and interfaces.',
        'src/InvalidSealed.php:45 kaly/invalid-contract: Sealed arguments must be positional static class strings, normally written as `ClassName::class`.',
        'src/InvalidSealed.php:50 kaly/invalid-contract: Sealed arguments must be positional static class strings, normally written as `ClassName::class`.',
    ],
    analyzeArchitecture($defaultExtension, [
        'src/InvalidSealed.php' => <<<'PHP'
            <?php

            namespace Fixture\InvalidSealed;

            use Kaly\Mago\Attribute\Sealed;

            #[Sealed(MissingPermission::class)]
            interface UnknownPermission
            {
            }

            #[Sealed(UnrelatedPermission::class)]
            interface UnrelatedContract
            {
            }

            final class UnrelatedPermission
            {
            }

            #[Sealed]
            interface ClosedContract
            {
            }

            final class ClosedImplementation implements ClosedContract
            {
            }

            #[Sealed]
            final class AlreadyFinal
            {
            }

            #[Sealed]
            trait SealedTrait
            {
            }

            #[Sealed]
            enum SealedEnum
            {
            }

            #[Sealed('Fixture\\InvalidSealed\\ClosedImplementation')]
            interface MalformedString
            {
            }

            #[Sealed(classes: ClosedImplementation::class)]
            interface MalformedNamed
            {
            }
            PHP,
        'src/IndirectPermission.php' => <<<'PHP'
            <?php

            namespace Fixture\InvalidSealed;

            use Kaly\Mago\Attribute\Sealed;

            #[Sealed(IndirectPermission::class)]
            interface IndirectContract
            {
            }

            interface DirectPermission extends IndirectContract
            {
            }

            final class IndirectPermission implements DirectPermission
            {
            }
            PHP,
    ]),
);

$buildTimePolicy = <<<'PHP'
    Kaly\Mago\KalyExtension::create(
        analyzerPlugins: [],
        architecture: new Kaly\Mago\Architecture\ArchitecturePolicy(
            buildTimeOnly: new Kaly\Mago\Architecture\BuildTimeOnlyRule(
                methods: [
                    [Fixture\BuildTime\RouteProvider::class, 'getRoutes'],
                    [Fixture\BuildTime\BaseScanner::class, 'scan'],
                    [Fixture\BuildTime\StaticScanner::class, 'scan'],
                ],
                allowedDirectories: ['src/Infrastructure/CacheWarmer', 'tests'],
                allowedFiles: ['src/Build/compile.php'],
            ),
        ),
    )
    PHP;

checkBuildTimeOnlyRejection(
    'build-time-only: an empty method list is rejected',
    static fn() => new Kaly\Mago\Architecture\BuildTimeOnlyRule(methods: []),
);
checkBuildTimeOnlyRejection(
    'build-time-only: malformed method targets are rejected',
    static fn() => new Kaly\Mago\Architecture\BuildTimeOnlyRule(methods: ['Fixture\\BuildTime\\RouteProvider']),
);
checkBuildTimeOnlyRejection(
    'build-time-only: wildcard method targets are rejected',
    static fn() => new Kaly\Mago\Architecture\BuildTimeOnlyRule(methods: [['Fixture\\BuildTime\\RouteProvider', '*']]),
);
checkBuildTimeOnlyRejection(
    'build-time-only: non-string method targets are rejected',
    static fn() => new Kaly\Mago\Architecture\BuildTimeOnlyRule(methods: [['Fixture\\BuildTime\\RouteProvider', 42]]),
);
checkBuildTimeOnlyRejection(
    'build-time-only: empty path exemptions are rejected',
    static fn() => new Kaly\Mago\Architecture\BuildTimeOnlyRule(methods: [
        [Fixture\BuildTime\RouteProvider::class, 'getRoutes'],
    ], allowedDirectories: ['']),
);

$buildTimeDeclarations = [
    'src/Routing.php' => <<<'PHP'
        <?php

        namespace Fixture\BuildTime;

        interface RouteProvider
        {
            public function getRoutes(): array;
        }

        final class Router implements RouteProvider
        {
            public function getRoutes(): array
            {
                return [];
            }
        }

        interface ExtendedRouteProvider extends RouteProvider
        {
        }

        final class IndirectRouter implements ExtendedRouteProvider
        {
            public function getRoutes(): array
            {
                return [];
            }
        }

        interface OtherProvider
        {
            public function getRoutes(): array;
        }

        final class OtherRouter implements OtherProvider
        {
            public function getRoutes(): array
            {
                return [];
            }
        }

        class BaseScanner
        {
            public function scan(): array
            {
                return [];
            }
        }

        final class ChildScanner extends BaseScanner
        {
        }

        final class StaticScanner
        {
            public static function scan(): array
            {
                return [];
            }
        }
        PHP,
];

checkArchitecture(
    'build-time-only: resolved instance, null-safe, inherited and static calls are reported',
    [
        'src/Runtime/Aliased.php:10 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
        'src/Runtime/Aliased.php:11 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
        'src/Runtime/Use.php:14 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
        'src/Runtime/Use.php:15 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
        'src/Runtime/Use.php:16 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
        'src/Runtime/Use.php:17 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
        'src/Runtime/Use.php:18 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
        'src/Runtime/Use.php:19 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
        'src/Runtime/Use.php:20 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
    ],
    analyzeArchitecture(
        $buildTimePolicy,
        $buildTimeDeclarations
        + [
            'src/Runtime/Use.php' => <<<'PHP'
                <?php

                namespace Fixture\BuildTime\Runtime;

                use Fixture\BuildTime\BaseScanner;
                use Fixture\BuildTime\ChildScanner;
                use Fixture\BuildTime\OtherProvider;
                use Fixture\BuildTime\RouteProvider;
                use Fixture\BuildTime\Router;
                use Fixture\BuildTime\StaticScanner;

                function run(RouteProvider $provider, ?RouteProvider $nullableProvider, Router $router, OtherProvider $other, string $method): void
                {
                    $provider->getRoutes();
                    $nullableProvider?->getRoutes();
                    $router->getRoutes();
                    $provider->GETROUTES();
                    (new ChildScanner())->scan();
                    (new BaseScanner())->scan();
                    StaticScanner::scan();
                    $other->getRoutes();
                    $provider->{$method}();
                    $provider->getRoutes(...);
                }
                PHP,
            'src/Runtime/Aliased.php' => <<<'PHP'
                <?php

                namespace Fixture\BuildTime\Runtime;

                use Fixture\BuildTime\Router as AliasedRouter;
                use Fixture\BuildTime\StaticScanner as AliasedStaticScanner;

                function runAliased(AliasedRouter $router): void
                {
                    $router->getRoutes();
                    AliasedStaticScanner::scan();
                }
                PHP,
        ],
    ),
);

checkArchitecture(
    'build-time-only: leading fully qualified class separators are normalized',
    [
        'src/Runtime/LeadingSeparator.php:5 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
    ],
    analyzeArchitecture(<<<'PHP'
        Kaly\Mago\KalyExtension::create(
            analyzerPlugins: [],
            architecture: new Kaly\Mago\Architecture\ArchitecturePolicy(
                buildTimeOnly: new Kaly\Mago\Architecture\BuildTimeOnlyRule(
                    methods: [['\\Fixture\\BuildTime\\StaticScanner', 'scan']],
                ),
            ),
        )
        PHP, $buildTimeDeclarations
    + [
        'src/Runtime/LeadingSeparator.php' => <<<'PHP'
            <?php

            use Fixture\BuildTime\StaticScanner;

            StaticScanner::scan();
            PHP,
    ]),
);

checkArchitecture(
    'build-time-only: union, indirect, parent and overlapping targets resolve without duplicates',
    [
        'src/Runtime/ParentCall.php:11 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
        'src/Runtime/Resolution.php:13 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
        'src/Runtime/Resolution.php:18 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
        'src/Runtime/Resolution.php:19 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
        'src/Runtime/Resolution.php:24 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
    ],
    analyzeArchitecture(<<<'PHP'
        Kaly\Mago\KalyExtension::create(
            analyzerPlugins: [],
            architecture: new Kaly\Mago\Architecture\ArchitecturePolicy(
                buildTimeOnly: new Kaly\Mago\Architecture\BuildTimeOnlyRule(methods: [
                    [Fixture\BuildTime\RouteProvider::class, 'getRoutes'],
                    [Fixture\BuildTime\Router::class, 'getRoutes'],
                    [Fixture\BuildTime\BaseScanner::class, 'scan'],
                ]),
            ),
        )
        PHP, $buildTimeDeclarations
    + [
        'src/Runtime/Resolution.php' => <<<'PHP'
            <?php

            namespace Fixture\BuildTime\Runtime;

            use Fixture\BuildTime\ExtendedRouteProvider;
            use Fixture\BuildTime\IndirectRouter;
            use Fixture\BuildTime\OtherRouter;
            use Fixture\BuildTime\RouteProvider;
            use Fixture\BuildTime\Router;

            function unionReceiver(RouteProvider|OtherRouter $provider): void
            {
                $provider->getRoutes();
            }

            function indirectReceivers(ExtendedRouteProvider $extended, IndirectRouter $indirect): void
            {
                $extended->getRoutes();
                $indirect->getRoutes();
            }

            function duplicate(Router $router): void
            {
                $router->getRoutes();
            }
            PHP,
        'src/Runtime/ParentCall.php' => <<<'PHP'
            <?php

            namespace Fixture\BuildTime\Runtime;

            use Fixture\BuildTime\BaseScanner;

            final class ParentCallingScanner extends BaseScanner
            {
                public function scanParent(): array
                {
                    return parent::scan();
                }
            }
            PHP,
    ]),
);

checkArchitecture(
    'build-time-only: file and directory exceptions are anchored at the workspace root',
    [
        'src/Build/other.php:5 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
        'src/Module/tests/Use.php:5 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
        'src/Nested/Infrastructure/CacheWarmer/warm.php:5 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
    ],
    analyzeArchitecture(
        $buildTimePolicy,
        $buildTimeDeclarations
        + [
            'src/Infrastructure/CacheWarmer/warm.php' => <<<'PHP'
                <?php

                use Fixture\BuildTime\StaticScanner;

                StaticScanner::scan();
                PHP,
            'src/Infrastructure/CacheWarmer/Nested/warm.php' => <<<'PHP'
                <?php

                use Fixture\BuildTime\StaticScanner;

                StaticScanner::scan();
                PHP,
            'src/Nested/Infrastructure/CacheWarmer/warm.php' => <<<'PHP'
                <?php

                use Fixture\BuildTime\StaticScanner;

                StaticScanner::scan();
                PHP,
            'src/Module/tests/Use.php' => <<<'PHP'
                <?php

                use Fixture\BuildTime\StaticScanner;

                StaticScanner::scan();
                PHP,
            'tests/Runtime/Use.php' => <<<'PHP'
                <?php

                use Fixture\BuildTime\StaticScanner;

                StaticScanner::scan();
                PHP,
            'src/Build/compile.php' => <<<'PHP'
                <?php

                use Fixture\BuildTime\StaticScanner;

                StaticScanner::scan();
                PHP,
            'src/Build/other.php' => <<<'PHP'
                <?php

                use Fixture\BuildTime\StaticScanner;

                StaticScanner::scan();
                PHP,
        ],
    ),
);

checkArchitecture(
    'build-time-only: receiver-specific inherited targets do not widen to the parent',
    [
        'src/Runtime/ReceiverSpecific.php:10 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
    ],
    analyzeArchitecture(<<<'PHP'
        Kaly\Mago\KalyExtension::create(
            analyzerPlugins: [],
            architecture: new Kaly\Mago\Architecture\ArchitecturePolicy(
                buildTimeOnly: new Kaly\Mago\Architecture\BuildTimeOnlyRule(
                    methods: [[Fixture\BuildTime\ChildScanner::class, 'scan']],
                ),
            ),
        )
        PHP, $buildTimeDeclarations
    + [
        'src/Runtime/ReceiverSpecific.php' => <<<'PHP'
            <?php

            namespace Fixture\BuildTime\Runtime;

            use Fixture\BuildTime\BaseScanner;
            use Fixture\BuildTime\ChildScanner;

            function scan(BaseScanner $base): void
            {
                (new ChildScanner())->scan();
                $base->scan();
            }
            PHP,
    ]),
);

checkArchitecture(
    'build-time-only: unknown configured targets are diagnosed',
    [
        'src/Routing.php:1 kaly/invalid-build-time-only-target: Build-time-only target `Fixture\BuildTime\MissingRouter::getRoutes` names an unknown class-like.',
        'src/Routing.php:1 kaly/invalid-build-time-only-target: Build-time-only target `Fixture\BuildTime\RouteProvider::missing` names an unknown method.',
    ],
    analyzeArchitecture(<<<'PHP'
        Kaly\Mago\KalyExtension::create(
            analyzerPlugins: [],
            architecture: new Kaly\Mago\Architecture\ArchitecturePolicy(
                buildTimeOnly: new Kaly\Mago\Architecture\BuildTimeOnlyRule(
                    methods: [
                        [Fixture\BuildTime\MissingRouter::class, 'getRoutes'],
                        [Fixture\BuildTime\RouteProvider::class, 'missing'],
                    ],
                ),
            ),
        )
        PHP, $buildTimeDeclarations),
);

if ($failures > 0) {
    throw new RuntimeException("{$failures} architecture corpus case(s) failed");
}

echo "Architecture corpus passed\n";
