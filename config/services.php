<?php

return [

    'dark' => [
        'rpc_url' => env('BLOCK_NUMBER'),
        'liveness_url' => env('LIVENESS'),
        'admin_api_url' => env('ADMIN_API_BASE_URL'),
        'worker_status_url' => env('WORKER_STATUS_URL'),
        'minter_api_url' => env('MINTER_BASE_URL'),
        'store_api_url' => env('STORE_API_BASE_URL'),
        'ipfs_api_url' => env('IPFS_API_BASE_URL'),
        'cluster_api_url' => env('IPFS_CLUSTER_API_URL'),
        'resolver_api_url' => env('RESOLVER_BASE_URL'),
        'grafana_url' => env('GRAFANA_URL'),
        'prometheus_url' => env('PROMETHEUS_URL'),
        'block_explorer_url' => env('BLOCK_EXPLORER_URL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

];
