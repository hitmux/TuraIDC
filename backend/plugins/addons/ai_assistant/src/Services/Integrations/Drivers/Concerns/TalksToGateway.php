<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Addons\AiAssistant\Services\Integrations\Drivers\Concerns;

use App\Exceptions\BusinessException;
use App\Support\OutboundEndpointPolicy;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * AI 网关 HTTP 能力：一次性与流式两种调用。
 *
 * 统一经 OutboundEndpointPolicy 校验公网地址、禁用跳转与环境代理并固定连接解析 IP，
 * 防止管理员或配置被篡改后借网关地址发起 SSRF / DNS Rebinding。
 */
trait TalksToGateway
{
    /**
     * 一次性 JSON 请求。
     *
     * @param  array<int, string>  $headers
     * @param  array<string, mixed>  $payload
     * @return array{status: int, body: string}
     */
    protected function sendJson(string $url, array $headers, array $payload, int $connectTimeout, int $timeout): array
    {
        $options = OutboundEndpointPolicy::httpOptions($url);
        $encoded = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        try {
            $response = Http::withHeaders($this->parseHeaderLines($headers))
                ->withOptions($options)
                ->connectTimeout(max(1, $connectTimeout))
                ->timeout(max(1, $timeout))
                ->withBody($encoded, 'application/json')
                ->post($url);
        } catch (ConnectionException) {
            throw new BusinessException('AI 网关连接失败，请检查网关地址与网络', 50000, 500);
        }

        $status = $response->status();
        $body = $response->body();

        if ($status >= 400 || $status === 0) {
            throw new BusinessException($this->describeHttpFailure($status, $body), 50000, 500);
        }

        return ['status' => $status, 'body' => $body];
    }

    /**
     * 流式请求：每解析出一条 SSE 事件回调一次。
     *
     * @param  array<int, string>  $headers
     * @param  array<string, mixed>  $payload
     */
    protected function streamSse(string $url, array $headers, array $payload, int $timeout, callable $onEvent): void
    {
        $options = OutboundEndpointPolicy::httpOptions($url);
        $curlOptions = is_array($options['curl'] ?? null) ? $options['curl'] : [];
        $encoded = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $effectiveTimeout = max(1, $timeout);

        $ch = curl_init($url);
        if ($ch === false) {
            throw new BusinessException('AI 网关连接失败，请检查网关地址与网络', 50000, 500);
        }

        $deadline = time() + $effectiveTimeout;
        $eventName = 'message';
        $dataLines = [];
        $lineBuffer = '';
        $errorBody = '';
        $callbackException = null;

        $processLine = static function (string $line) use (&$eventName, &$dataLines, $onEvent): void {
            $line = rtrim($line, "\r\n");

            if ($line === '') {
                if ($dataLines !== []) {
                    $onEvent($eventName, implode("\n", $dataLines));
                }
                $eventName = 'message';
                $dataLines = [];

                return;
            }
            if (str_starts_with($line, ':')) {
                return;
            }

            $colon = strpos($line, ':');
            $field = $colon === false ? $line : substr($line, 0, $colon);
            $raw = $colon === false ? '' : substr($line, $colon + 1);
            $value = str_starts_with($raw, ' ') ? substr($raw, 1) : $raw;

            if ($field === 'event') {
                $eventName = $value;
            } elseif ($field === 'data') {
                $dataLines[] = $value;
            }
        };

        $opts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $encoded,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => (string) ($options['proxy'] ?? ''),
            CURLOPT_NOPROXY => '*',
            CURLOPT_CONNECTTIMEOUT => min(15, $effectiveTimeout),
            CURLOPT_TIMEOUT => $effectiveTimeout,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (
                &$lineBuffer,
                &$errorBody,
                &$callbackException,
                $deadline,
                $processLine,
            ): int {
                if (time() > $deadline) {
                    $callbackException = new BusinessException('AI 网关响应超时，请稍后重试', 50000, 500);

                    return 0;
                }

                $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
                if ($status >= 400) {
                    if (strlen($errorBody) < 8192) {
                        $errorBody .= substr($chunk, 0, 8192 - strlen($errorBody));
                    }

                    return strlen($chunk);
                }

                $lineBuffer .= $chunk;
                while (($pos = strpos($lineBuffer, "\n")) !== false) {
                    $line = substr($lineBuffer, 0, $pos);
                    $lineBuffer = substr($lineBuffer, $pos + 1);

                    try {
                        $processLine($line);
                    } catch (\Throwable $exception) {
                        $callbackException = $exception;

                        return 0;
                    }
                }

                return strlen($chunk);
            },
        ];

