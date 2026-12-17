<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Payment Driver
    |--------------------------------------------------------------------------
    |
    | Supported: "acba", "ameria", "ineco", "araratbank", "conversebank",
    |            "armeconombank", "idram", "telcell", "fastshift"
    |
    */
    'default' => env('ARMENIAN_PAYMENTS_DRIVER', 'acba'),

    /*
    |--------------------------------------------------------------------------
    | Global Environment ("test" or "live")
    |--------------------------------------------------------------------------
    */
    'environment' => env('ARMENIAN_PAYMENTS_ENV', 'test'),

    /*
    |--------------------------------------------------------------------------
    | Outbound HTTP Timeout (seconds)
    |--------------------------------------------------------------------------
    |
    | Note: Strict TLS certificate verification is always enforced and cannot
    | be disabled via configuration.
    |
    */
    'http_timeout' => (int) env('ARMENIAN_PAYMENTS_HTTP_TIMEOUT', 30),

    /*
    |--------------------------------------------------------------------------
    | Optional Callback & Return Routes
    |--------------------------------------------------------------------------
    |
    | Disabled by default so installing the package never exposes unexpected
    | HTTP endpoints. Enable explicitly when you want the built-in
    | CallbackController to receive gateway callbacks and dispatch events.
    |
    */
    'routes' => [
        'enabled' => (bool) env('ARMENIAN_PAYMENTS_ROUTES_ENABLED', false),
        'prefix' => env('ARMENIAN_PAYMENTS_ROUTES_PREFIX', 'armenian-payments'),
        'middleware' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Payment Drivers
    |--------------------------------------------------------------------------
    */
    'drivers' => [

        'acba' => [
            'test' => [
                'gateway_url' => env('ACBA_TEST_GATEWAY_URL', 'https://mpi-test.acba.am:8443/cgi-bin/cgi_link'),
                'merchant_id' => env('ACBA_TEST_MERCHANT_ID', ''),
                'terminal_id' => env('ACBA_TEST_TERMINAL_ID', ''),
                'secret_key' => env('ACBA_TEST_SECRET_KEY', ''),
            ],
            'live' => [
                'gateway_url' => env('ACBA_LIVE_GATEWAY_URL', 'https://mpi.acba.am/cgi-bin/cgi_link'),
                'merchant_id' => env('ACBA_LIVE_MERCHANT_ID', ''),
                'terminal_id' => env('ACBA_LIVE_TERMINAL_ID', ''),
                'secret_key' => env('ACBA_LIVE_SECRET_KEY', ''),
            ],
            'mac_algorithm' => env('ACBA_MAC_ALGORITHM', 'sha1'),
            'secret_key_format' => env('ACBA_SECRET_KEY_FORMAT', 'auto'),
            'transaction_mode' => env('ACBA_TRANSACTION_MODE', 'sale'),
            'merchant_name' => env('ACBA_MERCHANT_NAME', ''),
            'merchant_url' => env('ACBA_MERCHANT_URL', ''),
            'notification_email' => env('ACBA_NOTIFICATION_EMAIL', ''),
            'country_code' => env('ACBA_COUNTRY_CODE', 'AM'),
            'merch_gmt' => env('ACBA_MERCH_GMT', '+4'),
            'send_m_info' => (bool) env('ACBA_SEND_M_INFO', true),
        ],

        'ameria' => [
            'test' => [
                'base_url' => env('AMERIA_TEST_BASE_URL', 'https://servicestest.ameriabank.am/VPOS'),
                'client_id' => env('AMERIA_TEST_CLIENT_ID', ''),
                'username' => env('AMERIA_TEST_USERNAME', ''),
                'password' => env('AMERIA_TEST_PASSWORD', ''),
                'order_id_offset' => (int) env('AMERIA_TEST_ORDER_ID_OFFSET', 0),
            ],
            'live' => [
                'base_url' => env('AMERIA_LIVE_BASE_URL', 'https://services.ameriabank.am/VPOS'),
                'client_id' => env('AMERIA_LIVE_CLIENT_ID', ''),
                'username' => env('AMERIA_LIVE_USERNAME', ''),
                'password' => env('AMERIA_LIVE_PASSWORD', ''),
            ],
            'session_timeout' => (int) env('AMERIA_SESSION_TIMEOUT', 1200),
        ],

        'ineco' => [
            'test' => [
                'base_url' => env('INECO_TEST_BASE_URL', 'https://pg.inecoecom.am/payment/rest'),
                'username' => env('INECO_TEST_USERNAME', ''),
                'password' => env('INECO_TEST_PASSWORD', ''),
            ],
            'live' => [
                'base_url' => env('INECO_LIVE_BASE_URL', 'https://pg.inecoecom.am/payment/rest'),
                'username' => env('INECO_LIVE_USERNAME', ''),
                'password' => env('INECO_LIVE_PASSWORD', ''),
            ],
            'transaction_mode' => env('INECO_TRANSACTION_MODE', 'sale'),
            'request_format' => env('INECO_REQUEST_FORMAT', 'json'),
            'session_timeout' => (int) env('INECO_SESSION_TIMEOUT', 1200),
        ],

        'araratbank' => [
            'test' => [
                'base_url' => env('ARARATBANK_TEST_BASE_URL', 'https://ipaytest.arca.am:8445/payment/rest'),
                'username' => env('ARARATBANK_TEST_USERNAME', ''),
                'password' => env('ARARATBANK_TEST_PASSWORD', ''),
            ],
            'live' => [
                'base_url' => env('ARARATBANK_LIVE_BASE_URL', 'https://ipay.arca.am/payment/rest'),
                'username' => env('ARARATBANK_LIVE_USERNAME', ''),
                'password' => env('ARARATBANK_LIVE_PASSWORD', ''),
                'usd_username' => env('ARARATBANK_LIVE_USD_USERNAME', ''),
                'usd_password' => env('ARARATBANK_LIVE_USD_PASSWORD', ''),
                'eur_username' => env('ARARATBANK_LIVE_EUR_USERNAME', ''),
                'eur_password' => env('ARARATBANK_LIVE_EUR_PASSWORD', ''),
                'rub_username' => env('ARARATBANK_LIVE_RUB_USERNAME', ''),
                'rub_password' => env('ARARATBANK_LIVE_RUB_PASSWORD', ''),
            ],
            'transaction_mode' => env('ARARATBANK_TRANSACTION_MODE', 'sale'),
            'force_3ds2' => (bool) env('ARARATBANK_FORCE_3DS2', true),
            'session_timeout' => (int) env('ARARATBANK_SESSION_TIMEOUT', 1200),
        ],

        'conversebank' => [
            'test' => [
                'base_url' => env('CONVERSEBANK_TEST_BASE_URL', 'https://ipaytest.arca.am:8445/payment/rest'),
                'username' => env('CONVERSEBANK_TEST_USERNAME', ''),
                'password' => env('CONVERSEBANK_TEST_PASSWORD', ''),
            ],
            'live' => [
                'base_url' => env('CONVERSEBANK_LIVE_BASE_URL', 'https://ipay.arca.am/payment/rest'),
                'username' => env('CONVERSEBANK_LIVE_USERNAME', ''),
                'password' => env('CONVERSEBANK_LIVE_PASSWORD', ''),
                'usd_username' => env('CONVERSEBANK_LIVE_USD_USERNAME', ''),
                'usd_password' => env('CONVERSEBANK_LIVE_USD_PASSWORD', ''),
                'eur_username' => env('CONVERSEBANK_LIVE_EUR_USERNAME', ''),
                'eur_password' => env('CONVERSEBANK_LIVE_EUR_PASSWORD', ''),
                'rub_username' => env('CONVERSEBANK_LIVE_RUB_USERNAME', ''),
                'rub_password' => env('CONVERSEBANK_LIVE_RUB_PASSWORD', ''),
            ],
            'transaction_mode' => env('CONVERSEBANK_TRANSACTION_MODE', 'sale'),
            'force_3ds2' => (bool) env('CONVERSEBANK_FORCE_3DS2', true),
            'session_timeout' => (int) env('CONVERSEBANK_SESSION_TIMEOUT', 1200),
        ],

        'armeconombank' => [
            'test' => [
                'base_url' => env('ARMECONOMBANK_TEST_BASE_URL', 'https://ipaytest.arca.am:8445/payment/rest'),
                'username' => env('ARMECONOMBANK_TEST_USERNAME', ''),
                'password' => env('ARMECONOMBANK_TEST_PASSWORD', ''),
            ],
            'live' => [
                'base_url' => env('ARMECONOMBANK_LIVE_BASE_URL', 'https://ipay.arca.am/payment/rest'),
                'username' => env('ARMECONOMBANK_LIVE_USERNAME', ''),
                'password' => env('ARMECONOMBANK_LIVE_PASSWORD', ''),
                'usd_username' => env('ARMECONOMBANK_LIVE_USD_USERNAME', ''),
                'usd_password' => env('ARMECONOMBANK_LIVE_USD_PASSWORD', ''),
                'eur_username' => env('ARMECONOMBANK_LIVE_EUR_USERNAME', ''),
                'eur_password' => env('ARMECONOMBANK_LIVE_EUR_PASSWORD', ''),
                'rub_username' => env('ARMECONOMBANK_LIVE_RUB_USERNAME', ''),
                'rub_password' => env('ARMECONOMBANK_LIVE_RUB_PASSWORD', ''),
            ],
            'transaction_mode' => env('ARMECONOMBANK_TRANSACTION_MODE', 'sale'),
            'force_3ds2' => (bool) env('ARMECONOMBANK_FORCE_3DS2', true),
            'session_timeout' => (int) env('ARMECONOMBANK_SESSION_TIMEOUT', 1200),
        ],

        'idram' => [
            'test' => [
                'gateway_url' => env('IDRAM_TEST_GATEWAY_URL', 'https://banking.idram.am/Payment/GetPayment'),
                'rec_account' => env('IDRAM_TEST_REC_ACCOUNT', ''),
                'secret_key' => env('IDRAM_TEST_SECRET_KEY', ''),
                'email' => env('IDRAM_TEST_EMAIL', ''),
            ],
            'live' => [
                'gateway_url' => env('IDRAM_LIVE_GATEWAY_URL', 'https://banking.idram.am/Payment/GetPayment'),
                'rec_account' => env('IDRAM_LIVE_REC_ACCOUNT', ''),
                'secret_key' => env('IDRAM_LIVE_SECRET_KEY', ''),
                'email' => env('IDRAM_LIVE_EMAIL', ''),
            ],
        ],

        'telcell' => [
            'test' => [
                'gateway_url' => env('TELCELL_TEST_GATEWAY_URL', 'https://telcellmoney.am/invoices'),
                'issuer' => env('TELCELL_TEST_ISSUER', ''),
                'shop_key' => env('TELCELL_TEST_SHOP_KEY', ''),
            ],
            'live' => [
                'gateway_url' => env('TELCELL_LIVE_GATEWAY_URL', 'https://telcellmoney.am/invoices'),
                'issuer' => env('TELCELL_LIVE_ISSUER', ''),
                'shop_key' => env('TELCELL_LIVE_SHOP_KEY', ''),
            ],
            'valid_days' => (int) env('TELCELL_VALID_DAYS', 1),
        ],

        'fastshift' => [
            'test' => [
                'base_url' => env('FASTSHIFT_TEST_BASE_URL', 'https://test-merchants.fastshift.am/api/en'),
                'bearer_token' => env('FASTSHIFT_TEST_BEARER_TOKEN', ''),
            ],
            'live' => [
                'base_url' => env('FASTSHIFT_LIVE_BASE_URL', 'https://merchants.fastshift.am/api/en'),
                'bearer_token' => env('FASTSHIFT_LIVE_BEARER_TOKEN', ''),
            ],
        ],

    ],

];
