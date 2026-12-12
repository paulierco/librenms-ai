<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Throwable;

/**
 * Lightweight server-side token & request usage tracker persisted in
 * `storage/app/librenms-ai/usage.json` (zero DB migrations needed).
 * Tracks global totals, per-user stats, per-model breakdown, and daily totals.
 */
final class TokenUsageStore
{
    private readonly string $filePath;

    public function __construct(?string $filePath = null)
    {
        if ($filePath !== null && $filePath !== '') {
            $this->filePath = $filePath;
        } elseif (function_exists('storage_path')) {
            $this->filePath = storage_path('app/librenms-ai/usage.json');
        } else {
            $this->filePath = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-usage.json';
        }
    }

    public function record(
        int $userId,
        string $username,
        string $model,
        int $promptTokens,
        int $completionTokens,
        int $toolCalls = 0,
    ): void {
        $promptTokens = max(0, $promptTokens);
        $completionTokens = max(0, $completionTokens);
        $totalTokens = $promptTokens + $completionTokens;
        $toolCalls = max(0, $toolCalls);
        $modelKey = trim($model) !== '' ? trim($model) : 'unknown';
        $userKey = (string) max(0, $userId);
        $now = gmdate('c');
        $today = gmdate('Y-m-d');

        $data = $this->read();

        // Global totals
        $data['totals']['requests'] = (int) ($data['totals']['requests'] ?? 0) + 1;
        $data['totals']['prompt_tokens'] = (int) ($data['totals']['prompt_tokens'] ?? 0) + $promptTokens;
        $data['totals']['completion_tokens'] = (int) ($data['totals']['completion_tokens'] ?? 0) + $completionTokens;
        $data['totals']['total_tokens'] = (int) ($data['totals']['total_tokens'] ?? 0) + $totalTokens;
        $data['totals']['tool_calls'] = (int) ($data['totals']['tool_calls'] ?? 0) + $toolCalls;
        $data['totals']['updated_at'] = $now;

        // Per-user totals
        $u = is_array($data['users'][$userKey] ?? null) ? $data['users'][$userKey] : [
            'user_id' => $userId,
            'username' => $username !== '' ? $username : ('user_'.$userId),
            'requests' => 0,
            'prompt_tokens' => 0,
            'completion_tokens' => 0,
            'total_tokens' => 0,
            'tool_calls' => 0,
            'models' => [],
            'last_used_at' => $now,
        ];
        if ($username !== '') {
            $u['username'] = $username;
        }
        $u['requests'] = (int) ($u['requests'] ?? 0) + 1;
        $u['prompt_tokens'] = (int) ($u['prompt_tokens'] ?? 0) + $promptTokens;
        $u['completion_tokens'] = (int) ($u['completion_tokens'] ?? 0) + $completionTokens;
        $u['total_tokens'] = (int) ($u['total_tokens'] ?? 0) + $totalTokens;
        $u['tool_calls'] = (int) ($u['tool_calls'] ?? 0) + $toolCalls;
        $u['last_used_at'] = $now;
        $u['models'][$modelKey] = (int) ($u['models'][$modelKey] ?? 0) + $totalTokens;
        $u['daily'] = is_array($u['daily'] ?? null) ? $u['daily'] : [];
        $ud = is_array($u['daily'][$today] ?? null) ? $u['daily'][$today] : ['requests' => 0, 'total_tokens' => 0];
        $ud['requests'] = (int) ($ud['requests'] ?? 0) + 1;
        $ud['total_tokens'] = (int) ($ud['total_tokens'] ?? 0) + $totalTokens;
        $u['daily'][$today] = $ud;
        krsort($u['daily']);
        if (count($u['daily']) > 14) {
            $u['daily'] = array_slice($u['daily'], 0, 14, true);
        }
        $data['users'][$userKey] = $u;

        // Per-model totals
        $m = is_array($data['models'][$modelKey] ?? null) ? $data['models'][$modelKey] : [
            'model' => $modelKey,
            'requests' => 0,
            'prompt_tokens' => 0,
            'completion_tokens' => 0,
            'total_tokens' => 0,
        ];
        $m['requests'] = (int) ($m['requests'] ?? 0) + 1;
        $m['prompt_tokens'] = (int) ($m['prompt_tokens'] ?? 0) + $promptTokens;
        $m['completion_tokens'] = (int) ($m['completion_tokens'] ?? 0) + $completionTokens;
        $m['total_tokens'] = (int) ($m['total_tokens'] ?? 0) + $totalTokens;
        $data['models'][$modelKey] = $m;

        // Rolling 30-day daily summary
        $d = is_array($data['daily'][$today] ?? null) ? $data['daily'][$today] : ['requests' => 0, 'total_tokens' => 0];
        $d['requests'] = (int) ($d['requests'] ?? 0) + 1;
        $d['total_tokens'] = (int) ($d['total_tokens'] ?? 0) + $totalTokens;
        $data['daily'][$today] = $d;
        krsort($data['daily']);
        if (count($data['daily']) > 30) {
            $data['daily'] = array_slice($data['daily'], 0, 30, true);
        }

        $this->write($data);
    }

