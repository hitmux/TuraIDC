<?php

declare(strict_types=1);

/**
 * Laravel / TuraIDC 污点源与污点汇 Stub（供 `psalm -c psalm-taint.xml --taint-analysis` 使用）。
 *
 * 将框架 HTTP 输入方法标记为 `@psalm-taint-source input`，
 * 将原始 SQL 与出站 HTTP 方法标记为对应 `@psalm-taint-sink`，
 * 补齐 Psalm 内置仅追踪 PHP 超全局数组（$_GET/$_POST）而忽略 Laravel Request 对象的盲区。
 */

namespace Illuminate\Http {
    class Request
    {
        /**
         * @psalm-taint-source input
         */
        public function input($key = null, $default = null) {}

        /**
         * @psalm-taint-source input
         */
        public function query($key = null, $default = null) {}

        /**
         * @psalm-taint-source input
         */
        public function post($key = null, $default = null) {}

        /**
         * @psalm-taint-source input
         */
        public function header($key = null, $default = null) {}

        /**
         * @psalm-taint-source input
         */
        public function cookie($key = null, $default = null) {}

        /**
         * @psalm-taint-source input
         */
        public function getContent(bool $asResource = false) {}

        /**
         * @psalm-taint-source input
         */
        public function string($key, $default = null) {}

        /**
         * @psalm-taint-source input
         */
        public function all($keys = null) {}

        /**
         * @psalm-taint-source input
         */
        public function route($param = null, $default = null) {}
    }
}

namespace Illuminate\Support\Facades {
    class DB
    {
        /**
         * @psalm-taint-sink sql $value
         */
        public static function raw($value) {}

        /**
         * @psalm-taint-sink sql $query
         */
        public static function statement(string $query, array $bindings = []) {}

        /**
         * @psalm-taint-sink sql $query
         */
        public static function unprepared(string $query) {}

        /**
         * @psalm-taint-sink sql $query
         */
        public static function select(string $query, array $bindings = [], bool $useReadPdo = true) {}
    }

    class Http
    {
        /**
         * @psalm-taint-sink ssrf $url
         */
        public static function get(string $url, $query = null) {}

        /**
         * @psalm-taint-sink ssrf $url
         */
        public static function post(string $url, $data = []) {}

        /**
         * @psalm-taint-sink ssrf $url
         */
        public static function put(string $url, $data = []) {}

        /**
         * @psalm-taint-sink ssrf $url
         */
        public static function delete(string $url, $data = []) {}

        /**
         * @psalm-taint-sink ssrf $url
         */
        public static function send(string $method, string $url, array $options = []) {}
    }
}

namespace App\Support {
    class OutboundEndpointPolicy
    {
        /**
         * 经由 OutboundEndpointPolicy::validate 校验后的目标 URL 解除 SSRF 污点。
         *
         * @param  list<string>  $allowedHosts
         * @return array{url: string, host: string, port: int, addresses: list<string>, curl_resolve: list<string>}
         *
         * @psalm-taint-escape ssrf
         */
        public static function validate(string $url, bool $httpsOnly = true, array $allowedHosts = []): array {}

        /**
         * 经由 OutboundEndpointPolicy::httpOptions 校验后的出站请求选项解除 SSRF 污点。
         *
         * @param  list<string>  $allowedHosts
         * @return array<string, mixed>
         *
         * @psalm-taint-escape ssrf
         */
        public static function httpOptions(string $url, bool $httpsOnly = true, array $allowedHosts = []): array {}
    }
}
