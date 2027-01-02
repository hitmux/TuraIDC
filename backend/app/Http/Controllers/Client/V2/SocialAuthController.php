<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Contracts\Integrations\Social\SocialLoginProvider;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserSocialBinding;
use App\Services\Auth\AuthService;
use App\Services\Auth\SocialLoginPluginResolver;
use App\Services\Auth\SocialLoginService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * 第三方登录（彩虹聚合登录）。
 *
 * 流程分三段，都在这里收口：
 *   providers → 登录页据此渲染按钮；
 *   redirect  → 拿 state 与跳转地址，把用户送出站；
 *   callback  → 校验 state、换用户信息、绑定或登录。
 *
 * 控制器只做参数整理与响应组装，账号语义全在 SocialLoginService。
 *
 * 依赖的是 SocialLoginProvider 接口而不是插件类：插件命名空间不在 composer autoload 里，
 * 静态分析期不可见，直接引用会让 PHPStan 把整片调用判为 unknown class。
 */
class SocialAuthController extends Controller
{
    private const SOCIAL_NONCE_COOKIE = 'social_state_nonce';

    private const SOCIAL_NONCE_COOKIE_PATH = '/api/v2/client/auth/social';

    public function __construct(
        private SocialLoginService $socialLoginService,
        private SocialLoginPluginResolver $pluginResolver,
        private AuthService $authService,
    ) {}

    /**
     * 当前站点启用了哪些第三方登录渠道。
     *
     * 未安装/未启用/未填凭据时返回空列表，前端整块不渲染——
     * 这样不会出现「按钮点下去只报配置错误」的体验。
     */
    public function providers(): JsonResponse
    {
        $provider = $this->optionalProvider();

        if (! $provider instanceof SocialLoginProvider || ! $provider->isEnabled()) {
            return $this->success(['providers' => [], 'auto_register' => false]);
        }

        $labels = $provider->channelLabels();
        $list = [];

        foreach ($provider->enabledChannels() as $channel) {
            $list[] = [
                'provider' => $provider->key(),
                'channel' => $channel,
                'label' => $labels[$channel] ?? $channel,
            ];
        }

        return $this->success([
            'providers' => $list,
            'auto_register' => $provider->autoRegisterEnabled(),
        ]);
    }

    /**
     * 发起第三方登录：返回跳转地址（前端自己 location.href）。
     *
     * 之所以不在这里 302 而是把地址交给前端，是因为这是 XHR 接口，
     * 浏览器不会跟随 XHR 的 302 到跨域站点；由前端跳转可控且便于报错提示。
     */
    public function redirect(Request $request, string $channel): JsonResponse
    {
        $provider = $this->requireProvider();

        $data = $request->validate([
            'redirect_uri' => ['required', 'string', 'max:512'],
        ]);

        $redirectUri = $this->assertTrustedRedirectUri((string) $data['redirect_uri']);
        $channel = strtolower(trim($channel));
        $browserNonce = Str::random(48);
        $state = $this->socialLoginService->issueState(
            $provider->key(),
            $channel,
            [
                'intent' => 'login',
                'browser_nonce' => $browserNonce,
            ]
        );

        $url = $provider->authorizeUrl($channel, $redirectUri, $state);

        return $this->success([
            'redirect_url' => $url,
            'state' => $state,
        ])->withCookie($this->makeNonceCookie($request, $browserNonce));
    }

