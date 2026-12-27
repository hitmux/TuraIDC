<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\PaymentStatus;
use App\Constants\ServiceStatus;
use App\Enums\InvoiceStatusEnum;
use App\Enums\OrderStatusEnum;
use App\Enums\PaymentStatusEnum;
use App\Enums\ServiceStatusEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;

/**
 * 核心领域状态机枚举契约测试：对齐旧常量值、状态标签、跃迁规则与兼容解析边界。
 */
final class DomainStatusEnumsTest extends TestCase
{
    public function test_order_status_enum_aligns_with_legacy_constants_and_labels(): void
    {
        $constants = (new ReflectionClass(OrderStatus::class))->getConstants();
        $expected = [
            OrderStatus::PENDING => OrderStatusEnum::Pending,
            OrderStatus::PAID => OrderStatusEnum::Paid,
            OrderStatus::PROCESSING => OrderStatusEnum::Processing,
            OrderStatus::COMPLETED => OrderStatusEnum::Completed,
            OrderStatus::CANCELLED => OrderStatusEnum::Cancelled,
            OrderStatus::REFUNDED => OrderStatusEnum::Refunded,
        ];

        $this->assertCount(count($constants), OrderStatusEnum::cases());
        foreach ($expected as $legacyValue => $enumCase) {
            $this->assertSame($legacyValue, $enumCase->value);
            $this->assertSame(OrderStatus::$labels[$legacyValue], $enumCase->label());
        }
    }

    public function test_invoice_status_enum_aligns_with_legacy_constants_and_labels(): void
    {
        $constants = (new ReflectionClass(InvoiceStatus::class))->getConstants();
        $expected = [
            InvoiceStatus::UNPAID => InvoiceStatusEnum::Unpaid,
            InvoiceStatus::PAID => InvoiceStatusEnum::Paid,
            InvoiceStatus::CANCELLED => InvoiceStatusEnum::Cancelled,
            InvoiceStatus::OVERDUE => InvoiceStatusEnum::Overdue,
            InvoiceStatus::REFUNDED => InvoiceStatusEnum::Refunded,
            InvoiceStatus::PARTIALLY_REFUNDED => InvoiceStatusEnum::PartiallyRefunded,
        ];

        $this->assertCount(count($constants), InvoiceStatusEnum::cases());
        $this->assertNull(InvoiceStatusEnum::tryFrom(4));
        foreach ($expected as $legacyValue => $enumCase) {
            $this->assertSame($legacyValue, $enumCase->value);
            $this->assertSame(InvoiceStatus::$labels[$legacyValue], $enumCase->label());
        }
    }

    public function test_payment_status_enum_aligns_with_legacy_constants_and_labels(): void
    {
        $constants = (new ReflectionClass(PaymentStatus::class))->getConstants();
        $expected = [
            PaymentStatus::PENDING => PaymentStatusEnum::Pending,
            PaymentStatus::SUCCESS => PaymentStatusEnum::Success,
            PaymentStatus::FAILED => PaymentStatusEnum::Failed,
            PaymentStatus::REFUNDED => PaymentStatusEnum::Refunded,
            PaymentStatus::CANCELLED => PaymentStatusEnum::Cancelled,
        ];

        $this->assertCount(count($constants), PaymentStatusEnum::cases());
        foreach ($expected as $legacyValue => $enumCase) {
            $this->assertSame($legacyValue, $enumCase->value);
            $this->assertSame(PaymentStatus::$labels[$legacyValue], $enumCase->label());
        }
    }

    public function test_service_status_enum_aligns_with_legacy_constants_and_labels(): void
    {
        $constants = (new ReflectionClass(ServiceStatus::class))->getConstants();
        $expected = [
            ServiceStatus::PENDING => ServiceStatusEnum::Pending,
            ServiceStatus::ACTIVE => ServiceStatusEnum::Active,
            ServiceStatus::SUSPENDED => ServiceStatusEnum::Suspended,
            ServiceStatus::EXPIRED => ServiceStatusEnum::Expired,
            ServiceStatus::CANCELLED => ServiceStatusEnum::Cancelled,
        ];

        $this->assertCount(count($constants), ServiceStatusEnum::cases());
        foreach ($expected as $legacyValue => $enumCase) {
            $this->assertSame($legacyValue, $enumCase->value);
            $this->assertSame(ServiceStatus::$labels[$legacyValue], $enumCase->label());
        }
    }

