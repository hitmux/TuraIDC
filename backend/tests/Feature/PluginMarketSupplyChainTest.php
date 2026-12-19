<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Services\Integrations\Plugins\IntegrationPluginService;
use App\Services\Integrations\Plugins\PluginMarketService;
use App\Services\Integrations\Plugins\SlhDsaSha2128f;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use ReflectionClass;
use Tests\TestCase;

/**
 * 插件市场供应链边界：来源、清单解析和包摘要都必须在执行插件代码前完成。
 */
class PluginMarketSupplyChainTest extends TestCase
{
    /** @var array{public_key: string, secret_key: string}|null */
    private static ?array $fixtureKeyPair = null;

    private string $tmp = '';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'plugins.market.trusted_hosts' => ['raw.githubusercontent.com', 'github.com', 'codeload.github.com'],
            'plugins.market.trusted_repositories' => ['25Cloud/example-plugin', '25Cloud/approved-plugin'],
            'plugins.market.raw_mirror' => '',
            'plugins.market.download_mirror' => '',
        ]);
        $this->tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'plugin-market-supply-chain-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->tmp);
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            File::deleteDirectory($this->tmp);
        }

        Cache::flush();
        parent::tearDown();
    }

    public function test_default_mirrors_are_disabled(): void
    {
        $config = require base_path('config/plugins.php');

        $this->assertSame('', $config['market']['raw_mirror']);
        $this->assertSame('', $config['market']['download_mirror']);
        $this->assertSame('https://raw.githubusercontent.com/hitmux/turaidc-plugin-index/main/plugins.json', $config['market']['index_url']);
        $this->assertContains('raw.githubusercontent.com', $config['market']['trusted_hosts']);
        $this->assertContains('github.com', $config['market']['trusted_hosts']);
        $this->assertContains('codeload.github.com', $config['market']['trusted_hosts']);
        $this->assertContains('25cloud/turaidc-plugin-ai-assistant', $config['market']['trusted_repositories']);
        $this->assertContains('hitmux/turaidc-plugin-ai-assistant', $config['market']['trusted_repositories']);
        $this->assertNotEmpty($config['market']['trusted_signing_keys']);
        $this->assertStringStartsWith('hitmux-2026-12-slhdsa=', (string) $config['market']['trusted_signing_keys'][0]);
    }

    public function test_default_index_contract_verifies_published_signature_and_entry_metadata(): void
    {
        $defaultConfig = require base_path('config/plugins.php');
        config(['plugins' => $defaultConfig]);

        $fixturePath = base_path('tests/Fixtures/plugin-market-published-index.json');
        $this->assertFileExists($fixturePath);

        /** @var array<string, mixed> $publishedIndex */
        $publishedIndex = json_decode((string) file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(SlhDsaSha2128f::ALGORITHM, $publishedIndex['signature_algorithm'] ?? null);
        $this->assertSame('hitmux-2026-12-slhdsa', $publishedIndex['signature_key_id'] ?? null);

        Http::preventStrayRequests();
        Http::fake([
            (string) $defaultConfig['market']['index_url'] => Http::response($publishedIndex),
        ]);

        $service = app(PluginMarketService::class);
        $entries = $service->list(true);

        $this->assertCount(1, $entries);
        $entry = $service->findEntry('ai_assistant');
        $this->assertSame('ai_assistant', $entry['slug']);
        $this->assertSame('hitmux/turaidc-plugin-ai-assistant', $entry['repo']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{40}$/i', (string) $entry['sha']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/i', (string) $entry['sha256']);
        $this->assertContains(strtolower((string) $entry['repo']), $defaultConfig['market']['trusted_repositories']);
    }

    public function test_index_source_outside_allowlist_is_rejected_before_request(): void
    {
        Http::fake();
        config(['plugins.market.index_url' => 'https://evil.example/plugins.json']);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('不在可信源 allowlist 内');

        try {
            app(PluginMarketService::class)->fetchIndex(true);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_market_rejects_path_traversal_slug_before_fetching_index(): void
    {
        Http::fake();

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('插件 slug 非法');

        try {
            app(PluginMarketService::class)->findEntry('../escape');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_signed_index_is_verified_on_download_and_cache_hit(): void
    {
        $payload = $this->signedIndex();
        Http::fake(['https://raw.githubusercontent.com/*' => Http::response($payload)]);
        $service = app(PluginMarketService::class);

        $this->assertSame('safe_plugin', $service->fetchIndex()['plugins'][0]['slug']);
        $this->assertSame('safe_plugin', $service->findEntry('safe_plugin')['slug']);
        Http::assertSentCount(1);
    }

    public function test_market_lists_finds_and_installs_a_signed_archive(): void
    {
        $sha = str_repeat('a', 40);
        $archive = File::get($this->localPluginZip('example-plugin-'.$sha));
        Http::preventStrayRequests();
        Http::fake([
            (string) config('plugins.market.index_url') => Http::response($this->signedIndex(hash('sha256', $archive))),
            'https://github.com/25Cloud/example-plugin/archive/'.$sha.'.zip' => Http::response($archive),
        ]);

        $originalBasePath = app()->basePath();
        $originalStoragePath = app()->storagePath();
        app()->setBasePath($this->tmp.'/app');
        app()->useStoragePath($this->tmp.'/storage');
        File::ensureDirectoryExists(base_path('plugins'));
        $pluginService = \Mockery::mock(IntegrationPluginService::class);
        $pluginService->shouldReceive('install')->once()->with('addons', 'safe_plugin')->andReturn(['id' => 123]);
        $market = new PluginMarketService($pluginService);

        try {
            $entries = $market->list();
            $this->assertSame('safe_plugin', $entries[0]['slug']);
            $this->assertSame($entries[0], $market->findEntry('safe_plugin'));
            $this->assertSame(['plugin' => ['id' => 123], 'entry' => $entries[0]], $market->install('safe_plugin'));
            $this->assertFileExists(base_path('plugins/addons/safe_plugin/new.txt'));
            Http::assertSentCount(2);
        } finally {
            app()->setBasePath($originalBasePath);
            app()->useStoragePath($originalStoragePath);
        }
    }

    public function test_unsigned_index_is_rejected(): void
    {
        $payload = $this->signedIndex();
        unset($payload['signature']);
        Http::fake(['https://raw.githubusercontent.com/*' => Http::response($payload)]);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('缺少受信发布者签名');
        app(PluginMarketService::class)->fetchIndex();
    }

    public function test_index_with_unknown_signing_key_is_rejected(): void
    {
        $payload = $this->signedIndex();
        $payload['signature_key_id'] = 'unknown';
        Http::fake(['https://raw.githubusercontent.com/*' => Http::response($payload)]);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('缺少受信发布者签名');
        app(PluginMarketService::class)->fetchIndex();
    }

    public function test_index_signature_binds_the_archive_digest(): void
    {
        $payload = $this->signedIndex();
        $payload['plugins'][0]['sha256'] = str_repeat('b', 64);
        Http::fake(['https://raw.githubusercontent.com/*' => Http::response($payload)]);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('签名校验失败');
        app(PluginMarketService::class)->fetchIndex();
    }

    public function test_index_with_malformed_signature_is_rejected(): void
    {
        $payload = $this->signedIndex();
        $payload['signature'] = '%%%invalid%%%';
        Http::fake(['https://raw.githubusercontent.com/*' => Http::response($payload)]);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('签名格式非法');
        app(PluginMarketService::class)->fetchIndex();
    }

    public function test_legacy_ed25519_and_lattice_algorithms_are_rejected(): void
    {
        $basePayload = $this->signedIndex();
        $unsupportedAlgorithms = [null, '', 'Ed25519', 'ML-DSA-65', 'Falcon-512', ' SLH-DSA-SHA2-128f '];
        $sequence = Http::fakeSequence();
        foreach ($unsupportedAlgorithms as $unsupported) {
            $payload = $basePayload;
            if ($unsupported === null) {
                unset($payload['signature_algorithm']);
            } else {
                $payload['signature_algorithm'] = $unsupported;
            }
            $sequence->push($payload);
        }

        foreach ($unsupportedAlgorithms as $unsupported) {
            Cache::flush();

            try {
                app(PluginMarketService::class)->fetchIndex(true);
                $this->fail('不受支持的签名算法应当被拒绝：'.var_export($unsupported, true));
            } catch (BusinessException $exception) {
                $this->assertStringContainsString('仅允许 SLH-DSA-SHA2-128f', $exception->getMessage());
            }
        }

        Http::assertSentCount(count($unsupportedAlgorithms));
    }

    public function test_signature_algorithm_must_be_cryptographically_bound_by_signature(): void
    {
        self::$fixtureKeyPair ??= SlhDsaSha2128f::generateKeyPair(str_repeat("\x42", 48));
        config(['plugins.market.trusted_signing_keys' => ['fixture='.base64_encode(self::$fixtureKeyPair['public_key'])]]);

        // 对不含 signature_algorithm 的载荷签名后再补填算法名，必须验签失败（防止跨算法重放）。
        $unsignedMetaPayload = [
            'schema' => 1,
            'updated_at' => '2026-11-24T00:00:00Z',
            'plugins' => [[
                'slug' => 'safe_plugin', 'domain' => 'addons',
                'repo' => '25Cloud/example-plugin', 'sha' => str_repeat('a', 40),
                'sha256' => str_repeat('a', 64),
            ]],
        ];
        $message = json_encode($unsignedMetaPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $unsignedMetaPayload['signature_algorithm'] = SlhDsaSha2128f::ALGORITHM;
        $unsignedMetaPayload['signature_key_id'] = 'fixture';
        $unsignedMetaPayload['signature'] = base64_encode(SlhDsaSha2128f::sign($message, self::$fixtureKeyPair['secret_key']));

        Http::fake(['https://raw.githubusercontent.com/*' => Http::response($unsignedMetaPayload)]);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('签名校验失败');
        app(PluginMarketService::class)->fetchIndex(true);
    }

    public function test_non_string_signature_metadata_fails_closed_without_type_error(): void
    {
        $basePayload = $this->signedIndex();
        $cases = [
            ['field' => 'signature', 'value' => ['array-not-allowed'], 'expected' => '签名格式非法'],
            ['field' => 'signature_algorithm', 'value' => ['SLH-DSA-SHA2-128f'], 'expected' => '仅允许 SLH-DSA-SHA2-128f'],
            ['field' => 'signature_key_id', 'value' => ['fixture'], 'expected' => '缺少受信发布者签名'],
            ['field' => 'signature', 'value' => str_repeat('A', 40000), 'expected' => '签名格式非法'],
        ];

        $sequence = Http::fakeSequence();
        foreach ($cases as $case) {
            $payload = $basePayload;
            $payload[$case['field']] = $case['value'];
            $sequence->push($payload);
        }

        foreach ($cases as $case) {
            Cache::flush();

            try {
                app(PluginMarketService::class)->fetchIndex(true);
                $this->fail('非法的签名元数据应抛出 BusinessException：'.$case['field']);
            } catch (BusinessException $exception) {
                $this->assertStringContainsString($case['expected'], $exception->getMessage());
            }
        }

        Http::assertSentCount(count($cases));
    }

    public function test_comma_separated_string_trusted_signing_keys_config_is_supported(): void
    {
        $payload = $this->signedIndex();
        $secondKey = base64_encode(str_repeat("\x99", SlhDsaSha2128f::PUBLIC_KEY_BYTES));
        config([
            'plugins.market.trusted_signing_keys' => 'other='.$secondKey.',fixture='.base64_encode(self::$fixtureKeyPair['public_key']),
        ]);
        Http::fake(['https://raw.githubusercontent.com/*' => Http::response($payload)]);

        $this->assertSame('safe_plugin', app(PluginMarketService::class)->fetchIndex(true)['plugins'][0]['slug']);
    }

    public function test_short_64_byte_signature_is_rejected_as_malformed(): void
    {
        $payload = $this->signedIndex();
        $payload['signature'] = base64_encode(str_repeat("\x01", 64));
        Http::fake(['https://raw.githubusercontent.com/*' => Http::response($payload)]);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('签名格式非法');
        app(PluginMarketService::class)->fetchIndex();
    }

    public function test_cached_index_is_rejected_immediately_after_trust_root_revocation(): void
    {
        $payload = $this->signedIndex();
        Http::fake(['https://raw.githubusercontent.com/*' => Http::response($payload)]);
        $service = app(PluginMarketService::class);
        $service->fetchIndex();
        config(['plugins.market.trusted_signing_keys' => []]);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('缺少受信发布者签名');
        try {
            $service->findEntry('safe_plugin');
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_old_unsigned_and_ed25519_caches_are_not_used_after_upgrade(): void
    {
        Cache::put('plugin_market_index_v1', [
            'schema' => 1, 'updated_at' => '',
            'plugins' => [['slug' => 'unsigned_fixture', 'domain' => 'addons']],
        ], 300);
        Cache::put('plugin_market_signed_index_v2', [
            'schema' => 1, 'updated_at' => '',
            'plugins' => [['slug' => 'legacy_ed25519_fixture', 'domain' => 'addons']],
        ], 300);
        Http::fake(['https://raw.githubusercontent.com/*' => Http::response($this->signedIndex())]);

        $this->assertSame('safe_plugin', app(PluginMarketService::class)->fetchIndex()['plugins'][0]['slug']);
        Http::assertSentCount(1);
    }

    public function test_force_install_restores_old_directory_when_registration_fails(): void
    {
        $originalBasePath = app()->basePath();
        $originalStoragePath = app()->storagePath();
        app()->setBasePath($this->tmp.'/app');
        app()->useStoragePath($this->tmp.'/storage');
        $destination = base_path('plugins/addons/safe_plugin');
        File::ensureDirectoryExists($destination);
        File::put($destination.'/old.txt', 'old-version');
        $zipPath = $this->localPluginZip();
        $pluginService = \Mockery::mock(IntegrationPluginService::class);
        $pluginService->shouldReceive('install')->once()->with('addons', 'safe_plugin')
            ->andReturnUsing(function () use ($destination): never {
                $this->assertFileExists($destination.'/new.txt');
                throw new \RuntimeException('registration failed');
            });

        try {
            (new PluginMarketService($pluginService))->install('safe_plugin', $zipPath, true);
            $this->fail('安装失败必须向调用方返回异常');
        } catch (\RuntimeException $exception) {
            $this->assertSame('registration failed', $exception->getMessage());
            $this->assertSame('old-version', File::get($destination.'/old.txt'));
            $this->assertFileDoesNotExist($destination.'/new.txt');
            $this->assertSame([], glob($destination.'.backup-*'));
            $this->assertSame([], File::allFiles(storage_path('app/private/plugin-market')));
        } finally {
            app()->setBasePath($originalBasePath);
            app()->useStoragePath($originalStoragePath);
        }
    }

    public function test_successful_force_install_replaces_old_directory_and_removes_backup(): void
    {
        $originalBasePath = app()->basePath();
        $originalStoragePath = app()->storagePath();
        app()->setBasePath($this->tmp.'/app');
        app()->useStoragePath($this->tmp.'/storage');
        $destination = base_path('plugins/addons/safe_plugin');
        File::ensureDirectoryExists($destination);
        File::put($destination.'/old.txt', 'old-version');
        $pluginService = \Mockery::mock(IntegrationPluginService::class);
        $pluginService->shouldReceive('install')->once()->with('addons', 'safe_plugin')->andReturn(['id' => 123]);

        try {
            $result = (new PluginMarketService($pluginService))->install('safe_plugin', $this->localPluginZip(), true);
            $this->assertSame(123, $result['plugin']['id']);
            $this->assertFileExists($destination.'/new.txt');
            $this->assertFileDoesNotExist($destination.'/old.txt');
            $this->assertSame([], glob($destination.'.backup-*'));
        } finally {
            app()->setBasePath($originalBasePath);
            app()->useStoragePath($originalStoragePath);
        }
    }

    public function test_destination_outside_plugin_root_is_rejected(): void
    {
        $root = $this->tmp.'/plugins';
        $outside = $this->tmp.'/outside';
        File::ensureDirectoryExists($root);
        File::ensureDirectoryExists($outside);
        File::put($outside.'/marker', 'unchanged');
        $method = (new ReflectionClass(PluginMarketService::class))->getMethod('assertDestinationWithinRoot');

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('越出受控根目录');
        try {
            $method->invoke(app(PluginMarketService::class), $outside, $root);
        } finally {
            $this->assertSame('unchanged', File::get($outside.'/marker'));
        }
    }

    /** @return array<string, mixed> */
    private function signedIndex(?string $digest = null): array
    {
        self::$fixtureKeyPair ??= SlhDsaSha2128f::generateKeyPair(str_repeat("\x42", 48));
        config(['plugins.market.trusted_signing_keys' => ['fixture='.base64_encode(self::$fixtureKeyPair['public_key'])]]);
        $payload = [
            'schema' => 1,
            'updated_at' => '2026-11-24T00:00:00Z',
            'plugins' => [[
                'slug' => 'safe_plugin', 'domain' => 'addons',
                'repo' => '25Cloud/example-plugin', 'sha' => str_repeat('a', 40),
                'sha256' => $digest ?? str_repeat('a', 64),
            ]],
            'signature_algorithm' => SlhDsaSha2128f::ALGORITHM,
        ];
        $message = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $payload['signature_key_id'] = 'fixture';
        $payload['signature'] = base64_encode(SlhDsaSha2128f::sign($message, self::$fixtureKeyPair['secret_key']));

        return $payload;
    }

    private function localPluginZip(string $root = 'plugin'): string
    {
        $zipPath = $this->tmp.'/local-plugin.zip';
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString($root.'/plugin.json', json_encode([
            'info' => ['domain' => 'addons', 'slug' => 'safe_plugin'],
        ], JSON_THROW_ON_ERROR));
        $zip->addFromString($root.'/new.txt', 'new-version');
        $zip->close();

        return $zipPath;
    }

    public function test_archive_repository_allowlist_is_enforced_before_request(): void
    {
        Http::fake();
        config(['plugins.market.trusted_repositories' => ['25Cloud/approved-plugin']]);

        $method = (new ReflectionClass(PluginMarketService::class))->getMethod('downloadArchive');
        $method->setAccessible(true);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('来源仓库不在可信源 allowlist 内');

        try {
            $method->invoke(app(PluginMarketService::class), [
                'repo' => 'evil/unapproved-plugin',
                'tag' => 'v1.0.0',
                'sha' => str_repeat('a', 40),
                'sha256' => str_repeat('a', 64),
            ], 'unsafe_plugin', $this->tmp);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_empty_repository_allowlist_fails_closed(): void
    {
        Http::fake();
        config(['plugins.market.trusted_repositories' => []]);

        $method = (new ReflectionClass(PluginMarketService::class))->getMethod('downloadArchive');
        $method->setAccessible(true);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('来源仓库不在可信源 allowlist 内');

        try {
            $method->invoke(app(PluginMarketService::class), [
                'repo' => '25Cloud/example-plugin',
                'tag' => 'v1.0.0',
                'sha' => str_repeat('a', 40),
                'sha256' => str_repeat('a', 64),
            ], 'safe_plugin', $this->tmp);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_php_manifest_is_rejected_without_executing_it(): void
    {
        $marker = $this->tmp.DIRECTORY_SEPARATOR.'manifest-side-effect';
        $pluginRoot = $this->tmp.DIRECTORY_SEPARATOR.'plugin';
        File::ensureDirectoryExists($pluginRoot);
        File::put($pluginRoot.DIRECTORY_SEPARATOR.'config.php', '<?php file_put_contents('.var_export($marker, true).", 'executed'); return ['info' => ['domain' => 'addons', 'slug' => 'unsafe']];");

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('禁止使用可执行 config.php');

        try {
            $this->invokeReadManifest($pluginRoot, 'unsafe');
        } finally {
            $this->assertFileDoesNotExist($marker);
        }
    }

    public function test_manually_supplied_local_php_manifest_is_supported_only_when_explicitly_trusted(): void
    {
        $pluginRoot = $this->tmp.DIRECTORY_SEPARATOR.'trusted-manual-package';
        File::ensureDirectoryExists($pluginRoot);
        File::put($pluginRoot.DIRECTORY_SEPARATOR.'config.php', '<?php return ['.
            "'info' => ['domain' => 'addons', 'slug' => 'manual_plugin']];");

        $method = (new ReflectionClass(PluginMarketService::class))->getMethod('readManifest');
        $method->setAccessible(true);
        $manifest = $method->invoke(app(PluginMarketService::class), $pluginRoot, 'manual_plugin', true);

        $this->assertSame('addons', $manifest['domain']);
        $this->assertSame('manual_plugin', $manifest['info']['slug']);
    }

    public function test_json_manifest_is_read_as_pure_data(): void
    {
        $pluginRoot = $this->tmp.DIRECTORY_SEPARATOR.'plugin';
        File::ensureDirectoryExists($pluginRoot);
        File::put($pluginRoot.DIRECTORY_SEPARATOR.'plugin.json', json_encode([
            'info' => [
                'domain' => 'addons',
                'slug' => 'safe_plugin',
                'name' => '安全插件',
            ],
        ], JSON_THROW_ON_ERROR));

        $manifest = $this->invokeReadManifest($pluginRoot, 'safe_plugin');

        $this->assertSame('addons', $manifest['domain']);
        $this->assertSame('safe_plugin', $manifest['info']['slug']);
    }

    public function test_archive_sha256_mismatch_is_rejected(): void
    {
        $archive = $this->tmp.DIRECTORY_SEPARATOR.'plugin.zip';
        File::put($archive, 'package-content');

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('SHA-256 摘要不匹配');

        $method = (new ReflectionClass(PluginMarketService::class))->getMethod('assertArchiveDigest');
        $method->setAccessible(true);
        $method->invoke(app(PluginMarketService::class), $archive, hash('sha256', 'different-content'), 'safe_plugin');
    }

    public function test_archive_without_sha256_is_rejected(): void
    {
        $archive = $this->tmp.DIRECTORY_SEPARATOR.'plugin.zip';
        File::put($archive, 'package-content');

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('缺少 SHA-256 摘要');

        $method = (new ReflectionClass(PluginMarketService::class))->getMethod('assertArchiveDigest');
        $method->setAccessible(true);
        $method->invoke(app(PluginMarketService::class), $archive, '', 'safe_plugin');
    }

    public function test_archive_sha256_is_verified_after_download(): void
    {
        $body = 'zip-content';
        $digest = hash('sha256', $body);
        Http::fake([
            'https://github.com/*' => Http::response($body, 200),
        ]);

        $method = (new ReflectionClass(PluginMarketService::class))->getMethod('downloadArchive');
        $method->setAccessible(true);
        $path = $method->invoke(app(PluginMarketService::class), [
            'repo' => '25Cloud/example-plugin',
            'tag' => 'v1.0.0',
            'sha' => str_repeat('a', 40),
            'sha256' => $digest,
        ], 'safe_plugin', $this->tmp);

        $this->assertSame($digest, hash_file('sha256', $path));
        @unlink($path);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://github.com/25Cloud/example-plugin/archive/'.str_repeat('a', 40).'.zip');
    }

    public function test_archive_redirects_are_revalidated_against_the_host_allowlist(): void
    {
        $body = 'zip-content';
        Http::fakeSequence()
            ->push('', 302, ['Location' => 'https://codeload.github.com/25Cloud/example-plugin/zip/'.str_repeat('a', 40)])
            ->push($body, 200);

        $method = (new ReflectionClass(PluginMarketService::class))->getMethod('downloadArchive');
        $method->setAccessible(true);
        $path = $method->invoke(app(PluginMarketService::class), [
            'repo' => '25Cloud/example-plugin',
            'sha' => str_repeat('a', 40),
            'sha256' => hash('sha256', $body),
        ], 'safe_plugin', $this->tmp);

        $this->assertSame($body, (string) file_get_contents($path));
        @unlink($path);
    }

    public function test_archive_redirect_to_untrusted_host_is_rejected_before_follow_up_request(): void
    {
        Http::fakeSequence()
            ->push('', 302, ['Location' => 'https://evil.example/archive.zip']);

        $method = (new ReflectionClass(PluginMarketService::class))->getMethod('downloadArchive');
        $method->setAccessible(true);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('不在可信源 allowlist 内');

        try {
            $method->invoke(app(PluginMarketService::class), [
                'repo' => '25Cloud/example-plugin',
                'sha' => str_repeat('a', 40),
                'sha256' => str_repeat('a', 64),
            ], 'safe_plugin', $this->tmp);
        } finally {
            $this->assertCount(1, Http::recorded());
        }
    }

    /**
     * @return array{domain: string, info: array<string, mixed>}
     */
    private function invokeReadManifest(string $pluginRoot, string $slug): array
    {
        $method = (new ReflectionClass(PluginMarketService::class))->getMethod('readManifest');
        $method->setAccessible(true);

        /** @var array{domain: string, info: array<string, mixed>} $manifest */
        $manifest = $method->invoke(app(PluginMarketService::class), $pluginRoot, $slug);

        return $manifest;
    }

    public function test_extract_zip_rejects_unix_symlink_entries_and_cleans_destination(): void
    {
        $zipPath = $this->tmp.DIRECTORY_SEPARATOR.'symlink.zip';
        $extractDir = $this->tmp.DIRECTORY_SEPARATOR.'extracted-symlink';

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('example-plugin-sha/plugin.json', '{"info":{"domain":"addons","slug":"evil","key":"evil","name":"Evil","version":"1.0.0","entry":"Evil"}}');
        $zip->addFromString('example-plugin-sha/evil-link', '/etc/passwd');
        $zip->setExternalAttributesName('example-plugin-sha/evil-link', \ZipArchive::OPSYS_UNIX, 0120777 << 16);
        $zip->close();

        $method = (new ReflectionClass(PluginMarketService::class))->getMethod('extractZip');
        $method->setAccessible(true);

        try {
            $method->invoke(app(PluginMarketService::class), $zipPath, $extractDir);
            $this->fail('extractZip 必须拒绝 Unix 符号链接条目');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('符号链接', $exception->getMessage());
            $this->assertDirectoryDoesNotExist($extractDir);
        }
    }

    public function test_extract_zip_rejects_windows_drive_letter_paths(): void
    {
        $zipPath = $this->tmp.DIRECTORY_SEPARATOR.'drive.zip';
        $extractDir = $this->tmp.DIRECTORY_SEPARATOR.'extracted-drive';

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('C:\\Windows\\evil.php', '<?php echo 1;');
        $zip->close();

        $method = (new ReflectionClass(PluginMarketService::class))->getMethod('extractZip');
        $method->setAccessible(true);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('非法路径');
        $method->invoke(app(PluginMarketService::class), $zipPath, $extractDir);
    }

    public function test_extract_zip_rejects_excessive_entry_count(): void
    {
        $zipPath = $this->tmp.DIRECTORY_SEPARATOR.'many-files.zip';
        $extractDir = $this->tmp.DIRECTORY_SEPARATOR.'extracted-many';

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        for ($i = 0; $i < 2001; $i++) {
            $zip->addFromString("example-plugin-sha/f-{$i}.txt", 'x');
        }
        $zip->close();

        $method = (new ReflectionClass(PluginMarketService::class))->getMethod('extractZip');
        $method->setAccessible(true);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('2000');
        $method->invoke(app(PluginMarketService::class), $zipPath, $extractDir);
    }

    public function test_assert_archive_top_matches_rejects_extra_top_level_entries(): void
    {
        $extractDir = $this->tmp.DIRECTORY_SEPARATOR.'top-check';
        $sha = str_repeat('b', 40);
        File::ensureDirectoryExists($extractDir.DIRECTORY_SEPARATOR.'example-plugin-'.$sha);
        File::ensureDirectoryExists($extractDir.DIRECTORY_SEPARATOR.'unexpected-sibling');

        $method = (new ReflectionClass(PluginMarketService::class))->getMethod('assertArchiveTopMatches');
        $method->setAccessible(true);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage($sha);
        $method->invoke(app(PluginMarketService::class), $extractDir, '25Cloud/example-plugin', $sha, 'safe_plugin');
    }

    public function test_trusted_response_enforces_outbound_endpoint_policy_options(): void
    {
        Http::fake(function ($request, array $options) {
            $this->assertFalse($options['allow_redirects'] ?? true);
            $this->assertSame('', $options['proxy'] ?? null);
            $this->assertNotEmpty($options['curl'][CURLOPT_RESOLVE] ?? []);

            return Http::response('ok', 200);
        });

        $method = (new ReflectionClass(PluginMarketService::class))->getMethod('getTrustedResponse');
        $method->setAccessible(true);

        $response = $method->invoke(
            app(PluginMarketService::class),
            'https://raw.githubusercontent.com/25Cloud/example-plugin/main/plugins.json',
            10,
            '插件市场索引',
        );

        $this->assertSame(200, $response->status());
    }
}
