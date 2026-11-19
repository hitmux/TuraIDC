<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\OpenApi\ApiAccessService;
use App\Services\OpenApi\ApiKeyService;
use App\Services\ZjmfUpstream\UpstreamApiCredentialService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

final class ApiAccessApprovalTest extends TestCase
{
    use DatabaseTransactions;

    public function test_pending_user_cannot_approve_or_create_credentials_but_can_use_client_api(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);
        $this->postJson('/api/v2/client/api-access', ['reason' => '自动化对接', 'status' => 'approved'])->assertUnprocessable();
        $this->postJson('/api/v2/client/api-access', ['reason' => '自动化对接'])->assertOk()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.version', 1);
        $this->postJson('/api/v2/client/api-access', ['reason' => '重复申请'])->assertOk()
            ->assertJsonPath('data.version', 1)->assertJsonPath('data.reason', '自动化对接');
        $this->postJson('/api/v2/client/upstream-api/enable')->assertForbidden();
        $this->postJson('/api/v2/client/api-keys', ['name' => 'test', 'scopes' => ['products' => 'read']])->assertForbidden();
        $this->getJson('/api/v2/client/upstream-api')->assertOk();
        $this->putJson('/api/v2/admin/users/'.$user->id.'/api-access', ['decision' => 'approved', 'version' => 1])->assertForbidden();
        $this->assertSame('pending', $user->fresh()->api_access_status);
        $this->assertNull($user->fresh()->api_password);
    }

    public function test_admin_review_revocation_and_reapproval_do_not_revive_old_credentials(): void
    {
        $user = $this->user();
        $access = app(ApiAccessService::class);
        $application = $access->apply($user, '自动化对接');
        $this->signInAdministrator();
        $url = '/api/v2/admin/users/'.$user->id.'/api-access';
        $approval = $this->putJson($url, ['decision' => 'approved', 'version' => $application['version']])->assertOk()
            ->assertJsonPath('data.status', 'approved');
        $this->putJson($url, ['decision' => 'approved', 'version' => $application['version']])->assertConflict();
        Setting::setValues('open_api', ['enabled' => '1', 'require_phone' => '0', 'require_verified' => '0']);
        [$key, $secret] = app(ApiKeyService::class)->createForUser($user->fresh(), '审批测试', ['products' => 'read']);
        $credentials = app(UpstreamApiCredentialService::class)->enable($user->fresh());
        $this->assertSame($key->id, app(ApiKeyService::class)->resolve($secret)->id);
        $this->putJson($url, ['decision' => 'revoked', 'version' => $approval->json('data.version')])->assertOk();
        $newApplication = $access->apply($user->fresh(), '重新申请');
        $this->putJson($url, ['decision' => 'approved', 'version' => $newApplication['version']])->assertOk();
        $this->assertNull($user->fresh()->api_password);
        try {
            app(ApiKeyService::class)->resolve($secret);
            $this->fail('旧密钥复活');
        } catch (BusinessException $exception) {
            $this->assertSame(40100, $exception->getErrorCode());
        }
        $this->assertNotEmpty($credentials['password']);

        [$currentKey, $currentSecret] = app(ApiKeyService::class)->createForUser($user->fresh(), '重新授权测试', ['products' => 'read']);
        $currentCredentials = app(UpstreamApiCredentialService::class)->enable($user->fresh());
        $snapshot = $user->fresh()->getAttributes();
        Log::spy();

        $this->putJson($url, ['decision' => 'revoked', 'version' => $approval->json('data.version')])->assertConflict();

        $this->assertSame($snapshot, $user->fresh()->getAttributes());
        $this->assertSame(ApiKey::STATUS_ENABLED, $currentKey->fresh()->status);
        $this->assertSame($currentKey->id, app(ApiKeyService::class)->resolve($currentSecret)->id);
        $this->assertNotEmpty($currentCredentials['password']);
        Log::shouldNotHaveReceived('info', ['API 接入审批状态变更', Mockery::any()]);
    }

    public function test_review_uses_the_application_version_and_accepts_existing_version_zero(): void
    {
        $user = $this->user();
        $user->forceFill(['api_access_status' => 'pending', 'api_access_reason' => '原申请'])->save();
        $this->signInAdministrator();
        $url = '/api/v2/admin/users/'.$user->id.'/api-access';
        $this->getJson($url)->assertOk()->assertJsonPath('data.version', 0);
        $this->putJson($url, ['decision' => 'rejected', 'version' => 0])->assertOk()->assertJsonPath('data.status', 'rejected');
        $application = app(ApiAccessService::class)->apply($user->fresh(), '新申请');
        $this->assertSame(2, $application['version']);
        $snapshot = $user->fresh()->getAttributes();
        Log::spy();

        $this->putJson($url, ['decision' => 'approved', 'version' => 0])->assertConflict();
        $this->assertSame($snapshot, $user->fresh()->getAttributes());
        Log::shouldNotHaveReceived('info', ['API 接入审批状态变更', Mockery::any()]);

        $this->putJson($url, ['decision' => 'approved'])->assertUnprocessable();
        foreach ([-1, '0', true, null, 1.5, 4294967296, [2]] as $invalidVersion) {
            $this->putJson($url, ['decision' => 'approved', 'version' => $invalidVersion])->assertUnprocessable();
        }
        $this->putJson($url, ['decision' => 'approved', 'version' => $application['version']])->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.reason', '新申请');
    }

    private function signInAdministrator(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $role = Role::query()->create(['name' => 'api-review-'.$suffix, 'label' => 'API 审核', 'permissions' => [AdminPermissions::USER_MANAGE]]);
        $admin = AdminUser::query()->create(['username' => 'api-review-'.$suffix, 'password' => 'Synthetic@123', 'role_id' => $role->id, 'status' => 1]);
        Sanctum::actingAs($admin);
    }

    private function user(): User
    {
        return User::query()->create(['email' => 'api-grant-'.bin2hex(random_bytes(6)).'@example.test', 'password' => 'Synthetic@123', 'status' => 1]);
    }
}
