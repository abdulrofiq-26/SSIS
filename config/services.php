<?php

return [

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
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Python FAISS Service (CBIR)
    |--------------------------------------------------------------------------
    | Upstream service Python yang memuat ResNet50 dan MobileNetV3Small beserta
    | index FAISS terpisah untuk operasi indexing dan image search.
    */
    'resnet' => [
        'url' => env('PY_SERVICE_URL', 'http://127.0.0.1:5005'),
    ],
    'faiss' => [
        'url' => env('PY_SERVICE_URL', 'http://127.0.0.1:5005'),
    ],

];
