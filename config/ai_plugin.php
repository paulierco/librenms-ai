<?php

declare(strict_types=1);

return [
    // LibreNMS-MCP Streamable HTTP server settings
    'mcp_url' => env('AI_PLUGIN_MCP_URL', ''),
    'mcp_bearer_token' => env('AI_PLUGIN_MCP_BEARER_TOKEN', ''),
    'mcp_verify_ssl' => filter_var(env('AI_PLUGIN_MCP_VERIFY_SSL', true), FILTER_VALIDATE_BOOL),
    'mcp_timeout' => (int) env('AI_PLUGIN_MCP_TIMEOUT', 30),

    // LLM Provider settings: openai_compatible | anthropic | gemini
    'llm_provider' => env('AI_PLUGIN_LLM_PROVIDER', 'openai_compatible'),
    'llm_base_url' => env('AI_PLUGIN_LLM_BASE_URL', 'https://api.openai.com/v1'),
    'llm_api_key' => env('AI_PLUGIN_LLM_API_KEY', ''),
    'llm_model' => env('AI_PLUGIN_LLM_MODEL', 'gpt-4o-mini'),
    'llm_verify_ssl' => filter_var(env('AI_PLUGIN_LLM_VERIFY_SSL', true), FILTER_VALIDATE_BOOL),
    'llm_timeout' => (int) env('AI_PLUGIN_LLM_TIMEOUT', 90),

    // Agent behavior
    'max_tool_steps' => (int) env('AI_PLUGIN_MAX_TOOL_STEPS', 8),
    'max_tool_chars' => (int) env('AI_PLUGIN_MAX_TOOL_CHARS', 14000),
    'tool_filter_mode' => env('AI_PLUGIN_TOOL_FILTER_MODE', 'smart'), // smart | all
    'enable_plugin_bridges' => filter_var(env('AI_PLUGIN_ENABLE_BRIDGES', true), FILTER_VALIDATE_BOOL),
    'device_tab' => filter_var(env('AI_PLUGIN_DEVICE_TAB', true), FILTER_VALIDATE_BOOL),
    'navbar_button' => filter_var(env('AI_PLUGIN_NAVBAR_BUTTON', true), FILTER_VALIDATE_BOOL),
    'system_prompt' => env('AI_PLUGIN_SYSTEM_PROMPT', ''),
    'model_profiles' => [],
    'extra_mcp_servers' => [],
    'custom_runbooks' => [],
];
