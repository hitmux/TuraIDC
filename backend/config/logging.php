<?php

use App\Support\ProtectLogSecrets;
use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Processor\PsrLogMessageProcessor;

$production = env('APP_ENV') === 'production';
$defaultLevel = $production ? 'info' : 'debug';

$configuration = [
    'fingerprint_key' => env('LOG_FINGERPRINT_KEY', ''),
    'fingerprint_key_id' => env('LOG_FINGERPRINT_KEY_ID', ''),
    'default' => env('LOG_CHANNEL', $production ? 'daily' : 'stack'),

    'deprecations' => [
        'channel' => env('LOG_DEPRECATIONS_CHANNEL', 'null'),
        'trace' => env('LOG_DEPRECATIONS_TRACE', false),
    ],

    'channels' => [
        'stack' => [
            'driver' => 'stack',
            'channels' => explode(',', (string) env('LOG_STACK', $production ? 'daily' : 'single')),
            'ignore_exceptions' => false,
        ],

        'single' => [
            'driver' => 'single',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', $defaultLevel),
            'locking' => true,
            'replace_placeholders' => true,
        ],

        'daily' => [
            'driver' => 'daily',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', $defaultLevel),
            'days' => (int) env('LOG_DAILY_DAYS', 14),
            'locking' => true,
            'replace_placeholders' => true,
        ],

        'stderr' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', $defaultLevel),
            'handler' => StreamHandler::class,
            'handler_with' => [
                'stream' => 'php://stderr',
            ],
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'syslog' => [
            'driver' => 'syslog',
            'level' => env('LOG_LEVEL', $defaultLevel),
            'facility' => env('LOG_SYSLOG_FACILITY', LOG_USER),
            'replace_placeholders' => true,
        ],

        'errorlog' => [
            'driver' => 'errorlog',
            'level' => env('LOG_LEVEL', $defaultLevel),
            'replace_placeholders' => true,
        ],

        'null' => [
            'driver' => 'monolog',
            'handler' => NullHandler::class,
        ],

        'emergency' => [
            'path' => storage_path('logs/laravel.log'),
        ],
    ],
];

foreach ($configuration['channels'] as &$channel) {
    if (in_array($channel['driver'] ?? '', ['single', 'daily', 'monolog', 'syslog', 'errorlog', 'slack'], true)) {
        $channel['tap'][] = ProtectLogSecrets::class;
    }
}
unset($channel);

return $configuration;
