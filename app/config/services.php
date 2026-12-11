<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Leitura de notas e áudios (fase 3). Preços em US$ por milhão de tokens.
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'modelo' => env('ANTHROPIC_MODELO', 'claude-opus-5-5'),
        'esforco' => env('ANTHROPIC_ESFORCO', 'medium'),
        // Cotação fixa para mostrar o custo em reais (ajuste quando quiser).
        'usd_brl' => (float) env('USD_BRL', 5.50),
        'precos' => [
            'claude-opus-5-5' => ['entrada' => 4.0, 'saida' => 20.0],
            'claude-sonnet-5-5' => ['entrada' => 2.0, 'saida' => 10.0],
            'claude-opus-4-8' => ['entrada' => 5.0, 'saida' => 25.0],
            'claude-sonnet-5' => ['entrada' => 2.0, 'saida' => 10.0],
        ],
    ],

    // Transcrição local de áudio (fase 3.5): ambiente Python em ../whisper/.venv.
    'whisper' => [
        'python' => env('WHISPER_PYTHON', base_path('../whisper/.venv/bin/python')),
        'script' => base_path('../whisper/transcrever.py'),
        'modelo' => env('WHISPER_MODELO', 'small'),
        'modelos' => base_path('../whisper/modelos'),
        'max_segundos' => 300,
    ],

];
