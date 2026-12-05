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

    // Library bot (notifications + /books /fines). Local: php artisan telegram:poll
    'telegram' => [
        'token'          => env('TELEGRAM_BOT_TOKEN', ''),
        'username'       => env('TELEGRAM_BOT_USERNAME', ''),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET', ''),
        // Library staff group: add the bot to the group, send /chatid there, paste the number here
        'staff_chat_id'  => env('TELEGRAM_STAFF_CHAT_ID', ''),
        // 05/12: the bot is for staff. Members get reminders in the app bell (and e-mail);
        // set TELEGRAM_FOR_MEMBERS=true to let members link their own Telegram again.
        'members'        => (bool) env('TELEGRAM_FOR_MEMBERS', false),
    ],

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
    'groq' => [
    'key' => env('GROQ_API_KEY'),
    'model' => env('GROQ_MODEL', 'openai/gpt-oss-120b'),
    ],

];