    public function test_order_status_predicates_and_transitions(): void
    {
        $this->assertFalse(OrderStatusEnum::Pending->isFinal());
        $this->assertFalse(OrderStatusEnum::Paid->isFinal());
        $this->assertFalse(OrderStatusEnum::Processing->isFinal());
        $this->assertTrue(OrderStatusEnum::Completed->isFinal());
        $this->assertTrue(OrderStatusEnum::Cancelled->isFinal());
        $this->assertTrue(OrderStatusEnum::Refunded->isFinal());

        $this->assertTrue(OrderStatusEnum::Pending->canTransitionTo(OrderStatusEnum::Paid));
        $this->assertTrue(OrderStatusEnum::Pending->canTransitionTo(OrderStatusEnum::Cancelled));
        $this->assertTrue(OrderStatusEnum::Paid->canTransitionTo(OrderStatusEnum::Processing));
        $this->assertTrue(OrderStatusEnum::Paid->canTransitionTo(OrderStatusEnum::Completed));
        $this->assertTrue(OrderStatusEnum::Paid->canTransitionTo(OrderStatusEnum::Refunded));
        $this->assertTrue(OrderStatusEnum::Processing->canTransitionTo(OrderStatusEnum::Completed));
        $this->assertTrue(OrderStatusEnum::Processing->canTransitionTo(OrderStatusEnum::Refunded));
        $this->assertTrue(OrderStatusEnum::Completed->canTransitionTo(OrderStatusEnum::Refunded));

        // 禁止自迁移、逆向迁移及终态迁出
        foreach (OrderStatusEnum::cases() as $status) {
            $this->assertFalse($status->canTransitionTo($status));
            $this->assertFalse(OrderStatusEnum::Cancelled->canTransitionTo($status));
            $this->assertFalse(OrderStatusEnum::Refunded->canTransitionTo($status));
        }

        $this->assertFalse(OrderStatusEnum::Pending->canTransitionTo(OrderStatusEnum::Completed));
        $this->assertFalse(OrderStatusEnum::Pending->canTransitionTo(OrderStatusEnum::Refunded));
        $this->assertFalse(OrderStatusEnum::Paid->canTransitionTo(OrderStatusEnum::Pending));
        $this->assertFalse(OrderStatusEnum::Completed->canTransitionTo(OrderStatusEnum::Cancelled));
    }

    public function test_invoice_status_predicates_and_transitions(): void
    {
        $this->assertTrue(InvoiceStatusEnum::Paid->isPaid());
        $this->assertFalse(InvoiceStatusEnum::Unpaid->isPaid());
        $this->assertFalse(InvoiceStatusEnum::PartiallyRefunded->isPaid());

        $this->assertTrue(InvoiceStatusEnum::Refunded->isRefunded());
        $this->assertTrue(InvoiceStatusEnum::PartiallyRefunded->isRefunded());
        $this->assertFalse(InvoiceStatusEnum::Paid->isRefunded());
        $this->assertFalse(InvoiceStatusEnum::Unpaid->isRefunded());
        $this->assertFalse(InvoiceStatusEnum::Cancelled->isRefunded());
        $this->assertFalse(InvoiceStatusEnum::Overdue->isRefunded());

        $this->assertTrue(InvoiceStatusEnum::Unpaid->canTransitionTo(InvoiceStatusEnum::Paid));
        $this->assertTrue(InvoiceStatusEnum::Unpaid->canTransitionTo(InvoiceStatusEnum::Overdue));
        $this->assertTrue(InvoiceStatusEnum::Unpaid->canTransitionTo(InvoiceStatusEnum::Cancelled));
        $this->assertTrue(InvoiceStatusEnum::Overdue->canTransitionTo(InvoiceStatusEnum::Paid));
        $this->assertTrue(InvoiceStatusEnum::Overdue->canTransitionTo(InvoiceStatusEnum::Cancelled));
        $this->assertTrue(InvoiceStatusEnum::Paid->canTransitionTo(InvoiceStatusEnum::PartiallyRefunded));
        $this->assertTrue(InvoiceStatusEnum::Paid->canTransitionTo(InvoiceStatusEnum::Refunded));
        $this->assertTrue(InvoiceStatusEnum::PartiallyRefunded->canTransitionTo(InvoiceStatusEnum::Refunded));

        foreach (InvoiceStatusEnum::cases() as $status) {
            $this->assertFalse($status->canTransitionTo($status));
            $this->assertFalse(InvoiceStatusEnum::Cancelled->canTransitionTo($status));
            $this->assertFalse(InvoiceStatusEnum::Refunded->canTransitionTo($status));
        }

        $this->assertFalse(InvoiceStatusEnum::Unpaid->canTransitionTo(InvoiceStatusEnum::Refunded));
        $this->assertFalse(InvoiceStatusEnum::Paid->canTransitionTo(InvoiceStatusEnum::Cancelled));
        $this->assertFalse(InvoiceStatusEnum::PartiallyRefunded->canTransitionTo(InvoiceStatusEnum::Paid));
    }

