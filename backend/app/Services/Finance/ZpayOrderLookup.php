<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Constants\PaymentGatewayCode;
use App\Exceptions\BusinessException;
use App\Models\IntegrationPlugin;
use App\Models\Payment;
use App\Services\Integrations\Plugins\PluginConfigRepository;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use TuraIDC\Plugins\Gateways\Epay\Lib\EpayClient;

final readonly class ZpayOrderLookup
{
    public function __construct(
        private PluginScanner $scanner,
        private PluginFileLoader $loader,
        private PluginConfigRepository $config,
    ) {}

    /**
     * @return array{status: 'paid'|'unpaid', trade_no: ?string, amount: string}
     */
    public function lookup(string $paymentNo): array
    {
        $payment = Payment::query()->where('payment_no', $paymentNo)->firstOrFail();
        if ($payment->gatewayKey() !== PaymentGatewayCode::EPAY) {
            throw new BusinessException('该支付记录不属于易支付网关');
        }

        $plugin = IntegrationPlugin::query()
            ->where('domain', 'payment')
            ->where('slug', PaymentGatewayCode::EPAY)
            ->where('plugin_key', PaymentGatewayCode::EPAY)
            ->first();
        if ($plugin === null || ($payment->plugin_id !== null && (int) $payment->plugin_id !== (int) $plugin->id)) {
            throw new BusinessException('找不到该支付记录的 Zpay 商户配置');
        }

        $this->loader->ensureLoaded($this->scanner->requireManifest('payment', PaymentGatewayCode::EPAY));
        $client = new EpayClient($this->config->resolvedConfig($plugin));

        return $client->lookupZpayOrder(
            (string) $payment->payment_no,
            (string) $payment->amount,
            $payment->trade_no ?: null,
        );
    }
}
