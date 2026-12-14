<?php

require dirname(__DIR__) . '/vendor/autoload.php';

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create(rules: [
    new Kaly\Mago\Rule\NoImplicitClockReadRule(),
    new Kaly\Mago\Rule\TplEscapedOutputRule(),
], architecture: true)))->run();
