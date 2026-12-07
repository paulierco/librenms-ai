<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\Ai\AiServiceProvider;
use LibreNMS\Plugins\Ai\Services\AiAgentService;
use LibreNMS\Plugins\Ai\Services\AutonomousFeedStore;
use LibreNMS\Plugins\Ai\Services\DigestService;
use LibreNMS\Plugins\Ai\Services\FeedbackStore;
use LibreNMS\Plugins\Ai\Services\KnowledgeStore;
use LibreNMS\Plugins\Ai\Services\LlmClient;
use LibreNMS\Plugins\Ai\Services\ManualLibraryStore;
use LibreNMS\Plugins\Ai\Services\McpClient;
use LibreNMS\Plugins\Ai\Services\PersonaStore;
use LibreNMS\Plugins\Ai\Services\PluginBridgeManager;
use LibreNMS\Plugins\Ai\Services\ScheduledJobStore;
use LibreNMS\Plugins\Ai\Services\SettingsStore;
use LibreNMS\Plugins\Ai\Services\SharedInvestigationStore;
use LibreNMS\Plugins\Ai\Services\SkillLibraryStore;
use LibreNMS\Plugins\Ai\Services\TokenUsageStore;
use LibreNMS\Plugins\Ai\Services\WebSearchService;
use Throwable;

final class AiSettingsController extends Controller
{
    public function show(Request $request): View
    {
        $this->authorizeAdmin($request);

        $kb = new KnowledgeStore();

        return view('ai_plugin::settings.index', [
            'settings' => SettingsStore::all(true),
            'defaultPrompt' => SettingsStore::DEFAULT_SYSTEM_PROMPT,
            'pluginDiscovery' => (new PluginBridgeManager($request->user()))->discover(),
            'usageStats' => (new TokenUsageStore())->summary(),
            'globalLearnedRules' => $kb->listGlobalRules(),
            'globalQueryPatterns' => $kb->listGlobalPatterns(),
            'indexedManuals' => (new ManualLibraryStore())->listManuals(),
            'skills' => (new SkillLibraryStore())->listAll(),
            'personas' => (new PersonaStore())->listAll(),
            'modelChoices' => SettingsStore::availableModelChoices(),
            'feedbackStats' => (new FeedbackStore())->summary(),
            'sharedSnapshots' => (new SharedInvestigationStore())->listRecent(15),
            'scheduledJobs' => (new ScheduledJobStore())->listAll(),
        ]);
    }

