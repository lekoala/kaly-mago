<?php

declare(strict_types=1);

namespace Fixture\Booking;

// This fixture deliberately has a top-level side effect. The explorer must
// read it as source text and must never include or execute it.
file_put_contents(dirname(__DIR__, 2) . '/executed-marker', 'executed');

final class UnreadSourceProbe {}