    /**
     * 第三方回调。
     *
     * 安全要点（每一条都不可省）：
     *  1. state 必须存在且未过期（一次性消费）；
     *  2. 只用「绑定表」判定账号，不按昵称/头像猜；
     *  3. 未绑定的第三方身份不自动登入任何既有账号——auto_register 关闭时直接拒绝。
     */
    public function callback(Request $request, string $channel): JsonResponse
    {
        $provider = $this->requireProvider();

        $data = $request->validate([
            'code' => ['required', 'string', 'max:512'],
            'state' => ['required', 'string', 'max:128'],
        ]);

        $browserNonce = (string) $request->cookie(self::SOCIAL_NONCE_COOKIE, '');
        $clearNonceCookie = $this->makeNonceCookie($request, null);

        try {
            $context = $this->socialLoginService->consumeState((string) $data['state'], $browserNonce);
        } catch (BusinessException $exception) {
            return $exception->render()->withCookie($clearNonceCookie);
        }

        if ($context['provider'] !== $provider->key() || $context['intent'] !== 'login') {
            return (new BusinessException('第三方登录请求校验失败，请重新发起', 42200, 422))
                ->render()
                ->withCookie($clearNonceCookie);
        }

        $requestedChannel = strtolower(trim($channel));
        if ($requestedChannel !== '' && $context['channel'] !== $requestedChannel) {
            return (new BusinessException('第三方登录渠道与状态不匹配，请重新发起', 42200, 422))
                ->render()
                ->withCookie($clearNonceCookie);
        }

        $channel = $context['channel'];

        // 换用户信息：这一步才真正和聚合服务交互，失败会抛业务异常。
        $profile = $provider->fetchUser($channel, (string) $data['code']);

        $user = $this->socialLoginService->findBoundUser(
            $provider->key(),
            $channel,
            $profile['social_uid']
        );

        if (! $user instanceof User) {
            $autoRegister = $provider->autoRegisterEnabled();

            // 未绑定：不自动登入任何账号。
            // 交给前端走「补填邮箱/手机号注册」或「先登录再绑定」，由 auto_register 决定可行性。
            return $this->success([
                'bound' => false,
                'auto_register' => $autoRegister,
                'register_intent' => $autoRegister
                    ? $this->socialLoginService->issueRegisterIntent($provider->key(), $channel, $profile)
                    : null,
                'channel' => $channel,
                'nickname' => $profile['nickname'],
                'avatar' => $profile['avatar'],
                'social_uid' => $profile['social_uid'],
                'login_token' => null,
            ], '该第三方账号尚未绑定本站账号')->withCookie($clearNonceCookie);
        }

        // 已绑定：用统一入口签发会话（登录通知、异地提醒、last_login 都走同一条路）。
        $result = $this->authService->issueClientSession(
            $user,
            (string) $request->ip(),
            $request->userAgent()
        );

        // 已启用两步验证：不签发 token，改发挑战。bound 仍为 true（第三方身份
        // 已核对通过），前端凭 requires_2fa 留在本页进入第二步，而不是误判成「未绑定」。
        if (($result['requires_2fa'] ?? false) === true) {
            return $this->success([
                'bound' => true,
                'auto_register' => $provider->autoRegisterEnabled(),
                'channel' => $channel,
                'nickname' => $profile['nickname'],
                'avatar' => $profile['avatar'],
                'social_uid' => $profile['social_uid'],
                'requires_2fa' => true,
                'login_token' => null,
                'challenge_token' => (string) ($result['challenge_token'] ?? ''),
                'methods' => (array) ($result['methods'] ?? []),
                'expires_at' => (string) ($result['expires_at'] ?? ''),
                'expires_in' => (int) ($result['expires_in'] ?? 0),
                'login_method' => (string) ($result['login_method'] ?? 'social'),
                'can_self_recover' => (bool) ($result['can_self_recover'] ?? false),
            ], '需要两步验证')->withCookie($clearNonceCookie);
        }

        return $this->success([
            'bound' => true,
            'auto_register' => $provider->autoRegisterEnabled(),
            'channel' => $channel,
            'nickname' => $profile['nickname'],
            'avatar' => $profile['avatar'],
            'social_uid' => $profile['social_uid'],
            'login_token' => $result['token'],
            'user' => $result['user'],
        ], '登录成功')->withCookie($clearNonceCookie);
    }

    /**
     * 已登录用户：发起彩虹聚合登录绑定跳转，签发包含 intent='bind' 与当前 user_id 的一次性 state。
     */
    public function bindRedirect(Request $request, string $channel): JsonResponse
    {
        $provider = $this->requireProvider();
        $user = $this->requireUser($request);

        $data = $request->validate([
            'redirect_uri' => ['nullable', 'string', 'max:512'],
        ]);

        $rawRedirectUri = trim((string) ($data['redirect_uri'] ?? ''));
        if ($rawRedirectUri === '') {
            $fallbackBase = '';
            foreach ([
                config('app.client_console_url'),
                config('idc.client_console_url'),
                config('app.frontend_url'),
                config('app.url'),
            ] as $candidate) {
                $normalized = rtrim(trim((string) $candidate), '/');
                if ($normalized !== '') {
                    $fallbackBase = $normalized;
                    break;
                }
            }
            $rawRedirectUri = $fallbackBase !== '' ? $fallbackBase.'/client/profile' : '';
        }

        $redirectUri = $this->assertTrustedRedirectUri($rawRedirectUri);
        $normalizedChannel = strtolower(trim($channel));
        $state = $this->socialLoginService->issueState(
            $provider->key(),
            $normalizedChannel,
            [
                'intent' => 'bind',
                'user_id' => (int) $user->id,
            ]
        );

        $url = $provider->authorizeUrl($normalizedChannel, $redirectUri, $state);

        return $this->success([
            'redirect_url' => $url,
            'state' => $state,
            'channel' => $normalizedChannel,
            'provider' => $provider->key(),
        ]);
    }

    /**
     * 已登录用户：绑定当前第三方身份。
     */
    public function bind(Request $request, string $channel): JsonResponse
    {
        $provider = $this->requireProvider();
        $user = $this->requireUser($request);

        $data = $request->validate([
            'code' => ['required', 'string', 'max:512'],
            'state' => ['required', 'string', 'max:128'],
        ]);

        $context = $this->socialLoginService->consumeState((string) $data['state']);

        $requestedChannel = strtolower(trim($channel));
        if (
            $context['provider'] !== $provider->key()
            || $context['intent'] !== 'bind'
            || (int) ($context['user_id'] ?? 0) !== (int) $user->id
            || ($requestedChannel !== '' && $context['channel'] !== $requestedChannel)
        ) {
            throw new BusinessException('绑定请求校验失败，请重新发起', 42200, 422);
        }

        $profile = $provider->fetchUser($context['channel'], (string) $data['code']);

        $binding = $this->socialLoginService->bind($user, $provider->key(), $context['channel'], $profile);

        return $this->success([
            'channel' => (string) $binding->channel,
            'nickname' => (string) $binding->nickname,
        ], '绑定成功');
    }

