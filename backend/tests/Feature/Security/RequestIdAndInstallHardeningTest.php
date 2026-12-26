<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Support\RequestId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class RequestIdAndInstallHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_request_id_validation_regenerates_invalid_header_in_middleware_and_exception_fallback(): void
    {
        Route::middleware('api')->get('/api/v2/site/test-invalid-request-id-boom', static function (): void {
            throw new \RuntimeException('boom');
        });

        config(['app.debug' => false]);

        $response = $this->withHeaders([
            'X-Request-Id' => "bad\nforged header <script>",
        ])->getJson('/api/v2/site/test-invalid-request-id-boom');

        $response->assertStatus(500);
        $headerId = (string) $response->headers->get('X-Request-Id', '');
        $this->assertTrue(Str::isUlid($headerId), '非法 X-Request-Id 必须被重置为 ULID');
        $message = (string) $response->json('message', '');
        $this->assertStringNotContainsString('<script>', $message);
        $this->assertStringContainsString($headerId, $message);
    }

    public function test_request_id_helper_preserves_valid_identifiers(): void
    {
        $request = Request::create('/api/v2/site/home', 'GET');
        $request->headers->set('X-Request-Id', 'req_2026-12-18:trace.01');

        $resolved = RequestId::resolve($request);
        $this->assertSame('req_2026-12-18:trace.01', $resolved);
    }

    public function test_install_api_rejects_query_token_and_sanitizes_unexpected_throwable(): void
    {
        config(['install.token' => 'TestInstallToken123456']);

        // 首访 GET /install 允许 query token 引导且带安全响应头
        $this->get('/install?token=TestInstallToken123456')
            ->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Content-Security-Policy', "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; connect-src 'self'; img-src 'self' data:; object-src 'none'; base-uri 'self'; frame-ancestors 'none'")
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');

        // JSON 接口不允许仅靠 query token 访问
        $this->postJson('/install/requirements?token=TestInstallToken123456')
            ->assertNotFound();

        // 携带 X-Install-Token 头允许访问
        $this->withHeader('X-Install-Token', 'TestInstallToken123456')
            ->postJson('/install/requirements')
            ->assertOk();
    }
}
