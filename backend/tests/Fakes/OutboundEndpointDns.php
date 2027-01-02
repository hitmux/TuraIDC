<?php

declare(strict_types=1);

namespace App\Support;

// 仅在独立测试进程中替换系统 DNS 函数，不查询外部网络。
function dns_get_record(string $host, int $type): array|false
{
    if ($type !== (DNS_A | DNS_AAAA)) {
        throw new \LogicException('外部接口解析应同时查询 A 和 AAAA 记录');
    }

    return match ($host) {
        'idc.stay33.cn',
        'api.freescdn.com',
        'aip.baidubce.com',
        'face.ly-y.cn',
        'openapi.alipay.com',
        'zpayz.cn',
        'gcaptcha4.geetest.com',
        'static.geetest.com',
        'challenges.cloudflare.com',
        'v4i.vaptcha.com',
        'cpt-api.25y.cn',
        'dysmsapi.aliyuncs.com',
        'www.first.example' => [['ip' => '8.8.8.8']],
        'dual-stack.invalid' => [['ip' => '8.8.8.8'], ['ipv6' => '2606:4700:4700::1111'], ['ip' => '8.8.8.8']],
        '2panel.3example' => [['ip' => '8.8.8.8']],
        'shared-address.invalid' => [['ip' => '100.64.0.1'], ['ipv6' => '2606:4700:4700::1111']],
        'mapped-address.invalid' => [['ip' => '8.8.8.8'], ['ipv6' => '::ffff:100.64.0.1']],
        'embedded-address.invalid' => [['ip' => '8.8.8.8'], ['ipv6' => '::127.0.0.1']],
        'unresolved.invalid' => false,
        default => throw new \LogicException('外部接口测试收到未登记的合成域名'),
    };
}

function gethostbynamel(string $host): false
{
    if ($host !== 'unresolved.invalid') {
        throw new \LogicException('外部接口测试收到未登记的 IPv4 回退域名');
    }

    return false;
}
