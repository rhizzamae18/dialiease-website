<?php
// config/paymongo.php

return [
    // API Keys - Use from .env (no actual keys here)
    'secret_key' => env('PAYMONGO_SECRET_KEY'),
    'public_key' => env('PAYMONGO_PUBLIC_KEY'),
    
    // Webhook Configuration
    'webhook_secret' => env('PAYMONGO_WEBHOOK_SECRET'),
    
    // API Configuration
    'api_version' => env('PAYMONGO_API_VERSION', '2023-10-31'),
    'api_base_url' => env('PAYMONGO_API_BASE_URL', 'https://api.paymongo.com/v1'),
    
    // Environment
    'environment' => env('PAYMONGO_ENVIRONMENT', 'sandbox'),
    
    // Payment Methods
    'payment_methods' => [
        'card',
        'gcash',
        'grab_pay',
    ],
    
    // Default Settings
    'default_currency' => env('PAYMONGO_DEFAULT_CURRENCY', 'PHP'),
    'auto_capture' => env('PAYMONGO_AUTO_CAPTURE', true),
    'statement_descriptor' => env('PAYMONGO_STATEMENT_DESCRIPTOR', 'CAPD Medical Supplies'),
];
