<?php

declare(strict_types=1);

namespace App\Services\Auth\OAuth;

use App\Exceptions\BusinessException;
use App\Models\OAuthProvider;
use App\Support\OutboundEndpointPolicy;
use App\Support\SecretLogData;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * GitHub OAuth 驱动。
 *
 * GitHub 不走 OIDC，也没有 PKCE：授权码换令牌后，身份在 /user，邮箱要单独打
 * /user/emails 才能拿到（/user.email 常常是 null，取决于用户是否公开邮箱）。
 * 所有覆盖端点与出站请求均受 OutboundEndpointPolicy 约束，阻断 SSRF 与重定向。
 */
class GithubDriver implements OAuthDriverInterface
{
    private const AUTHORIZE_URL = 'https://github.com/login/oauth/authorize';

    private const TOKEN_URL = 'https://github.com/login/oauth/access_token';

    private const API_BASE = 'https://api.github.com';

    private const TIMEOUT_SECONDS = 15;

    public function authorizationUrl(
        OAuthProvider $provider,
        string $redirectUri,
        string $state,
        string $codeVerifier = '',
    ): string {
        $query = http_build_query([
            'client_id' => $provider->client_id,
            'redirect_uri' => $redirectUri,
            'scope' => trim($provider->scopes) !== '' ? trim($provider->scopes) : 'read:user user:email',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);

        // 允许站长覆盖授权域（GitHub Enterprise），必须满足 HTTPS 与公网策略
        $base = trim($provider->auth_url) !== '' ? trim($provider->auth_url) : self::AUTHORIZE_URL;
        OutboundEndpointPolicy::validate($base, httpsOnly: true);

        return $base.(str_contains($base, '?') ? '&' : '?').$query;
    }

    public function exchangeCode(
        OAuthProvider $provider,
        string $code,
        string $redirectUri,
        string $codeVerifier = '',
    ): array {
        $tokenUrl = trim($provider->token_url) !== '' ? trim($provider->token_url) : self::TOKEN_URL;
        $httpOptions = OutboundEndpointPolicy::httpOptions($tokenUrl, httpsOnly: true);

        $response = $this->sendOutboundRequest(
            providerCode: (string) $provider->code,
            stage: 'github_token_exchange',
            url: $tokenUrl,
            callback: static fn (): Response => Http::asForm()
                ->acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->withOptions($httpOptions)
                ->post($tokenUrl, [
                    'client_id' => $provider->client_id,
                    'client_secret' => (string) $provider->client_secret_cipher,
                    'code' => $code,
                    'redirect_uri' => $redirectUri,
                ]),
            failureMessage: 'GitHub 换取访问令牌失败，请稍后重试',
        );

        $data = $response->json();

        if (! is_array($data) || ! isset($data['access_token']) || (string) $data['access_token'] === '') {
            throw new BusinessException('GitHub 返回的访问令牌无效', 42200, 422);
        }

        return [
            'access_token' => (string) $data['access_token'],
            'refresh_token' => '',
            'id_token' => '',
            'raw' => $data,
        ];
    }

    public function fetchProfile(OAuthProvider $provider, array $token): array
    {
        $base = trim($provider->userinfo_url) !== '' ? rtrim(trim($provider->userinfo_url), '/') : self::API_BASE;
        $userUrl = $base.'/user';
        $userOptions = OutboundEndpointPolicy::httpOptions($userUrl, httpsOnly: true);

        $userResponse = $this->sendOutboundRequest(
            providerCode: (string) $provider->code,
            stage: 'github_userinfo',
            url: $userUrl,
            callback: static fn (): Response => Http::withToken($token['access_token'])
                ->acceptJson()
                ->withUserAgent('TuraIDC')
                ->timeout(self::TIMEOUT_SECONDS)
                ->withOptions($userOptions)
                ->get($userUrl),
            failureMessage: '获取 GitHub 账号资料失败，请稍后重试',
        );

        $user = $userResponse->json();

        if (! is_array($user) || ! isset($user['id'])) {
            throw new BusinessException('GitHub 账号资料格式异常', 42200, 422);
        }

        // 始终拉取 /user/emails 核对 verified === true 的邮箱：/user.email 不携带已验证标记，
        // 不能直接作为可信邮箱用于自动关联本地账号（防 Pre-Account Takeover）。
        $email = strtolower(trim((string) ($user['email'] ?? '')));
        $emailVerified = false;
        $emailsUrl = $base.'/user/emails';
        $emailsOptions = OutboundEndpointPolicy::httpOptions($emailsUrl, httpsOnly: true);

        try {
            $emailResponse = Http::withToken($token['access_token'])
                ->acceptJson()
                ->withUserAgent('TuraIDC')
                ->timeout(self::TIMEOUT_SECONDS)
                ->withOptions($emailsOptions)
                ->get($emailsUrl);

            if (! $emailResponse->redirect() && $emailResponse->successful()) {
                $emails = $emailResponse->json();
                if (is_array($emails)) {
                    $verifiedFallback = '';
                    foreach ($emails as $row) {
                        if (! is_array($row) || ($row['verified'] ?? false) !== true) {
                            continue;
                        }

                        $candidate = strtolower(trim((string) ($row['email'] ?? '')));
                        if ($candidate === '') {
                            continue;
                        }

                        if (($row['primary'] ?? false) === true) {
                            $email = $candidate;
                            $emailVerified = true;
                            break;
                        }

                        if ($verifiedFallback === '') {
                            $verifiedFallback = $candidate;
                        }
                    }

                    if (! $emailVerified && $verifiedFallback !== '') {
                        $email = $verifiedFallback;
                        $emailVerified = true;
                    }
                }
            }
        } catch (\Throwable $exception) {
            Log::warning('获取 GitHub 用户邮箱列表异常', SecretLogData::sanitize([
                'provider' => (string) $provider->code,
                'stage' => 'github_emails',
                'exception' => $exception,
            ]));
        }

        return [
            'uid' => (string) $user['id'],
            'nickname' => trim((string) ($user['name'] ?? '')) ?: (string) ($user['login'] ?? ''),
            'email' => $email,
            'email_verified' => $emailVerified,
            'avatar' => (string) ($user['avatar_url'] ?? ''),
        ];
    }

    /**
     * @param  callable(): Response  $callback
     */
    private function sendOutboundRequest(
        string $providerCode,
        string $stage,
        string $url,
        callable $callback,
        string $failureMessage,
    ): Response {
        try {
            $response = $callback();
        } catch (BusinessException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            Log::warning('GitHub OAuth 出站请求异常', SecretLogData::sanitize([
                'provider' => $providerCode,
                'stage' => $stage,
                'endpoint' => $this->sanitizeEndpointForLog($url),
                'exception' => $exception,
            ]));

            throw new BusinessException($failureMessage, 42200, 422);
        }

        if ($response->redirect()) {
            Log::warning('GitHub OAuth 出站请求返回重定向已被拦截', SecretLogData::sanitize([
                'provider' => $providerCode,
                'stage' => $stage,
                'endpoint' => $this->sanitizeEndpointForLog($url),
                'status' => $response->status(),
            ]));

            throw new BusinessException('第三方登录接口不允许跳转重定向，请检查配置地址', 42200, 422);
        }

        if (! $response->successful()) {
            Log::warning('GitHub OAuth 出站请求返回非成功状态码', SecretLogData::sanitize([
                'provider' => $providerCode,
                'stage' => $stage,
                'endpoint' => $this->sanitizeEndpointForLog($url),
                'status' => $response->status(),
            ]));

            throw new BusinessException($failureMessage, 42200, 422);
        }

        return $response;
    }

    private function sanitizeEndpointForLog(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        $port = isset($parts['port']) ? ':'.(int) $parts['port'] : '';

        return strtolower((string) $parts['scheme']).'://'.strtolower((string) $parts['host']).$port.(string) ($parts['path'] ?? '');
    }
}
