<?php

declare(strict_types=1);

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\Integrations\Plugins\PluginRuntimeRegistry;
use App\Services\Site\SeoRenderService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * 官网 SEO 渲染出口。
 * Nginx 将官网公开路径（/、/products、落地页、公告/帮助等）转发到
 * /seo/www/{path}，由 Laravel 读数据库动态渲染完整 HTML 供搜索引擎采集。
 */
class SeoController extends Controller
{
    /**
     * 官网 SSR HTML 响应的 CSP，与 deploy/nginx/frontend-csp-www.conf 逐条对齐。
     *
     * /seo/www/{path} 挂载了 AppendSecurityHeaders 中间件；显式下发官网 CSP
     * 可防止中间件回写面向 JSON API 的严格策略（script-src 'self'）。
     */
    public const WWW_CONTENT_SECURITY_POLICY = "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval' https://www.googletagmanager.com https://hm.baidu.com https://static.cloudflareinsights.com; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self' https:; media-src 'self' https: blob:; frame-src 'self' https:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'";

    public function __construct(
        private readonly SeoRenderService $seoRenderService,
        private readonly PluginRuntimeRegistry $pluginRuntimeRegistry,
    ) {}

    public function render(Request $request, string $path = ''): Response
    {
        $redirect = $this->seoRenderService->resolveRedirect($path, $request->query());

        if ($redirect !== null) {
            return response('', $redirect['status'], [
                'Location' => $redirect['location'],
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $rendered = $this->seoRenderService->render($path);

        return response($rendered['html'], $rendered['status'], [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => self::WWW_CONTENT_SECURITY_POLICY,
        ]);
    }

    public function robots(): Response
    {
        return response($this->seoRenderService->robots(), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }

    public function sitemap(): Response
    {
        return response($this->seoRenderService->sitemap(), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
        ]);
    }

    /**
     * IndexNow 钥匙文件（Nginx 把 /indexnow-key.txt 转发到这里）。
     *
     * 密钥属于 SEO 插件的配置，所以这里只是插件能力的出口：插件没装/没启用/密钥为空时
     * 一律 404——绝不能返回一个空文件，那会让提交侧以为「钥匙有效但内容不对」。
     */
    public function indexNowKey(): Response
    {
        $key = (string) Cache::remember('seo:indexnow:key', 60, function (): string {
            try {
                $result = $this->pluginRuntimeRegistry->execute('addons', 'seo', 'seo.indexnow.key');

                return trim((string) ($result['data']['key'] ?? ''));
            } catch (\Throwable) {
                // 插件未安装或未启用：交给下面的 404
                return '';
            }
        });

        if ($key === '' || preg_match('/\A[A-Za-z0-9-]{8,128}\z/', $key) !== 1) {
            abort(404);
        }

        return response($key, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=600',
        ]);
    }
}
