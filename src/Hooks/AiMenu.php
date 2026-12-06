<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Hooks;

use App\Models\User;
use LibreNMS\Plugins\Ai\AiServiceProvider;
use LibreNMS\Plugins\Ai\Services\SettingsStore;

final class AiMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu-ai';

    public function authorize(User $user): bool
    {
        return AiServiceProvider::isEnabled() && auth()->user() !== null;
    }

    public function data(): array
    {
        $cfg = SettingsStore::all();

        return [
            'navbar_button' => (bool) ($cfg['navbar_button'] ?? true),
            'is_configured' => SettingsStore::isConfigured(),
            'llm_model' => (string) ($cfg['llm_model'] ?? ''),
            'is_admin' => auth()->user()?->can('manage', \App\Models\Plugin::class) ?? (auth()->user()?->isAdmin() ?? false),
        ];
    }
}