    public function test_payment_status_predicates_and_transitions(): void
    {
        $this->assertFalse(PaymentStatusEnum::Pending->isTerminal());
        $this->assertFalse(PaymentStatusEnum::Success->isTerminal());
        $this->assertTrue(PaymentStatusEnum::Failed->isTerminal());
        $this->assertTrue(PaymentStatusEnum::Refunded->isTerminal());
        $this->assertTrue(PaymentStatusEnum::Cancelled->isTerminal());

        $this->assertTrue(PaymentStatusEnum::Pending->canTransitionTo(PaymentStatusEnum::Success));
        $this->assertTrue(PaymentStatusEnum::Pending->canTransitionTo(PaymentStatusEnum::Failed));
        $this->assertTrue(PaymentStatusEnum::Pending->canTransitionTo(PaymentStatusEnum::Cancelled));
        $this->assertTrue(PaymentStatusEnum::Success->canTransitionTo(PaymentStatusEnum::Refunded));

        foreach (PaymentStatusEnum::cases() as $status) {
            $this->assertFalse($status->canTransitionTo($status));
            $this->assertFalse(PaymentStatusEnum::Failed->canTransitionTo($status));
            $this->assertFalse(PaymentStatusEnum::Refunded->canTransitionTo($status));
            $this->assertFalse(PaymentStatusEnum::Cancelled->canTransitionTo($status));
        }

        $this->assertFalse(PaymentStatusEnum::Pending->canTransitionTo(PaymentStatusEnum::Refunded));
        $this->assertFalse(PaymentStatusEnum::Success->canTransitionTo(PaymentStatusEnum::Failed));
        $this->assertFalse(PaymentStatusEnum::Success->canTransitionTo(PaymentStatusEnum::Cancelled));
    }

    public function test_service_status_predicates_and_transitions(): void
    {
        $this->assertTrue(ServiceStatusEnum::Active->isConsoleAccessible());
        $this->assertFalse(ServiceStatusEnum::Pending->isConsoleAccessible());
        $this->assertFalse(ServiceStatusEnum::Suspended->isConsoleAccessible());
        $this->assertFalse(ServiceStatusEnum::Expired->isConsoleAccessible());
        $this->assertFalse(ServiceStatusEnum::Cancelled->isConsoleAccessible());

        $this->assertTrue(ServiceStatusEnum::Pending->canTransitionTo(ServiceStatusEnum::Active));
        $this->assertTrue(ServiceStatusEnum::Pending->canTransitionTo(ServiceStatusEnum::Cancelled));
        $this->assertTrue(ServiceStatusEnum::Active->canTransitionTo(ServiceStatusEnum::Suspended));
        $this->assertTrue(ServiceStatusEnum::Active->canTransitionTo(ServiceStatusEnum::Expired));
        $this->assertTrue(ServiceStatusEnum::Active->canTransitionTo(ServiceStatusEnum::Cancelled));
        $this->assertTrue(ServiceStatusEnum::Suspended->canTransitionTo(ServiceStatusEnum::Active));
        $this->assertTrue(ServiceStatusEnum::Suspended->canTransitionTo(ServiceStatusEnum::Expired));
        $this->assertTrue(ServiceStatusEnum::Suspended->canTransitionTo(ServiceStatusEnum::Cancelled));
        $this->assertTrue(ServiceStatusEnum::Expired->canTransitionTo(ServiceStatusEnum::Active));
        $this->assertTrue(ServiceStatusEnum::Expired->canTransitionTo(ServiceStatusEnum::Suspended));
        $this->assertTrue(ServiceStatusEnum::Expired->canTransitionTo(ServiceStatusEnum::Cancelled));

        foreach (ServiceStatusEnum::cases() as $status) {
            $this->assertFalse($status->canTransitionTo($status));
            $this->assertFalse(ServiceStatusEnum::Cancelled->canTransitionTo($status));
        }

        $this->assertFalse(ServiceStatusEnum::Pending->canTransitionTo(ServiceStatusEnum::Suspended));
        $this->assertFalse(ServiceStatusEnum::Pending->canTransitionTo(ServiceStatusEnum::Expired));
        $this->assertFalse(ServiceStatusEnum::Active->canTransitionTo(ServiceStatusEnum::Pending));
    }

