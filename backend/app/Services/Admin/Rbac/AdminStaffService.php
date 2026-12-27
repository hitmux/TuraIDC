<?php

declare(strict_types=1);

namespace App\Services\Admin\Rbac;

use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\Role;
use App\Models\UserTwoFactor;
use App\Models\UserTwoFactorRecoveryCode;
use App\Models\WebAuthnCredential;
use App\Services\Auth\LoginRiskControlService;
use App\Services\System\OperationLogService;
use App\Services\User\AdminRoleBridgeService;
use App\Support\AdminPermissions;
use App\Support\DatabaseSchema;
use App\Support\SqlLike;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class AdminStaffService
{
    private const ROLE_OPTIONS_LIMIT = 100;

    public function __construct(
        private readonly AdminRoleBridgeService $adminRoleBridgeService,
        private readonly OperationLogService $operationLogService,
        private readonly BuiltinAdminRoleService $builtinAdminRoleService,
        private readonly ?LoginRiskControlService $loginRiskControlService = null,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function list(array $filters, int $perPage): LengthAwarePaginator
    {
        $keyword = trim((string) ($filters['keyword'] ?? ''));

        return AdminUser::query()
            ->withResolvedPermissionRelations()
            ->when($keyword !== '', function ($query) use ($keyword): void {
                $query->where(function ($inner) use ($keyword): void {
                    $inner
                        ->where('username', 'like', SqlLike::contains($keyword))
                        ->orWhere('nickname', 'like', SqlLike::contains($keyword))
                        ->orWhere('email', 'like', SqlLike::contains($keyword));
                });
            })
            ->when(isset($filters['status']) && $filters['status'] !== '', fn ($query) => $query->where('status', (int) $filters['status']))
            ->when(isset($filters['role_id']) && (int) $filters['role_id'] > 0, fn ($query) => $query->where('role_id', (int) $filters['role_id']))
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * @return Collection<int, Role>
     */
    public function roleOptions(): Collection
    {
        $this->builtinAdminRoleService->sync();

        return Role::query()
            ->orderByDesc('id')
            ->limit(self::ROLE_OPTIONS_LIMIT)
            ->get(['id', 'name', 'label']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, AdminUser $operator, ?string $ipAddress = null): AdminUser
    {
        if ((bool) config('security_access.admin_access.lock_staff_creation', false)) {
            Log::warning('[admin-access] 管理员创建锁定已启用，已拦截新建管理员请求', [
                'operator_id' => (int) $operator->id,
                'operator_username' => (string) $operator->username,
                'ip' => trim((string) ($ipAddress ?? '')),
            ]);

            throw new BusinessException('系统已启用管理员创建锁定，禁止新建管理员账号', 40300, 403);
        }

        $this->ensureAssignableRole((int) $data['role_id'], $operator);

        $staff = DB::transaction(function () use ($data): AdminUser {
            $staff = AdminUser::query()->create([
                'username' => trim((string) $data['username']),
                'password' => (string) $data['password'],
                'nickname' => $this->nullableString($data['nickname'] ?? null),
                'email' => $this->nullableString($data['email'] ?? null),
                'role_id' => (int) $data['role_id'],
                'status' => (int) ($data['status'] ?? 1),
            ]);

            $this->adminRoleBridgeService->syncPrimaryRole($staff);

            return $staff->fresh(['role']) ?? $staff;
        });

        $this->writeLog($operator, 'admin.staff.create', $staff, [
            'username' => (string) $staff->username,
            'role_id' => (int) ($staff->role_id ?? 0),
        ], $ipAddress);

        return $staff;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(AdminUser $staff, array $data, AdminUser $operator, ?string $ipAddress = null): AdminUser
    {
        if (
            ! in_array(AdminPermissions::ALL, $operator->resolvedPermissions(), true)
            && (
                array_key_exists('username', $data)
                || array_key_exists('email', $data)
            )
        ) {
            throw new BusinessException('只有超级管理员可以修改员工账号和邮箱', 40300, 403);
        }

        $this->ensureManageableStaff($staff, $operator, '无权修改权限高于或超出自身范围的员工');

        $targetRoleId = (int) $data['role_id'];
        $operatorIsSuperAdmin = in_array(AdminPermissions::ALL, $operator->resolvedPermissions(), true);
        if (
            ! $operatorIsSuperAdmin
            && (int) $staff->id === (int) $operator->id
            && $targetRoleId !== (int) ($staff->role_id ?? 0)
        ) {
            throw new BusinessException('不能修改当前登录管理员自己的角色', 40300, 403);
        }

        $this->ensureAssignableRole($targetRoleId, $operator);

        $updated = DB::transaction(function () use ($staff, $data, $targetRoleId, $operator): AdminUser {
            $admins = AdminUser::query()->orderBy('id')->lockForUpdate()->get();
            $lockedStaff = $admins->findOrFail($staff->id);
            $lockedOperator = $admins->findOrFail($operator->id);
            throw_if((int) $lockedOperator->status !== 1, new BusinessException('操作管理员已停用', 40300, 403));
            $this->ensureManageableStaff($lockedStaff, $lockedOperator, '无权修改权限高于或超出自身范围的员工');
            $this->ensureAssignableRole($targetRoleId, $lockedOperator);
            if (! in_array(AdminPermissions::ALL, $lockedOperator->resolvedPermissions(), true)) {
                throw_if(array_key_exists('username', $data) || array_key_exists('email', $data),
                    new BusinessException('只有超级管理员可以修改员工账号和邮箱', 40300, 403));
                throw_if((int) $lockedStaff->id === (int) $lockedOperator->id && $targetRoleId !== (int) $lockedStaff->role_id,
                    new BusinessException('不能修改当前登录管理员自己的角色', 40300, 403));
            }
            $originalStatus = (int) $lockedStaff->status;
            $originalRoleId = (int) ($lockedStaff->role_id ?? 0);
            $targetStatus = (int) ($data['status'] ?? $originalStatus);
            throw_if((int) $lockedStaff->id === (int) $lockedOperator->id && $targetStatus !== 1,
                new BusinessException('不能停用当前登录管理员'));

            if ($originalStatus === 1 && $this->isLastSuperAdmin($lockedStaff, $admins)) {
                throw_if($targetStatus !== 1, new BusinessException('不能停用最后一个超级管理员'));
                throw_if($originalRoleId !== $targetRoleId && ! $this->roleHasAllPermission($targetRoleId),
                    new BusinessException('不能移除最后一个超级管理员的超级权限'));
            }

            $updates = [
                'nickname' => $this->nullableString($data['nickname'] ?? null),
                'role_id' => $targetRoleId,
                'status' => $targetStatus,
            ];

            if (array_key_exists('username', $data)) {
                $updates['username'] = trim((string) $data['username']);
            }

            if (array_key_exists('email', $data)) {
                $updates['email'] = $this->nullableString($data['email'] ?? null);
            }

            $lockedStaff->update($updates);

            $this->adminRoleBridgeService->syncPrimaryRole($lockedStaff, $targetRoleId);

            // 账号停用或角色变更时立即吊销既有令牌，避免旧会话保留过时权限或停用态滞留。
            if (($originalStatus !== 0 && $targetStatus === 0) || $targetRoleId !== $originalRoleId) {
                $lockedStaff->tokens()->delete();
            }

            // 账号停用时同步清理 Passkey，防止已停用或后续重新启用前残留旧设备凭据。
            if ($targetStatus === 0 && DatabaseSchema::hasTable('webauthn_credentials')) {
                WebAuthnCredential::query()
                    ->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $lockedStaff->id)
                    ->delete();
            }

            return $lockedStaff->fresh(['role']) ?? $lockedStaff;
        });

        $this->writeLog($operator, 'admin.staff.update', $updated, [
            'username' => (string) $updated->username,
            'role_id' => (int) ($updated->role_id ?? 0),
            'status' => (int) $updated->status,
        ], $ipAddress);

        return $updated;
    }

    public function toggleStatus(AdminUser $staff, AdminUser $operator, ?string $ipAddress = null): AdminUser
    {
        $this->ensureManageableStaff($staff, $operator, '无权变更权限高于或超出自身范围的员工状态');

        $staff = DB::transaction(function () use ($staff, $operator): AdminUser {
            $admins = AdminUser::query()->orderBy('id')->lockForUpdate()->get();
            $lockedStaff = $admins->findOrFail($staff->id);
            $lockedOperator = $admins->findOrFail($operator->id);
            throw_if((int) $lockedOperator->status !== 1, new BusinessException('操作管理员已停用', 40300, 403));
            $this->ensureManageableStaff($lockedStaff, $lockedOperator, '无权变更权限高于或超出自身范围的员工状态');
            $targetStatus = (int) $lockedStaff->status === 1 ? 0 : 1;
            if ($targetStatus !== 1) {
                throw_if((int) $lockedStaff->id === (int) $lockedOperator->id, new BusinessException('不能停用当前登录管理员'));
                throw_if($this->isLastSuperAdmin($lockedStaff, $admins), new BusinessException('不能停用最后一个超级管理员'));
            }
            $lockedStaff->update(['status' => $targetStatus]);
            $lockedStaff->tokens()->delete();

            if ($targetStatus === 0 && DatabaseSchema::hasTable('webauthn_credentials')) {
                WebAuthnCredential::query()
                    ->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $lockedStaff->id)
                    ->delete();
            }

            return $lockedStaff->fresh(['role']) ?? $lockedStaff;
        });

        $this->writeLog($operator, 'admin.staff.status', $staff, [
            'username' => (string) $staff->username,
            'status' => (int) $staff->status,
        ], $ipAddress);

        return $staff;
    }

    public function resetPassword(AdminUser $staff, string $password, AdminUser $operator, ?string $ipAddress = null): void
    {
        $this->ensureSuperAdmin($operator, '只有超级管理员可以重置员工密码');

        $revokedCount = DB::transaction(function () use ($staff, $password): int {
            $lockedStaff = AdminUser::query()->lockForUpdate()->findOrFail((int) $staff->id);
            $lockedStaff->update(['password' => $password]);
            $lockedStaff->tokens()->delete();

            // 重置密码时同步吊销全部 Passkey，防止旧设备继续无密码登录
            if (DatabaseSchema::hasTable('webauthn_credentials')) {
                return (int) WebAuthnCredential::query()
                    ->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $lockedStaff->id)
                    ->delete();
            }

            return 0;
        });

        $this->writeLog($operator, 'admin.staff.password_reset', $staff, [
            'username' => (string) $staff->username,
            'passkeys_revoked' => $revokedCount,
        ], $ipAddress);
    }

    /**
     * 管理员撤销指定员工的全部 Passkey 并吊销其全部会话。
     */
    public function revokeStaffPasskeys(AdminUser $staff, AdminUser $operator, ?string $ipAddress = null): int
    {
        $staffId = (int) $staff->id;
        $operatorId = (int) $operator->id;

        if ($staffId === $operatorId) {
            throw new BusinessException('不能通过员工管理接口撤销自己的 Passkey，请前往个人安全设置操作', 40300, 403);
        }

        $this->ensureManageableStaff(
            $staff,
            $operator,
            '无权撤销权限高于或超出自身范围的管理员的 Passkey'
        );

        $revokedCount = DB::transaction(function () use ($staffId, $operatorId): int {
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

            $this->ensureManageableStaff(
                $lockedStaff,
                $lockedOperator,
                '无权撤销权限高于或超出自身范围的管理员的 Passkey'
            );

            $count = 0;
            if (DatabaseSchema::hasTable('webauthn_credentials')) {
                $count = (int) WebAuthnCredential::query()
                    ->forIdentity(UserTwoFactor::TYPE_ADMIN, $staffId)
                    ->delete();
            }

            $lockedStaff->tokens()->delete();

            return $count;
        });

        $this->writeLog($operator, 'admin.staff.passkeys_revoked', $staff, [
            'staff_id' => $staffId,
            'staff_username' => (string) $staff->username,
            // 显式标注这次处置跳过了 2FA 校验，便于事后审计对账
            'two_factor_skipped' => true,
            'tokens_revoked' => true,
            'passkeys_revoked' => $revokedCount,
        ], $ipAddress);

        return $revokedCount;
    }

    public function updateOwnPassword(AdminUser $staff, string $currentPassword, string $password, ?string $ipAddress = null): void
    {
        $riskControl = $this->loginRiskControlService ?? app(LoginRiskControlService::class);
        $username = trim((string) $staff->username);
        $ip = trim((string) ($ipAddress ?? ''));

        if ($riskControl->isLoginLocked(
            $username,
            $ip,
            false,
            LoginRiskControlService::SCOPE_ADMIN,
            captchaActive: false
        )) {
            throw new BusinessException('尝试次数过多，请稍后再试', 42900, 429);
        }

        $currentTokenId = data_get($staff->currentAccessToken(), 'id');

        try {
            DB::transaction(function () use ($staff, $currentPassword, $password, $currentTokenId): void {
                $lockedStaff = AdminUser::query()->lockForUpdate()->findOrFail((int) $staff->id);

                $storedPassword = (string) ($lockedStaff->password ?? '');
                if (! $this->isBcryptHash($storedPassword) || ! Hash::check($currentPassword, $storedPassword)) {
                    throw new BusinessException('当前密码不正确');
                }

                $lockedStaff->update(['password' => $password]);

                $lockedStaff->tokens()
                    ->when($currentTokenId !== null, fn ($query) => $query->where('id', '!=', $currentTokenId))
                    ->delete();
            });
        } catch (BusinessException $exception) {
            if ($exception->getMessage() === '当前密码不正确') {
                $riskControl->recordFailedAttempt(
                    $username,
                    $ip,
                    LoginRiskControlService::SCOPE_ADMIN
                );
            }

            throw $exception;
        }

        $riskControl->clearSuccessfulLogin(
            $username,
            $ip,
            LoginRiskControlService::SCOPE_ADMIN
        );

        $this->writeLog($staff, 'admin.auth.password_update', $staff, [
            'username' => (string) $staff->username,
        ], $ipAddress);
    }

    public function deleteDisabled(AdminUser $staff, AdminUser $operator, ?string $ipAddress = null): void
    {
        $this->ensureSuperAdmin($operator, '只有超级管理员可以删除员工');

        if ((int) $staff->id === (int) $operator->id) {
            throw new BusinessException('不能删除当前登录管理员');
        }

        [$deleted, $detail] = DB::transaction(function () use ($staff, $operator): array {
            $admins = AdminUser::query()->orderBy('id')->lockForUpdate()->get();
            $lockedStaff = $admins->findOrFail($staff->id);
            $lockedOperator = $admins->findOrFail($operator->id);
            throw_if((int) $lockedOperator->status !== 1, new BusinessException('操作管理员已停用', 40300, 403));
            $this->ensureSuperAdmin($lockedOperator, '只有超级管理员可以删除员工');
            throw_if((int) $lockedStaff->status === 1, new BusinessException('只能删除已停用的员工'));
            throw_if($this->isLastSuperAdmin($lockedStaff, $admins), new BusinessException('不能删除最后一个超级管理员'));

            $detail = [
                'username' => (string) $lockedStaff->username,
                'role_id' => (int) ($lockedStaff->role_id ?? 0),
            ];
            $lockedStaff->tokens()->delete();
            $lockedStaff->roles()->detach();

            $staffId = (int) $lockedStaff->id;
            if (DatabaseSchema::hasTable('user_two_factor_recovery_codes')) {
                UserTwoFactorRecoveryCode::query()
                    ->forIdentity(UserTwoFactor::TYPE_ADMIN, $staffId)
                    ->delete();
            }
            if (DatabaseSchema::hasTable('user_two_factors')) {
                UserTwoFactor::query()
                    ->forIdentity(UserTwoFactor::TYPE_ADMIN, $staffId)
                    ->delete();
            }
            if (DatabaseSchema::hasTable('webauthn_credentials')) {
                WebAuthnCredential::query()
                    ->forIdentity(UserTwoFactor::TYPE_ADMIN, $staffId)
                    ->delete();
            }

            $lockedStaff->delete();

            return [$lockedStaff, $detail];
        });

        $this->writeLog($operator, 'admin.staff.delete', $deleted, $detail, $ipAddress);
    }

    /** @param Collection<int, AdminUser> $admins */
    private function isLastSuperAdmin(AdminUser $staff, Collection $admins): bool
    {
        return in_array(AdminPermissions::ALL, $staff->resolvedPermissions(), true)
            && ! $admins->contains(fn (AdminUser $admin): bool => (int) $admin->id !== (int) $staff->id
                && (int) $admin->status === 1
                && in_array(AdminPermissions::ALL, $admin->resolvedPermissions(), true));
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }

    private function roleHasAllPermission(int $roleId): bool
    {
        if ($roleId <= 0) {
            return false;
        }

        $role = Role::query()->find($roleId);
        if (! $role) {
            return false;
        }

        return in_array(AdminPermissions::ALL, $role->resolvedPermissions(), true);
    }

    /**
     * 非超级管理员只能指派自身已全部持有的权限子集角色，堵住仅持 staff.manage
     * 却可通过创建/指派高权限角色账号完成横向/纵向提权的路径。
     */
    private function ensureAssignableRole(int $roleId, AdminUser $operator): void
    {
        $operatorPermissions = $operator->resolvedPermissions();
        if (in_array(AdminPermissions::ALL, $operatorPermissions, true)) {
            return;
        }

        $targetRole = Role::query()->find($roleId);
        if (! $targetRole instanceof Role) {
            throw new BusinessException('目标角色不存在', 42200, 422);
        }

        $targetPermissions = $targetRole->resolvedPermissions();
        if (in_array(AdminPermissions::ALL, $targetPermissions, true)) {
            throw new BusinessException('只有超级管理员可以指派超级管理员角色', 40300, 403);
        }

        $excessive = array_values(array_diff($targetPermissions, $operatorPermissions));
        if ($excessive !== []) {
            throw new BusinessException('不能指派包含自身未持有权限的角色：'.implode(', ', $excessive), 40300, 403);
        }
    }

    /**
     * 非超级管理员不得管理权限高于或超出自身范围的员工（尤其是超级管理员）。
     */
    public function ensureManageableStaff(AdminUser $staff, AdminUser $operator, string $message): void
    {
        $operatorPermissions = $operator->resolvedPermissions();
        if (in_array(AdminPermissions::ALL, $operatorPermissions, true)) {
            return;
        }

        $targetPermissions = $staff->resolvedPermissions();
        if (in_array(AdminPermissions::ALL, $targetPermissions, true)
            || array_diff($targetPermissions, $operatorPermissions) !== []) {
            throw new BusinessException($message, 40300, 403);
        }
    }

    private function isBcryptHash(string $stored): bool
    {
        return str_starts_with($stored, '$2y$')
            || str_starts_with($stored, '$2a$')
            || str_starts_with($stored, '$2b$');
    }

    private function ensureSuperAdmin(AdminUser $operator, string $message): void
    {
        if (! in_array(AdminPermissions::ALL, $operator->resolvedPermissions(), true)) {
            throw new BusinessException($message, 40300, 403);
        }
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function writeLog(AdminUser $operator, string $action, AdminUser $staff, array $detail, ?string $ipAddress): void
    {
        $this->operationLogService->write(
            userId: (int) $operator->id,
            userType: 'admin',
            action: $action,
            module: 'staff',
            targetId: (int) $staff->id,
            detail: $detail,
            ipAddress: $ipAddress,
        );
    }
}
