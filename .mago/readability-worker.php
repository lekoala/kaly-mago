<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::createReadability()))->run();
