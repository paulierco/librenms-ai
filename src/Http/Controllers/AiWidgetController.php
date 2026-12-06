<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Http\Controllers;

use App\Http\Controllers\Widgets\WidgetController;
use Illuminate\Http\Request;
use Illuminate\View\View;
use LibreNMS\Plugins\Ai\Services\ManualLibraryStore;
use LibreNMS\Plugins\Ai\Services\SettingsStore;

/**
 * Native LibreNMS Dashboard Widget ("LibreNMS AI Assistant").
 * Auto-discovered by LibreNMS DashboardController::listWidgets() via the
 * `ajax/dash/ai-assistant` POST route — zero core modifications required.
 */
class AiWidgetController extends WidgetController
{
    protected string $name = 'ai-assistant';

    protected $defaults = [
        'title' => null,
    ];

    public function getTitle(): string
    {
        return 'LibreNMS AI Assistant';
    }

    public function getView(Request $request): string|View
    {
        $user = $request->user();
        $canUse = SettingsStore::canUserAccess($user);
        $isConfigured = SettingsStore::isConfigured();
        $isAdmin = SettingsStore::isAdminUser($user);
        $manualsCount = count((new ManualLibraryStore())->listManuals());

        return view('ai_plugin::widgets.ai-assistant', [
            'widgetId' => 'aiw_'.substr(md5((string) ($request->input('id') ?? uniqid('w', true))), 0, 8),
            'canUse' => $canUse,
            'isConfigured' => $isConfigured,
            'isAdmin' => $isAdmin,
            'manualsCount' => $manualsCount,
        ]);
    }
}
