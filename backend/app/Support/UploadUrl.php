<?php

declare(strict_types=1);

namespace App\Support;

final class UploadUrl
{
    /** 仅允许静态位图 base64 data URI（严禁 data:image/svg+xml、data:text/html 等可执行载体）。 */
    private const SAFE_BITMAP_DATA_URI = '/^data:image\/(?:png|jpeg|jpg|webp|gif);base64,[A-Za-z0-9+\/=\s]+$/i';

    /**
     * 将后端托管的 /uploads 与 /media 路径转换为公开 API 域名。
     * 前端自带资源（例如 /branding）及合法第三方外链保持原样；
     * 拒绝协议相对 URL（//...）、内嵌凭据（user@host）及非安全位图 data: / 危险协议 URI。
     */
    public static function resolve(?string $path): ?string
    {
        $value = trim((string) $path);

        if ($value === '' || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return null;
        }

        // 拒绝协议相对地址（//evil.com）及其反斜杠变体（/\、\/、\\）。
        if (preg_match('/^[\/\\\\]{2}/', $value) === 1) {
            return null;
        }

        $compact = preg_replace('/\s+/u', '', $value) ?? '';
        if (stripos($compact, 'data:') === 0) {
            return preg_match(self::SAFE_BITMAP_DATA_URI, $value) === 1 ? $value : null;
        }

        if (preg_match('/^https?:\/\//i', $value) === 1) {
            $parts = parse_url($value);
            if (! is_array($parts)
                || empty($parts['host'])
                || isset($parts['user'])
                || isset($parts['pass'])) {
                return null;
            }

            $parsedPath = $parts['path'] ?? null;
            if (is_string($parsedPath) && self::isManagedUploadPath($parsedPath)) {
                if (! self::uploadedFileExists($parsedPath)) {
                    return $value;
                }

                return self::buildApiUrl($parsedPath);
            }

            return $value;
        }

        // 拒绝除 http(s) 与安全位图 data: 之外的任何协议（如 javascript: / vbscript: / file:）。
        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $compact) === 1) {
            return null;
        }

        if (! self::isManagedUploadPath($value)) {
            return $value;
        }

        return self::buildApiUrl($value);
    }

    private static function uploadedFileExists(string $relativePath): bool
    {
        $normalized = '/'.ltrim($relativePath, '/');

        return is_file(public_path(ltrim($normalized, '/')));
    }

    private static function isManagedUploadPath(string $path): bool
    {
        $normalized = '/'.ltrim($path, '/');

        return str_starts_with($normalized, '/media/') || str_starts_with($normalized, '/uploads/');
    }

    private static function buildApiUrl(string $relativePath): string
    {
        return PublicUrl::api($relativePath);
    }
}
