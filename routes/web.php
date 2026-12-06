<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LibreNMS\Plugins\Ai\Http\Controllers\AiChatController;
use LibreNMS\Plugins\Ai\Http\Controllers\AiSettingsController;

Route::middleware(['web', 'auth'])->prefix('plugin/ai')->name('ai_plugin.')->group(function (): void {
    // Full-page AI workspace
    Route::get('/', [AiChatController::class, 'index'])
        ->name('index');

    // Chat API endpoint (used by both full-page workspace and top-bar drawer)
    Route::post('/chat', [AiChatController::class, 'chat'])
        ->name('chat');

    // Lightweight status & active alerts feed for the drawer
    Route::get('/context', [AiChatController::class, 'context'])
        ->name('context');

    // Per-user private conversation history endpoints
    Route::get('/conversations', [AiChatController::class, 'conversations'])
        ->name('conversations.index');

    Route::get('/conversations/{conversationId}', [AiChatController::class, 'showConversation'])
        ->where('conversationId', 'c_[a-f0-9]{8,32}')
        ->name('conversations.show');

    Route::delete('/conversations/{conversationId}', [AiChatController::class, 'deleteConversation'])
        ->where('conversationId', 'c_[a-f0-9]{8,32}')
        ->name('conversations.delete');

    // Admin Settings UI
    Route::get('/settings', [AiSettingsController::class, 'show'])
        ->name('settings');

    Route::post('/settings', [AiSettingsController::class, 'save'])
        ->name('settings.save');

    Route::post('/settings/test-mcp', [AiSettingsController::class, 'testMcp'])
        ->name('settings.test_mcp');

    Route::post('/settings/test-llm', [AiSettingsController::class, 'testLlm'])
        ->name('settings.test_llm');

    Route::post('/settings/models', [AiSettingsController::class, 'listModels'])
        ->name('settings.models');
});
