<?php

declare(strict_types=1);

namespace Kaly\Mago\Rule;

use Kaly\Mago\Internal\ClassLikeOwner;
use Kaly\Mago\Internal\PropertyDeclarationSyntax;
use Kaly\Mago\Internal\PropertyNamePolicy;
use Kaly\Mago\Internal\SourcePath;
use Mago\Sdk\Linter\LintContext;
use Mago\Sdk\Linter\Rule;
use Mago\Sdk\Linter\RuleDefinition;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\Syntax\NodeKind;

/**
 * Enforces a consumer-owned property declaration naming policy.
 *
 * The rule knows nothing about persistence, ORM mapping or domain intent. It
 * reports direct declarations whose exact property name is configured as
 * disallowed, including promoted properties, unless that declaring
 * class-like/property pair is explicitly allowlisted. PHP class-like names are
 * matched case-insensitively; property names remain case-sensitive. Class-like
 * targets are part of the subscription because linter snapshots expose ancestors
 * only when a rule also targets those ancestor kinds.
 *
 * Registering the object supplies the consumer-owned policy but does not enable
 * the lint rule by default; enable `kaly/disallowed-property-name` explicitly
 * in the consumer's Mago configuration (or select it with `--only`).
 */
final class DisallowedPropertyNamesRule implements Rule
{
    public const string CODE = 'kaly/disallowed-property-name';

    private readonly PropertyNamePolicy $policy;

    /**
     * @param list<string> $sourceRoots Roots whose declarations follow this policy
     * @param array<string, string> $properties Exact property name => actionable explanation
     * @param list<string> $allowedProperties Declaring identities such as `App\Document::$updatedAt`
     */
    public function __construct(
        private readonly array $sourceRoots = ['src', 'modules'],
        array $properties = [],
        array $allowedProperties = [],
    ) {
        $this->policy = new PropertyNamePolicy($properties, $allowedProperties);
    }

    public function getDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            code: self::CODE,
            name: 'Disallowed property names',
            description: 'Flags configured property declaration names within configured source roots.',
            defaultLevel: Level::Warning,
            defaultEnabled: false,
            targets: [
                NodeKind::PropertyItem,
                NodeKind::FunctionLikeParameter,
                NodeKind::Class_,
                NodeKind::Trait,
                NodeKind::Interface,
                NodeKind::AnonymousClass,
            ],
        );
    }

    public function lint(LintContext $context): void
    {
        if ($this->policy->isEmpty() || !$this->inScope(SourcePath::normalize($context->file->path))) {
            return;
        }

        $variable = PropertyDeclarationSyntax::variable($context->file, $context->node);
        if ($variable === null) {
            return;
        }

        $text = $context->file->getText($variable);
        if (!str_starts_with($text, '$')) {
            return;
        }
        $property = substr($text, 1);
        $explanation = $this->policy->explanation($property);
        if ($explanation === null) {
            return;
        }

        $owner = ClassLikeOwner::at($context->file, $context->node);
        if ($owner === null || $this->policy->allows($owner['name'], $property)) {
            return;
        }

        $context->report(Issue::new(
            "Property {$owner['label']}::\${$property} is disallowed by project policy. {$explanation}",
            $variable->span,
        )->withHelp('Use a name that expresses the intended meaning, or add an explicit exception to the consumer-owned policy.'));
    }

    private function inScope(string $path): bool
    {
        foreach ($this->sourceRoots as $root) {
            if (SourcePath::relative($path, $root) !== null) {
                return true;
            }
        }

        return false;
    }
}
