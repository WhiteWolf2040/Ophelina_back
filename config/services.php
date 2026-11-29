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

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'twilio' => [
    'sid'         => env('TWILIO_SID'),
    'token'       => env('TWILIO_TOKEN'),
    'from'        => env('TWILIO_WHATSAPP_FROM'),
    'modo'        => env('WHATSAPP_MODO', 'texto'),
    'content_sid' => env('TWILIO_CONTENT_SID'),
    'url_app'          => env('FRONTEND_URL'),
    'destino_pruebas'  => env('WHATSAPP_DESTINO_PRUEBAS'),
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
    'mail_relay' => [
    'url'    => env('MAIL_RELAY_URL'),
    'secret' => env('MAIL_RELAY_SECRET'),
],

    'metabase' => [
    'secret'       => env('METABASE_SECRET_KEY'),
    'dashboard_id' => env('METABASE_DASHBOARD_ID', 2),
],
      'cron_secret' => env('CRON_SECRET'),
    /*
    |--------------------------------------------------------------------------
    | STRIPE CONFIGURATION
    |--------------------------------------------------------------------------
    */
    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'anticipo_porcentaje' => env('APARTADO_ANTICIPO_PORCENTAJE', 50),
        'success_url' => env('STRIPE_SUCCESS_URL', 'https://ophelina-front.vercel.app/home?session_id={CHECKOUT_SESSION_ID}&payment=success'),
    'cancel_url' => env('STRIPE_CANCEL_URL', 'https://ophelina-front.vercel.app/planes')
    ],

    'impulsapay' => [
    'activo'     => env('IMPULSAPAY_ACTIVO', false),
    'url'        => env('IMPULSAPAY_URL'),
    'key'        => env('IMPULSAPAY_API_KEY'),
    'return_url' => env('IMPULSAPAY_RETURN_URL'),
    'webhook_secret' => env('IMPULSAPAY_WEBHOOK_SECRET'),
],

    'superset' => [
    'url'       => env('SUPERSET_URL'),
    'username'  => env('SUPERSET_USERNAME'),
    'password'  => env('SUPERSET_PASSWORD'),
    'dashboard' => env('SUPERSET_DASHBOARD_UUID'),
],

];