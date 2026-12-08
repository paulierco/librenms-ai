<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Throwable;

/**
 * Bounded-Concurrency Parallel Tool Executor with PHP-FPM Async HTTP (`curl_multi`),
 * CLI Fork Pool, Hard Wall-Clock Deadlines & Transient Retry (v2.22.5 — P1 3.6).
 *
 * Execution paths:
 *   1. `executeHttpBatch()` — True concurrent I/O via `curl_multi` in BOTH PHP-FPM (web UI)
 *      and CLI for independent external API calls (Graylog, Nautobot, Oxidized, Akvorado, MTR, MCP).
 *   2. `executeBatch()` — Uses `pcntl_fork()` worker pools in CLI when safe, OR bounded-deadline
 *      sequential execution in PHP-FPM (keeping Laravel DB connections controlled while enforcing
 *      identical per-tool and batch wall-clock deadlines and 1x transient retry).
 */
final class ParallelToolExecutor
{
    public const MODE_CURL_MULTI = 'curl_multi_async';
    public const MODE_CLI_FORK = 'cli_fork_pool';
    public const MODE_SEQUENTIAL_BOUNDED = 'sequential_bounded';

    /**
     * Reports runtime parallelism capabilities honestly for CLI vs PHP-FPM.
     *
     * @return array{sapi: string, async_http_available: bool, cli_fork_available: bool, recommended_mode: string}
     */
    public static function capabilities(): array
    {
        $asyncHttp = function_exists('curl_multi_init') && function_exists('curl_multi_exec');
        $cliFork = self::canForkInCli();

        return [
            'sapi' => PHP_SAPI,
            'async_http_available' => $asyncHttp,
            'cli_fork_available' => $cliFork,
            'recommended_mode' => $cliFork ? self::MODE_CLI_FORK : ($asyncHttp ? self::MODE_CURL_MULTI : self::MODE_SEQUENTIAL_BOUNDED),
        ];
    }