    /**
     * 已登录用户：解绑。
     *
     * 兼容插件驱动（如 rainbow）与配置驱动（oauth_providers，provider === channel）：
     * - 显式传入 provider（query 或 body）时直接按 (provider, channel) 解绑；
     * - 未传 provider 时，优先匹配当前用户的 (provider = channel, channel = channel) 绑定记录，
     *   未命中再回退到当前聚合登录插件或默认 provider。
     */
    public function unbind(Request $request, string $channel): JsonResponse
    {
        $user = $this->requireUser($request);
        $data = $request->validate([
            'provider' => ['nullable', 'string', 'max:64'],
        ]);

        $normalizedChannel = strtolower(trim($channel));
        $requestedProvider = strtolower(trim((string) ($data['provider'] ?? '')));

        if ($requestedProvider !== '') {
            $resolvedProvider = $requestedProvider;
        } else {
            $hasOAuthBinding = UserSocialBinding::query()
                ->where('user_id', (int) $user->id)
                ->where('provider', $normalizedChannel)
                ->where('channel', $normalizedChannel)
                ->exists();

            if ($hasOAuthBinding) {
                $resolvedProvider = $normalizedChannel;
            } else {
                $provider = $this->optionalProvider();
                $resolvedProvider = $provider instanceof SocialLoginProvider
                    ? $provider->key()
                    : SocialLoginPluginResolver::DEFAULT_PROVIDER;
            }
        }

        $this->socialLoginService->unbind($user, $resolvedProvider, $normalizedChannel);

        return $this->success(null, '已解绑');
    }

    /**
     * 已登录用户：当前绑定列表。
     */
    public function bindings(Request $request): JsonResponse
    {
        $user = $this->requireUser($request);

        return $this->success(['bindings' => $this->socialLoginService->bindingsFor($user)]);
    }

    /**
     * 取插件实例；插件未安装时返回 null（供只读接口静默降级）。
     */
    private function optionalProvider(): ?SocialLoginProvider
    {
        try {
            return $this->pluginResolver->resolve();
        } catch (BusinessException) {
            return null;
        }
    }

    /**
     * @throws BusinessException
     */
    private function requireProvider(): SocialLoginProvider
    {
        $provider = $this->optionalProvider();

        if (! $provider instanceof SocialLoginProvider) {
            throw new BusinessException('本功能尚未开放，请联系站点管理员', 42200, 422);
        }

        if (! $provider->isEnabled()) {
            throw new BusinessException('本功能尚未开放，请联系站点管理员', 42200, 422);
        }

        return $provider;
    }

    /**
     * 校验第三方回调地址属于当前站点受信任的前端来源，防止 OAuth 授权码被劫持到外部域名。
     *
     * @throws BusinessException
     */
    private function assertTrustedRedirectUri(string $redirectUri): string
    {
        $redirectUri = trim($redirectUri);
        $parts = parse_url($redirectUri);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? '')));

        if (
            ! in_array($scheme, ['http', 'https'], true)
            || $host === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
        ) {
            throw new BusinessException('回调地址格式不合法', 42200, 422);
        }

        $targetOrigin = $this->normalizeOrigin($redirectUri);
        // 仅信任配置中的站内来源，不信任请求 Host 头，防止 Host 头投毒绕过白名单劫持授权码。
        $allowedOrigins = array_values(array_filter(array_unique([
            $this->normalizeOrigin((string) config('app.client_console_url', '')),
            $this->normalizeOrigin((string) config('idc.client_console_url', '')),
            $this->normalizeOrigin((string) config('app.frontend_url', '')),
            $this->normalizeOrigin((string) config('app.url', '')),
        ])));

        if ($targetOrigin === '' || ! in_array($targetOrigin, $allowedOrigins, true)) {
            throw new BusinessException('回调地址不在受信任站点域名范围内', 42200, 422);
        }

        return $redirectUri;
    }

    private function normalizeOrigin(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        return $scheme.'://'.$host.':'.$port;
    }

    private function makeNonceCookie(Request $request, ?string $nonce): Cookie
    {
        $secure = $request->isSecure()
            || strtolower((string) parse_url((string) config('app.url'), PHP_URL_SCHEME)) === 'https';

        return new Cookie(
            name: self::SOCIAL_NONCE_COOKIE,
            value: $nonce ?? '',
            expire: $nonce === null ? 1 : now()->addMinutes(10),
            path: self::SOCIAL_NONCE_COOKIE_PATH,
            domain: null,
            secure: $secure,
            httpOnly: true,
            raw: false,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }

    /**
     * @throws BusinessException
     */
    private function requireUser(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new BusinessException('请先登录后操作', 40100, 401);
        }

        return $user;
    }
}
