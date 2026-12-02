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

    'otp' => [
        // Nombre de chiffres d’un code (de 4 à 10).
        'length' => (int) env('OTP_LENGTH', 6),
        // Validité d’un code, en minutes.
        'lifetime' => (int) env('OTP_LIFETIME', 5),
        // Délai avant de pouvoir redemander un code, en secondes.
        'resend_after' => (int) env('OTP_RESEND_AFTER', 45),
        // Essais autorisés par code.
        'max_attempts' => (int) env('OTP_MAX_ATTEMPTS', 5),
        // Code fixe hors production (tests, recette), jamais en production.
        'test_code' => env('OTP_TEST_CODE'),
    ],

    // Envoi des SMS : « log » (écrits dans le journal) ou « orange » (API Orange SMS Côte d’Ivoire).
    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
        'orange' => [
            'client_id' => env('SMS_CLIENT_ID'),
            'secret' => env('SMS_SECRET'),
            // Numéro expéditeur du contrat Orange, au format international (+225…).
            'sender_phone_number' => env('SENDER_PHONE_NUMBER'),
            // Nom affiché à la place du numéro, s’il est validé par Orange.
            'sender_name' => env('SENDER_NAME'),
            'base_url' => env('ORANGE_SMS_BASE_URL', 'https://api.orange.com'),
            'timeout' => (int) env('ORANGE_SMS_TIMEOUT', 30),
        ],
    ],

    // Site public O’CHANTIER : clé partagée avec son serveur, qui transmet les formulaires (candidatures, contact,
    // newsletter) à l’API. Sans clé configurée, les routes du site sont fermées.
    'landing' => [
        'key' => env('LANDING_API_KEY'),
    ],

    // Parrainage : lien d’invitation partagé par le promoteur (suivi du code parrain).
    'referrals' => [
        'url' => env('REFERRAL_URL', 'https://ochantier.ci/i'),
    ],

    // Notifications push : « log » (journal) ou « fcm » (Firebase Cloud Messaging, identifiants dans config/firebase.php).
    'push' => [
        'driver' => env('PUSH_DRIVER', 'log'),
        // Canal Android créé par les applications : son nom change (…_v3) quand un son change.
        'android_channel' => env('PUSH_ANDROID_CHANNEL', 'ochantier_default_v2'),
        // Son de chaque application (type d’utilisateur => fichier embarqué, sans extension). Sans son connu : son système.
        'sounds' => [
            'commercial' => 'ochantier_commercial',
            'promoter' => 'ochantier_promoteur',
        ],
    ],

    // Encaissement Mobile Money : « simulation » hors production, « jeko » pour encaisser réellement par Jèko.
    'payments' => [
        'driver' => env('PAYMENT_DRIVER', 'simulation'),
        // Offres journalières payées à la semaine, d’avance (semaine 1 à la place de l’acompte X). false : ancien acompte.
        'weekly_prepaid' => (bool) env('PAYMENT_WEEKLY_PREPAID', true),
        // Secret de signature des webhooks du prestataire simulé (tests et recette) ; vide : webhooks simulés refusés.
        'simulation_webhook_secret' => env('PAYMENT_SIMULATION_WEBHOOK_SECRET'),
        // Jèko (API partenaire). Pas de bac à sable : en recette, utiliser un magasin de test et de petits montants.
        // Le webhook à déclarer chez Jèko est POST {APP_URL}/api/v1/webhooks/payments/jeko.
        'jeko' => [
            'api_key' => env('JEKO_API_KEY'),
            'api_key_id' => env('JEKO_API_KEY_ID'),
            'store_id' => env('JEKO_STORE_ID'),
            'webhook_secret' => env('JEKO_WEBHOOK_SECRET'),
            'base_url' => env('JEKO_BASE_URL', 'https://api.jeko.africa'),
            // Page où l’opérateur ramène le payeur (Orange, Wave) ; ce retour n’est jamais une preuve de paiement.
            'return_url' => env('JEKO_RETURN_URL'),
        ],
    ],

];
