<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\UpstreamStockCache;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Mockery;
use RuntimeException;
use Tests\TestCase;

final class UpstreamStockCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.stores.redis_volatile.driver' => 'array']);
        Cache::purge('redis_volatile');
    }

    public function test_parallel_refreshes_for_the_same_normalized_batch_share_one_upstream_call(): void
    {
        $cache = app(UpstreamStockCache::class);
        $cache->remember(10, [11, 12], static fn (): array => [11 => 8, 12 => 3]);
        $this->travel(UpstreamStockCache::FRESH_TTL_SECONDS + 1)->seconds();

        $overlapping = null;
        $browse = null;
        $duplicateQueries = 0;
        $result = $cache->remember(10, [12, '11', 12], function (array $ids) use ($cache, &$overlapping, &$browse, &$duplicateQueries): array {
            $overlapping = $cache->remember(10, $ids, static function () use (&$duplicateQueries): array {
                $duplicateQueries++;

                return [11 => 1, 12 => 1];
            });
            $browse = $cache->read(10, $ids);

            return [11 => 5, 12 => 0];
        });

        $this->assertSame(0, $duplicateQueries);
        $this->assertSame(UpstreamStockCache::SOURCE_BACKOFF, $overlapping['source']);
        $this->assertSame([11 => 8, 12 => 3], $overlapping['stocks']);
        $this->assertSame(UpstreamStockCache::SOURCE_STALE, $browse['source']);
        $this->assertSame(UpstreamStockCache::SOURCE_FETCHED, $result['source']);
        $this->assertSame([11 => 5, 12 => 0], $cache->read(10, [11, 12])['stocks']);

        $this->travel(UpstreamStockCache::FRESH_TTL_SECONDS + 1)->seconds();
        $this->assertSame(UpstreamStockCache::SOURCE_FETCHED, $cache->remember(10, [12, 11], static fn (): array => [11 => 6, 12 => 0])['source']);
    }

    public function test_checkout_uses_its_own_upstream_fetch_even_with_fresh_stock_and_an_active_refresh_lock(): void
    {
        $cache = app(UpstreamStockCache::class);
        $cache->remember(10, [11], static fn (): array => [11 => 8]);
        $lock = Cache::store('redis_volatile')->lock('upstream_stock:v2:fetch_lock:10:'.sha1('11'), 60);
        $this->assertTrue($lock->get());

        try {
            $checked = $cache->remember(10, [11], static fn (): array => [11 => 0], requireFreshFetch: true);
            $this->assertSame(UpstreamStockCache::SOURCE_FETCHED, $checked['source']);
            $this->assertSame([11 => 0], $checked['stocks']);

            $failure = new RuntimeException('supplier unavailable');
            $failed = $cache->remember(10, [11], static fn (): never => throw $failure, requireFreshFetch: true);
            $this->assertSame($failure, $failed['error']);
            $this->assertSame(UpstreamStockCache::SOURCE_BACKOFF, $cache->remember(
                10,
                [11],
                static fn (): array => [11 => 3],
                requireFreshFetch: true
            )['source']);
        } finally {
            $lock->release();
        }
    }

    public function test_a_refresh_that_lost_its_lock_cannot_publish_over_a_newer_result(): void
    {
        $cache = app(UpstreamStockCache::class);
        $new = null;

        $old = $cache->remember(10, [11], function () use ($cache, &$new): array {
            $this->travel(15)->minutes();
            $new = $cache->remember(10, [11], static fn (): array => [11 => 9]);

            return [11 => 2];
        });

        $this->assertSame(UpstreamStockCache::SOURCE_FETCHED, $new['source']);
        $this->assertSame(UpstreamStockCache::SOURCE_BACKOFF, $old['source']);
        $this->assertSame([11 => 9], $cache->read(10, [11])['stocks']);
    }

    public function test_a_cache_failure_skips_further_cache_calls_and_only_checkout_still_fetches(): void
    {
        $store = Mockery::mock(Repository::class);
        $store->shouldReceive('get')->once()->andThrow(new RuntimeException('cache unavailable'));
        Cache::shouldReceive('store')->with('redis_volatile')->once()->andReturn($store);

        $cache = app(UpstreamStockCache::class);
        $calls = 0;
        $fetch = static function () use (&$calls): array {
            $calls++;

            return [11 => 0];
        };

        $this->assertSame(UpstreamStockCache::SOURCE_BACKOFF, $cache->remember(10, [11], $fetch)['source']);
        $this->assertSame(UpstreamStockCache::SOURCE_EMPTY, $cache->read(10, [11])['source']);
        $this->assertFalse($cache->refreshRequestDue(10));
        $this->assertFalse($cache->claimRefreshRequest(10));
        $this->assertSame(0, $calls);
        $this->assertSame([11 => 0], app(UpstreamStockCache::class)->remember(10, [11], $fetch, requireFreshFetch: true)['stocks']);
        $this->assertSame(1, $calls);
    }
}
