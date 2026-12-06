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
            'mcp_url' => rtrim((string) self::cfg($cfgKey.'.mcp_url', ''), '/'),
            'mcp_bearer_token' => trim((string) self::cfg($cfgKey.'.mcp_bearer_token', '')),
            'mcp_verify_ssl' => (bool) self::cfg($cfgKey.'.mcp_verify_ssl', true),
            'mcp_timeout' => self::clampInt((int) self::cfg($cfgKey.'.mcp_timeout', 30), 5, 120),
            'has_db_mcp_token' => false,

            'llm_provider' => self::normalizeProvider((string) self::cfg($cfgKey.'.llm_provider', self::PROVIDER_OPENAI_COMPAT)),
            'llm_base_url' => rtrim((string) self::cfg($cfgKey.'.llm_base_url', 'https://api.openai.com/v1'), '/'),
            'llm_api_key' => trim((string) self::cfg($cfgKey.'.llm_api_key', '')),
            'llm_model' => trim((string) self::cfg($cfgKey.'.llm_model', 'gpt-4o-mini')),
            'llm_verify_ssl' => (bool) self::cfg($cfgKey.'.llm_verify_ssl', true),
            'llm_timeout' => self::clampInt((int) self::cfg($cfgKey.'.llm_timeout', 90), 10, 300),
            'has_db_llm_key' => false,

            'max_tool_steps' => self::clampInt((int) self::cfg($cfgKey.'.max_tool_steps', 8), 1, 15),
            'max_tool_chars' => self::clampInt((int) self::cfg($cfgKey.'.max_tool_chars', 14000), 2000, 40000),
            'tool_filter_mode' => self::normalizeFilterMode((string) self::cfg($cfgKey.'.tool_filter_mode', self::FILTER_SMART)),
            'enable_plugin_bridges' => (bool) self::cfg($cfgKey.'.enable_plugin_bridges', true),
            'navbar_button' => (bool) self::cfg($cfgKey.'.navbar_button', true),
            'system_prompt' => trim((string) self::cfg($cfgKey.'.system_prompt', '')) ?: self::DEFAULT_SYSTEM_PROMPT,
        ];

        $stored = self::readRawDbSettings();
        if ($stored === []) {
            return self::$memo = $defaults;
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
        if (array_key_exists('navbar_button', $stored)) {
            $defaults['navbar_button'] = (bool) $stored['navbar_button'];
        }
        if (isset($stored['system_prompt']) && is_string($stored['system_prompt']) && trim($stored['system_prompt']) !== '') {
            $defaults['system_prompt'] = trim($stored['system_prompt']);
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
            $next['navbar_button'] = ! empty($input['navbar_button']);
            $next['system_prompt'] = trim((string) ($input['system_prompt'] ?? ''));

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

    public static function isConfigured(): bool
    {
        $all = self::all();

        return $all['mcp_url'] !== '' && $all['llm_model'] !== '' && $all['llm_base_url'] !== '';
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
