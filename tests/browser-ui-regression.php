<?php

declare(strict_types=1);

/**
 * Browser UI & Blade Front-End Regression Suite (v2.21.0).
 * Verifies shared JS consolidation, CSRF safety, Investigation Modes, Cancel button,
 * Evidence JSON export, and Regenerate hooks across all AI Blade templates.
 */

$viewsDir = __DIR__.'/../resources/views';

$sharedPartial = file_get_contents($viewsDir.'/partials/ai-shared-js.blade.php');
assert(is_string($sharedPartial) && str_contains($sharedPartial, 'window.LnmsAiShared'));
assert(str_contains($sharedPartial, 'exportRawEvidence') && str_contains($sharedPartial, 'regenerateExplanation') && str_contains($sharedPartial, 'formatExecutionMeta'));

$fullChat = file_get_contents($viewsDir.'/chat/index.blade.php');
assert(is_string($fullChat));
assert(str_contains($fullChat, "@include('ai_plugin::partials.ai-shared-js')"));
assert(str_contains($fullChat, 'data-mode="quick"') && str_contains($fullChat, 'data-mode="investigate"') && str_contains($fullChat, 'data-mode="deep"'));
assert(str_contains($fullChat, 'ai-chat-cancel') && str_contains($fullChat, 'AbortController'));
assert(str_contains($fullChat, 'Evidence JSON') && str_contains($fullChat, 'Regenerate') && str_contains($fullChat, 'ai-compare-btn'));

$drawer = file_get_contents($viewsDir.'/hooks/menu-ai.blade.php');
assert(is_string($drawer));
assert(str_contains($drawer, "@include('ai_plugin::partials.ai-shared-js')"));
assert(str_contains($drawer, 'getDrawerCsrf()'));
// Regression guard for v2.6.2 bug: ensure no bare `'X-CSRF-TOKEN': csrf` remains in drawer
assert(! str_contains($drawer, "'X-CSRF-TOKEN': csrf,") && ! str_contains($drawer, "'X-CSRF-TOKEN': csrf }"));

assert(! str_contains($fullChat, "'@include(")); // Never embed Blade @include inside a JS string
assert(substr_count($fullChat, "ai-shared-js") === 1);
echo "PASS Browser UI & front-end regression tests (shared JS, 3 modes, cancel, evidence JSON, regenerate, drawer CSRF)\n";
