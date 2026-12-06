<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Throwable;

/**
 * Editable AI Agent Personas store (seeded with 4 starter personas on first load).
 * Persisted in `storage/app/librenms-ai/personas.json` (zero DB migrations) so admins
 * can rename, edit instructions, bind a preferred LLM model profile, add new personas,
 * delete any starter persona, or restore starter personas at any time.
 */
final class PersonaStore
{
    private const MAX_PERSONAS = 40;

    private readonly string $filePath;

    public function __construct(?string $filePath = null)
    {
        if ($filePath !== null && $filePath !== '') {
            $this->filePath = $filePath;
        } elseif (function_exists('storage_path')) {
            $this->filePath = storage_path('app/librenms-ai/personas.json');
        } else {
            $this->filePath = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-personas.json';
        }
    }

    /**
     * Starter AI Agent Personas seeded on first load.
     *
     * @return array<int, array{id: string, name: string, description: string, instructions: string, model_profile: string}>
     */
    public static function starterPersonas(): array
    {
        return [
            [
                'id' => 'default',
                'name' => 'NOC Generalist (Default)',
                'description' => 'Balanced LibreNMS troubleshooting across alerts, ports, routing, logs & Oxidized.',
                'instructions' => '',
                'model_profile' => '',
            ],
            [
                'id' => 'security_analyst',
                'name' => 'Security Analyst',
                'description' => 'Focuses on CVEs, SNMPv1/v2c exposure, NAC posture, DoS/auth logs & config hardening.',
                'instructions' => 'Act as a senior Network Security Analyst. Prioritize CVE exposure, weak authentication/SNMPv1-v2c, fail-open NAC, DoS/auth log anomalies, and concrete vendor hardening CLI commands.',
                'model_profile' => '',
            ],
            [
                'id' => 'switch_specialist',
                'name' => 'Switch & AOS8 Specialist',
                'description' => 'Deep L2/L3 switch specialist (AOS6/AOS8, Virtual Chassis, STP, LACP, DDM optics, UNP/NAC).',
                'instructions' => 'Act as a Principal Switching Engineer specializing in Alcatel-Lucent OmniSwitch AOS6/AOS8, HPE ArubaOS-CX, and Huawei VRP. Always verify CLI syntax and release-note caveats against indexed vendor manuals via knowledge_search_manuals.',
                'model_profile' => '',
            ],
            [
                'id' => 'automation_architect',
                'name' => 'Migration & Ansible Architect',
                'description' => 'Cross-vendor config migration (AOS → HPE/Huawei), golden compliance & Semaphore playbooks.',
                'instructions' => 'Act as a Network Automation & Migration Architect. Produce clean, idempotent Ansible playbooks, golden-config compliance matrices, and accurate cross-vendor CLI translations grounded in vendor manuals.',
                'model_profile' => '',
            ],
        ];
    }

    /**
     * @return array<int, array{id: string, name: string, description: string, instructions: string, model_profile: string}>
     */
    public function listAll(): array
    {
        return $this->readState()['personas'];
    }

    /**
     * @return array{id: string, name: string, description: string, instructions: string, model_profile: string}|null
     */
    public function get(string $id): ?array
    {
        $slug = self::slugify($id);
        foreach ($this->listAll() as $p) {
            if ($p['id'] === $slug) {
                return $p;
            }
        }

        return null;
    }

