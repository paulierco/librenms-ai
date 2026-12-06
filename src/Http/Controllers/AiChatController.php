<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Http\Controllers;

use App\Models\Alert;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\Ai\AiServiceProvider;
use LibreNMS\Plugins\Ai\Services\AiAgentService;
use LibreNMS\Plugins\Ai\Services\SettingsStore;
use Throwable;

final class AiChatController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);

        $cfg = SettingsStore::all();
        $user = $request->user();
        $isAdmin = $this->isAdmin($user);
        $activeAlerts = $this->getAuthorizedActiveAlerts($user, 25);

        return view('ai_plugin::chat.index', [
            'isConfigured' => SettingsStore::isConfigured(),
            'mcpUrl' => (string) ($cfg['mcp_url'] ?? ''),
            'llmProvider' => (string) ($cfg['llm_provider'] ?? SettingsStore::PROVIDER_OPENAI_COMPAT),
            'llmModel' => (string) ($cfg['llm_model'] ?? ''),
            'isAdmin' => $isAdmin,
            'activeAlerts' => $activeAlerts,
            'initialPrompt' => trim((string) $request->query('q', '')),
            'initialDeviceId' => $request->query('device_id') ? (int) $request->query('device_id') : null,
            'initialAlertId' => $request->query('alert_id') ? (int) $request->query('alert_id') : null,
        ]);
    }

    public function context(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);

        $cfg = SettingsStore::all();
        $user = $request->user();

        return response()->json([
            'configured' => SettingsStore::isConfigured(),
            'provider' => (string) ($cfg['llm_provider'] ?? ''),
            'model' => (string) ($cfg['llm_model'] ?? ''),
            'active_alerts' => $this->getAuthorizedActiveAlerts($user, 10),
        ]);
    }

    public function chat(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);

        if (! SettingsStore::isConfigured()) {
            return response()->json([
                'ok' => false,
                'error' => 'LibreNMS AI is not configured yet. Please configure the MCP server and LLM provider in Plugin Settings.',
            ], 422);
        }

        $validated = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:6000'],
            'history' => ['nullable', 'array', 'max:20'],
            'history.*.role' => ['required_with:history', 'string', 'in:user,assistant'],
            'history.*.content' => ['required_with:history', 'string', 'max:12000'],
            'context' => ['nullable', 'array'],
            'context.device_id' => ['nullable', 'integer', 'min:1'],
            'context.alert_id' => ['nullable', 'integer', 'min:1'],
            'context.port_id' => ['nullable', 'integer', 'min:1'],
            'context.page_path' => ['nullable', 'string', 'max:300'],
        ]);

        $pageContext = is_array($validated['context'] ?? null) ? $validated['context'] : [];
        if (! empty($pageContext['device_id']) && class_exists(Device::class)) {
            try {
                $dev = Device::query()->find((int) $pageContext['device_id']);
                if ($dev !== null) {
                    $pageContext['hostname'] = (string) ($dev->hostname ?? $dev->sysName ?? '');
                }
            } catch (Throwable) {
                // Non-fatal
            }
        }

        try {
            $agent = AiAgentService::fromSettings();
            $result = $agent->ask(
                question: (string) $validated['message'],
                history: is_array($validated['history'] ?? null) ? $validated['history'] : [],
                pageContext: $pageContext,
            );

            return response()->json([
                'ok' => true,
                'reply' => $result['reply'],
                'tools_used' => $result['tools_used'],
                'images' => $result['images'],
                'usage' => $result['usage'],
                'steps' => $result['steps'],
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'ok' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Fetches active LibreNMS alerts scoped to the user's authorized devices.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getAuthorizedActiveAlerts(mixed $user, int $limit = 20): array
    {
        if (! class_exists(Alert::class) || $user === null) {
            return [];
        }

        try {
            $query = Alert::query()
                ->with(['device:device_id,hostname,sysName,os', 'rule:id,name,severity'])
                ->where('state', '>', 0)
                ->orderByDesc('timestamp')
                ->limit($limit);

            if (method_exists(Device::class, 'scopeHasAccess')) {
                $query->whereHas('device', static function ($q) use ($user): void {
                    $q->hasAccess($user);
                });
            }

            $rows = [];
            foreach ($query->get() as $alert) {
                $rows[] = [
                    'id' => (int) $alert->id,
                    'device_id' => (int) $alert->device_id,
                    'hostname' => (string) ($alert->device?->hostname ?? 'Device #'.$alert->device_id),
                    'rule_name' => (string) ($alert->rule?->name ?? 'Rule #'.$alert->rule_id),
                    'severity' => (string) ($alert->rule?->severity ?? 'critical'),
                    'state' => (int) $alert->state,
                    'timestamp' => (string) ($alert->timestamp ?? ''),
                ];
            }

            return $rows;
        } catch (Throwable) {
            return [];
        }
    }

    private function isAdmin(mixed $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (method_exists($user, 'isAdmin') && $user->isAdmin()) {
            return true;
        }
        if (method_exists($user, 'hasGlobalAdmin') && $user->hasGlobalAdmin()) {
            return true;
        }

        return false;
    }
}
