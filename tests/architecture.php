<?php

declare(strict_types=1);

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
        'src/Account.php:20 kaly/restricted-access: Fixture\Account\Account::replaceEmail() cannot be used from Fixture\Account\Account. [Authorized caller: Fixture\Account\ChangeAccountEmail]',
        'src/Account.php:36 kaly/restricted-access: Fixture\Account\Account::replaceEmail() cannot be used from Fixture\Account\ImportAccounts. [Authorized caller: Fixture\Account\ChangeAccountEmail]',
    ],
    analyzeArchitecture($defaultExtension, $mutationOwnership),
);

checkArchitecture(
    'restricted-to: unrelated homonymous methods and explicit self authorization',
    [
        'src/SelfAccess.php:24 kaly/restricted-access: Fixture\SelfAccess\Target::mutate() cannot be used from Fixture\SelfAccess\Intruder. [Authorized caller: Fixture\SelfAccess\Target]',
        'src/SelfAccess.php:42 kaly/restricted-access: Fixture\SelfAccess\StaticTarget::create() cannot be used from Fixture\SelfAccess\StaticTarget. [Authorized caller: Fixture\SelfAccess\Owner]',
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
    'restricted-to: constructors, static methods, closures and first-class callables',
    [
        'src/Calls.php:24 kaly/restricted-access: Fixture\Calls\Document::__construct() cannot be used from Fixture\Calls\DirectFactory. [Authorized caller: Fixture\Calls\DocumentFactory]',
        'src/Calls.php:57 kaly/restricted-access: Fixture\Calls\Token::create() cannot be used from Fixture\Calls\StaticIntruder. [Authorized caller: Fixture\Calls\StaticOwner]',
        'src/Calls.php:73 kaly/restricted-access: Fixture\Calls\Document::seal() cannot be referenced from Fixture\Calls\CallableIntruder. [Authorized caller: Fixture\Calls\CallableOwner]',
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
        'src/PrivateDirect.php:16 kaly/restricted-access: Fixture\PrivateDirect\Service::execute() cannot be used from Fixture\PrivateDirect\Service. [Authorized caller: Fixture\PrivateDirect\Collaborator]',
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
    'restricted-to: private parent scope selects the parent method on child receivers',
    [
        'src/PrivateScope.php:16 kaly/restricted-access: Fixture\PrivateScope\ParentService::execute() cannot be used from Fixture\PrivateScope\ParentService. [Authorized caller: Fixture\PrivateScope\Owner]',
    ],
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
        'src/StaticPrivateScope.php:16 kaly/restricted-access: Fixture\StaticPrivateScope\ChildService::execute() cannot be used from Fixture\StaticPrivateScope\ParentService. [Authorized caller: Fixture\StaticPrivateScope\ChildCollaborator]',
        'src/StaticPrivateScope.php:17 kaly/restricted-access: Fixture\StaticPrivateScope\ChildService::execute() cannot be referenced from Fixture\StaticPrivateScope\ParentService. [Authorized caller: Fixture\StaticPrivateScope\ChildCollaborator]',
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
        'src/InheritedStaticPrivateScope.php:16 kaly/restricted-access: Fixture\InheritedStaticPrivateScope\ParentService::execute() cannot be used from Fixture\InheritedStaticPrivateScope\ParentService. [Authorized caller: Fixture\InheritedStaticPrivateScope\ParentCollaborator]',
        'src/InheritedStaticPrivateScope.php:17 kaly/restricted-access: Fixture\InheritedStaticPrivateScope\ParentService::execute() cannot be referenced from Fixture\InheritedStaticPrivateScope\ParentService. [Authorized caller: Fixture\InheritedStaticPrivateScope\ParentCollaborator]',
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
        'src/Intersection.php:33 kaly/restricted-access: Fixture\Intersection\RestrictedBoundary::act() cannot be used from Fixture\Intersection\Intruder. [Authorized caller: Fixture\Intersection\Owner]',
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

checkArchitecture('restricted-to: array callables are outside the documented static perimeter', [], analyzeArchitecture($defaultExtension, [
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
]));

checkArchitecture(
    'restricted-to: parent calls in anonymous classes are not dropped',
    [
        'src/AnonymousParent.php:26 kaly/restricted-access: Fixture\AnonymousParent\Document::seal() cannot be used from <no class>. [Authorized caller: Fixture\AnonymousParent\Owner]',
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
        'src/AnonymousConstructor.php:40 kaly/restricted-access: Fixture\AnonymousConstructor\OuterParent::outerSeed() cannot be used from Fixture\AnonymousConstructor\Outer. [Authorized caller: Fixture\AnonymousConstructor\Owner]',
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
        'src/Anonymous.php:26 kaly/restricted-access: Fixture\AnonymousAccess\Document::seal() cannot be used from <no class>. [Authorized caller: Fixture\AnonymousAccess\Owner]',
        'src/Anonymous.php:37 kaly/restricted-access: Fixture\AnonymousAccess\Document::seal() cannot be used from Fixture\AnonymousAccess\Intruder. [Authorized caller: Fixture\AnonymousAccess\Owner]',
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
        'src/InheritanceIntersection.php:25 kaly/restricted-access: Fixture\InheritanceIntersection\Account::run() cannot be used from Fixture\InheritanceIntersection\Owner. [The effective contract authorizes no PHP caller.]',
        'src/InheritanceIntersection.php:33 kaly/restricted-access: Fixture\InheritanceIntersection\Account::run() cannot be used from Fixture\InheritanceIntersection\Importer. [The effective contract authorizes no PHP caller.]',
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
    'restricted-to: trait aliases preserve the implementation contract',
    [
        'src/TraitAlias.php:30 kaly/restricted-access: Fixture\TraitAlias\Document::sealInternal() cannot be used from Fixture\TraitAlias\Intruder. [Authorized caller: Fixture\TraitAlias\Owner]',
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
        'src/Traits.php:27 kaly/restricted-access: Fixture\TraitAccess\Document::seal() cannot be used from Fixture\TraitAccess\IntruderTrait. [Authorized caller: Fixture\TraitAccess\SealDocument]',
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
        'src/Inheritance.php:28 kaly/restricted-access: Fixture\Inheritance\Account::replaceEmail() cannot be used from Fixture\Inheritance\Importer. [Authorized caller: Fixture\Inheritance\ChangeAccountEmail]',
        'src/Inheritance.php:29 kaly/restricted-access: Fixture\Inheritance\MutableAccount::replaceEmail() cannot be used from Fixture\Inheritance\Importer. [Authorized caller: Fixture\Inheritance\ChangeAccountEmail]',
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
    'restricted-to: inherited contracts apply across file boundaries',
    [
        'src/ImportAccounts.php:9 kaly/restricted-access: Fixture\CrossFile\Account::replaceEmail() cannot be used from Fixture\CrossFile\ImportAccounts. [Authorized caller: Fixture\CrossFile\ChangeAccountEmail]',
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
        'src/Empty.php:16 kaly/restricted-access: Fixture\EmptyAccess\EntryPoint::handle() cannot be used from Fixture\EmptyAccess\EntryPoint. [The effective contract authorizes no PHP caller.]',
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
        'src/External.php:24 kaly/restricted-access: Fixture\External\Gateway::send() cannot be used from Fixture\External\Reporter. [Authorized caller: Fixture\External\WebhookDelivery | Reason: Network access is owned by webhook delivery.]',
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
        'src/Intersection.php:16 kaly/restricted-access: Fixture\Intersection\Account::replaceEmail() cannot be used from Fixture\Intersection\Account. [The effective contract authorizes no PHP caller.]',
        'src/Intersection.php:24 kaly/restricted-access: Fixture\Intersection\Account::replaceEmail() cannot be used from Fixture\Intersection\ChangeAccountEmail. [The effective contract authorizes no PHP caller.]',
        'src/Intersection.php:32 kaly/restricted-access: Fixture\Intersection\Account::replaceEmail() cannot be used from Fixture\Intersection\Importer. [The effective contract authorizes no PHP caller.]',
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
        'src/ExternalInheritance.php:29 kaly/restricted-access: Fixture\ExternalInheritance\Gateway::send() cannot be used from Fixture\ExternalInheritance\Intruder. [Authorized caller: Fixture\ExternalInheritance\Client]',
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
        'src/MultipleExternal.php:24 kaly/restricted-access: Fixture\MultipleExternal\Gateway::send() cannot be used from Fixture\MultipleExternal\Importer. [Authorized caller: Fixture\MultipleExternal\Owner]',
        'src/MultipleExternal.php:32 kaly/restricted-access: Fixture\MultipleExternal\Gateway::send() cannot be used from Fixture\MultipleExternal\Reporter. [Authorized caller: Fixture\MultipleExternal\Owner]',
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

checkArchitecture(
    'restricted-call: external private parent contracts preserve PHP private scope',
    [
        'src/ExternalPrivate.php:13 kaly/restricted-access: Fixture\ExternalPrivate\ParentService::execute() cannot be used from Fixture\ExternalPrivate\ParentService. [Authorized caller: Fixture\ExternalPrivate\Owner]',
    ],
    analyzeArchitecture(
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
    ),
);

checkArchitecture(
    'restricted-call: external trait contracts apply to aliases without affecting homonyms',
    [
        'src/ExternalTraitAlias.php:27 kaly/restricted-access: Fixture\ExternalTraitAlias\Document::sealInternal() cannot be used from Fixture\ExternalTraitAlias\Intruder. [Authorized caller: Fixture\ExternalTraitAlias\Owner]',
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

if ($failures > 0) {
    throw new RuntimeException("{$failures} architecture corpus case(s) failed");
}

echo "Architecture corpus passed\n";
