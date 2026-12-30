<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

class UploadedImage
{
    private const MIME_EXTENSION_MAP = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public static function hasSafeDimensions(UploadedFile $file): bool
    {
        $info = @getimagesize($file->getPathname());
        if ($info === false) {
            return false;
        }

        [$width, $height] = $info;

        return $width > 0 && $height > 0 && $width <= 8192 && $height <= 8192
            && $width * $height <= 24000000;
    }

    public static function extension(UploadedFile $file): string
    {
        $mimeType = self::mimeType($file);

        if (! isset(self::MIME_EXTENSION_MAP[$mimeType])) {
            throw new InvalidArgumentException('Unsupported image type.');
        }

        return self::MIME_EXTENSION_MAP[$mimeType];
    }

    public static function mimeType(UploadedFile $file): string
    {
        return strtolower(trim((string) $file->getMimeType()));
    }

    public static function originalName(UploadedFile $file, string $fallback): string
    {
        return self::sanitizeDisplayName($file->getClientOriginalName(), $fallback);
    }

    /**
     * 清洗上传文件的展示名称，防止原始文件名携带 HTML 标签、引号或路径穿越序列。
     */
    public static function sanitizeDisplayName(?string $raw, string $fallback): string
    {
        // 先清理 HTML 标签与脚本块，避免 `</script>` 中的斜杠被路径截断成残留文本
        $name = TextSanitizer::cleanHtml((string) $raw);
        $name = trim(str_replace('\\', '/', $name));
        // 使用 locale 无关的截断方式替代 basename()，避免 C locale 下多字节 UTF-8 文件名被误截
        $name = rtrim($name, '/');
        $lastSlash = strrpos($name, '/');
        if ($lastSlash !== false) {
            $name = substr($name, $lastSlash + 1);
        }
        // 先剥离危险字符、Unicode 双向/格式控制符与控制字符，再将连续点号折叠为单个点号，避免重组出 `..` 或扩展名视觉欺骗
        $name = preg_replace('/[\p{Cf}\p{Cc}]+/u', '', $name) ?? '';
        $name = str_replace(['/', '\\', '<', '>', '"', "'", '`', ';'], '', $name);
        $name = preg_replace('/\.{2,}/', '.', $name) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        if ($name === '' || $name === '.' || str_starts_with($name, '.')) {
            return $fallback;
        }

        // 拦截 Windows 保留设备名（含带扩展名形式，如 CON.png / NUL）
        $stem = explode('.', $name, 2)[0];
        if (preg_match('/\A(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])\z/i', $stem) === 1) {
            return $fallback;
        }

        return mb_substr($name, 0, 180, 'UTF-8');
    }

    public static function group(string $group): string
    {
        $normalized = strtolower(trim(str_replace('\\', '/', $group)));

        if ($normalized === '') {
            return 'content';
        }

        if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,49}\z/', $normalized)) {
            throw new InvalidArgumentException('Invalid upload group.');
        }

        return $normalized;
    }
}
