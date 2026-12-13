<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use App\Services\Site\SeoRenderService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 官网 SEO 渲染回归测试。
 *
 * 锁三件事：
 *  1. shell 里的默认 meta（robots/description/twitter 卡片）在动态渲染时被剥掉，
 *     只保留服务端注入的 head——裸壳 noindex 只对未被渲染的路径生效；
 *  2. 渲染页补齐社交卡片 meta（og:site_name / twitter 系列）；
 *  3. 未登记路径返回品牌 404 壳（noindex + HTTP 404 状态码）。
 */
class SeoRenderServiceTest extends TestCase
{
    private string $shellPath = '';

    protected function setUp(): void
    {
        parent::setUp();

        // 临时 shell 模板放在系统临时目录，模拟前端构建产物里的默认 head
        $this->shellPath = (string) tempnam(sys_get_temp_dir(), 'seo-shell-');
        file_put_contents($this->shellPath, <<<'HTML'
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<title>默认标题</title>
<meta name="description" content="默认描述">
<meta name="robots" content="noindex">
<meta name="twitter:card" content="summary">
</head>
<body><div id="app"></div></body>
</html>
HTML);
        config(['idc.seo.frontend_shell_url' => 'file://'.$this->shellPath]);
    }

    protected function tearDown(): void
    {
        if ($this->shellPath !== '' && is_file($this->shellPath)) {
            @unlink($this->shellPath);
        }

        parent::tearDown();
    }

    public function test_rendered_page_strips_shell_defaults_and_injects_social_meta(): void
    {
        $service = $this->app->make(SeoRenderService::class);
        $rendered = $service->render('about');

        $this->assertSame(200, $rendered['status']);
        $html = $rendered['html'];

        // 动态渲染剥掉裸壳的 noindex 与默认 twitter 卡片，注入按页面配置的 head
        $this->assertStringNotContainsString('content="noindex"', $html);
        $this->assertSame(1, substr_count($html, 'twitter:card'));
        $this->assertSame(1, substr_count($html, 'og:site_name'));
        $this->assertStringContainsString('rel="canonical" href=', $html);
        $this->assertStringContainsString('/about', $html);
        // shell 的默认标题被动态标题替换
        $this->assertStringNotContainsString('默认标题', $html);
    }

    public function test_sitemap_contains_on_sale_product_detail_pages(): void
    {
        $product = Product::query()->create([
            'name' => 'SEO Sitemap Product',
            'product_type' => 'vps',
            'pricing' => ['monthly' => '20.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => 1,
            'status' => 1,
            'sort_order' => 0,
            'provision_module' => null,
            'auto_setup' => 0,
        ]);

        $xml = $this->app->make(SeoRenderService::class)->sitemap();

        // 商品详情页必须进 sitemap：它才是 IDC 真正的获客落地页
        $this->assertStringContainsString('/products/'.(int) $product->id, $xml);
    }

    public function test_open_source_page_is_rendered_and_indexable(): void
    {
        $service = $this->app->make(SeoRenderService::class);
        $rendered = $service->render('open-source');

        // AGPL 源码提供入口必须可渲染、可索引：页脚有链接，404 壳会让爬虫判定为死链
        $this->assertSame(200, $rendered['status']);
        $this->assertStringNotContainsString('content="noindex"', $rendered['html']);
        $this->assertStringContainsString('rel="canonical" href=', $rendered['html']);
    }

    public function test_remote_shell_cache_is_refreshed_when_the_deployment_address_changes(): void
    {
        $url = 'https://www.first.example/index.html';
        config(['idc.seo.frontend_shell_url' => $url, 'app.url' => 'https://api.first.example']);
        Http::fake([
            $url => Http::sequence()
                ->push('<html><head></head><body><script src="https://api.first.example/setup.js"></script><div id="app"></div></body></html>')
                ->push('<html><head></head><body><script src="https://api.second.example/setup.js"></script><div id="app"></div></body></html>'),
        ]);

        $service = $this->app->make(SeoRenderService::class);
        $this->assertStringContainsString('https://api.first.example/setup.js', $service->render('about')['html']);

        config(['app.url' => 'https://api.second.example']);
        $this->assertStringContainsString('https://api.second.example/setup.js', $service->render('about')['html']);
        Http::assertSentCount(2);
    }

    public function test_unknown_path_returns_noindex_brand_404_shell(): void
    {
        $service = $this->app->make(SeoRenderService::class);
        $rendered = $service->render('definitely-not-registered');

        $this->assertSame(404, $rendered['status']);
        $this->assertStringContainsString('noindex', $rendered['html']);
        $this->assertStringContainsString('页面不存在', $rendered['html']);
    }

    public function test_empty_frontend_shell_url_falls_back_to_local_file_without_http_request(): void
    {
        Http::fake();

        foreach (['', '   ', null] as $emptyValue) {
            config(['idc.seo.frontend_shell_url' => $emptyValue]);
            $rendered = $this->app->make(SeoRenderService::class)->render('about');

            $this->assertSame(200, $rendered['status']);
            $this->assertStringContainsString('rel="canonical" href=', $rendered['html']);
        }

        // 显式留空或空白字符串绝不能进入 HTTP 请求分支
        Http::assertNothingSent();
    }
}
