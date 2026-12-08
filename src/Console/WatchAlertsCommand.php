<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\Ai\Services\AiAgentService;
use LibreNMS\Plugins\Ai\Services\AutonomousFeedStore;
use LibreNMS\Plugins\Ai\Services\DigestService;
use LibreNMS\Plugins\Ai\Services\IncidentEngineService;
use LibreNMS\Plugins\Ai\Services\SettingsStore;
use Throwable;

/**
 * Autonomous Operations Watcher (cron-friendly, e.g. every 5 minutes).
 * Powered by the Persistent AI Incident Investigation Engine (v2.12.0):
 *   1. Correlates & deduplicates active LibreNMS alerts into consolidated `INC-AI-XXXX` incidents
 *   2. Checks active maintenance windows and recurring-incident history
 *   3. Runs ONE consolidated AI deep investigation per newly opened incident (not per switch!)
 *   4. Detects recoveries and automatically publishes Post-Incident Reports (PIRs)
 */
final class WatchAlertsCommand extends Command
{
    protected $signature = 'ai:watch
        {--limit=3 : Maximum newly created incidents to deep-investigate per run (1-10)}
        {--model= : Optional model profile ID}
        {--dry-run : Run investigations and record locally without sending webhooks}';

    protected $description = 'Autonomously correlate alerts into persistent INC-AI incidents, investigate root causes, and detect recoveries';

    public function handle(): int
    {
        if (! SettingsStore::isConfigured()) {
            $this->error('LibreNMS AI is not configured yet.');

            return 1;
        }

        $limit = max(1, min(10, (int) $this->option('limit')));
        $modelOpt = $this->option('model');
        $model = is_string($modelOpt) && trim($modelOpt) !== '' ? trim($modelOpt) : null;
        $dryRun = (bool) $this->option('dry-run');

        $engine = new IncidentEngineService();
        $sync = $engine->syncFromLibreNms(['status' => 'all', 'limit' => 50]);

        $createdIds = (array) ($sync['created_ids'] ?? []);
        $updatedIds = (array) ($sync['updated_ids'] ?? []);
        $resolvedIds = (array) ($sync['resolved_ids'] ?? []);

        $this->info(sprintf(
            'Incident sync: %d created, %d updated, %d resolved (%d open total).',
            count($createdIds),
            count($updatedIds),
            count($resolvedIds),
            (int) ($sync['open_count'] ?? 0)
        ));

        $feed = new AutonomousFeedStore();
        $digestSvc = new DigestService();
        $cfg = SettingsStore::all(true);
        $webhookUrl = trim((string) ($cfg['digest_webhook_url'] ?? ''));
        $channel = (string) ($cfg['digest_webhook_channel'] ?? DigestService::CHANNEL_SLACK);
        $chatId = (string) ($cfg['digest_telegram_chat_id'] ?? '');

        // 1. Deep-investigate newly created consolidated incidents (up to --limit)
        $investigated = 0;
        foreach ($createdIds as $incId) {
            if ($investigated >= $limit) {
                break;
            }
            $inc = $engine->getIncident((string) $incId);
            if ($inc === null) {
                continue;
            }

            $cardMd = IncidentEngineService::renderIncidentCardMarkdown($inc);
            $aiMd = $cardMd;
            $toolsUsed = [];

            if (empty($inc['in_maintenance'])) {
                $this->info("Investigating consolidated incident {$incId} ({$inc['title']})...");
                try {
                    $agent = AiAgentService::fromSettings(null, $model);
                    $prompt = sprintf(
                        "Investigate persistent incident %s (%s). Affected devices (%d): %s. Probable root-cause device: %s (device_id=%d). Existing evidence: %s.\n"
                        ."Use LibreNMS tools (device_get, device_ports, oxidized_diff, logs_eventlog, blast_radius, and plugin bridges if available) to confirm the root cause. "
                        ."Return a concise NOC incident report with: Probable root cause, Supporting evidence bullets, and Recommended action.",
                        $inc['incident_id'],
                        $inc['title'],
                        (int) $inc['affected_devices_count'],
                        implode(', ', array_slice((array) ($inc['affected_hostnames'] ?? []), 0, 15)),
                        (string) ($inc['root_hostname'] ?? ''),
                        (int) ($inc['root_device_id'] ?? 0),
                        implode(' | ', (array) ($inc['supporting_evidence'] ?? []))
                    );
                    $res = $agent->ask($prompt, [], ['device_id' => (int) ($inc['root_device_id'] ?? 0)]);
                    $reply = trim((string) ($res['reply'] ?? ''));
                    if ($reply !== '') {
                        $aiMd = $cardMd."\n\n---\n\n".$reply;
                        $toolsUsed = (array) ($res['tools_used'] ?? []);
                        $engine->attachAiInvestigation((string) $incId, $reply);
                    }
                } catch (Throwable $e) {
                    $this->warn("  ! AI deep investigation failed for {$incId}: ".$e->getMessage());
                }
            } else {
                $this->info("Incident {$incId} is inside an active maintenance window — skipping escalation webhook.");
            }

            $title = sprintf('[%s] %s (%d devices)', $inc['incident_id'], $inc['title'], (int) $inc['affected_devices_count']);
            $feed->record(
                kind: 'alert_triage',
                title: $title,
                markdown: $aiMd,
                alertId: isset($inc['alert_ids'][0]) ? (int) $inc['alert_ids'][0] : null,
                deviceId: (int) ($inc['root_device_id'] ?? 0),
                hostname: (string) ($inc['root_hostname'] ?? ''),
                toolsUsed: $toolsUsed,
            );

            if (! $dryRun && empty($inc['in_maintenance']) && $webhookUrl !== '') {
                try {
                    $digestSvc->sendWebhook($webhookUrl, $channel, $title, $aiMd, true, $chatId);
                } catch (Throwable $e) {
                    $this->warn("  ! Webhook delivery failed for {$incId}: ".$e->getMessage());
                }
            }
            $investigated++;
        }

        // 2. Publish automatic Post-Incident Reports (PIRs) for newly resolved incidents
        foreach ($resolvedIds as $incId) {
            $inc = $engine->getIncident((string) $incId);
            if ($inc === null || empty($inc['post_incident_report'])) {
                continue;
            }
            $pirTitle = sprintf('[Resolved PIR] %s — %s', $inc['incident_id'], $inc['title']);
            $feed->record(
                kind: 'digest',
                title: $pirTitle,
                markdown: (string) $inc['post_incident_report'],
                alertId: null,
                deviceId: (int) ($inc['root_device_id'] ?? 0),
                hostname: (string) ($inc['root_hostname'] ?? ''),
                toolsUsed: [],
            );
            if (! $dryRun && empty($inc['in_maintenance']) && $webhookUrl !== '') {
                try {
                    $digestSvc->sendWebhook($webhookUrl, $channel, $pirTitle, (string) $inc['post_incident_report'], false, $chatId);
                } catch (Throwable $e) {
                    $this->warn("  ! PIR webhook delivery failed for {$incId}: ".$e->getMessage());
                }
            }
        }

        $this->info("Autonomous watch complete: {$investigated} incident(s) investigated, ".count($resolvedIds).' PIR(s) published.');

        return 0;
    }
}
