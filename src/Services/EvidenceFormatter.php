<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

/**
 * Evidence-Backed AI Response & Direct Deep-Link Generator (v2.14.0 — Section 5).
 *
 * Extracts direct clickable references from every tool executed during an investigation:
 *   - LibreNMS device & interface pages
 *   - RRD graphs
 *   - Graylog events
 *   - Nautobot objects
 *   - Oxidized config & differences
 *   - SSH read-only command outputs
 *   - Vendor manual pages
 */
final class EvidenceFormatter
{
    /**
     * Builds deduplicated direct evidence links from executed tool traces & pageContext.
     *
     * @param array<int, array<string, mixed>> $toolsUsed
     * @param array<string, mixed> $pageContext
     * @return array<int, array{category: string, label: string, url: string}>
     */
    public static function buildEvidenceLinks(array $toolsUsed, array $pageContext = []): array
    {
        $links = [];
        $seen = [];
        $add = static function (string $category, string $label, string $url) use (&$links, &$seen): void {
            $key = $category.'|'.$url;
            if (isset($seen[$key]) || $url === '') {
                return;
            }
            $seen[$key] = true;
            $links[] = ['category' => $category, 'label' => $label, 'url' => $url];
        };

        $ctxDevId = ! empty($pageContext['device_id']) ? (int) $pageContext['device_id'] : 0;
        $ctxPortId = ! empty($pageContext['port_id']) ? (int) $pageContext['port_id'] : 0;

        foreach ($toolsUsed as $tu) {
            if (! empty($tu['is_error'])) {
                continue;
            }
            $name = strtolower((string) ($tu['name'] ?? ''));
            $args = is_array($tu['arguments'] ?? null) ? $tu['arguments'] : [];
            $devId = ! empty($args['device_id']) ? (int) $args['device_id'] : $ctxDevId;
            $portId = ! empty($args['port_id']) ? (int) $args['port_id'] : $ctxPortId;

            if ($devId > 0) {
                $add('LibreNMS Device', "Device #{$devId}", "/device/device={$devId}/");
            }
            if ($devId > 0 && $portId > 0 && (str_contains($name, 'port') || $name === 'device_ports')) {
                $add('LibreNMS Interface', "Port #{$portId}", "/device/device={$devId}/tab=port/port={$portId}/");
            }
            if ($name === 'port_graph' && $portId > 0) {
                $gType = preg_replace('/[^a-z0-9_]/i', '', (string) ($args['type'] ?? 'port_bits')) ?: 'port_bits';
                $add('RRD Graph', "Port #{$portId} ({$gType})", "/graphs/type={$gType}/id={$portId}/");
            } elseif ($name === 'device_graph' && $devId > 0) {
                $gType = preg_replace('/[^a-z0-9_]/i', '', (string) ($args['type'] ?? 'device_processor')) ?: 'device_processor';
                $add('RRD Graph', "Device #{$devId} ({$gType})", "/graphs/type={$gType}/id={$devId}/");
            }
            if (str_starts_with($name, 'plugin_graylog')) {
                $url = $devId > 0 ? "/device/device={$devId}/tab=logs/section=graylog/" : '/plugin/Graylog';
                $add('Graylog Events', $devId > 0 ? "Graylog (Device #{$devId})" : 'Graylog Logs', $url);
            }
            if (str_starts_with($name, 'plugin_nautobot')) {
                $url = $devId > 0 ? "/device/device={$devId}/tab=nautobot/" : '/plugin/Nautobot';
                $add('Nautobot', $devId > 0 ? "Nautobot Object (Device #{$devId})" : 'Nautobot SoT', $url);
            }
            if (str_starts_with($name, 'oxidized_') && $devId > 0) {
                $add('Oxidized Config', "Oxidized Config / Diff (Device #{$devId})", "/device/device={$devId}/tab=showconfig/");
            }
            if ($name === 'device_ssh_show' && ! empty($args['command'])) {
                $cmd = substr(trim((string) $args['command']), 0, 60);
                $url = $devId > 0 ? "/device/device={$devId}/" : '#ssh-output';
                $add('SSH Output', "CLI: `{$cmd}`", $url);
            }
            if ($name === 'knowledge_search_manuals' && ! empty($args['query'])) {
                $q = substr(trim((string) $args['query']), 0, 50);
                $add('Vendor Manuals', "Manual Search: \"{$q}\"", '/plugin/ai/settings#manuals');
            }
        }

        return array_slice($links, 0, 12);
    }

    /**
     * Renders a compact Markdown "Direct Evidence Links" footer block.
     *
     * @param array<int, array{category: string, label: string, url: string}> $links
     */
    public static function renderLinksMarkdown(array $links): string
    {
        if ($links === []) {
            return '';
        }

        $items = [];
        foreach ($links as $lnk) {
            $items[] = sprintf('[%s: %s](%s)', $lnk['category'], $lnk['label'], $lnk['url']);
        }

        return "\n\n---\n**Direct Evidence Links:** ".implode(' · ', $items);
    }
}