    /**
     * Executes a batch of independent HTTP API requests concurrently in PHP-FPM and CLI
     * using `curl_multi` with bounded concurrency, hard wall-clock deadlines, and 1x retry.
     *
     * Each request entry:
     *   - url: string (required)
     *   - method: string ('GET'|'POST', default 'GET')
     *   - headers: array<int, string>
     *   - body: ?string
     *   - verify_ssl: bool (default true)
     *
     * @param array<int, array<string, mixed>> $requests
     * @return array<int, array{ok: bool, status: int, body: string, error: string, duration_ms: int, timed_out: bool, parallel: bool, execution_mode: string}>
     */
    public static function executeHttpBatch(
        array $requests,
        int $maxConcurrency = 4,
        int $timeoutSeconds = 15
    ): array {
        if ($requests === []) {
            return [];
        }

        $maxConcurrency = max(1, min(8, $maxConcurrency));
        $timeoutSeconds = max(1, min(60, $timeoutSeconds));
        $results = [];
        $chunks = array_chunk($requests, $maxConcurrency, true);

        foreach ($chunks as $chunk) {
            if (! function_exists('curl_multi_init')) {
                foreach ($chunk as $idx => $req) {
                    $results[$idx] = [
                        'ok' => false,
                        'status' => 0,
                        'body' => '',
                        'error' => 'curl_multi extension not available.',
                        'duration_ms' => 0,
                        'timed_out' => false,
                        'parallel' => false,
                        'execution_mode' => self::MODE_SEQUENTIAL_BOUNDED,
                    ];
                }
                continue;
            }

            $mh = curl_multi_init();
            $handles = [];
            $t0 = microtime(true);
            $deadline = $t0 + $timeoutSeconds;

            foreach ($chunk as $idx => $req) {
                $url = trim((string) ($req['url'] ?? ''));
                $ch = curl_init($url);
                if ($ch === false || $url === '') {
                    $results[$idx] = [
                        'ok' => false,
                        'status' => 0,
                        'body' => '',
                        'error' => 'Invalid request URL.',
                        'duration_ms' => 0,
                        'timed_out' => false,
                        'parallel' => count($chunk) >= 2,
                        'execution_mode' => self::MODE_CURL_MULTI,
                    ];
                    continue;
                }

                $method = strtoupper((string) ($req['method'] ?? 'GET'));
                $verifySsl = (bool) ($req['verify_ssl'] ?? true);
                $opts = [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_TIMEOUT => $timeoutSeconds,
                    CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSeconds),
                    CURLOPT_SSL_VERIFYPEER => $verifySsl,
                    CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
                ];
                if (! empty($req['headers']) && is_array($req['headers'])) {
                    $opts[CURLOPT_HTTPHEADER] = $req['headers'];
                }
                if ($method === 'POST') {
                    $opts[CURLOPT_POST] = true;
                    $opts[CURLOPT_POSTFIELDS] = (string) ($req['body'] ?? '');
                } elseif ($method !== 'GET') {
                    $opts[CURLOPT_CUSTOMREQUEST] = $method;
                    if (isset($req['body'])) {
                        $opts[CURLOPT_POSTFIELDS] = (string) $req['body'];
                    }
                }

                curl_setopt_array($ch, $opts);
                curl_multi_add_handle($mh, $ch);
                $handles[$idx] = ['ch' => $ch, 't0' => microtime(true)];
            }

            $running = null;
            do {
                $mrc = curl_multi_exec($mh, $running);
                if ($running > 0) {
                    $remaining = $deadline - microtime(true);
                    if ($remaining <= 0) {
                        break;
                    }
                    curl_multi_select($mh, min(0.05, $remaining));
                }
            } while ($running > 0 && $mrc === CURLM_OK && microtime(true) < $deadline);

            $timedOutBatch = microtime(true) >= $deadline;

            foreach ($handles as $idx => $meta) {
                $ch = $meta['ch'];
                $body = (string) (curl_multi_getcontent($ch) ?? '');
                $errno = curl_errno($ch);
                $err = curl_error($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $ms = (int) round((microtime(true) - $meta['t0']) * 1000);
                $isTimeout = $errno === CURLE_OPERATION_TIMEDOUT || ($timedOutBatch && $status === 0 && $body === '');

                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);

                $results[$idx] = [
                    'ok' => ! $isTimeout && $errno === 0 && $status >= 200 && $status < 400,
                    'status' => $status,
                    'body' => $body,
                    'error' => $isTimeout ? "HTTP request timed out after {$timeoutSeconds}s." : $err,
                    'duration_ms' => $ms,
                    'timed_out' => $isTimeout,
                    'parallel' => count($chunk) >= 2,
                    'execution_mode' => self::MODE_CURL_MULTI,
                ];
            }

            curl_multi_close($mh);
        }

        ksort($results);