    /**
     * Returns full usage report for Admin Settings (users sorted by total_tokens desc).
     *
     * @return array{
     *   totals: array<string, mixed>,
     *   users: array<int, array<string, mixed>>,
     *   models: array<int, array<string, mixed>>,
     *   daily: array<string, array<string, int>>
     * }
     */
    public function summary(): array
    {
        $data = $this->read();

        $users = array_values(array_filter((array) ($data['users'] ?? []), 'is_array'));
        foreach ($users as &$u) {
            $topModel = '';
            $topVal = -1;
            foreach ((array) ($u['models'] ?? []) as $mName => $mTokens) {
                if ((int) $mTokens > $topVal) {
                    $topVal = (int) $mTokens;
                    $topModel = (string) $mName;
                }
            }
            $u['top_model'] = $topModel;
        }
        unset($u);
        usort($users, static fn (array $a, array $b): int => ((int) ($b['total_tokens'] ?? 0)) <=> ((int) ($a['total_tokens'] ?? 0)));

        $models = array_values(array_filter((array) ($data['models'] ?? []), 'is_array'));
        $totalEstCost = 0.0;
        foreach ($models as &$m) {
            $est = self::estimateCost(
                (string) ($m['model'] ?? ''),
                (int) ($m['prompt_tokens'] ?? 0),
                (int) ($m['completion_tokens'] ?? 0)
            );
            $m['estimated_cost_usd'] = $est;
            $totalEstCost += $est;
        }
        unset($m);
        usort($models, static fn (array $a, array $b): int => ((int) ($b['total_tokens'] ?? 0)) <=> ((int) ($a['total_tokens'] ?? 0)));

        $totals = is_array($data['totals'] ?? null) ? $data['totals'] : [];
        $totals['estimated_cost_usd'] = round($totalEstCost, 4);

        return [
            'totals' => $totals,
            'users' => $users,
            'models' => $models,
            'daily' => is_array($data['daily'] ?? null) ? $data['daily'] : [],
        ];
    }

    /**
     * Estimates USD spend for a model using typical published $/1M token rates.
     * Local Ollama / self-hosted models without cloud pricing return 0.0.
     */
    public static function estimateCost(string $model, int $promptTokens, int $completionTokens): float
    {
        $m = strtolower(trim($model));
        if ($m === '') {
            return 0.0;
        }

        // [input_per_1m, output_per_1m] in USD
        $rates = match (true) {
            str_contains($m, 'claude-opus') || str_contains($m, 'opus-4') => [15.0, 75.0],
            str_contains($m, 'claude-sonnet') || str_contains($m, 'sonnet-4') || str_contains($m, 'sonnet-3') => [3.0, 15.0],
            str_contains($m, 'claude-haiku') || str_contains($m, 'haiku') => [0.80, 4.0],
            str_contains($m, 'gpt-4o-mini') => [0.15, 0.60],
            str_contains($m, 'gpt-4o') || str_contains($m, 'gpt-4.1') => [2.50, 10.0],
            str_contains($m, 'gpt-5') => [1.25, 10.0],
            str_contains($m, 'gemini-2.5-pro') || str_contains($m, 'gemini-pro') => [1.25, 10.0],
            str_contains($m, 'gemini-2.5-flash') || str_contains($m, 'gemini-2.0-flash') || str_contains($m, 'flash-lite') => [0.15, 0.60],
            str_contains($m, 'deepseek') && str_contains($m, 'r1') => [0.55, 2.19],
            str_contains($m, 'deepseek') => [0.27, 1.10],
            str_contains($m, 'qwen') && ! str_contains($m, ':') => [0.30, 1.20],
            default => [0.0, 0.0], // local Ollama / unknown model
        };

        $cost = (($promptTokens / 1_000_000) * $rates[0]) + (($completionTokens / 1_000_000) * $rates[1]);

        return round(max(0.0, $cost), 4);
    }

