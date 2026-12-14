<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\Analyzer\Metadata\MemberIdentifier;
use Mago\Sdk\Analyzer\ReferenceKind;
use Mago\Sdk\SourceLocation;

/**
 * One native declaration marked as test-only.
 *
 * @internal
 */
final class TestOnlyTarget
{
    /**
     * @param 'class'|'function'|'method' $kind
     */
    public function __construct(
        public readonly string|MemberIdentifier $symbol,
        public readonly string $label,
        public readonly string $kind,
        public readonly ?SourceLocation $location,
        public readonly bool $ambiguousSymbol = false,
    ) {}

    public function isEnforcedReferenceKind(ReferenceKind $kind): bool
    {
        if ($this->kind === 'class') {
            return $kind === ReferenceKind::Body || $kind === ReferenceKind::Signature;
        }

        return $kind === ReferenceKind::Body;
    }
}
