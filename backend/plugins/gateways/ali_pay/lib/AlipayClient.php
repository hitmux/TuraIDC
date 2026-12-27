<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Gateways\AliPay\Lib;

use App\Constants\PaymentGatewayCode;
use App\Exceptions\BusinessException;
use App\Models\Setting;
use App\Services\System\GatewayLogService;
use App\Support\OutboundEndpointPolicy;
use App\Support\SecretLogData;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AlipayClient
{
    private string $appId;

    private string $privateKey;

    private string $alipayPublicKey;

    private string $gateway;

    private string $signType;

    private string $charset;

    private string $notifyUrl;

    private string $timeout;

    private bool $enabled;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(private readonly array $config = [])
    {
        $this->appId = $this->configString('app_id', 'alipay_app_id', config('alipay.app_id', ''));
        $this->privateKey = $this->configString('private_key', 'alipay_private_key', config('alipay.private_key', ''));
        $this->alipayPublicKey = $this->configString('alipay_public_key', 'alipay_public_key', config('alipay.alipay_public_key', ''));
        $this->gateway = trim((string) config('alipay.gateway', 'https://openapi.alipay.com/gateway.do'));
        $this->notifyUrl = $this->resolveNotifyUrl();
        $this->timeout = config('alipay.timeout', '30m');
        $this->signType = 'RSA2';
        $this->charset = 'utf-8';
        $this->enabled = $this->configBool('alipay_enabled', 'alipay_enabled', false);
    }

    /**
     * 解析支付宝异步通知回调 URL。
     *
     * 必须指向**后端 API** 地址：支付宝服务器直接 POST 到这里，路由
     * /api/v2/client/payment/alipay/notify 只存在于后端。
     *
     * 回退顺序：ALIPAY_NOTIFY_URL → APP_URL（后端自身基址）→ APP_FRONTEND_URL。
     *
     * 此前实现把 app.frontend_url 排在 app.url 之前，与本方法的注释、以及
     * RechargeGatewayFailureTest 的两条断言都相反（那两条测试因此长期失败）。
     * 按后端优先修正的理由：frontend_url 是控制台前端来源，本项目是前后端分离部署
     * （见 SeparatedDeploymentRoutesTest：API 主机不提供前端 SPA 入口），前端域名不保证
     * 反代 /api。发到前端域名的后果是**静默丢回调**——支付宝那边成功、本地永不入账；
     * 而 app.url 若填了内网地址，describePrecreateNotifyUrl() 会判为不可用并直接不带
     * notify_url，是可以从日志诊断出来的显式失败。两害相权取后者。
     *
     * frontend_url 保留为最后兜底，供确实由控制台域名统一反代 API 的部署使用。
     * 生产环境请显式配置 ALIPAY_NOTIFY_URL，不要依赖回退。
     */
    private function resolveNotifyUrl(): string
    {
        // 优先使用专门配置的回调 URL
        $notifyUrl = trim((string) config('alipay.notify_url', ''));
        if ($notifyUrl !== '') {
            return $notifyUrl;
        }

        // 回退到后端自身基址
        $appUrl = trim((string) config('app.url', ''));
        if ($appUrl !== '') {
            return rtrim($appUrl, '/').'/api/v2/client/payment/alipay/notify';
        }

        return rtrim((string) config('app.frontend_url', ''), '/').'/api/v2/client/payment/alipay/notify';
    }

    public function isEnabled(): bool
    {
        return $this->enabled && $this->appId !== '' && $this->privateKey !== '';
    }

    public function matchesAppId(?string $appId): bool
    {
        $expected = trim($this->appId);
        $actual = trim((string) $appId);

        // 商户号未配置时一律拒绝：避免公钥误配/换绑窗口内，第三方商户携带自身合法
        // 签名的回调因缺少 app_id 比对而被放行
        if ($expected === '') {
            return false;
        }

        return $actual !== '' && hash_equals($expected, $actual);
    }

    /**
     * 从 settings 表读取，带 60 秒 Redis 缓存。
     * 管理员更新支付宝配置后，可通过 Cache::forget('payment.alipay.settings') 立即生效。
     */
    private function setting(string $key, string $default = ''): string
    {
        $settings = Cache::remember('payment.alipay.settings', 60, function () {
            return [
                'alipay_app_id' => Setting::getValue('payment', 'alipay_app_id') ?? '',
                'alipay_private_key' => Setting::getValue('payment', 'alipay_private_key') ?? '',
                'alipay_public_key' => Setting::getValue('payment', 'alipay_public_key') ?? '',
                'alipay_enabled' => Setting::getValue('payment', 'alipay_enabled') ?? '',
            ];
        });

        $value = $settings[$key] ?? null;

        return ($value !== null && $value !== '') ? (string) $value : $default;
    }

    private function configString(string $configKey, ?string $settingKey, mixed $default = ''): string
    {
        $value = $this->config[$configKey] ?? null;
        if ($value !== null && $value !== '') {
            return trim((string) $value);
        }

        if ($settingKey !== null) {
            return $this->setting($settingKey, (string) $default);
        }

        return trim((string) $default);
    }

    private function configBool(string $configKey, ?string $settingKey, bool $default): bool
    {
        $value = $this->config[$configKey] ?? null;
        if ($value !== null && $value !== '') {
            return filter_var($value, FILTER_VALIDATE_BOOL);
        }

        if ($settingKey !== null) {
            $settingValue = Setting::getValue('payment', $settingKey);
            if ($settingValue !== null && $settingValue !== '') {
                return filter_var($settingValue, FILTER_VALIDATE_BOOL);
            }
        }

        return $default;
    }

    /**
     * 预下单（生成二维码链接）
     */
    public function precreate(string $outTradeNo, float $amount, string $subject, ?string $timeoutExpress = null): array
    {
        // 出站标题清洗 & / =，避免支付宝原样回传 subject 后触发 verifyNotify 的签名串歧义拒单。
        $sanitizedSubject = trim(str_replace(['&', '='], ' ', $subject));
        if ($sanitizedSubject === '') {
            $sanitizedSubject = $outTradeNo;
        }

        $bizContent = [
            'out_trade_no' => $outTradeNo,
            'total_amount' => number_format($amount, 2, '.', ''),
            'subject' => $sanitizedSubject,
            'timeout_express' => $timeoutExpress ?: $this->timeout,
        ];

        $notifyUrlMeta = $this->describePrecreateNotifyUrl();
        $params = $this->buildRequestParams('alipay.trade.precreate', $bizContent);

        try {
            $result = $this->request($params);
        } catch (BusinessException $exception) {
            app(GatewayLogService::class)->recordFailure(
                gateway: PaymentGatewayCode::ALIPAY,
                action: 'precreate',
                errorMsg: $exception->getMessage(),
                outTradeNo: $outTradeNo,
                requestData: $bizContent,
                responseData: [],
            );
            throw $exception;
        }

        if (! $notifyUrlMeta['usable']) {
            Log::warning('[支付宝当面付] precreate 未附带异步回调地址，将依赖主动查询', [
                'out_trade_no' => $outTradeNo,
                'notify_url' => $notifyUrlMeta['notify_url'],
                'reason' => $notifyUrlMeta['reason'],
            ]);
        }

        Log::info('[支付宝当面付] precreate 响应', SecretLogData::sanitize([
            'out_trade_no' => $outTradeNo,
            'response' => $result,
        ]));

        $data = $result['alipay_trade_precreate_response'] ?? [];

        if (($data['code'] ?? '') !== '10000') {
            Log::error('[支付宝当面付] 预下单失败', SecretLogData::sanitize(['data' => $data]));
            app(GatewayLogService::class)->recordFailure(
                gateway: PaymentGatewayCode::ALIPAY,
                action: 'precreate',
                errorMsg: $data['sub_msg'] ?? $data['msg'] ?? '预下单失败',
                outTradeNo: $outTradeNo,
                requestData: $bizContent,
                responseData: $data,
            );
            throw new BusinessException('支付宝预下单失败，请稍后重试');
        }

        app(GatewayLogService::class)->recordSuccess(
            gateway: PaymentGatewayCode::ALIPAY,
            action: 'precreate',
            outTradeNo: $outTradeNo,
            requestData: $bizContent,
            responseData: $data,
        );

        return [
            'qr_code' => $data['qr_code'] ?? '',
            'out_trade_no' => $data['out_trade_no'] ?? $outTradeNo,
        ];
    }

    /**
     * 主动查询订单状态
     */
    public function query(string $outTradeNo): array
    {
        $bizContent = ['out_trade_no' => $outTradeNo];
        $params = $this->buildRequestParams('alipay.trade.query', $bizContent);
        $data = $this->verifiedQueryResponse($this->sendRequest($params)->body(), $outTradeNo);

        if (($data['code'] ?? null) !== '10000') {
            // 预创建后的同步窗口内可能短暂查不到交易，允许客户端继续轮询。
            if (($data['code'] ?? null) === '40004'
                && ($data['sub_code'] ?? null) === 'ACQ.TRADE_NOT_EXIST'
                && ($data['trade_status'] ?? '') === '') {
                return [
                    'trade_status' => 'ACQ.TRADE_NOT_EXIST',
                    'trade_no' => '',
                    'out_trade_no' => '',
                    'total_amount' => '0.00',
                    'raw' => $data,
                ];
            }

            throw new BusinessException('支付宝订单查询响应异常，请稍后重试');
        }

        foreach (['trade_status', 'trade_no', 'out_trade_no'] as $field) {
            if (isset($data[$field]) && ! is_string($data[$field])) {
                throw new BusinessException('支付宝订单查询响应异常，请稍后重试');
            }
        }
        $paid = in_array($data['trade_status'] ?? '', ['TRADE_SUCCESS', 'TRADE_FINISHED', 'SUCCESS'], true);
        $amount = $data['total_amount'] ?? ($paid ? '' : '0.00');
        // 金额按十进制文本验收。有小数时须使用字符串，避免 JSON 浮点解码改变精度。
        if ((! is_string($amount) && ! is_int($amount))
            || preg_match('/\A[0-9]+(?:\.[0-9]{1,2})?\z/', (string) $amount) !== 1) {
            throw new BusinessException('支付宝订单查询响应异常，请稍后重试');
        }

        return [
            'trade_status' => $data['trade_status'] ?? '',
            'trade_no' => $data['trade_no'] ?? '',
            // 供应商未返回第三方订单号时保持为空，不能用请求值伪造绑定结果；
            // PaymentService 会因此 fail-closed，避免串单响应被采信。
            'out_trade_no' => $data['out_trade_no'] ?? '',
            'total_amount' => $amount,
            'raw' => $data,
        ];
    }

    /**
     * 交易退款
     */
    public function refund(
        string $outTradeNo,
        float $refundAmount,
        string $refundReason = '',
        ?string $tradeNo = null,
        ?string $outRequestNo = null,
    ): array {
        $bizContent = [
            'out_trade_no' => $outTradeNo,
            'refund_amount' => number_format($refundAmount, 2, '.', ''),
        ];

        if ($tradeNo !== null && trim($tradeNo) !== '') {
            $bizContent['trade_no'] = trim($tradeNo);
        }

        if ($refundReason !== '') {
            $bizContent['refund_reason'] = $refundReason;
        }

        if ($outRequestNo !== null && trim($outRequestNo) !== '') {
            $bizContent['out_request_no'] = trim($outRequestNo);
        }

        $params = $this->buildRequestParams('alipay.trade.refund', $bizContent);

        try {
            $result = $this->request($params);
        } catch (BusinessException $exception) {
            app(GatewayLogService::class)->recordFailure(
                gateway: PaymentGatewayCode::ALIPAY,
                action: 'refund',
                errorMsg: $exception->getMessage(),
                outTradeNo: $outTradeNo,
                requestData: $bizContent,
                responseData: [],
            );
            throw $exception;
        }

        Log::info('[支付宝当面付] refund 响应', SecretLogData::sanitize([
            'out_trade_no' => $outTradeNo,
            'trade_no' => $tradeNo,
            'out_request_no' => $outRequestNo,
            'response' => $result,
        ]));

        $data = $result['alipay_trade_refund_response'] ?? [];

        if (($data['code'] ?? '') !== '10000') {
            Log::error('[支付宝当面付] 退款失败', SecretLogData::sanitize(['data' => $data]));
            app(GatewayLogService::class)->recordFailure(
                gateway: PaymentGatewayCode::ALIPAY,
                action: 'refund',
                errorMsg: $data['sub_msg'] ?? $data['msg'] ?? '退款失败',
                outTradeNo: $outTradeNo,
                requestData: $bizContent,
                responseData: $data,
            );
            throw new BusinessException('支付宝退款失败，请稍后重试');
        }

        app(GatewayLogService::class)->recordSuccess(
            gateway: PaymentGatewayCode::ALIPAY,
            action: 'refund',
            outTradeNo: $outTradeNo,
            tradeNo: $data['trade_no'] ?? $tradeNo,
            requestData: $bizContent,
            responseData: $data,
        );

        return [
            'trade_no' => $data['trade_no'] ?? ($tradeNo ?? ''),
            'out_trade_no' => $data['out_trade_no'] ?? $outTradeNo,
            'refund_fee' => $data['refund_fee'] ?? number_format($refundAmount, 2, '.', ''),
            'fund_change' => $data['fund_change'] ?? '',
            'gmt_refund_pay' => $data['gmt_refund_pay'] ?? '',
            'raw' => $data,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function hasAmbiguousSignedField(array $payload): bool
    {
        foreach ($payload as $key => $value) {
            if (preg_match('/[&=]/', (string) $key) === 1) {
                return true;
            }

            if ($value === null || $value === '') {
                continue;
            }

            if (is_array($value) || is_object($value)) {
                return true;
            }

            if (preg_match('/[&=]/', (string) $value) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * 验证异步通知签名
     */
    public function verifyNotify(array $params): bool
    {
        foreach ($params as $value) {
            if ($value !== null && ! is_scalar($value)) {
                return false;
            }
        }

        $sign = $params['sign'] ?? '';
        // 支付宝通知协议只允许明确声明 RSA2。缺失或未知值必须 fail-closed，
        // 不能让请求方选择 SHA1 等较弱算法。
        $signType = $params['sign_type'] ?? null;
        if (! is_string($signType) || $signType !== 'RSA2') {
            return false;
        }

        unset($params['sign'], $params['sign_type']);

        // 与易支付/GorixPay 同一道防线：验签串是 urldecode(http_build_query()) 拼出来的，
        // 键或值里带 & / = 就能让同一串被重新切分成另一组参数；数组/对象不被签名串覆盖。
        if ($this->hasAmbiguousSignedField($params)) {
            return false;
        }

        // 缺少签名或未配置支付宝公钥时直接判定失败，避免 openssl_verify 抛出 PHP 警告导致 500。
        if (! is_string($sign) || $sign === '' || trim((string) $this->alipayPublicKey) === '') {
            return false;
        }

        $stringToSign = $this->buildSignContent($params);

        $publicKey = "-----BEGIN PUBLIC KEY-----\n"
            .wordwrap($this->alipayPublicKey, 64, "\n", true)
            ."\n-----END PUBLIC KEY-----";

        $publicKeyResource = openssl_pkey_get_public($publicKey);
        if ($publicKeyResource === false) {
            Log::warning('[支付宝回调] 公钥无效，签名验证失败');

            return false;
        }

        $decodedSignature = base64_decode($sign, true);
        if ($decodedSignature === false) {
            return false;
        }

        return openssl_verify($stringToSign, $decodedSignature, $publicKeyResource, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * 发送请求到支付宝网关，自动处理 GBK→UTF-8 转码
     */
    private function request(array $params): array
    {
        $response = $this->sendRequest($params);
        $body = $response->body();
        $result = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $result = json_decode(mb_convert_encoding($body, 'UTF-8', 'GBK'), true);
        }

        if (! is_array($result)) {
            Log::error('[支付宝当面付] 响应解析失败', [
                'http_status' => $response->status(),
                'body_fingerprint' => SecretLogData::fingerprint($body, 'payment-invalid-response'),
            ]);

            return [];
        }

        return $result;
    }

    private function sendRequest(array $params): Response
    {
        // charset 必须放在 URL 查询字符串中，否则支付宝按 GBK 解码 POST body 导致中文签名不一致
        $url = $this->gateway.'?charset='.$this->charset;

        try {
            return $this->buildHttpClient()
                ->withOptions(OutboundEndpointPolicy::httpOptions($url, httpsOnly: true))
                ->post($url, $params);
        } catch (ConnectionException $exception) {
            Log::error('[支付宝当面付] 网关请求失败', [
                'gateway' => $this->gateway,
                'message' => SecretLogData::text($exception->getMessage()),
                'exception' => $exception::class,
            ]);

            throw new BusinessException('支付网关暂时不可用，请稍后重试', 42200, 422);
        }
    }

    /**
     * 整体解析仅验证信封结构并读取签名。业务字段只从验签通过的原始片段解码。
     *
     * @return array<string, mixed>
     */
    private function verifiedQueryResponse(string $body, string $outTradeNo): array
    {
        $isUtf8 = mb_check_encoding($body, 'UTF-8');
        $utf8Body = $isUtf8 ? $body : mb_convert_encoding($body, 'UTF-8', 'GBK');
        if (! $isUtf8 && mb_convert_encoding($utf8Body, 'GBK', 'UTF-8') !== $body) {
            throw new BusinessException('支付宝订单查询响应异常，请稍后重试');
        }

        $envelope = json_decode($utf8Body);
        if (! $envelope instanceof \stdClass) {
            throw new BusinessException('支付宝订单查询响应异常，请稍后重试');
        }

        $sign = $envelope->sign ?? null;
        $segment = $this->extractResponseSegment($utf8Body, 'alipay_trade_query_response');
        if ($segment !== null && is_string($sign)) {
            [$offset, $utf8Segment] = $segment;
            if ($isUtf8) {
                $rawSegment = $utf8Segment;
            } else {
                // GBK 的尾字节可能与 JSON 转义字符相同。按 UTF-8 扫描后映回原始字节边界。
                $rawOffset = strlen(mb_convert_encoding(substr($utf8Body, 0, $offset), 'GBK', 'UTF-8'));
                $rawLength = strlen(mb_convert_encoding($utf8Segment, 'GBK', 'UTF-8'));
                $rawSegment = substr($body, $rawOffset, $rawLength);
            }

            if ($this->verifyQueryResponseSignature($rawSegment, $sign)) {
                $data = json_decode($isUtf8 ? $rawSegment : mb_convert_encoding($rawSegment, 'UTF-8', 'GBK'), true);
                if (is_array($data)) {
                    return $data;
                }
            }
        }

        Log::warning('[支付宝当面付] 主动查询响应验签失败，拒绝入账', [
            'out_trade_no' => $outTradeNo,
            'has_sign' => is_string($sign) && trim($sign) !== '',
        ]);

        throw new BusinessException('支付宝订单查询响应验签失败，请稍后重试');
    }

    private function verifyQueryResponseSignature(string $segment, string $sign): bool
    {
        $signature = base64_decode(trim($sign), true);
        if ($signature === false || $signature === '' || trim($this->alipayPublicKey) === '') {
            return false;
        }

        $publicKey = "-----BEGIN PUBLIC KEY-----\n"
            .wordwrap($this->alipayPublicKey, 64, "\n", true)
            ."\n-----END PUBLIC KEY-----";
        $publicKeyResource = openssl_pkey_get_public($publicKey);
        if ($publicKeyResource === false) {
            return false;
        }

        return openssl_verify(
            $segment,
            $signature,
            $publicKeyResource,
            OPENSSL_ALGO_SHA256
        ) === 1;
    }

    /** @return array{int, string}|null */
    private function extractResponseSegment(string $body, string $node): ?array
    {
        // 逐层检查重复键（含 Unicode 转义同名键），并仅提取根对象的目标节点。
        // json_decode 对重复键取最后值，不能再用 strpos 取首节点验签。
        $stack = [];
        $start = null;
        $segment = null;
        $length = strlen($body);
        for ($index = 0; $index < $length; $index++) {
            $char = $body[$index];
            if ($char === '"') {
                $stringStart = $index++;
                for (; $index < $length; $index++) {
                    if ($body[$index] === '\\') {
                        $index++;
                    } elseif ($body[$index] === '"') {
                        break;
                    }
                }
                $next = $index + 1;
                while ($next < $length && ctype_space($body[$next])) {
                    $next++;
                }
                if (($body[$next] ?? '') !== ':') {
                    continue;
                }
                $key = json_decode(substr($body, $stringStart, $index - $stringStart + 1));
                $depth = count($stack) - 1;
                if (! is_string($key) || $depth < 0 || isset($stack[$depth][$key])) {
                    return null;
                }
                $stack[$depth][$key] = true;
                if ($depth === 0 && $key === $node) {
                    $next++;
                    while ($next < $length && ctype_space($body[$next])) {
                        $next++;
                    }
                    if (($body[$next] ?? '') !== '{') {
                        return null;
                    }
                    $start = $next;
                }
            } elseif ($char === '{' || $char === '[') {
                $stack[] = [];
            } elseif ($char === '}' || $char === ']') {
                if ($start !== null && count($stack) === 2) {
                    $segment = [$start, substr($body, $start, $index - $start + 1)];
                    $start = null;
                }
                array_pop($stack);
            }
        }

        return $segment;
    }

    /**
     * 不设置 verify：项目硬规则要求插件不提供 SSL 与 CA 配置，统一依赖系统 CA
     * （Guzzle 默认 verify=true）。原实现可经插件配置或 config('alipay.ssl_verify') 关闭校验，
     * 而后者在 APP_ENV=local 时默认为 false——支付回调链路上留这条通路风险最高。
     */
    private function buildHttpClient(): PendingRequest
    {
        return Http::asForm()
            ->connectTimeout(10)
            ->timeout(15)
            ->retry(1, 200);
    }

    /**
     * 构建请求公共参数
     */
    private function buildRequestParams(string $method, array $bizContent): array
    {
        $params = [
            'app_id' => $this->appId,
            'method' => $method,
            'format' => 'JSON',
            'charset' => $this->charset,
            'sign_type' => $this->signType,
            'timestamp' => date('Y-m-d H:i:s'),
            'version' => '1.0',
            'biz_content' => json_encode($bizContent, JSON_UNESCAPED_UNICODE),
        ];

        if ($method === 'alipay.trade.precreate') {
            $notifyUrl = $this->resolvePrecreateNotifyUrl();
            if ($notifyUrl !== null) {
                $params['notify_url'] = $notifyUrl;
            }
        }

        $params['sign'] = $this->generateSign($params);

        return $params;
    }

    private function describePrecreateNotifyUrl(): array
    {
        $notifyUrl = trim($this->notifyUrl);

        if ($notifyUrl === '') {
            return [
                'usable' => false,
                'notify_url' => '',
                'reason' => 'empty',
            ];
        }

        $scheme = strtolower((string) parse_url($notifyUrl, PHP_URL_SCHEME));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return [
                'usable' => false,
                'notify_url' => $notifyUrl,
                'reason' => 'unsupported_scheme',
            ];
        }

        $host = strtolower((string) parse_url($notifyUrl, PHP_URL_HOST));
        if ($host === '') {
            return [
                'usable' => false,
                'notify_url' => $notifyUrl,
                'reason' => 'invalid_host',
            ];
        }

        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return [
                'usable' => false,
                'notify_url' => $notifyUrl,
                'reason' => 'loopback_host',
            ];
        }

        if (filter_var($host, FILTER_VALIDATE_IP) && ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return [
                'usable' => false,
                'notify_url' => $notifyUrl,
                'reason' => 'private_or_reserved_ip',
            ];
        }

        return [
            'usable' => true,
            'notify_url' => $notifyUrl,
            'reason' => 'ok',
        ];
    }

    private function resolvePrecreateNotifyUrl(): ?string
    {
        $notifyUrlMeta = $this->describePrecreateNotifyUrl();

        return $notifyUrlMeta['usable'] ? $notifyUrlMeta['notify_url'] : null;
    }

    /**
     * RSA2 签名
     */
    private function generateSign(array $params): string
    {
        $stringToSign = $this->buildSignContent($params);

        // 自动检测 PKCS8 / PKCS1 格式
        $key = $this->privateKey;
        if (str_starts_with($key, 'MIIEv')) {
            $pemKey = "-----BEGIN PRIVATE KEY-----\n"
                .wordwrap($key, 64, "\n", true)
                ."\n-----END PRIVATE KEY-----";
        } else {
            $pemKey = "-----BEGIN RSA PRIVATE KEY-----\n"
                .wordwrap($key, 64, "\n", true)
                ."\n-----END RSA PRIVATE KEY-----";
        }

        $algorithm = $this->signType === 'RSA2' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1;

        openssl_sign($stringToSign, $signature, $pemKey, $algorithm);

        return base64_encode($signature);
    }

    private function buildSignContent(array $params): string
    {
        ksort($params);
        $pairs = [];
        foreach ($params as $key => $value) {
            if ($value !== null && $value !== '') {
                $pairs[] = $key.'='.(is_bool($value) ? (int) $value : $value);
            }
        }

        return implode('&', $pairs);
    }
}
