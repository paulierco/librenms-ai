<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Throwable;

/**
 * Reusable NOC Skills Library (inspired by Datadog Bits AI Skills Library).
 * Seeds 5 starter network-operations SOP skills into `storage/app/librenms-ai/skills.json`
 * on first load so admins can freely edit, enable/disable, or delete any skill
 * (and restore starter skills at any time). Zero DB migrations.
 */
final class SkillLibraryStore
{
    private const MAX_SKILLS = 60;

    private readonly string $filePath;

    public function __construct(?string $filePath = null)
    {
        if ($filePath !== null && $filePath !== '') {
            $this->filePath = $filePath;
        } elseif (function_exists('storage_path')) {
            $this->filePath = storage_path('app/librenms-ai/skills.json');
        } else {
            $this->filePath = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-skills.json';
        }
    }

    /**
     * Starter NOC Skills seeded into the editable skills store on first load.
     *
     * @return array<int, array{id: string, name: string, description: string, triggers: array<int, string>, instructions: string, enabled: bool, built_in: bool}>
     */
    public static function builtInSkills(): array
    {
        return [
            [
                'id' => 'aos8-virtual-chassis-triage',
                'name' => 'AOS8 Virtual Chassis Triage',
                'description' => 'OmniSwitch AOS8 Virtual Chassis, VFL, DDM & split-brain troubleshooting SOP.',
                'triggers' => ['aos8', 'omniswitch', 'virtual chassis', 'vfl', 'split-brain', 'os6860', 'os6900', 'os6560', 'os6465', 'os9900', 'vc'],
                'instructions' => <<<'SOP'
1. Inspect device identity & health via `device_get`, `alerts_get`, and `sensors_list` (check chassis temperatures, fan/PSU state, and VFL optic DDM dBm levels).
2. Check Virtual Fabric Link (VFL) ports via `device_ports` and `port_errors` for CRC/input/output errors or link flaps.
3. Inspect recent logs via `logs_eventlog`, `logs_syslog`, and `plugin_graylog_device_logs` (if enabled) for VC topology changes, chassis takeover, or VFL down events.
4. Retrieve running configuration via `oxidized_config_get` (and `oxidized_diff` for recent changes) to verify `virtual-chassis vf-link` member ports, `chassis-id`, and `consistency`.
5. If vendor manuals are indexed, consult `knowledge_search_manuals` for exact AOS8 `show virtual-chassis topology`, `show virtual-chassis vf-link`, and `show interfaces ddm` verification commands.
6. Report chassis health, VFL link/optic status, split-brain risk, and concrete read-only CLI verification steps.
SOP,
                'enabled' => true,
                'built_in' => false,
            ],
            [
                'id' => 'bgp-session-flap-investigation',
                'name' => 'BGP Session Flap Investigation',
                'description' => 'Structured BGP peer down / flapping investigation SOP correlating routing, interface errors, config diffs, logs, and blast radius.',
                'triggers' => ['bgp', 'peer', 'asn', 'ebgp', 'ibgp', 'flap', 'neighbor', 'prefix', 'hold timer', 'notification'],
                'instructions' => <<<'SOP'
1. Pull BGP peer states via `bgp_list` for the affected device (identify peer IP, remote AS, state, uptime, and accepted prefixes).
2. Check the underlying L3/L2 interface via `device_ports`, `port_errors`, and `sensors_list` (optic RX/TX power) to rule out physical layer flaps or CRC bursts.
3. Check for recent configuration changes via `oxidized_versions` and `oxidized_diff` (route-maps, prefix-lists, MD5 auth, timers, or peer-group edits).
4. Correlate syslog/eventlog timelines via `logs_eventlog`, `logs_syslog`, and `plugin_graylog_device_logs` (if enabled) for BGP NOTIFICATION codes or Hold Timer Expired messages.
5. Assess downstream impact via `blast_radius` (and `port_graph` if traffic drop confirmation is helpful).
6. Summarize root-cause hypothesis (physical/optic vs config change vs remote peer) with exact timestamps and recommended remediation steps.
SOP,
                'enabled' => true,
                'built_in' => false,
            ],
            [
                'id' => 'nac-8021x-client-troubleshooting',
                'name' => 'NAC / 802.1X Client Troubleshooting',
                'description' => '802.1X, UNP, and MAB client authentication troubleshooting SOP.',
                'triggers' => ['802.1x', 'dot1x', 'nac', 'unp', 'mab', 'supplicant', 'radius', 'clearpass', 'ise', 'eap', 'auth'],
                'instructions' => <<<'SOP'
1. Query `nac_list` for the device, port, MAC address, or username to inspect authc_status, authz_status, method (802.1X vs MAB), VLAN assignment, and UNP/profile.
2. Cross-check L2/L3 presence via `fdb_search` and `arp_search` to confirm which switchport sees the MAC and whether the client obtained an IP in the expected VLAN.
3. Inspect the switchport status & errors via `device_ports` / `port_get`.
4. Fetch the port's UNP / 802.1X / RADIUS stanza via `oxidized_config_get` (or `oxidized_config_search`) to verify access-profile, classification rules, and RADIUS server config.
5. Check `logs_eventlog`, `logs_syslog`, and `plugin_graylog_device_logs` (if enabled) for RADIUS timeouts, Access-Reject, or EAP failures.
6. Conclude with the exact failure stage (link/VLAN vs supplicant EAP vs RADIUS policy vs UNP classification) and next checks.
SOP,
                'enabled' => true,
                'built_in' => false,
            ],
            [
                'id' => 'failing-sfp-optic-triage',
                'name' => 'Failing SFP / Optic Triage',
                'description' => 'Optical transceiver degradation triage SOP using DDM power levels, RRD trends, port errors, and cable inventory.',
                'triggers' => ['sfp', 'qsfp', 'optic', 'optical', 'transceiver', 'ddm', 'dbm', 'rx power', 'tx power', 'fiber', 'crc'],
                'instructions' => <<<'SOP'
1. Retrieve optical DDM sensors via `sensors_list` (filter for `dbm`, `temperature`, `current`, `voltage`) and identify transceivers near or below low-warning/critical thresholds (e.g., RX < -12 dBm or > 5 dB below baseline).
2. Inspect interface error counters via `port_errors` and `device_ports` for CRC, input errors, FCS, or link flaps on the affected port(s).
3. Render visual trend graphs via `sensor_graph` (optical RX/TX dBm) and `port_graph` (errors/bits) to distinguish sudden fiber cuts from gradual laser/patch-cord degradation.
4. Check `links_list` (LLDP/CDP neighbor) and `plugin_nautobot_device` (if Nautobot bridge is enabled) to identify the remote peer port and physical cable/circuit ID.
5. Recommend targeted physical action (clean/reseat fiber patch cord, test spare optic on local vs remote end, inspect patch panel attenuation).
SOP,
                'enabled' => true,
                'built_in' => false,
            ],
            [
                'id' => 'aos-to-hpe-huawei-migration',
                'name' => 'AOS to HPE / Huawei Migration',
                'description' => 'Cross-vendor switch configuration translation SOP grounded in indexed vendor manuals.',
                'triggers' => ['migrate', 'migration', 'translate', 'translation', 'aos6', 'aos8', 'aruba', 'comware', 'procurve', 'hpe', 'huawei', 'vrp', 'cx'],
                'instructions' => <<<'SOP'
1. Retrieve the complete source device running configuration via `oxidized_config_get` (and check active VLANs/ports via `device_ports` / `vlans_list` if available).
2. Before writing target-vendor CLI syntax, call `knowledge_search_manuals` to verify exact command syntax for the target OS (HPE ArubaOS-CX, Comware, Huawei VRP, or AOS8) — never guess unfamiliar syntax.
3. Translate section by section in a clean side-by-side mapping: System/NTP/SNMP, VLANs & L2 trunks/LAGs (LACP), STP/loop-guard, 802.1X/UNP/RADIUS, L3 SVIs/routing, and Management ACLs/SSH.
4. Explicitly flag any vendor-specific feature gaps or behavioral differences (e.g., AOS UNP dynamic classification vs ArubaOS-CX device-profile / Huawei NAC templates, default STP mode, native VLAN tagging).
5. Provide a pre-cutover validation checklist and rollback plan.
SOP,
                'enabled' => true,
                'built_in' => false,
            ],
        ];
    }

