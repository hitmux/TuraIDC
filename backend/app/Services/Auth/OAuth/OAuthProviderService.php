<?php

declare(strict_types=1);

namespace App\Services\Auth\OAuth;

use App\Exceptions\BusinessException;
use App\Models\OAuthProvider;
use App\Models\UserSocialBinding;
use App\Services\System\OperationLogService;
use App\Support\SecretLogData;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 管理端第三方登录提供商配置服务。
 *
 * 将事务锁、历史绑定防跨 IdP 碰撞校验、端点 URL 规范化与损坏密文隔离收敛在服务层，
 * 保持控制器薄层并复用 OAuthLoginService::callbackUrl() 单一回调真源。
 */
class OAuthProviderService
{
    public function __construct(
        private readonly OAuthLoginService $oauthLoginService,
        private readonly OperationLogService $operationLogService,
    ) {}

    /**
     * @return array{list: list<array<string, mixed>>, callback_url: string}
     */
    public function listForAdmin(): array
    {
        $callbackUrl = $this->oauthLoginService->callbackUrl();

        $rows = OAuthProvider::query()
            ->ordered()
            ->get()
            ->map(function (OAuthProvider $provider) use ($callbackUrl): array {
                $hasClientSecret = false;
                $secretUnreadable = false;

                try {
                    $hasClientSecret = trim((string) $provider->client_secret_cipher) !== '';
                } catch (DecryptException $exception) {
                    $secretUnreadable = true;
                    Log::warning('[oauth] 管理端读取提供商密钥状态时解密失败', SecretLogData::sanitize([
                        'provider_id' => (int) $provider->id,
                        'code' => (string) $provider->code,
                        'exception' => $exception,
                    ]));
                }

                return [
                    'id' => (int) $provider->id,
                    'code' => $provider->code,
                    'name' => $provider->name,
                    'driver' => $provider->driver,
                    'enabled' => (bool) $provider->enabled,
                    'client_id' => $provider->client_id,
                    // 密钥只回状态标识，绝不回显明文或密文
                    'has_client_secret' => $hasClientSecret,
                    'secret_unreadable' => $secretUnreadable,
                    'auth_url' => $provider->auth_url,
                    'token_url' => $provider->token_url,
                    'userinfo_url' => $provider->userinfo_url,
                    'scopes' => $provider->scopes,
                    'issuer' => $provider->issuer,
                    'auto_register' => (bool) $provider->auto_register,
                    'email_claim_enabled' => (bool) $provider->email_claim_enabled,
                    'sort_order' => (int) $provider->sort_order,
                    'icon' => $provider->icon,
                    'callback_url' => $callbackUrl,
                ];
            })
            ->all();

        return [
            'list' => $rows,
            'callback_url' => $callbackUrl,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, int $operatorId, string $ip): OAuthProvider
    {
        $secret = (string) ($data['client_secret'] ?? '');

        $provider = DB::transaction(function () use ($data, $secret): OAuthProvider {
            $code = strtolower(trim((string) $data['code']));
            if (UserSocialBinding::query()->where('provider', $code)->exists()) {
                throw new BusinessException('该提供商编码存在历史绑定记录，请更换编码或先清理绑定后再创建', 42200, 422);
            }

            $provider = new OAuthProvider;
            $this->fill($provider, $data, $secret);
            $provider->save();

            return $provider;
        });

        $this->operationLogService->write(
            userId: $operatorId,
            userType: 'admin',
            action: 'admin.oauth_provider.create',
            module: 'auth',
            targetId: (int) $provider->id,
            detail: ['code' => $provider->code, 'driver' => $provider->driver],
            ipAddress: $ip,
        );

        return $provider;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(OAuthProvider $provider, array $data, int $operatorId, string $ip): OAuthProvider
    {
        $secret = (string) ($data['client_secret'] ?? '');

        DB::transaction(function () use ($provider, $data, $secret): void {
            $locked = OAuthProvider::query()->lockForUpdate()->findOrFail((int) $provider->id);
            $requestedCode = strtolower(trim((string) $data['code']));

            if ($requestedCode !== (string) $locked->code) {
                throw new BusinessException('禁止修改既有第三方登录提供商的标识（code）', 42200, 422);
            }

            $driverChanged = (string) $data['driver'] !== (string) $locked->driver;
            $identityChanged = $this->upstreamIdentityChanged($locked, $data);

            if (($driverChanged || $identityChanged)
                && UserSocialBinding::query()->where('provider', $locked->code)->exists()) {
                throw new BusinessException('该提供商存在历史用户绑定，禁止修改协议驱动或上游身份主体（issuer / auth_url / token_url / userinfo_url），以防跨 IdP 身份碰撞', 42200, 422);
            }

            $this->fill($locked, $data, $secret);
            $locked->save();
        });

        $provider->refresh();

        $this->operationLogService->write(
            userId: $operatorId,
            userType: 'admin',
            action: 'admin.oauth_provider.update',
            module: 'auth',
            targetId: (int) $provider->id,
            detail: ['code' => $provider->code, 'driver' => $provider->driver],
            ipAddress: $ip,
        );

        return $provider;
    }

    public function delete(OAuthProvider $provider, int $operatorId, string $ip): void
    {
        $code = (string) $provider->code;
        $id = (int) $provider->id;

        // 存在历史绑定时禁止直接删除，防止新建同 code 的提供商静默继承旧用户绑定造成跨 IdP 接管；
        // 如需下线请先停用，或清理对应 user_social_bindings 记录后再删除。
        DB::transaction(function () use ($id): void {
            $locked = OAuthProvider::query()->lockForUpdate()->findOrFail($id);
            if (UserSocialBinding::query()->where('provider', $locked->code)->exists()) {
                throw new BusinessException('该提供商仍存在用户绑定记录，请先停用或清理绑定后再删除', 42200, 422);
            }

            $locked->delete();
        });

        $this->operationLogService->write(
            userId: $operatorId,
            userType: 'admin',
            action: 'admin.oauth_provider.delete',
            module: 'auth',
            targetId: $id,
            detail: ['code' => $code],
            ipAddress: $ip,
        );
    }

    /**
     * 判断上游身份主体（issuer / auth_url / token_url / userinfo_url）是否发生变化。
     *
     * @param  array<string, mixed>  $data
     */
    private function upstreamIdentityChanged(OAuthProvider $provider, array $data): bool
    {
        foreach (['issuer', 'auth_url', 'token_url', 'userinfo_url'] as $field) {
            $oldValue = $this->normalizeEndpointIdentity((string) $provider->{$field});
            $newValue = $this->normalizeEndpointIdentity((string) ($data[$field] ?? ''));
            if ($oldValue !== $newValue) {
                return true;
            }
        }

        return false;
    }

    /**
     * 规范化上游身份端点：小写 scheme 与 host、去除默认端口（https:443 / http:80）、
     * 去除路径末尾斜杠，并保留排序后的 query 参数（防止同域同路径下变更租户/应用参数绕过绑定锁定）。
     */
    private function normalizeEndpointIdentity(string $url): string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return '';
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return rtrim(strtolower($trimmed), '/');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        if ($scheme === '' || $host === '') {
            return rtrim(strtolower($trimmed), '/');
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $defaultPort = match ($scheme) {
            'https' => 443,
            'http' => 80,
            default => null,
        };
        $portPart = ($port !== null && $port !== $defaultPort) ? ':'.$port : '';
        $queryPart = '';
        if (isset($parts['query']) && $parts['query'] !== '') {
            $queryParams = [];
            parse_str($parts['query'], $queryParams);
            $queryParams = $this->sortQueryParamsRecursively($queryParams);
            $sortedQuery = http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);
            if ($sortedQuery !== '') {
                $queryPart = '?'.$sortedQuery;
            }
        }

        return $scheme.'://'.$host.$portPart.$path.$queryPart;
    }

    /**
     * @param  array<int|string, mixed>  $params
     * @return array<int|string, mixed>
     */
    private function sortQueryParamsRecursively(array $params): array
    {
        foreach ($params as $key => $value) {
            if (is_array($value)) {
                $params[$key] = $this->sortQueryParamsRecursively($value);
            }
        }
        ksort($params);

        return $params;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fill(OAuthProvider $provider, array $data, string $secret): void
    {
        $provider->code = strtolower(trim((string) $data['code']));
        $provider->name = trim((string) $data['name']);
        $provider->driver = (string) $data['driver'];
        $provider->enabled = (bool) ($data['enabled'] ?? false);
        $provider->client_id = trim((string) ($data['client_id'] ?? ''));
        $provider->auth_url = trim((string) ($data['auth_url'] ?? ''));
        $provider->token_url = trim((string) ($data['token_url'] ?? ''));
        $provider->userinfo_url = trim((string) ($data['userinfo_url'] ?? ''));
        $provider->scopes = trim((string) ($data['scopes'] ?? ''));
        $provider->issuer = trim((string) ($data['issuer'] ?? ''));
        $provider->auto_register = (bool) ($data['auto_register'] ?? true);
        $provider->email_claim_enabled = (bool) ($data['email_claim_enabled'] ?? false);
        $provider->sort_order = (int) ($data['sort_order'] ?? 0);

        // 编辑时未显式传 icon 字段则保留原值，避免局部更新误清图标；新建未传则置空串
        if (array_key_exists('icon', $data)) {
            $provider->icon = trim((string) ($data['icon'] ?? ''));
        } elseif (! $provider->exists) {
            $provider->icon = '';
        }

        // 空白密钥表示「保持原值」，避免编辑其它字段时把密钥清空
        if ($secret !== '') {
            $provider->client_secret_cipher = $secret;
        }
    }
}
