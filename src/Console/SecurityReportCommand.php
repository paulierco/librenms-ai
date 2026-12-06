<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\Ai\Services\AiAgentService;
use LibreNMS\Plugins\Ai\Services\AutonomousFeedStore;
use LibreNMS\Plugins\Ai\Services\DigestService;
use LibreNMS\Plugins\Ai\Services\SettingsStore;
use Throwable;

/**
 * Weekly Executive Security, Capacity & Alert Hygiene Scorecard CLI.
 * Cron example: `0 8 * * 1 cd /opt/librenms && php artisan ai:security-report`
 */
final class SecurityReportCommand extends Command
{
    protected $signature = 'ai:security-report
        {--days=30 : Lookback window in days for alert fatigue audit}
        {--model= : Optional model profile ID}
        {--dry-run : Print scorecard locally without sending to webhook}';

    protected $description = 'Generate a Weekly LibreNMS Security, Capacity & Alert Hygiene Scorecard and deliver to webhook + Auto Feed';

    public function handle(): int
    {
        if (! SettingsStore::isConfigured()) {
            $this->error('LibreNMS AI is not configured yet.');

            return 1;
        }

        $days = max(7, min(90, (int) $this->option('days')));
        $modelOpt = $this->option('model');
        $model = is_string($modelOpt) && trim($modelOpt) !== '' ? trim($modelOpt) : null;
        $dryRun = (bool) $this->option('dry-run');
        $title = sprintf('LibreNMS AI — Weekly Security & Capacity Scorecard (%s)', gmdate('Y-m-d'));

        $prompt = <<<PROMPT
Generate an executive Weekly Security, Capacity & Alert Hygiene Scorecard using live LibreNMS tools:
1. Run `fleet_security_scan` to assess SNMPv1/v2c exposure, OS/firmware CVE posture (cross-check against indexed Vendor Release Notes if present), NAC status, and security/DoS syslog bursts.
2. Run `fleet_capacity_scan` to flag marginal/failing optical transceivers (dBm), high-utilization interfaces, active error ports, and >80% disk/memory pools.
3. Run `alert_noise_audit` (days={$days}) to highlight the noisiest alert rules and alerting blind spots.
4. Assign an overall **Health & Security Grade (A–F)** and list the **Top 5 Engineering Priorities** for this week.
PROMPT;

        $this->info('Generating Weekly Security & Capacity Scorecard...');
        try {
            $agent = AiAgentService::fromSettings(null, $model, [], 'security_analyst');
            $res = $agent->ask($prompt, [], ['page_path' => '/cli/ai:security-report']);
            $markdown = (string) ($res['reply'] ?? '');
            $tools = (array) ($res['tools_used'] ?? []);

            $this->line('');
            $this->info($title);
            $this->line(str_repeat('-', 60));
            $this->line($markdown);
            $this->line('');

            if ($markdown !== '') {
                (new AutonomousFeedStore())->record('digest', $title, $markdown, null, null, '', $tools);
            }

            if ($dryRun) {
                $this->comment('Dry-run mode: webhook delivery skipped.');

                return 0;
            }

            $cfg = SettingsStore::all(true);
            $webhookUrl = trim((string) ($cfg['digest_webhook_url'] ?? ''));
            if ($webhookUrl === '') {
                return 0;
            }
            $channel = (string) ($cfg['digest_webhook_channel'] ?? DigestService::CHANNEL_SLACK);
            $chatId = (string) ($cfg['digest_telegram_chat_id'] ?? '');
            $delivery = (new DigestService())->sendWebhook($webhookUrl, $channel, $title, $markdown, true, $chatId);
            if (! empty($delivery['ok'])) {
                $this->info(sprintf('Delivered scorecard to %s webhook (HTTP %d).', $channel, (int) ($delivery['http_code'] ?? 200)));

                return 0;
            }
            $this->error('Webhook delivery failed: '.(string) ($delivery['error'] ?? 'Unknown error'));

            return 1;
        } catch (Throwable $e) {
            $this->error('Scorecard failed: '.$e->getMessage());

            return 1;
        }
    }
}