    /**
     * Returns all skills (all editable and deletable).
     *
     * @return array<int, array{id: string, name: string, description: string, triggers: array<int, string>, instructions: string, enabled: bool, built_in: bool}>
     */
    public function listAll(): array
    {
        return $this->readState()['skills'];
    }

    /**
     * Finds a single skill by ID (slug).
     *
     * @return array{id: string, name: string, description: string, triggers: array<int, string>, instructions: string, enabled: bool, built_in: bool}|null
     */
    public function get(string $id): ?array
    {
        $slug = self::slugify($id);
        foreach ($this->listAll() as $skill) {
            if ($skill['id'] === $slug) {
                return $skill;
            }
        }

        return null;
    }

    /**
     * Creates or updates any skill (including starter skills).
     *
     * @param array<string, mixed> $data
     * @return array{id: string, name: string, description: string, triggers: array<int, string>, instructions: string, enabled: bool, built_in: bool}
     */
    public function saveCustom(array $data): array
    {
        $name = substr(trim((string) ($data['name'] ?? '')), 0, 100);
        $rawId = trim((string) ($data['id'] ?? ''));
        $id = self::slugify($rawId !== '' ? $rawId : $name);
        if ($id === '') {
            $id = 'skill-'.bin2hex(random_bytes(4));
        }

        $description = substr(trim((string) ($data['description'] ?? '')), 0, 240);
        $instructions = substr(trim((string) ($data['instructions'] ?? '')), 0, 6000);
        $enabled = array_key_exists('enabled', $data) ? (bool) $data['enabled'] : true;

        $rawTriggers = $data['triggers'] ?? [];
        if (is_string($rawTriggers)) {
            $rawTriggers = preg_split('/[,;\n]+/', $rawTriggers) ?: [];
        }
        $triggers = array_values(array_unique(array_filter(array_map(
            static fn ($t): string => strtolower(trim((string) $t)),
            is_array($rawTriggers) ? $rawTriggers : []
        ), static fn (string $t): bool => $t !== '')));
        $triggers = array_slice($triggers, 0, 25);

        $entry = [
            'id' => $id,
            'name' => $name !== '' ? $name : $id,
            'description' => $description !== '' ? $description : 'Custom NOC Skill',
            'triggers' => $triggers,
            'instructions' => $instructions,
            'enabled' => $enabled,
            'built_in' => false,
        ];

        $state = $this->readState();
        $updated = false;
        foreach ($state['skills'] as $idx => $existing) {
            if (($existing['id'] ?? '') === $id) {
                $state['skills'][$idx] = $entry;
                $updated = true;
                break;
            }
        }
        if (! $updated) {
            $state['skills'][] = $entry;
            if (count($state['skills']) > self::MAX_SKILLS) {
                $state['skills'] = array_slice($state['skills'], -self::MAX_SKILLS);
            }
        }

        $this->writeState($state);

        return $entry;
    }

