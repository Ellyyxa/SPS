<?php

return [
    'enabled' => env('STUDY_PLANNER_AI_ENABLED', false),
    'provider' => env('STUDY_PLANNER_AI_PROVIDER', 'openai'),
    'endpoint' => env('STUDY_PLANNER_AI_ENDPOINT'),
    'model' => env('STUDY_PLANNER_AI_MODEL'),
    'api_key' => env('STUDY_PLANNER_AI_API_KEY'),
    'timeout_seconds' => (int) env('STUDY_PLANNER_AI_TIMEOUT_SECONDS', 10),
    'max_output_tokens' => (int) env('STUDY_PLANNER_AI_MAX_OUTPUT_TOKENS', 2048),
];
