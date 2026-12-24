<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\V2\TwoFactor\DisableRequest;
use App\Http\Requests\Client\V2\TwoFactor\EnableRequest;
use App\Http\Requests\Client\V2\TwoFactor\RegenerateRecoveryCodesRequest;
use App\Http\Requests\Client\V2\TwoFactor\VerifyLoginRequest;
use App\Http\Resources\Admin\V2\AdminAuthSessionResource;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Services\Admin\Rbac\AdminStaffService;
use App\Services\Auth\AuthService;
use App\Services\Auth\BrowserSessionService;
use App\Services\Auth\TwoFactor\TwoFactorService;
use App\Services\System\OperationLogService;
use App\Support\OptionalFeature;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 管理端两步验证接口。
 *
 * 与 Client\V2\TwoFactorController 同构（验证逻辑全在 TwoFactorService），
 * 额外提供超管重置通道：管理员手机丢失且恢复码也用完时，由持 staff.manage
 * 权限的人重置（重置超级管理员的 2FA 仅限超级管理员本人/同级），并强制写审计日志。
 *
 * 表单校验复用客户端那套 Request：字段与规则完全一致，
 * 抄两份只会带来「改了一边忘另一边」的漂移。
 */
class TwoFactorController extends Controller
{
    public function __construct(
        private readonly TwoFactorService $twoFactorService,
        private readonly AuthService $authService,
        private readonly OperationLogService $operationLogService,
        private readonly BrowserSessionService $browserSessions,
        private readonly AdminStaffService $adminStaffService,
    ) {}

    public function status(Request $request)
    {
        return $this->success(
            $this->twoFactorService->statusFor(
                UserTwoFactor::TYPE_ADMIN,
                (int) $request->user()->id,
            )
        );
    }

    public function setup(Request $request)
    {
        $adminId = (int) $request->user()->id;

        $result = $this->twoFactorService->setup(
            userType: UserTwoFactor::TYPE_ADMIN,
            userId: $adminId,
            accountName: $this->twoFactorService->accountNameFor(UserTwoFactor::TYPE_ADMIN, $adminId),
            issuer: $this->twoFactorService->issuerName(),
            ip: (string) $request->ip(),
        );

        return $this->success($result, '请用验证器 App 扫描二维码');
    }

    public function enable(EnableRequest $request)
    {
        $data = $request->validated();

        $this->twoFactorService->enable(
            userType: UserTwoFactor::TYPE_ADMIN,
            userId: (int) $request->user()->id,
            setupToken: (string) $data['setup_token'],
            code: (string) $data['code'],
            ip: (string) $request->ip(),
        );

        return $this->success(null, '两步验证已开启');
    }

    public function disable(DisableRequest $request)
    {
        $this->twoFactorService->disable(
            userType: UserTwoFactor::TYPE_ADMIN,
            userId: (int) $request->user()->id,
            password: (string) $request->validated()['password'],
            code: $request->code(),
            recoveryCode: $request->recoveryCode(),
            ip: (string) $request->ip(),
        );

        // 关闭会吊销该管理员全部 token（含调用本接口的会话），同步清理浏览器 HttpOnly Cookie
        return $this->browserSessions->clearCookieOnResponse(
            $request,
            $this->success(null, '两步验证已关闭，请重新登录'),
            'admin',
        );
    }

    public function regenerate(RegenerateRecoveryCodesRequest $request)
    {
        $codes = $this->twoFactorService->regenerateRecoveryCodes(
            userType: UserTwoFactor::TYPE_ADMIN,
            userId: (int) $request->user()->id,
            password: (string) $request->validated()['password'],
            code: $request->code(),
            recoveryCode: $request->recoveryCode(),
            ip: (string) $request->ip(),
        );

        return $this->success(['recovery_codes' => $codes], '恢复码已重新生成');
    }

    public function verifyLogin(VerifyLoginRequest $request)
    {
        $result = $this->authService->verifyTwoFactorLogin(
            userType: UserTwoFactor::TYPE_ADMIN,
            challengeToken: (string) $request->validated()['challenge_token'],
            code: $request->code(),
            recoveryCode: $request->recoveryCode(),
            ip: (string) $request->ip(),
            userAgent: $request->userAgent(),
        );

        // 与 /login 成功时同构：管理端前端只认 token + admin（+ features），浏览器请求自动转为 HttpOnly Cookie
        $response = $this->success([
            ...AdminAuthSessionResource::make($result)->resolve(),
            'features' => OptionalFeature::map(),
        ], '登录成功');

        return $this->browserSessions->attachLoginResponse($request, $response, 'admin');
    }

