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

    'appwrite' => [
        'project_id' => env('APPWRITE_PROJECT_ID'),
        'endpoint' => env('APPWRITE_API_ENDPOINT'),
        'api_key' => env('APPWRITE_API_KEY'),
        'bucket_id' => env('APPWRITE_BUCKET_ID'),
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

    'sri' => [
        'queue' => env('SRI_QUEUE', 'default'),
        'environment' => env('SRI_ENVIRONMENT', 'test'),
        'wsdl_recepcion' => env('SRI_WSDL_RECEPCION'),
        'wsdl_autorizacion' => env('SRI_WSDL_AUTORIZACION'),
        'emission_type' => env('SRI_EMISSION_TYPE', '1'),
        'obligado_contabilidad' => env('SRI_OBLIGADO_CONTABILIDAD', 'NO'),
        'default_payment_code' => env('SRI_DEFAULT_PAYMENT_CODE', '01'),
        'authorization_retry_seconds' => (int) env('SRI_AUTHORIZATION_RETRY_SECONDS', 15),
        'retry_seconds' => (int) env('SRI_RETRY_SECONDS', 15),
        'soap_connection_timeout' => (int) env('SRI_SOAP_CONNECTION_TIMEOUT', 15),
    ],

    'web_push' => [
        'subject' => env('WEB_PUSH_SUBJECT'),
        'public_key' => env('WEB_PUSH_PUBLIC_KEY'),
        'private_key' => env('WEB_PUSH_PRIVATE_KEY'),
    ],

    'xml_signer' => [
        'url' => env('XML_SIGNER_URL', 'http://localhost:8081'),
        'timeout' => (int) env('XML_SIGNER_TIMEOUT', 20),
        'connect_timeout' => (int) env('XML_SIGNER_CONNECT_TIMEOUT', 5),
        'retries' => (int) env('XML_SIGNER_RETRIES', 2),
        'retry_sleep_ms' => (int) env('XML_SIGNER_RETRY_SLEEP_MS', 300),
        'token' => env('XML_SIGNER_TOKEN'),
        'keystore_path' => env('XML_SIGNER_KEYSTORE_PATH'),
        'keystore_password' => env('XML_SIGNER_KEYSTORE_PASSWORD'),
        'key_password' => env('XML_SIGNER_KEY_PASSWORD'),
        'keystore_alias' => env('XML_SIGNER_KEYSTORE_ALIAS'),
        'keystore_type' => env('XML_SIGNER_KEYSTORE_TYPE', 'pkcs12'),
        'full_chain' => filter_var(env('XML_SIGNER_FULL_CHAIN', true), FILTER_VALIDATE_BOOL),
        'request_crypto_enabled' => filter_var(env('XML_SIGNER_REQUEST_CRYPTO_ENABLED', true), FILTER_VALIDATE_BOOL),
        'request_crypto_secret_base64' => env('XML_SIGNER_REQUEST_CRYPTO_SECRET_BASE64'),
        'openssl_conf' => env('OPENSSL_CONF', base_path('config/openssl.cnf')),
        'openssl_modules' => env('OPENSSL_MODULES'),
        'openssl_legacy_provider' => filter_var(env('XML_SIGNER_OPENSSL_LEGACY_PROVIDER', true), FILTER_VALIDATE_BOOL),
    ],

];