    /**
     * Returns usage totals for a single user.
     *
     * @return array{requests: int, prompt_tokens: int, completion_tokens: int, total_tokens: int, tool_calls: int}
     */
    public function forUser(int $userId): array
    {
        $data = $this->read();
        $u = $data['users'][(string) $userId] ?? null;
        if (! is_array($u)) {
            return [
                'requests' => 0,
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
                'tool_calls' => 0,
            ];
        }

        return [
            'requests' => (int) ($u['requests'] ?? 0),
            'prompt_tokens' => (int) ($u['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($u['completion_tokens'] ?? 0),
            'total_tokens' => (int) ($u['total_tokens'] ?? 0),
            'tool_calls' => (int) ($u['tool_calls'] ?? 0),
            'today_requests' => (int) ($u['daily'][gmdate('Y-m-d')]['requests'] ?? 0),
            'today_tokens' => (int) ($u['daily'][gmdate('Y-m-d')]['total_tokens'] ?? 0),
        ];
    }

    /**
     * Checks whether a user has exceeded their configured daily token or request budget.
     *
     * @return array{allowed: bool, reason?: string, today_tokens: int, today_requests: int}
     */
    public function checkDailyBudget(int $userId, int $dailyTokenLimit = 0, int $dailyRequestLimit = 0): array
    {
        $u = $this->forUser($userId);
        $todayTok = (int) ($u['today_tokens'] ?? 0);
        $todayReq = (int) ($u['today_requests'] ?? 0);

        if ($dailyRequestLimit > 0 && $todayReq >= $dailyRequestLimit) {
            return [
                'allowed' => false,
                'reason' => sprintf('Daily request limit reached (%d / %d requests today). Resets at 00:00 UTC.', $todayReq, $dailyRequestLimit),
                'today_tokens' => $todayTok,
                'today_requests' => $todayReq,
            ];
        }
        if ($dailyTokenLimit > 0 && $todayTok >= $dailyTokenLimit) {
            return [
                'allowed' => false,
                'reason' => sprintf('Daily token budget reached (%s / %s tokens today). Resets at 00:00 UTC.', number_format($todayTok), number_format($dailyTokenLimit)),
                'today_tokens' => $todayTok,
                'today_requests' => $todayReq,
            ];
        }

        return [
            'allowed' => true,
            'today_tokens' => $todayTok,
            'today_requests' => $todayReq,
        ];
    }

    public function reset(): void
    {
        $this->write($this->emptyPayload());
    }

    /**
     * @return array<string, mixed>
     */
    private function read(): array
    {
        if (! is_file($this->filePath)) {
            return $this->emptyPayload();
        }
        try {
            $raw = file_get_contents($this->filePath);
            if ($raw === false || trim($raw) === '') {
                return $this->emptyPayload();
            }
            $decoded = json_decode($raw, true);
            if (! is_array($decoded)) {
                return $this->emptyPayload();
            }

            return array_replace_recursive($this->emptyPayload(), $decoded);
        } catch (Throwable) {
            return $this->emptyPayload();
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function write(array $data): void
    {
        $dir = dirname($this->filePath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            @file_put_contents($this->filePath, $json, LOCK_EX);
            @chmod($this->filePath, 0640);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyPayload(): array
    {
        return [
            'totals' => [
                'requests' => 0,
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
                'tool_calls' => 0,
                'updated_at' => null,
            ],
            'users' => [],
            'models' => [],
            'model_quality' => [],
            'daily' => [],
        ];
    }

    /**
     * #7: Records a model quality evaluation observation (diagnosis accuracy, duration,
     * tool success rate, unsupported claims) for the Model Performance Dashboard.
     *
     * @param array{
     *   accurate?: bool,
     *   duration_ms?: int,
     *   tools_total?: int,
     *   tools_succeeded?: int,
     *   unsupported_claim?: bool,
     *   tokens?: int
     * } $obs
     */
    public function recordQualityObservation(string $model, array $obs): void
    {
        $mKey = trim($model) !== '' ? trim($model) : 'unknown';
        $data = $this->read();
        if (! isset($data['model_quality']) || ! is_array($data['model_quality'])) {
            $data['model_quality'] = [];
        }
        if (! isset($data['model_quality'][$mKey]) || ! is_array($data['model_quality'][$mKey])) {
            $data['model_quality'][$mKey] = [
                'runs' => 0,
                'accurate_runs' => 0,
                'durations_ms' => [],
                'tools_total' => 0,
                'tools_succeeded' => 0,
                'unsupported_claims' => 0,
                'total_tokens' => 0,
            ];
        }

        $q = &$data['model_quality'][$mKey];
        $q['runs']++;
        if (! empty($obs['accurate'])) {
            $q['accurate_runs']++;
        }
        if (isset($obs['duration_ms']) && is_numeric($obs['duration_ms'])) {
            $q['durations_ms'][] = max(0, (int) $obs['duration_ms']);
            if (count($q['durations_ms']) > 200) {
                $q['durations_ms'] = array_slice($q['durations_ms'], -200);
            }
        }
        $q['tools_total'] += max(0, (int) ($obs['tools_total'] ?? 0));
        $q['tools_succeeded'] += max(0, (int) ($obs['tools_succeeded'] ?? 0));
        if (! empty($obs['unsupported_claim'])) {
            $q['unsupported_claims']++;
        }
        $q['total_tokens'] += max(0, (int) ($obs['tokens'] ?? 0));
        unset($q);

        $this->write($data);
    }

    /**
     * #7: Returns the Model Performance Dashboard leaderboard ranked by diagnosis accuracy.
     *
     * @return array<int, array{
     *   model: string,
     *   runs: int,
     *   diagnosis_accuracy_pct: float,
     *   median_duration_s: float,
     *   tool_success_pct: float,
     *   unsupported_claims_pct: float,
     *   avg_tokens: int
     * }>
     */
    public function modelPerformanceDashboard(): array
    {
        $data = $this->read();
        $mq = is_array($data['model_quality'] ?? null) ? $data['model_quality'] : [];
        $rows = [];

        foreach ($mq as $model => $q) {
            if (! is_array($q)) {
                continue;
            }
            $runs = max(0, (int) ($q['runs'] ?? 0));
            if ($runs === 0) {
                continue;
            }
            $durs = array_values(array_map('intval', (array) ($q['durations_ms'] ?? [])));
            sort($durs, SORT_NUMERIC);
            $medianMs = 0;
            $dc = count($durs);
            if ($dc > 0) {
                $mid = (int) floor($dc / 2);
                $medianMs = ($dc % 2 === 1) ? $durs[$mid] : (int) round(($durs[$mid - 1] + $durs[$mid]) / 2);
            }
            $toolsTotal = max(0, (int) ($q['tools_total'] ?? 0));
            $toolsOk = max(0, (int) ($q['tools_succeeded'] ?? 0));

            $rows[] = [
                'model' => (string) $model,
                'runs' => $runs,
                'diagnosis_accuracy_pct' => round(((int) ($q['accurate_runs'] ?? 0) / $runs) * 100.0, 1),
                'median_duration_s' => round($medianMs / 1000.0, 1),
                'tool_success_pct' => $toolsTotal > 0 ? round(($toolsOk / $toolsTotal) * 100.0, 1) : 100.0,
                'unsupported_claims_pct' => round(((int) ($q['unsupported_claims'] ?? 0) / $runs) * 100.0, 1),
                'avg_tokens' => (int) round(((int) ($q['total_tokens'] ?? 0)) / $runs),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $b['diagnosis_accuracy_pct'] <=> $a['diagnosis_accuracy_pct']);

        return $rows;
    }
}
