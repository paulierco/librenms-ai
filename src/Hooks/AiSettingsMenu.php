<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Hooks;

use App\Models\User;
use LibreNMS\Plugins\Ai\AiServiceProvider;

final class AiSettingsMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu-ai-settings';

    public function authorize(User $user): bool
    {
        if (! AiServiceProvider::isEnabled()) {
            return false;
        }

        return (method_exists($user, 'isAdmin') && $user->isAdmin())
            || (method_exists($user, 'hasGlobalAdmin') && $user->hasGlobalAdmin());
    }

    public function data(): array
    {
        return [];
    }
}
