<?php

declare(strict_types=1);

namespace Tests\Feature\Order;

use App\Constants\CouponStatus;
use App\Constants\InvoiceStatus;
use App\Constants\UserCouponStatus;
use App\Exceptions\BusinessException;
use App\Jobs\SyncInvoiceCouponUsageJob;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductDiscountGroup;
use App\Models\User;
use App\Models\UserCoupon;
use App\Services\Finance\AgentDiscountService;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\CouponService;
use App\Services\Site\SiteProductQuoteService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CheckoutWithCouponTest extends TestCase
{
    use DatabaseTransactions;

    public function test_quote_and_checkout_enforce_cost_after_the_coupon_and_preserve_coupon_and_stock(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $user = User::query()->create(['email' => "cost-{$suffix}@example.test", 'password' => 'fixture', 'status' => 1]);
        $group = ProductDiscountGroup::query()->create([
            'name' => "cost-{$suffix}", 'code' => "cost-{$suffix}", 'status' => 1,
            'cost_rate' => '70.00', 'min_discount_rate' => '0.00',
        ]);
        $product = Product::query()->create([
            'name' => "cost-{$suffix}", 'product_type' => 'vps', 'product_discount_group_id' => $group->id,
            'pricing' => ['monthly' => '100.00'], 'stock' => 3, 'status' => 1, 'auto_setup' => 0,
        ]);
        $coupon = Coupon::query()->create([
            'name' => "cost-{$suffix}", 'code' => "cost-{$suffix}", 'status' => CouponStatus::ACTIVE,
            'distribution_type' => 'public', 'discount_scope' => 'first_month', 'discount_type' => 'fixed', 'discount_value' => '30.00',
            'starts_at' => now()->subHour(), 'expires_at' => now()->addDay(),
        ]);
        $owned = UserCoupon::query()->create([
            'coupon_id' => $coupon->id, 'user_id' => $user->id, 'receive_type' => 'claim', 'status' => UserCouponStatus::OWNED,
            'claimed_at' => now(),
        ]);
        $quotes = app(SiteProductQuoteService::class);
        $selection = ['product_id' => $product->id, 'billing_cycle' => 'monthly', 'user_coupon_id' => $owned->id];
        $quote = $quotes->quoteForUser($product, $selection, $user);
        $this->assertSame('70.00', $quote['total_amount']);

        $group->forceFill(['cost_rate' => '70.01'])->save();
        $product->refresh();
        app()->forgetInstance(AgentDiscountService::class);
        foreach ([
            fn () => app(SiteProductQuoteService::class)->quoteForUser($product, $selection, $user),
            fn () => app(CheckoutService::class)->create($user->id, $selection + ['quote_token' => $quote['quote_token']], ['idempotency_key' => $suffix]),
        ] as $operation) {
            try {
                $operation();
                $this->fail('优惠后低于成本一分的请求应被拦截');
            } catch (BusinessException $exception) {
                $this->assertSame('当前优惠无法与此商品价格叠加', $exception->getMessage());
            }
        }
        $this->assertSame(UserCouponStatus::OWNED, (int) $owned->fresh()->status);
        $this->assertSame(3, (int) $product->fresh()->stock);
        $this->assertSame(0, Invoice::query()->where('user_id', $user->id)->count());
        $this->assertSame(0.0, CheckoutService::payableAmount(100.0, 100.0, 0.0));
    }

    public function test_invoice_coupon_sync_after_response_dispatches_coupon_queue_job(): void
    {
        Queue::fake();
        [, , $invoice] = $this->createInvoiceCouponFixture();

        app(CouponService::class)->syncInvoiceCouponUsageAfterResponse($invoice);

        Queue::assertPushedOn('coupon', SyncInvoiceCouponUsageJob::class);
    }

    public function test_sync_invoice_coupon_usage_job_updates_coupon_state(): void
    {
        [$coupon, $userCoupon, $invoice] = $this->createInvoiceCouponFixture();

        (new SyncInvoiceCouponUsageJob((int) $invoice->id))->handle(app(CouponService::class));

        $this->assertSame(1, (int) $coupon->fresh()->used_count);
        $this->assertSame(UserCouponStatus::USED, (int) $userCoupon->fresh()->status);
    }

    /**
     * @return array{0: Coupon, 1: UserCoupon, 2: Invoice}
     */
    private function createInvoiceCouponFixture(): array
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'checkout-coupon-'.$suffix.'@example.com',
            'password' => 'secret123',
            'phone' => '134'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);

        $coupon = Coupon::query()->create([
            'name' => 'Checkout Coupon '.$suffix,
            'code' => 'CHK'.strtoupper($suffix),
            'distribution_type' => 'public',
            'discount_scope' => 'first_month',
            'discount_type' => 'fixed',
            'discount_value' => '5.00',
            'min_amount' => '0.00',
            'used_count' => 0,
            'status' => CouponStatus::ACTIVE,
            'starts_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ]);

        $userCoupon = UserCoupon::query()->create([
            'coupon_id' => (int) $coupon->id,
            'user_id' => (int) $user->id,
            'receive_type' => 'claim',
            'status' => UserCouponStatus::OWNED,
            'claimed_at' => now(),
            'reserved_until' => now()->addMinutes(10),
        ]);

        $invoice = Invoice::query()->create([
            'invoice_no' => 'CHKINV'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'type' => 'normal',
            'coupon_id' => (int) $coupon->id,
            'user_coupon_id' => (int) $userCoupon->id,
            'coupon_code' => (string) $coupon->code,
            'amount' => '15.00',
            'discount' => '5.00',
            'paid_amount' => '15.00',
            'status' => InvoiceStatus::PAID,
            'paid_at' => now(),
            'due_date' => now()->addDay(),
        ]);

        return [$coupon, $userCoupon, $invoice];
    }
}
