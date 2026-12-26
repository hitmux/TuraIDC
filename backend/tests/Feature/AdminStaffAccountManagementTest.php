<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\Role;
use App\Models\UserTwoFactor;
use App\Models\WebAuthnCredential;
use App\Services\Admin\Rbac\AdminStaffService;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminStaffAccountManagementTest extends TestCase
{
    public function test_super_admin_can_update_staff_account_identity_and_reset_password(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $operator = $this->createAdmin([AdminPermissions::ALL]);
        $role = $this->createRole([AdminPermissions::STAFF_LIST]);
        $staff = $this->createStaff($role, ['username' => 'staff-original-'.$suffix, 'email' => 'staff-original-'.$suffix.'@example.com']);

        Sanctum::actingAs($operator);

        $this->putJson('/api/v2/admin/staff/'.$staff->id, [
            'username' => 'staff-renamed-'.$suffix,
            'nickname' => 'Renamed Staff',
            'email' => 'staff-renamed-'.$suffix.'@example.com',
            'role_id' => (int) $role->id,
            'status' => 1,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.username', 'staff-renamed-'.$suffix)
            ->assertJsonPath('data.email', 'staff-renamed-'.$suffix.'@example.com');

        $this->postJson('/api/v2/admin/staff/'.$staff->id.'/password-resets', [
            'password' => 'NewPass@123',
            'password_confirmation' => 'NewPass@123',
        ])
            ->assertOk()
            ->assertJsonPath('code', 0);

        $staff->refresh();
        $this->assertSame('staff-renamed-'.$suffix, $staff->username);
        $this->assertSame('staff-renamed-'.$suffix.'@example.com', $staff->email);
        $this->assertTrue(Hash::check('NewPass@123', (string) $staff->password));
    }

    public function test_staff_login_account_accepts_at_sign(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $operator = $this->createAdmin([AdminPermissions::ALL]);
        $role = $this->createRole([AdminPermissions::STAFF_LIST]);

        Sanctum::actingAs($operator);

        $this->postJson('/api/v2/admin/staff', [
            'username' => 'staff@'.$suffix,
            'nickname' => 'At Sign Staff',
            'email' => null,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'status' => 1,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.username', 'staff@'.$suffix);
    }

    public function test_non_super_admin_cannot_change_staff_username_email_or_reset_password(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $operator = $this->createAdmin([AdminPermissions::STAFF_MANAGE]);
        $role = $this->createRole([AdminPermissions::STAFF_LIST]);
        $staff = $this->createStaff($role, ['username' => 'staff-locked-'.$suffix, 'email' => 'staff-locked-'.$suffix.'@example.com']);

        Sanctum::actingAs($operator);

        $this->putJson('/api/v2/admin/staff/'.$staff->id, [
            'username' => 'staff-hacked',
            'nickname' => 'Allowed Nickname',
            'email' => 'staff-hacked@example.com',
            'role_id' => (int) $role->id,
            'status' => 1,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        $this->postJson('/api/v2/admin/staff/'.$staff->id.'/password-resets', [
            'password' => 'NewPass@123',
            'password_confirmation' => 'NewPass@123',
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 40300);

        $staff->refresh();
        $this->assertSame('staff-locked-'.$suffix, $staff->username);
        $this->assertSame('staff-locked-'.$suffix.'@example.com', $staff->email);
        $this->assertFalse(Hash::check('NewPass@123', (string) $staff->password));
    }

    public function test_super_admin_can_delete_disabled_staff_only(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $operator = $this->createAdmin([AdminPermissions::ALL]);
        $role = $this->createRole([AdminPermissions::STAFF_LIST]);
        $activeStaff = $this->createStaff($role, ['username' => 'staff-active-'.$suffix, 'status' => 1]);
        $disabledStaff = $this->createStaff($role, ['username' => 'staff-disabled-'.$suffix, 'status' => 0]);

        Sanctum::actingAs($operator);

        $this->deleteJson('/api/v2/admin/staff/'.$activeStaff->id)
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        $this->deleteJson('/api/v2/admin/staff/'.$disabledStaff->id)
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertDatabaseHas('admin_users', ['id' => (int) $activeStaff->id]);
        $this->assertDatabaseMissing('admin_users', ['id' => (int) $disabledStaff->id]);
    }

    public function test_staff_status_change_rechecks_that_the_operator_is_still_active(): void
    {
        DB::beginTransaction();
        try {
            $operator = $this->createAdmin([AdminPermissions::ALL]);
            $staff = $this->createStaff($this->createRole([AdminPermissions::STAFF_LIST]), ['status' => 1]);
            AdminUser::query()->whereKey($operator->id)->update(['status' => 0]);

            try {
                app(AdminStaffService::class)->toggleStatus($staff, $operator);
                $this->fail('已停用的操作员不能更改员工状态');
            } catch (BusinessException $exception) {
                $this->assertSame('操作管理员已停用', $exception->getMessage());
            }

            $this->assertSame(1, (int) $staff->fresh()->status);
        } finally {
            DB::rollBack();
        }
    }

    public function test_admin_can_update_own_password_with_current_password(): void
    {
        $admin = $this->createAdmin([AdminPermissions::STAFF_LIST], ['password' => 'OldPass@123']);

        Sanctum::actingAs($admin);

        $this->putJson('/api/v2/admin/auth/password', [
            'current_password' => 'wrong-password',
            'password' => 'NewPass@123',
            'password_confirmation' => 'NewPass@123',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        $this->putJson('/api/v2/admin/auth/password', [
            'current_password' => 'OldPass@123',
            'password' => 'NewPass@123',
            'password_confirmation' => 'NewPass@123',
        ])
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertTrue(Hash::check('NewPass@123', (string) $admin->refresh()->password));
    }

    public function test_disabling_staff_via_update_or_toggle_status_clears_passkeys(): void
    {
        if (! Schema::hasTable('webauthn_credentials')) {
            $this->markTestSkipped('webauthn_credentials 表不存在，请先在测试库执行 migrate');
        }

        $operator = $this->createAdmin([AdminPermissions::ALL]);
        $role = $this->createRole([AdminPermissions::STAFF_LIST]);
        $staffA = $this->createStaff($role, ['status' => 1]);
        $staffB = $this->createStaff($role, ['status' => 1]);

        foreach ([$staffA, $staffB] as $staff) {
            $credId = 'disable-passkey-'.$staff->id.'-'.bin2hex(random_bytes(3));
            WebAuthnCredential::query()->create([
                'user_type' => UserTwoFactor::TYPE_ADMIN,
                'user_id' => (int) $staff->id,
                'credential_id' => $credId,
                'credential_hash' => hash('sha256', $credId),
                'public_key' => "-----BEGIN PUBLIC KEY-----\nZmFrZQ==\n-----END PUBLIC KEY-----\n",
                'sign_count' => 0,
                'label' => 'Disable Check Key',
                'transports' => ['internal'],
            ]);
        }

        $service = app(AdminStaffService::class);

        // 1. update() 状态变为停用（0）同步清除 Passkey
        $service->update($staffA, [
            'nickname' => (string) $staffA->nickname,
            'role_id' => (int) $role->id,
            'status' => 0,
        ], $operator, '127.0.0.1');

        $this->assertSame(0, (int) $staffA->fresh()->status);
        $this->assertFalse(
            WebAuthnCredential::query()->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $staffA->id)->exists()
        );

        // 2. toggleStatus() 停用同步清除 Passkey
        $service->toggleStatus($staffB, $operator, '127.0.0.1');

        $this->assertSame(0, (int) $staffB->fresh()->status);
        $this->assertFalse(
            WebAuthnCredential::query()->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $staffB->id)->exists()
        );
    }

    /**
     * @param  string[]  $permissions
     * @param  array<string, mixed>  $overrides
     */
    private function createAdmin(array $permissions, array $overrides = []): AdminUser
    {
        $role = $this->createRole($permissions);

        return $this->createStaff($role, array_merge([
            'username' => 'staff-test-admin-'.bin2hex(random_bytes(4)),
            'password' => 'Temp@123456',
            'status' => 1,
        ], $overrides));
    }

    /**
     * @param  string[]  $permissions
     */
    private function createRole(array $permissions): Role
    {
        $suffix = bin2hex(random_bytes(4));

        return Role::query()->create([
            'name' => 'staff-account-role-'.$suffix,
            'label' => 'Staff Account Role',
            'permissions' => $permissions,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createStaff(Role $role, array $overrides = []): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));

        return AdminUser::query()->create(array_merge([
            'username' => 'staff-account-'.$suffix,
            'password' => 'Temp@123456',
            'nickname' => 'Staff Account',
            'email' => 'staff-account-'.$suffix.'@example.com',
            'role_id' => (int) $role->id,
            'status' => 1,
        ], $overrides));
    }
}