    /**
     * Enables or disables any skill.
     */
    public function toggle(string $id, bool $enabled): bool
    {
        $slug = self::slugify($id);
        $state = $this->readState();

        foreach ($state['skills'] as $idx => $skill) {
            if (($skill['id'] ?? '') === $slug) {
                $state['skills'][$idx]['enabled'] = $enabled;
                $this->writeState($state);

                return true;
            }
        }

        return false;
    }

    /**
     * Deletes any skill (including starter skills).
     */
    public function delete(string $id): bool
    {
        $slug = self::slugify($id);
        $state = $this->readState();
        $before = count($state['skills']);
        $state['skills'] = array_values(array_filter(
            $state['skills'],
            static fn (array $s): bool => ($s['id'] ?? '') !== $slug
        ));

        if (count($state['skills']) === $before) {
            return false;
        }

        $this->writeState($state);

        return true;
    }

    /**
     * Restores any missing starter skills without overwriting existing user edits or custom skills.
     */
    public function restoreDefaults(): int
    {
        $state = $this->readState();
        $existingIds = array_fill_keys(array_map(static fn (array $s): string => (string) $s['id'], $state['skills']), true);
        $added = 0;
        foreach (self::builtInSkills() as $starter) {
            if (! isset($existingIds[$starter['id']])) {
                $state['skills'][] = $starter;
                $added++;
            }
        }
        if ($added > 0) {
            $this->writeState($state);
        }

        return $added;
    }

