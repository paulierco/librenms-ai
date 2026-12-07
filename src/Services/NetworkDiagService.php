<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Opt-in, strictly read-only live network reachability tools executed from the
 * LibreNMS poller (`net_ping`, `net_traceroute`, `net_dns_lookup`).
 * Uses array-form `proc_open` (zero shell interpolation) and validates targets
 * against strict IP/hostname regexes + LibreNMS device RBAC for non-admins.
 */
final class NetworkDiagService
{
    public const TOOLS = ['net_ping', 'net_traceroute', 'net_dns_lookup'];

    public function __construct(private readonly mixed $user = null)
    {
    }

    public static function handlesTool(string $toolName): bool
    {
        return in_array($toolName, self::TOOLS, true);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTools(): array
    {
        return [
            [
                'name' => 'net_ping',
                'description' => 'Run a live 4-packet ICMP ping from the LibreNMS server to verify real-time reachability and RTT/packet loss to a device IP or hostname.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'target' => ['type' => 'string', 'description' => 'IPv4/IPv6 address or hostname (e.g. 192.0.2.10 or switch0-7.berlin)'],
                        'count' => ['type' => 'integer', 'description' => 'Packet count (1-5, default 4)'],
                    ],
                    'required' => ['target'],
                ],
            ],
            [
                'name' => 'net_traceroute',
                'description' => 'Run a live numeric traceroute (max 15 hops) from the LibreNMS server to pinpoint the exact failing hop or routing path to a device.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'target' => ['type' => 'string', 'description' => 'IPv4/IPv6 address or hostname'],
                        'max_hops' => ['type' => 'integer', 'description' => 'Max hops (1-20, default 15)'],
                    ],
                    'required' => ['target'],
                ],
            ],
            [
                'name' => 'net_dns_lookup',
                'description' => 'Resolve forward (A/AAAA/CNAME) or reverse (PTR) DNS records from the LibreNMS server.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'target' => ['type' => 'string', 'description' => 'Hostname or IP address to resolve'],
                    ],
                    'required' => ['target'],
                ],
            ],
        ];
    }

    /**
     * Strictly validates a target IP or hostname (blocks shell metacharacters, flags, spaces).
     */
    public static function sanitizeTarget(string $raw): ?string
    {
        $t = trim($raw);
        if ($t === '' || strlen($t) > 253 || str_starts_with($t, '-')) {
            return null;
        }
        if (filter_var($t, FILTER_VALIDATE_IP) !== false) {
            return $t;
        }
        if (preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(\.[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)*$/', $t) === 1) {
            return $t;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $args
     * @return array{text: string, images: array<int, mixed>, isError: bool, truncated: bool}
     */
    public function callTool(string $toolName, array $args = [], int $maxChars = 14000): array
    {
        $target = self::sanitizeTarget((string) ($args['target'] ?? ''));
        if ($target === null) {
            return [
                'text' => 'Invalid target IP or hostname.',
                'images' => [],
                'isError' => true,
                'truncated' => false,
            ];
        }

        if (! $this->isTargetAuthorized($target)) {
            return [
                'text' => "Access denied: '{$target}' is not an authorized LibreNMS device for your account (non-admins can only probe devices they have access to).",
                'images' => [],
                'isError' => true,
                'truncated' => false,
            ];
        }

        try {
            $data = match ($toolName) {
                'net_ping' => $this->runPing($target, (int) ($args['count'] ?? 4)),
                'net_traceroute' => $this->runTraceroute($target, (int) ($args['max_hops'] ?? 15)),
                'net_dns_lookup' => $this->runDnsLookup($target),
                default => throw new RuntimeException("Unknown diagnostic tool: {$toolName}"),
            };

            $text = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}';
            $truncated = strlen($text) > $maxChars;
            if ($truncated) {
                $text = substr($text, 0, $maxChars)."\n... [truncated]";
            }

            return [
                'text' => $text,
                'images' => [],
                'isError' => false,
                'truncated' => $truncated,
            ];
        } catch (Throwable $e) {
            return [
                'text' => 'Diagnostic error: '.$e->getMessage(),
                'images' => [],
                'isError' => true,
                'truncated' => false,
            ];
        }
    }

    /** @return array<string, mixed> */
    private function runPing(string $target, int $count): array
    {
        $c = max(1, min(5, $count));
        $bin = $this->findBinary(['/usr/bin/ping', '/bin/ping', 'ping']);
        if ($bin === null) {
            throw new RuntimeException('ping binary not found on LibreNMS host.');
        }
        $cmd = [$bin, '-n', '-c', (string) $c, '-W', '2', $target];
        $res = $this->execArray($cmd, 15);

        return [
            'tool' => 'net_ping',
            'target' => $target,
            'reachable' => $res['exit_code'] === 0,
            'exit_code' => $res['exit_code'],
            'output' => trim($res['stdout'] !== '' ? $res['stdout'] : $res['stderr']),
        ];
    }

    /** @return array<string, mixed> */
    private function runTraceroute(string $target, int $maxHops): array
    {
        $hops = max(1, min(20, $maxHops));
        $bin = $this->findBinary(['/usr/bin/traceroute', '/usr/sbin/traceroute', '/bin/traceroute', 'traceroute']);
        if ($bin === null) {
            $mtr = $this->findBinary(['/usr/bin/mtr', '/usr/sbin/mtr', 'mtr']);
            if ($mtr !== null) {
                $res = $this->execArray([$mtr, '-n', '-r', '-c', '2', '-m', (string) $hops, $target], 25);

                return [
                    'tool' => 'net_traceroute',
                    'engine' => 'mtr',
                    'target' => $target,
                    'exit_code' => $res['exit_code'],
                    'output' => trim($res['stdout'] !== '' ? $res['stdout'] : $res['stderr']),
                ];
            }
            throw new RuntimeException('Neither traceroute nor mtr is installed on the LibreNMS host.');
        }

        $res = $this->execArray([$bin, '-n', '-m', (string) $hops, '-w', '2', '-q', '2', $target], 25);

        return [
            'tool' => 'net_traceroute',
            'engine' => 'traceroute',
            'target' => $target,
            'exit_code' => $res['exit_code'],
            'output' => trim($res['stdout'] !== '' ? $res['stdout'] : $res['stderr']),
        ];
    }

    /** @return array<string, mixed> */
    private function runDnsLookup(string $target): array
    {
        if (filter_var($target, FILTER_VALIDATE_IP) !== false) {
            $ptr = @gethostbyaddr($target);

            return [
                'tool' => 'net_dns_lookup',
                'type' => 'reverse_ptr',
                'target' => $target,
                'ptr' => ($ptr !== false && $ptr !== $target) ? $ptr : null,
            ];
        }

        $a = @gethostbynamel($target) ?: [];
        $records = [];
        if (function_exists('dns_get_record')) {
            $raw = @dns_get_record($target, DNS_A | DNS_AAAA | DNS_CNAME);
            if (is_array($raw)) {
                $records = array_slice($raw, 0, 20);
            }
        }

        return [
            'tool' => 'net_dns_lookup',
            'type' => 'forward',
            'target' => $target,
            'ipv4' => $a,
            'records' => $records,
        ];
    }

    private function isTargetAuthorized(string $target): bool
    {
        if ($this->user === null || SettingsStore::isAdminUser($this->user)) {
            return true;
        }
        if (! class_exists(DB::class)) {
            return false;
        }
        try {
            $row = DB::table('devices')
                ->select(['device_id'])
                ->where('hostname', $target)
                ->orWhere('sysName', $target)
                ->orWhere('ip', @inet_pton($target) ?: '')
                ->first();
            if ($row === null) {
                return false;
            }
            if (method_exists($this->user, 'canAccessDevice')) {
                return (bool) $this->user->canAccessDevice((int) $row->device_id);
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param array<int, string> $candidates
     */
    private function findBinary(array $candidates): ?string
    {
        foreach ($candidates as $c) {
            if (str_starts_with($c, '/')) {
                if (is_executable($c)) {
                    return $c;
                }
            } else {
                $which = @trim((string) shell_exec('command -v '.escapeshellarg($c).' 2>/dev/null'));
                if ($which !== '' && is_executable($which)) {
                    return $which;
                }
            }
        }

        return null;
    }

    /**
     * @param array<int, string> $cmd
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function execArray(array $cmd, int $timeoutSec): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = @proc_open($cmd, $descriptors, $pipes);
        if (! is_resource($proc)) {
            throw new RuntimeException('Failed to spawn diagnostic process.');
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeoutSec;
        while (true) {
            $status = proc_get_status($proc);
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            if (! $status['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                @proc_terminate($proc);
                $stderr .= "\n[Timed out after {$timeoutSec}s]";
                break;
            }
            usleep(50000);
        }
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        return ['exit_code' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
