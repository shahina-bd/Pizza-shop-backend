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

    'whatsapp' => [
        'enabled' => env('WHATSAPP_ENABLED', true),
        'provider' => env('WHATSAPP_PROVIDER', 'ultramsg'), // 'ultramsg', 'meta', or 'custom'
        'api_url' => env('WHATSAPP_API_URL', 'https://api.ultramsg.com'),
        'instance_id' => env('WHATSAPP_INSTANCE_ID', ''),
        'token' => env('WHATSAPP_TOKEN', ''),
        'admin_number' => env('WHATSAPP_ADMIN_NUMBER', '4922175958098'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID', ''),
    ],

    'sms' => [
        'enabled' => env('SMS_ENABLED', false),
        'provider' => env('SMS_PROVIDER', 'twilio'), // 'twilio', 'seven', 'vonage', 'bulksmsbd', 'custom'
        'from' => env('SMS_FROM', 'PizzaNapoli'),
        'api_key' => env('SMS_API_KEY', ''),
        'api_secret' => env('SMS_API_SECRET', ''),
        'api_url' => env('SMS_API_URL', ''),
        'twilio_sid' => env('SMS_TWILIO_SID', ''),
        'twilio_token' => env('SMS_TWILIO_TOKEN', ''),
        'twilio_from' => env('SMS_TWILIO_FROM', ''),
        'default_country_code' => env('SMS_DEFAULT_COUNTRY_CODE', '49'),
        'expose_otp_when_unconfigured' => env('OTP_EXPOSE_WHEN_UNCONFIGURED', true),
    ],

    'paypal' => [
        'mode' => env('PAYPAL_MODE', 'sandbox'), // 'sandbox' or 'live'
        'client_id' => env('PAYPAL_CLIENT_ID', ''),
        'client_secret' => env('PAYPAL_CLIENT_SECRET', ''),
        'currency' => env('PAYPAL_CURRENCY', 'EUR'),
    ],

    'frontend_url' => rtrim((string) env('FRONTEND_URL', 'https://pizznapoli.de'), '/'),

];
