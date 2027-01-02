<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Exceptions\BusinessException;
use App\Models\User;
use App\Models\UserSocialBinding;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 第三方登录的账号侧逻辑：state 签发/校验、绑定、解绑、按绑定信息找账号。
 *
 * 协议细节全在插件（RainbowClient）里，本类不碰 HTTP。
 * 这样换聚合服务商只需换插件，账号语义不变。
 */
class SocialLoginService
{
    public const PROVIDER_RAINBOW = 'rainbow';

    /** state 存活时间：够用户走完第三方授权，又不至于长期可重放。 */
    private const STATE_TTL_SECONDS = 600;

    /** 与 OAuth PKCE / WebAuthn / 2FA 一致落到 redis_volatile，避免业务缓存清理误伤在途授权 */
    private const STATE_STORE = 'redis_volatile';

    private const STATE_CACHE_PREFIX = 'social_login_state:';

    private const REGISTER_INTENT_CACHE_PREFIX = 'social_register_intent:';

    /**
     * 签发一次性 state 并缓存绑定上下文。
     *
     * state 的作用有两个：防 CSRF（回调必须带回本站发出的原值，且可绑定浏览器随机 nonce 哈希），
     * 以及把「发起时的意图」带到回调（登录 or 绑定、以及绑定场景下的 user_id）。
     *
     * @param  array{intent: string, user_id?: int|null, browser_nonce?: string|null}  $context
     */
    public function issueState(string $provider, string $channel, array $context): string
    {
        $state = Str::random(48);
        $browserNonce = trim((string) ($context['browser_nonce'] ?? ''));

        Cache::store(self::STATE_STORE)->put(
            self::STATE_CACHE_PREFIX.$state,
            [
                'provider' => $provider,
                'channel' => $channel,
                'intent' => (string) $context['intent'],
                'user_id' => isset($context['user_id']) ? (int) $context['user_id'] : null,
                'browser_nonce_hash' => $browserNonce !== '' ? hash('sha256', $browserNonce) : '',
            ],
            self::STATE_TTL_SECONDS
        );

        return $state;
    }

    /**
     * 取出并消费 state。一次性：取到即删，重放必然失败。
     * 当签发时绑定了 browser_nonce 时，强制以常量时间 hash_equals 校验当前浏览器 Cookie 中的 nonce。
     *
     * @return array{provider: string, channel: string, intent: string, user_id: int|null}
     *
     * @throws BusinessException
     */
    public function consumeState(string $state, ?string $browserNonce = null): array
    {
        $state = trim($state);

        if ($state === '') {
            throw new BusinessException('第三方登录请求缺少校验串，请重新发起', 42200, 422);
        }

        $key = self::STATE_CACHE_PREFIX.$state;
        $payload = $this->consumeCachedPayload($key);

        if (! is_array($payload)) {
            throw new BusinessException('第三方登录校验已过期，请重新发起', 42200, 422);
        }

        $expectedNonceHash = (string) ($payload['browser_nonce_hash'] ?? '');
        if ($expectedNonceHash !== '') {
            $actualNonce = trim((string) ($browserNonce ?? ''));
            if ($actualNonce === '' || ! hash_equals($expectedNonceHash, hash('sha256', $actualNonce))) {
                throw new BusinessException('第三方登录安全校验失败，请重新发起', 42200, 422);
            }
        }

        return [
            'provider' => (string) ($payload['provider'] ?? ''),
            'channel' => (string) ($payload['channel'] ?? ''),
            'intent' => (string) ($payload['intent'] ?? 'login'),
            'user_id' => isset($payload['user_id']) ? (int) $payload['user_id'] : null,
        ];
    }

    /**
     * @param  array{social_uid: string, nickname?: string, avatar?: string, gender?: string, location?: string}  $profile
     */
    public function issueRegisterIntent(string $provider, string $channel, array $profile): string
    {
        $intent = Str::random(48);
        Cache::store(self::STATE_STORE)->put(self::REGISTER_INTENT_CACHE_PREFIX.$intent, [
            'provider' => $provider,
            'channel' => $channel,
            'profile' => $profile,
        ], self::STATE_TTL_SECONDS);

        return $intent;
    }

    /**
     * @return array{provider: string, channel: string, profile: array{social_uid: string, nickname?: string, avatar?: string, gender?: string, location?: string}}
     */
    public function consumeRegisterIntent(string $intent): array
    {
        $payload = $this->consumeCachedPayload(self::REGISTER_INTENT_CACHE_PREFIX.$intent);
        if (! is_array($payload)) {
            throw new BusinessException('第三方注册校验已过期，请重新发起', 42200, 422);
        }

        return $payload;
    }

    private function consumeCachedPayload(string $key): mixed
    {
        $cache = Cache::store(self::STATE_STORE);
        $store = $cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new BusinessException('第三方登录缓存并发锁不可用，请稍后重试', 50000, 500);
        }

