<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Hooks;

use App\Models\User;
use LibreNMS\Plugins\Ai\AiServiceProvider;
use LibreNMS\Plugins\Ai\Services\SettingsStore;

final class AiSettingsMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu-ai-settings';

    public function authorize(User $user): bool
    {
        return AiServiceProvider::isEnabled() && SettingsStore::isAdminUser($user);
    }

    public function data(): array
    {
        return [];
    }
}
