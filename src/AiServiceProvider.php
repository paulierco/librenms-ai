<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai;

use App\View\Components\Device\PageTabs;
use Illuminate\Support\ServiceProvider;
use LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook;
use LibreNMS\Interfaces\Plugins\Hooks\PortTabHook;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Ai\Console\AskAiCommand;
use LibreNMS\Plugins\Ai\Console\IndexManualsCommand;
use LibreNMS\Plugins\Ai\Console\RunDigestCommand;
use LibreNMS\Plugins\Ai\Console\RunInvestigationsCommand;
use LibreNMS\Plugins\Ai\Console\RunSchedulesCommand;
use LibreNMS\Plugins\Ai\Console\SecurityReportCommand;
use LibreNMS\Plugins\Ai\Console\TriageAlertCommand;
use LibreNMS\Plugins\Ai\Console\WatchAlertsCommand;
use LibreNMS\Plugins\Ai\Hooks\AiMenu;
use LibreNMS\Plugins\Ai\Hooks\AiPortTab;
use LibreNMS\Plugins\Ai\Hooks\AiSettingsMenu;
use LibreNMS\Plugins\Ai\Services\SettingsStore;
use LibreNMS\Plugins\Ai\Tabs\AiTab;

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

        if ($this->app->runningInConsole()) {
            $this->commands([
                AskAiCommand::class,
                IndexManualsCommand::class,
                RunDigestCommand::class,
                RunInvestigationsCommand::class,
                RunSchedulesCommand::class,
                SecurityReportCommand::class,
                TriageAlertCommand::class,
                WatchAlertsCommand::class,
            ]);
        }

        if ((bool) SettingsStore::get('device_tab', true) && class_exists(PageTabs::class) && $plugins->pluginEnabled(self::NAME)) {
            self::registerDeviceTab();
        }

        if (class_exists(\App\Plugins\Hooks\MenuEntryHook::class) && interface_exists(MenuEntryHook::class)) {
            $plugins->publishHook(self::NAME, MenuEntryHook::class, AiMenu::class);
            $plugins->publishHook(self::NAME, MenuEntryHook::class, AiSettingsMenu::class);
        }

        if (class_exists(\App\Plugins\Hooks\PortTabHook::class) && interface_exists(PortTabHook::class)) {
            $plugins->publishHook(self::NAME, PortTabHook::class, AiPortTab::class);
        }
    }

    /** Insert the AI tab immediately before Notes in LibreNMS 26.x. */
    public static function registerDeviceTab(): void
    {
        if (! property_exists(PageTabs::class, 'tabsClasses')) {
            return;
        }
        $tabs = PageTabs::$tabsClasses;
        if (isset($tabs['ai'])) {
            return;
        }
        $updated = [];
        $inserted = false;
        foreach ($tabs as $slug => $controller) {
            if ($slug === 'notes') {
                $updated['ai'] = AiTab::class;
                $inserted = true;
            }
            $updated[$slug] = $controller;
        }
        if (! $inserted) {
            $updated['ai'] = AiTab::class;
        }
        PageTabs::$tabsClasses = $updated;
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