        if (isset($curlOptions[CURLOPT_RESOLVE]) && is_array($curlOptions[CURLOPT_RESOLVE]) && $curlOptions[CURLOPT_RESOLVE] !== []) {
            $opts[CURLOPT_RESOLVE] = $curlOptions[CURLOPT_RESOLVE];
        }

        curl_setopt_array($ch, $opts);

        try {
            $ok = curl_exec($ch);
            $errno = curl_errno($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        } finally {
            curl_close($ch);
        }

        if ($callbackException !== null) {
            throw $callbackException;
        }

        if ($ok === false) {
            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                throw new BusinessException('AI 网关响应超时，请稍后重试', 50000, 500);
            }

            throw new BusinessException('AI 网关连接失败，请检查网关地址与网络', 50000, 500);
        }

        if ($status >= 400 || $status === 0) {
            throw new BusinessException($this->describeHttpFailure($status, $errorBody), 50000, 500);
        }

        if ($lineBuffer !== '') {
            $processLine($lineBuffer);
        }
        if ($dataLines !== []) {
            $onEvent($eventName, implode("\n", $dataLines));
        }
    }

    /**
     * 将 "Header-Name: value" 列表转换为关联数组供 Http facade 使用。
     *
     * @param  array<int, string>  $headers
     * @return array<string, string>
     */
    private function parseHeaderLines(array $headers): array
    {
        $parsed = [];
        foreach ($headers as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $name = trim(substr($line, 0, $colon));
            $value = trim(substr($line, $colon + 1));
            if ($name !== '') {
                $parsed[$name] = $value;
            }
        }

        return $parsed;
    }

    /** 上游错误转中文，绝不把供应商原文抛给用户 */
    protected function describeHttpFailure(int $status, string $body): string
    {
        $detail = '';
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $detail = (string) (
                $decoded['error']['message']
                ?? $decoded['message']
                ?? $decoded['error']
                ?? ''
            );
        }
        $detail = trim(preg_replace('/\s+/', ' ', $detail) ?? '');
        if (mb_strlen($detail) > 160) {
            $detail = mb_substr($detail, 0, 160).'…';
        }

        if ($status === 401 || $status === 403) {
            return 'AI 网关鉴权失败，请检查 API 密钥与权限';
        }
        if ($status === 404) {
            return 'AI 网关接口不存在，请检查网关地址与协议类型';
        }
        if ($status === 429) {
            return 'AI 网关限流，请稍后重试';
        }
        if ($status >= 500) {
            return 'AI 网关暂时不可用，请稍后重试';
        }

        return $detail !== '' ? 'AI 网关返回错误：'.$detail : 'AI 网关返回异常（HTTP '.$status.'）';
    }

    /**
     * 拼接端点：允许 base_url 自带 /v1（OpenAI 风格）或 /compatible-mode/v1（通义兼容模式）。
     */
    protected function endpoint(string $baseUrl, string $path): string
    {
        $base = rtrim(trim($baseUrl), '/');
        if (str_ends_with($base, '/v1')) {
            $base = substr($base, 0, -3);
        }

        return $base.$path;
    }

    /**
     * @return array<int, string>
     */
    protected function jsonHeaders(?string $apiKey, array $extra = []): array
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($apiKey !== null && $apiKey !== '') {
            $headers[] = 'Authorization: Bearer '.$apiKey;
        }

        return array_merge($headers, $extra);
    }
}
