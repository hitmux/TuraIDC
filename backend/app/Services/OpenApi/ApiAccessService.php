<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Exceptions\BusinessException;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** 外部系统对接统一审批；不作用于网页登录或站内 client API。 */
final class ApiAccessService
{
    public function status(User $user): array
    {
        return [
            'status' => (string) ($user->api_access_status ?? 'none'),
            'version' => (int) $user->api_access_version,
            'reason' => (string) $user->api_access_reason,
            'requested_at' => $user->api_access_requested_at,
            'reviewed_at' => $user->api_access_reviewed_at,
        ];
    }

    public function assertApproved(User $user): void
    {
        if ((int) $user->status !== 1 || $user->api_access_status !== 'approved') {
            throw new BusinessException('API 接入须申请并经管理员批准', 40300, 403);
        }
    }

    public function apply(User $user, string $reason): array
    {
        return DB::transaction(function () use ($user, $reason): array {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            if (! in_array($locked->api_access_status, ['pending', 'approved'], true)) {
                $locked->forceFill([
                    'api_access_status' => 'pending', 'api_access_reason' => $reason,
                    'api_access_version' => (int) $locked->api_access_version + 1,
                    'api_access_requested_at' => now(), 'api_access_reviewed_by' => null,
                    'api_access_reviewed_at' => null,
                ])->save();
            }

            return $this->status($locked);
        });
    }

    public function review(User $user, string $decision, int $expectedVersion, int $administratorId): array
    {
        return DB::transaction(function () use ($user, $decision, $expectedVersion, $administratorId): array {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            if ((int) $locked->api_access_version !== $expectedVersion) {
                throw new BusinessException('API 申请状态已变化，请刷新后重试', 40900, 409);
            }

            $allowed = $decision === 'revoked' ? $locked->api_access_status === 'approved' : $locked->api_access_status === 'pending';
            if (! $allowed || ! in_array($decision, ['approved', 'rejected', 'revoked'], true) || $administratorId < 1) {
                throw new BusinessException('API 申请状态已变化，请刷新后重试', 40900, 409);
            }
            $locked->forceFill([
                'api_access_status' => $decision, 'api_access_version' => (int) $locked->api_access_version + 1,
                'api_access_reviewed_by' => $administratorId, 'api_access_reviewed_at' => now(),
                // 旧授权不可因重新批准而复活，必须重新生成对接凭据。
                'api_open' => 0, 'api_username' => null, 'api_password' => null,
            ])->save();
            ApiKey::query()->where('user_id', $locked->id)->update(['status' => ApiKey::STATUS_DISABLED]);
            Log::info('API 接入审批状态变更', ['user_id' => $locked->id, 'administrator_id' => $administratorId, 'decision' => $decision]);

            return $this->status($locked);
        });
    }
}
