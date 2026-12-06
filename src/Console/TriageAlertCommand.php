<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\Ai\Services\DigestService;
use LibreNMS\Plugins\Ai\Services\SettingsStore;
use Throwable;

final class TriageAlertCommand extends Command
{
    protected $signature = 'ai:triage-alert
        {alert_id : Numeric LibreNMS alert ID to investigate}
        {--webhook= : Override configured webhook URL}
        {--channel= : Override webhook channel (slack, teams, telegram, generic)}
        {--model= : Optional model profile ID}
        {--dry-run : Print triage report without sending to the webhook}';

    protected $description = 'Automatically investigate a LibreNMS alert ID across MCP, Graylog, Oxidized, and vendor manuals';

    public function handle(): int
    {
        $alertId = (int) $this->argument('alert_id');
        if ($alertId <= 0) {
            $this->error('Please provide a valid positive numeric alert_id.');

            return 1;
        }

        $modelOpt = $this->option('model');
        $model = is_string($modelOpt) && trim($modelOpt) !== '' ? trim($modelOpt) : null;
        $dryRun = (bool) $this->option('dry-run');

        $this->info("Running AI auto-triage for LibreNMS Alert #{$alertId}...");
        $svc = new DigestService();
        $res = $svc->triageAlert($alertId, $model);

        if (empty($res['ok'])) {
            $this->error('Auto-triage failed: '.(string) ($res['error'] ?? 'Unknown error'));

            return 1;
        }

        $this->line('');
        $this->info($res['title']);
        $this->line(str_repeat('-', 60));
        $this->line($res['markdown']);
        $this->line('');

        if ($dryRun) {
            $this->comment('Dry-run mode: webhook delivery skipped.');

            return 0;
        }

        $cfg = SettingsStore::all(true);
        $webhookOpt = $this->option('webhook');
        $webhookUrl = is_string($webhookOpt) && trim($webhookOpt) !== ''
            ? trim($webhookOpt)
            : trim((string) ($cfg['digest_webhook_url'] ?? ''));

        if ($webhookUrl === '') {
            return 0;
        }

        $channelOpt = $this->option('channel');
        $channel = is_string($channelOpt) && trim($channelOpt) !== ''
            ? trim($channelOpt)
            : (string) ($cfg['digest_webhook_channel'] ?? DigestService::CHANNEL_SLACK);

        $chatId = (string) ($cfg['digest_telegram_chat_id'] ?? '');

        try {
            $delivery = $svc->sendWebhook($webhookUrl, $channel, $res['title'], $res['markdown'], true, $chatId);
            if (! empty($delivery['ok'])) {
                $this->info(sprintf('Delivered alert triage to %s webhook (HTTP %d).', $channel, (int) ($delivery['http_code'] ?? 200)));

                return 0;
            }
            $this->error('Webhook delivery failed: '.(string) ($delivery['error'] ?? 'Unknown error'));

            return 1;
        } catch (Throwable $e) {
            $this->error('Webhook error: '.$e->getMessage());

            return 1;
        }
    }
}
