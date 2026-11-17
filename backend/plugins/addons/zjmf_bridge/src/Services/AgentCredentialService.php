<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Addons\ZjmfBridge\Services;

use App\Exceptions\BusinessException;
use App\Models\User;
use App\Services\OpenApi\ApiAccessService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use TuraIDC\Plugins\Addons\ZjmfBridge\Models\AgentApplication;

final class AgentCredentialService
{
    public function apply(User $user, bool $rotate = false): bool
    {
        if ($rotate) {
            app(ApiAccessService::class)->assertApproved(User::query()->findOrFail($user->id));
        }
        if (! Schema::hasColumn('agent_applications', 'api_key_hash')
            || ! Schema::hasColumn('agent_applications', 'api_key_ciphertext')
            || ! Schema::hasColumn('agent_applications', 'api_access_version')) {
            throw new BusinessException('Bridge 凭据结构尚未升级，请联系管理员', 50300, 503);
        }
        $access = app(ApiAccessService::class);
        $access->apply($user, 'Bridge API 接入申请');
        $approved = DB::transaction(function () use ($user, $rotate): bool {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $application = AgentApplication::query()->where('user_id', $user->id)->lockForUpdate()->first();
            $application ??= new AgentApplication(['user_id' => $user->id]);
            if ($user->api_access_status !== 'approved') {
                $application->forceFill(['status' => 'pending', 'api_key' => null, 'api_key_hash' => null, 'api_key_ciphertext' => null])->save();

                return false;
            }
            if ($rotate || $application->status !== 'approved' || (int) $application->api_access_version !== (int) $user->api_access_version) {
                $key = $this->generateApiKey();
                $application->forceFill([
                    'status' => 'approved', 'api_key' => null,
                    'api_key_hash' => hash('sha256', $key), 'api_key_ciphertext' => $key,
                    'api_access_version' => (int) $user->api_access_version,
                ])->save();
            }

            return true;
        });

        return $approved;
    }

    public function info(User $user): array
    {
        $user = User::query()->findOrFail($user->id);

        $application = AgentApplication::query()
            ->where('user_id', $user->id)
            ->whereIn('status', ['pending', 'approved'])
            ->first();

        $isAgent = $application !== null && $application->status === 'approved'
            && $user->api_access_status === 'approved'
            && (int) $application->api_access_version === (int) $user->api_access_version;
        $account = $user->email ?: ($user->phone ?: '');

        $consoleUrl = rtrim((string) config('app.client_console_url', ''), '/');
        $basePath = trim((string) config('zjmf_bridge.base_path', 'zjmf/v1'), '/');

        return [
            'is_agent' => $isAgent,
            'api_url' => $isAgent ? "{$consoleUrl}/{$basePath}" : '',
            'app_id' => $isAgent ? $account : '',
            'secret' => $isAgent ? (string) ($application->api_key_ciphertext ?? '') : '',
            'application_status' => (string) ($user->api_access_status ?? 'none'),
        ];
    }

    private function generateApiKey(): string
    {
        return bin2hex(random_bytes(32));
    }
}
