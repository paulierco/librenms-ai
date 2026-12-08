<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use App\Models\Plugin;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Persists LibreNMS AI plugin settings in LibreNMS's `plugins.settings` JSON column
 * (no custom DB migrations needed), encrypts MCP bearer tokens and LLM API keys at rest,
 * and falls back to `.env` / `config('ai_plugin.*')`.
 */
final class SettingsStore
{
    public const PLUGIN_NAME = 'ai';
    public const CONFIG_KEY = 'ai_plugin';

    public const PROVIDER_OPENAI_COMPAT = 'openai_compatible';
    public const PROVIDER_ANTHROPIC = 'anthropic';
    public const PROVIDER_GEMINI = 'gemini';

    public const FILTER_SMART = 'smart';
    public const FILTER_ALL = 'all';
    public const MODE_READ_ONLY = 'read_only';
    public const MODE_READ_WRITE = 'read_write';
    public const BACKEND_NATIVE_FIRST = 'native_first';
    public const BACKEND_NATIVE_ONLY = 'native_only';
    public const BACKEND_MCP_ONLY = 'mcp_only';

    public const DEFAULT_SYSTEM_PROMPT = <<<'PROMPT'
You are LibreNMS AI, an expert read-only Network Operations (NOC) and SRE assistant embedded inside LibreNMS.
You have access to live LibreNMS tools via MCP, including alerts, alert rules, devices, ports, BGP/OSPF/VRF, ARP/FDB tables, sensors, syslogs, eventlogs, graphs, and Oxidized device configurations.

Guidelines:
- Always investigate using the MCP tools before guessing. Never fabricate hostnames, IPs, interfaces, or alert details.
- You are strictly READ-ONLY. Never claim to have modified a device, acknowledged an alert, or changed a configuration.
- When troubleshooting an alert or device issue, correlate multiple signals when relevant: active alerts, recent eventlogs/syslogs, interface status/errors, routing state, and Oxidized configuration (or recent config changes).
- Present concise, structured answers with clear root-cause hypotheses and concrete next diagnostic steps for the engineer.
- If a tool returns truncated output, mention that and narrow your follow-up query if needed.
PROMPT;

    /** @var array<string, mixed>|null */
    private static ?array $memo = null;

