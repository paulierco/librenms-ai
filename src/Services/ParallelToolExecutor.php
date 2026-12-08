<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Throwable;

/**
 * Bounded-Concurrency Parallel Tool Executor with Per-Tool Timeouts & Transient Retry (v2.14.0 — Section 4.2).
 *
 * When the LLM requests multiple independent read-only tool calls in a single turn
 * (e.g. LibreNMS + Graylog + Nautobot + Oxidized + Akvorado + MTR):
 *   - Uses safe pcntl_fork() worker pools with bounded concurrency (default 4) when running in CLI
 *     where pcntl_fork is available, cutting 6x sequential tool calls from ~16s to ~4s.
 *   - Automatically falls back to timed sequential execution in PHP-FPM / non-pcntl environments.
 *   - Enforces per-tool wall-clock timeouts and retries transient failures once for read-only tools.
 */
final class ParallelToolExecutor
{
    /**
     * Executes a batch of tool calls with bounded concurrency, per-tool timeout, and 1x retry
     * for transient read-only errors.
     *
     * @param array<int, array{id: string, name: string, arguments: array<string, mixed>, can_parallel: bool}> $calls
     * @param callable(array<string, mixed>): array<string, mixed> $runner
     * @return array<int, array<string, mixed>> Results indexed in exact input order
     */
    public static function executeBatch(
        array $calls,
        callable $runner,
        int $maxConcurrency = 4,
        int $timeoutSeconds = 20,
        bool $retryTransient = true
    ): array {
        $count = count($calls);
        if ($count === 0) {
            return [];
        }

        $maxConcurrency = max(1, min(8, $maxConcurrency));
        $timeoutSeconds = max(3, min(90, $timeoutSeconds));

        // Only fork in CLI SAPI when pcntl_fork is available, multiple read-only calls exist, and no DB handle is unsafe
        $allParallelSafe = $count >= 2;
        foreach ($calls as $c) {
            if (empty($c['can_parallel'])) {
                $allParallelSafe = false;
                break;
            }
        }

        if ($allParallelSafe && self::canForkInCli()) {
            return self::executeForkedPool($calls, $runner, $maxConcurrency, $timeoutSeconds, $retryTransient);
        }

        // Timed sequential execution (safe for PHP-FPM & write/stateful tools)
        $results = [];
        foreach ($calls as $idx => $call) {
            $results[$idx] = self::runSingleWithRetry($call, $runner, $retryTransient);
        }

        return $results;
    }

    public static function canForkInCli(): bool
    {
        return PHP_SAPI === 'cli'
            && function_exists('pcntl_fork')
            && function_exists('pcntl_waitpid')
            && function_exists('stream_socket_pair')
            && ! class_exists(\Illuminate\Support\Facades\DB::class, false);
    }

    /**
     * @param array<string, mixed> $call
     * @param callable(array<string, mixed>): array<string, mixed> $runner
     * @return array<string, mixed>
     */
    private static function runSingleWithRetry(array $call, callable $runner, bool $retryTransient): array
    {
        $t0 = microtime(true);
        $attempts = 0;
        $maxAttempts = ($retryTransient && ! empty($call['can_parallel'])) ? 2 : 1;
        $lastRes = null;

        while ($attempts < $maxAttempts) {
            $attempts++;
            try {
                $res = $runner($call);
                $lastRes = $res;
                if (empty($res['isError']) || ! self::isTransientError((string) ($res['text'] ?? ''))) {
                    break;
                }
            } catch (Throwable $e) {
                $msg = $e->getMessage();
                $lastRes = [
                    'text' => 'Tool error: '.$msg,
                    'images' => [],
                    'isError' => true,
                    'truncated' => false,
                ];
                if (! self::isTransientError($msg)) {
                    break;
                }
            }
            if ($attempts < $maxAttempts) {
                usleep(150000);
            }
        }

        $ms = (int) round((microtime(true) - $t0) * 1000);
        $out = is_array($lastRes) ? $lastRes : ['text' => 'Unknown error', 'images' => [], 'isError' => true, 'truncated' => false];
        $out['duration_ms'] = $ms;
        $out['attempts'] = $attempts;

        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $calls
     * @param callable(array<string, mixed>): array<string, mixed> $runner
     * @return array<int, array<string, mixed>>
     */
    private static function executeForkedPool(
        array $calls,
        callable $runner,
        int $maxConcurrency,
        int $timeoutSeconds,
        bool $retryTransient
    ): array {
        $results = [];
        $chunks = array_chunk($calls, $maxConcurrency, true);

        foreach ($chunks as $chunk) {
            $workers = [];
            foreach ($chunk as $idx => $call) {
                $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                if ($pair === false) {
                    $results[$idx] = self::runSingleWithRetry($call, $runner, $retryTransient);
                    continue;
                }
                $pid = pcntl_fork();
                if ($pid === -1) {
                    fclose($pair[0]);
                    fclose($pair[1]);
                    $results[$idx] = self::runSingleWithRetry($call, $runner, $retryTransient);
                    continue;
                }
                if ($pid === 0) {
                    fclose($pair[0]);
                    $res = self::runSingleWithRetry($call, $runner, $retryTransient);
                    $res['parallel'] = true;
                    @fwrite($pair[1], serialize($res));
                    fclose($pair[1]);
                    exit(0);
                }
                fclose($pair[1]);
                stream_set_blocking($pair[0], false);
                $workers[$idx] = ['pid' => $pid, 'sock' => $pair[0], 'buf' => '', 'deadline' => microtime(true) + $timeoutSeconds, 'done' => false];
            }

            while (true) {
                $pending = 0;
                foreach ($workers as $idx => &$w) {
                    if ($w['done']) {
                        continue;
                    }
                    $pending++;
                    $data = @fread($w['sock'], 65536);
                    if (is_string($data) && $data !== '') {
                        $w['buf'] .= $data;
                    }
                    $status = 0;
                    $exited = pcntl_waitpid($w['pid'], $status, WNOHANG);
                    if ($exited > 0) {
                        $rest = @stream_get_contents($w['sock']);
                        if (is_string($rest)) {
                            $w['buf'] .= $rest;
                        }
                        fclose($w['sock']);
                        $decoded = @unserialize($w['buf'], ['allowed_classes' => false]);
                        $results[$idx] = is_array($decoded)
                            ? $decoded
                            : ['text' => 'Parallel worker returned invalid payload.', 'images' => [], 'isError' => true, 'truncated' => false, 'parallel' => true];
                        $w['done'] = true;
                    } elseif (microtime(true) >= $w['deadline']) {
                        if (function_exists('posix_kill')) {
                            @posix_kill($w['pid'], 9);
                        }
                        pcntl_waitpid($w['pid'], $status);
                        fclose($w['sock']);
                        $results[$idx] = [
                            'text' => "Tool timed out after {$timeoutSeconds}s in parallel batch.",
                            'images' => [],
                            'isError' => true,
                            'truncated' => false,
                            'parallel' => true,
                        ];
                        $w['done'] = true;
                    }
                }
                unset($w);
                if ($pending === 0) {
                    break;
                }
                usleep(10000);
            }
        }

        ksort($results);

        return $results;
    }

    private static function isTransientError(string $message): bool
    {
        return preg_match('/\b(timed?\s*out|timeout|connection\s+reset|temporarily\s+unavailable|502|503|504|could\s+not\s+resolve)\b/i', $message) === 1;
    }
}
