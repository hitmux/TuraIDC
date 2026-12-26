<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\DatabaseSchema;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use ReflectionProperty;
use Tests\TestCase;

final class DatabaseSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DatabaseSchema::resetCache();
    }

    protected function tearDown(): void
    {
        DatabaseSchema::resetCache();
        Mockery::close();
        parent::tearDown();
    }

    public function test_positive_result_is_cached_permanently_within_process(): void
    {
        Schema::shouldReceive('hasTable')
            ->once()
            ->with('existing_table')
            ->andReturn(true);

        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDatabaseName')->andReturn('idc_unit_test');
        $connection->shouldReceive('getName')->andReturn('mysql');
        DB::shouldReceive('connection')->andReturn($connection);

        self::assertTrue(DatabaseSchema::hasTable('existing_table'));
        self::assertTrue(DatabaseSchema::hasTable('existing_table'));

        // 验证内部缓存值严格为 bool true（无过期时间戳）
        $prop = new ReflectionProperty(DatabaseSchema::class, 'objectExists');
        /** @var array<string, true|float> $cache */
        $cache = $prop->getValue();
        self::assertSame(true, $cache['mysql:idc_unit_test:table:existing_table'] ?? null);
    }

    public function test_negative_result_expires_after_ttl_and_reprobes(): void
    {
        Schema::shouldReceive('hasTable')
            ->twice()
            ->with('missing_then_created')
            ->andReturn(false, true);

        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDatabaseName')->andReturn('idc_unit_test');
        $connection->shouldReceive('getName')->andReturn('mysql');
        DB::shouldReceive('connection')->andReturn($connection);

        // 首次探测返回 false 并写入 5s 负缓存
        self::assertFalse(DatabaseSchema::hasTable('missing_then_created'));
        // TTL 内再次调用命中负缓存，不再穿透 Schema::hasTable
        self::assertFalse(DatabaseSchema::hasTable('missing_then_created'));

        // 校验负缓存过期时间约为当前时间 + 5s
        $prop = new ReflectionProperty(DatabaseSchema::class, 'objectExists');
        /** @var array<string, true|float> $cache */
        $cache = $prop->getValue();
        $key = 'mysql:idc_unit_test:table:missing_then_created';
        self::assertIsFloat($cache[$key] ?? null);
        self::assertGreaterThan(microtime(true), $cache[$key]);
        self::assertLessThanOrEqual(microtime(true) + 6.0, $cache[$key]);

        // 模拟 TTL 过期后重新探测，此时表已创建并转为永久 true 缓存
        $cache[$key] = microtime(true) - 0.1;
        $prop->setValue(null, $cache);

        self::assertTrue(DatabaseSchema::hasTable('missing_then_created'));
        $updated = $prop->getValue();
        self::assertSame(true, $updated[$key] ?? null);
    }
}