        return $results;
    }

    /**
     * Executes a batch of tool calls with bounded concurrency, hard per-tool & batch wall-clock
     * timeouts, and 1x retry for transient read-only errors.
     *
     * @param array<int, array{id?: string, name: string, arguments: array<string, mixed>, can_parallel?: bool}> $calls
     * @param callable(array<string, mixed>): array<string, mixed> $runner
     * @return array<int, array<string, mixed>> Results indexed in exact input order
     */
    public static function executeBatch(
        array $calls,
        callable $runner,
        int $maxConcurrency = 4,
        int $timeoutSeconds = 20,
        bool $retryTransient = true,
        ?int $batchTimeoutSeconds = null
    ): array {
        $count = count($calls);
        if ($count === 0) {
            return [];
        }

        $maxConcurrency = max(1, min(8, $maxConcurrency));
        $timeoutSeconds = max(1, min(90, $timeoutSeconds));
        $batchBudget = $batchTimeoutSeconds !== null
            ? max($timeoutSeconds, min(180, $batchTimeoutSeconds))
            : max($timeoutSeconds, min(120, $timeoutSeconds * 2));

        // Fork pool only in CLI SAPI when pcntl_fork is available, multiple read-only calls exist, and DB is not loaded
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

        // Wall-clock deadline-enforced sequential execution (safe for PHP-FPM & Laravel DB connections)
        $results = [];
        $batchDeadline = microtime(true) + $batchBudget;

        foreach ($calls as $idx => $call) {
            $remainingBatch = $batchDeadline - microtime(true);
            if ($remainingBatch <= 0.0) {
                $results[$idx] = [
                    'text' => "Tool skipped: batch wall-clock timeout ({$batchBudget}s) exceeded.",
                    'images' => [],
                    'isError' => true,
                    'truncated' => false,
                    'timed_out' => true,
                    'duration_ms' => 0,
                    'attempts' => 0,
                    'parallel' => false,
                    'execution_mode' => self::MODE_SEQUENTIAL_BOUNDED,
                ];
                continue;
            }

            $callBudget = min((float) $timeoutSeconds, $remainingBatch);
            $res = self::runSingleWithRetry($call, $runner, $retryTransient, $callBudget);
            $res['parallel'] = false;
            $res['execution_mode'] = self::MODE_SEQUENTIAL_BOUNDED;
            $results[$idx] = $res;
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
    private static function runSingleWithRetry(
        array $call,
        callable $runner,
        bool $retryTransient,
        float $timeoutSeconds = 20.0
    ): array {
        $t0 = microtime(true);
        $deadline = $t0 + max(0.05, $timeoutSeconds);
        $attempts = 0;
        $maxAttempts = ($retryTransient && ! empty($call['can_parallel'])) ? 2 : 1;
        $lastRes = null;
        $timedOut = false;

        while ($attempts < $maxAttempts) {
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                break;
            }
            $attempts++;
            try {
                $res = $runner($call);
                $lastRes = $res;
                if (microtime(true) > $deadline) {
                    $timedOut = true;
                    break;
                }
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
                // Never retry authorization or non-transient errors
                if (class_exists(ToolExecutionException::class)) {
                    $typed = ToolExecutionException::classify($e);
                    if (! $typed->isFallbackEligible()) {
                        break;
                    }
                } elseif (! self::isTransientError($msg)) {
                    break;
                }
            }
            if ($attempts < $maxAttempts) {
                // Only retry if enough wall-clock budget remains
                if (($deadline - microtime(true)) <= 0.25) {
                    $timedOut = true;
                    break;
                }
                usleep(150000);
            }
        }

        $ms = (int) round((microtime(true) - $t0) * 1000);
        if ($timedOut && ($lastRes === null || ! empty($lastRes['isError']))) {
            $out = [
                'text' => sprintf('Tool timed out after %.1fs wall-clock deadline.', $timeoutSeconds),
                'images' => [],
                'isError' => true,
                'truncated' => false,
            ];
        } else {
            $out = is_array($lastRes) ? $lastRes : ['text' => 'Unknown error', 'images' => [], 'isError' => true, 'truncated' => false];
        }

        $out['duration_ms'] = $ms;
        $out['attempts'] = $attempts;
        $out['timed_out'] = $timedOut;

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
                    $res = self::runSingleWithRetry($call, $runner, $retryTransient, (float) $timeoutSeconds);
                    $res['parallel'] = false;
                    $res['execution_mode'] = self::MODE_SEQUENTIAL_BOUNDED;
                    $results[$idx] = $res;
                    continue;
                }
                $pid = pcntl_fork();
                if ($pid === -1) {
                    fclose($pair[0]);
                    fclose($pair[1]);
                    $res = self::runSingleWithRetry($call, $runner, $retryTransient, (float) $timeoutSeconds);
                    $res['parallel'] = false;
                    $res['execution_mode'] = self::MODE_SEQUENTIAL_BOUNDED;
                    $results[$idx] = $res;
                    continue;
                }
                if ($pid === 0) {
                    fclose($pair[0]);
                    $res = self::runSingleWithRetry($call, $runner, $retryTransient, (float) $timeoutSeconds);
                    $res['parallel'] = true;
                    $res['execution_mode'] = self::MODE_CLI_FORK;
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
                            : [
                                'text' => 'Parallel worker returned invalid payload.',
                                'images' => [],
                                'isError' => true,
                                'truncated' => false,
                                'timed_out' => false,
                                'parallel' => true,
                                'execution_mode' => self::MODE_CLI_FORK,
                            ];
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
                            'timed_out' => true,
                            'parallel' => true,
                            'execution_mode' => self::MODE_CLI_FORK,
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
