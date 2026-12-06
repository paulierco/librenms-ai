<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Hooks;

use App\Models\Port;
use App\Models\User;
use App\Plugins\Hooks\PortTabHook;
use LibreNMS\Plugins\Ai\Services\SettingsStore;

/**
 * Native LibreNMS Port-Page "AI" Tab (via PortTabHook).
 * Appears on every port page with 1-click port diagnostics, RRD graphs,
 * NAC/FDB client lookup, and Oxidized interface config inspection.
 */
final class AiPortTab extends PortTabHook
{
    public $view = 'port.tab';

    public function authorize(User $user, Port $port): bool
    {
        return SettingsStore::canUserUseAi($user);
    }

    /**
     * @return array<string, mixed>
     */
    public function data(Port $port): array
    {
        $user = auth()->user();

        return [
            'title' => 'AI',
            'port' => $port,
            'device' => $port->device,
            'isConfigured' => SettingsStore::isConfigured(),
            'isAdmin' => SettingsStore::isAdminUser($user),
            'modelChoices' => SettingsStore::availableModelChoices(),
        ];
    }
}
