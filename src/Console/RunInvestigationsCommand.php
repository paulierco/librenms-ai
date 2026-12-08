<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Console;

use App\Models\User;
use Illuminate\Console\Command;
use LibreNMS\Plugins\Ai\Services\AiAgentService;
use LibreNMS\Plugins\Ai\Services\BackgroundInvestigationStore;
use LibreNMS\Plugins\Ai\Services\SettingsStore;
use Throwable;

/**
 * Background Investigations Worker (cron-friendly, e.g. every minute).
 * Processes queued and interrupted long-running investigations in priority order:
 *   live_incident (100) > normal (50) > scheduled_report (10)
 * Streams progress events to BackgroundInvestigationStore so engineers can close
 * their browser and inspect live progress or completed results anytime.
 */
final class RunInvestigationsCommand extends Command
{
    protected $signature = 'ai:run-investigations {--limit=3 : Max queued investigations to execute per run (1-10)}';

    protected $description = 'Process queued and interrupted LibreNMS AI background investigations in priority order';

    public function handle(): int
    {
        if (! SettingsStore::isConfigured()) {
            $this->error('LibreNMS AI is not configured yet.');

            return 1;
        }

        $limit = max(1, min(10, (int) $this->option('limit')));
        $store = new BackgroundInvestigationStore();
        $processed = 0;

        while ($processed < $limit) {
            $job = $store->claimNext();
            if ($job === null) {
                break;
            }

            $jobId = (string) $job['id'];
            $userId = (int) ($job['user_id'] ?? 0);
            $user = ($userId > 0 && class_exists(User::class)) ? User::query()->find($userId) : null;

            $this->info(sprintf('Running [%s] %s (%s)...', $job['priority'], $jobId, substr((string) $job['question'], 0, 80)));

            try {
                $agent = AiAgentService::fromSettingsForQuery(
                    user: $user,
                    question: (string) $job['question'],
                    pageContext: (array) ($job['page_context'] ?? []),
                    modelProfileId: isset($job['model_profile']) ? (string) $job['model_profile'] : 'auto',
                    personaId: isset($job['persona_id']) ? (string) $job['persona_id'] : null,
                );

                $res = $agent->ask(
                    question: (string) $job['question'],
                    history: [],
                    pageContext: (array) ($job['page_context'] ?? []),
                    onProgress: static function (array $ev) use ($store, $jobId): void {
                        $txt = (string) ($ev['text'] ?? '');
                        if ($txt !== '') {
                            $store->appendProgress($jobId, $txt);
                        }
                    }
                );

                $store->markCompleted($jobId, (string) ($res['reply'] ?? ''), (array) ($res['tools_used'] ?? []));
                $this->info("  ✓ Completed {$jobId}");
            } catch (Throwable $e) {
                $isTransient = preg_match('/\b(timed?\s*out|timeout|connection|502|503|504)\b/i', $e->getMessage()) === 1;
                $store->markFailed($jobId, $e->getMessage(), $isTransient);
                $this->warn("  ! Failed {$jobId}: ".$e->getMessage());
            }

            $processed++;
        }

        $this->info("Background investigations run complete: {$processed} processed.");

        return 0;
    }
}
