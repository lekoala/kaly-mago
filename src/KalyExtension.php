<?php

declare(strict_types=1);

namespace Kaly\Mago;

use Kaly\Mago\Architecture\ArchitecturePlugin;
use Kaly\Mago\Architecture\ArchitecturePolicy;
use Kaly\Mago\Internal\CompositeAnalyzerPlugin;
use Kaly\Mago\Lifecycle\FixtureScopeRule;
use Kaly\Mago\Rule\AmbiguousMidnightBoundaryRule;
use Kaly\Mago\Rule\ArtificialDayEndRule;
use Kaly\Mago\Rule\CivilDayDurationComparisonRule;
use Kaly\Mago\Rule\ComplexConditionRule;
use Kaly\Mago\Rule\HiddenMutationRule;
use Kaly\Mago\Rule\NoImplicitSqlClockReadRule;
use Mago\Sdk\Analyzer\Plugin;
use Mago\Sdk\Extension;
use Mago\Sdk\Linter\Rule;

final class KalyExtension
{
    private const string VERSION = '0.6.0';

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
        $plugins = [];
        $lifecycleHooks = [];
        foreach ($analyzerPlugins ?? [new DiPlugin()] as $plugin) {
            if ($architecture !== false && ($plugin instanceof FixtureScopeRule || $plugin instanceof NoImplicitSqlClockReadRule)) {
                $lifecycleHooks[] = $plugin;
                continue;
            }
            $plugins[] = $plugin;
        }
        if ($architecture !== false) {
            $plugins[] = new ArchitecturePlugin($architecture === true ? new ArchitecturePolicy() : $architecture, $lifecycleHooks);
        }

        return new Extension(
            identifier: 'lekoala/kaly-mago',
            name: 'Kaly',
            version: self::VERSION,
            linterRules: $rules,
            analyzerPlugins: self::mergeSharedPluginIdentifiers($plugins),
        );
    }

    /**
     * Creates the independently registered readability extension. Its distinct
     * identifier lets it coexist with the ordinary `lekoala/kaly-mago` worker.
     *
     * @param list<Rule>|null $rules Null uses the default readability diagnostics
     */
    public static function createReadability(?array $rules = null): Extension
    {
        return new Extension(
            identifier: 'lekoala/kaly-mago-readability',
            name: 'Kaly readability',
            version: self::VERSION,
            linterRules: $rules ?? [
                new ComplexConditionRule(),
                new HiddenMutationRule(),
                new CivilDayDurationComparisonRule(),
                new ArtificialDayEndRule(),
                new AmbiguousMidnightBoundaryRule(),
            ],
        );
    }

    /**
     * @param list<Plugin> $plugins
     * @return list<Plugin>
     */
    private static function mergeSharedPluginIdentifiers(array $plugins): array
    {
        $groups = [];
        foreach ($plugins as $plugin) {
            $groups[strtolower($plugin->getDefinition()->identifier)][] = $plugin;
        }

        $merged = [];
        foreach ($groups as $group) {
            $merged[] = count($group) === 1 ? $group[0] : new CompositeAnalyzerPlugin($group);
        }

        return $merged;
    }
}
