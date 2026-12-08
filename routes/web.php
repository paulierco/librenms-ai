<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LibreNMS\Plugins\Ai\Http\Controllers\AiChatController;
use LibreNMS\Plugins\Ai\Http\Controllers\AiSettingsController;
use LibreNMS\Plugins\Ai\Http\Controllers\AiWidgetController;

Route::middleware(['web', 'auth'])->group(function (): void {
    // Native LibreNMS 26.x Device AI Tab route (required by components/device/page-tabs.blade.php)
    Route::get('/device/{device}/ai', [AiChatController::class, 'deviceTab'])
        ->whereNumber('device')
        ->name('device.ai');
});

// Native LibreNMS Dashboard Widget (auto-discovered via ajax/dash prefix)
Route::middleware(['web', 'auth'])->prefix('ajax/dash')->group(function (): void {
    Route::post('ai-assistant', AiWidgetController::class)->name('ai_plugin.widget');
});

Route::middleware(['web', 'auth'])->prefix('plugin/ai')->name('ai_plugin.')->group(function (): void {
    // Full-page AI workspace
    Route::get('/', [AiChatController::class, 'index'])
        ->name('index');

    // Proactive Network Health Dashboard (Section 13)
    Route::get('/health-dashboard', [AiChatController::class, 'proactiveDashboard'])
        ->name('health_dashboard');

    Route::get('/health-dashboard/data', [AiChatController::class, 'proactiveDashboardData'])
        ->name('health_dashboard.data');

    // Chat API endpoints (standard JSON + live SSE progress stream)
    Route::post('/chat', [AiChatController::class, 'chat'])
        ->name('chat');

    Route::post('/chat/stream', [AiChatController::class, 'chatStream'])
        ->name('chat.stream');

    Route::post('/chat/regenerate', [AiChatController::class, 'regenerateExplanation'])
        ->name('chat.regenerate');

    // Lightweight status & active alerts feed for the drawer
    Route::get('/context', [AiChatController::class, 'context'])
        ->name('context');

    // Per-user private conversation history endpoints
    Route::get('/conversations', [AiChatController::class, 'conversations'])
        ->name('conversations.index');

    Route::get('/conversations/{conversationId}', [AiChatController::class, 'showConversation'])
        ->where('conversationId', 'c_[a-f0-9]{8,32}')
        ->name('conversations.show');

    Route::post('/conversations/{conversationId}/pin', [AiChatController::class, 'togglePinConversation'])
        ->where('conversationId', 'c_[a-f0-9]{8,32}')
        ->name('conversations.pin');

    Route::delete('/conversations/{conversationId}', [AiChatController::class, 'deleteConversation'])
        ->where('conversationId', 'c_[a-f0-9]{8,32}')
        ->name('conversations.delete');

    // Per-user private preferences
    Route::get('/preferences', [AiChatController::class, 'getPreferences'])
        ->name('preferences.get');

    Route::post('/preferences', [AiChatController::class, 'savePreferences'])
        ->name('preferences.save');

    // Knowledge & Learning Engine endpoints (rules + saved query patterns)
    Route::get('/knowledge', [AiChatController::class, 'listKnowledge'])
        ->name('knowledge.index');

    Route::post('/knowledge/rule', [AiChatController::class, 'saveKnowledgeRule'])
        ->name('knowledge.rule.save');

    Route::delete('/knowledge/rule/{ruleId}', [AiChatController::class, 'deleteKnowledgeRule'])
        ->where('ruleId', 'r_[a-f0-9]{8,24}')
        ->name('knowledge.rule.delete');

    Route::post('/knowledge/pattern', [AiChatController::class, 'saveKnowledgePattern'])
        ->name('knowledge.pattern.save');

    Route::delete('/knowledge/pattern/{patternId}', [AiChatController::class, 'deleteKnowledgePattern'])
        ->where('patternId', 'p_[a-f0-9]{8,24}')
        ->name('knowledge.pattern.delete');

    // Private per-user file & PDF manual attachments
    Route::get('/attachments', [AiChatController::class, 'listAttachments'])
        ->name('attachments.index');

    Route::post('/attachments', [AiChatController::class, 'uploadAttachment'])
        ->name('attachments.upload');

    Route::delete('/attachments/{attachmentId}', [AiChatController::class, 'deleteAttachment'])
        ->where('attachmentId', 'att_[a-f0-9]{16}')
        ->name('attachments.delete');

    // Human-in-the-Loop write action approval endpoints (admin-only, read_write mode)
    Route::post('/actions/{actionId}/approve', [AiChatController::class, 'approveAction'])
        ->where('actionId', 'act_[a-f0-9]{16}')
        ->name('actions.approve');

    Route::post('/actions/{actionId}/cancel', [AiChatController::class, 'cancelAction'])
        ->where('actionId', 'act_[a-f0-9]{16}')
        ->name('actions.cancel');

    // Push any AI answer / digest to the admin-configured webhook
    Route::post('/digest/send', [AiChatController::class, 'sendToWebhook'])
        ->name('digest.send');

    // Autonomous Investigations Inbox (ai:watch & ai:digest history)
    Route::get('/autonomous-feed', [AiChatController::class, 'autonomousFeed'])
        ->name('autonomous_feed');

    // 1-Click Incident Ticket Creation (Jira / ServiceNow / GLPI / Webhook)
    Route::post('/ticket/create', [AiChatController::class, 'createTicket'])
        ->name('ticket.create');

    // Shareable Team Investigation Snapshots (Datadog Notebooks style)
    Route::post('/share', [AiChatController::class, 'createShare'])
        ->name('share.create');

    Route::get('/shared/{shareId}', [AiChatController::class, 'viewShared'])
        ->where('shareId', 'sh_[a-f0-9]{16}')
        ->name('share.view');

    Route::delete('/shared/{shareId}', [AiChatController::class, 'deleteShared'])
        ->where('shareId', 'sh_[a-f0-9]{16}')
        ->name('share.delete');

    // AI Answer Feedback (Thumbs Up / Down + Analytics)
    Route::post('/feedback', [AiChatController::class, 'submitFeedback'])
        ->name('feedback.submit');

    // Background Investigations Queue (continue after browser closes, cancel, priority)
    Route::get('/investigations', [AiChatController::class, 'listBackgroundInvestigations'])
        ->name('investigations.index');

    Route::post('/investigations/queue', [AiChatController::class, 'queueBackgroundInvestigation'])
        ->name('investigations.queue');

    Route::get('/investigations/{jobId}', [AiChatController::class, 'showBackgroundInvestigation'])
        ->where('jobId', 'inv_[a-f0-9]{16}')
        ->name('investigations.show');

    Route::post('/investigations/{jobId}/cancel', [AiChatController::class, 'cancelBackgroundInvestigation'])
        ->where('jobId', 'inv_[a-f0-9]{16}')
        ->name('investigations.cancel');

    // Append AI RCA summary into LibreNMS native Device Notes (admin/write authorized)
    Route::post('/device/{deviceId}/notes', [AiChatController::class, 'appendDeviceNote'])
        ->whereNumber('deviceId')
        ->name('device.notes.append');

    // Admin Settings UI
    Route::get('/settings', [AiSettingsController::class, 'show'])
        ->name('settings');

    Route::post('/settings', [AiSettingsController::class, 'save'])
        ->name('settings.save');

    Route::post('/settings/test-mcp', [AiSettingsController::class, 'testMcp'])
        ->name('settings.test_mcp');

    Route::post('/settings/test-llm', [AiSettingsController::class, 'testLlm'])
        ->name('settings.test_llm');

    Route::post('/settings/test-web-search', [AiSettingsController::class, 'testWebSearch'])
        ->name('settings.test_web_search');

    Route::post('/settings/models', [AiSettingsController::class, 'listModels'])
        ->name('settings.models');

    Route::post('/settings/reset-usage', [AiSettingsController::class, 'resetUsage'])
        ->name('settings.reset_usage');

    // Global Vendor Manual & Release Notes Library (admin-only)
    Route::post('/settings/manuals/upload', [AiSettingsController::class, 'uploadManual'])
        ->name('settings.manuals.upload');

    Route::post('/settings/manuals/scan', [AiSettingsController::class, 'scanManualsFolder'])
        ->name('settings.manuals.scan');

    Route::post('/settings/manuals/search', [AiSettingsController::class, 'searchManuals'])
        ->name('settings.manuals.search');

    Route::delete('/settings/manuals/{manualId}', [AiSettingsController::class, 'deleteManual'])
        ->where('manualId', 'man_[a-f0-9]{14}')
        ->name('settings.manuals.delete');

    // Proactive NOC Digest webhook test & on-demand run (admin-only)
    Route::post('/settings/digest/test', [AiSettingsController::class, 'testDigest'])
        ->name('settings.digest.test');

    Route::post('/settings/digest/run', [AiSettingsController::class, 'runDigestNow'])
        ->name('settings.digest.run');

    // NOC Skills Library Manager (admin-only)
    Route::post('/settings/skills', [AiSettingsController::class, 'saveSkill'])
        ->name('settings.skills.save');

    Route::post('/settings/skills/restore', [AiSettingsController::class, 'restoreStarterSkills'])
        ->name('settings.skills.restore');

    Route::post('/settings/skills/{skillId}/toggle', [AiSettingsController::class, 'toggleSkill'])
        ->where('skillId', '[a-z0-9_-]{2,64}')
        ->name('settings.skills.toggle');

    Route::delete('/settings/skills/{skillId}', [AiSettingsController::class, 'deleteSkill'])
        ->where('skillId', '[a-z0-9_-]{2,64}')
        ->name('settings.skills.delete');

    // Editable AI Agent Personas Manager (admin-only)
    Route::post('/settings/personas', [AiSettingsController::class, 'savePersona'])
        ->name('settings.personas.save');

    Route::post('/settings/personas/restore', [AiSettingsController::class, 'restoreStarterPersonas'])
        ->name('settings.personas.restore');

    Route::delete('/settings/personas/{personaId}', [AiSettingsController::class, 'deletePersona'])
        ->where('personaId', '[a-z0-9_-]{2,64}')
        ->name('settings.personas.delete');

    // Scheduled Custom AI Automations (admin-only)
    Route::post('/settings/schedules', [AiSettingsController::class, 'saveSchedule'])
        ->name('settings.schedules.save');

    Route::post('/settings/schedules/{jobId}/toggle', [AiSettingsController::class, 'toggleSchedule'])
        ->where('jobId', 'sch_[a-f0-9]{8,24}')
        ->name('settings.schedules.toggle');

    Route::post('/settings/schedules/{jobId}/run', [AiSettingsController::class, 'runScheduleNow'])
        ->where('jobId', 'sch_[a-f0-9]{8,24}')
        ->name('settings.schedules.run');

    Route::delete('/settings/schedules/{jobId}', [AiSettingsController::class, 'deleteSchedule'])
        ->where('jobId', 'sch_[a-f0-9]{8,24}')
        ->name('settings.schedules.delete');

    // AI Configuration Backup & Restore (Export / Import JSON — excludes secrets)
    Route::get('/settings/backup/export', [AiSettingsController::class, 'exportBackup'])
        ->name('settings.backup.export');

    Route::post('/settings/backup/import', [AiSettingsController::class, 'importBackup'])
        ->name('settings.backup.import');
});

// Two-Way ChatOps Webhook (Slack / Telegram / Generic — token-authenticated, strictly read-only)
Route::post('/plugin/ai/chatops/webhook', [AiChatController::class, 'chatOpsWebhook'])
    ->name('ai_plugin.chatops.webhook');