    /**
     * Creates or updates any persona (including renaming/editing starter personas).
     *
     * @param array<string, mixed> $data
     * @return array{id: string, name: string, description: string, instructions: string, model_profile: string}
     */
    public function save(array $data): array
    {
        $name = substr(trim((string) ($data['name'] ?? '')), 0, 80);
        $rawId = trim((string) ($data['id'] ?? ''));
        $id = self::slugify($rawId !== '' ? $rawId : $name);
        if ($id === '') {
            $id = 'persona_'.bin2hex(random_bytes(4));
        }

        $entry = [
            'id' => $id,
            'name' => $name !== '' ? $name : $id,
            'description' => substr(trim((string) ($data['description'] ?? '')), 0, 220),
            'instructions' => substr(trim((string) ($data['instructions'] ?? '')), 0, 4000),
            'model_profile' => substr(trim((string) ($data['model_profile'] ?? '')), 0, 64),
        ];

        $state = $this->readState();
        $updated = false;
        foreach ($state['personas'] as $idx => $existing) {
            if (($existing['id'] ?? '') === $id) {
                $state['personas'][$idx] = $entry;
                $updated = true;
                break;
            }
        }
        if (! $updated) {
            $state['personas'][] = $entry;
            if (count($state['personas']) > self::MAX_PERSONAS) {
                $state['personas'] = array_slice($state['personas'], -self::MAX_PERSONAS);
            }
        }

        $this->writeState($state);

        return $entry;
    }

    /**
     * Deletes any persona by ID.
     */
    public function delete(string $id): bool
    {
        $slug = self::slugify($id);
        $state = $this->readState();
        $before = count($state['personas']);
        $state['personas'] = array_values(array_filter(
            $state['personas'],
            static fn (array $p): bool => ($p['id'] ?? '') !== $slug
        ));

        if (count($state['personas']) === $before) {
            return false;
        }

        $this->writeState($state);

        return true;
    }

    /**
     * Restores any missing starter personas without overwriting existing edits or custom personas.
     */
    public function restoreDefaults(): int
    {
        $state = $this->readState();
        $existingIds = array_fill_keys(array_map(static fn (array $p): string => (string) $p['id'], $state['personas']), true);
        $added = 0;
        foreach (self::starterPersonas() as $starter) {
            if (! isset($existingIds[$starter['id']])) {
                $state['personas'][] = $starter;
                $added++;
            }
        }
        if ($added > 0) {
            $this->writeState($state);
        }

        return $added;
    }

    public static function slugify(string $value): string
    {
        $s = strtolower(trim($value));
        $s = preg_replace('/[^a-z0-9_-]+/', '_', $s) ?? '';
        $s = trim($s, '-_');

        return substr($s, 0, 64);
    }

    /**
     * @return array{seeded: bool, personas: array<int, array{id: string, name: string, description: string, instructions: string, model_profile: string}>}
     */
    private function readState(): array
    {
        if (! is_file($this->filePath)) {
            $seeded = ['seeded' => true, 'personas' => self::starterPersonas()];
            $this->writeState($seeded);

            return $seeded;
        }

        try {
            $raw = file_get_contents($this->filePath);
            if ($raw === false || trim($raw) === '') {
                $seeded = ['seeded' => true, 'personas' => self::starterPersonas()];
                $this->writeState($seeded);

                return $seeded;
            }
            $decoded = json_decode($raw, true);
            if (! is_array($decoded) || ! array_key_exists('personas', $decoded)) {
                return ['seeded' => true, 'personas' => self::starterPersonas()];
            }

            $list = [];
            foreach ((array) $decoded['personas'] as $row) {
                if (! is_array($row) || empty($row['id'])) {
                    continue;
                }
                $list[] = [
                    'id' => self::slugify((string) $row['id']),
                    'name' => substr(trim((string) ($row['name'] ?? $row['id'])), 0, 80),
                    'description' => substr(trim((string) ($row['description'] ?? '')), 0, 220),
                    'instructions' => substr(trim((string) ($row['instructions'] ?? '')), 0, 4000),
                    'model_profile' => substr(trim((string) ($row['model_profile'] ?? '')), 0, 64),
                ];
            }

            return ['seeded' => true, 'personas' => $list];
        } catch (Throwable) {
            return ['seeded' => true, 'personas' => self::starterPersonas()];
        }
    }

    /**
     * @param array{seeded: bool, personas: array<int, array<string, mixed>>} $state
     */
    private function writeState(array $state): void
    {
        $dir = dirname($this->filePath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== false) {
            @file_put_contents($this->filePath, $json, LOCK_EX);
            @chmod($this->filePath, 0640);
        }
    }
}
