<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\Ai\Services\AiAgentService;
use LibreNMS\Plugins\Ai\Services\AutonomousFeedStore;
use LibreNMS\Plugins\Ai\Services\DigestService;
use LibreNMS\Plugins\Ai\Services\ScheduledJobStore;
use LibreNMS\Plugins\Ai\Services\SettingsStore;
use Throwable;

/**
 * Runs admin-configured Scheduled Custom AI Automations.
 * Recommended cron: `* * * * * librenms cd /opt/librenms && php artisan ai:run-schedules`
 */
final class RunSchedulesCommand extends Command
{
    protected $signature = 'ai:run-schedules
        {--job= : Run only a specific schedule ID (e.g. sch_...)}
        {--force : Run matching enabled job(s) immediately regardless of cron expression}
        {--dry-run : Print output to console without posting to webhook}';

    protected $description = 'Evaluate and run due Scheduled Custom AI Automations';

    public function handle(): int
    {
        if (! SettingsStore::isConfigured()) {
            $this->error('LibreNMS AI is not configured yet.');

            return self::FAILURE;
        }

        $store = new ScheduledJobStore();
        $jobs = $store->listAll();
        $onlyJob = trim((string) $this->option('job'));
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');
        $now = time();
        $nowMinute = date('Y-m-d H:i', $now);

        $cfg = SettingsStore::all(true);
        $webhookUrl = trim((string) ($cfg['digest_webhook_url'] ?? ''));
        $channel = (string) ($cfg['digest_webhook_channel'] ?? DigestService::CHANNEL_SLACK);
        $chatId = (string) ($cfg['digest_telegram_chat_id'] ?? '');

        $ran = 0;
        foreach ($jobs as $job) {
            $id = (string) ($job['id'] ?? '');
            if ($onlyJob !== '' && $id !== $onlyJob) {
                continue;
            }
            if ($onlyJob === '' && empty($job['enabled'])) {
                continue;
            }
            if (! $force) {
                if (($job['last_run_minute'] ?? '') === $nowMinute) {
                    continue;
                }
                if (! ScheduledJobStore::isDue((string) ($job['cron'] ?? ''), $now)) {
                    continue;
                }
            }

            $name = (string) ($job['name'] ?? $id);
            $prompt = trim((string) ($job['prompt'] ?? ''));
            if ($prompt === '') {
                continue;
            }

            $this->info("Running scheduled AI job [{$id}]: {$name}");
            $ran++;

            try {
                $personaId = trim((string) ($job['persona_id'] ?? '')) ?: null;
                $modelProfile = trim((string) ($job['model_profile'] ?? 'default')) ?: 'default';
                $agent = AiAgentService::fromSettings(null, $modelProfile, [], $personaId);
                $res = $agent->ask($prompt);
                $reply = trim((string) ($res['reply'] ?? ''));

                (new AutonomousFeedStore())->record(
                    kind: 'scheduled_job',
                    title: 'Scheduled: '.$name,
                    markdown: $reply,
                    alertId: null,
                    deviceId: null,
                    hostname: '',
                    toolsUsed: (array) ($res['tools_used'] ?? []),
                );

                if ($dryRun) {
                    $this->line($reply);
                    $store->markRun($id, 'ok (dry-run)', $now);
                } elseif (! empty($job['send_webhook']) && $webhookUrl !== '') {
                    $sent = (new DigestService())->sendWebhook($webhookUrl, $channel, 'LibreNMS AI — '.$name, $reply, true, $chatId);
                    $store->markRun($id, ! empty($sent['ok']) ? 'ok (sent)' : ('webhook err: '.($sent['error'] ?? 'unknown')), $now);
                } else {
                    $store->markRun($id, 'ok', $now);
                }
            } catch (Throwable $e) {
                $this->error("Job {$id} failed: ".$e->getMessage());
                $store->markRun($id, 'error: '.$e->getMessage(), $now);
            }
        }

        if ($ran === 0) {
            $this->line('No scheduled AI jobs due at '.$nowMinute.'.');
        }

        return self::SUCCESS;
    }
}