    /**
     * @return array<string, mixed>
     */
    public static function all(bool $fresh = false): array
    {
        if (! $fresh && self::$memo !== null) {
            return self::$memo;
        }

        $cfgKey = self::CONFIG_KEY;
        $defaults = [
            'data_backend' => self::normalizeDataBackend((string) self::cfg($cfgKey.'.data_backend', self::BACKEND_NATIVE_FIRST)),
            'mcp_url' => rtrim((string) self::cfg($cfgKey.'.mcp_url', ''), '/'),
            'mcp_bearer_token' => trim((string) self::cfg($cfgKey.'.mcp_bearer_token', '')),
            'mcp_verify_ssl' => (bool) self::cfg($cfgKey.'.mcp_verify_ssl', true),
            'mcp_timeout' => self::clampInt((int) self::cfg($cfgKey.'.mcp_timeout', 30), 5, 120),
            'has_db_mcp_token' => false,

            'llm_provider' => self::normalizeProvider((string) self::cfg($cfgKey.'.llm_provider', self::PROVIDER_OPENAI_COMPAT)),
            'llm_base_url' => rtrim((string) self::cfg($cfgKey.'.llm_base_url', 'https://api.openai.com/v1'), '/'),
            'llm_api_key' => trim((string) self::cfg($cfgKey.'.llm_api_key', '')),
            'llm_model' => trim((string) self::cfg($cfgKey.'.llm_model', 'gpt-4o-mini')),
            'llm_temperature' => self::clampFloat((float) self::cfg($cfgKey.'.llm_temperature', 0.2), 0.0, 1.0),
            'llm_max_tokens' => self::clampInt((int) self::cfg($cfgKey.'.llm_max_tokens', 8192), 512, 32768),
            'llm_verify_ssl' => (bool) self::cfg($cfgKey.'.llm_verify_ssl', true),
            'llm_timeout' => self::clampInt((int) self::cfg($cfgKey.'.llm_timeout', 90), 10, 300),
            'has_db_llm_key' => false,

            'max_tool_steps' => self::clampInt((int) self::cfg($cfgKey.'.max_tool_steps', 8), 1, 15),
            'max_tool_chars' => self::clampInt((int) self::cfg($cfgKey.'.max_tool_chars', 14000), 2000, 40000),
            'tool_filter_mode' => self::normalizeFilterMode((string) self::cfg($cfgKey.'.tool_filter_mode', self::FILTER_SMART)),
            'enable_plugin_bridges' => (bool) self::cfg($cfgKey.'.enable_plugin_bridges', true),
            'enable_self_diagnostics' => (bool) self::cfg($cfgKey.'.enable_self_diagnostics', true),
            'enabled_bridges' => ['graylog' => true, 'nautobot' => true, 'akvorado-flow' => true, 'semaphore' => true, 'mtr' => true, 'webssh' => true],
            'enable_streaming' => (bool) self::cfg($cfgKey.'.enable_streaming', true),
            'enable_clickable_links' => (bool) self::cfg($cfgKey.'.enable_clickable_links', true),
            'enable_export' => (bool) self::cfg($cfgKey.'.enable_export', true),
            'enable_slash_runbooks' => (bool) self::cfg($cfgKey.'.enable_slash_runbooks', true),
            'enable_history' => (bool) self::cfg($cfgKey.'.enable_history', true),
            'enable_memories' => (bool) self::cfg($cfgKey.'.enable_memories', true),
            'enable_net_diag' => (bool) self::cfg($cfgKey.'.enable_net_diag', false),
            'history_max_conversations' => self::clampInt((int) self::cfg($cfgKey.'.history_max_conversations', 30), 5, 100),
            'history_retention_days' => self::clampInt((int) self::cfg($cfgKey.'.history_retention_days', 0), 0, 365),
            'allowed_access' => self::normalizeAccess((string) self::cfg($cfgKey.'.allowed_access', 'all')),
            'access_mode' => self::normalizeAccessMode((string) self::cfg($cfgKey.'.access_mode', self::MODE_READ_ONLY)),
            'require_write_confirmation' => (bool) self::cfg($cfgKey.'.require_write_confirmation', true),
            'block_destructive_deletes' => (bool) self::cfg($cfgKey.'.block_destructive_deletes', true),
            'report_header_title' => trim((string) self::cfg($cfgKey.'.report_header_title', 'LibreNMS AI — Investigation Report')) ?: 'LibreNMS AI — Investigation Report',
            'report_include_tools' => (bool) self::cfg($cfgKey.'.report_include_tools', true),
            'device_tab' => (bool) self::cfg($cfgKey.'.device_tab', true),
            'navbar_button' => (bool) self::cfg($cfgKey.'.navbar_button', true),
            'system_prompt' => trim((string) self::cfg($cfgKey.'.system_prompt', '')) ?: self::DEFAULT_SYSTEM_PROMPT,
            'knowledge_rules' => trim((string) self::cfg($cfgKey.'.knowledge_rules', '')),
            'model_profiles' => [],
            'extra_mcp_servers' => [],
            'custom_runbooks' => [],
            'digest_webhook_url' => '',
            'digest_webhook_channel' => DigestService::CHANNEL_SLACK,
            'digest_telegram_chat_id' => '',

            'enable_web_search' => false,
            'web_search_provider' => WebSearchService::PROVIDER_DUCKDUCKGO,
            'web_search_searxng_url' => '',
            'web_search_api_key' => '',
            'has_db_web_search_key' => false,
            'web_proxy_url' => '',
            'web_proxy_for_llm' => false,

            'enable_ssh_runner' => false,
            'ssh_username' => '',
            'ssh_password' => '',
            'has_db_ssh_password' => false,
            'ssh_private_key' => '',
            'has_db_ssh_key' => false,
            'ssh_port' => 22,
            'ssh_timeout' => 15,
            'ssh_approval_mode' => DeviceSshService::APPROVAL_REQUIRE,

            'daily_token_limit' => 0,
            'daily_request_limit' => 0,
            'custom_personas' => [],

            'ticket_provider' => TicketingService::PROVIDER_NONE,
            'ticket_url' => '',
            'ticket_project' => '',
            'ticket_username' => '',
            'ticket_api_token' => '',
            'has_db_ticket_token' => false,
            'ticket_glpi_app_token' => '',

            'chatops_enabled' => false,
            'chatops_token' => '',
            'has_db_chatops_token' => false,
        ];

        $stored = self::readRawDbSettings();
        if ($stored === []) {
            return self::$memo = $defaults;
        }

        if (isset($stored['data_backend']) && is_string($stored['data_backend'])) {
            $defaults['data_backend'] = self::normalizeDataBackend($stored['data_backend']);
        }
        if (isset($stored['mcp_url']) && is_string($stored['mcp_url'])) {
            $defaults['mcp_url'] = rtrim(trim($stored['mcp_url']), '/');
        }
        if (! empty($stored['mcp_bearer_token_encrypted']) && is_string($stored['mcp_bearer_token_encrypted'])) {
            $decrypted = self::decryptSecret($stored['mcp_bearer_token_encrypted']);
            if ($decrypted !== '') {
                $defaults['mcp_bearer_token'] = $decrypted;
                $defaults['has_db_mcp_token'] = true;
            }
        }
        if (array_key_exists('mcp_verify_ssl', $stored)) {
            $defaults['mcp_verify_ssl'] = (bool) $stored['mcp_verify_ssl'];
        }
        if (isset($stored['mcp_timeout']) && is_numeric($stored['mcp_timeout'])) {
            $defaults['mcp_timeout'] = self::clampInt((int) $stored['mcp_timeout'], 5, 120);
        }

        if (isset($stored['llm_provider']) && is_string($stored['llm_provider'])) {
            $defaults['llm_provider'] = self::normalizeProvider($stored['llm_provider']);
        }
        if (isset($stored['llm_base_url']) && is_string($stored['llm_base_url'])) {
            $defaults['llm_base_url'] = rtrim(trim($stored['llm_base_url']), '/');
        }
        if (! empty($stored['llm_api_key_encrypted']) && is_string($stored['llm_api_key_encrypted'])) {
            $decrypted = self::decryptSecret($stored['llm_api_key_encrypted']);
            if ($decrypted !== '') {
                $defaults['llm_api_key'] = $decrypted;
                $defaults['has_db_llm_key'] = true;
            }
        }
        if (isset($stored['llm_model']) && is_string($stored['llm_model'])) {
            $defaults['llm_model'] = trim($stored['llm_model']);
        }
        if (isset($stored['llm_temperature']) && is_numeric($stored['llm_temperature'])) {
            $defaults['llm_temperature'] = self::clampFloat((float) $stored['llm_temperature'], 0.0, 1.0);
        }
        if (isset($stored['llm_max_tokens']) && is_numeric($stored['llm_max_tokens'])) {
            $defaults['llm_max_tokens'] = self::clampInt((int) $stored['llm_max_tokens'], 512, 32768);
        }
        if (array_key_exists('llm_verify_ssl', $stored)) {
            $defaults['llm_verify_ssl'] = (bool) $stored['llm_verify_ssl'];
        }
        if (isset($stored['llm_timeout']) && is_numeric($stored['llm_timeout'])) {
            $defaults['llm_timeout'] = self::clampInt((int) $stored['llm_timeout'], 10, 300);
        }

        if (isset($stored['max_tool_steps']) && is_numeric($stored['max_tool_steps'])) {
            $defaults['max_tool_steps'] = self::clampInt((int) $stored['max_tool_steps'], 1, 15);
        }
        if (isset($stored['max_tool_chars']) && is_numeric($stored['max_tool_chars'])) {
            $defaults['max_tool_chars'] = self::clampInt((int) $stored['max_tool_chars'], 2000, 40000);
        }
        if (isset($stored['tool_filter_mode']) && is_string($stored['tool_filter_mode'])) {
            $defaults['tool_filter_mode'] = self::normalizeFilterMode($stored['tool_filter_mode']);
        }
        if (array_key_exists('enable_plugin_bridges', $stored)) {
            $defaults['enable_plugin_bridges'] = (bool) $stored['enable_plugin_bridges'];
        }
        if (isset($stored['enabled_bridges']) && is_array($stored['enabled_bridges'])) {
            foreach ($stored['enabled_bridges'] as $bKey => $bVal) {
                if (is_string($bKey) && preg_match('/^[a-z0-9_-]{2,48}$/i', $bKey)) {
                    $defaults['enabled_bridges'][$bKey] = (bool) $bVal;
                }
            }
        }
        foreach (['enable_self_diagnostics', 'require_write_confirmation', 'block_destructive_deletes', 'enable_streaming', 'enable_clickable_links', 'enable_export', 'enable_slash_runbooks', 'enable_history', 'report_include_tools', 'device_tab', 'navbar_button'] as $bk) {
            if (array_key_exists($bk, $stored)) {
                $defaults[$bk] = (bool) $stored[$bk];
            }
        }
        if (isset($stored['history_max_conversations']) && is_numeric($stored['history_max_conversations'])) {
            $defaults['history_max_conversations'] = self::clampInt((int) $stored['history_max_conversations'], 5, 100);
        }
        if (isset($stored['history_retention_days']) && is_numeric($stored['history_retention_days'])) {
            $defaults['history_retention_days'] = self::clampInt((int) $stored['history_retention_days'], 0, 365);
        }
        if (isset($stored['allowed_access']) && is_string($stored['allowed_access'])) {
            $defaults['allowed_access'] = self::normalizeAccess($stored['allowed_access']);
        }
        if (isset($stored['access_mode']) && is_string($stored['access_mode'])) {
            $defaults['access_mode'] = self::normalizeAccessMode($stored['access_mode']);
        }
        if (isset($stored['report_header_title']) && is_string($stored['report_header_title']) && trim($stored['report_header_title']) !== '') {
            $defaults['report_header_title'] = trim($stored['report_header_title']);
        }
        if (isset($stored['system_prompt']) && is_string($stored['system_prompt']) && trim($stored['system_prompt']) !== '') {
            $defaults['system_prompt'] = trim($stored['system_prompt']);
        }
        if (isset($stored['knowledge_rules']) && is_string($stored['knowledge_rules'])) {
            $defaults['knowledge_rules'] = trim($stored['knowledge_rules']);
        }
        if (isset($stored['model_profiles']) && is_array($stored['model_profiles'])) {
            $defaults['model_profiles'] = self::hydrateModelProfiles($stored['model_profiles']);
        }
        if (isset($stored['extra_mcp_servers']) && is_array($stored['extra_mcp_servers'])) {
            $defaults['extra_mcp_servers'] = self::hydrateExtraMcpServers($stored['extra_mcp_servers']);
        }
        if (isset($stored['custom_runbooks']) && is_array($stored['custom_runbooks'])) {
            $defaults['custom_runbooks'] = self::sanitizeRunbooks($stored['custom_runbooks']);
        }
        if (isset($stored['digest_webhook_url']) && is_string($stored['digest_webhook_url'])) {
            $defaults['digest_webhook_url'] = trim($stored['digest_webhook_url']);
        }
        if (isset($stored['digest_webhook_channel']) && is_string($stored['digest_webhook_channel'])) {
            $defaults['digest_webhook_channel'] = DigestService::normalizeChannel($stored['digest_webhook_channel']);
        }
        if (isset($stored['digest_telegram_chat_id']) && is_string($stored['digest_telegram_chat_id'])) {
            $defaults['digest_telegram_chat_id'] = trim($stored['digest_telegram_chat_id']);
        }
        if (array_key_exists('enable_web_search', $stored)) {
            $defaults['enable_web_search'] = (bool) $stored['enable_web_search'];
        }
        if (isset($stored['web_search_provider']) && is_string($stored['web_search_provider'])) {
            $defaults['web_search_provider'] = WebSearchService::normalizeProvider($stored['web_search_provider']);
        }
        if (isset($stored['web_search_searxng_url']) && is_string($stored['web_search_searxng_url'])) {
            $defaults['web_search_searxng_url'] = rtrim(trim($stored['web_search_searxng_url']), '/');
        }
        if (! empty($stored['web_search_api_key_encrypted']) && is_string($stored['web_search_api_key_encrypted'])) {
            $dec = self::decryptSecret($stored['web_search_api_key_encrypted']);
            if ($dec !== '') {
                $defaults['web_search_api_key'] = $dec;
                $defaults['has_db_web_search_key'] = true;
            }
        }
        if (! empty($stored['web_proxy_url_encrypted']) && is_string($stored['web_proxy_url_encrypted'])) {
            $defaults['web_proxy_url'] = trim(self::decryptSecret($stored['web_proxy_url_encrypted']));
        } elseif (isset($stored['web_proxy_url']) && is_string($stored['web_proxy_url'])) {
            $defaults['web_proxy_url'] = trim($stored['web_proxy_url']);
        }
        if (array_key_exists('web_proxy_for_llm', $stored)) {
            $defaults['web_proxy_for_llm'] = (bool) $stored['web_proxy_for_llm'];
        }

        if (array_key_exists('enable_ssh_runner', $stored)) {
            $defaults['enable_ssh_runner'] = (bool) $stored['enable_ssh_runner'];
        }
        if (isset($stored['ssh_username']) && is_string($stored['ssh_username'])) {
            $defaults['ssh_username'] = trim($stored['ssh_username']);
        }
        if (! empty($stored['ssh_password_encrypted']) && is_string($stored['ssh_password_encrypted'])) {
            $dec = self::decryptSecret($stored['ssh_password_encrypted']);
            if ($dec !== '') {
                $defaults['ssh_password'] = $dec;
                $defaults['has_db_ssh_password'] = true;
            }
        }
        if (! empty($stored['ssh_private_key_encrypted']) && is_string($stored['ssh_private_key_encrypted'])) {
            $dec = self::decryptSecret($stored['ssh_private_key_encrypted']);
            if ($dec !== '') {
                $defaults['ssh_private_key'] = $dec;
                $defaults['has_db_ssh_key'] = true;
            }
        }
        if (isset($stored['ssh_port']) && is_numeric($stored['ssh_port'])) {
            $defaults['ssh_port'] = self::clampInt((int) $stored['ssh_port'], 1, 65535);
        }
        if (isset($stored['ssh_timeout']) && is_numeric($stored['ssh_timeout'])) {
            $defaults['ssh_timeout'] = self::clampInt((int) $stored['ssh_timeout'], 5, 60);
        }
        if (isset($stored['ssh_approval_mode']) && is_string($stored['ssh_approval_mode'])) {
            $defaults['ssh_approval_mode'] = DeviceSshService::normalizeApprovalMode($stored['ssh_approval_mode']);
        }
        if (isset($stored['daily_token_limit']) && is_numeric($stored['daily_token_limit'])) {
            $defaults['daily_token_limit'] = self::clampInt((int) $stored['daily_token_limit'], 0, 50_000_000);
        }
        if (isset($stored['daily_request_limit']) && is_numeric($stored['daily_request_limit'])) {
            $defaults['daily_request_limit'] = self::clampInt((int) $stored['daily_request_limit'], 0, 10_000);
        }
        if (isset($stored['custom_personas']) && is_array($stored['custom_personas'])) {
            $defaults['custom_personas'] = self::sanitizePersonas($stored['custom_personas']);
        }

        if (isset($stored['ticket_provider']) && is_string($stored['ticket_provider'])) {
            $defaults['ticket_provider'] = TicketingService::normalizeProvider($stored['ticket_provider']);
        }
        if (isset($stored['ticket_url']) && is_string($stored['ticket_url'])) {
            $defaults['ticket_url'] = rtrim(trim($stored['ticket_url']), '/');
        }
        if (isset($stored['ticket_project']) && is_string($stored['ticket_project'])) {
            $defaults['ticket_project'] = trim($stored['ticket_project']);
        }
        if (isset($stored['ticket_username']) && is_string($stored['ticket_username'])) {
            $defaults['ticket_username'] = trim($stored['ticket_username']);
        }
        if (! empty($stored['ticket_api_token_encrypted']) && is_string($stored['ticket_api_token_encrypted'])) {
            $dec = self::decryptSecret($stored['ticket_api_token_encrypted']);
            if ($dec !== '') {
                $defaults['ticket_api_token'] = $dec;
                $defaults['has_db_ticket_token'] = true;
            }
        }
        if (isset($stored['ticket_glpi_app_token']) && is_string($stored['ticket_glpi_app_token'])) {
            $defaults['ticket_glpi_app_token'] = trim($stored['ticket_glpi_app_token']);
        }

        if (array_key_exists('chatops_enabled', $stored)) {
            $defaults['chatops_enabled'] = (bool) $stored['chatops_enabled'];
        }
        if (array_key_exists('enable_memories', $stored)) {
            $defaults['enable_memories'] = (bool) $stored['enable_memories'];
        }
        if (array_key_exists('enable_net_diag', $stored)) {
            $defaults['enable_net_diag'] = (bool) $stored['enable_net_diag'];
        }
        if (! empty($stored['chatops_token_encrypted']) && is_string($stored['chatops_token_encrypted'])) {
            $dec = self::decryptSecret($stored['chatops_token_encrypted']);
            if ($dec !== '') {
                $defaults['chatops_token'] = $dec;
                $defaults['has_db_chatops_token'] = true;
            }
        }

        return self::$memo = $defaults;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = self::all();

        return $all[$key] ?? $default;
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function save(array $input): bool
    {
        if (! class_exists(Plugin::class)) {
            return false;
        }

        try {
            $plugin = Plugin::query()->where('plugin_name', self::PLUGIN_NAME)->first();
            if ($plugin === null) {
                return false;
            }

            $existing = is_array($plugin->settings) ? $plugin->settings : [];
            $next = $existing;

            $next['data_backend'] = self::normalizeDataBackend((string) ($input['data_backend'] ?? self::BACKEND_NATIVE_FIRST));
            $next['mcp_url'] = rtrim(trim((string) ($input['mcp_url'] ?? '')), '/');
            $next['mcp_verify_ssl'] = ! empty($input['mcp_verify_ssl']);
            $next['mcp_timeout'] = self::clampInt((int) ($input['mcp_timeout'] ?? 30), 5, 120);

            if (! empty($input['clear_mcp_token'])) {
                unset($next['mcp_bearer_token_encrypted']);
            } elseif (isset($input['mcp_bearer_token']) && trim((string) $input['mcp_bearer_token']) !== '') {
                $next['mcp_bearer_token_encrypted'] = self::encryptSecret(trim((string) $input['mcp_bearer_token']));
            }

            $next['llm_provider'] = self::normalizeProvider((string) ($input['llm_provider'] ?? self::PROVIDER_OPENAI_COMPAT));
            $next['llm_base_url'] = rtrim(trim((string) ($input['llm_base_url'] ?? '')), '/');
            $next['llm_model'] = trim((string) ($input['llm_model'] ?? ''));
            $next['llm_temperature'] = self::clampFloat((float) ($input['llm_temperature'] ?? 0.2), 0.0, 1.0);
            $next['llm_max_tokens'] = self::clampInt((int) ($input['llm_max_tokens'] ?? 8192), 512, 32768);
            $next['llm_verify_ssl'] = ! empty($input['llm_verify_ssl']);
            $next['llm_timeout'] = self::clampInt((int) ($input['llm_timeout'] ?? 90), 10, 300);

            if (! empty($input['clear_llm_key'])) {
                unset($next['llm_api_key_encrypted']);
            } elseif (isset($input['llm_api_key']) && trim((string) $input['llm_api_key']) !== '') {
                $next['llm_api_key_encrypted'] = self::encryptSecret(trim((string) $input['llm_api_key']));
            }

            $next['max_tool_steps'] = self::clampInt((int) ($input['max_tool_steps'] ?? 8), 1, 15);
            $next['max_tool_chars'] = self::clampInt((int) ($input['max_tool_chars'] ?? 14000), 2000, 40000);
            $next['tool_filter_mode'] = self::normalizeFilterMode((string) ($input['tool_filter_mode'] ?? self::FILTER_SMART));
            $next['enable_plugin_bridges'] = ! empty($input['enable_plugin_bridges']);
            $next['enable_self_diagnostics'] = ! empty($input['enable_self_diagnostics']);
            if (isset($input['enabled_bridges']) && is_array($input['enabled_bridges'])) {
                $cleanBridges = [
                    'graylog' => ! empty($input['enabled_bridges']['graylog']),
                    'nautobot' => ! empty($input['enabled_bridges']['nautobot']),
                    'akvorado-flow' => ! empty($input['enabled_bridges']['akvorado-flow']),
                    'semaphore' => ! empty($input['enabled_bridges']['semaphore']),
                    'mtr' => ! empty($input['enabled_bridges']['mtr']),
                    'webssh' => ! empty($input['enabled_bridges']['webssh']),
                ];
                foreach ($input['enabled_bridges'] as $bKey => $bVal) {
                    if (is_string($bKey) && ! array_key_exists($bKey, $cleanBridges) && preg_match('/^[a-z0-9_-]{2,48}$/i', $bKey)) {
                        $cleanBridges[$bKey] = ! empty($bVal);
                    }
                }
                $next['enabled_bridges'] = $cleanBridges;
            }
            $next['enable_streaming'] = ! empty($input['enable_streaming']);
            $next['enable_clickable_links'] = ! empty($input['enable_clickable_links']);
            $next['enable_export'] = ! empty($input['enable_export']);
            $next['enable_slash_runbooks'] = ! empty($input['enable_slash_runbooks']);
            $next['enable_history'] = ! empty($input['enable_history']);
            $next['enable_memories'] = ! empty($input['enable_memories']);
            $next['enable_net_diag'] = ! empty($input['enable_net_diag']);
            $next['history_max_conversations'] = self::clampInt((int) ($input['history_max_conversations'] ?? 30), 5, 100);
            $next['history_retention_days'] = self::clampInt((int) ($input['history_retention_days'] ?? 0), 0, 365);
            $next['allowed_access'] = self::normalizeAccess((string) ($input['allowed_access'] ?? 'all'));
            $next['access_mode'] = self::normalizeAccessMode((string) ($input['access_mode'] ?? self::MODE_READ_ONLY));
            $next['require_write_confirmation'] = ! empty($input['require_write_confirmation']);
            $next['block_destructive_deletes'] = ! empty($input['block_destructive_deletes']);
            $next['report_header_title'] = trim((string) ($input['report_header_title'] ?? '')) ?: 'LibreNMS AI — Investigation Report';
            $next['report_include_tools'] = ! empty($input['report_include_tools']);
            $next['device_tab'] = ! empty($input['device_tab']);
            $next['navbar_button'] = ! empty($input['navbar_button']);
            $next['system_prompt'] = trim((string) ($input['system_prompt'] ?? ''));
            $next['knowledge_rules'] = substr(trim((string) ($input['knowledge_rules'] ?? '')), 0, 8000);

            if (array_key_exists('model_profiles', $input) && is_array($input['model_profiles'])) {
                $next['model_profiles'] = self::prepareModelProfilesForStorage(
                    $input['model_profiles'],
                    is_array($existing['model_profiles'] ?? null) ? $existing['model_profiles'] : []
                );
            }
            if (array_key_exists('extra_mcp_servers', $input) && is_array($input['extra_mcp_servers'])) {
                $next['extra_mcp_servers'] = self::prepareExtraMcpForStorage(
                    $input['extra_mcp_servers'],
                    is_array($existing['extra_mcp_servers'] ?? null) ? $existing['extra_mcp_servers'] : []
                );
            }
            if (array_key_exists('custom_runbooks', $input) && is_array($input['custom_runbooks'])) {
                $next['custom_runbooks'] = self::sanitizeRunbooks($input['custom_runbooks']);
            }
            if (array_key_exists('digest_webhook_url', $input)) {
                $next['digest_webhook_url'] = trim((string) ($input['digest_webhook_url'] ?? ''));
            }
            if (array_key_exists('digest_webhook_channel', $input)) {
                $next['digest_webhook_channel'] = DigestService::normalizeChannel((string) ($input['digest_webhook_channel'] ?? DigestService::CHANNEL_SLACK));
            }
            if (array_key_exists('digest_telegram_chat_id', $input)) {
                $next['digest_telegram_chat_id'] = trim((string) ($input['digest_telegram_chat_id'] ?? ''));
            }

            $next['enable_web_search'] = ! empty($input['enable_web_search']);
            $next['web_search_provider'] = WebSearchService::normalizeProvider((string) ($input['web_search_provider'] ?? WebSearchService::PROVIDER_DUCKDUCKGO));
            $next['web_search_searxng_url'] = rtrim(trim((string) ($input['web_search_searxng_url'] ?? '')), '/');
            if (! empty($input['clear_web_search_key'])) {
                unset($next['web_search_api_key_encrypted']);
            } elseif (isset($input['web_search_api_key']) && trim((string) $input['web_search_api_key']) !== '') {
                $next['web_search_api_key_encrypted'] = self::encryptSecret(trim((string) $input['web_search_api_key']));
            }
            if (array_key_exists('web_proxy_url', $input)) {
                $px = trim((string) ($input['web_proxy_url'] ?? ''));
                unset($next['web_proxy_url']);
                if ($px === '') {
                    unset($next['web_proxy_url_encrypted']);
                } else {
                    $next['web_proxy_url_encrypted'] = self::encryptSecret($px);
                }
            }
            $next['web_proxy_for_llm'] = ! empty($input['web_proxy_for_llm']);

            $next['enable_ssh_runner'] = ! empty($input['enable_ssh_runner']);
            $next['ssh_username'] = trim((string) ($input['ssh_username'] ?? ''));
            if (! empty($input['clear_ssh_password'])) {
                unset($next['ssh_password_encrypted']);
            } elseif (isset($input['ssh_password']) && (string) $input['ssh_password'] !== '') {
                $next['ssh_password_encrypted'] = self::encryptSecret((string) $input['ssh_password']);
            }
            if (! empty($input['clear_ssh_key'])) {
                unset($next['ssh_private_key_encrypted']);
            } elseif (isset($input['ssh_private_key']) && trim((string) $input['ssh_private_key']) !== '') {
                $next['ssh_private_key_encrypted'] = self::encryptSecret(trim((string) $input['ssh_private_key']));
            }
            $next['ssh_port'] = self::clampInt((int) ($input['ssh_port'] ?? 22), 1, 65535);
            $next['ssh_timeout'] = self::clampInt((int) ($input['ssh_timeout'] ?? 15), 5, 60);
            $next['ssh_approval_mode'] = DeviceSshService::normalizeApprovalMode((string) ($input['ssh_approval_mode'] ?? DeviceSshService::APPROVAL_REQUIRE));
            $next['daily_token_limit'] = self::clampInt((int) ($input['daily_token_limit'] ?? 0), 0, 50_000_000);
            $next['daily_request_limit'] = self::clampInt((int) ($input['daily_request_limit'] ?? 0), 0, 10_000);
            if (array_key_exists('custom_personas', $input) && is_array($input['custom_personas'])) {
                $next['custom_personas'] = self::sanitizePersonas($input['custom_personas']);
            }

            $next['ticket_provider'] = TicketingService::normalizeProvider((string) ($input['ticket_provider'] ?? TicketingService::PROVIDER_NONE));
            $next['ticket_url'] = rtrim(trim((string) ($input['ticket_url'] ?? '')), '/');
            $next['ticket_project'] = trim((string) ($input['ticket_project'] ?? ''));
            $next['ticket_username'] = trim((string) ($input['ticket_username'] ?? ''));
            $next['ticket_glpi_app_token'] = trim((string) ($input['ticket_glpi_app_token'] ?? ''));
            if (! empty($input['clear_ticket_token'])) {
                unset($next['ticket_api_token_encrypted']);
            } elseif (isset($input['ticket_api_token']) && trim((string) $input['ticket_api_token']) !== '') {
                $next['ticket_api_token_encrypted'] = self::encryptSecret(trim((string) $input['ticket_api_token']));
            }

            $next['chatops_enabled'] = ! empty($input['chatops_enabled']);
            if (! empty($input['clear_chatops_token'])) {
                unset($next['chatops_token_encrypted']);
            } elseif (isset($input['chatops_token']) && trim((string) $input['chatops_token']) !== '') {
                $next['chatops_token_encrypted'] = self::encryptSecret(trim((string) $input['chatops_token']));
            }

            $plugin->settings = $next;
            $plugin->save();
            self::$memo = null;

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public static function clearMemo(): void
    {
        self::$memo = null;
    }

    public static function normalizeProvider(string $provider): string
    {
        return match (strtolower(trim($provider))) {
            self::PROVIDER_ANTHROPIC => self::PROVIDER_ANTHROPIC,
            self::PROVIDER_GEMINI => self::PROVIDER_GEMINI,
            default => self::PROVIDER_OPENAI_COMPAT,
        };
    }

    public static function normalizeFilterMode(string $mode): string
    {
        return strtolower(trim($mode)) === self::FILTER_ALL
            ? self::FILTER_ALL
            : self::FILTER_SMART;
    }

    public static function normalizeAccessMode(string $mode): string
    {
        return strtolower(trim($mode)) === self::MODE_READ_WRITE
            ? self::MODE_READ_WRITE
            : self::MODE_READ_ONLY;
    }

    public static function canUserWrite(mixed $user): bool
    {
        return self::get('access_mode', self::MODE_READ_ONLY) === self::MODE_READ_WRITE
            && self::isAdminUser($user);
    }

    public static function normalizeAccess(string $access): string
    {
        return match (strtolower(trim($access))) {
            'admin' => 'admin',
            'global_read' => 'global_read',
            default => 'all',
        };
    }

    public static function canUserUseAi(mixed $user): bool
    {
        if ($user === null) {
            return false;
        }
        $mode = (string) self::get('allowed_access', 'all');
        if ($mode === 'all') {
            return true;
        }
        if (self::isAdminUser($user)) {
            return true;
        }
        if ($mode === 'global_read') {
            if (method_exists($user, 'hasRole') && $user->hasRole('global-read')) {
                return true;
            }
            if (method_exists($user, 'hasGlobalRead') && $user->hasGlobalRead()) {
                return true;
            }

            return (int) ($user->level ?? 0) >= 5;
        }

        return false;
    }

    private static function clampFloat(float $value, float $min, float $max): float
    {
        return round(max($min, min($max, $value)), 2);
    }

    public static function isConfigured(): bool
    {
        $all = self::all();
        if ($all['llm_model'] === '' || $all['llm_base_url'] === '') {
            return false;
        }
        if (($all['data_backend'] ?? self::BACKEND_NATIVE_FIRST) === self::BACKEND_MCP_ONLY) {
            return $all['mcp_url'] !== '';
        }

        return true;
    }

    public static function normalizeDataBackend(string $mode): string
    {
        $m = strtolower(trim($mode));

        return in_array($m, [self::BACKEND_NATIVE_FIRST, self::BACKEND_NATIVE_ONLY, self::BACKEND_MCP_ONLY], true)
            ? $m
            : self::BACKEND_NATIVE_FIRST;
    }

    public static function isAdminUser(mixed $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (method_exists($user, 'can') && $user->can('plugin.admin')) {
            return true;
        }
        if (method_exists($user, 'hasRole') && $user->hasRole('admin')) {
            return true;
        }
        if (method_exists($user, 'isAdmin') && $user->isAdmin()) {
            return true;
        }
        if (method_exists($user, 'hasGlobalAdmin') && $user->hasGlobalAdmin()) {
            return true;
        }

        return (int) ($user->level ?? 0) >= 10;
    }

    /**
     * Built-in + user-configured slash-command NOC runbooks.
     *
     * @return array<int, array{command: string, label: string, prompt: string}>
     */
    public static function allRunbooks(): array
    {
        $builtIn = [
            [
                'command' => '/health',
                'label' => 'LibreNMS Self-Health & Performance Audit',
                'prompt' => 'Run a full LibreNMS Self-Health & Performance Audit using self_poller_health, self_mysql_diagnostics, and self_update_and_system. Report: 1) Stale/failing pollers & slowest/overdue devices, 2) MySQL active queries, buffer pool hit ratio & largest/bloated tables, 3) Any daily.sh/git update blockers, disk space, failed jobs, and recent librenms.log errors, plus concrete tuning recommendations.',
            ],
            [
                'command' => '/digest',
                'label' => 'Full 24h Executive NOC Digest',
                'prompt' => 'Generate a concise, high-signal 24h executive NOC Digest using live LibreNMS tools. Structure into: 1) Overall Network Status (Healthy / Degraded / Critical), 2) Active Alerts & Root-Cause Clusters, 3) Outages & Port/Routing Anomalies, 4) Recent Oxidized Config Changes, and 5) Top 3-5 Shift Priorities.',
            ],
            [
                'command' => '/morning',
                'label' => 'Morning NOC Health Briefing',
                'prompt' => 'Generate a Morning NOC Briefing: summarize active alerts, overnight device outages, top Graylog error talkers (if Graylog is available), and Oxidized backup issues. Use Markdown tables where helpful.',
            ],
            [
                'command' => '/handover',
                'label' => 'Shift Handover Summary',
                'prompt' => 'Create a concise Shift Handover Report covering: 1) Active critical/warning alerts, 2) Flapping or down devices/ports, 3) Notable Graylog/eventlog errors, and 4) Pending items for the next shift.',
            ],
            [
                'command' => '/correlate',
                'label' => 'Correlate All Active Alerts',
                'prompt' => 'Correlate all active LibreNMS alerts right now. Group related alerts by site/location, upstream device links, and timestamps to identify likely common root causes instead of listing them in isolation.',
            ],
            [
                'command' => '/audit',
                'label' => 'Oxidized & Cross-Plugin Device Audit',
                'prompt' => 'Run a full read-only audit on the target device (or specify device after /audit): check LibreNMS health/alerts, Oxidized configuration security (Telnet, weak SNMP, NTP/syslog, VTY access), Graylog errors, Nautobot drift, and Akvorado traffic.',
            ],
            [
                'command' => '/trace',
                'label' => 'Trace IP or MAC Address',
                'prompt' => 'Trace the IP or MAC address across LibreNMS ARP/FDB tables, ports, VLANs, Nautobot, and Akvorado flows to show where it is connected and its uplink health:',
            ],
            [
                'command' => '/upgrade-check',
                'label' => 'OS Upgrade Readiness & Release Notes Check',
                'prompt' => 'Run a pre-upgrade readiness check for the target device or OS group: inspect current firmware/hardware/model via LibreNMS, fetch the Oxidized config to identify active features (Virtual Chassis/stacking, LACP, STP, BGP/OSPF, PoE, SPB), and search the indexed Vendor Manual & Release Notes Library (knowledge_search_manuals) for known issues, EOL hardware, deprecated CLI commands, and upgrade caveats. Output a clear Go/Caution verdict and step-by-step pre-upgrade checklist for:',
            ],
            [
                'command' => '/migrate',
                'label' => 'Cross-Vendor Config Translator (AOS → HPE / Huawei)',
                'prompt' => 'Fetch the live running configuration from Oxidized for the specified device, analyze its VLANs, LAG/LACP, Spanning Tree, routing, QoS, SNMP/NTP/syslog, and ACLs, and translate it cleanly to the requested target vendor OS (e.g. HPE ArubaOS-CX, Huawei VRP, or AOS8). Search the indexed Vendor Manual Library (knowledge_search_manuals) to verify exact CLI syntax and call out any features that need manual review:',
            ],
            [
                'command' => '/topology',
                'label' => 'Visual LLDP/CDP Topology & Blast Radius Diagram',
                'prompt' => 'Query LibreNMS device links (LLDP/CDP neighbors, ports, uplinks, and active alerts) and draw a clean Mermaid diagram (```mermaid flowchart LR ... ```) showing the topology and blast radius if the target device or uplink fails, followed by a brief impact summary for:',
            ],
            [
                'command' => '/timeline',
                'label' => 'Incident Root-Cause Chronological Timeline',
                'prompt' => 'Build a chronological T-minus Incident Root-Cause Timeline for the target device or alert by correlating LibreNMS eventlogs, syslogs, outages, active alerts, Graylog errors, and recent Oxidized config changes. Present a crisp timestamped timeline table (Time | Source | Event | Significance) followed by a Root-Cause Verdict with confidence level for:',
            ],
            [
                'command' => '/capacity',
                'label' => 'Fleet Capacity & Failing-Optic Predictor',
                'prompt' => 'Run fleet_capacity_scan to produce a Proactive Preventive-Maintenance & Capacity Report: 1) Marginal/failing optical transceivers (dBm near low thresholds) before links drop, 2) High-utilization uplinks approaching saturation, 3) Ports with active error deltas right now, and 4) Devices with >80% disk or memory pressure. Prioritize by urgency.',
            ],
            [
                'command' => '/postmortem',
                'label' => 'Executive Incident Postmortem Report',
                'prompt' => 'Generate a ready-to-share Executive Incident Postmortem using device_outages, device_availability, logs_alertlog, logs_eventlog, log_pattern_cluster, Graylog (if enabled), and oxidized_diff (if available). Structure cleanly into: 1) Executive Summary & Severity, 2) Downtime & Blast-Radius Impact, 3) Chronological Timeline (UTC), 4) Root Cause Analysis, 5) Resolution & Verification, and 6) Preventive Action Items for:',
            ],
            [
                'command' => '/alert-audit',
                'label' => 'Alert Fatigue & Blind-Spot Optimizer',
                'prompt' => 'Run alert_noise_audit (30d) to identify our noisiest/flappiest alert rules, noisiest devices, and alerting blind spots (unalerted down BGP peers or active-error ports). Recommend specific LibreNMS alert rule delay, threshold, and coverage improvements.',
            ],
            [
                'command' => '/changes',
                'label' => 'Oxidized Config Change & Diff Correlation',
                'prompt' => 'Run oxidized_versions and oxidized_diff for the target device to inspect recent line-by-line configuration changes, and correlate them with eventlogs, alerts, and routing/interface state for:',
            ],
            [
                'command' => '/blast-radius',
                'label' => 'Multi-Hop LLDP Blast-Radius & Impact Map',
                'prompt' => 'Run blast_radius (2 hops) on the target device to quantify downstream switches, active up ports, NAC clients, and BGP/OSPF peers impacted if it fails, and render a clean ```mermaid flowchart LR``` dependency map for:',
            ],
            [
                'command' => '/security-audit',
                'label' => 'Bits AI Security Analyst Posture & CVE Audit',
                'prompt' => 'Run fleet_security_scan, inspect Oxidized configs (if available), and cross-check our OS/firmware versions against CVEs in our indexed Vendor Release Notes (knowledge_search_manuals) and web_search (if enabled). Output a Security Posture Grade (A-F), legacy SNMPv1/v2c exposure, NAC/syslog security risks, and exact hardening CLI commands.',
            ],
            [
                'command' => '/maintenance',
                'label' => 'Maintenance Window Planner & Rollback Plan',
                'prompt' => 'Prepare a Maintenance Window Plan using blast_radius, device_get, bgp_list, ospf_list, nac_list, and Nautobot circuits (if available). Output: 1) Affected Users/Services & Impact Notice, 2) Pre-Maintenance Verification Commands, 3) Maintenance Execution Checklist, and 4) Rollback Plan for:',
            ],
            [
                'command' => '/playbook',
                'label' => 'Ansible / Semaphore Playbook Generator',
                'prompt' => 'Generate a clean, idempotent Ansible playbook (YAML) ready to paste into Semaphore, grounded in our live Oxidized config and indexed Vendor Manuals (knowledge_search_manuals), including pre-check & verification tasks for:',
            ],
            [
                'command' => '/compliance',
                'label' => 'Golden-Config Compliance Audit',
                'prompt' => 'Fetch live Oxidized config(s) and audit compliance against NOC Golden Baseline standards (SNMPv3 only, SSHv2 only, no Telnet/HTTP, NTP configured, Graylog syslog forwarding, AAA/RADIUS, Spanning Tree protection). Output a Pass/Fail Compliance Matrix, score %, and exact remediation CLI commands for:',
            ],
            [
                'command' => '/compare',
                'label' => 'Side-by-Side Device Twin Comparator',
                'prompt' => 'Compare the two specified LibreNMS devices side-by-side across OS/firmware version, uptime, hardware sensors, VLANs, BGP/OSPF peers, active alerts, and Oxidized running configurations. Highlight every meaningful difference in a clear comparison table for:',
            ],
            [
                'command' => '/incident-correlate',
                'label' => 'Alert Storm Root-Cause Correlator',
                'prompt' => 'Run correlate_active_alerts (and blast_radius on the top root-cause candidate) to group simultaneous active alerts by site, LLDP/CDP upstream parent, and time window. Clearly separate the Probable Root-Cause Device(s) from downstream symptom alerts.',
            ],
            [
                'command' => '/recommend-alerts',
                'label' => 'Alert Rule Coverage Gap & Generator',
                'prompt' => 'Run alert_rule_coverage_gap and alert_noise_audit to identify unmonitored blind spots (BGP peers, SFP DDM optics, port errors, storage/memory) across our fleet, and output ready-to-import LibreNMS Alert Rule SQL conditions, severities, and Alert Template snippets.',
            ],
            [
                'command' => '/regression-check',
                'label' => 'Change-to-Incident Regression Check',
                'prompt' => 'Run change_impact_correlation (48h) and oxidized_diff (for any flagged devices) to correlate recent reboots, OS/firmware upgrades, and config changes against subsequent alert bursts or interface/BGP regressions.',
            ],
            [
                'command' => '/drift-audit',
                'label' => 'Fleet Oxidized Config-Drift Auditor',
                'prompt' => 'Run oxidized_fleet_drift across the specified OS or site/hostname group to compare running configs against our Golden Baseline (remote syslog, NTP, SNMPv3, SSH/Telnet, AAA/RADIUS). Output a Drift Compliance Matrix highlighting outlier devices and exact remediation CLI commands for:',
            ],
            [
                'command' => '/lan-trace',
                'label' => 'Deterministic LAN Path Trace & L2/L3 Verification',
                'prompt' => 'Run lan_path_trace between the two specified endpoints (source and destination IP, MAC, or hostname). Present the deterministic Mermaid flowchart returned by the tool, a hop-by-hop verification table (VLAN tagged/untagged consistency, LACP members, STP state, errors/discards, SFP dBm, MAC movement, L3 routing, Nautobot cables), and highlight every detected anomaly for:',
            ],
            [
                'command' => '/endpoint-diagnose',
                'label' => 'Endpoint Connectivity Troubleshooter (NAC, DHCP, ARP, FDB)',
                'prompt' => 'Run endpoint_diagnose for the specified IP, MAC, or 802.1X username, then correlate Graylog RADIUS logs (plugin_graylog_device_logs), Nautobot port info (plugin_nautobot_port), and any external Forescout/BlueCat MCP tools if available. Present the 7-point status checklist and probable root cause for:',
            ],
            [
                'command' => '/port-diagnose',
                'label' => '10-Category Advanced Port Diagnostics (Delta-Focused)',
                'prompt' => 'Run port_deep_diagnose, port_graph (port_bits and port_errors), and oxidized_config_get/oxidized_diff for the specified port. Present a structured 10-category diagnostic table (Interface, Traffic, Error/Discard Deltas, Optics, NAC, Layer 2, LACP, PoE, 7d Flap History, Config) focusing on counter deltas over time for:',
            ],
            [
                'command' => '/aos-diagnose',
                'label' => 'Alcatel-Lucent AOS6/AOS8 Virtual Chassis Diagnostics',
                'prompt' => 'Run aos_vc_diagnose, oxidized_config_get, and plugin_graylog_device_logs (if enabled) for the target OmniSwitch. Check VC member failures, VFL links, primary/secondary takeovers, split-brain indicators, inconsistent member firmware, CERTIFIED vs WORKING sync, PSU/fan/optic health, and UNP/NAC issues for:',
            ],
            [
                'command' => '/vlan-audit',
                'label' => 'VLAN Consistency & OT-Leak Auditor',
                'prompt' => 'Run vlan_consistency_audit across the specified site, switch, or OT VLAN list to identify missing VLANs between neighboring trunks, native/tagged-vs-untagged mismatches, and OT VLANs leaking outside expected segments for:',
            ],
            [
                'command' => '/storm-loop',
                'label' => 'Broadcast Storm & Network Loop Initiating-Port Investigator',
                'prompt' => 'Run storm_loop_investigate and correlate with Akvorado Flow (plugin_akvorado_top_talkers) and Graylog (plugin_graylog_fleet_overview) if enabled. Rank the probable initiating port(s) — not just all affected switches — with exact evidence and immediate isolation steps for:',
            ],
            [
                'command' => '/optics-predict',
                'label' => 'Predictive Optical Transceiver & Fiber Degradation Analysis',
                'prompt' => 'Run optical_predictive_analysis (and sensor_graph for the top deteriorating transceiver) to proactively identify: 1) Gradually deteriorating fibers with slope (dB/day) and estimated days to warning threshold, 2) Intermittent optical fluctuations, 3) Bidirectional TX/RX attenuation asymmetry across both sides of fiber links, 4) Temperature-correlated degradation, and 5) Increasing CRC errors correlated with optical power degradation for:',
            ],
            [
                'command' => '/change-validate',
                'label' => 'Pre-Change & Post-Change Validation (Semaphore-Integrated)',
                'prompt' => 'Execute a Semaphore-integrated Pre-Change / Post-Change Validation workflow. If starting a change: call change_snapshot_capture (and plugin_semaphore_overview to confirm the target template/task) to snapshot all 8 domains (Port status, VLANs & LACP, OSPF/BGP neighbors, NAC sessions, Availability/Alerts, CPU/Memory, LLDP topology, Oxidized config hash) and return the snapshot_id. If validating after a change: call change_snapshot_compare with the pre_snapshot_id (plus plugin_semaphore_task_output and oxidized_diff if configs changed) and report the PASS / WARNING / FAIL verdict with every detected regression for:',
            ],
            [
                'command' => '/incidents',
                'label' => 'Persistent Consolidated Incidents (INC-AI)',
                'prompt' => 'Run incident_sync_and_list(status="open") to correlate and deduplicate all active LibreNMS alerts into persistent INC-AI incidents. Present each consolidated incident card with Affected devices, Related alerts, Locations, Maintenance/Recurring flags, ServiceNow ticket, Probable root cause, Supporting evidence, and Recommended action.',
            ],
            [
                'command' => '/incident-handover',
                'label' => 'Persistent Incident Shift Handover Report',
                'prompt' => 'Run incident_sync_and_list(status="all") and incident_shift_handover(hours=12) to produce a complete NOC Shift Handover Report covering open INC-AI incidents, recently resolved incidents with MTTR & Post-Incident Reports, recurring hotspots, and critical incidents missing ServiceNow tickets.',
            ],
            [
                'command' => '/site-health',
                'label' => 'Complete Site LAN Health Report',
                'prompt' => 'Run site_health_audit (plus stp_topology_audit and lacp_consistency_audit if anomalies appear) to produce a complete deterministic LAN Health Report (availability, alerts, port error deltas, optics margin, CPU hotspots) for:',
            ],
            [
                'command' => '/stp-audit',
                'label' => 'STP Topology & Unexpected Root Bridge Audit',
                'prompt' => 'Run stp_topology_audit to identify all STP root bridges, detect unexpected access-tier or multiple root bridges, high topology-change switches, and blocking/discarding ports for:',
            ],
            [
                'command' => '/lacp-audit',
                'label' => 'LACP & Link Aggregation Consistency Audit',
                'prompt' => 'Run lacp_consistency_audit to detect down LAG member ports, speed mismatches across active members, and asymmetric error deltas across bundles for:',
            ],
            [
                'command' => '/optics-health',
                'label' => 'Optical Transceiver Degradation & Asymmetry',
                'prompt' => 'Run optical_predictive_analysis (and sensor_graph for the top suspect) to identify gradually deteriorating fibers, intermittent fluctuations, bidirectional link asymmetry, temperature correlation, and CRC error correlation for:',
            ],
            [
                'command' => '/broadcast-storm',
                'label' => 'Broadcast Storm Source Investigation',
                'prompt' => 'Run storm_loop_investigate (and mac_flapping_audit) to rank the probable initiating port(s) of the broadcast storm or switching loop with immediate isolation steps for:',
            ],
            [
                'command' => '/mac-flapping',
                'label' => 'MAC Address Movement & Flapping Audit',
                'prompt' => 'Run mac_flapping_audit to detect MAC addresses learned on multiple switchports simultaneously and correlate MAC-move/flap syslog events for:',
            ],
            [
                'command' => '/vc-health',
                'label' => 'Alcatel-Lucent Virtual Chassis Health',
                'prompt' => 'Run aos_vc_diagnose to verify Virtual Chassis members, VFL links, split-brain indicators, member firmware consistency, CERTIFIED vs WORKING sync, PSU/fan health, and UNP/NAC state for:',
            ],
            [
                'command' => '/poe-audit',
                'label' => 'PoE Consumption, Budget & Failures Audit',
                'prompt' => 'Run poe_fleet_audit to identify switches approaching PoE power budget limits (>= 75%) and recent PoE fault/overload/denied events for:',
            ],
            [
                'command' => '/pre-change',
                'label' => 'Capture Pre-Change Network State Baseline',
                'prompt' => 'Run change_snapshot_capture(phase="pre") to capture and persist an 8-domain baseline (ports, VLANs/LACP, BGP/OSPF, NAC, availability, CPU/mem, LLDP, Oxidized config hash) before the Semaphore change and return the snapshot_id for:',
            ],
            [
                'command' => '/post-change',
                'label' => 'Detect Post-Change Network Regressions',
                'prompt' => 'Run change_snapshot_compare against the pre_snapshot_id (auto-capturing live post-change state and correlating the Semaphore task) and report the PASS / WARNING / FAIL verdict with every detected regression for:',
            ],
            [
                'command' => '/poller-health',
                'label' => 'Distributed Poller & MySQL Investigation',
                'prompt' => 'Run self_poller_health and self_mysql_diagnostics to investigate distributed poller lag, overdue devices, slow queries, and InnoDB bottlenecks.',
            ],
            [
                'command' => '/find-similar',
                'label' => 'Search Previously Resolved Incidents',
                'prompt' => 'Run incident_find_similar to search previously resolved INC-AI incidents for matching devices, sites, or symptoms and summarize proven root causes, MTTR, and remediation steps for:',
            ],
            [
                'command' => '/evidence',
                'label' => 'Export Structured Supporting Evidence',
                'prompt' => 'Compile all verified deterministic evidence from this investigation into a structured summary (Confirmed evidence, Missing info, Hypotheses, Recommended actions) with direct links to LibreNMS devices, interfaces, RRD graphs, Graylog, Nautobot, and Oxidized, and remind the engineer they can click Evidence JSON to download the raw machine-readable bundle.',
            ],
            [
                'command' => '/locate',
                'label' => '1-Query Endpoint / Client Locator (IP, MAC, 802.1X)',
                'prompt' => 'Run client_locate for the specified IP address, MAC address, or 802.1X username and report the exact edge access switch, switchport, VLAN, NAC auth status, and any port errors for:',
            ],
            [
                'command' => '/rule',
                'label' => 'LibreNMS Alert Rule Helper',
                'prompt' => 'Help me design a LibreNMS Alert Rule (conditions, SQL/macros, severity, delay, and exclusion recommendations) for the following requirement:',
            ],
        ];

        $custom = self::get('custom_runbooks', []);
        if (! is_array($custom) || $custom === []) {
            return $builtIn;
        }

        return array_merge($builtIn, $custom);
    }

    /**
     * Built-in + admin-configured AI Agent Personas (Datadog Actions/Agents style).
     *
     * @return array<int, array{id: string, name: string, description: string, instructions: string, model_profile: string}>
     */
    public static function allPersonas(): array
    {
        $list = (new PersonaStore())->listAll();
        $custom = self::get('custom_personas', []);
        if (is_array($custom) && $custom !== []) {
            $seen = array_fill_keys(array_map(static fn (array $p): string => (string) $p['id'], $list), true);
            foreach ($custom as $cp) {
                if (is_array($cp) && ! empty($cp['id']) && ! isset($seen[(string) $cp['id']])) {
                    $list[] = $cp;
                }
            }
        }

        return $list;
    }

    /**
     * @return array{id: string, name: string, description: string, instructions: string, model_profile: string}|null
     */
    public static function findPersona(?string $personaId): ?array
    {
        if ($personaId === null || trim($personaId) === '' || $personaId === 'default') {
            return null;
        }
        foreach (self::allPersonas() as $p) {
            if (($p['id'] ?? '') === $personaId) {
                return $p;
            }
        }

        return null;
    }

    /**
     * @param array<int, mixed> $raw
     * @return array<int, array{id: string, name: string, description: string, instructions: string, model_profile: string}>
     */
    private static function sanitizePersonas(array $raw): array
    {
        $out = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $name = trim((string) ($item['name'] ?? ''));
            $instr = trim((string) ($item['instructions'] ?? ''));
            if ($name === '' || $instr === '') {
                continue;
            }
            $id = strtolower((string) preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($item['id'] ?? '')));
            if ($id === '' || $id === 'default') {
                $id = 'persona_'.substr(sha1($name), 0, 8);
            }
            $out[] = [
                'id' => $id,
                'name' => substr($name, 0, 60),
                'description' => substr(trim((string) ($item['description'] ?? '')), 0, 140),
                'instructions' => substr($instr, 0, 2000),
                'model_profile' => trim((string) ($item['model_profile'] ?? '')),
            ];
            if (count($out) >= 12) {
                break;
            }
        }

        return $out;
    }

    /**
     * Returns selectable model list for the in-chat Model Switcher dropdown (no secrets exposed).
     *
     * @return array<int, array{id: string, label: string, model: string, provider: string}>
     */
    public static function availableModelChoices(): array
    {
        $cfg = self::all();
        $choices = [
            [
                'id' => 'default',
                'label' => ($cfg['llm_model'] !== '' ? $cfg['llm_model'] : 'Default').' (Default)',
                'model' => (string) ($cfg['llm_model'] ?? ''),
                'provider' => (string) ($cfg['llm_provider'] ?? self::PROVIDER_OPENAI_COMPAT),
            ],
        ];

        foreach ((array) ($cfg['model_profiles'] ?? []) as $p) {
            if (! is_array($p) || empty($p['id']) || empty($p['model'])) {
                continue;
            }
            $choices[] = [
                'id' => (string) $p['id'],
                'label' => (string) ($p['label'] ?: $p['model']),
                'model' => (string) $p['model'],
                'provider' => (string) ($p['provider'] ?: $cfg['llm_provider']),
            ];
        }

        return $choices;
    }

    /**
     * Resolves effective LLM configuration for a selected model profile ID (or default).
     *
     * @return array<string, mixed>
     */
    public static function resolveLlmConfig(?string $profileId = null): array
    {
        $cfg = self::all();
        if ($profileId === null || $profileId === '' || $profileId === 'default') {
            return $cfg;
        }

        foreach ((array) ($cfg['model_profiles'] ?? []) as $p) {
            if (! is_array($p) || ($p['id'] ?? '') !== $profileId) {
                continue;
            }
            $merged = $cfg;
            if (! empty($p['provider'])) {
                $merged['llm_provider'] = self::normalizeProvider((string) $p['provider']);
            }
            if (! empty($p['base_url'])) {
                $merged['llm_base_url'] = rtrim(trim((string) $p['base_url']), '/');
            }
            if (! empty($p['api_key'])) {
                $merged['llm_api_key'] = (string) $p['api_key'];
            }
            if (! empty($p['model'])) {
                $merged['llm_model'] = (string) $p['model'];
            }

            return $merged;
        }

        return $cfg;
    }

    /**
     * @param array<int, mixed> $rows
     * @return array<int, array<string, mixed>>
     */
    private static function hydrateModelProfiles(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row) || empty($row['model'])) {
                continue;
            }
            $id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($row['id'] ?? ''));
            if ($id === '') {
                $id = 'p_'.substr(md5((string) $row['model'].($row['base_url'] ?? '')), 0, 8);
            }
            $apiKey = '';
            $hasKey = false;
            if (! empty($row['api_key_encrypted']) && is_string($row['api_key_encrypted'])) {
                $dec = self::decryptSecret($row['api_key_encrypted']);
                if ($dec !== '') {
                    $apiKey = $dec;
                    $hasKey = true;
                }
            }
            $out[] = [
                'id' => $id,
                'label' => trim((string) ($row['label'] ?? $row['model'])),
                'provider' => ! empty($row['provider']) ? self::normalizeProvider((string) $row['provider']) : '',
                'base_url' => rtrim(trim((string) ($row['base_url'] ?? '')), '/'),
                'model' => trim((string) $row['model']),
                'api_key' => $apiKey,
                'has_key' => $hasKey,
            ];
        }

        return $out;
    }

    /**
     * @param array<int, mixed> $rows
     * @param array<int, mixed> $existing
     * @return array<int, array<string, mixed>>
     */
    private static function prepareModelProfilesForStorage(array $rows, array $existing): array
    {
        $existingById = [];
        foreach ($existing as $ex) {
            if (is_array($ex) && ! empty($ex['id'])) {
                $existingById[(string) $ex['id']] = $ex;
            }
        }

        $out = [];
        foreach (array_slice($rows, 0, 12) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $model = trim((string) ($row['model'] ?? ''));
            if ($model === '') {
                continue;
            }
            $id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($row['id'] ?? ''));
            if ($id === '') {
                $id = 'p_'.substr(md5($model.microtime(true)), 0, 8);
            }
            $entry = [
                'id' => $id,
                'label' => trim((string) ($row['label'] ?? '')) ?: $model,
                'provider' => ! empty($row['provider']) ? self::normalizeProvider((string) $row['provider']) : '',
                'base_url' => rtrim(trim((string) ($row['base_url'] ?? '')), '/'),
                'model' => $model,
            ];

            $plainKey = trim((string) ($row['api_key'] ?? ''));
            if ($plainKey !== '') {
                $entry['api_key_encrypted'] = self::encryptSecret($plainKey);
            } elseif (! empty($existingById[$id]['api_key_encrypted'])) {
                $entry['api_key_encrypted'] = (string) $existingById[$id]['api_key_encrypted'];
            }
            $out[] = $entry;
        }

        return $out;
    }

    /**
     * @param array<int, mixed> $rows
     * @return array<int, array<string, mixed>>
     */
    private static function hydrateExtraMcpServers(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row) || empty($row['url']) || empty($row['name'])) {
                continue;
            }
            $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9_]/', '_', trim((string) $row['name'])));
            $slug = trim($slug, '_');
            if ($slug === '') {
                continue;
            }
            $token = '';
            $hasToken = false;
            if (! empty($row['token_encrypted']) && is_string($row['token_encrypted'])) {
                $dec = self::decryptSecret($row['token_encrypted']);
                if ($dec !== '') {
                    $token = $dec;
                    $hasToken = true;
                }
            }
            $out[] = [
                'name' => trim((string) $row['name']),
                'slug' => $slug,
                'url' => rtrim(trim((string) $row['url']), '/'),
                'bearer_token' => $token,
                'has_token' => $hasToken,
                'verify_ssl' => array_key_exists('verify_ssl', $row) ? (bool) $row['verify_ssl'] : true,
            ];
        }

        return $out;
    }

    /**
     * @param array<int, mixed> $rows
     * @param array<int, mixed> $existing
     * @return array<int, array<string, mixed>>
     */
    private static function prepareExtraMcpForStorage(array $rows, array $existing): array
    {
        $existingBySlug = [];
        foreach ($existing as $ex) {
            if (is_array($ex) && ! empty($ex['name'])) {
                $s = strtolower((string) preg_replace('/[^a-zA-Z0-9_]/', '_', trim((string) $ex['name'])));
                $existingBySlug[trim($s, '_')] = $ex;
            }
        }

        $out = [];
        foreach (array_slice($rows, 0, 8) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            $url = rtrim(trim((string) ($row['url'] ?? '')), '/');
            if ($name === '' || $url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
                continue;
            }
            $slug = trim(strtolower((string) preg_replace('/[^a-zA-Z0-9_]/', '_', $name)), '_');
            if ($slug === '') {
                continue;
            }
            $entry = [
                'name' => $name,
                'url' => $url,
                'verify_ssl' => ! empty($row['verify_ssl']),
            ];
            $plain = trim((string) ($row['bearer_token'] ?? ''));
            if ($plain !== '') {
                $entry['token_encrypted'] = self::encryptSecret($plain);
            } elseif (! empty($existingBySlug[$slug]['token_encrypted'])) {
                $entry['token_encrypted'] = (string) $existingBySlug[$slug]['token_encrypted'];
            }
            $out[] = $entry;
        }

        return $out;
    }

    /**
     * @param array<int, mixed> $rows
     * @return array<int, array{command: string, label: string, prompt: string}>
     */
    private static function sanitizeRunbooks(array $rows): array
    {
        $out = [];
        foreach (array_slice($rows, 0, 20) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $cmd = strtolower(trim((string) ($row['command'] ?? '')));
            $cmd = ltrim($cmd, '/');
            $cmd = preg_replace('/[^a-z0-9_-]/', '', $cmd) ?? '';
            $prompt = trim((string) ($row['prompt'] ?? ''));
            if ($cmd === '' || $prompt === '') {
                continue;
            }
            $out[] = [
                'command' => '/'.$cmd,
                'label' => trim((string) ($row['label'] ?? '')) ?: '/'.$cmd,
                'prompt' => $prompt,
            ];
        }

        return $out;
    }

    private static function clampInt(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }

    private static function cfg(string $key, mixed $default): mixed
    {
        if (function_exists('config')) {
            try {
                return config($key, $default);
            } catch (Throwable) {
                return $default;
            }
        }

        return $default;
    }

    /** @return array<string, mixed> */
    private static function readRawDbSettings(): array
    {
        if (! class_exists(Plugin::class)) {
            return [];
        }
        try {
            $plugin = Plugin::query()->where('plugin_name', self::PLUGIN_NAME)->first(['settings']);
            if ($plugin !== null && is_array($plugin->settings)) {
                return $plugin->settings;
            }
        } catch (Throwable) {
            // Fall back to .env/defaults outside Laravel/DB.
        }

        return [];
    }

    private static function encryptSecret(string $plain): string
    {
        if (class_exists(Crypt::class)) {
            try {
                return Crypt::encryptString($plain);
            } catch (Throwable) {
                return '';
            }
        }

        return '';
    }

    private static function decryptSecret(string $cipher): string
    {
        if (class_exists(Crypt::class)) {
            try {
                return Crypt::decryptString($cipher);
            } catch (Throwable) {
                return '';
            }
        }

        return '';
    }
}
