<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create(
    rules: [
        new Kaly\Mago\Rule\ComplexConditionRule(),
        new Kaly\Mago\Rule\HiddenMutationRule(),
    ],
    analyzerPlugins: [],
)))->run();
