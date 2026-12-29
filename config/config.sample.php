<?php
/**
 * نمونه تنظیمات — کپی به config.php
 */
return [
    'gapgpt_api_key' => '',
    'gapgpt_base_url' => 'https://api.gapapi.app/v1',
    'default_model' => 'gapgpt-qwen-3.5',
    'default_system_prompt' => 'شما یک دستیار هوشمند فارسی هستید.',
    'max_relevant_chunks' => 3,
    'default_temperature' => 0.7,
    'default_max_tokens' => 2048,
    'default_top_p' => 0.95,
    'core_api_key' => 'CHANGE_ME_TO_A_STRONG_RANDOM_KEY',
    'require_core_auth' => true,
    'rate_limit_per_minute' => 60,
    'log_enabled' => true,
    'log_path' => __DIR__ . '/../logs/chatbot.log',
    'cors_origins' => ['*'],
    'timeout' => 120,
    'max_history_messages' => 40,
    'history_enabled' => true,
    'history_db_path' => __DIR__ . '/../data/chat_history.sqlite',
];
