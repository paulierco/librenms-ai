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
        return AiServiceProvider::isEnabled() && SettingsStore::canUserUseAi($user);
    }

    public function data(): array
    {
        $cfg = SettingsStore::all();
        $user = auth()->user();
        $userId = 0;
        if ($user !== null) {
            $userId = isset($user->user_id) ? (int) $user->user_id : (int) ($user->getAuthIdentifier() ?? 0);
        }

        return [
            'navbar_button' => (bool) ($cfg['navbar_button'] ?? true),
            'is_configured' => SettingsStore::isConfigured(),
            'llm_model' => (string) ($cfg['llm_model'] ?? ''),
            'is_admin' => SettingsStore::isAdminUser($user),
            'user_id' => $userId,
            'model_choices' => SettingsStore::availableModelChoices(),
            'runbooks' => SettingsStore::allRunbooks(),
        ];
    }
}
