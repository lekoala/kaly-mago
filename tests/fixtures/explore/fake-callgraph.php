#!/usr/bin/env php
<?php

declare(strict_types=1);

$root = getcwd();
if (!is_string($root)) {
    exit(1);
}

$counterFile = sys_get_temp_dir() . '/kaly-mago-fake-callgraph-' . md5($root);
$count = is_file($counterFile) ? (int) file_get_contents($counterFile) : 0;
file_put_contents($counterFile, (string) ($count + 1));

$rows = [
    [
        'file' => $root . '/src/Booking/BookingService.php',
        'calls' => [
            [
                'container' => 'BookingService',
                'caller' => 'confirm',
                'line' => 28,
                'type' => 'method_call',
                'target' => 'isAvailable',
                'resolved' => 'Fixture\\Availability\\AvailabilityService::isAvailable',
            ],
            [
                'container' => 'BookingService',
                'caller' => 'confirm',
                'line' => 33,
                'type' => 'method_call',
                'target' => 'save',
                'resolved' => 'Fixture\\Booking\\BookingRepository::save',
            ],
            [
                'container' => 'BookingService',
                'caller' => 'confirm',
                'line' => 34,
                'type' => 'method_call',
                'target' => 'planFor',
                'resolved' => 'Fixture\\Notification\\ReminderPlanner::planFor',
            ],
        ],
    ],
    [
        'file' => $root . '/src/Booking/BookingController.php',
        'calls' => [
            [
                'container' => 'BookingController',
                'caller' => 'confirm',
                'line' => 20,
                'type' => 'method_call',
                'target' => 'confirm',
                'resolved' => 'Fixture\\Booking\\BookingService::confirm',
            ],
        ],
    ],
    [
        'file' => $root . '/tests/Booking/GenericMethodNameTest.php',
        'calls' => [
            [
                'container' => 'GenericMethodNameTest',
                'caller' => 'test_a_generic_helper_name_is_not_strong_evidence',
                'line' => 11,
                'type' => 'method_call',
                'target' => 'confirm',
                'resolved' => null,
            ],
        ],
    ],
];

foreach ($rows as $row) {
    echo json_encode($row, JSON_THROW_ON_ERROR), "\n";
}
