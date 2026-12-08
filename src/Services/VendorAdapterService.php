<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

/**
 * Vendor-Specific Troubleshooting Abstraction Layer (v2.24.0 — Section 6.3).
 *
 * Eliminates CLI syntax hallucinations in smaller local LLMs across mixed
 * Cisco (IOS / IOS-XE / NX-OS) and Alcatel-Lucent (AOS6 / AOS8) fleets.
 *
 * The LLM requests a canonical capability (e.g. `get_lacp_status`) instead of
 * inventing vendor CLI commands; PHP selects the exact read-only command for the
 * detected platform, parses the raw CLI output, and returns structured JSON.
 */
final class VendorAdapterService
{
    public const PLATFORM_CISCO_IOS = 'cisco_ios';
    public const PLATFORM_ALCATEL_AOS6 = 'alcatel_aos6';
    public const PLATFORM_ALCATEL_AOS8 = 'alcatel_aos8';
    public const PLATFORM_GENERIC = 'generic';

    /** All 10 canonical vendor-agnostic diagnostic capabilities. */
    public const CAPABILITIES = [
        'get_interface_status',
        'get_mac_table',
        'get_stp_state',
        'get_lacp_status',
        'get_vlan_membership',
        'get_nac_sessions',
        'get_transceiver_details',
        'get_interface_errors',
        'get_route_next_hop',
        'get_switch_stack_status',
    ];

    /**
     * Detects the normalized vendor adapter platform from LibreNMS device metadata.
     */
    public static function detectPlatform(string $os, string $version = '', string $hardware = ''): string
    {
        $o = strtolower(trim($os));
        $v = strtolower(trim($version));
        $h = strtolower(trim($hardware));

        if (str_contains($o, 'aos8') || ((str_contains($o, 'alcatel') || str_contains($o, 'aos')) && (str_starts_with($v, '8.') || str_contains($h, '6860') || str_contains($h, '6900') || str_contains($h, '6560') || str_contains($h, '6360')))) {
            return self::PLATFORM_ALCATEL_AOS8;
        }
        if (str_contains($o, 'aos6') || str_contains($o, 'aos') || str_contains($o, 'alcatel') || str_contains($h, '6850') || str_contains($h, '6450') || str_contains($h, '6250')) {
            return self::PLATFORM_ALCATEL_AOS6;
        }
        if (in_array($o, ['ios', 'iosxe', 'iosxr', 'nxos', 'cisco'], true) || str_contains($o, 'cisco') || str_contains($h, 'catalyst') || str_contains($h, 'c9')) {
            return self::PLATFORM_CISCO_IOS;
        }

        return self::PLATFORM_GENERIC;
    }

