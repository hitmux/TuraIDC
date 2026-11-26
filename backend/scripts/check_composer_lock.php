<?php

declare(strict_types=1);

// Composer 在 dist.shasum 非空时才校验下载归档，不能把缺摘要当作成功。
$lockPath = $argv[1] ?? dirname(__DIR__).'/composer.lock';
$lock = json_decode((string) file_get_contents($lockPath), true, 512, JSON_THROW_ON_ERROR);
$packages = array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []);
$errors = [];
foreach ($packages as $package) {
    $dist = $package['dist'] ?? [];
    $url = (string) ($dist['url'] ?? '');
    $reference = (string) ($dist['reference'] ?? '');
    $checksum = (string) ($dist['shasum'] ?? '');
    if (preg_match('/\Ahttps:\/\/api\.github\.com\/repos\/[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+\/zipball\/([a-f0-9]{40})\z/', $url, $match) !== 1
        || ! hash_equals($match[1], $reference)
        || preg_match('/\A[a-f0-9]{40}\z/', $checksum) !== 1
        || isset($package['source'])) {
        $errors[] = (string) ($package['name'] ?? 'unknown');
    }
}
if ($packages === [] || $errors !== []) {
    fwrite(STDERR, 'Composer 归档缺少可信固定来源或摘要：'.implode(', ', $errors).PHP_EOL);
    exit(1);
}
fwrite(STDOUT, 'Composer 归档来源、commit 和摘要检查通过：'.count($packages).' packages'.PHP_EOL);
