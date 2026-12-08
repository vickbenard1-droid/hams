<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Operating Mode (Hybrid Single-Codebase Architecture)
    |--------------------------------------------------------------------------
    | Supported: "standalone", "saas"
    */
    'deployment_mode' => env('APP_DEPLOYMENT_MODE', 'standalone'),

    /*
    |--------------------------------------------------------------------------
    | Control Plane & Data Plane Database Connections
    |--------------------------------------------------------------------------
    */
    'database' => [
        'control_connection' => env('HAMS_CONTROL_DB_CONNECTION', 'mysql'),
        'shared_data_connection' => env('HAMS_SHARED_DATA_DB_CONNECTION', 'mysql'),
        'tenant_connection_prefix' => 'hams_tenant_',
    ],

    /*
    |--------------------------------------------------------------------------
    | Financial Precision & Currency Standards (V3.2)
    |--------------------------------------------------------------------------
    */
    'accounting' => [
        'monetary_scale' => 4,
        'intermediate_scale' => 10,
        'exchange_rate_scale' => 8,
        'default_functional_currency' => env('HAMS_DEFAULT_CURRENCY', 'NGN'),
        'default_country_code' => env('HAMS_DEFAULT_COUNTRY', 'NG'),
        'fx_rounding_tolerance' => '0.0001',
    ],

    /*
    |--------------------------------------------------------------------------
    | Provider-Independent BYOK AI Configuration (Advisory Only)
    |--------------------------------------------------------------------------
    */
    'ai' => [
        'advisory_only' => true,
        'supported_providers' => ['openai', 'gemini'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Modular Monolith Domain Registry
    |--------------------------------------------------------------------------
    */
    'domains' => [
        'Tenancy',
        'Identity',
        'Accounting',
        'Receivables',
        'Payables',
        'Banking',
        'Expenses',
        'Inventory',
        'FixedAssets',
        'Payroll',
        'Tax',
        'Budgeting',
        'Consolidation',
        'Practice',
        'Audit',
        'Assistant',
        'Billing',
    ],
];
