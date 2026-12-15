<?php

declare(strict_types=1);

namespace Kaly\Mago\Internal;

use InvalidArgumentException;
use Mago\Sdk\Analyzer\Plugin;
use Mago\Sdk\Analyzer\PluginDefinition;
use Mago\Sdk\Analyzer\PluginRegistry;

/**
 * Presents same-identifier analyzer plugins as the single registration Mago accepts.
 *
 * @internal
 */
final class CompositeAnalyzerPlugin implements Plugin
{
    /** @var non-empty-list<Plugin> */
    private readonly array $plugins;

    /** @param non-empty-list<Plugin> $plugins */
    public function __construct(array $plugins)
    {
        if ($plugins === []) {
            throw new InvalidArgumentException('A composite analyzer plugin requires at least one plugin');
        }

        $identifier = strtolower($plugins[0]->getDefinition()->identifier);
        foreach ($plugins as $plugin) {
            if (strtolower($plugin->getDefinition()->identifier) !== $identifier) {
                throw new InvalidArgumentException('A composite analyzer plugin requires one shared plugin identifier');
            }
        }

        $this->plugins = $plugins;
    }

    public function getDefinition(): PluginDefinition
    {
        return $this->plugins[0]->getDefinition();
    }

    public function register(PluginRegistry $registry): void
    {
        foreach ($this->plugins as $plugin) {
            $plugin->register($registry);
        }
    }
}
