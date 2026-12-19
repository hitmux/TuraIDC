<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\VerificationCodeService;
use App\Services\Security\EmailPolicyService;
use App\Services\System\NotificationService;
use App\Services\System\SmsService;
use App\Support\AccountIdentifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendLoginVerificationCodeJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 2;

    public int $timeout = 30;

    public function __construct(
        public string $channel,
        public string $account,
        public int|string $ownerId,
        public string $purpose = 'login',
    ) {}

    public function handle(AuthService $auth, VerificationCodeService $codes, NotificationService $notifications, SmsService $sms): void
    {
        // 账号查询和供应商调用都在响应发送后执行，匿名响应不暴露存在性或服务商状态。
        $type = AccountIdentifier::detectType($this->account);
        $user = $type === null ? null : $auth->findClientByAccount($type, $this->account);
        if (! $user || (int) $user->status !== 1) {
            return;
        }
        $emailPolicy = app(EmailPolicyService::class);
        if ($type === 'email' && $emailPolicy->isBanned($this->account)) {
            return;
        }
        if (trim((string) ($user->email ?? '')) !== '' && $emailPolicy->isBanned((string) $user->email)) {
            return;
        }
        $purpose = VerificationCodeService::normalizePurpose($this->purpose);
        if ($purpose === 'default') {
            $purpose = 'login';
        }
        $passwordHash = (string) $user->password;
        $code = (string) random_int(100000, 999999);
        try {
            if ($this->channel === 'sms') {
                $sms->sendVerifyCode($this->account, $code, ['purpose' => $purpose]);
            } else {
                $notifications->sendEmailCode($this->account, $code);
            }
            // 外部发送不持有数据库锁；写码前与改密共用用户锁，防止发送期间
            // 已经吊销的旧凭据在改密提交后重新变成有效验证码。
            DB::transaction(function () use ($user, $passwordHash, $code, $codes, $purpose): void {
                $current = User::query()->lockForUpdate()->find((int) $user->id);
                $contact = $this->channel === 'sms' ? 'phone' : 'email';
                if (! $current || (int) $current->status !== 1
                    || ! hash_equals($passwordHash, (string) $current->password)
                    || (string) $current->{$contact} !== $this->account) {
                    return;
                }
                if ($this->channel === 'sms') {
                    $codes->storePhoneCode($this->ownerId, $this->account, $code, purpose: $purpose);
                } else {
                    $codes->storeEmailCode($this->ownerId, $this->account, $code, purpose: $purpose);
                }
            });
        } catch (Throwable $exception) {
            Log::warning('登录验证码发送或保存失败', [
                'channel' => $this->channel,
                'purpose' => $purpose,
                'exception' => $exception::class,
            ]);
        }
    }
}
