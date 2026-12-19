<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\ServiceStatus;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\Mail\MailDeliveryClassifier;
use App\Services\Mail\MailDeliveryException;
use App\Services\Provisioning\ServiceDeliveryNotification;
use App\Services\System\NotificationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery;
use Tests\TestCase;

class ServiceDeliveryNotificationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_email_accepted_by_transport_is_sent_once_across_jobs(): void
    {
        $invoice = $this->createPendingDelivery();
        $mailer = Mockery::mock(NotificationService::class);
        $mailer->shouldReceive('isEmailEnabled')->once()->andReturnTrue();
        $mailer->shouldReceive('sendTemplateEmail')
            ->once()
            ->with($invoice->user->email, NotificationService::TEMPLATE_SERVICE_ACTIVATED, Mockery::type('array'), 'service-delivery:'.$invoice->id);
        $service = new ServiceDeliveryNotification($mailer);

        $service->send($invoice->id);
        $service->send($invoice->id);

        $this->assertSame('sent', $this->deliveryState($invoice));
    }

    public function test_uncertain_smtp_response_preserves_attempt_and_stops_repeated_delivery(): void
    {
        $invoice = $this->createPendingDelivery();
        $mailer = Mockery::mock(NotificationService::class);
        $mailer->shouldReceive('isEmailEnabled')->once()->andReturnTrue();
        $mailer->shouldReceive('sendTemplateEmail')->once()->andThrow(
            MailDeliveryException::transient('合成 SMTP 响应丢失', MailDeliveryClassifier::REASON_TRANSPORT_ERROR)
        );
        $service = new ServiceDeliveryNotification($mailer);

        try {
            $service->send($invoice->id);
            $this->fail('传输失败必须在队列留痕');
        } catch (MailDeliveryException $exception) {
            $this->assertSame(MailDeliveryClassifier::REASON_TRANSPORT_ERROR, $exception->failureReason);
        }
        $this->assertSame('uncertain', $this->deliveryState($invoice));
        $service->send($invoice->id);
        $this->assertSame('uncertain', $this->deliveryState($invoice));
    }

    public function test_recovery_closes_acknowledged_attempt_and_keeps_unconfirmed_attempt_from_resending(): void
    {
        $sent = $this->createPendingDelivery();
        $unknown = $this->createPendingDelivery();
        foreach ([$sent, $unknown] as $invoice) {
            $snapshot = $invoice->config_snapshot;
            $snapshot[ServiceDeliveryNotification::SNAPSHOT_KEY]['status'] = 'attempting';
            $snapshot[ServiceDeliveryNotification::SNAPSHOT_KEY]['updated_at'] = now()->subMinutes(10)->toDateTimeString();
            $invoice->forceFill(['config_snapshot' => $snapshot])->save();
        }
        $mailer = Mockery::mock(NotificationService::class);
        $mailer->shouldReceive('hasAcknowledgedEmailDelivery')->with('service-delivery:'.$sent->id, NotificationService::TEMPLATE_SERVICE_ACTIVATED)->once()->andReturnTrue();
        $mailer->shouldReceive('hasAcknowledgedEmailDelivery')->with('service-delivery:'.$unknown->id, NotificationService::TEMPLATE_SERVICE_ACTIVATED)->once()->andReturnFalse();
        $mailer->shouldNotReceive('sendTemplateEmail');

        $service = new ServiceDeliveryNotification($mailer);
        $service->recoverPending();
        $service->send($sent->id);
        $service->send($unknown->id);
        $this->assertSame('sent', $this->deliveryState($sent));
        $this->assertSame('uncertain', $this->deliveryState($unknown));
    }

    private function createPendingDelivery(): Invoice
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'nickname' => '交付回归',
            'email' => "delivery-{$suffix}@example.test",
            'password' => bin2hex(random_bytes(10)),
            'status' => 1,
        ]);
        $product = Product::query()->create([
            'name' => '回归商品',
            'product_type' => 'server',
            'pricing' => ['monthly' => '12.34'],
            'status' => 1,
        ]);
        $service = Service::query()->create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'name' => '回归服务',
            'billing_cycle' => 'monthly',
            'amount' => '12.34',
            'status' => ServiceStatus::ACTIVE,
        ]);

        return Invoice::query()->create([
            'invoice_no' => 'DELIVERY-'.$suffix,
            'user_id' => $user->id,
            'service_id' => $service->id,
            'product_id' => $product->id,
            'type' => 'new',
            'amount' => '12.34',
            'paid_amount' => '12.34',
            'status' => InvoiceStatus::PAID,
            'config_snapshot' => [ServiceDeliveryNotification::SNAPSHOT_KEY => [
                'event' => 'activation',
                'service_id' => $service->id,
                'expires_at' => '2026-12-31 00:00:00',
                'status' => 'pending',
            ]],
        ]);
    }

    private function deliveryState(Invoice $invoice): string
    {
        return (string) data_get($invoice->refresh()->config_snapshot, ServiceDeliveryNotification::SNAPSHOT_KEY.'.status');
    }
}
