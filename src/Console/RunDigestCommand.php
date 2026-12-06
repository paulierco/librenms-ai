<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\Ai\Services\DigestService;
use LibreNMS\Plugins\Ai\Services\SettingsStore;
use Throwable;

final class RunDigestCommand extends Command
{
    protected $signature = 'ai:digest
        {--hours=24 : Lookback window in hours (1-168)}
        {--webhook= : Override configured webhook URL}
        {--channel= : Override webhook channel (slack, teams, telegram, generic)}
        {--model= : Optional model profile ID}
        {--dry-run : Generate and print the digest without sending to the webhook}';

    protected $description = 'Generate a scheduled LibreNMS AI NOC Digest and optionally deliver it to Slack/Teams/Telegram/Webhook';

    public function handle(): int
    {
        $hours = max(1, min(168, (int) $this->option('hours')));
        $modelOpt = $this->option('model');
        $model = is_string($modelOpt) && trim($modelOpt) !== '' ? trim($modelOpt) : null;
        $dryRun = (bool) $this->option('dry-run');

        $this->info(sprintf('Generating %dh LibreNMS AI NOC Digest...', $hours));
        $svc = new DigestService();
        $res = $svc->generateDigest($hours, $model);

        if (empty($res['ok'])) {
            $this->error('Digest failed: '.(string) ($res['error'] ?? 'Unknown error'));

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
            $this->comment('No digest webhook URL configured (set one in AI Settings or pass --webhook=URL).');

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
                $this->info(sprintf('Delivered digest to %s webhook (HTTP %d).', $channel, (int) ($delivery['http_code'] ?? 200)));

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
