<?php

declare(strict_types=1);

namespace Kaly\Mago;

use Kaly\Mago\Architecture\ArchitecturePlugin;
use Kaly\Mago\Architecture\ArchitecturePolicy;
use Mago\Sdk\Analyzer\Plugin;
use Mago\Sdk\Extension;
use Mago\Sdk\Linter\Rule;

final class KalyExtension
{
    /**
     * @param list<Rule> $rules Linter rules to activate; empty keeps the DI-only behavior
     * @param list<Plugin>|null $analyzerPlugins Null keeps the default kaly-di plugin
     * @param bool|ArchitecturePolicy $architecture True enables architectural contracts with the default policy
     */
    public static function create(
        array $rules = [],
        ?array $analyzerPlugins = null,
        bool|ArchitecturePolicy $architecture = false,
    ): Extension {
        $plugins = $analyzerPlugins ?? [new DiPlugin()];
        if ($architecture !== false) {
            $plugins[] = new ArchitecturePlugin($architecture === true ? new ArchitecturePolicy() : $architecture);
        }

        return new Extension(
            identifier: 'lekoala/kaly-mago',
            name: 'Kaly',
            version: '0.4.0',
            linterRules: $rules,
            analyzerPlugins: $plugins,
        );
    }
}
