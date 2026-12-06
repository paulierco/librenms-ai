<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai;

use Illuminate\Support\ServiceProvider;
use LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Ai\Hooks\AiMenu;
use LibreNMS\Plugins\Ai\Hooks\AiSettingsMenu;

final class AiServiceProvider extends ServiceProvider
{
    public const NAME = 'ai';
    public const CONFIG_KEY = 'ai_plugin';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ai_plugin.php', self::CONFIG_KEY);
    }

    public function boot(PluginManagerInterface $plugins): void
    {
        // Register both the plugin name ('ai', required by LibreNMS MenuEntryHook)
        // and the config key ('ai_plugin', used by controllers).
        $this->loadViewsFrom(__DIR__.'/../resources/views', self::NAME);
        $this->loadViewsFrom(__DIR__.'/../resources/views', self::CONFIG_KEY);
        $this->app['view']->addLocation(__DIR__.'/../resources/views');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        if (class_exists(\App\Plugins\Hooks\MenuEntryHook::class) && interface_exists(MenuEntryHook::class)) {
            $plugins->publishHook(self::NAME, MenuEntryHook::class, AiMenu::class);
            $plugins->publishHook(self::NAME, MenuEntryHook::class, AiSettingsMenu::class);
        }
    }

    public static function isEnabled(?PluginManagerInterface $plugins = null): bool
    {
        if ($plugins !== null) {
            return $plugins->pluginEnabled(self::NAME);
        }
        if (class_exists(\Illuminate\Container\Container::class) && interface_exists(PluginManagerInterface::class)) {
            $container = \Illuminate\Container\Container::getInstance();
            if ($container->bound(PluginManagerInterface::class)) {
                return $container->make(PluginManagerInterface::class)->pluginEnabled(self::NAME);
            }
        }

        return true;
    }
}
