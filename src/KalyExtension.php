<?php

declare(strict_types=1);

namespace Kaly\Mago;

use Mago\Sdk\Analyzer\Plugin;
use Mago\Sdk\Extension;
use Mago\Sdk\Linter\Rule;

final class KalyExtension
{
    /**
     * @param list<Rule> $rules Linter rules to activate; empty keeps the DI-only behavior
     * @param list<Plugin>|null $analyzerPlugins Null keeps the default kaly-di plugin
     */
    public static function create(array $rules = [], ?array $analyzerPlugins = null): Extension
    {
        return new Extension(
            identifier: 'lekoala/kaly-mago',
            name: 'Kaly',
            version: '0.2.0',
            linterRules: $rules,
            analyzerPlugins: $analyzerPlugins ?? [new DiPlugin()],
        );
    }
}
