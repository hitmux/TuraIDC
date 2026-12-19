<?php

declare(strict_types=1);

namespace App\Services\Ticket;

use App\Exceptions\BusinessException;
use App\Support\SecureAsset;
use App\Support\UploadedImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class TicketUpstreamAttachmentService
{
    public const DIRECTORY = 'private/tickets/upstream';

    private const ACCOUNT_PREFIX = 'zjmf-';

    private const MAX_BYTES = 5 * 1024 * 1024;

    /** @return array<string, mixed> */
    public function upload(mixed $file, ?int $accountId = null): array
    {
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            return ['status' => 400, 'msg' => '文件上传失败'];
        }

        $size = (int) $file->getSize();
        if ($size > self::MAX_BYTES) {
            return ['status' => 400, 'msg' => '图片大小不能超过 5MB'];
        }

        try {
            $mimeType = UploadedImage::mimeType($file);
            $extension = UploadedImage::extension($file);
        } catch (Throwable) {
            return ['status' => 400, 'msg' => '仅支持 JPG、PNG、WEBP 图片'];
        }

        if (! UploadedImage::hasSafeDimensions($file)) {
            return ['status' => 400, 'msg' => '图片尺寸无效或超过上限'];
        }

        // 根路径的回调附件和 JWT 账号附件共用清理目录，文件名分属两个空间。
        $filename = $accountId === null
            ? 'upstream-'.now()->format('YmdHis').'-'.Str::lower(Str::random(20)).'.'.$extension
            : self::ACCOUNT_PREFIX.$accountId.'-'.bin2hex(random_bytes(20)).'.'.$extension;

        try {
            $directory = storage_path('app/'.self::DIRECTORY);
            File::ensureDirectoryExists($directory);
            $file->move($directory, $filename);
        } catch (Throwable) {
            return ['status' => 400, 'msg' => '文件保存失败'];
        }

        Log::info('上游工单附件上传成功', [
            'filename' => $filename,
            'mime_type' => $mimeType,
            'size' => $size,
        ]);

        $data = ['savename' => $filename, 'mime_type' => $mimeType, 'name' => $filename];

        return ['code' => 0, 'status' => 200, 'msg' => '上传成功', ...$data, 'data' => $data];
    }

    /** @return list<string> */
    public static function accountFilenames(int $accountId, mixed $input): array
    {
        if ($input === null || $input === '') {
            return [];
        }

        $items = is_array($input) ? $input : [$input];
        throw_if(count($items) > 9, new BusinessException('上游附件数量超限', 42200));

        $pattern = '/\A'.self::ACCOUNT_PREFIX.$accountId.'-[a-f0-9]{40}\.(?:jpg|png|webp)\z/';
        $filenames = [];
        foreach ($items as $item) {
            throw_unless(
                is_string($item) && preg_match($pattern, trim($item)) === 1,
                new BusinessException('工单附件引用无效或不属于当前账号', 42200)
            );
            $filenames[] = trim($item);
        }

        return array_values(array_unique($filenames));
    }

    public static function isCallbackFilename(string $filename): bool
    {
        return $filename !== ''
            && strlen($filename) <= 255
            && basename($filename) === $filename
            && ! str_starts_with($filename, self::ACCOUNT_PREFIX)
            && ! Str::contains($filename, ['..', '\\', "\0"]);
    }

    /**
     * @param  resource|null  $lock
     * @return array{name: string, path: string, size: int, mime_type: string, type: string}
     */
    public static function metadata(string $filename, mixed $lock, ?string $name = null): array
    {
        throw_unless(is_resource($lock), new BusinessException('上游附件不存在', 42200));
        $path = self::DIRECTORY.'/'.$filename;

        try {
            $absolutePath = SecureAsset::absolutePath($path);
        } catch (\InvalidArgumentException) {
            throw new BusinessException('上游附件不存在', 42200);
        }

        // 清理可能先取得锁并删除文件。等待者拿到旧 inode 后必须确认路径仍指向这个文件。
        clearstatcache(true, $absolutePath);
        throw_unless(File::isFile($absolutePath), new BusinessException('上游附件不存在', 42200));
        $opened = fstat($lock);
        $current = stat($absolutePath);
        throw_if($opened === false || $current === false || $opened['ino'] !== $current['ino'] || $opened['dev'] !== $current['dev'], new BusinessException('上游附件不存在', 42200));
        $size = (int) File::size($absolutePath);
        throw_if($size > self::MAX_BYTES, new BusinessException('上游附件大小超限', 42200));
        $mimeType = strtolower((string) File::mimeType($absolutePath));
        throw_unless(in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true), new BusinessException('上游附件类型无效', 42200));

        return [
            'name' => UploadedImage::sanitizeDisplayName($name, $filename),
            'path' => $path,
            'size' => $size,
            'mime_type' => $mimeType,
            'type' => 'image',
        ];
    }

    /**
     * 多个应用进程须使用支持 flock 的同一存储。锁随文件句柄关闭，无需额外保留锁文件。
     *
     * @return resource|null
     */
    public static function tryLockFile(string $absolutePath, int $deadline = 0): mixed
    {
        $file = @fopen($absolutePath, 'r+b');
        if ($file === false) {
            clearstatcache(true, $absolutePath);
            throw_if(is_file($absolutePath), new BusinessException('上游附件无法读取', 42200));

            return null;
        }

        try {
            while (! flock($file, LOCK_EX | LOCK_NB, $wouldBlock)) {
                throw_unless($wouldBlock, new BusinessException('上游附件无法加锁', 42200));
                if (hrtime(true) >= $deadline) {
                    fclose($file);

                    return null;
                }
                usleep(50_000);
            }

            return $file;
        } catch (Throwable $exception) {
            fclose($file);

            throw $exception;
        }
    }

    /**
     * 附件检查与回复写入都在锁内完成，与孤儿清理使用相同的锁键和获取顺序。
     *
     * @param  list<string>  $filenames
     * @return array<string, resource|null>
     */
    public static function acquireLocks(array $filenames): array
    {
        sort($filenames, SORT_STRING);
        $locks = [];
        $deadline = hrtime(true) + 10_000_000_000;
        try {
            foreach ($filenames as $filename) {
                $absolutePath = storage_path('app/'.self::DIRECTORY.'/'.$filename);
                $lock = self::tryLockFile($absolutePath, $deadline);
                clearstatcache(true, $absolutePath);
                if ($lock === null && is_file($absolutePath)) {
                    throw new BusinessException('上游附件正在处理，请稍后重试', 42900);
                }

                // 文件缺失留给事务内检查，同一已处理事件仍可返回原回执。
                $locks[$filename] = $lock;
            }
        } catch (Throwable $exception) {
            self::releaseLocks($locks);

            throw $exception;
        }

        return $locks;
    }

    /** @param array<resource|null> $locks */
    public static function releaseLocks(array $locks): void
    {
        foreach ($locks as $lock) {
            if (is_resource($lock)) {
                fclose($lock);
            }
        }
    }
}
