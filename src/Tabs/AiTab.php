<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Tabs;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Interfaces\UI\DeviceTab;
use LibreNMS\Plugins\Ai\AiServiceProvider;
use LibreNMS\Plugins\Ai\Services\PluginBridgeManager;
use LibreNMS\Plugins\Ai\Services\SettingsStore;

final class AiTab implements DeviceTab
{
    public function visible(Device $device): bool
    {
        return AiServiceProvider::isEnabled()
            && (bool) SettingsStore::get('device_tab', true)
            && SettingsStore::canUserUseAi(auth()->user())
            && Gate::allows('view', $device);
    }

    public function slug(): string
    {
        return 'ai';
    }

    public function icon(): string
    {
        return 'fa-magic';
    }

    public function name(): string
    {
        return 'AI';
    }

    /**
     * @return array<string, mixed>
     */
    public function data(Device $device, Request $request): array
    {
        Gate::authorize('view', $device);
        abort_unless($this->visible($device), 403);

        $discovery = (new PluginBridgeManager($request->user()))->discover();
        $enabledBridges = [];
        foreach ($discovery['bridges'] as $b) {
            if ($b['enabled']) {
                $enabledBridges[] = $b['label'];
            }
        }

        return [
            'device' => $device,
            'isConfigured' => SettingsStore::isConfigured(),
            'isAdmin' => SettingsStore::isAdminUser($request->user()),
            'modelChoices' => SettingsStore::availableModelChoices(),
            'enabledBridges' => $enabledBridges,
        ];
    }
}