    /**
     * Selects the exact safe read-only CLI command for a platform + canonical capability.
     *
     * @param array<string, mixed> $params Optional: interface, mac, vlan, ip
     * @return array{ok: bool, platform: string, capability: string, command: string, error?: string}
     */
    public static function buildCommand(string $platform, string $capability, array $params = []): array
    {
        $cap = strtolower(trim($capability));
        if (! in_array($cap, self::CAPABILITIES, true)) {
            return ['ok' => false, 'platform' => $platform, 'capability' => $cap, 'command' => '', 'error' => "Unsupported capability '{$cap}'."];
        }

        $iface = preg_replace('/[^A-Za-z0-9\/\.\-_:]/', '', (string) ($params['interface'] ?? '')) ?? '';
        $mac = preg_replace('/[^A-Fa-f0-9:\.\-]/', '', (string) ($params['mac'] ?? '')) ?? '';
        $ip = filter_var((string) ($params['ip'] ?? ''), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? (string) $params['ip'] : '';

        $cmd = match ($platform) {
            self::PLATFORM_CISCO_IOS => match ($cap) {
                'get_interface_status' => $iface !== '' ? "show interfaces {$iface} status" : 'show interfaces status',
                'get_mac_table' => $mac !== '' ? "show mac address-table address {$mac}" : 'show mac address-table',
                'get_stp_state' => 'show spanning-tree summary',
                'get_lacp_status' => 'show etherchannel summary',
                'get_vlan_membership' => $iface !== '' ? "show interfaces {$iface} switchport" : 'show vlan brief',
                'get_nac_sessions' => $iface !== '' ? "show authentication sessions interface {$iface} details" : 'show authentication sessions',
                'get_transceiver_details' => $iface !== '' ? "show interfaces {$iface} transceiver detail" : 'show interfaces transceiver',
                'get_interface_errors' => $iface !== '' ? "show interfaces {$iface} counters errors" : 'show interfaces counters errors',
                'get_route_next_hop' => $ip !== '' ? "show ip route {$ip}" : 'show ip route summary',
                'get_switch_stack_status' => 'show switch',
            },
            self::PLATFORM_ALCATEL_AOS8 => match ($cap) {
                'get_interface_status' => $iface !== '' ? "show interfaces {$iface} status" : 'show interfaces status',
                'get_mac_table' => $mac !== '' ? "show mac-learning mac {$mac}" : 'show mac-learning',
                'get_stp_state' => 'show spantree',
                'get_lacp_status' => 'show linkagg',
                'get_vlan_membership' => 'show vlan members',
                'get_nac_sessions' => $mac !== '' ? "show unp user mac {$mac}" : 'show unp user',
                'get_transceiver_details' => $iface !== '' ? "show interfaces {$iface} ddm" : 'show interfaces ddm',
                'get_interface_errors' => $iface !== '' ? "show interfaces {$iface} counters errors" : 'show interfaces counters errors',
                'get_route_next_hop' => $ip !== '' ? "show ip routes {$ip}" : 'show ip routes',
                'get_switch_stack_status' => 'show virtual-chassis topology',
            },
            self::PLATFORM_ALCATEL_AOS6 => match ($cap) {
                'get_interface_status' => $iface !== '' ? "show interfaces {$iface} status" : 'show interfaces status',
                'get_mac_table' => $mac !== '' ? "show mac-address-table {$mac}" : 'show mac-address-table',
                'get_stp_state' => 'show spantree',
                'get_lacp_status' => 'show linkagg',
                'get_vlan_membership' => 'show vlan port',
                'get_nac_sessions' => 'show 802.1x users',
                'get_transceiver_details' => $iface !== '' ? "show interfaces {$iface} ddm" : 'show interfaces ddm',
                'get_interface_errors' => $iface !== '' ? "show interfaces {$iface} counters errors" : 'show interfaces counters errors',
                'get_route_next_hop' => $ip !== '' ? "show ip routes {$ip}" : 'show ip routes',
                'get_switch_stack_status' => 'show stack topology',
            },
            default => match ($cap) {
                'get_interface_status' => 'show interfaces status',
                'get_mac_table' => 'show mac address-table',
                'get_stp_state' => 'show spanning-tree',
                'get_lacp_status' => 'show lacp',
                'get_vlan_membership' => 'show vlan',
                'get_nac_sessions' => 'show authentication sessions',
                'get_transceiver_details' => 'show interfaces transceiver',
                'get_interface_errors' => 'show interfaces counters errors',
                'get_route_next_hop' => $ip !== '' ? "show ip route {$ip}" : 'show ip route',
                'get_switch_stack_status' => 'show chassis',
            },
        };

        return [
            'ok' => true,
            'platform' => $platform,
            'capability' => $cap,
            'command' => $cmd,
        ];
    }

    /**
     * Deterministically parses raw vendor CLI output into normalized structured JSON.
     *
     * @return array<string, mixed>
     */
    public static function parseOutput(string $platform, string $capability, string $rawOutput): array
    {
        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\r?\n/', $rawOutput) ?: []),
            static fn (string $l): bool => $l !== ''
        ));

        $parsed = match ($capability) {
            'get_lacp_status' => self::parseLacp($platform, $lines),
            'get_stp_state' => self::parseStp($lines),
            'get_transceiver_details' => self::parseTransceivers($lines),
            'get_nac_sessions' => self::parseNac($lines),
            'get_switch_stack_status' => self::parseStack($lines),
            'get_interface_errors' => self::parseErrors($lines),
            default => ['records' => array_slice($lines, 0, 40)],
        };