        // Cache::pull 本身分开读、删，两个请求可能同时读到同一个意向。
        return $store->lock($key.':consume', 10)->get(static fn () => $cache->pull($key));
    }

    /**
     * 按第三方身份找绑定的本地账号。
     *
     * 只查绑定表。返回 null 表示「这个第三方身份还没绑过任何账号」，
     * 由上层决定是补身份信息注册还是提示先绑账号——绝不能在这里
     * 退化成「按 nickname 猜一个账号」。
     */
    public function findBoundUser(string $provider, string $channel, string $socialUid): ?User
    {
        $binding = UserSocialBinding::query()
            ->where('provider', $provider)
            ->where('channel', $channel)
            ->where('social_uid', $socialUid)
            ->first();

        if (! $binding instanceof UserSocialBinding) {
            return null;
        }

        $user = User::query()->find((int) $binding->user_id);

        return $user instanceof User ? $user : null;
    }

    /**
     * 把第三方身份绑到指定账号。
     *
     * 两个方向的冲突都必须挡住，否则会出现「A 的 QQ 绑到 B 账号」这类越权：
     *   1. 该第三方身份已绑了别的账号；
     *   2. 该账号在同一渠道已绑了别的第三方身份。
     *
     * @param  array{social_uid: string, nickname?: string, avatar?: string, gender?: string, location?: string}  $profile
     *
     * @throws BusinessException
     */
    public function bind(User $user, string $provider, string $channel, array $profile): UserSocialBinding
    {
        $provider = trim($provider);
        $channel = trim($channel);
        $socialUid = trim((string) $profile['social_uid']);

        if ($provider === '' || mb_strlen($provider, 'UTF-8') > 32) {
            throw new BusinessException('第三方登录提供商标识无效', 42200, 422);
        }

        if ($channel === '' || mb_strlen($channel, 'UTF-8') > 32) {
            throw new BusinessException('第三方登录渠道标识无效', 42200, 422);
        }

        if ($socialUid === '') {
            throw new BusinessException('第三方登录未返回用户标识，请重试', 42200, 422);
        }

        if (mb_strlen($socialUid, 'UTF-8') > 191) {
            throw new BusinessException('第三方登录用户标识长度超出限制', 42200, 422);
        }

        $rawAvatar = trim((string) ($profile['avatar'] ?? ''));

        return DB::transaction(function () use ($user, $provider, $channel, $socialUid, $profile, $rawAvatar): UserSocialBinding {
            $existingIdentity = UserSocialBinding::query()
                ->where('provider', $provider)
                ->where('channel', $channel)
                ->where('social_uid', $socialUid)
                ->lockForUpdate()
                ->first();

            if ($existingIdentity instanceof UserSocialBinding
                && (int) $existingIdentity->user_id !== (int) $user->id) {
                throw new BusinessException('该第三方账号已绑定其他用户，请先解绑', 42200, 422);
            }

            $binding = UserSocialBinding::query()
                ->where('user_id', (int) $user->id)
                ->where('provider', $provider)
                ->where('channel', $channel)
                ->lockForUpdate()
                ->first();

            $attributes = [
                'social_uid' => $socialUid,
                'nickname' => mb_substr(trim((string) ($profile['nickname'] ?? '')), 0, 120, 'UTF-8'),
                // user_social_bindings.avatar 为 NOT NULL DEFAULT ''：超长 URL 丢弃为空串（不截断破坏 URL，也不写 null）
                'avatar' => mb_strlen($rawAvatar, 'UTF-8') > 512 ? '' : $rawAvatar,
                'gender' => mb_substr(trim((string) ($profile['gender'] ?? '')), 0, 16, 'UTF-8'),
                'location' => mb_substr(trim((string) ($profile['location'] ?? '')), 0, 120, 'UTF-8'),
            ];

            if ($binding instanceof UserSocialBinding) {
                // 同一账号同一渠道重复绑定：只允许更新成同一个 social_uid（刷新昵称头像）。
                // 换成另一个 social_uid 会让原绑定静默失效，必须显式解绑后重来。
                if ((string) $binding->social_uid !== $socialUid) {
                    throw new BusinessException('该渠道已绑定其他第三方账号，请先解绑', 42200, 422);
                }

                $binding->fill($attributes)->save();

                return $binding;
            }

            return UserSocialBinding::query()->create(array_merge($attributes, [
                'user_id' => (int) $user->id,
                'provider' => $provider,
                'channel' => $channel,
            ]));
        });
    }

    /**
     * 解绑。账号至少要能通过其它方式登录，否则解绑后就登不进来了。
     *
     * 这里只允许「已经设置了密码」的账号解绑——本系统的第三方登录不发放密码，
     * 若账号没有任何可用登录凭据，解绑等于把用户锁在门外。
     *
     * @throws BusinessException
     */
    public function unbind(User $user, string $provider, string $channel): void
    {
        $binding = UserSocialBinding::query()
            ->where('user_id', (int) $user->id)
            ->where('provider', $provider)
            ->where('channel', $channel)
            ->first();

        if (! $binding instanceof UserSocialBinding) {
            throw new BusinessException('该渠道尚未绑定', 42200, 422);
        }

        if (! $this->hasPasswordLogin((string) ($user->password ?? ''))) {
            throw new BusinessException('请先设置登录密码，否则解绑后将无法登录', 42200, 422);
        }

        $binding->delete();
    }

    /**
     * 列出某账号的绑定情况。
     *
     * @return array<int, array{provider: string, channel: string, nickname: string, avatar: string, bound_at: string}>
     */
    public function bindingsFor(User $user): array
    {
        return UserSocialBinding::query()
            ->where('user_id', (int) $user->id)
            ->orderBy('id')
            ->get()
            ->map(fn (UserSocialBinding $binding): array => [
                'provider' => (string) $binding->provider,
                'channel' => (string) $binding->channel,
                'nickname' => (string) $binding->nickname,
                'avatar' => (string) $binding->avatar,
                'bound_at' => (string) ($binding->created_at?->format('Y-m-d H:i:s') ?? ''),
            ])
            ->all();
    }

    /**
     * 是否已设置可用密码（用于判断能否安全解绑）。
     *
     * 旧站迁移账号的密码是 `###+MD5` 一类非 bcrypt 格式，不算可用密码。
     */
    private function hasPasswordLogin(string $hash): bool
    {
        return str_starts_with($hash, '$2y$') || str_starts_with($hash, '$argon2');
    }
}
