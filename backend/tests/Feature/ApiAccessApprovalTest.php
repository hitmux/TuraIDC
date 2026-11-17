<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\OpenApi\ApiAccessService;
use App\Services\OpenApi\ApiKeyService;
use App\Services\ZjmfUpstream\UpstreamApiCredentialService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ApiAccessApprovalTest extends TestCase
{
    use DatabaseTransactions;

    public function test_pending_user_cannot_approve_or_create_credentials_but_can_use_client_api(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);
        $this->postJson('/api/v2/client/api-access', ['reason' => '自动化对接', 'status' => 'approved'])->assertUnprocessable();
        $this->postJson('/api/v2/client/api-access', ['reason' => '自动化对接'])->assertOk()->assertJsonPath('data.status', 'pending');
        $this->postJson('/api/v2/client/upstream-api/enable')->assertForbidden();
        $this->postJson('/api/v2/client/api-keys', ['name' => 'test', 'scopes' => ['products' => 'read']])->assertForbidden();
        $this->getJson('/api/v2/client/upstream-api')->assertOk();
        $this->putJson('/api/v2/admin/users/'.$user->id.'/api-access', ['decision' => 'approved'])->assertForbidden();
        $this->assertSame('pending', $user->fresh()->api_access_status);
        $this->assertNull($user->fresh()->api_password);
    }

    public function test_admin_review_revocation_and_reapproval_do_not_revive_old_credentials(): void
    {
        $user = $this->user();
        $access = app(ApiAccessService::class);
        $access->apply($user, '自动化对接');
        $suffix = bin2hex(random_bytes(5));
        $role = Role::query()->create(['name' => 'api-review-'.$suffix, 'label' => 'API 审核', 'permissions' => [AdminPermissions::USER_MANAGE]]);
        $admin = AdminUser::query()->create(['username' => 'api-review-'.$suffix, 'password' => 'Synthetic@123', 'role_id' => $role->id, 'status' => 1]);
        Sanctum::actingAs($admin);
        $url = '/api/v2/admin/users/'.$user->id.'/api-access';
        $this->putJson($url, ['decision' => 'approved'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->putJson($url, ['decision' => 'approved'])->assertConflict();
        Setting::setValues('open_api', ['enabled' => '1', 'require_phone' => '0', 'require_verified' => '0']);
        [$key, $secret] = app(ApiKeyService::class)->createForUser($user->fresh(), '审批测试', ['products' => 'read']);
        $credentials = app(UpstreamApiCredentialService::class)->enable($user->fresh());
        $this->assertSame($key->id, app(ApiKeyService::class)->resolve($secret)->id);
        $this->putJson($url, ['decision' => 'revoked'])->assertOk();
        $access->apply($user->fresh(), '重新申请');
        $this->putJson($url, ['decision' => 'approved'])->assertOk();
        $this->assertNull($user->fresh()->api_password);
        try {
            app(ApiKeyService::class)->resolve($secret);
            $this->fail('旧密钥复活');
        } catch (BusinessException $exception) {
            $this->assertSame(40100, $exception->getErrorCode());
        }
        $this->assertNotEmpty($credentials['password']);
    }

    private function user(): User
    {
        return User::query()->create(['email' => 'api-grant-'.bin2hex(random_bytes(6)).'@example.test', 'password' => 'Synthetic@123', 'status' => 1]);
    }
}
