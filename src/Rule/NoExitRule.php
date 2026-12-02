<?php

declare(strict_types=1);

namespace Kaly\Mago\Rule;

use Kaly\Mago\Internal\SourcePath;
use Mago\Sdk\Linter\LintContext;
use Mago\Sdk\Linter\Rule;
use Mago\Sdk\Linter\RuleDefinition;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\Syntax\NodeKind;

/**
 * `exit` and `die` end the surrounding process with their own status.
 *
 * In a test process, that can report green after a failure. In a web or worker
 * process, it bypasses the runtime's shutdown path. Only explicit process
 * boundaries may do it: a test bootstrap, a CLI entry point, or a script with
 * a shebang that owns its process.
 *
 * Files and directories are configured separately. Paths are anchored at the
 * workspace root, so a `bin` directory does not legitimize `src/Module/bin`.
 */
final class NoExitRule implements Rule
{
    public const string CODE = 'kaly/no-exit';

    /**
     * @param list<string> $allowedFiles Exact files that own their process
     * @param list<string> $allowedDirectories Directories that own their process
     * @param bool $allowShebang Whether a shebang script owns its process
     */
    public function __construct(
        private readonly array $allowedFiles = ['tests/bootstrap.php'],
        private readonly array $allowedDirectories = ['bin'],
        private readonly bool $allowShebang = true,
    ) {}

    public function getDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            code: self::CODE,
            name: 'No exit',
            description: 'Flags exit/die constructs outside configured process boundaries.',
            defaultLevel: Level::Warning,
            defaultEnabled: true,
            targets: [NodeKind::ExitConstruct, NodeKind::DieConstruct],
        );
    }

    public function lint(LintContext $context): void
    {
        $path = SourcePath::normalize($context->file->path);
        foreach ($this->allowedFiles as $file) {
            if (SourcePath::isFile($path, $file)) {
                return;
            }
        }
        foreach ($this->allowedDirectories as $directory) {
            if (SourcePath::isInDirectory($path, $directory)) {
                return;
            }
        }

        if ($this->allowShebang && str_starts_with($context->file->contents, '#!')) {
            return;
        }

        $context->report(Issue::new('exit/die ends the surrounding process with its own status.', $context->node->span)->withHelp(
            'Return or throw instead; only a configured process boundary may exit.',
        ));
    }
}
