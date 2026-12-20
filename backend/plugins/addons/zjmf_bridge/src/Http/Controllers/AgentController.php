<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Addons\ZjmfBridge\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use TuraIDC\Plugins\Addons\ZjmfBridge\Services\AgentCredentialService;

class AgentController extends Controller
{
    public function __construct(private readonly AgentCredentialService $credentials) {}

    public function store(Request $request): JsonResponse
    {
        $result = $this->credentials->applyWithSecret($request->user());
        $data = $result['secret'] !== null ? ['secret' => $result['secret']] : null;

        return $this->success($data, $result['approved'] ? 'API 凭据已生成' : 'API 申请已提交，请等待管理员审核');
    }

    public function rotate(Request $request): JsonResponse
    {
        $result = $this->credentials->applyWithSecret($request->user(), true);
        $data = $result['secret'] !== null ? ['secret' => $result['secret']] : null;

        return $this->success($data, 'API 凭据已生成');
    }

    public function info(Request $request): JsonResponse
    {
        return $this->success($this->credentials->info($request->user()));
    }
}