    public function uploadManual(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'manual_file' => ['required', 'file', 'max:102400'], // up to 100 MB (subject to PHP upload_max_filesize)
            'vendor' => ['nullable', 'string', 'max:32'],
            'doc_type' => ['nullable', 'string', 'max:32'],
        ]);

        $file = $request->file('manual_file');
        if ($file === null || ! $file->isValid()) {
            return redirect()->route('ai_plugin.settings')->with('ai_error', 'Invalid manual file upload.');
        }

        try {
            $res = (new ManualLibraryStore())->indexFile(
                filePath: $file->getRealPath(),
                originalName: $file->getClientOriginalName(),
                vendor: trim((string) ($validated['vendor'] ?? '')) ?: null,
                docType: trim((string) ($validated['doc_type'] ?? '')) ?: 'auto',
            );

            return redirect()->route('ai_plugin.settings')->with(
                'ai_success',
                sprintf('Indexed %s [%s] — %d pages, %d searchable chunks.', $res['filename'], $res['vendor'], $res['page_count'], $res['chunk_count'])
            );
        } catch (Throwable $e) {
            return redirect()->route('ai_plugin.settings')->with('ai_error', 'Failed to index manual: '.$e->getMessage());
        }
    }

    public function scanManualsFolder(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'folder_path' => ['required', 'string', 'max:500'],
            'vendor' => ['nullable', 'string', 'max:32'],
            'force' => ['nullable', 'boolean'],
        ]);

        try {
            $result = (new ManualLibraryStore())->indexFolder(
                folderPath: (string) $validated['folder_path'],
                vendorOverride: trim((string) ($validated['vendor'] ?? '')) ?: null,
                force: $request->boolean('force'),
            );

            $msg = sprintf(
                'Folder scan complete: %d indexed, %d skipped, %d errors.',
                count($result['indexed']),
                count($result['skipped']),
                count($result['errors'])
            );
            if ($result['errors'] !== []) {
                $msg .= ' Errors: '.implode(' | ', array_slice($result['errors'], 0, 3));
            }

            return redirect()->route('ai_plugin.settings')->with(
                count($result['errors']) > 0 && count($result['indexed']) === 0 ? 'ai_error' : 'ai_success',
                $msg
            );
        } catch (Throwable $e) {
            return redirect()->route('ai_plugin.settings')->with('ai_error', 'Folder scan failed: '.$e->getMessage());
        }
    }

    public function deleteManual(Request $request, string $manualId): JsonResponse
    {
        $this->authorizeAdmin($request);
        $ok = (new ManualLibraryStore())->deleteManual($manualId);

        return response()->json(['ok' => $ok]);
    }

    public function saveSkill(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'id' => ['nullable', 'string', 'max:64'],
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'description' => ['nullable', 'string', 'max:240'],
            'triggers' => ['nullable', 'string', 'max:500'],
            'instructions' => ['required', 'string', 'min:10', 'max:6000'],
            'enabled' => ['nullable', 'boolean'],
        ]);

        $saved = (new SkillLibraryStore())->saveCustom($validated);

        return response()->json(['ok' => true, 'skill' => $saved]);
    }

    public function toggleSkill(Request $request, string $skillId): JsonResponse
    {
        $this->authorizeAdmin($request);

        $enabled = $request->boolean('enabled', true);
        $ok = (new SkillLibraryStore())->toggle($skillId, $enabled);

        return response()->json(['ok' => $ok, 'id' => $skillId, 'enabled' => $enabled], $ok ? 200 : 404);
    }

    public function deleteSkill(Request $request, string $skillId): JsonResponse
    {
        $this->authorizeAdmin($request);

        $ok = (new SkillLibraryStore())->delete($skillId);

        return response()->json(['ok' => $ok], $ok ? 200 : 404);
    }

    public function restoreStarterSkills(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $added = (new SkillLibraryStore())->restoreDefaults();

        return response()->json(['ok' => true, 'added' => $added]);
    }

    public function savePersona(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'id' => ['nullable', 'string', 'max:64'],
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'description' => ['nullable', 'string', 'max:220'],
            'instructions' => ['nullable', 'string', 'max:4000'],
            'model_profile' => ['nullable', 'string', 'max:64'],
        ]);

        $saved = (new PersonaStore())->save($validated);

        return response()->json(['ok' => true, 'persona' => $saved]);
    }

    public function deletePersona(Request $request, string $personaId): JsonResponse
    {
        $this->authorizeAdmin($request);

        $ok = (new PersonaStore())->delete($personaId);

        return response()->json(['ok' => $ok], $ok ? 200 : 404);
    }

    public function restoreStarterPersonas(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $added = (new PersonaStore())->restoreDefaults();

        return response()->json(['ok' => true, 'added' => $added]);
    }

    public function saveSchedule(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'id' => ['nullable', 'string', 'max:32'],
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'cron' => ['required', 'string', 'max:64'],
            'prompt' => ['required', 'string', 'min:5', 'max:4000'],
            'persona_id' => ['nullable', 'string', 'max:64'],
            'model_profile' => ['nullable', 'string', 'max:64'],
            'send_webhook' => ['nullable', 'boolean'],
            'enabled' => ['nullable', 'boolean'],
        ]);

        if (! ScheduledJobStore::isValidCron((string) $validated['cron'])) {
            return response()->json(['ok' => false, 'error' => 'Invalid 5-field cron expression (e.g. "0 8 * * 1" or "*/30 * * * *").'], 422);
        }

        $saved = (new ScheduledJobStore())->save($validated);

        return response()->json(['ok' => true, 'job' => $saved]);
    }

    public function toggleSchedule(Request $request, string $jobId): JsonResponse
    {
        $this->authorizeAdmin($request);

        $enabled = $request->boolean('enabled', true);
        $ok = (new ScheduledJobStore())->toggle($jobId, $enabled);

        return response()->json(['ok' => $ok, 'id' => $jobId, 'enabled' => $enabled], $ok ? 200 : 404);
    }

    public function deleteSchedule(Request $request, string $jobId): JsonResponse
    {
        $this->authorizeAdmin($request);

        $ok = (new ScheduledJobStore())->delete($jobId);

        return response()->json(['ok' => $ok], $ok ? 200 : 404);
    }

    public function runScheduleNow(Request $request, string $jobId): JsonResponse
    {
        $this->authorizeAdmin($request);

        $store = new ScheduledJobStore();
        $job = $store->get($jobId);
        if ($job === null) {
            return response()->json(['ok' => false, 'error' => 'Scheduled job not found.'], 404);
        }

        try {
            $personaId = trim((string) ($job['persona_id'] ?? '')) ?: null;
            $modelProfile = trim((string) ($job['model_profile'] ?? 'default')) ?: 'default';
            $agent = AiAgentService::fromSettings($request->user(), $modelProfile, [], $personaId);
            $res = $agent->ask((string) $job['prompt']);
            $reply = trim((string) ($res['reply'] ?? ''));

            (new AutonomousFeedStore())->record(
                kind: 'scheduled_job',
                title: 'Scheduled: '.(string) ($job['name'] ?? $jobId),
                markdown: $reply,
                alertId: null,
                deviceId: null,
                hostname: '',
                toolsUsed: (array) ($res['tools_used'] ?? []),
            );

            $cfg = SettingsStore::all(true);
            $webhookUrl = trim((string) ($cfg['digest_webhook_url'] ?? ''));
            $status = 'ok (manual)';
            if (! empty($job['send_webhook']) && $webhookUrl !== '') {
                $sent = (new DigestService())->sendWebhook(
                    $webhookUrl,
                    (string) ($cfg['digest_webhook_channel'] ?? DigestService::CHANNEL_SLACK),
                    'LibreNMS AI — '.(string) ($job['name'] ?? $jobId),
                    $reply,
                    true,
                    (string) ($cfg['digest_telegram_chat_id'] ?? '')
                );
                $status = ! empty($sent['ok']) ? 'ok (sent)' : ('webhook err: '.($sent['error'] ?? 'unknown'));
            }
            $store->markRun($jobId, $status);

            return response()->json(['ok' => true, 'status' => $status, 'preview' => mb_substr($reply, 0, 400)]);
        } catch (Throwable $e) {
            $store->markRun($jobId, 'error: '.$e->getMessage());

            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function searchManuals(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $query = trim((string) $request->input('query', ''));
        $vendor = trim((string) $request->input('vendor', '')) ?: null;
        if ($query === '') {
            return response()->json(['ok' => false, 'error' => 'Please enter a search query.'], 422);
        }

        $store = new ManualLibraryStore();
        $hits = $store->search($query, $vendor, null, 6);

        return response()->json([
            'ok' => true,
            'backend' => $store->backendName(),
            'hits' => $hits,
        ]);
    }

    public function testDigest(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $cfg = SettingsStore::all(true);
        $url = trim((string) $request->input('digest_webhook_url', $cfg['digest_webhook_url'] ?? ''));
        $channel = trim((string) $request->input('digest_webhook_channel', $cfg['digest_webhook_channel'] ?? DigestService::CHANNEL_SLACK));
        $chatId = trim((string) $request->input('digest_telegram_chat_id', $cfg['digest_telegram_chat_id'] ?? ''));

        if ($url === '') {
            return response()->json(['ok' => false, 'error' => 'Please enter a Webhook URL first.'], 422);
        }

        try {
            $res = (new DigestService())->sendWebhook(
                $url,
                $channel,
                'LibreNMS AI — Test Webhook Delivery',
                "Webhook connectivity verified! You can schedule daily NOC briefings with:\n`php artisan ai:digest`\nOr auto-triage alerts with:\n`php artisan ai:triage-alert <alert_id>`",
                true,
                $chatId
            );

            return response()->json($res, ! empty($res['ok']) ? 200 : 422);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function runDigestNow(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $cfg = SettingsStore::all(true);
        $hours = max(1, min(168, (int) $request->input('hours', 24)));
        $url = trim((string) $request->input('digest_webhook_url', $cfg['digest_webhook_url'] ?? ''));
        $channel = trim((string) $request->input('digest_webhook_channel', $cfg['digest_webhook_channel'] ?? DigestService::CHANNEL_SLACK));
        $chatId = trim((string) $request->input('digest_telegram_chat_id', $cfg['digest_telegram_chat_id'] ?? ''));

        $svc = new DigestService();
        $res = $svc->generateDigest($hours);
        if (empty($res['ok'])) {
            return response()->json(['ok' => false, 'error' => $res['error'] ?? 'Digest generation failed.'], 422);
        }

        $delivered = false;
        $httpCode = null;
        if ($url !== '') {
            try {
                $delivery = $svc->sendWebhook($url, $channel, $res['title'], $res['markdown'], true, $chatId);
                if (empty($delivery['ok'])) {
                    return response()->json([
                        'ok' => false,
                        'error' => $delivery['error'] ?? 'Webhook delivery failed.',
                        'markdown' => $res['markdown'],
                    ], 422);
                }
                $delivered = true;
                $httpCode = (int) ($delivery['http_code'] ?? 200);
            } catch (Throwable $e) {
                return response()->json(['ok' => false, 'error' => $e->getMessage(), 'markdown' => $res['markdown']], 422);
            }
        }

        return response()->json([
            'ok' => true,
            'title' => $res['title'],
            'delivered' => $delivered,
            'http_code' => $httpCode,
            'tools_count' => count($res['tools_used'] ?? []),
            'markdown' => $res['markdown'],
        ]);
    }

    public function resetUsage(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);
        (new TokenUsageStore())->reset();

        return redirect()
            ->route('ai_plugin.settings')
            ->with('ai_success', 'Token usage statistics have been reset.');
    }

    public function save(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'data_backend' => ['nullable', 'string', 'in:native_first,native_only,mcp_only'],
            'mcp_url' => ['nullable', 'url', 'max:500'],
            'mcp_bearer_token' => ['nullable', 'string', 'max:500'],
            'clear_mcp_token' => ['nullable', 'boolean'],
            'mcp_verify_ssl' => ['nullable', 'boolean'],
            'mcp_timeout' => ['nullable', 'integer', 'min:5', 'max:120'],

            'llm_provider' => ['required', 'string', 'in:openai_compatible,anthropic,gemini'],
            'llm_base_url' => ['required', 'url', 'max:500'],
            'llm_api_key' => ['nullable', 'string', 'max:500'],
            'clear_llm_key' => ['nullable', 'boolean'],
            'llm_model' => ['required', 'string', 'max:200'],
            'llm_temperature' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'llm_max_tokens' => ['nullable', 'integer', 'min:512', 'max:32768'],
            'llm_verify_ssl' => ['nullable', 'boolean'],
            'llm_timeout' => ['nullable', 'integer', 'min:10', 'max:300'],

            'max_tool_steps' => ['nullable', 'integer', 'min:1', 'max:15'],
            'max_tool_chars' => ['nullable', 'integer', 'min:2000', 'max:40000'],
            'tool_filter_mode' => ['nullable', 'string', 'in:smart,all'],
            'enable_plugin_bridges' => ['nullable', 'boolean'],
            'enable_self_diagnostics' => ['nullable', 'boolean'],
            'enabled_bridges' => ['nullable', 'array'],
            'enable_streaming' => ['nullable', 'boolean'],
            'enable_clickable_links' => ['nullable', 'boolean'],
            'enable_export' => ['nullable', 'boolean'],
            'enable_slash_runbooks' => ['nullable', 'boolean'],
            'enable_history' => ['nullable', 'boolean'],
            'history_max_conversations' => ['nullable', 'integer', 'min:5', 'max:100'],
            'history_retention_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'allowed_access' => ['nullable', 'string', 'in:all,global_read,admin'],
            'access_mode' => ['nullable', 'string', 'in:read_only,read_write'],
            'require_write_confirmation' => ['nullable', 'boolean'],
            'block_destructive_deletes' => ['nullable', 'boolean'],
            'report_header_title' => ['nullable', 'string', 'max:200'],
            'report_include_tools' => ['nullable', 'boolean'],
            'device_tab' => ['nullable', 'boolean'],
            'navbar_button' => ['nullable', 'boolean'],
            'system_prompt' => ['nullable', 'string', 'max:8000'],
            'knowledge_rules' => ['nullable', 'string', 'max:8000'],
            'model_profiles_json' => ['nullable', 'string', 'max:20000'],
            'extra_mcp_servers_json' => ['nullable', 'string', 'max:20000'],
            'custom_runbooks_json' => ['nullable', 'string', 'max:20000'],
            'digest_webhook_url' => ['nullable', 'url', 'max:500'],
            'digest_webhook_channel' => ['nullable', 'string', 'in:slack,teams,telegram,generic'],
            'digest_telegram_chat_id' => ['nullable', 'string', 'max:64'],

            'enable_web_search' => ['nullable', 'boolean'],
            'web_search_provider' => ['nullable', 'string', 'in:duckduckgo,searxng,brave,tavily'],
            'web_search_searxng_url' => ['nullable', 'url', 'max:500'],
            'web_search_api_key' => ['nullable', 'string', 'max:500'],
            'clear_web_search_key' => ['nullable', 'boolean'],
            'web_proxy_url' => ['nullable', 'string', 'max:500'],
            'web_proxy_for_llm' => ['nullable', 'boolean'],

            'enable_ssh_runner' => ['nullable', 'boolean'],
            'ssh_username' => ['nullable', 'string', 'max:120'],
            'ssh_password' => ['nullable', 'string', 'max:500'],
            'clear_ssh_password' => ['nullable', 'boolean'],
            'ssh_private_key' => ['nullable', 'string', 'max:16000'],
            'clear_ssh_key' => ['nullable', 'boolean'],
            'ssh_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'ssh_timeout' => ['nullable', 'integer', 'min:5', 'max:60'],
            'ssh_approval_mode' => ['nullable', 'string', 'in:require_approval,auto_run'],

            'daily_token_limit' => ['nullable', 'integer', 'min:0', 'max:50000000'],
            'daily_request_limit' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'custom_personas_json' => ['nullable', 'string', 'max:20000'],

            'ticket_provider' => ['nullable', 'string', 'in:none,jira,servicenow,glpi,webhook'],
            'ticket_url' => ['nullable', 'url', 'max:500'],
            'ticket_project' => ['nullable', 'string', 'max:64'],
            'ticket_username' => ['nullable', 'string', 'max:120'],
            'ticket_api_token' => ['nullable', 'string', 'max:500'],
            'clear_ticket_token' => ['nullable', 'boolean'],
            'ticket_glpi_app_token' => ['nullable', 'string', 'max:200'],

            'chatops_enabled' => ['nullable', 'boolean'],
            'chatops_token' => ['nullable', 'string', 'max:200'],
            'clear_chatops_token' => ['nullable', 'boolean'],
        ]);

        $modelProfiles = json_decode((string) ($validated['model_profiles_json'] ?? '[]'), true);
        $extraMcp = json_decode((string) ($validated['extra_mcp_servers_json'] ?? '[]'), true);
        $customRunbooks = json_decode((string) ($validated['custom_runbooks_json'] ?? '[]'), true);
        $rawBridges = is_array($request->input('enabled_bridges')) ? $request->input('enabled_bridges') : [];

        $saved = SettingsStore::save([
            'data_backend' => $validated['data_backend'] ?? SettingsStore::BACKEND_NATIVE_FIRST,
            'mcp_url' => (string) ($validated['mcp_url'] ?? ''),
            'mcp_bearer_token' => $validated['mcp_bearer_token'] ?? '',
            'clear_mcp_token' => $request->boolean('clear_mcp_token'),
            'mcp_verify_ssl' => $request->boolean('mcp_verify_ssl'),
            'mcp_timeout' => $validated['mcp_timeout'] ?? 30,

            'llm_provider' => $validated['llm_provider'],
            'llm_base_url' => $validated['llm_base_url'],
            'llm_api_key' => $validated['llm_api_key'] ?? '',
            'clear_llm_key' => $request->boolean('clear_llm_key'),
            'llm_model' => $validated['llm_model'],
            'llm_temperature' => $validated['llm_temperature'] ?? 0.2,
            'llm_max_tokens' => $validated['llm_max_tokens'] ?? 4096,
            'llm_verify_ssl' => $request->boolean('llm_verify_ssl'),
            'llm_timeout' => $validated['llm_timeout'] ?? 90,

            'max_tool_steps' => $validated['max_tool_steps'] ?? 8,
            'max_tool_chars' => $validated['max_tool_chars'] ?? 14000,
            'tool_filter_mode' => $validated['tool_filter_mode'] ?? SettingsStore::FILTER_SMART,
            'enable_plugin_bridges' => $request->boolean('enable_plugin_bridges'),
            'enable_self_diagnostics' => $request->boolean('enable_self_diagnostics'),
            'enabled_bridges' => array_merge([
                'graylog' => ! empty($rawBridges['graylog']),
                'nautobot' => ! empty($rawBridges['nautobot']),
                'akvorado-flow' => ! empty($rawBridges['akvorado-flow']),
                'semaphore' => ! empty($rawBridges['semaphore']),
                'mtr' => ! empty($rawBridges['mtr']),
                'webssh' => ! empty($rawBridges['webssh']),
            ], array_map(static fn ($v): bool => ! empty($v), $rawBridges)),
            'enable_streaming' => $request->boolean('enable_streaming'),
            'enable_clickable_links' => $request->boolean('enable_clickable_links'),
            'enable_export' => $request->boolean('enable_export'),
            'enable_slash_runbooks' => $request->boolean('enable_slash_runbooks'),
            'enable_history' => $request->boolean('enable_history'),
            'enable_memories' => $request->boolean('enable_memories'),
            'enable_net_diag' => $request->boolean('enable_net_diag'),
            'history_max_conversations' => $validated['history_max_conversations'] ?? 30,
            'history_retention_days' => $validated['history_retention_days'] ?? 0,
            'allowed_access' => $validated['allowed_access'] ?? 'all',
            'access_mode' => $validated['access_mode'] ?? SettingsStore::MODE_READ_ONLY,
            'require_write_confirmation' => $request->boolean('require_write_confirmation'),
            'block_destructive_deletes' => $request->boolean('block_destructive_deletes'),
            'report_header_title' => $validated['report_header_title'] ?? 'LibreNMS AI — Investigation Report',
            'report_include_tools' => $request->boolean('report_include_tools'),
            'device_tab' => $request->boolean('device_tab'),
            'navbar_button' => $request->boolean('navbar_button'),
            'system_prompt' => $validated['system_prompt'] ?? '',
            'knowledge_rules' => $validated['knowledge_rules'] ?? '',
            'model_profiles' => is_array($modelProfiles) ? $modelProfiles : [],
            'extra_mcp_servers' => is_array($extraMcp) ? $extraMcp : [],
            'custom_runbooks' => is_array($customRunbooks) ? $customRunbooks : [],
            'digest_webhook_url' => trim((string) ($validated['digest_webhook_url'] ?? '')),
            'digest_webhook_channel' => (string) ($validated['digest_webhook_channel'] ?? DigestService::CHANNEL_SLACK),
            'digest_telegram_chat_id' => trim((string) ($validated['digest_telegram_chat_id'] ?? '')),

            'enable_web_search' => $request->boolean('enable_web_search'),
            'web_search_provider' => (string) ($validated['web_search_provider'] ?? 'duckduckgo'),
            'web_search_searxng_url' => trim((string) ($validated['web_search_searxng_url'] ?? '')),
            'web_search_api_key' => (string) ($validated['web_search_api_key'] ?? ''),
            'clear_web_search_key' => $request->boolean('clear_web_search_key'),
            'web_proxy_url' => trim((string) ($validated['web_proxy_url'] ?? '')),
            'web_proxy_for_llm' => $request->boolean('web_proxy_for_llm'),

            'enable_ssh_runner' => $request->boolean('enable_ssh_runner'),
            'ssh_username' => trim((string) ($validated['ssh_username'] ?? '')),
            'ssh_password' => (string) ($validated['ssh_password'] ?? ''),
            'clear_ssh_password' => $request->boolean('clear_ssh_password'),
            'ssh_private_key' => (string) ($validated['ssh_private_key'] ?? ''),
            'clear_ssh_key' => $request->boolean('clear_ssh_key'),
            'ssh_port' => $validated['ssh_port'] ?? 22,
            'ssh_timeout' => $validated['ssh_timeout'] ?? 15,
            'ssh_approval_mode' => (string) ($validated['ssh_approval_mode'] ?? 'require_approval'),

            'daily_token_limit' => $validated['daily_token_limit'] ?? 0,
            'daily_request_limit' => $validated['daily_request_limit'] ?? 0,
            'custom_personas' => is_array($cpDecoded = json_decode((string) ($validated['custom_personas_json'] ?? '[]'), true)) ? $cpDecoded : [],

            'ticket_provider' => (string) ($validated['ticket_provider'] ?? 'none'),
            'ticket_url' => trim((string) ($validated['ticket_url'] ?? '')),
            'ticket_project' => trim((string) ($validated['ticket_project'] ?? '')),
            'ticket_username' => trim((string) ($validated['ticket_username'] ?? '')),
            'ticket_api_token' => (string) ($validated['ticket_api_token'] ?? ''),
            'clear_ticket_token' => $request->boolean('clear_ticket_token'),
            'ticket_glpi_app_token' => trim((string) ($validated['ticket_glpi_app_token'] ?? '')),

            'chatops_enabled' => $request->boolean('chatops_enabled'),
            'chatops_token' => (string) ($validated['chatops_token'] ?? ''),
            'clear_chatops_token' => $request->boolean('clear_chatops_token'),
        ]);

        if (! $saved) {
            return redirect()
                ->route('ai_plugin.settings')
                ->with('ai_error', 'Failed to save settings. Ensure the "ai" plugin is registered in LibreNMS.');
        }

        return redirect()
            ->route('ai_plugin.settings')
            ->with('ai_success', 'LibreNMS AI settings saved successfully.');
    }

    public function testMcp(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $current = SettingsStore::all(true);
        $override = [
            'mcp_url' => trim((string) $request->input('mcp_url', $current['mcp_url'])),
            'mcp_bearer_token' => trim((string) $request->input('mcp_bearer_token', '')) ?: $current['mcp_bearer_token'],
            'mcp_verify_ssl' => $request->has('mcp_verify_ssl') ? $request->boolean('mcp_verify_ssl') : $current['mcp_verify_ssl'],
            'mcp_timeout' => (int) $request->input('mcp_timeout', $current['mcp_timeout']),
        ];

        try {
            $res = McpClient::fromSettings($override)->testConnection();

            return response()->json($res);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function testLlm(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $current = SettingsStore::all(true);
        $override = [
            'llm_provider' => trim((string) $request->input('llm_provider', $current['llm_provider'])),
            'llm_base_url' => trim((string) $request->input('llm_base_url', $current['llm_base_url'])),
            'llm_api_key' => trim((string) $request->input('llm_api_key', '')) ?: $current['llm_api_key'],
            'llm_model' => trim((string) $request->input('llm_model', $current['llm_model'])),
            'llm_verify_ssl' => $request->has('llm_verify_ssl') ? $request->boolean('llm_verify_ssl') : $current['llm_verify_ssl'],
            'llm_timeout' => min(30, (int) $request->input('llm_timeout', 30)),
        ];

        try {
            $res = LlmClient::fromSettings($override)->testConnection();

            return response()->json($res);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function testWebSearch(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $current = SettingsStore::all(true);
        $override = [
            'web_search_provider' => trim((string) $request->input('web_search_provider', $current['web_search_provider'] ?? 'duckduckgo')),
            'web_search_searxng_url' => trim((string) $request->input('web_search_searxng_url', $current['web_search_searxng_url'] ?? '')),
            'web_search_api_key' => trim((string) $request->input('web_search_api_key', '')) ?: (string) ($current['web_search_api_key'] ?? ''),
            'web_proxy_url' => trim((string) $request->input('web_proxy_url', $current['web_proxy_url'] ?? '')),
            'llm_verify_ssl' => (bool) ($current['llm_verify_ssl'] ?? true),
        ];

        try {
            $t0 = microtime(true);
            $res = WebSearchService::fromSettings($override)->callTool('web_search', ['query' => 'LibreNMS documentation', 'limit' => 2]);
            $ms = (int) round((microtime(true) - $t0) * 1000);
            $decoded = json_decode($res['text'], true);
            $count = is_array($decoded) ? (int) ($decoded['count'] ?? 0) : 0;
            $firstTitle = is_array($decoded) ? (string) ($decoded['results'][0]['title'] ?? '') : '';

            return response()->json([
                'ok' => true,
                'provider' => $override['web_search_provider'],
                'proxy_used' => $override['web_proxy_url'] !== '',
                'count' => $count,
                'first_title' => $firstTitle,
                'duration_ms' => $ms,
            ]);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function listModels(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $current = SettingsStore::all(true);
        $override = [
            'llm_provider' => trim((string) $request->input('llm_provider', $current['llm_provider'])),
            'llm_base_url' => trim((string) $request->input('llm_base_url', $current['llm_base_url'])),
            'llm_api_key' => trim((string) $request->input('llm_api_key', '')) ?: $current['llm_api_key'],
            'llm_model' => trim((string) $request->input('llm_model', $current['llm_model'])),
            'llm_verify_ssl' => $request->has('llm_verify_ssl') ? $request->boolean('llm_verify_ssl') : $current['llm_verify_ssl'],
            'llm_timeout' => 20,
        ];

        try {
            $models = LlmClient::fromSettings($override)->listModels();

            return response()->json(['ok' => true, 'models' => $models]);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function exportBackup(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $this->authorizeAdmin($request);

        $cfg = SettingsStore::all(true);
        $kb = new KnowledgeStore();
        $bundle = [
            'schema' => 'librenms-ai-backup-v1',
            'exported_at' => gmdate('c'),
            'skills' => (new SkillLibraryStore())->listAll(),
            'personas' => (new PersonaStore())->listAll(),
            'schedules' => (new ScheduledJobStore())->listAll(),
            'global_rules' => $kb->listGlobalRules(),
            'global_patterns' => $kb->listGlobalPatterns(),
            'custom_runbooks' => (array) ($cfg['custom_runbooks'] ?? []),
            'knowledge_rules' => (string) ($cfg['knowledge_rules'] ?? ''),
            'system_prompt' => (string) ($cfg['system_prompt'] ?? ''),
        ];

        $json = json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $filename = 'librenms-ai-backup-'.gmdate('Y-m-d').'.json';

        return response($json, 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function importBackup(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $request->validate([
            'backup_file' => ['required', 'file', 'max:5120'],
        ]);

        $file = $request->file('backup_file');
        if ($file === null || ! $file->isValid()) {
            return redirect()->route('ai_plugin.settings')->with('ai_error', 'Invalid backup file.');
        }

        $decoded = json_decode((string) file_get_contents($file->getRealPath()), true);
        if (! is_array($decoded) || ($decoded['schema'] ?? '') !== 'librenms-ai-backup-v1') {
            return redirect()->route('ai_plugin.settings')->with('ai_error', 'Unrecognized LibreNMS AI backup JSON format.');
        }

        $counts = ['skills' => 0, 'personas' => 0, 'schedules' => 0, 'memories' => 0];
        $skillStore = new SkillLibraryStore();
        foreach ((array) ($decoded['skills'] ?? []) as $sk) {
            if (is_array($sk) && ! empty($sk['name']) && ! empty($sk['instructions'])) {
                $skillStore->saveCustom($sk);
                $counts['skills']++;
            }
        }

        $personaStore = new PersonaStore();
        foreach ((array) ($decoded['personas'] ?? []) as $p) {
            if (is_array($p) && ! empty($p['name'])) {
                $personaStore->save($p);
                $counts['personas']++;
            }
        }

        $schedStore = new ScheduledJobStore();
        foreach ((array) ($decoded['schedules'] ?? []) as $j) {
            if (is_array($j) && ! empty($j['name']) && ! empty($j['prompt'])) {
                $schedStore->save($j);
                $counts['schedules']++;
            }
        }

        $kb = new KnowledgeStore();
        $user = $request->user();
        $uid = isset($user->user_id) ? (int) $user->user_id : (int) ($user?->getAuthIdentifier() ?? 0);
        $uname = (string) ($user?->username ?? 'admin');
        foreach ((array) ($decoded['global_rules'] ?? []) as $r) {
            if (is_array($r) && ! empty($r['text'])) {
                $kb->addRule((string) $r['text'], 'global', $uid, $uname, (string) ($r['source'] ?? 'manual'));
                $counts['memories']++;
            }
        }

        return redirect()->route('ai_plugin.settings')->with(
            'ai_success',
            sprintf('Imported backup: %d skills, %d personas, %d schedules, %d global memories.', $counts['skills'], $counts['personas'], $counts['schedules'], $counts['memories'])
        );
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::isAdminUser($request->user()), 403, 'Administrator privileges required.');
    }
}
