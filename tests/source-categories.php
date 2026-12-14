<?php

declare(strict_types=1);

/**
 * Pure source-category matching proofs for blocking architectural policies.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * @param array<string, list<string>> $categories
 */
function checkSourceCategory(string $name, ?string $expected, string $path, array $categories): void
{
    $actual = Kaly\Mago\Architecture\SourceCategoryResolver::categoryForPath($path, $categories);
    if ($actual !== $expected) {
        throw new RuntimeException("{$name}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$categoryFixture = [
    'fixture' => ['tests/Fixtures/'],
    'test' => ['tests/'],
    'production' => ['src/'],
];
checkSourceCategory('plain category prefixes require a segment boundary', null, 'testsupport/Factory.php', ['test' => ['tests']]);
checkSourceCategory('plain category prefixes match their directory', 'test', 'tests/Factory.php', ['test' => ['tests']]);
checkSourceCategory('windows directory separators are normalized', 'test', 'tests\\Unit\\Factory.php', ['test' => ['tests/']]);
checkSourceCategory('the first overlapping category wins', 'fixture', 'tests/Fixtures/Clock.php', $categoryFixture);
checkSourceCategory('a broader earlier category wins first', 'test', 'tests/Fixtures/Clock.php', array_reverse($categoryFixture, true));
checkSourceCategory('glob categories use native glob semantics', 'fixture', 'tests/Unit/FakeClockTest.php', ['fixture' => [
    'tests/*Test.php',
]]);
checkSourceCategory('unmatched files remain outside a category named unclassified', null, 'src/Factory.php', ['unclassified' => [
    'tests/Unclassified/',
]]);

echo "Source category corpus passed\n";
