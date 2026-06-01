<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Automation Settings
    |--------------------------------------------------------------------------
    */
    
    'default_delay' => env('AUTOMATION_DEFAULT_DELAY', 30),
    
    'max_execution_nodes' => env('AUTOMATION_MAX_NODES', 50),
    
    'ai_provider' => env('AUTOMATION_AI_PROVIDER', 'none'),
    
    'session_lifetime' => env('AUTOMATION_SESSION_LIFETIME', 86400), // 24 hours
    
    'node_types' => [
        'send_message',
        'condition',
        'response_saver',
        'disable_autoreply',
        'make_request',
        'delay',
        'spreadsheet',
        'email',
        'agent_transfer',
        'ai_transfer',
        'mysql_query',
    ],
];