    /**
     * 重置指定管理员的两步验证（权限 staff.manage）。
     *
     * 权限层级边界与员工管理一致：
     * - 不允许通过此接口重置自己的两步验证（防止绕过个人安全设置的 step-up）；
     * - 超级管理员可重置任意其他管理员；
     * - 非超级管理员仅可重置权限为自身子集的员工，绝不可重置超管或权限超出自身的管理员。
     *
     * 重置后在同一行锁事务内吊销目标管理员的全部 token，并强制写入审计日志。
     */
    public function resetStaff(Request $request, AdminUser $staff)
    {
        /** @var AdminUser $operator */
        $operator = $request->user();
        $staffId = (int) $staff->id;
        $operatorId = (int) $operator->id;

        if ($staffId === $operatorId) {
            throw new BusinessException('不能通过员工管理接口重置自己的两步验证，请前往个人安全设置操作', 40300, 403);
        }

        $this->adminStaffService->ensureManageableStaff(
            $staff,
            $operator,
            '无权重置权限高于或超出自身范围的管理员的两步验证'
        );

        DB::transaction(function () use ($staffId, $operatorId): void {
            $admins = AdminUser::query()
                ->whereIn('id', [$staffId, $operatorId])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $lockedStaff = $admins->find($staffId);
            $lockedOperator = $admins->find($operatorId);

            if (! $lockedStaff instanceof AdminUser) {
                throw new BusinessException('目标管理员不存在', 40400, 404);
            }

            if (! $lockedOperator instanceof AdminUser || (int) $lockedOperator->status !== 1) {
                throw new BusinessException('操作管理员已停用', 40300, 403);
            }

            $this->adminStaffService->ensureManageableStaff(
                $lockedStaff,
                $lockedOperator,
                '无权重置权限高于或超出自身范围的管理员的两步验证'
            );

            $this->twoFactorService->resetFor(UserTwoFactor::TYPE_ADMIN, $staffId);
            $lockedStaff->tokens()->delete();
        });

        $this->operationLogService->write(
            userId: $operatorId,
            userType: 'admin',
            action: 'admin.staff.two_factor.reset',
            module: 'auth',
            targetId: $staffId,
            detail: [
                'staff_id' => $staffId,
                'staff_username' => (string) $staff->username,
                // 与代登录一致：显式标注这次处置跳过了 2FA 校验，便于事后审计对账
                'two_factor_skipped' => true,
                'tokens_revoked' => true,
            ],
            ipAddress: (string) $request->ip(),
        );

        return $this->success(null, '已重置该管理员的两步验证，其登录状态已全部失效');
    }

    /**
     * 重置指定客户的两步验证（权限 user.manage）。
     *
     * 客户丢失验证器与恢复码且无法自助恢复时的兜底通道：
     * 在同一行锁事务内清空 2FA 绑定与恢复码、吊销客户全部会话，并强制写入审计日志。
     */
    public function resetUser(Request $request, User $user)
    {
        /** @var AdminUser $operator */
        $operator = $request->user();
        $userId = (int) $user->id;
        $operatorId = (int) $operator->id;

        DB::transaction(function () use ($userId): void {
            $lockedUser = User::query()->lockForUpdate()->find($userId);

            if (! $lockedUser instanceof User) {
                throw new BusinessException('目标客户不存在', 40400, 404);
            }

            $this->twoFactorService->resetFor(UserTwoFactor::TYPE_CLIENT, $userId);
            $lockedUser->tokens()->delete();
        });

        $this->operationLogService->write(
            userId: $operatorId,
            userType: 'admin',
            action: 'admin.user.two_factor.reset',
            module: 'auth',
            targetId: $userId,
            detail: [
                'client_user_id' => $userId,
                'two_factor_skipped' => true,
                'tokens_revoked' => true,
            ],
            ipAddress: (string) $request->ip(),
        );

        return $this->success(null, '已重置该客户的两步验证，其登录状态已全部失效');
    }
}
