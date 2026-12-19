<?php

declare(strict_types=1);

$proxies = trim((string) env('TRUSTED_PROXIES', '127.0.0.1,::1'));

return [
    'proxies' => in_array($proxies, ['*', '**'], true)
        ? $proxies
        : array_values(array_filter(array_map(trim(...), explode(',', $proxies)), static fn (string $ip): bool => $ip !== '')),
];
