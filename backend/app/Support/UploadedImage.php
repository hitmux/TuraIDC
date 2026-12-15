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
        // 先清理 HTML 标签与脚本块，避免 `</script>` 中的斜杠被 basename() 截断成残留文本
        $name = TextSanitizer::cleanHtml((string) $raw);
        $name = trim(str_replace('\\', '/', $name));
        $name = basename($name);
        $name = str_replace(['..', '/', '\\', '<', '>', '"', "'", '`', ';'], '', $name);
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        if ($name === '' || $name === '.' || str_starts_with($name, '.')) {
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
