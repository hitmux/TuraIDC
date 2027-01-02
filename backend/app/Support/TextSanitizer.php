<?php

declare(strict_types=1);

namespace App\Support;

class TextSanitizer
{
    private const MAX_ENTITY_DECODE_PASSES = 3;

    public static function clean(?string $value, bool $preserveNewLines = false): string
    {
        $normalized = self::decodeEntitiesBounded((string) $value);
        $normalized = strip_tags($normalized);

        return self::finalize($normalized, $preserveNewLines);
    }

    public static function cleanHtml(?string $value, bool $preserveNewLines = false): string
    {
        $normalized = self::decodeEntitiesBounded((string) $value);
        $normalized = preg_replace('/<script\b[^>]*>.*?<\/script\s*>|<style\b[^>]*>.*?<\/style\s*>/isu', '', $normalized) ?? $normalized;
        $normalized = preg_replace('/<br\s*\/?>/iu', "\n", $normalized) ?? $normalized;
        $normalized = preg_replace('/<\/(p|div|li|tr|ul|ol|h[1-6])>/iu', "\n", $normalized) ?? $normalized;
        $normalized = strip_tags($normalized);

        return self::finalize($normalized, $preserveNewLines);
    }

    /**
     * 有界循环解码 HTML 实体（最多 3 轮直至收敛），防双重/三重编码绕过 strip_tags。
     * 同时归一化无分号 HTML5 标签实体；若 3 轮后仍未收敛（如 4+ 层嵌套），fail-closed 剥离残留实体标记。
     */
    private static function decodeEntitiesBounded(string $value): string
    {
        $normalized = $value;
        $converged = false;

        for ($pass = 0; $pass < self::MAX_ENTITY_DECODE_PASSES; $pass++) {
            $next = self::decodeEntitiesOnce($normalized);
            if ($next === $normalized) {
                $converged = true;
                break;
            }
            $normalized = $next;
        }

        if (! $converged && self::decodeEntitiesOnce($normalized) !== $normalized) {
            // 超过 3 轮仍存在可解码的嵌套实体：有界循环剥离分号结尾实体、数字实体以及无分号尖括号/嵌套实体，
            // 既防止拼接载荷（如 &l&#99999999t;）剥离后重新拼出实体，又不误删普通 URL 查询串中的 &param=value。
            for ($stripPass = 0; $stripPass < self::MAX_ENTITY_DECODE_PASSES; $stripPass++) {
                $beforeStrip = $normalized;
                $normalized = preg_replace('/&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]+);/i', '', $normalized) ?? $normalized;
                $normalized = preg_replace('/&(?:#[0-9]+|#x[0-9a-f]+|(?:lt|gt|amp)(?![a-z0-9_=-]))/i', '', $normalized) ?? $normalized;
                if ($normalized === $beforeStrip) {
                    break;
                }
            }
        }

        return $normalized;
    }

    private static function decodeEntitiesOnce(string $value): string
    {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // 归一化无分号 HTML5 尖括号实体（如 &#60form&#62、&#x3cimg、&lt/script>），
        // 避免 PHP html_entity_decode 漏解而被浏览器 DOMParser 解析为标签；
        // 同时排除后接 _ / = / - 的常见 URL 查询参数键名（如 &lt_id=4、&lt=2）。
        $decoded = preg_replace('/&(?:#0*60(?![0-9;])|#x0*3c(?![0-9a-f;])|lt(?![a-z0-9_=-]|;))/i', '<', $decoded) ?? $decoded;
        $decoded = preg_replace('/&(?:#0*62(?![0-9;])|#x0*3e(?![0-9a-f;])|gt(?![a-z0-9_=-]|;))/i', '>', $decoded) ?? $decoded;

        return $decoded;
    }

    public static function nullable(?string $value, bool $preserveNewLines = false): ?string
    {
        $cleaned = self::clean($value, $preserveNewLines);

        return $cleaned !== '' ? $cleaned : null;
    }

    public static function nullableHtml(?string $value, bool $preserveNewLines = false): ?string
    {
        $cleaned = self::cleanHtml($value, $preserveNewLines);

        return $cleaned !== '' ? $cleaned : null;
    }

    private static function finalize(string $normalized, bool $preserveNewLines): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $normalized);

        $pattern = $preserveNewLines
            ? '/[^\P{C}\n\t]+/u'
            : '/[^\P{C}\t]+/u';

        $normalized = preg_replace($pattern, '', $normalized) ?? '';
        $normalized = str_replace("\t", ' ', $normalized);

        if ($preserveNewLines) {
            $normalized = preg_replace("/\n{3,}/", "\n\n", $normalized) ?? '';

            $lines = array_map(
                static fn (string $line): string => trim(preg_replace('/ {2,}/', ' ', $line) ?? ''),
                explode("\n", $normalized)
            );

            return trim(implode("\n", $lines));
        }

        $normalized = preg_replace('/\s+/u', ' ', $normalized) ?? '';

        return trim($normalized);
    }
}
