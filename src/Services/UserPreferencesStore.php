<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Throwable;

/**
 * Private per-user AI preferences stored under Laravel's storage directory
 * (`storage/app/librenms-ai/prefs/user_{id}.json`). Never shared between users.
 */
final class UserPreferencesStore
{
    public const STYLE_CONCISE = 'concise';
    public const STYLE_BALANCED = 'balanced';
    public const STYLE_DETAILED = 'detailed';

    public const TOOLS_COLLAPSED = 'collapsed';
    public const TOOLS_EXPANDED = 'expanded';
    public const TOOLS_HIDDEN = 'hidden';

    private readonly string $baseDir;

    public function __construct(?string $baseDir = null)
    {
        if ($baseDir !== null && $baseDir !== '') {
            $this->baseDir = rtrim($baseDir, '/');
        } elseif (function_exists('storage_path')) {
            $this->baseDir = storage_path('app/librenms-ai/prefs');
        } else {
            $this->baseDir = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-prefs';
        }
    }

    /**
     * @return array{
     *   default_model_profile: string,
     *   response_style: string,
     *   tools_display: string,
     *   personal_rules: string,
     *   enable_memories: bool
     * }
     */
    public function getForUser(int $userId): array
    {
        $defaults = [
            'default_model_profile' => 'default',
            'response_style' => self::STYLE_BALANCED,
            'tools_display' => self::TOOLS_COLLAPSED,
            'personal_rules' => '',
            'enable_memories' => true,
        ];

        if ($userId <= 0) {
            return $defaults;
        }

        $path = $this->filePath($userId);
        if (! is_file($path)) {
            return $defaults;
        }

        try {
            $raw = file_get_contents($path);
            if ($raw === false || trim($raw) === '') {
                return $defaults;
            }
            $data = json_decode($raw, true);
            if (! is_array($data)) {
                return $defaults;
            }

            return [
                'default_model_profile' => trim((string) ($data['default_model_profile'] ?? 'default')) ?: 'default',
                'response_style' => self::normalizeStyle((string) ($data['response_style'] ?? self::STYLE_BALANCED)),
                'tools_display' => self::normalizeToolsDisplay((string) ($data['tools_display'] ?? self::TOOLS_COLLAPSED)),
                'personal_rules' => substr(trim((string) ($data['personal_rules'] ?? '')), 0, 4000),
                'enable_memories' => array_key_exists('enable_memories', $data) ? (bool) $data['enable_memories'] : true,
            ];
        } catch (Throwable) {
            return $defaults;
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function saveForUser(int $userId, array $input): array
    {
        $clean = [
            'default_model_profile' => trim((string) ($input['default_model_profile'] ?? 'default')) ?: 'default',
            'response_style' => self::normalizeStyle((string) ($input['response_style'] ?? self::STYLE_BALANCED)),
            'tools_display' => self::normalizeToolsDisplay((string) ($input['tools_display'] ?? self::TOOLS_COLLAPSED)),
            'personal_rules' => substr(trim((string) ($input['personal_rules'] ?? '')), 0, 4000),
            'enable_memories' => array_key_exists('enable_memories', $input) ? (bool) $input['enable_memories'] : true,
        ];

        if ($userId <= 0) {
            return $clean;
        }

        if (! is_dir($this->baseDir)) {
            @mkdir($this->baseDir, 0750, true);
        }

        $json = json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            $path = $this->filePath($userId);
            @file_put_contents($path, $json, LOCK_EX);
            @chmod($path, 0640);
        }

        return $clean;
    }

    public static function normalizeStyle(string $style): string
    {
        return match (strtolower(trim($style))) {
            self::STYLE_CONCISE => self::STYLE_CONCISE,
            self::STYLE_DETAILED => self::STYLE_DETAILED,
            default => self::STYLE_BALANCED,
        };
    }

    public static function normalizeToolsDisplay(string $mode): string
    {
        return match (strtolower(trim($mode))) {
            self::TOOLS_EXPANDED => self::TOOLS_EXPANDED,
            self::TOOLS_HIDDEN => self::TOOLS_HIDDEN,
            default => self::TOOLS_COLLAPSED,
        };
    }

    private function filePath(int $userId): string
    {
        return $this->baseDir.'/user_'.$userId.'.json';
    }
}
