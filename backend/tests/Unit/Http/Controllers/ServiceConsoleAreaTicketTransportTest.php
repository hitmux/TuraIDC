<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controllers;

use App\Http\Controllers\Client\V2\ServiceConsoleAreaController;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/**
 * 自定义控制台区域票据传输边界。
 *
 * 票据不能再从 query string 读取：iframe 的 URL、历史记录、访问日志和 Referer
 * 都可能携带 query。新流程使用按服务路径限定的 HttpOnly cookie，Bearer 头保留给
 * fetch/服务端调用方，便于无 cookie 的兼容场景。
 */
class ServiceConsoleAreaTicketTransportTest extends TestCase
{
    #[Test]
    public function bearer_header_takes_precedence_over_service_cookie(): void
    {
        $request = Request::create(
            '/api/v2/client/services/3458/console-area/content?ticket=query-ticket',
            'GET',
            [],
            ['tura_console_area_ticket_3458' => 'cookie-ticket'],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer bearer-ticket']
        );

        $this->assertSame('bearer-ticket', $this->extractTicket($request, 3458));
    }

    #[Test]
    public function query_string_ticket_is_ignored_when_no_header_or_cookie_exists(): void
    {
        $request = Request::create(
            '/api/v2/client/services/3458/console-area/content?ticket=query-ticket',
            'GET'
        );

        $this->assertSame('', $this->extractTicket($request, 3458));
    }

    #[Test]
    public function cookie_name_and_path_are_bound_to_the_service(): void
    {
        $controller = (new ReflectionClass(ServiceConsoleAreaController::class))->newInstanceWithoutConstructor();

        $name = new ReflectionMethod(ServiceConsoleAreaController::class, 'ticketCookieName');
        $name->setAccessible(true);
        $path = new ReflectionMethod(ServiceConsoleAreaController::class, 'ticketCookiePath');
        $path->setAccessible(true);

        $this->assertSame('tura_console_area_ticket_3458', $name->invoke($controller, 3458));
        $this->assertSame('/api/v2/client/services/3458/console-area', $path->invoke($controller, 3458));
    }

    #[Test]
    public function cookie_actions_require_an_approved_origin_or_same_origin_fetch_metadata(): void
    {
        config([
            'app.admin_url' => 'https://admin.example.com',
            'app.client_console_url' => 'https://console.example.com:8443/console',
            'cors.allowed_origins' => ['https://console.example.com:8443', 'https://untrusted.example.com'],
        ]);

        $controller = (new ReflectionClass(ServiceConsoleAreaController::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(ServiceConsoleAreaController::class, 'isActionOriginAllowed');
        $method->setAccessible(true);

        $sameOrigin = Request::create('https://api.example.com/api/v2/client/services/1/console-area/actions', 'POST', [], [], [], [
            'HTTP_ORIGIN' => 'https://api.example.com',
        ]);
        $siblingOrigin = Request::create('https://api.example.com/api/v2/client/services/1/console-area/actions', 'POST', [], [], [], [
            'HTTP_ORIGIN' => 'https://untrusted.example.com',
            'HTTP_SEC_FETCH_SITE' => 'same-site',
        ]);
        $configuredConsoleOrigin = Request::create('https://api.example.com/api/v2/client/services/1/console-area/actions', 'POST', [], [], [], [
            'HTTP_ORIGIN' => 'https://console.example.com:8443',
        ]);
        $browserNoOrigin = Request::create('https://api.example.com/api/v2/client/services/1/console-area/actions', 'POST', [], [], [], [
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ]);
        $unknownOrigin = Request::create('https://api.example.com/api/v2/client/services/1/console-area/actions', 'POST');
        $bearer = Request::create('https://api.example.com/api/v2/client/services/1/console-area/actions', 'POST', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer valid-ticket',
        ]);

        $this->assertTrue($method->invoke($controller, $sameOrigin));
        $this->assertTrue($method->invoke($controller, $configuredConsoleOrigin));
        $this->assertFalse($method->invoke($controller, $siblingOrigin));
        $this->assertTrue($method->invoke($controller, $browserNoOrigin));
        $this->assertFalse($method->invoke($controller, $unknownOrigin));
        $this->assertTrue($method->invoke($controller, $bearer));
    }

    private function extractTicket(Request $request, int $service): string
    {
        $controller = (new ReflectionClass(ServiceConsoleAreaController::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(ServiceConsoleAreaController::class, 'ticketFromRequest');
        $method->setAccessible(true);

        return (string) $method->invoke($controller, $request, $service);
    }
}
