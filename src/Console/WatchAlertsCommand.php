<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use LibreNMS\Plugins\Ai\Services\AutonomousFeedStore;
use LibreNMS\Plugins\Ai\Services\DigestService;
use LibreNMS\Plugins\Ai\Services\SettingsStore;
use Throwable;

/**
 * Autonomous Operations Watcher (cron-friendly, e.g. every 5 minutes).
 * Automatically discovers newly fired LibreNMS alerts, deduplicates them,
 * runs a full cross-plugin AI root-cause investigation, records the result
 * in the shared Autonomous Investigations Feed, and delivers to your webhook.
 */
final class WatchAlertsCommand extends Command
{
    protected $signature = 'ai:watch
        {--limit=3 : Maximum new alerts to triage per run (1-10)}
        {--severity=critical,warning : Comma-separated alert severities to watch}
        {--model= : Optional model profile ID}
        {--dry-run : Run investigations and record locally without sending webhooks}';

    protected $description = 'Autonomously triage newly fired LibreNMS alerts and publish to the Autonomous Feed & Webhook';

    public function handle(): int
    {
        if (! SettingsStore::isConfigured()) {
            $this->error('LibreNMS AI is not configured yet.');

            return 1;
        }

        $limit = max(1, min(10, (int) $this->option('limit')));
        $sevList = array_values(array_filter(array_map('trim', explode(',', strtolower((string) $this->option('severity'))))));
        $modelOpt = $this->option('model');
        $model = is_string($modelOpt) && trim($modelOpt) !== '' ? trim($modelOpt) : null;
        $dryRun = (bool) $this->option('dry-run');

        $qb = DB::table('alerts as a')
            ->leftJoin('devices as d', 'd.device_id', '=', 'a.device_id')
            ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
            ->select(['a.id', 'a.device_id', 'd.hostname', 'r.name as rule_name', 'r.severity', 'a.timestamp'])
            ->where('a.state', 1)
            ->orderByDesc('a.timestamp')
            ->limit(25);

        if ($sevList !== []) {
            $qb->whereIn('r.severity', $sevList);
        }

        $active = $qb->get();
        $feed = new AutonomousFeedStore();
        $digestSvc = new DigestService();
        $cfg = SettingsStore::all(true);
        $webhookUrl = trim((string) ($cfg['digest_webhook_url'] ?? ''));
        $channel = (string) ($cfg['digest_webhook_channel'] ?? DigestService::CHANNEL_SLACK);
        $chatId = (string) ($cfg['digest_telegram_chat_id'] ?? '');

        $triaged = 0;
        foreach ($active as $row) {
            $alertId = (int) $row->id;
            $ts = (string) ($row->timestamp ?? '');
            if ($feed->hasTriagedAlert($alertId, $ts)) {
                continue;
            }

            $host = (string) ($row->hostname ?? ('device_'.$row->device_id));
            $rule = (string) ($row->rule_name ?? ('Rule #'.$alertId));
            $this->info("Autonomously triaging Alert #{$alertId} ({$host} — {$rule})...");

            $res = $digestSvc->triageAlert($alertId, $model);
            if (empty($res['ok'])) {
                $this->warn("  ! Failed: ".(string) ($res['error'] ?? 'Unknown error'));
                continue;
            }

            $title = sprintf('[Auto-Triage] %s — %s (Alert #%d)', $host, $rule, $alertId);
            $feed->record(
                kind: 'alert_triage',
                title: $title,
                markdown: (string) ($res['markdown'] ?? ''),
                alertId: $alertId,
                deviceId: (int) ($row->device_id ?? 0),
                hostname: $host,
                toolsUsed: (array) ($res['tools_used'] ?? []),
            );
            $feed->markAlertTriaged($alertId, $ts);

            if (! $dryRun && $webhookUrl !== '') {
                try {
                    $digestSvc->sendWebhook($webhookUrl, $channel, $title, (string) ($res['markdown'] ?? ''), true, $chatId);
                } catch (Throwable $e) {
                    $this->warn('  ! Webhook delivery failed: '.$e->getMessage());
                }
            }

            $triaged++;
            if ($triaged >= $limit) {
                break;
            }
        }

        $this->info("Autonomous watch complete: {$triaged} new alert(s) triaged.");

        return 0;
    }
}
