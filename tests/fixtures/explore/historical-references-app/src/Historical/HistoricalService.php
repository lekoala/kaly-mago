<?php

declare(strict_types=1);

namespace Fixture\Historical;

/** Class decision MY-100, repeated as MY-100. */
final class HistoricalService
{
    // ADR-7 explains this class-level inline decision.
    public const IGNORED = 'MY-300 ZZ-20 GH-30';

    // Leading method decision MY-199.
    /**
     * Confirm uses issue MY-200.
     * pr MY-400 is ambiguous and ignored.
     * Pull request MY-401 is also ignored.
     */
    public function confirm(): void
    {
        // Inline decision MY-201, repeated as MY-201.
        $ignored = 'MY-300';

        // Later decisions MY-601 MY-602 MY-603 MY-604 MY-605 MY-606.
    } // MY-998 is a trailing note outside either method body.

    public function cancel(): void
    {
        // Sibling decision MY-999.
    }
}
