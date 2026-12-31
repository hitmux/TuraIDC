<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\Integrations\Payments\PaymentGatewayInterface;
use App\Services\Integrations\Payments\PaymentGatewayManager;
use App\Services\Integrations\Plugins\PaymentGatewayBindingResolver;
use App\Support\SensitiveDataSanitizer;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifyPaymentCallbackSignature
{
    public function __construct(
        private readonly PaymentGatewayManager $paymentGatewayManager,
        private readonly PaymentGatewayBindingResolver $paymentGatewayBindingResolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $gatewayKey = $this->paymentGatewayBindingResolver->normalizeGatewayKey(
            trim((string) $request->route('gateway', ''))
        );
        if ($gatewayKey === '' || preg_match('/\A[a-z0-9_-]+\z/i', $gatewayKey) !== 1) {
            return response('fail', 200)->header('Content-Type', 'text/plain');
        }
        if ($this->hasRawParameterNameCollision($request)) {
            return response('fail', 200)->header('Content-Type', 'text/plain');
        }

        $params = $request->all();
        foreach ($params as $value) {
            if ($value !== null && ! is_scalar($value)) {
                return response('fail', 200)->header('Content-Type', 'text/plain');
            }
        }

        try {
            $gateway = $this->paymentGatewayManager->gateway($gatewayKey);
        } catch (\Throwable $exception) {
            Log::warning('[支付回调] 网关不可用，路由层签名验证失败', [
                'gateway' => $gatewayKey,
                'message' => $exception->getMessage(),
                'params' => SensitiveDataSanitizer::sanitize($params),
            ]);

            return response('fail', 200)->header('Content-Type', 'text/plain');
        }

        if (! $gateway->verifyNotify($params)) {
            Log::warning('[支付回调] 路由层签名验证失败', [
                'gateway' => $gatewayKey,
                'payment_no' => (string) $request->input('out_trade_no', ''),
                'trade_no' => (string) $request->input('trade_no', ''),
                'trade_status' => (string) $request->input('trade_status', ''),
                'params' => SensitiveDataSanitizer::sanitize($params),
            ]);

            return $this->failureResponse($gateway);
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

    private function failureResponse(PaymentGatewayInterface $gateway): Response
    {
        return $gateway->buildNotifyResponse(false);
    }
}
