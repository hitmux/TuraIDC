<?php

declare(strict_types=1);

namespace App\Listeners;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use RuntimeException;

class VerifyAgentCredentialMigrationKey
{
    public function handle(MigrationStarted $event): void
    {
        if ($event->method !== 'up' || (new ReflectionClass($event->migration))->getFileName()
            !== database_path('migrations/2026_11_17_000001_protect_agent_api_credentials.php')) {
            return;
        }

        // 历史迁移的 MySQL DDL 会隐式提交，先验证迁移实际使用的加密器。
        try {
            $encrypter = app(Encrypter::class);
        } catch (RuntimeException) {
            throw new RuntimeException('代理凭据迁移中止：请配置有效的现有 APP_KEY，核对配置缓存后再重试。');
        }

        if (! Schema::hasColumn('agent_applications', 'api_key_ciphertext')) {
            return;
        }

        // 重试时核对此前已迁移的凭据仍可读取，避免部分记录因使用错误密钥而丢失。
        $credentials = DB::table('agent_applications')
            ->whereNotNull('api_key_ciphertext')
            ->where('api_key_ciphertext', '<>', '')
            ->select('id', 'api_key_ciphertext')
            ->lazyById();

        foreach ($credentials as $credential) {
            try {
                $encrypter->decrypt($credential->api_key_ciphertext, false);
            } catch (DecryptException) {
                throw new RuntimeException('代理凭据迁移中止：现有凭据无法解密，请恢复原 APP_KEY 或核对 APP_PREVIOUS_KEYS 后重试。');
            }
        }
    }
}