    public function test_try_from_legacy_accepts_enums_ints_digit_strings_and_canonical_names(): void
    {
        $this->assertSame(OrderStatusEnum::Paid, OrderStatusEnum::tryFromLegacy(OrderStatusEnum::Paid));
        $this->assertSame(OrderStatusEnum::Processing, OrderStatusEnum::tryFromLegacy(2));
        $this->assertSame(OrderStatusEnum::Completed, OrderStatusEnum::tryFromLegacy(' 3 '));
        $this->assertSame(OrderStatusEnum::Cancelled, OrderStatusEnum::tryFromLegacy('CANCELED'));

        $this->assertSame(InvoiceStatusEnum::Unpaid, InvoiceStatusEnum::tryFromLegacy('0'));
        $this->assertSame(InvoiceStatusEnum::PartiallyRefunded, InvoiceStatusEnum::tryFromLegacy('partially_refunded'));
        $this->assertSame(InvoiceStatusEnum::PartiallyRefunded, InvoiceStatusEnum::tryFromLegacy('partially-refunded'));
        $this->assertNull(InvoiceStatusEnum::tryFromLegacy('4'));

        $this->assertSame(PaymentStatusEnum::Success, PaymentStatusEnum::tryFromLegacy('SUCCESS'));
        $this->assertSame(PaymentStatusEnum::Cancelled, PaymentStatusEnum::tryFromLegacy(' 4 '));

        $this->assertSame(ServiceStatusEnum::Active, ServiceStatusEnum::tryFromLegacy('active'));
        $this->assertSame(ServiceStatusEnum::Suspended, ServiceStatusEnum::tryFromLegacy('2'));
        $this->assertSame(ServiceStatusEnum::Cancelled, ServiceStatusEnum::tryFromLegacy('canceled'));
    }

    #[DataProvider('invalidLegacyValuesProvider')]
    public function test_try_from_legacy_rejects_invalid_values(mixed $invalidValue): void
    {
        $this->assertNull(OrderStatusEnum::tryFromLegacy($invalidValue));
        $this->assertNull(InvoiceStatusEnum::tryFromLegacy($invalidValue));
        $this->assertNull(PaymentStatusEnum::tryFromLegacy($invalidValue));
        $this->assertNull(ServiceStatusEnum::tryFromLegacy($invalidValue));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidLegacyValuesProvider(): array
    {
        return [
            'null' => [null],
            'bool true' => [true],
            'bool false' => [false],
            'float zero' => [0.0],
            'float decimal' => [1.5],
            'empty string' => [''],
            'whitespace string' => ['   '],
            'negative int' => [-1],
            'negative digit string' => ['-1'],
            'out of range int' => [99],
            'out of range digit string' => ['99'],
            'decimal string' => ['1.0'],
            'mixed string' => ['1abc'],
            'unknown label' => ['unknown_status'],
            'array' => [[1]],
            'object' => [new stdClass],
        ];
    }
}
