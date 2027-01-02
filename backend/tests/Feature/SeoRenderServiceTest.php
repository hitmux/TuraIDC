<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ProductType;
use App\Http\Controllers\Site\SeoController;
use App\Models\ContentArticle;
use App\Models\FirstProductGroup;
use App\Models\Product;
use App\Models\SecondProductGroup;
use App\Models\ThirdProductGroup;
use App\Services\ProductCatalog\SiteCatalogCacheInvalidator;
use App\Services\Site\SeoRenderService;
use App\Services\Site\SiteProductReadService;
use App\Support\ContentPublishedCacheVersion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

/**
 * 官网 SEO 渲染回归测试。
 *
 * 锁四件事：
 *  1. shell 里的默认 meta（robots/description/twitter 卡片）在动态渲染时被剥掉，
 *     只保留服务端注入的 head——裸壳 noindex 只对未被渲染的路径生效；
 *  2. 渲染页补齐社交卡片 meta（og:site_name / twitter 系列）；
 *  3. 未登记路径返回品牌 404 壳（noindex + HTTP 404 状态码）；
 *  4. 正文快照足够厚、且不含首屏骨架噪声（见下方 thin content 说明）。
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

        $this->flushVolatileCache();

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
        $hierarchy = $this->createVisibleGroupHierarchy();
        $product = Product::query()->create([
            'name' => 'SEO Sitemap Product',
            'product_type' => 'vps',
            'product_group_id' => (int) $hierarchy['third']->id,
            'service_type_code' => $hierarchy['service_type_code'],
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
        $orphanProduct = Product::query()->create([
            'name' => 'SEO Sitemap Orphan Product',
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

        try {
            Cache::flush();
            $xml = $this->app->make(SeoRenderService::class)->sitemap();

            $expectedPath = '/products/'.$hierarchy['type_segment'].'/'.$hierarchy['second']->id.'/'.$hierarchy['third']->id.'/'.$product->id;
            // 商品详情页必须进 sitemap：它才是 IDC 真正的获客落地页
            $this->assertStringContainsString($expectedPath, $xml);
            // 缺失可见分组路径的孤儿商品不得进 sitemap
            $this->assertStringNotContainsString('/products/'.(int) $orphanProduct->id, $xml);
            // 补充 /refund-policy 与全部 /solutions/{key}；商业许可不再收录 /open-source
            $this->assertStringContainsString('/refund-policy</loc>', $xml);
            $this->assertStringNotContainsString('/open-source</loc>', $xml);
            $this->assertStringContainsString('/solutions/ecommerce</loc>', $xml);
            $this->assertStringContainsString('/solutions/government</loc>', $xml);
        } finally {
            // 必须清理：留下的在售商品会抬高后续用例里的目录 lastmod
            Product::query()->whereKey([$product->id, $orphanProduct->id])->forceDelete();
            $this->cleanupVisibleGroupHierarchy($hierarchy);
            Cache::flush();
        }
    }

    /**
     * sitemap 的 lastmod 必须来自真实数据，不能写死「今天」。
     *
     * 首页与 /products 曾经直接输出 now()，每天都宣称更新过。Google 一旦判定
     * lastmod 不可信会忽略整站该字段，连带废掉 765 个商品页真实的 updated_at。
     */
    public function test_sitemap_lastmod_is_not_faked_as_today(): void
    {
        $hierarchy = $this->createVisibleGroupHierarchy();
        // 造一个更新于过去的商品；此时首页/products 的 lastmod 不应等于今天
        $past = now()->subDays(30)->startOfDay();
        $product = Product::query()->create([
            'name' => 'SEO Sitemap Lastmod Product',
            'product_type' => 'vps',
            'product_group_id' => (int) $hierarchy['third']->id,
            'service_type_code' => $hierarchy['service_type_code'],
            'pricing' => ['monthly' => '30.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => 1,
            'status' => 1,
            'sort_order' => 0,
            'provision_module' => null,
            'auto_setup' => 0,
        ]);
        Product::query()->whereKey($product->id)->update(['updated_at' => $past]);

        try {
            Cache::flush();
            $xml = $this->app->make(SeoRenderService::class)->sitemap();

            // 真实上限：库里所有可见在售商品 updated_at 的最大日期（测试库里可能有其它用例留下的商品，
            // 所以断言「等于真实上限」而不是「不等于今天」）
            $expected = Product::query()
                ->onSale()
                ->whereNotNull('product_group_id')
                ->withVisibleProductGroupPath(ProductType::visibleValues())
                ->max('updated_at');

            $expectedDate = $expected !== null ? Carbon::parse((string) $expected)->toDateString() : null;

            $this->assertSame($expectedDate, $this->sitemapLastmodOf($xml, '/products'));

            // 首页还可能被已发布内容影响，所以只要不超过真实上限即可
            $homeLastmod = $this->sitemapLastmodOf($xml, '/');
            if ($homeLastmod !== null && $expectedDate !== null) {
                $this->assertLessThanOrEqual($expectedDate, $homeLastmod);
            }

            // 商品详情页的 lastmod 必须等于它的真实 updated_at
            $expectedPath = '/products/'.$hierarchy['type_segment'].'/'.$hierarchy['second']->id.'/'.$hierarchy['third']->id.'/'.$product->id;
            $this->assertSame(
                $past->toDateString(),
                $this->sitemapLastmodOf($xml, $expectedPath)
            );
        } finally {
            Product::query()->whereKey($product->id)->forceDelete();
            $this->cleanupVisibleGroupHierarchy($hierarchy);
            Cache::flush();
        }
    }

    public function test_sitemap_omits_lastmod_when_no_source_date(): void
    {
        // 清空所有在售商品与内容后，首页/products 不应输出伪造的 lastmod
        $backup = Product::query()->onSale()->get(['id', 'status']);
        Product::query()->whereIn('id', $backup->pluck('id')->all())->update(['status' => 0]);

        $articleBackup = ContentArticle::query()
            ->whereIn('content_type', [ContentArticle::TYPE_NOTICE, ContentArticle::TYPE_HELP])
            ->where('status', ContentArticle::STATUS_PUBLISHED)
            ->get(['id', 'status']);
        ContentArticle::query()
            ->whereIn('id', $articleBackup->pluck('id')->all())
            ->update(['status' => ContentArticle::STATUS_DRAFT]);

        try {
            Cache::flush();
            $xml = $this->app->make(SeoRenderService::class)->sitemap();

            $this->assertNull($this->sitemapLastmodOf($xml, '/'));
            $this->assertNull($this->sitemapLastmodOf($xml, '/products'));
            // 站点地图本身仍然完整可用
            $this->assertStringContainsString('<urlset', $xml);
            $this->assertStringContainsString('/about', $xml);
        } finally {
            Product::query()->whereIn('id', $backup->pluck('id')->all())->update(['status' => 1]);
            ContentArticle::query()
                ->whereIn('id', $articleBackup->pluck('id')->all())
                ->update(['status' => ContentArticle::STATUS_PUBLISHED]);
            Cache::flush();
        }
    }

    /** 取 sitemap 中某个 path 的 lastmod（没有该字段返回 null） */
    private function sitemapLastmodOf(string $xml, string $path): ?string
    {
        $siteUrl = rtrim((string) config('idc.seo.site_url', ''), '/');
        $candidates = array_filter([$siteUrl.$path, $path]);

        foreach ($candidates as $loc) {
            $pattern = '#<loc>'.preg_quote(e($loc), '#').'</loc>\s*<lastmod>([^<]+)</lastmod>#u';

            if (preg_match($pattern, $xml, $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
    }

    public function test_about_page_is_rendered_indexable_and_contains_turaidc_attribution(): void
    {
        $service = $this->app->make(SeoRenderService::class);
        $rendered = $service->render('about');

        // 商业许可要求关于我们页面可索引且底部展示 TuraIDC 署名及官方仓库链接
        $this->assertSame(200, $rendered['status']);
        $this->assertStringNotContainsString('content="noindex"', $rendered['html']);
        $this->assertStringContainsString('rel="canonical" href=', $rendered['html']);
        $this->assertStringContainsString(
            'The core system is built on <a href="https://github.com/25Cloud/TuraIDC">TuraIDC</a>.',
            $rendered['html'],
        );
    }

    public function test_legacy_and_open_source_paths_return_http_redirects(): void
    {
        config(['app.client_console_url' => 'https://console.hitmux.example']);

        $this->get('/seo/www/open-source')
            ->assertStatus(301)
            ->assertHeader('Location', '/about');

        $this->get('/seo/www/cart?fid=2')
            ->assertStatus(301)
            ->assertHeader('Location', '/products');

        $this->get('/seo/www/knowledgebase')
            ->assertStatus(301)
            ->assertHeader('Location', '/help');

        $this->get('/seo/www/knowledgebaseview?id=1')
            ->assertStatus(301)
            ->assertHeader('Location', '/terms');

        $this->get('/seo/www/knowledgebaseview?id=2')
            ->assertStatus(301)
            ->assertHeader('Location', '/refund-policy');

        $this->get('/seo/www/knowledgebaseview?id=3')
            ->assertStatus(301)
            ->assertHeader('Location', '/privacy');

        $this->get('/seo/www/knowledgebaseview?id=999')
            ->assertStatus(301)
            ->assertHeader('Location', '/help');

        $this->get('/seo/www/knowledgebaseview?id[]=2')
            ->assertStatus(301)
            ->assertHeader('Location', '/help');

        $this->get('/seo/www/news')
            ->assertStatus(301)
            ->assertHeader('Location', '/notices');

        $this->get('/seo/www/login')
            ->assertStatus(302)
            ->assertHeader('Location', 'https://console.hitmux.example/client/login');

        $this->get('/seo/www/pwreset')
            ->assertStatus(302)
            ->assertHeader('Location', 'https://console.hitmux.example/client/forgot-password');

        $this->get('/seo/www/viewbilling')
            ->assertStatus(302)
            ->assertHeader('Location', 'https://console.hitmux.example/client/invoices');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_remote_shell_cache_is_refreshed_when_the_deployment_address_changes(): void
    {
        require_once __DIR__.'/../Fakes/OutboundEndpointDns.php';

        $url = 'https://www.first.example/index.html';
        config(['idc.seo.frontend_shell_url' => $url, 'app.url' => 'https://api.first.example']);
        Http::fake([
            $url => Http::sequence()
                ->push('<html><head></head><body><script src="https://api.first.example/setup.js"></script><div id="app"></div></body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8'])
                ->push('<html><head></head><body><script src="https://api.second.example/setup.js"></script><div id="app"></div></body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8']),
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

    /**
     * 静态页必须给出真实正文。
     *
     * 2026-12-11 生产实测发现这几页只输出一句「该页面内容由前端应用交互呈现」，
     * 对搜索引擎等于宣告本页没有内容，是负资产。
     */
    public function test_static_page_has_real_body_instead_of_placeholder(): void
    {
        $service = $this->app->make(SeoRenderService::class);

        foreach (['about', 'terms', 'refund-policy', 'privacy', 'solutions'] as $path) {
            $rendered = $service->render($path);
            $this->assertSame(200, $rendered['status'], $path.' 应可渲染');

            $html = $rendered['html'];
            $text = $this->visibleText($html);

            $this->assertStringNotContainsString('内容由前端应用交互呈现', $html, $path.' 仍在用占位文案');
            // 下限按「字节」计，与生产实测口径一致（旧值约 40 字）
            $this->assertGreaterThan(400, strlen($text), $path.' 的正文不足 400 字节');
            $this->assertGreaterThanOrEqual(2, substr_count($html, '<h2>'), $path.' 缺少 h2 分节');
        }
    }

    public function test_landing_page_has_substantial_body_and_internal_links(): void
    {
        $service = $this->app->make(SeoRenderService::class);
        $rendered = $service->render('cloud-server');

        $this->assertSame(200, $rendered['status']);
        $html = $rendered['html'];

        // 旧值 302 字节；加厚后要求至少翻倍
        $this->assertGreaterThan(600, strlen($this->visibleText($html)), '落地页正文不足 600 字节');
        // 落地页要能把爬虫导向下一跳
        $this->assertStringContainsString('href="/products"', $html);
        // 独有说明段落与问答
        $this->assertStringContainsString('为什么选择', $html);
        $this->assertStringContainsString('常见问题', $html);
        $this->assertStringContainsString('<dl>', $html);
        // 整页只允许一个小标题
        $this->assertSame(1, substr_count($html, '<h1>'));
    }

    /** 保留首屏占位以免正文闪现，但不能让样式和说明混入可采集的正文。 */
    public function test_rendered_page_keeps_splash_and_moves_its_styles_to_head(): void
    {
        $shellWithSplash = (string) tempnam(sys_get_temp_dir(), 'seo-shell-splash-');
        file_put_contents($shellWithSplash, <<<'HTML'
<!DOCTYPE html>
<html lang="zh-CN">
<head><title>默认标题</title></head>
<body>
<div id="app"></div>
<!-- 初始加载骨架：JS 解析完成前展示，与首页真实结构同形 -->
<style>
#app-splash { position: fixed; inset: 0; z-index: 9999; }
#app-splash .sk { background-color: #e1e8f2; }
</style>
<div id="app-splash"><div class="sk"></div></div>
<script type="module" src="/assets/index.js"></script>
</body>
</html>
HTML);

        try {
            config(['idc.seo.frontend_shell_url' => 'file://'.$shellWithSplash]);
            $html = $this->app->make(SeoRenderService::class)->render('about')['html'];

            $this->assertSame(1, preg_match('~<head[^>]*>(.*?)</head>.*<body[^>]*>(.*?)</body>~is', $html, $parts));
            [, $head, $body] = $parts;
            $this->assertStringContainsString('#app-splash { position: fixed;', $head);
            $this->assertStringContainsString('#app-splash .sk', $head);
            $this->assertStringNotContainsString('#app-splash', $body);
            $this->assertStringNotContainsString('初始加载骨架', $html);
            $this->assertStringContainsString('<div id="app-splash"><div class="sk"></div></div>', $body);
            $this->assertStringContainsString('<div id="app">', $body);
            $this->assertStringContainsString('<script type="module" src="/assets/index.js"></script>', $body);
        } finally {
            @unlink($shellWithSplash);
        }
    }

    public function test_product_detail_page_body_is_not_thin(): void
    {
        // 商品必须挂在可见的三级分组下才走详情渲染，否则会退化成产品列表页。
        // 一级分组的 code 必须在可见白名单内（vps/dedicated/hosting/domain/other），
        // 而 CI 的库里可能已经存在 code=vps 的记录，所以先查后建，避免唯一键冲突。
        $firstGroup = FirstProductGroup::query()->where('code', 'vps')->first();

        $createdFirstGroup = false;

        if ($firstGroup === null) {
            $firstGroup = FirstProductGroup::query()->create([
                'code' => 'vps',
                'product_type' => ProductType::normalizeBusinessValueFromMenuCode('vps'),
                'name' => ProductType::labelOf('vps'),
                'slug' => 'vps',
                'description' => '',
                'sort_order' => 0,
                'is_visible' => 1,
                'is_system' => 1,
            ]);
            $createdFirstGroup = true;
        }

        // 二三级分组用随机后缀，避免与既有数据或上次中断残留的记录撞唯一键
        $suffix = bin2hex(random_bytes(4));

        $secondGroup = SecondProductGroup::query()->create([
            'first_product_group_id' => (int) $firstGroup->id,
            'name' => 'SEO 测试分类',
            'slug' => 'seo-test-category-'.$suffix,
            'description' => '',
            'banner_image' => null,
            'sort_order' => 0,
            'is_visible' => 1,
        ]);

        $thirdGroup = ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $secondGroup->id,
            'name' => 'SEO 测试子分类',
            'slug' => 'seo-test-sub-category-'.$suffix,
            'description' => '',
            'sort_order' => 0,
            'is_visible' => 1,
        ]);

        $product = Product::query()->create([
            'name' => 'SEO Product Detail Thick',
            'product_type' => 'vps',
            'product_group_id' => (int) $thirdGroup->id,
            'service_type_code' => ProductType::businessValueForFirstGroup($firstGroup, $firstGroup->product_type),
            'remark' => '适合中小型网站托管与业务系统部署，提供独立 IP 与快照备份。',
            // 生产上 765 个在售商品里 758 个填了这个字段，是商品页最主要的独有正文
            'description' => '<p><b>带宽：</b>20Mbps</p><p><b>单IP防御：</b>200G 保底</p>',
            'pricing' => ['monthly' => '88.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => 5,
            'status' => 1,
            'sort_order' => 0,
            'provision_module' => null,
            'auto_setup' => 1,
        ]);

        try {
            $rendered = $this->app->make(SeoRenderService::class)->render('products/'.(int) $product->id);
            $this->assertSame(200, $rendered['status']);
            $html = $rendered['html'];

            // 必须真的渲染成详情页，而不是退化成产品列表页（列表页 H1 是「产品与服务」）
            $this->assertStringNotContainsString('产品与服务</h1>', $html);
            // 面包屑与价格是详情页才有的
            $this->assertStringContainsString('参考价格：88.00', $html);
            $this->assertStringContainsString('aria-label="面包屑"', $html);

            // 规格参数表与价格表是页面上用户能看到的结构化信息，爬虫也要能读到
            $this->assertStringContainsString('规格参数', $html);
            $this->assertStringContainsString('<table>', $html);
            // 商品自带描述进正文
            $this->assertStringContainsString('适合中小型网站托管与业务系统部署', $html);
            // 商品描述 HTML 进正文（消毒后仍保留内容文本）
            $this->assertStringContainsString('商品详情', $html);
            $this->assertStringContainsString('20Mbps', $html);
            $this->assertStringContainsString('200G 保底', $html);
            // 常见问题提供长尾查询通常命中的段落
            $this->assertStringContainsString('常见问题', $html);
            $this->assertSame(1, substr_count($html, '<h1>'));
            // 旧值 112 字节；加厚后要求至少翻数倍
            $this->assertGreaterThan(600, strlen($this->visibleText($html)), '商品页正文不足 600 字节');
        } finally {
            // 清理，避免污染其它用例的 sitemap 断言。
            // 一级分组若是复用的既有记录则保留，只删本次自己建的。
            $product->forceDelete();
            $thirdGroup->delete();
            $secondGroup->delete();

            if ($createdFirstGroup) {
                $firstGroup->delete();
            }
        }
    }

    /**
     * 目录页此前只有分组名与数量、没有任何指向商品页的链接，用户在页面上看到的
     * 商品卡片爬虫看不到，目录页也成了抓取死胡同。
     */
    public function test_products_page_links_to_on_sale_products(): void
    {
        $hierarchy = $this->createVisibleGroupHierarchy();
        $product = Product::query()->create([
            'name' => 'SEO Catalog Link Product',
            'custom_display_name' => '香港 CN2 测试配置',
            'product_type' => 'vps',
            'product_group_id' => (int) $hierarchy['third']->id,
            'service_type_code' => $hierarchy['service_type_code'],
            'pricing' => ['monthly' => '66.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => 3,
            'status' => 1,
            'sort_order' => 0,
            'provision_module' => null,
            'auto_setup' => 0,
        ]);

        try {
            $html = $this->app->make(SeoRenderService::class)->render('products')['html'];
            $expectedHref = '/products/'.$hierarchy['type_segment'].'/'.$hierarchy['second']->id.'/'.$hierarchy['third']->id.'/'.$product->id;

            $this->assertStringContainsString('在售配置', $html);
            $this->assertStringContainsString('href="'.$expectedHref.'"', $html);
            $this->assertStringContainsString('香港 CN2 测试配置', $html);
            // 有价格时一并输出，用户看到的卡片信息与快照一致
            $this->assertStringContainsString('66.00', $html);
        } finally {
            $product->forceDelete();
            $this->cleanupVisibleGroupHierarchy($hierarchy);
        }
    }

    public function test_product_detail_supports_case_insensitive_slug_and_four_segment_fallback(): void
    {
        $readService = $this->mock(SiteProductReadService::class);
        $readService->shouldReceive('productTypes')
            ->andReturn(['list' => []]);
        $readService->shouldReceive('productDetail')
            ->with(9991)
            ->andReturn([
                'id' => 9991,
                'name' => 'Fallback Product',
                'combined_display_name' => 'Fallback Product',
                'first_product_group_slug' => 'vps',
                'first_product_group_code' => 'vps',
                'second_product_group_id' => 101,
                'third_product_group_id' => 0,
                'primary_price' => '19.00',
                'primary_cycle' => '月',
                'group' => ['name' => '测试分类', 'full_name' => '云服务器 / 测试分类'],
            ]);
        $readService->shouldReceive('productDetail')
            ->with(9992)
            ->andReturn([
                'id' => 9992,
                'name' => 'Full Path Product',
                'combined_display_name' => 'Full Path Product',
                'first_product_group_slug' => 'vps',
                'first_product_group_code' => 'vps',
                'second_product_group_id' => 101,
                'third_product_group_id' => 202,
                'primary_price' => '29.00',
                'primary_cycle' => '月',
                'group' => ['name' => '测试子分类', 'full_name' => '云服务器 / 测试子分类'],
            ]);

        $service = $this->app->make(SeoRenderService::class);

        $fallback = $service->render('products/VPS/101/9991');
        $this->assertSame(200, $fallback['status']);
        $this->assertStringContainsString('/products/vps/101/9991', $fallback['html']);
        $this->assertStringContainsString('Fallback Product', $fallback['html']);

        $full = $service->render('products/VPS/101/202/9992');
        $this->assertSame(200, $full['status']);
        $this->assertStringContainsString('/products/vps/101/202/9992', $full['html']);
        $this->assertStringContainsString('Full Path Product', $full['html']);
    }

    public function test_nginx_rewrite_regex_matches_two_four_and_five_segment_product_urls(): void
    {
        $confPath = dirname(__DIR__, 3).'/deploy/nginx/idc.25y.cn.rewrite.conf';
        $this->assertFileExists($confPath);

        $content = (string) file_get_contents($confPath);
        $this->assertSame(
            1,
            preg_match('/location\s+~\s+(\^\/products[^\s{]+)/', $content, $matches),
            'rewrite conf 应声明 /products 的 location 正则'
        );

        $pattern = '#'.$matches[1].'#';
        $this->assertSame(1, preg_match($pattern, '/products'));
        $this->assertSame(1, preg_match($pattern, '/products/vps'));
        $this->assertSame(1, preg_match($pattern, '/products/vps/101'));
        $this->assertSame(1, preg_match($pattern, '/products/9991'));
        $this->assertSame(1, preg_match($pattern, '/products/vps/101/9991'));
        $this->assertSame(1, preg_match($pattern, '/products/vps/101/202/9992'));
        $this->assertSame(1, preg_match($pattern, '/products/vps/101/9991/'));
        $this->assertStringContainsString('location = /indexnow-key.txt', $content);
    }

    public function test_not_found_path_uses_short_ttl_negative_cache_and_does_not_cache_exceptions(): void
    {
        Cache::flush();
        $this->flushVolatileCache();

        $readService = $this->mock(SiteProductReadService::class);
        $readService->shouldReceive('productDetail')
            ->once()
            ->with(999991)
            ->andReturn(null);

        $service = $this->app->make(SeoRenderService::class);

        $first = $service->render('products/999991');
        $second = $service->render('products/999991');

        $this->assertSame(404, $first['status']);
        $this->assertSame(404, $second['status']);
        $this->assertStringContainsString('noindex,nofollow', $second['html']);

        // 非动态扫描路径不得写入负缓存（防止随机 404 扫描撑爆缓存池）
        $scannerPath = 'wp-login-scan-'.bin2hex(random_bytes(4));
        $scannerResult = $service->render($scannerPath);
        $this->assertSame(404, $scannerResult['status']);
        $scannerKey = 'seo:www:page:not_found:'.sha1($scannerPath)
            .':v'.ContentPublishedCacheVersion::current()
            .':c'.app(SiteCatalogCacheInvalidator::class)->currentVersion();
        $this->assertNull(Cache::get($scannerKey));
        $this->assertNull(Cache::store('redis_volatile')->get($scannerKey));

        // 动态前缀 404 哨兵落入 redis_volatile，不污染主缓存
        $productNotFoundKey = 'seo:www:page:not_found:'.sha1('products/999991')
            .':v'.ContentPublishedCacheVersion::current()
            .':c'.app(SiteCatalogCacheInvalidator::class)->currentVersion();
        $this->assertSame(['__not_found__' => true], Cache::store('redis_volatile')->get($productNotFoundKey));

        // 异常路径不得写入负缓存
        $readService->shouldReceive('productDetail')
            ->twice()
            ->with(999992)
            ->andThrow(new \RuntimeException('transient failure'));

        try {
            $service->render('products/999992');
            $this->fail('expected RuntimeException');
        } catch (\RuntimeException) {
        }

        $this->expectException(\RuntimeException::class);
        $service->render('products/999992');
    }

    public function test_seo_www_route_emits_www_csp_aligned_with_nginx_frontend_csp_conf(): void
    {
        $confPath = dirname(__DIR__, 3).'/deploy/nginx/frontend-csp-www.conf';
        $this->assertFileExists($confPath);

        $content = (string) file_get_contents($confPath);
        $this->assertSame(
            1,
            preg_match('/add_header\s+Content-Security-Policy\s+"([^"]+)"\s+always;/', $content, $matches),
            'frontend-csp-www.conf 应声明 Content-Security-Policy'
        );
        $expectedCsp = $matches[1];
        $this->assertSame($expectedCsp, SeoController::WWW_CONTENT_SECURITY_POLICY);

        $response = $this->get('/seo/www/about')->assertOk();
        $actualCsp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertSame($expectedCsp, $actualCsp);
        $this->assertStringNotContainsString("script-src 'self';", $actualCsp);
    }

    public function test_four_segment_visible_third_group_returns_200_category_page_and_prevents_product_id_collision(): void
    {
        Cache::flush();
        $this->flushVolatileCache();

        $hierarchy = $this->createVisibleGroupHierarchy();
        $thirdId = (int) $hierarchy['third']->id;
        $secondId = (int) $hierarchy['second']->id;
        $typeSegment = $hierarchy['type_segment'];

        // 即使存在同 ID 商品，4 段路径也必须优先匹配可见三级分类页，不触发 productDetail 查询
        $readService = $this->mock(SiteProductReadService::class);
        $readService->shouldReceive('productTypes')->andReturn([
            'list' => [[
                'slug' => $typeSegment,
                'value' => $hierarchy['service_type_code'],
                'code' => 'vps',
                'product_type_label' => '云服务器',
            ]],
        ]);
        $readService->shouldReceive('productGroups')->with($hierarchy['service_type_code'])->andReturn([
            'list' => [[
                'id' => $secondId,
                'name' => $hierarchy['second']->name,
                'description' => '',
                'product_count' => 1,
            ]],
        ]);
        $readService->shouldReceive('groupCatalog')->with($secondId)->andReturn([
            'children' => [[
                'id' => $thirdId,
                'name' => $hierarchy['third']->name,
                'description' => '',
                'product_count' => 1,
            ]],
            'items_by_group' => [],
        ]);
        $readService->shouldNotReceive('productDetail');

        try {
            $service = $this->app->make(SeoRenderService::class);
            $rendered = $service->render("products/{$typeSegment}/{$secondId}/{$thirdId}");

            $this->assertSame(200, $rendered['status']);
            $this->assertStringNotContainsString('content="noindex,nofollow"', $rendered['html']);
            $this->assertStringContainsString($hierarchy['third']->name, $rendered['html']);
            $this->assertStringContainsString("/products/{$typeSegment}/{$secondId}/{$thirdId}", $rendered['html']);
            $this->assertStringContainsString('seo-breadcrumb', $rendered['html']);
        } finally {
            $this->cleanupVisibleGroupHierarchy($hierarchy);
            Cache::flush();
            $this->flushVolatileCache();
        }
    }

    public function test_four_segment_product_fallback_rejects_product_that_belongs_to_a_third_group(): void
    {
        Cache::flush();
        $this->flushVolatileCache();

        $readService = $this->mock(SiteProductReadService::class);
        $readService->shouldReceive('productTypes')
            ->andReturn(['list' => []]);
        $readService->shouldReceive('productDetail')
            ->once()
            ->with(9998)
            ->andReturn([
                'id' => 9998,
                'name' => 'Has Third Group Product',
                'combined_display_name' => 'Has Third Group Product',
                'first_product_group_slug' => 'vps',
                'first_product_group_code' => 'vps',
                'second_product_group_id' => 101,
                'third_product_group_id' => 202,
                'primary_price' => '29.00',
                'primary_cycle' => '月',
                'group' => ['name' => '测试子分类', 'full_name' => '云服务器 / 测试子分类'],
            ]);

        $rendered = $this->app->make(SeoRenderService::class)->render('products/vps/101/9998');
        $this->assertSame(404, $rendered['status']);
        $this->assertStringContainsString('noindex,nofollow', $rendered['html']);
    }

    private function flushVolatileCache(): void
    {
        $stores = config('cache.stores');
        if (is_array($stores) && array_key_exists('redis_volatile', $stores)) {
            try {
                Cache::store('redis_volatile')->flush();
            } catch (\Throwable) {
            }
        }
    }

    /**
     * @return array{first: FirstProductGroup, second: SecondProductGroup, third: ThirdProductGroup, created_first: bool, service_type_code: string, type_segment: string}
     */
    private function createVisibleGroupHierarchy(): array
    {
        $first = FirstProductGroup::query()->where('code', 'vps')->first();
        $createdFirst = false;

        if ($first === null) {
            $first = FirstProductGroup::query()->create([
                'code' => 'vps',
                'product_type' => ProductType::normalizeBusinessValueFromMenuCode('vps'),
                'name' => ProductType::labelOf('vps'),
                'slug' => 'vps',
                'description' => '',
                'sort_order' => 0,
                'is_visible' => 1,
                'is_system' => 1,
            ]);
            $createdFirst = true;
        }

        $suffix = bin2hex(random_bytes(4));
        $second = SecondProductGroup::query()->create([
            'first_product_group_id' => (int) $first->id,
            'name' => 'SEO 可见分类',
            'slug' => 'seo-visible-cat-'.$suffix,
            'description' => '',
            'banner_image' => null,
            'sort_order' => 0,
            'is_visible' => 1,
        ]);
        $third = ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $second->id,
            'name' => 'SEO 可见子分类',
            'slug' => 'seo-visible-sub-'.$suffix,
            'description' => '',
            'sort_order' => 0,
            'is_visible' => 1,
        ]);

        return [
            'first' => $first,
            'second' => $second,
            'third' => $third,
            'created_first' => $createdFirst,
            'service_type_code' => ProductType::businessValueForFirstGroup($first, $first->product_type),
            'type_segment' => trim((string) ($first->slug ?: $first->code)),
        ];
    }

    /**
     * @param  array{first: FirstProductGroup, second: SecondProductGroup, third: ThirdProductGroup, created_first: bool, service_type_code: string, type_segment: string}  $hierarchy
     */
    private function cleanupVisibleGroupHierarchy(array $hierarchy): void
    {
        $hierarchy['third']->delete();
        $hierarchy['second']->delete();

        if ($hierarchy['created_first']) {
            $hierarchy['first']->delete();
        }
    }

    /** 去掉标签、注释与脚本后统计可见正文（与生产实测口径一致） */
    private function visibleText(string $html): string
    {
        $body = str_contains($html, '<body') ? explode('<body', $html, 2)[1] : $html;
        $body = (string) preg_replace('#<script[\s\S]*?</script>#i', '', $body);
        $body = (string) preg_replace('#<style[\s\S]*?</style>#i', '', $body);
        $body = (string) preg_replace('#<!--[\s\S]*?-->#', '', $body);
        $text = (string) preg_replace('#<[^>]+>#', ' ', $body);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
