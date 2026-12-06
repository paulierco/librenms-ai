<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use RuntimeException;
use Throwable;

/**
 * Proactive AI Service: generates scheduled NOC Digests and Alert Auto-Triage
 * summaries, and delivers them to Slack, Microsoft Teams, Telegram, or generic webhooks.
 */
final class DigestService
{
    public const CHANNEL_SLACK = 'slack';
    public const CHANNEL_TEAMS = 'teams';
    public const CHANNEL_TELEGRAM = 'telegram';
    public const CHANNEL_GENERIC = 'generic';

    /**
     * Generates a scheduled NOC briefing using the configured AI agent.
     *
     * @return array{ok: bool, title: string, markdown: string, tools_used: array<int, array<string, mixed>>, generated_at: string, error?: string}
     */
    public function generateDigest(int $hours = 24, ?string $modelProfile = null): array
    {
        $hours = max(1, min(168, $hours));
        $title = sprintf('LibreNMS AI — %dh NOC Digest (%s UTC)', $hours, gmdate('Y-m-d H:i'));

        if (! SettingsStore::isConfigured()) {
            return [
                'ok' => false,
                'title' => $title,
                'markdown' => '',
                'tools_used' => [],
                'generated_at' => gmdate('c'),
                'error' => 'LibreNMS AI is not configured yet (MCP URL and LLM settings required).',
            ];
        }

        $prompt = <<<PROMPT
Generate a concise, high-signal executive NOC Digest for the last {$hours} hours.
Use live LibreNMS tools to gather facts (do not guess). Structure your report into:
1. **Overall Network Status** (one-line verdict: Healthy / Degraded / Critical)
2. **Active Alerts & Root-Cause Clusters** (group correlated alerts; highlight top affected sites/devices)
3. **Outages & Port/Routing Anomalies** (down devices, flapping links, BGP/OSPF issues)
4. **Recent Oxidized Config Changes** (if Oxidized tools are available)
5. **Recommended Shift Priorities** (top 3-5 concrete actions for the NOC team)

Keep it crisp, factual, and formatted cleanly in Markdown.
PROMPT;

        try {
            $agent = AiAgentService::fromSettings(null, $modelProfile);
            $res = $agent->ask($prompt, [], ['page_path' => '/cli/ai:digest']);

            $replyText = (string) ($res['reply'] ?? '');
            $tools = (array) ($res['tools_used'] ?? []);
            if ($replyText !== '') {
                try {
                    (new AutonomousFeedStore())->record('digest', $title, $replyText, null, null, '', $tools);
                } catch (Throwable) {
                    // Best-effort feed logging
                }
            }

            return [
                'ok' => true,
                'title' => $title,
                'markdown' => $replyText,
                'tools_used' => $tools,
                'generated_at' => gmdate('c'),
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'title' => $title,
                'markdown' => '',
                'tools_used' => [],
                'generated_at' => gmdate('c'),
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Automatically investigates a specific LibreNMS alert ID across MCP,
     * plugin bridges (Graylog/Nautobot/Akvorado), Oxidized, and vendor manuals.
     *
     * @return array{ok: bool, title: string, markdown: string, tools_used: array<int, array<string, mixed>>, generated_at: string, error?: string}
     */
    public function triageAlert(int $alertId, ?string $modelProfile = null): array
    {
        $title = sprintf('LibreNMS AI — Auto-Triage for Alert #%d', $alertId);

        if (! SettingsStore::isConfigured()) {
            return [
                'ok' => false,
                'title' => $title,
                'markdown' => '',
                'tools_used' => [],
                'generated_at' => gmdate('c'),
                'error' => 'LibreNMS AI is not configured yet.',
            ];
        }

        $prompt = <<<PROMPT
Automatically triage LibreNMS Alert #{$alertId}.
1. Fetch the alert details (alert_get_by_id / alerts_get) and identify the affected device and rule.
2. Check the device's current status, recent eventlogs/syslogs, port/sensor/routing state, and LLDP neighbors.
3. If available, check Graylog error logs, recent Oxidized config changes, and Nautobot context.
4. If the device matches an indexed vendor manual or release notes (e.g. AOS8/AOS6/HPE/Huawei), check for known caveats or CLI commands.
5. Output a concise triage card with: **Severity & Impact**, **Likely Root Cause**, **Evidence**, and **Immediate Next Steps**.
PROMPT;

        try {
            $agent = AiAgentService::fromSettings(null, $modelProfile);
            $res = $agent->ask($prompt, [], ['page_path' => '/cli/ai:triage-alert']);

            $replyText = (string) ($res['reply'] ?? '');
            $tools = (array) ($res['tools_used'] ?? []);
            if ($replyText !== '') {
                try {
                    (new AutonomousFeedStore())->record('digest', $title, $replyText, null, null, '', $tools);
                } catch (Throwable) {
                    // Best-effort feed logging
                }
            }

            return [
                'ok' => true,
                'title' => $title,
                'markdown' => $replyText,
                'tools_used' => $tools,
                'generated_at' => gmdate('c'),
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'title' => $title,
                'markdown' => '',
                'tools_used' => [],
                'generated_at' => gmdate('c'),
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Formats and delivers a digest or triage summary to a webhook endpoint.
     *
     * @return array{ok: bool, http_code: int, error?: string}
     */
    public function sendWebhook(
        string $webhookUrl,
        string $channel,
        string $title,
        string $markdown,
        bool $verifySsl = true,
        string $telegramChatId = '',
    ): array {
        $url = trim($webhookUrl);
        if ($url === '' || ! preg_match('#^https?://#i', $url)) {
            throw new RuntimeException('Invalid webhook URL. Must start with http:// or https://.');
        }

        $payload = self::buildWebhookPayload($channel, $title, $markdown, $telegramChatId);
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (! is_string($json)) {
            throw new RuntimeException('Failed to encode webhook payload as JSON.');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL for webhook delivery.');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'User-Agent: LibreNMS-AI-Plugin/1.3',
            ],
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
        ]);

        $body = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($body === false || $curlErr !== '') {
            return ['ok' => false, 'http_code' => $httpCode, 'error' => 'Webhook request failed: '.$curlErr];
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            return [
                'ok' => false,
                'http_code' => $httpCode,
                'error' => sprintf('Webhook returned HTTP %d: %s', $httpCode, substr(trim((string) $body), 0, 240)),
            ];
        }

        return ['ok' => true, 'http_code' => $httpCode];
    }

    /**
     * Builds the JSON payload for Slack, Teams, Telegram, or Generic webhooks.
     *
     * @return array<string, mixed>
     */
    public static function buildWebhookPayload(
        string $channel,
        string $title,
        string $markdown,
        string $telegramChatId = '',
    ): array {
        $ch = self::normalizeChannel($channel);
        // Truncate overly long messages so Slack/Telegram limits aren't exceeded
        $body = strlen($markdown) > 3600 ? substr($markdown, 0, 3550)."\n\n…(truncated)" : $markdown;

        return match ($ch) {
            self::CHANNEL_SLACK => [
                'text' => "*{$title}*\n\n{$body}",
            ],
            self::CHANNEL_TEAMS => [
                '@type' => 'MessageCard',
                '@context' => 'https://schema.org/extensions',
                'summary' => $title,
                'themeColor' => '4F46E5',
                'title' => $title,
                'text' => $body,
            ],
            self::CHANNEL_TELEGRAM => array_filter([
                'chat_id' => trim($telegramChatId) !== '' ? trim($telegramChatId) : null,
                'text' => "{$title}\n\n{$body}",
                'disable_web_page_preview' => true,
            ], static fn ($v) => $v !== null),
            default => [
                'source' => 'librenms-ai',
                'title' => $title,
                'markdown' => $markdown,
                'generated_at' => gmdate('c'),
            ],
        };
    }

    public static function normalizeChannel(string $channel): string
    {
        $c = strtolower(trim($channel));

        return in_array($c, [self::CHANNEL_SLACK, self::CHANNEL_TEAMS, self::CHANNEL_TELEGRAM, self::CHANNEL_GENERIC], true)
            ? $c
            : self::CHANNEL_SLACK;
    }
}
