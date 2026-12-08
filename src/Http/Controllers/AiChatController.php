<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Http\Controllers;

use App\Models\Alert;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use LibreNMS\Plugins\Ai\AiServiceProvider;
use LibreNMS\Plugins\Ai\Services\AiAgentService;
use LibreNMS\Plugins\Ai\Services\AttachmentStore;
use LibreNMS\Plugins\Ai\Services\AutonomousFeedStore;
use LibreNMS\Plugins\Ai\Services\BackgroundInvestigationStore;
use LibreNMS\Plugins\Ai\Services\ChatHistoryStore;
use LibreNMS\Plugins\Ai\Services\DeviceSshService;
use LibreNMS\Plugins\Ai\Services\DigestService;
use LibreNMS\Plugins\Ai\Services\FeedbackStore;
use LibreNMS\Plugins\Ai\Services\KnowledgeStore;
use LibreNMS\Plugins\Ai\Services\LlmClient;
use LibreNMS\Plugins\Ai\Services\McpClient;
use LibreNMS\Plugins\Ai\Services\ProactiveHealthService;
use LibreNMS\Plugins\Ai\Services\SecurityGuardService;
use LibreNMS\Plugins\Ai\Services\SettingsStore;
use LibreNMS\Plugins\Ai\Services\SharedInvestigationStore;
use LibreNMS\Plugins\Ai\Services\TicketingService;
use LibreNMS\Plugins\Ai\Services\TokenUsageStore;
use LibreNMS\Plugins\Ai\Services\UserPreferencesStore;
use LibreNMS\Plugins\Ai\Services\WriteActionManager;
use LibreNMS\Plugins\Ai\Tabs\AiTab;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class AiChatController extends Controller
{
    public function deviceTab(Device $device, Request $request, AiTab $tab): View
    {
        Gate::authorize('view', $device);
        abort_unless($tab->visible($device), 403);

        return view('device.tabs.ai', array_merge(
            ['device' => $device],
            $tab->data($device, $request)
        ));
    }

    public function index(Request $request): View
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403, 'You do not have permission to use LibreNMS AI.');

        $cfg = SettingsStore::all();
        $user = $request->user();
        $userId = $this->resolveUserId($user);
        $isAdmin = SettingsStore::isAdminUser($user);
        $activeAlerts = $this->getAuthorizedActiveAlerts($user, 25);
        $conversations = ! empty($cfg['enable_history']) ? (new ChatHistoryStore())->listForUser($userId) : [];
        $userPrefs = (new UserPreferencesStore())->getForUser($userId);

        return view('ai_plugin::chat.index', [
            'isConfigured' => SettingsStore::isConfigured(),
            'mcpUrl' => (string) ($cfg['mcp_url'] ?? ''),
            'llmProvider' => (string) ($cfg['llm_provider'] ?? SettingsStore::PROVIDER_OPENAI_COMPAT),
            'llmModel' => (string) ($cfg['llm_model'] ?? ''),
            'isAdmin' => $isAdmin,
            'canWrite' => SettingsStore::canUserWrite($user),
            'userId' => $userId,
            'activeAlerts' => $activeAlerts,
            'conversations' => $conversations,
            'modelChoices' => SettingsStore::availableModelChoices(),
            'personas' => SettingsStore::allPersonas(),
            'autonomousFeedCount' => count((new AutonomousFeedStore())->listItems(30)),
            'runbooks' => ! empty($cfg['enable_slash_runbooks']) ? SettingsStore::allRunbooks() : [],
            'deviceLinkMap' => ! empty($cfg['enable_clickable_links']) ? $this->getAuthorizedDeviceLinkMap($user, 500) : [],
            'userPrefs' => $userPrefs,
            'myUsage' => (new TokenUsageStore())->forUser($userId),
            'attachments' => (new AttachmentStore())->listForUser($userId),
            'features' => [
                'streaming' => (bool) ($cfg['enable_streaming'] ?? true),
                'clickable_links' => (bool) ($cfg['enable_clickable_links'] ?? true),
                'export' => (bool) ($cfg['enable_export'] ?? true),
                'slash_runbooks' => (bool) ($cfg['enable_slash_runbooks'] ?? true),
                'history' => (bool) ($cfg['enable_history'] ?? true),
                'report_header_title' => (string) ($cfg['report_header_title'] ?? 'LibreNMS AI — Investigation Report'),
                'report_include_tools' => (bool) ($cfg['report_include_tools'] ?? true),
                'has_digest_webhook' => trim((string) ($cfg['digest_webhook_url'] ?? '')) !== '',
                'has_ticketing' => TicketingService::fromSettings($cfg)->isConfigured(),
            ],
            'initialPrompt' => trim((string) $request->query('q', '')),
            'initialDeviceId' => $request->query('device_id') ? (int) $request->query('device_id') : null,
            'initialAlertId' => $request->query('alert_id') ? (int) $request->query('alert_id') : null,
        ]);
    }

    public function createTicket(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $title = trim((string) $request->input('title', ''));
        $description = trim((string) $request->input('description', ''));
        $priority = trim((string) $request->input('priority', 'Medium'));
        $username = (string) ($request->user()->username ?? 'LibreNMS AI');

        try {
            $res = TicketingService::fromSettings()->createTicket($title, $description, $priority, $username);

            return response()->json($res);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    /**
     * Two-Way ChatOps Webhook (Slack Slash Command / Telegram Bot / Generic JSON).
     * Authenticated via timing-safe shared secret token; always executes strictly Read-Only.
     */
    public function chatOpsWebhook(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);

        $cfg = SettingsStore::all(true);
        $configuredToken = (string) ($cfg['chatops_token'] ?? '');
        if (empty($cfg['chatops_enabled']) || $configuredToken === '') {
            return response()->json(['ok' => false, 'error' => 'ChatOps webhook is disabled.'], 403);
        }

        $providedToken = trim((string) (
            $request->bearerToken()
            ?: $request->header('X-AI-ChatOps-Token', '')
            ?: $request->input('token', '')
            ?: $request->query('token', '')
        ));
        if ($providedToken === '' || ! hash_equals($configuredToken, $providedToken)) {
            return response()->json(['ok' => false, 'error' => 'Unauthorized ChatOps token.'], 401);
        }

        // Support Slack slash command (`text`), Telegram (`message.text`), or Generic (`question`)
        $isSlack = $request->has('command') && $request->has('text');
        $tgText = is_array($request->input('message')) ? (string) ($request->input('message')['text'] ?? '') : '';
        $question = trim((string) ($request->input('question') ?: $request->input('text') ?: $tgText));
        // Strip leading /ask or /ai bot command prefix
        $question = trim((string) preg_replace('/^\/(ask|ai|librenms-ai)\s+/i', '', $question));

        if ($question === '') {
            return response()->json($isSlack
                ? ['response_type' => 'ephemeral', 'text' => 'Usage: `/librenms-ai <question>` (e.g. `/librenms-ai diagnose switch0-7`)']
                : ['ok' => false, 'error' => 'Empty question.']);
        }

        try {
            $ctx = ['page_path' => '/chatops/webhook'];
            if ($request->filled('device_id')) {
                $ctx['device_id'] = (int) $request->input('device_id');
            }
            $personaId = trim((string) $request->input('persona_id', '')) ?: null;
            $agent = AiAgentService::fromSettings(null, null, [], $personaId);
            $res = $agent->ask($question, [], $ctx);
            $reply = (string) ($res['reply'] ?? '');

            if ($isSlack) {
                return response()->json([
                    'response_type' => 'in_channel',
                    'text' => strlen($reply) > 3600 ? substr($reply, 0, 3550)."\n…(truncated)" : $reply,
                ]);
            }

            return response()->json([
                'ok' => true,
                'reply' => $reply,
                'tools_used' => count((array) ($res['tools_used'] ?? [])),
                'followups' => $res['followups'] ?? [],
            ]);
        } catch (Throwable $e) {
            return response()->json($isSlack
                ? ['response_type' => 'ephemeral', 'text' => 'LibreNMS AI error: '.$e->getMessage()]
                : ['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    public function autonomousFeed(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        return response()->json([
            'ok' => true,
            'items' => (new AutonomousFeedStore())->listItems(30),
        ]);
    }

    public function sendToWebhook(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $cfg = SettingsStore::all(true);
        $url = trim((string) ($cfg['digest_webhook_url'] ?? ''));
        if ($url === '') {
            return response()->json(['ok' => false, 'error' => 'No digest webhook URL is configured in AI Settings.'], 422);
        }

        $markdown = trim((string) $request->input('markdown', ''));
        if ($markdown === '') {
            return response()->json(['ok' => false, 'error' => 'Nothing to send.'], 422);
        }

        $username = (string) ($request->user()->username ?? 'NOC');
        $title = trim((string) $request->input('title', '')) ?: ('LibreNMS AI — Shared by '.$username);
        $channel = (string) ($cfg['digest_webhook_channel'] ?? DigestService::CHANNEL_SLACK);
        $chatId = (string) ($cfg['digest_telegram_chat_id'] ?? '');

        try {
            $res = (new DigestService())->sendWebhook($url, $channel, $title, $markdown, true, $chatId);

            return response()->json($res, ! empty($res['ok']) ? 200 : 422);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function getPreferences(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $userId = $this->resolveUserId($request->user());

        return response()->json([
            'ok' => true,
            'preferences' => (new UserPreferencesStore())->getForUser($userId),
        ]);
    }

    public function savePreferences(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $validated = $request->validate([
            'default_model_profile' => ['nullable', 'string', 'max:64'],
            'response_style' => ['nullable', 'string', 'in:concise,balanced,detailed'],
            'tools_display' => ['nullable', 'string', 'in:collapsed,expanded,hidden'],
            'personal_rules' => ['nullable', 'string', 'max:4000'],
            'enable_memories' => ['nullable', 'boolean'],
        ]);

        $validated['enable_memories'] = $request->has('enable_memories')
            ? $request->boolean('enable_memories')
            : true;

        $userId = $this->resolveUserId($request->user());
        $saved = (new UserPreferencesStore())->saveForUser($userId, $validated);

        return response()->json([
            'ok' => true,
            'preferences' => $saved,
        ]);
    }

    public function listKnowledge(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $user = $request->user();
        $userId = $this->resolveUserId($user);
        $kb = new KnowledgeStore();

        return response()->json([
            'ok' => true,
            'is_admin' => SettingsStore::isAdminUser($user),
            'personal_rules' => $kb->listUserRules($userId),
            'global_rules' => $kb->listGlobalRules(),
            'personal_patterns' => $kb->listUserPatterns($userId),
            'global_patterns' => $kb->listGlobalPatterns(),
        ]);
    }

    public function saveKnowledgeRule(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $validated = $request->validate([
            'text' => ['required', 'string', 'min:3', 'max:800'],
            'scope' => ['nullable', 'string', 'in:personal,global'],
            'source' => ['nullable', 'string', 'in:remember,auto_approved,manual'],
        ]);

        $user = $request->user();
        $scope = ($validated['scope'] ?? 'personal') === 'global' && SettingsStore::isAdminUser($user)
            ? 'global'
            : 'personal';
        $userId = $this->resolveUserId($user);
        $username = (string) ($user?->username ?? ('user_'.$userId));

        $rule = (new KnowledgeStore())->addRule(
            text: (string) $validated['text'],
            scope: $scope,
            userId: $userId,
            username: $username,
            source: (string) ($validated['source'] ?? 'remember'),
        );

        return response()->json(['ok' => true, 'rule' => $rule]);
    }

    public function deleteKnowledgeRule(Request $request, string $ruleId): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $user = $request->user();
        $scope = $request->input('scope', 'personal') === 'global' ? 'global' : 'personal';
        if ($scope === 'global') {
            abort_unless(SettingsStore::isAdminUser($user), 403);
        }

        $ok = (new KnowledgeStore())->deleteRule($ruleId, $scope, $this->resolveUserId($user));

        return response()->json(['ok' => $ok]);
    }

    public function saveKnowledgePattern(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $validated = $request->validate([
            'question' => ['required', 'string', 'min:3', 'max:400'],
            'tools' => ['required', 'array', 'min:1', 'max:15'],
            'tools.*' => ['string', 'max:120'],
            'note' => ['nullable', 'string', 'max:300'],
            'scope' => ['nullable', 'string', 'in:personal,global'],
        ]);

        $user = $request->user();
        $scope = ($validated['scope'] ?? 'personal') === 'global' && SettingsStore::isAdminUser($user)
            ? 'global'
            : 'personal';
        $userId = $this->resolveUserId($user);
        $username = (string) ($user?->username ?? ('user_'.$userId));

        $pattern = (new KnowledgeStore())->addPattern(
            question: (string) $validated['question'],
            tools: (array) $validated['tools'],
            note: (string) ($validated['note'] ?? ''),
            scope: $scope,
            userId: $userId,
            username: $username,
        );

        return response()->json(['ok' => true, 'pattern' => $pattern]);
    }

    public function deleteKnowledgePattern(Request $request, string $patternId): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $user = $request->user();
        $scope = $request->input('scope', 'personal') === 'global' ? 'global' : 'personal';
        if ($scope === 'global') {
            abort_unless(SettingsStore::isAdminUser($user), 403);
        }

        $ok = (new KnowledgeStore())->deletePattern($patternId, $scope, $this->resolveUserId($user));

        return response()->json(['ok' => $ok]);
    }

    public function approveAction(Request $request, string $actionId): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        $user = $request->user();
        abort_unless(SettingsStore::canUserUseAi($user), 403);

        $userId = $this->resolveUserId($user);
        $username = (string) ($user?->username ?? ('user_'.$userId));
        $mgr = new WriteActionManager();
        try {
            $action = $mgr->claimForExecution($userId, $actionId, $username);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => 'Approval persistence error: '.$e->getMessage()], 503);
        }
        if ($action === null) {
            return response()->json(['ok' => false, 'error' => 'Pending action not found, already claimed, or expired (15m TTL).'], 404);
        }

        $toolName = (string) ($action['tool'] ?? '');
        $toolArgs = is_array($action['arguments'] ?? null) ? $action['arguments'] : [];

        // Global Team Memory approval (admin-only, does not require Read-Write mode)
        if ($toolName === 'memory_save') {
            abort_unless(SettingsStore::isAdminUser($user), 403, 'Administrator privileges required to save Global Team Memories.');
            $memText = trim((string) ($toolArgs['text'] ?? ''));
            if ($memText === '') {
                return response()->json(['ok' => false, 'error' => 'Memory text cannot be empty.'], 422);
            }
            $saved = (new KnowledgeStore())->addRule($memText, 'global', $userId, $username, 'ai_auto', [
                'memory_class' => KnowledgeStore::CLASS_VALIDATED_INFRA,
                'review_status' => KnowledgeStore::REVIEW_APPROVED,
                'reviewed_by' => $username,
            ]);
            $mgr->markCompleted($userId, $actionId, ['saved' => true, 'scope' => 'global'], $username);
            WriteActionManager::logAuditEvent($username, 'memory_save_global', ['text' => $memText], true);

            return response()->json([
                'ok' => true,
                'tool' => $toolName,
                'output' => json_encode(['saved' => true, 'scope' => 'global', 'memory' => $saved], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            ]);
        }

        // Read-only SSH runner approvals do not require Read-Write mode
        if ($toolName === 'device_ssh_show') {
            abort_unless((bool) SettingsStore::get('enable_ssh_runner', false), 403, 'Read-Only SSH Runner is disabled.');
            try {
                $cfg = SettingsStore::all();
                $maxChars = (int) ($cfg['max_tool_chars'] ?? 14000);
                $res = DeviceSshService::fromSettings($user, $cfg)->runShowCommand($toolArgs, $maxChars);
                if (empty($res['isError'])) {
                    $mgr->markCompleted($userId, $actionId, ['tool' => $toolName], $username);
                } else {
                    $mgr->markFailed($userId, $actionId, (string) ($res['text'] ?? 'SSH command error'), $username);
                }

                return response()->json([
                    'ok' => empty($res['isError']),
                    'tool' => $toolName,
                    'output' => $res['text'],
                ]);
            } catch (Throwable $e) {
                $mgr->markFailed($userId, $actionId, $e->getMessage(), $username);

                return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
            }
        }

        abort_unless(SettingsStore::canUserWrite($user), 403, 'Read-Write mode and Administrator privileges are required.');

        if ((bool) SettingsStore::get('block_destructive_deletes', true) && WriteActionManager::isDestructiveTool($toolName)) {
            WriteActionManager::logAuditEvent($username, $toolName, $toolArgs, false);

            return response()->json(['ok' => false, 'error' => 'Blocked by Destructive-Delete Guard in AI Settings.'], 403);
        }

        try {
            $cfg = SettingsStore::all();
            $maxChars = (int) ($cfg['max_tool_chars'] ?? 14000);
            $extSlug = $action['ext_slug'] ?? null;
            $extOrig = $action['ext_orig_tool'] ?? null;

            if (is_string($extSlug) && $extSlug !== '' && is_string($extOrig) && $extOrig !== '') {
                $targetClient = null;
                foreach ((array) ($cfg['extra_mcp_servers'] ?? []) as $srv) {
                    if (is_array($srv) && ($srv['slug'] ?? '') === $extSlug && ! empty($srv['url'])) {
                        $targetClient = new McpClient(
                            url: McpClient::normalizeUrl((string) $srv['url']),
                            bearerToken: (string) ($srv['bearer_token'] ?? ''),
                            verifySsl: (bool) ($srv['verify_ssl'] ?? true),
                            timeout: max(5, min(60, (int) ($cfg['mcp_timeout'] ?? 30))),
                        );
                        break;
                    }
                }
                if ($targetClient === null) {
                    throw new \RuntimeException("External MCP server '{$extSlug}' is no longer configured.");
                }
                $res = $targetClient->callTool($extOrig, $toolArgs, $maxChars);
            } else {
                $res = McpClient::fromSettings($cfg)->callTool($toolName, $toolArgs, $maxChars);
            }

            $ok = empty($res['isError']);
            if ($ok) {
                $mgr->markCompleted($userId, $actionId, mb_strcut((string) ($res['text'] ?? ''), 0, 1000, 'UTF-8'), $username);
            } else {
                $mgr->markFailed($userId, $actionId, mb_strcut((string) ($res['text'] ?? 'Tool error'), 0, 500, 'UTF-8'), $username);
            }
            WriteActionManager::logAuditEvent($username, $toolName, $toolArgs, $ok);

            return response()->json([
                'ok' => $ok,
                'tool' => $toolName,
                'output' => $res['text'],
            ], $ok ? 200 : 422);
        } catch (Throwable $e) {
            $mgr->markFailed($userId, $actionId, $e->getMessage(), $username);
            WriteActionManager::logAuditEvent($username, $toolName, $toolArgs, false);

            return response()->json(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    public function cancelAction(Request $request, string $actionId): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        $user = $request->user();
        $userId = $this->resolveUserId($user);
        $username = (string) ($user?->username ?? ('user_'.$userId));
        (new WriteActionManager())->reject($userId, $actionId, $username, 'Cancelled by operator.');

        return response()->json(['ok' => true]);
    }

    public function listAttachments(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $userId = $this->resolveUserId($request->user());

        return response()->json([
            'ok' => true,
            'attachments' => (new AttachmentStore())->listForUser($userId),
        ]);
    }

    public function uploadAttachment(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $request->validate([
            'file' => ['required', 'file', 'max:15360'], // 15 MB
        ]);

        $file = $request->file('file');
        if ($file === null || ! $file->isValid()) {
            return response()->json(['ok' => false, 'error' => 'Invalid file upload.'], 422);
        }

        try {
            $userId = $this->resolveUserId($request->user());
            $meta = (new AttachmentStore())->storeFile(
                userId: $userId,
                tmpPath: $file->getRealPath(),
                originalName: $file->getClientOriginalName(),
                mimeType: (string) $file->getMimeType(),
            );

            return response()->json(['ok' => true, 'attachment' => $meta]);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function deleteAttachment(Request $request, string $attachmentId): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $ok = (new AttachmentStore())->deleteForUser($this->resolveUserId($request->user()), $attachmentId);

        return response()->json(['ok' => $ok]);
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

    public function conversations(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);

        $userId = $this->resolveUserId($request->user());
        $search = trim((string) $request->query('q', ''));
        $store = new ChatHistoryStore();

        return response()->json([
            'ok' => true,
            'conversations' => $store->listForUser($userId, $search),
        ]);
    }

    public function togglePinConversation(Request $request, string $conversationId): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);

        $userId = $this->resolveUserId($request->user());
        $pinned = (new ChatHistoryStore())->togglePinForUser($userId, $conversationId);
        if ($pinned === null) {
            return response()->json(['ok' => false, 'error' => 'Conversation not found.'], 404);
        }

        return response()->json(['ok' => true, 'pinned' => $pinned]);
    }

    public function showConversation(Request $request, string $conversationId): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);

        $userId = $this->resolveUserId($request->user());
        $conv = (new ChatHistoryStore())->getForUser($userId, $conversationId);
        if ($conv === null) {
            return response()->json(['ok' => false, 'error' => 'Conversation not found.'], 404);
        }

        return response()->json([
            'ok' => true,
            'conversation' => $conv,
        ]);
    }

    public function deleteConversation(Request $request, string $conversationId): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);

        $userId = $this->resolveUserId($request->user());
        $deleted = (new ChatHistoryStore())->deleteForUser($userId, $conversationId);

        return response()->json(['ok' => $deleted]);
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
            'conversation_id' => ['nullable', 'string', 'regex:/^c_[a-f0-9]{8,32}$/'],
            'model_profile' => ['nullable', 'string', 'max:64'],
            'attachment_ids' => ['nullable', 'array', 'max:5'],
            'attachment_ids.*' => ['string', 'regex:/^att_[a-f0-9]{16}$/'],
            'history' => ['nullable', 'array', 'max:20'],
            'history.*.role' => ['required_with:history', 'string', 'in:user,assistant'],
            'history.*.content' => ['required_with:history', 'string', 'max:12000'],
            'context' => ['nullable', 'array'],
            'context.device_id' => ['nullable', 'integer', 'min:1'],
            'context.alert_id' => ['nullable', 'integer', 'min:1'],
            'context.port_id' => ['nullable', 'integer', 'min:1'],
            'context.page_path' => ['nullable', 'string', 'max:300'],
        ]);

        $userId = $this->resolveUserId($request->user());
        $store = new ChatHistoryStore();
        $conversationId = isset($validated['conversation_id']) ? (string) $validated['conversation_id'] : null;

        // Prefer server-side per-user history when continuing an existing conversation
        $history = [];
        if ($conversationId !== null && $userId > 0) {
            $existing = $store->getForUser($userId, $conversationId);
            if ($existing !== null && is_array($existing['messages'] ?? null)) {
                foreach (array_slice($existing['messages'], -10) as $m) {
                    if (is_array($m) && ! empty($m['content'])) {
                        $history[] = [
                            'role' => ($m['role'] ?? '') === 'assistant' ? 'assistant' : 'user',
                            'content' => (string) $m['content'],
                        ];
                    }
                }
            } else {
                // Unknown or another user's ID -> force creation of a fresh private conversation
                $conversationId = null;
            }
        } elseif (is_array($validated['history'] ?? null)) {
            $history = $validated['history'];
        }

        $pageContext = is_array($validated['context'] ?? null) ? $validated['context'] : [];
        $attIds = is_array($validated['attachment_ids'] ?? null) ? $validated['attachment_ids'] : [];
        if ($attIds !== [] && $userId > 0) {
            $attCtx = (new AttachmentStore())->buildContextForQuery($userId, $attIds, (string) $validated['message']);
            if ($attCtx !== '') {
                $pageContext['attachment_context'] = $attCtx;
            }
        }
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
            $cfgAll = SettingsStore::all();
            if (! SettingsStore::isAdminUser($request->user()) && $userId > 0) {
                $budget = (new TokenUsageStore())->checkDailyBudget(
                    $userId,
                    (int) ($cfgAll['daily_token_limit'] ?? 0),
                    (int) ($cfgAll['daily_request_limit'] ?? 0)
                );
                if (! $budget['allowed']) {
                    return response()->json(['ok' => false, 'error' => $budget['reason'] ?? 'Daily AI budget exceeded.'], 429);
                }
            }

            $modelProfile = isset($validated['model_profile']) ? (string) $validated['model_profile'] : null;
            $personaId = trim((string) $request->input('persona_id', '')) ?: null;
            $investigationMode = trim((string) $request->input('investigation_mode', '')) ?: null;
            $userPrefs = (new UserPreferencesStore())->getForUser($userId);
            $agent = AiAgentService::fromSettingsForQuery($request->user(), (string) $validated['message'], $pageContext, $modelProfile, $userPrefs, $personaId, $investigationMode);
            $result = $agent->ask(
                question: (string) $validated['message'],
                history: $history,
                pageContext: $pageContext,
            );

            $promptTok = (int) ($result['usage']['prompt_tokens'] ?? 0);
            $compTok = (int) ($result['usage']['completion_tokens'] ?? 0);
            $totalTokens = $promptTok + $compTok;
            $meta = $totalTokens > 0 ? $totalTokens.' tokens' : '';

            $resolvedLlm = SettingsStore::resolveLlmConfig($modelProfile ?: ($userPrefs['default_model_profile'] ?? 'default'));
            $usageStore = new TokenUsageStore();
            if ($userId > 0) {
                $usageStore->record(
                    userId: $userId,
                    username: (string) ($request->user()?->username ?? ('user_'.$userId)),
                    model: (string) ($resolvedLlm['llm_model'] ?? ''),
                    promptTokens: $promptTok,
                    completionTokens: $compTok,
                    toolCalls: count($result['tools_used']),
                );
            }

            $savedConv = null;
            if ($userId > 0 && (bool) SettingsStore::get('enable_history', true)) {
                $savedConv = $store->appendExchange(
                    userId: $userId,
                    conversationId: $conversationId,
                    userMessage: (string) $validated['message'],
                    assistantReply: $result['reply'],
                    toolsUsed: $result['tools_used'],
                    images: $result['images'],
                    meta: $meta,
                );
            }

            return response()->json([
                'ok' => true,
                'conversation_id' => $savedConv['id'] ?? $conversationId,
                'conversation_title' => $savedConv['title'] ?? '',
                'reply' => $result['reply'],
                'tools_used' => $result['tools_used'],
                'evidence_links' => $result['evidence_links'] ?? [],
                'execution_meta' => $result['execution_meta'] ?? null,
                'images' => $result['images'],
                'followups' => $result['followups'] ?? [],
                'matched_skills' => $result['matched_skills'] ?? [],
                'suggested_hints' => $result['suggested_hints'] ?? [],
                'pending_actions' => $result['pending_actions'] ?? [],
                'usage' => $result['usage'],
                'my_total_tokens' => $usageStore->forUser($userId)['total_tokens'],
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
     * Streams live SSE progress events (status, tool_start, tool_done, done, error)
     * so the UI can show real-time investigation steps.
     */
    public function chatStream(Request $request): StreamedResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);

        $validated = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:6000'],
            'conversation_id' => ['nullable', 'string', 'regex:/^c_[a-f0-9]{8,32}$/'],
            'model_profile' => ['nullable', 'string', 'max:64'],
            'attachment_ids' => ['nullable', 'array', 'max:5'],
            'attachment_ids.*' => ['string', 'regex:/^att_[a-f0-9]{16}$/'],
            'context' => ['nullable', 'array'],
            'context.device_id' => ['nullable', 'integer', 'min:1'],
            'context.alert_id' => ['nullable', 'integer', 'min:1'],
            'context.port_id' => ['nullable', 'integer', 'min:1'],
            'context.page_path' => ['nullable', 'string', 'max:300'],
        ]);

        $user = $request->user();
        $userId = $this->resolveUserId($user);
        $message = (string) $validated['message'];
        $conversationId = isset($validated['conversation_id']) ? (string) $validated['conversation_id'] : null;
        $modelProfile = isset($validated['model_profile']) ? (string) $validated['model_profile'] : null;
        $personaId = trim((string) $request->input('persona_id', '')) ?: null;
        $investigationMode = trim((string) $request->input('investigation_mode', '')) ?: null;
        $attIds = is_array($validated['attachment_ids'] ?? null) ? $validated['attachment_ids'] : [];
        $pageContext = is_array($validated['context'] ?? null) ? $validated['context'] : [];
        if ($attIds !== [] && $userId > 0) {
            $attCtx = (new AttachmentStore())->buildContextForQuery($userId, $attIds, $message);
            if ($attCtx !== '') {
                $pageContext['attachment_context'] = $attCtx;
            }
        }

        return new StreamedResponse(function () use ($user, $userId, $message, $conversationId, $modelProfile, $personaId, $investigationMode, $pageContext): void {
            $sendSse = static function (string $event, array $payload): void {
                echo "event: {$event}\n";
                echo 'data: '.json_encode($payload, JSON_UNESCAPED_SLASHES)."\n\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                @flush();
            };

            if (! SettingsStore::isConfigured()) {
                $sendSse('error', ['error' => 'LibreNMS AI is not configured yet. Please configure the MCP server and LLM provider in Plugin Settings.']);

                return;
            }

            $store = new ChatHistoryStore();
            $history = [];
            if ($conversationId !== null && $userId > 0) {
                $existing = $store->getForUser($userId, $conversationId);
                if ($existing !== null && is_array($existing['messages'] ?? null)) {
                    foreach (array_slice($existing['messages'], -10) as $m) {
                        if (is_array($m) && ! empty($m['content'])) {
                            $history[] = [
                                'role' => ($m['role'] ?? '') === 'assistant' ? 'assistant' : 'user',
                                'content' => (string) $m['content'],
                            ];
                        }
                    }
                } else {
                    $conversationId = null;
                }
            }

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
                $cfgAll = SettingsStore::all();
                if (! SettingsStore::isAdminUser($user) && $userId > 0) {
                    $budget = (new TokenUsageStore())->checkDailyBudget(
                        $userId,
                        (int) ($cfgAll['daily_token_limit'] ?? 0),
                        (int) ($cfgAll['daily_request_limit'] ?? 0)
                    );
                    if (! $budget['allowed']) {
                        $sendSse('error', ['error' => $budget['reason'] ?? 'Daily AI budget exceeded.']);

                        return;
                    }
                }

                $userPrefs = (new UserPreferencesStore())->getForUser($userId);
                $agent = AiAgentService::fromSettingsForQuery($user, $message, $pageContext, $modelProfile, $userPrefs, $personaId, $investigationMode);
                $result = $agent->ask(
                    question: $message,
                    history: $history,
                    pageContext: $pageContext,
                    onProgress: static function (array $ev) use ($sendSse): void {
                        $sendSse('progress', $ev);
                    }
                );

                $promptTok = (int) ($result['usage']['prompt_tokens'] ?? 0);
                $compTok = (int) ($result['usage']['completion_tokens'] ?? 0);
                $totalTokens = $promptTok + $compTok;
                $meta = $totalTokens > 0 ? $totalTokens.' tokens' : '';

                $resolvedLlm = SettingsStore::resolveLlmConfig($modelProfile ?: ($userPrefs['default_model_profile'] ?? 'default'));
                $usageStore = new TokenUsageStore();
                if ($userId > 0) {
                    $usageStore->record(
                        userId: $userId,
                        username: (string) ($user?->username ?? ('user_'.$userId)),
                        model: (string) ($resolvedLlm['llm_model'] ?? ''),
                        promptTokens: $promptTok,
                        completionTokens: $compTok,
                        toolCalls: count($result['tools_used']),
                    );
                }

                $savedConv = null;
                if ($userId > 0 && (bool) SettingsStore::get('enable_history', true)) {
                    $savedConv = $store->appendExchange(
                        userId: $userId,
                        conversationId: $conversationId,
                        userMessage: $message,
                        assistantReply: $result['reply'],
                        toolsUsed: $result['tools_used'],
                        images: $result['images'],
                        meta: $meta,
                    );
                }

                $sendSse('done', [
                    'ok' => true,
                    'conversation_id' => $savedConv['id'] ?? $conversationId,
                    'conversation_title' => $savedConv['title'] ?? '',
                    'reply' => $result['reply'],
                    'tools_used' => $result['tools_used'],
                    'images' => $result['images'],
                    'followups' => $result['followups'] ?? [],
                    'matched_skills' => $result['matched_skills'] ?? [],
                    'suggested_hints' => $result['suggested_hints'] ?? [],
                    'pending_actions' => $result['pending_actions'] ?? [],
                    'usage' => $result['usage'],
                    'my_total_tokens' => $usageStore->forUser($userId)['total_tokens'],
                    'steps' => $result['steps'],
                ]);
            } catch (Throwable $e) {
                $sendSse('error', ['error' => $e->getMessage()]);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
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

    private function resolveUserId(mixed $user): int
    {
        if ($user === null) {
            return 0;
        }
        if (isset($user->user_id) && is_numeric($user->user_id)) {
            return (int) $user->user_id;
        }
        if (method_exists($user, 'getAuthIdentifier')) {
            return (int) $user->getAuthIdentifier();
        }

        return (int) ($user->id ?? 0);
    }

    /**
     * Lightweight hostname => device_id map (authorized devices only) for clickable links in AI answers.
     *
     * @return array<string, int>
     */
    private function getAuthorizedDeviceLinkMap(mixed $user, int $limit = 500): array
    {
        if (! class_exists(Device::class) || $user === null) {
            return [];
        }

        try {
            $query = Device::query()->select(['device_id', 'hostname'])->limit($limit);
            if (method_exists(Device::class, 'scopeHasAccess')) {
                $query->hasAccess($user);
            }

            $map = [];
            foreach ($query->get() as $d) {
                $h = trim((string) ($d->hostname ?? ''));
                if ($h !== '' && strlen($h) >= 3) {
                    $map[$h] = (int) $d->device_id;
                }
            }

            return $map;
        } catch (Throwable) {
            return [];
        }
    }

    public function createShare(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:180'],
            'question' => ['nullable', 'string', 'max:2000'],
            'reply' => ['required', 'string', 'min:1', 'max:60000'],
            'tools_used' => ['nullable', 'array'],
            'images' => ['nullable', 'array'],
            'matched_skills' => ['nullable', 'array'],
        ]);

        $user = $request->user();
        $userId = $this->resolveUserId($user);
        $username = (string) ($user?->username ?? ('user_'.$userId));

        $deviceIds = [];
        foreach ((array) ($validated['tools_used'] ?? []) as $tu) {
            if (is_array($tu) && ! empty($tu['arguments']['device_id'])) {
                $deviceIds[] = (int) $tu['arguments']['device_id'];
            }
        }
        $deviceIds = array_values(array_unique(array_filter($deviceIds, static fn (int $v): bool => $v > 0)));

        $snap = (new SharedInvestigationStore())->create([
            'title' => $validated['title'] ?? mb_substr(trim((string) ($validated['question'] ?? 'LibreNMS AI Investigation')), 0, 120),
            'question' => $validated['question'] ?? '',
            'reply' => SecurityGuardService::redactSecrets((string) $validated['reply']),
            'tools_used' => $validated['tools_used'] ?? [],
            'device_ids' => $deviceIds,
            'images' => $validated['images'] ?? [],
            'matched_skills' => $validated['matched_skills'] ?? [],
            'created_by' => $username,
            'created_by_id' => $userId,
        ]);

        return response()->json([
            'ok' => true,
            'id' => $snap['id'],
            'url' => route('ai_plugin.share.view', ['shareId' => $snap['id']]),
        ]);
    }

    public function viewShared(Request $request, string $shareId): View
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $snapshot = (new SharedInvestigationStore())->get($shareId);
        abort_if($snapshot === null, 404, 'Shared investigation snapshot not found or revoked.');

        $user = $request->user();
        $userId = $this->resolveUserId($user);
        $isAdmin = SettingsStore::isAdminUser($user);
        $isGlobalRead = $user !== null && method_exists($user, 'hasGlobalRead') && $user->hasGlobalRead();

        // Enforce per-device LibreNMS RBAC on shared investigations for scoped users
        $snapDeviceIds = array_values(array_filter(array_map('intval', (array) ($snapshot['device_ids'] ?? [])), static fn (int $v): bool => $v > 0));
        if (! $isAdmin && ! $isGlobalRead && $snapDeviceIds !== [] && ((int) ($snapshot['created_by_id'] ?? -1) !== $userId) && class_exists(Device::class)) {
            $allowedIds = Device::hasAccess($user)->whereIn('device_id', $snapDeviceIds)->pluck('device_id')->map(static fn ($v) => (int) $v)->all();
            if (count($allowedIds) < count($snapDeviceIds)) {
                abort(403, 'Access denied: this shared investigation references devices outside your LibreNMS RBAC scope.');
            }
        }

        $canRevoke = $isAdmin || ((int) ($snapshot['created_by_id'] ?? -1) === $userId);

        return view('ai_plugin::chat.shared', [
            'snapshot' => $snapshot,
            'canRevoke' => $canRevoke,
        ]);
    }

    public function deleteShared(Request $request, string $shareId): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $store = new SharedInvestigationStore();
        $snapshot = $store->get($shareId);
        if ($snapshot === null) {
            return response()->json(['ok' => false, 'error' => 'Not found.'], 404);
        }

        $user = $request->user();
        $userId = $this->resolveUserId($user);
        if (! SettingsStore::isAdminUser($user) && ((int) ($snapshot['created_by_id'] ?? -1) !== $userId)) {
            return response()->json(['ok' => false, 'error' => 'Forbidden.'], 403);
        }

        return response()->json(['ok' => $store->delete($shareId)]);
    }

    public function submitFeedback(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $validated = $request->validate([
            'rating' => ['required', 'string', 'in:up,down'],
            'reason' => ['nullable', 'string', 'max:300'],
            'model' => ['nullable', 'string', 'max:80'],
            'steps' => ['nullable', 'integer', 'min:0', 'max:30'],
            'matched_skills' => ['nullable', 'array'],
        ]);

        $user = $request->user();
        $userId = $this->resolveUserId($user);
        $username = (string) ($user?->username ?? ('user_'.$userId));

        $entry = (new FeedbackStore())->record(
            rating: (string) $validated['rating'],
            reason: (string) ($validated['reason'] ?? ''),
            model: (string) ($validated['model'] ?? 'default'),
            steps: (int) ($validated['steps'] ?? 0),
            matchedSkills: (array) ($validated['matched_skills'] ?? []),
            userId: $userId,
            username: $username,
        );

        return response()->json(['ok' => true, 'feedback' => $entry]);
    }

    public function appendDeviceNote(Request $request, int $deviceId): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $validated = $request->validate([
            'note' => ['required', 'string', 'min:5', 'max:8000'],
        ]);

        if (! class_exists(Device::class)) {
            return response()->json(['ok' => false, 'error' => 'Device model unavailable.'], 500);
        }

        $device = Device::query()->find($deviceId);
        if ($device === null) {
            return response()->json(['ok' => false, 'error' => 'Device not found.'], 404);
        }

        $user = $request->user();
        if (! SettingsStore::isAdminUser($user) && ! Gate::allows('update', $device)) {
            return response()->json(['ok' => false, 'error' => 'Only administrators or device editors can update Device Notes.'], 403);
        }

        $username = (string) ($user?->username ?? 'noc');
        $stamp = gmdate('Y-m-d H:i').' UTC';
        $cleanNote = trim((string) $validated['note']);
        if (mb_strlen($cleanNote) > 3500) {
            $cleanNote = mb_substr($cleanNote, 0, 3500)."\n...[truncated]";
        }
        $block = "\n--- [LibreNMS AI RCA — {$stamp} by {$username}] ---\n{$cleanNote}\n";
        $existing = trim((string) ($device->notes ?? ''));
        $device->notes = $existing === '' ? ltrim($block) : ($existing."\n".$block);
        $device->save();

        WriteActionManager::logAuditEvent($username, 'device_note_append', ['device_id' => $deviceId], true);

        return response()->json(['ok' => true, 'device_id' => $deviceId]);
    }

    public function listBackgroundInvestigations(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $user = $request->user();
        $userId = $this->resolveUserId($user);
        $isAdmin = SettingsStore::isAdminUser($user);

        return response()->json([
            'ok' => true,
            'investigations' => (new BackgroundInvestigationStore())->listForUser($userId, $isAdmin),
        ]);
    }

    public function queueBackgroundInvestigation(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $validated = $request->validate([
            'question' => ['required', 'string', 'min:3', 'max:6000'],
            'priority' => ['nullable', 'string', 'in:live_incident,normal,scheduled_report'],
            'page_context' => ['nullable', 'array'],
            'model_profile' => ['nullable', 'string', 'max:64'],
            'persona_id' => ['nullable', 'string', 'max:64'],
        ]);

        $user = $request->user();
        $userId = $this->resolveUserId($user);
        $username = (string) ($user?->username ?? ('user_'.$userId));

        try {
            $job = (new BackgroundInvestigationStore())->enqueue(
                userId: $userId,
                username: $username,
                question: (string) $validated['question'],
                pageContext: (array) ($validated['page_context'] ?? []),
                priority: (string) ($validated['priority'] ?? BackgroundInvestigationStore::PRIORITY_NORMAL),
                modelProfile: isset($validated['model_profile']) ? (string) $validated['model_profile'] : 'auto',
                personaId: isset($validated['persona_id']) ? (string) $validated['persona_id'] : null,
            );

            return response()->json(['ok' => true, 'investigation' => $job]);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 429);
        }
    }

    public function showBackgroundInvestigation(Request $request, string $jobId): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $user = $request->user();
        $job = (new BackgroundInvestigationStore())->get($jobId, $this->resolveUserId($user), SettingsStore::isAdminUser($user));
        if ($job === null) {
            return response()->json(['ok' => false, 'error' => 'Background investigation not found.'], 404);
        }

        return response()->json(['ok' => true, 'investigation' => $job]);
    }

    public function cancelBackgroundInvestigation(Request $request, string $jobId): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $user = $request->user();
        $ok = (new BackgroundInvestigationStore())->cancel($jobId, $this->resolveUserId($user), SettingsStore::isAdminUser($user));

        return response()->json(['ok' => $ok], $ok ? 200 : 404);
    }

    /**
     * Regenerates an explanation directly from previously collected evidence without repeating
     * any LibreNMS / plugin / MCP tool calls (v2.19.0 — Section 10).
     */
    public function regenerateExplanation(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $validated = $request->validate([
            'question' => ['required', 'string', 'max:4000'],
            'previous_reply' => ['required', 'string', 'max:24000'],
            'style' => ['nullable', 'string', 'in:concise,detailed,executive'],
            'model_profile' => ['nullable', 'string', 'max:64'],
        ]);

        $style = (string) ($validated['style'] ?? 'concise');
        $stylePrompt = match ($style) {
            'detailed' => 'Provide a deeper technical breakdown with exact CLI verification steps.',
            'executive' => 'Write a brief executive/NOC shift summary focusing on impact, probable root cause, and next actions.',
            default => 'Rewrite more concisely and clearly with bullet points: Confirmed evidence, Missing info, Hypotheses, and Recommended actions.',
        };

        try {
            $cfg = SettingsStore::resolveLlmConfig(isset($validated['model_profile']) ? (string) $validated['model_profile'] : null);
            $llm = LlmClient::fromSettings($cfg);
            $res = $llm->chat(
                'You are LibreNMS AI. Re-explain the existing investigation below using ONLY the already-collected evidence. Do NOT invent new metrics or claim new tool calls. '.$stylePrompt,
                [
                    [
                        'role' => 'user',
                        'content' => "Original question:\n".$validated['question']."\n\nPreviously collected analysis & evidence:\n".$validated['previous_reply'],
                    ],
                ],
                []
            );

            return response()->json([
                'ok' => true,
                'reply' => trim((string) ($res['content'] ?? '')),
                'regenerated_without_collection' => true,
                'style' => $style,
            ]);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    public function proactiveDashboard(Request $request): View
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $force = $request->boolean('refresh');
        $snapshot = ProactiveHealthService::forUser($request->user())->snapshot($force);

        return view('ai_plugin::dashboard.proactive', [
            'snapshot' => $snapshot,
        ]);
    }

    public function proactiveDashboardData(Request $request): JsonResponse
    {
        abort_unless(AiServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::canUserUseAi($request->user()), 403);

        $force = $request->boolean('refresh');

        return response()->json([
            'ok' => true,
            'snapshot' => ProactiveHealthService::forUser($request->user())->snapshot($force),
        ]);
    }
}