        return [
            'platform' => $platform,
            'capability' => $capability,
            'line_count' => count($lines),
            'parsed' => $parsed,
        ];
    }

    /** @param array<int, string> $lines @return array<string, mixed> */
    private static function parseLacp(string $platform, array $lines): array
    {
        $aggregates = [];
        foreach ($lines as $line) {
            // Cisco: "10   Po10(SU)        LACP      Gi1/0/49(P) Gi1/0/50(D)"
            if (preg_match('/^(?:\d+\s+)?(Po\d+)\(([A-Z]+)\)\s+(\S+)\s+(.+)$/i', $line, $m) === 1) {
                $members = [];
                if (preg_match_all('/(\S+)\(([A-Za-z]+)\)/', $m[4], $mm, PREG_SET_ORDER) > 0) {
                    foreach ($mm as $item) {
                        $members[] = ['interface' => $item[1], 'flag' => $item[2], 'active' => strtoupper($item[2]) === 'P'];
                    }
                }
                $aggregates[] = [
                    'aggregate' => $m[1],
                    'state' => $m[2],
                    'protocol' => $m[3],
                    'members' => $members,
                    'active_members' => count(array_filter($members, static fn (array $x): bool => $x['active'])),
                    'total_members' => count($members),
                ];
            }
            // AOS6/AOS8: "10   Dynamic   4   UP   2   2   ..."
            elseif (preg_match('/^(\d+)\s+(Dynamic|Static)\s+\d+\s+(UP|DOWN)\s+(\d+)\s+(\d+)/i', $line, $m) === 1) {
                $aggregates[] = [
                    'aggregate' => 'linkagg '.$m[1],
                    'state' => strtoupper($m[3]),
                    'protocol' => $m[2],
                    'active_members' => (int) $m[5],
                    'total_members' => (int) $m[4],
                ];
            }
        }

        return ['aggregates' => $aggregates, 'platform' => $platform];
    }

    /** @param array<int, string> $lines @return array<string, mixed> */
    private static function parseStp(array $lines): array
    {
        $blocked = [];
        $rootBridge = null;
        foreach ($lines as $line) {
            if (preg_match('/root\s+(?:bridge|id)\s*[:=]\s*([0-9a-f:\.\-]+)/i', $line, $m) === 1) {
                $rootBridge = $m[1];
            }
            if (preg_match('/\b(BLK|BLOCKING|DISCARDING|ALT|ALTRN)\b/i', $line) === 1) {
                $blocked[] = $line;
            }
        }

        return ['root_bridge' => $rootBridge, 'blocked_entries' => $blocked, 'blocked_count' => count($blocked)];
    }

    /** @param array<int, string> $lines @return array<string, mixed> */
    private static function parseTransceivers(array $lines): array
    {
        $readings = [];
        foreach ($lines as $line) {
            if (preg_match('/([A-Za-z0-9\/]+).*?(-?\d+\.\d+)\s*(?:dBm)?/i', $line, $m) === 1) {
                $val = (float) $m[2];
                if ($val >= -40.0 && $val <= 10.0) {
                    $readings[] = ['interface' => $m[1], 'dbm' => $val, 'low_warning' => $val <= -14.0];
                }
            }
        }

        return ['transceivers' => array_slice($readings, 0, 32)];
    }

    /** @param array<int, string> $lines @return array<string, mixed> */
    private static function parseNac(array $lines): array
    {
        $sessions = [];
        foreach ($lines as $line) {
            if (preg_match('/([0-9a-f]{2}(?:[:\-][0-9a-f]{2}){5}|[0-9a-f]{4}\.[0-9a-f]{4}\.[0-9a-f]{4})/i', $line, $m) === 1) {
                $authOk = preg_match('/\b(authz?\s*success|authenticated|authorized|active|pass)\b/i', $line) === 1;
                $authFail = preg_match('/\b(fail|unauth|reject|quarantine|block)\b/i', $line) === 1;
                $sessions[] = [
                    'mac' => $m[1],
                    'status' => $authFail ? 'failed' : ($authOk ? 'authorized' : 'unknown'),
                    'raw' => substr($line, 0, 160),
                ];
            }
        }

        return ['sessions' => array_slice($sessions, 0, 32), 'session_count' => count($sessions)];
    }

    /** @param array<int, string> $lines @return array<string, mixed> */
    private static function parseStack(array $lines): array
    {
        $members = [];
        foreach ($lines as $line) {
            if (preg_match('/^\*?\s*(\d+)\s+(Master|Primary|Secondary|Member|Standby|Ready|Idle|PassThru)\b/i', $line, $m) === 1) {
                $members[] = ['chassis_id' => (int) $m[1], 'role_or_state' => $m[2], 'raw' => substr($line, 0, 140)];
            }
        }

        return ['members' => $members, 'member_count' => count($members)];
    }

    /** @param array<int, string> $lines @return array<string, mixed> */
    private static function parseErrors(array $lines): array
    {
        $nonzero = [];
        foreach ($lines as $line) {
            if (preg_match('/^([A-Za-z0-9\/\.\-]+)\s+(\d+)\s+(\d+)\s+(\d+)/', $line, $m) === 1) {
                $sum = (int) $m[2] + (int) $m[3] + (int) $m[4];
                if ($sum > 0) {
                    $nonzero[] = ['interface' => $m[1], 'error_sum' => $sum, 'raw' => substr($line, 0, 140)];
                }
            }
        }

        return ['interfaces_with_errors' => array_slice($nonzero, 0, 32)];
    }
}