    /**
     * Matches up to $limit enabled skills whose trigger keywords or ID/name appear in the query.
     *
     * @return array<int, array{id: string, name: string, description: string, triggers: array<int, string>, instructions: string, enabled: bool, built_in: bool}>
     */
    public function matchForQuery(string $query, int $limit = 2): array
    {
        $q = strtolower(trim($query));
        if ($q === '' || $limit <= 0) {
            return [];
        }

        $scored = [];
        foreach ($this->listAll() as $idx => $skill) {
            if (empty($skill['enabled']) || trim($skill['instructions']) === '') {
                continue;
            }
            $score = 0;
            if (str_contains($q, strtolower($skill['id']))) {
                $score += 20;
            }
            foreach ($skill['triggers'] as $kw) {
                $kwLower = strtolower(trim($kw));
                if ($kwLower === '') {
                    continue;
                }
                if (preg_match('/(?<![a-z0-9])'.preg_quote($kwLower, '/').'(?![a-z0-9])/i', $q) === 1) {
                    $score += 5;
                } elseif (strlen($kwLower) >= 4 && str_contains($q, $kwLower)) {
                    $score += 3;
                }
            }
            if ($score > 0) {
                $scored[] = ['score' => $score, 'idx' => $idx, 'skill' => $skill];
            }
        }

        usort($scored, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($a['idx'] <=> $b['idx']));

        return array_map(
            static fn (array $row): array => $row['skill'],
            array_slice($scored, 0, $limit)
        );
    }

    public static function slugify(string $value): string
    {
        $s = strtolower(trim($value));
        $s = preg_replace('/[^a-z0-9_-]+/', '-', $s) ?? '';
        $s = trim($s, '-_');

        return substr($s, 0, 64);
    }

    /**
     * @return array{seeded: bool, skills: array<int, array{id: string, name: string, description: string, triggers: array<int, string>, instructions: string, enabled: bool, built_in: bool}>}
     */
    private function readState(): array
    {
        if (! is_file($this->filePath)) {
            $seeded = ['seeded' => true, 'skills' => self::builtInSkills()];
            $this->writeState($seeded);

            return $seeded;
        }

        try {
            $raw = file_get_contents($this->filePath);
            if ($raw === false || trim($raw) === '') {
                $seeded = ['seeded' => true, 'skills' => self::builtInSkills()];
                $this->writeState($seeded);

                return $seeded;
            }
            $decoded = json_decode($raw, true);
            if (! is_array($decoded)) {
                return ['seeded' => true, 'skills' => self::builtInSkills()];
            }

            // Seamless migration from v2.2.0 format ({disabled_builtins, custom}) to unified editable skills array
            if (! array_key_exists('skills', $decoded)) {
                $disabled = array_fill_keys(array_map(
                    static fn ($d): string => self::slugify((string) $d),
                    (array) ($decoded['disabled_builtins'] ?? [])
                ), true);

                $migrated = [];
                foreach (self::builtInSkills() as $starter) {
                    $starter['enabled'] = ! isset($disabled[$starter['id']]);
                    $migrated[] = $starter;
                }
                foreach ((array) ($decoded['custom'] ?? []) as $c) {
                    if (is_array($c) && ! empty($c['id'])) {
                        $migrated[] = $this->normalizeSkillRow($c);
                    }
                }
                $state = ['seeded' => true, 'skills' => $migrated];
                $this->writeState($state);

                return $state;
            }

            $skills = [];
            foreach ((array) $decoded['skills'] as $row) {
                if (is_array($row) && ! empty($row['id'])) {
                    $skills[] = $this->normalizeSkillRow($row);
                }
            }

            return ['seeded' => true, 'skills' => $skills];
        } catch (Throwable) {
            return ['seeded' => true, 'skills' => self::builtInSkills()];
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: string, name: string, description: string, triggers: array<int, string>, instructions: string, enabled: bool, built_in: bool}
     */
    private function normalizeSkillRow(array $row): array
    {
        $triggers = array_values(array_filter(array_map(
            static fn ($t): string => strtolower(trim((string) $t)),
            is_array($row['triggers'] ?? null) ? $row['triggers'] : []
        )));

        return [
            'id' => self::slugify((string) $row['id']),
            'name' => substr(trim((string) ($row['name'] ?? $row['id'])), 0, 100),
            'description' => substr(trim((string) ($row['description'] ?? '')), 0, 240),
            'triggers' => $triggers,
            'instructions' => substr(trim((string) ($row['instructions'] ?? '')), 0, 6000),
            'enabled' => (bool) ($row['enabled'] ?? true),
            'built_in' => false,
        ];
    }

    /**
     * @param array{seeded: bool, skills: array<int, array<string, mixed>>} $state
     */
    private function writeState(array $state): void
    {
        $dir = dirname($this->filePath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            @file_put_contents($this->filePath, $json, LOCK_EX);
            @chmod($this->filePath, 0640);
        }
    }
}
