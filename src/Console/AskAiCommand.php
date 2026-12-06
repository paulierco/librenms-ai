<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\Ai\Services\AiAgentService;
use LibreNMS\Plugins\Ai\Services\SettingsStore;
use Throwable;

/**
 * Bits AI style CLI: run LibreNMS AI directly from the Linux terminal,
 * scripts, cron, or Semaphore/Ansible pipelines.
 */
final class AskAiCommand extends Command
{
    protected $signature = 'ai:ask
        {question : The question or slash runbook to ask LibreNMS AI}
        {--device= : Optional LibreNMS device_id for device context}
        {--model= : Optional model profile ID}
        {--persona= : Optional agent persona ID}
        {--json : Output full JSON payload (reply, tools_used, followups, usage)}';

    protected $description = 'Ask LibreNMS AI a question directly from the CLI (Bits AI CLI)';

    public function handle(): int
    {
        if (! SettingsStore::isConfigured()) {
            $this->error('LibreNMS AI is not configured yet. Configure an LLM in LibreNMS AI Settings.');

            return 1;
        }

        $question = trim((string) $this->argument('question'));
        if ($question === '') {
            $this->error('Please provide a question.');

            return 1;
        }

        $deviceOpt = $this->option('device');
        $modelOpt = $this->option('model');
        $personaOpt = $this->option('persona');
        $asJson = (bool) $this->option('json');

        $ctx = ['page_path' => '/cli/ai:ask'];
        if (is_numeric($deviceOpt) && (int) $deviceOpt > 0) {
            $ctx['device_id'] = (int) $deviceOpt;
        }

        $modelProfile = is_string($modelOpt) && trim($modelOpt) !== '' ? trim($modelOpt) : null;
        $personaId = is_string($personaOpt) && trim($personaOpt) !== '' ? trim($personaOpt) : null;

        try {
            $agent = AiAgentService::fromSettings(null, $modelProfile, [], $personaId);
            $res = $agent->ask($question, [], $ctx, function (array $ev) use ($asJson): void {
                if (! $asJson && ! empty($ev['text'])) {
                    $this->output->writeln('<comment>  › '.(string) $ev['text'].'</comment>');
                }
            });

            if ($asJson) {
                $this->line(json_encode([
                    'ok' => true,
                    'reply' => $res['reply'] ?? '',
                    'tools_used' => $res['tools_used'] ?? [],
                    'followups' => $res['followups'] ?? [],
                    'usage' => $res['usage'] ?? [],
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');

                return 0;
            }

            $this->line('');
            $this->line((string) ($res['reply'] ?? ''));
            $this->line('');
            $toolCount = count((array) ($res['tools_used'] ?? []));
            $tokens = (int) (($res['usage']['prompt_tokens'] ?? 0) + ($res['usage']['completion_tokens'] ?? 0));
            $this->info(sprintf('[LibreNMS AI CLI] %d tool calls · %s tokens', $toolCount, number_format($tokens)));

            return 0;
        } catch (Throwable $e) {
            if ($asJson) {
                $this->line(json_encode(['ok' => false, 'error' => $e->getMessage()]) ?: '{}');
            } else {
                $this->error('AI error: '.$e->getMessage());
            }

            return 1;
        }
    }
}
