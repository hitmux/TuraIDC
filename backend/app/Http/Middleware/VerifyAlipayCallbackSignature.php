<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Integrations\Payments\PaymentGatewayManager;
use App\Support\SensitiveDataSanitizer;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifyAlipayCallbackSignature
{
    public function __construct(
        private readonly PaymentGatewayManager $paymentGatewayManager,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->hasRawParameterNameCollision($request)) {
            return response('签名验证失败', 401)->header('Content-Type', 'text/plain; charset=UTF-8');
        }

        $params = $request->all();
        foreach (['out_trade_no', 'trade_no', 'trade_status'] as $field) {
            if (isset($params[$field]) && ! is_scalar($params[$field])) {
                return response('签名验证失败', 401)->header('Content-Type', 'text/plain; charset=UTF-8');
            }
        }

        if (! $this->paymentGatewayManager->alipay()->verifyNotify($params)) {
            Log::warning('[支付宝回调] 路由层签名验证失败', [
                'payment_no' => (string) $request->input('out_trade_no', ''),
                'trade_no' => (string) $request->input('trade_no', ''),
                'trade_status' => (string) $request->input('trade_status', ''),
                'params' => SensitiveDataSanitizer::sanitize($params),
            ]);

            return response('签名验证失败', 401)
                ->header('Content-Type', 'text/plain; charset=UTF-8');
        }

        return $next($request);
    }

    /**
     * 拦截 PHP SAPI 将参数名中的 `.` / 空格 / `[` 静默改写为 `_` 导致的签名字段覆盖或重复键歧义。
     */
    private function hasRawParameterNameCollision(Request $request): bool
    {
        $sources = [];
        $queryString = (string) $request->server->get('QUERY_STRING', '');
        if ($queryString !== '') {
            $sources[] = $queryString;
        }

        $contentType = strtolower((string) $request->headers->get('Content-Type', ''));
        $rawBody = (string) $request->getContent();
        if ($rawBody !== '' && ($contentType === '' || str_contains($contentType, 'application/x-www-form-urlencoded'))) {
            $sources[] = $rawBody;
        }

        $seen = [];
        foreach ($sources as $raw) {
            foreach (explode('&', $raw) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $eqPos = strpos($pair, '=');
                $rawKey = urldecode($eqPos === false ? $pair : substr($pair, 0, $eqPos));
                $normalizedKey = preg_replace('/[ .\[]/', '_', ltrim($rawKey, ' ')) ?? $rawKey;
                if ($rawKey !== $normalizedKey || isset($seen[$normalizedKey])) {
                    return true;
                }
                $seen[$normalizedKey] = true;
            }
        }

        return false;
    }
}
