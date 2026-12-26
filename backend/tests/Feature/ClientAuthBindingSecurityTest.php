<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendLoginVerificationCodeJob;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\VerificationCodeService;
use App\Services\System\NotificationService;
use App\Services\System\SmsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClientAuthBindingSecurityTest extends TestCase
{
    use DatabaseTransactions;

    public function test_login_code_response_does_not_disclose_missing_disabled_or_enabled_accounts(): void
    {
        Bus::fake();
        $enabled = $this->createClientUser();
        $disabled = $this->createClientUser(['status' => 0]);
        foreach (['email', 'phone'] as $channel) {
            $missing = $channel === 'email' ? 'missing-'.bin2hex(random_bytes(4)).'@example.test' : '139'.random_int(10000000, 99999999);
            $response = null;
            foreach ([$missing, $enabled->{$channel}, $disabled->{$channel}] as $target) {
                RateLimiter::clear('client-auth-'.$channel.'-code|127.0.0.1');
                $result = $this->postJson('/api/v2/client/auth/'.$channel.'-code', [$channel => $target, 'purpose' => 'login'])
                    ->assertOk()->assertJsonPath('code', 0)->json();
                unset($result['timestamp']);
                $response ??= $result;
                $this->assertSame($response, $result);
            }
        }
        Bus::assertDispatchedAfterResponse(SendLoginVerificationCodeJob::class, 6);
    }

    public function test_login_code_job_sends_and_stores_a_single_use_code_for_enabled_account(): void
    {
        foreach (['sms', 'email'] as $channel) {
            $user = $this->createClientUser();
            $target = (string) ($channel === 'sms' ? $user->phone : $user->email);
            $sentCode = '';
            $sms = $this->createMock(SmsService::class);
            $notifications = $this->createMock(NotificationService::class);
            $sender = $channel === 'sms' ? $sms : $notifications;
            $sender->expects($this->once())->method($channel === 'sms' ? 'sendVerifyCode' : 'sendEmailCode')
                ->willReturnCallback(function (string $account, string $code) use ($target, &$sentCode): void {
                    $this->assertSame($target, $account);
                    $sentCode = $code;
                });
            $codes = app(VerificationCodeService::class);
            (new SendLoginVerificationCodeJob($channel, $target, 'guest'))->handle(app(AuthService::class), $codes, $notifications, $sms);
            $verify = $channel === 'sms' ? 'verifyPhoneCode' : 'verifyEmailCode';
            $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $sentCode);
            $this->assertTrue($codes->{$verify}('guest', $target, $sentCode, 'login'));
            $this->assertFalse($codes->{$verify}('guest', $target, $sentCode, 'login'));
        }
    }

    public function test_login_code_job_does_not_send_for_missing_or_disabled_accounts(): void
    {
        $disabled = $this->createClientUser(['status' => 0]);
        $sms = $this->createMock(SmsService::class);
        $sms->expects($this->never())->method('sendVerifyCode');
        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->never())->method('sendEmailCode');
        foreach ([['sms', $disabled->phone], ['email', $disabled->email], ['email', 'missing-'.bin2hex(random_bytes(4)).'@example.test']] as [$channel, $target]) {
            (new SendLoginVerificationCodeJob($channel, $target, 'guest'))->handle(
                app(AuthService::class), app(VerificationCodeService::class), $notifications, $sms,
            );
        }
    }

    public function test_login_code_job_cannot_restore_code_after_password_reset_during_delivery(): void
    {
        foreach (['sms', 'email'] as $channel) {
            $user = $this->createClientUser();
            $target = (string) ($channel === 'sms' ? $user->phone : $user->email);
            $sentCode = '';
            $sms = $this->createMock(SmsService::class);
            $notifications = $this->createMock(NotificationService::class);
            $sender = $channel === 'sms' ? $sms : $notifications;
            $sender->expects($this->once())->method($channel === 'sms' ? 'sendVerifyCode' : 'sendEmailCode')
                ->willReturnCallback(function (string $account, string $code) use ($user, &$sentCode): void {
                    $sentCode = $code;
                    app(AuthService::class)->resetClientPassword($user, 'Changed@123456');
                });
            $codes = app(VerificationCodeService::class);
            (new SendLoginVerificationCodeJob($channel, $target, 'guest'))->handle(app(AuthService::class), $codes, $notifications, $sms);
            $verify = $channel === 'sms' ? 'verifyPhoneCode' : 'verifyEmailCode';
            $this->assertNotSame('', $sentCode);
            $this->assertFalse($codes->{$verify}('guest', $target, $sentCode, 'login'));
        }
    }

    private function createClientUser(array $attributes = []): User
    {
        $suffix = bin2hex(random_bytes(4));

        return User::query()->create(array_merge([
            'email' => "bind-sec-{$suffix}@example.com",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => '绑定安全测试用户',
            'real_name' => '',
            'id_card' => '',
            'verification_status' => 0,
            'verification_message' => '',
            'verification_certify_id' => null,
            'member_level_id' => null,
            'total_sales_amount' => '0.00',
            'referrer_user_id' => null,
            'verified_at' => null,
            'login_email_alert' => 0,
            'login_notify' => 0,
            'login_location_alert' => 0,
            'phone_change_alert' => 0,
            'email_change_alert' => 0,
        ], $attributes));
    }

    private function actingAsClient(User $user): void
    {
        Sanctum::actingAs($user);
    }

    private function storePhoneCode(int|string $ownerId, string $phone, string $code, string $purpose = 'default'): void
    {
        app(VerificationCodeService::class)->storePhoneCode($ownerId, $phone, $code, purpose: $purpose);
    }

    private function storeEmailCode(int|string $ownerId, string $email, string $code, string $purpose = 'default'): void
    {
        app(VerificationCodeService::class)->storeEmailCode($ownerId, $email, $code, purpose: $purpose);
    }

    public function test_change_phone_requires_old_code_when_phone_bound(): void
    {
        $user = $this->createClientUser();
        $this->actingAsClient($user);

        $newPhone = '15'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        $this->storePhoneCode((int) $user->id, $newPhone, '111111', 'change_phone');

        $this->putJson('/api/v2/client/auth/phone', [
            'phone' => $newPhone,
            'code' => '111111',
        ])->assertStatus(422)->assertJsonPath('code', 42200);
    }

    public function test_change_phone_rejects_wrong_old_code(): void
    {
        $user = $this->createClientUser();
        $this->actingAsClient($user);

        $newPhone = '15'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        $this->storePhoneCode((int) $user->id, (string) $user->phone, '222222', 'verify_bound_phone');
        $this->storePhoneCode((int) $user->id, $newPhone, '111111', 'change_phone');

        $this->putJson('/api/v2/client/auth/phone', [
            'phone' => $newPhone,
            'code' => '111111',
            'old_code' => '999999',
        ])->assertStatus(422)->assertJsonPath('code', 42200)->assertJsonPath('message', '原手机验证码错误或已过期');

        $this->assertSame($user->phone, $user->fresh()->phone);
    }

    public function test_change_phone_succeeds_with_old_and_new_codes(): void
    {
        $user = $this->createClientUser();
        $this->actingAsClient($user);

        $newPhone = '15'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        $this->storePhoneCode((int) $user->id, (string) $user->phone, '222222', 'verify_bound_phone');
        $this->storePhoneCode((int) $user->id, $newPhone, '111111', 'change_phone');

        $this->putJson('/api/v2/client/auth/phone', [
            'phone' => $newPhone,
            'code' => '111111',
            'old_code' => '222222',
        ])->assertOk();

        $this->assertSame($newPhone, $user->fresh()->phone);
    }

    public function test_change_phone_rejects_guest_scope_code(): void
    {
        $user = $this->createClientUser();
        $this->actingAsClient($user);

        $newPhone = '15'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        // 攻击者用未登录的 guest 作用域验证码尝试换绑，必须失败
        $this->storePhoneCode('guest', $newPhone, '111111', 'change_phone');

        $this->putJson('/api/v2/client/auth/phone', [
            'phone' => $newPhone,
            'code' => '111111',
            'old_code' => '222222',
        ])->assertStatus(422)->assertJsonPath('code', 42200);

        $this->assertSame($user->phone, $user->fresh()->phone);
    }

    public function test_bind_phone_without_old_code_succeeds(): void
    {
        $user = $this->createClientUser(['phone' => '']);
        $this->actingAsClient($user);

        $newPhone = '15'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        $this->storePhoneCode((int) $user->id, $newPhone, '111111', 'bind_phone');

        // 有可用密码的账号首次绑定手机号，不传登录密码必须拒绝
        $this->putJson('/api/v2/client/auth/phone', [
            'phone' => $newPhone,
            'code' => '111111',
        ])->assertStatus(422)->assertJsonPath('code', 42200);

        // 错误密码必须拒绝
        $this->putJson('/api/v2/client/auth/phone', [
            'phone' => $newPhone,
            'code' => '111111',
            'password' => 'WrongPass@123',
        ])->assertStatus(422)->assertJsonPath('code', 42200);

        // 正确登录密码 + 新手机验证码首次绑定成功，并写入 24h 冷却期
        $this->putJson('/api/v2/client/auth/phone', [
            'phone' => $newPhone,
            'code' => '111111',
            'password' => 'Temp@123456',
        ])->assertOk();

        $this->assertSame($newPhone, $user->fresh()->phone);
        $this->assertTrue(AuthService::hasContactChangeCooldown((int) $user->id));
    }

    public function test_pure_oauth_user_first_bind_requires_other_channel_old_code_or_password_first(): void
    {
        // 1. 纯 OAuth 无密码但已绑邮箱：首次绑手机必须核验已绑邮箱的 old_code
        $oauthWithEmail = $this->createClientUser(['phone' => '']);
        DB::table('users')
            ->where('id', (int) $oauthWithEmail->id)
            ->update(['password' => '!oauth_unusable:'.bin2hex(random_bytes(16))]);
        $oauthWithEmail->refresh();
        $this->actingAsClient($oauthWithEmail);

        $newPhone = '15'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        $this->storePhoneCode((int) $oauthWithEmail->id, $newPhone, '111111', 'bind_phone');

        // 未传另一通道 old_code 拒绝
        $this->putJson('/api/v2/client/auth/phone', [
            'phone' => $newPhone,
            'code' => '111111',
        ])->assertStatus(422)->assertJsonPath('code', 42200);

        // 提供另一已绑邮箱的 old_code 后首次绑定成功
        $this->storeEmailCode((int) $oauthWithEmail->id, (string) $oauthWithEmail->email, '222222', 'verify_bound_email');
        $this->putJson('/api/v2/client/auth/phone', [
            'phone' => $newPhone,
            'code' => '111111',
            'old_code' => '222222',
        ])->assertOk();

        $this->assertSame($newPhone, $oauthWithEmail->fresh()->phone);

        // 2. 纯 OAuth 无密码且邮箱、手机双通道均空：要求先设登录密码
        $oauthEmpty = $this->createClientUser(['email' => null, 'phone' => '']);
        DB::table('users')
            ->where('id', (int) $oauthEmpty->id)
            ->update(['password' => '!oauth_unusable:'.bin2hex(random_bytes(16))]);
        $oauthEmpty->refresh();
        $this->actingAsClient($oauthEmpty);

        $anotherPhone = '16'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        $this->storePhoneCode((int) $oauthEmpty->id, $anotherPhone, '333333', 'bind_phone');

        $this->putJson('/api/v2/client/auth/phone', [
            'phone' => $anotherPhone,
            'code' => '333333',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '请先设置登录密码后再绑定手机号或邮箱');
    }

    public function test_change_email_succeeds_with_old_and_new_codes(): void
    {
        $user = $this->createClientUser();
        $this->actingAsClient($user);

        $newEmail = 'bind-new-'.bin2hex(random_bytes(4)).'@example.com';
        $this->storeEmailCode((int) $user->id, (string) $user->email, '222222', 'verify_bound_email');
        $this->storeEmailCode((int) $user->id, $newEmail, '111111', 'change_email');

        $this->putJson('/api/v2/client/auth/email', [
            'email' => $newEmail,
            'code' => '111111',
            'old_code' => '222222',
        ])->assertOk();

        $this->assertSame($newEmail, $user->fresh()->email);
    }

    public function test_change_email_rejects_guest_scope_code(): void
    {
        $user = $this->createClientUser();
        $this->actingAsClient($user);

        $newEmail = 'bind-new-'.bin2hex(random_bytes(4)).'@example.com';
        // guest 作用域验证码（未登录下发）不能用于已登录换绑
        $this->storeEmailCode('guest', $newEmail, '111111', 'change_email');

        $this->putJson('/api/v2/client/auth/email', [
            'email' => $newEmail,
            'code' => '111111',
            'old_code' => '222222',
        ])->assertStatus(422)->assertJsonPath('code', 42200);

        $this->assertSame($user->email, $user->fresh()->email);
    }

    public function test_send_verify_bound_phone_code_rejects_unbound_phone(): void
    {
        $user = $this->createClientUser();
        $this->actingAsClient($user);

        $otherPhone = '17'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);

        $this->postJson('/api/v2/client/auth/phone-code', [
            'phone' => $otherPhone,
            'purpose' => 'verify_bound_phone',
        ])->assertStatus(422)->assertJsonPath('code', 42200)->assertJsonPath('message', '目标手机号与当前绑定不一致');
    }

    public function test_send_verify_bound_phone_code_allows_own_phone(): void
    {
        $user = $this->createClientUser();
        $this->actingAsClient($user);

        $this->mock(SmsService::class, function ($mock) {
            $mock->shouldReceive('sendVerifyCode')->once();
        });

        $this->postJson('/api/v2/client/auth/phone-code', [
            'phone' => $user->phone,
            'purpose' => 'verify_bound_phone',
        ])->assertOk();
    }
}
